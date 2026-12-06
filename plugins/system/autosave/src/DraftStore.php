<?php

/**
 * @package     Joomla.Plugin
 * @subpackage  System.autosave
 *
 * @copyright   (C) 2026 Open Source Matters, Inc. <https://www.joomla.org>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace Joomla\Plugin\System\Autosave;

use Joomla\CMS\Date\Date;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\Exception\ExecutionFailureException;
use Joomla\Database\ParameterType;
use Joomla\Database\QueryInterface;
use Joomla\Plugin\System\Autosave\Exception\AutosaveException;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Store private drafts for individual edit forms.
 *
 * Every write is one conditional statement, so concurrent requests of the same form cannot overwrite newer values.
 *
 * @since  __DEPLOY_VERSION__
 */
final class DraftStore
{
    /**
     * The number of drafts a user keeps. Older drafts are deleted, as Versions deletes the oldest versions.
     *
     * @var    integer
     * @since  __DEPLOY_VERSION__
     */
    public const MAX_OWNER_ROWS = 64;

    /**
     * The tasks that FormController registers for save(), e.g. article.apply.
     *
     * @var    string[]
     * @since  __DEPLOY_VERSION__
     */
    public const SAVE_TASKS = ['apply', 'save', 'save2menu', 'save2new', 'save2copy', 'editAssociations'];

    /**
     * The largest draft, in bytes.
     *
     * @var    integer
     * @since  __DEPLOY_VERSION__
     */
    public const MAX_PAYLOAD_BYTES = 4194304;

    /**
     * How long a draft is kept after its last change, in seconds.
     *
     * @var    integer
     * @since  __DEPLOY_VERSION__
     */
    public const IDLE_TTL = 604800;

    /**
     * How long a draft is kept after its form was opened, in seconds.
     *
     * @var    integer
     * @since  __DEPLOY_VERSION__
     */
    public const ABSOLUTE_TTL = 2592000;

    /**
     * How long the draft of a saved form is remembered, so that a late autosave of that form cannot store it again.
     *
     * @var    integer
     * @since  __DEPLOY_VERSION__
     */
    public const SAVED_TTL = 86400;

    /**
     * Constructor.
     *
     * @param   DatabaseInterface  $db  The database.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function __construct(private readonly DatabaseInterface $db)
    {
    }

    /**
     * Describe the draft of a form that is shown, without storing it yet.
     *
     * The draft is stored by preserve() when the form first keeps values, so a form that is only viewed leaves no row.
     *
     * @param   integer  $owner       The user ID of the owner.
     * @param   array    $descriptor  The description of the saved item.
     * @param   Date     $now         The current time.
     *
     * @return  array  The draft, with a new draft ID.
     *
     * @throws  AutosaveException  When there is no owner.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function prepare(int $owner, array $descriptor, Date $now): array
    {
        if ($owner <= 0) {
            throw new AutosaveException('forbidden', 'Draft storage requires an existing owner.');
        }

        return [
            'draft_id'          => bin2hex(random_bytes(16)),
            'owner_id'          => $owner,
            'context'           => $descriptor['context'],
            'target_id'         => $descriptor['target'],
            'scope'             => $descriptor['scope'],
            'excluded_fields'   => $descriptor['excluded_fields'],
            'baseline_revision' => $descriptor['revision'],
            'created'           => $now->toSql(),
        ];
    }

    /**
     * Read an unexpired draft of its owner.
     *
     * @param   integer  $owner  The user ID of the owner.
     * @param   string   $id     The draft ID.
     * @param   Date     $now    The current time.
     *
     * @return  array  The draft row.
     *
     * @throws  AutosaveException  When the owner has no such draft or it has expired.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function read(int $owner, string $id, Date $now): array
    {
        $row = $this->load($owner, $id);

        if ($row === null) {
            throw new AutosaveException('draft_not_found', 'The draft was not found.');
        }

        if ($row['expires'] <= $now->toSql()) {
            throw new AutosaveException('draft_expired', 'The draft has expired.');
        }

        return $row;
    }

    /**
     * List the owner's other unsaved drafts of the same item, newest first, without their values.
     *
     * A draft with the values that the form shows holds nothing to restore, e.g. the draft of a page that was
     * reloaded, so it is not listed. It is kept: the form may not autosave these values, as it opened with them.
     *
     * @param   array   $draft  The draft of the form that is open.
     * @param   Date    $now    The current time.
     * @param   ?array  $shown  The values that the form shows, normalized, if known.
     *
     * @return  array  The draft headers.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function find(array $draft, Date $now, ?array $shown = null): array
    {
        $instant = $now->toSql();
        $query   = $this->sameItem($draft)
            ->select($this->db->quoteName(['draft_id', 'baseline_revision', 'modified', 'expires']))
            ->from($this->db->quoteName('#__autosave_drafts'))
            ->where($this->db->quoteName('expires') . ' > :now')
            ->where($this->db->quoteName('saved') . ' = 0')
            ->where($this->db->quoteName('payload') . ' IS NOT NULL')
            ->where($this->db->quoteName('draft_id') . ' <> :draft')
            ->order($this->db->quoteName('modified') . ' DESC, ' . $this->db->quoteName('draft_id'))
            ->bind(':now', $instant)
            ->bind(':draft', $draft['draft_id']);

        if ($shown !== null) {
            $digest = hash('sha256', self::encode($shown));
            $query->where($this->db->quoteName('payload_digest') . ' <> :digest')
                ->bind(':digest', $digest);
        }

        return $this->db->setQuery($query, 0, self::MAX_OWNER_ROWS)->loadAssocList();
    }

    /**
     * Store a newer revision of a draft's values, storing the draft first if its form has not kept values yet.
     *
     * A form whose edits are undone stores a revision without values instead of deleting its draft. The draft is then
     * offered no more, and an earlier revision that arrives later, e.g. a request of a page that was left, is refused
     * by its revision. A deleted draft would be stored again by it.
     *
     * @param   array    $draft     The draft, as prepare() or read() returns it.
     * @param   integer  $revision  The revision that the browser numbered these values with.
     * @param   ?array   $payload   The form values, or null when the user has undone all edits.
     * @param   Date     $now       The current time.
     *
     * @return  array  The draft row after the write.
     *
     * @throws  AutosaveException  When the draft cannot take these values.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function preserve(array $draft, int $revision, ?array $payload, Date $now): array
    {
        $encoded = $payload === null ? null : self::encode($payload);

        if ($encoded !== null && \strlen($encoded) > self::MAX_PAYLOAD_BYTES) {
            throw new AutosaveException('payload_too_large', 'The draft is too large. Ordinary saving remains available.');
        }

        $deadline = $this->deadline(new Date($draft['created'], 'UTC'), self::ABSOLUTE_TTL);

        if ($deadline <= $now->toSql()) {
            throw new AutosaveException('draft_expired', 'The draft has expired.');
        }

        $values = [
            'client_revision' => $revision,
            'payload'         => $encoded,
            'payload_digest'  => $encoded === null ? null : hash('sha256', $encoded),
            'modified'        => $now->toSql(),
            'expires'         => min($this->deadline($now, self::IDLE_TTL), $deadline),
        ];

        // A second attempt follows only when another request of the same form stored the draft meanwhile.
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $instant = $now->toSql();
            $query   = $this->update($draft, $values)
                ->where($this->db->quoteName('saved') . ' = 0')
                ->where($this->db->quoteName('client_revision') . ' < :revision')
                ->where($this->db->quoteName('expires') . ' > :now')
                ->bind(':revision', $revision, ParameterType::INTEGER)
                ->bind(':now', $instant);

            if ($this->db->setQuery($query)->execute() && $this->db->getAffectedRows() === 1) {
                return ['payload' => $payload, 'saved' => 0] + $values + $draft;
            }

            $row = $this->load((int) $draft['owner_id'], $draft['draft_id']);

            if ($row === null) {
                if ($this->insert($draft, $values)) {
                    return ['payload' => $payload, 'saved' => 0] + $values + $draft;
                }

                continue;
            }

            if ($row['saved']) {
                throw new AutosaveException('draft_retired', 'The form of this draft has been saved.');
            }

            if ($row['expires'] <= $instant) {
                throw new AutosaveException('draft_expired', 'The draft has expired.');
            }

            // A repeated request, e.g. after a timeout, is acknowledged once more. The values are compared, not
            // $revision: the PostgreSQL driver turns the variables bound to a statement into strings.
            if ($row['client_revision'] === $values['client_revision'] && $row['payload_digest'] === $values['payload_digest']) {
                return $row;
            }

            break;
        }

        throw new AutosaveException('revision_conflict', 'A different or newer draft revision is already preserved.');
    }

    /**
     * Close the draft of a form that was saved or that another form continues, so that no late autosave of that
     * form stores it again.
     *
     * @param   array  $draft  The draft, as prepare() or read() returns it.
     * @param   Date   $now    The current time.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function close(array $draft, Date $now): void
    {
        $values = [
            'saved'          => 1,
            'payload'        => null,
            'payload_digest' => null,
            'modified'       => $now->toSql(),
            'expires'        => $this->deadline($now, self::SAVED_TTL),
        ];

        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->db->setQuery($this->update($draft, $values))->execute();

            $row = $this->load((int) $draft['owner_id'], $draft['draft_id']);

            if ($row === null ? $this->insert($draft, $values) : (bool) $row['saved']) {
                return;
            }
        }
    }

    /**
     * Delete a draft of its owner.
     *
     * @param   integer  $owner  The user ID of the owner.
     * @param   string   $id     The draft ID.
     *
     * @return  void
     *
     * @throws  AutosaveException  When the owner has no such draft.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function discard(int $owner, string $id): void
    {
        $query = $this->db->createQuery()
            ->delete($this->db->quoteName('#__autosave_drafts'))
            ->where($this->db->quoteName('owner_id') . ' = :owner')
            ->where($this->db->quoteName('draft_id') . ' = :draft')
            ->bind(':owner', $owner, ParameterType::INTEGER)
            ->bind(':draft', $id);
        $this->db->setQuery($query)->execute();

        if ($this->db->getAffectedRows() !== 1) {
            throw new AutosaveException('draft_not_found', 'The draft was not found.');
        }
    }

    /**
     * Delete the owner's other drafts of the same item that keep the same values, and the owner's oldest drafts
     * above the limit.
     *
     * @param   array  $row  The draft after the write, as preserve() returns it.
     *
     * @return  boolean  Whether drafts were deleted, so that a form offers its drafts again.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function prune(array $row): bool
    {
        $deleted = false;

        if ($row['payload'] !== null) {
            // The draft just written is the newest copy, so the list of drafts offers these values once.
            $query = $this->sameItem($row)
                ->delete($this->db->quoteName('#__autosave_drafts'))
                ->where($this->db->quoteName('saved') . ' = 0')
                ->where($this->db->quoteName('payload_digest') . ' = :digest')
                ->where($this->db->quoteName('draft_id') . ' <> :draft')
                ->bind(':digest', $row['payload_digest'])
                ->bind(':draft', $row['draft_id']);
            $this->db->setQuery($query)->execute();
            $deleted = $this->db->getAffectedRows() > 0;
        }

        $owner = (int) $row['owner_id'];
        $query = $this->db->createQuery()
            ->select($this->db->quoteName('draft_id'))
            ->from($this->db->quoteName('#__autosave_drafts'))
            ->where($this->db->quoteName('owner_id') . ' = :owner')
            ->order($this->db->quoteName('modified') . ' DESC, ' . $this->db->quoteName('draft_id'))
            ->bind(':owner', $owner, ParameterType::INTEGER);
        $older = $this->db->setQuery($query, self::MAX_OWNER_ROWS, self::MAX_OWNER_ROWS)->loadColumn();

        if ($older !== []) {
            $query = $this->db->createQuery()
                ->delete($this->db->quoteName('#__autosave_drafts'))
                ->where($this->db->quoteName('owner_id') . ' = :owner')
                ->whereIn($this->db->quoteName('draft_id'), $older, ParameterType::STRING)
                ->bind(':owner', $owner, ParameterType::INTEGER);
            $this->db->setQuery($query)->execute();
            $deleted = true;
        }

        return $deleted;
    }

    /**
     * Encode draft values as they are stored. Their digest identifies the same values in other drafts.
     *
     * @param   array  $payload  The normalized form values.
     *
     * @return  string
     *
     * @since   __DEPLOY_VERSION__
     */
    private static function encode(array $payload): string
    {
        return json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Delete all drafts of a user, for example when the user account is deleted.
     *
     * @param   integer  $owner  The user ID.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function deleteOwner(int $owner): void
    {
        $query = $this->db->createQuery()
            ->delete($this->db->quoteName('#__autosave_drafts'))
            ->where($this->db->quoteName('owner_id') . ' = :owner')
            ->bind(':owner', $owner, ParameterType::INTEGER);
        $this->db->setQuery($query)->execute();
    }

    /**
     * Load a draft of its owner. Missing and foreign IDs are intentionally indistinguishable.
     *
     * @param   integer  $owner  The user ID of the owner.
     * @param   string   $id     The draft ID.
     *
     * @return  array|null  The draft row, or null when the owner has no such draft.
     *
     * @since   __DEPLOY_VERSION__
     */
    private function load(int $owner, string $id): ?array
    {
        if ($owner <= 0 || preg_match('/^[a-f0-9]{32}$/D', $id) !== 1) {
            return null;
        }

        $query = $this->db->createQuery()
            ->select('*')
            ->from($this->db->quoteName('#__autosave_drafts'))
            ->where($this->db->quoteName('owner_id') . ' = :owner')
            ->where($this->db->quoteName('draft_id') . ' = :draft')
            ->bind(':owner', $owner, ParameterType::INTEGER)
            ->bind(':draft', $id);
        $row = $this->db->setQuery($query)->loadAssoc();

        if (!$row) {
            return null;
        }

        foreach (['owner_id', 'client_revision', 'saved'] as $key) {
            $row[$key] = (int) $row[$key];
        }

        foreach (['scope', 'excluded_fields', 'payload'] as $key) {
            $row[$key] = $row[$key] === null ? null : json_decode($row[$key], true, 32, JSON_THROW_ON_ERROR);
        }

        return $row;
    }

    /**
     * Insert a draft that is not stored yet.
     *
     * @param   array  $draft   The draft, as prepare() returns it.
     * @param   array  $values  The columns to write.
     *
     * @return  boolean  False when another request of the same form stored the draft first.
     *
     * @since   __DEPLOY_VERSION__
     */
    private function insert(array $draft, array $values): bool
    {
        $row = (object) ($values + [
            'draft_id'          => $draft['draft_id'],
            'owner_id'          => (int) $draft['owner_id'],
            'context'           => $draft['context'],
            'target_id'         => $draft['target_id'],
            'scope'             => json_encode($draft['scope'], JSON_THROW_ON_ERROR),
            'excluded_fields'   => json_encode($draft['excluded_fields'], JSON_THROW_ON_ERROR),
            'baseline_revision' => $draft['baseline_revision'],
            'client_revision'   => 0,
            'saved'             => 0,
            'created'           => $draft['created'],
        ]);

        try {
            $this->db->insertObject('#__autosave_drafts', $row);
        } catch (ExecutionFailureException $exception) {
            // The unique draft ID lets only one request store the draft.
            if ($this->load($row->owner_id, $row->draft_id) === null) {
                throw $exception;
            }

            return false;
        }

        return true;
    }

    /**
     * Start an update of the given columns of a draft of its owner.
     *
     * @param   array  $draft   The draft.
     * @param   array  $values  The columns to write.
     *
     * @return  QueryInterface
     *
     * @since   __DEPLOY_VERSION__
     */
    private function update(array $draft, array $values): QueryInterface
    {
        $owner = (int) $draft['owner_id'];
        $query = $this->db->createQuery()
            ->update($this->db->quoteName('#__autosave_drafts'))
            ->where($this->db->quoteName('owner_id') . ' = :owner')
            ->where($this->db->quoteName('draft_id') . ' = :draft')
            ->bind(':owner', $owner, ParameterType::INTEGER)
            ->bind(':draft', $draft['draft_id']);

        foreach ($values as $column => $value) {
            $query->set($this->db->quoteName($column) . ' = :set_' . $column)
                ->bind(':set_' . $column, $values[$column], $value === null ? ParameterType::NULL : (\is_int($value) ? ParameterType::INTEGER : ParameterType::STRING));
        }

        return $query;
    }

    /**
     * Start a query of the owner's drafts of the same item as a draft.
     *
     * @param   array  $draft  The draft.
     *
     * @return  QueryInterface
     *
     * @since   __DEPLOY_VERSION__
     */
    private function sameItem(array $draft): QueryInterface
    {
        $owner = (int) $draft['owner_id'];
        $scope = json_encode($draft['scope'], JSON_THROW_ON_ERROR);
        $query = $this->db->createQuery()
            ->where($this->db->quoteName('owner_id') . ' = :owner')
            ->where($this->db->quoteName('context') . ' = :context')
            ->where($this->db->quoteName('scope') . ' = :scope')
            ->bind(':owner', $owner, ParameterType::INTEGER)
            ->bind(':context', $draft['context'])
            ->bind(':scope', $scope);

        if ($draft['target_id'] === null) {
            return $query->where($this->db->quoteName('target_id') . ' IS NULL');
        }

        return $query->where($this->db->quoteName('target_id') . ' = :target')->bind(':target', $draft['target_id']);
    }

    /**
     * Get the time some seconds after a time, as SQL date.
     *
     * @param   Date     $now      The time.
     * @param   integer  $seconds  The seconds.
     *
     * @return  string
     *
     * @since   __DEPLOY_VERSION__
     */
    private function deadline(Date $now, int $seconds): string
    {
        return (new Date('@' . ($now->getTimestamp() + $seconds), 'UTC'))->toSql();
    }
}
