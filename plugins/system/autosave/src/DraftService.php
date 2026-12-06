<?php

/**
 * @package     Joomla.Plugin
 * @subpackage  System.autosave
 *
 * @copyright   (C) 2026 Open Source Matters, Inc. <https://www.joomla.org>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace Joomla\Plugin\System\Autosave;

use Joomla\CMS\Application\CMSApplicationInterface;
use Joomla\CMS\Application\CMSWebApplicationInterface;
use Joomla\CMS\Date\Date;
use Joomla\CMS\User\User;
use Joomla\Plugin\System\Autosave\Exception\AutosaveException;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Draft operations of the edit forms, and the clean-up after a save.
 *
 * @since  __DEPLOY_VERSION__
 */
final class DraftService
{
    /**
     * The user state that keeps the drafts of shown forms until they keep values, like FormController keeps
     * the IDs of the items that are open for editing.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    public const PENDING = 'plg_system_autosave.pending';

    /**
     * The fields of a draft that the user state keeps.
     *
     * @var    string[]
     * @since  __DEPLOY_VERSION__
     */
    private const PENDING_FIELDS = ['draft_id', 'owner_id', 'context', 'target_id', 'scope', 'excluded_fields', 'baseline_revision', 'created'];

    /**
     * How long the user state keeps the draft of a shown form, in seconds.
     *
     * @var    integer
     * @since  __DEPLOY_VERSION__
     */
    private const PENDING_TTL = 86400;

    /**
     * Constructor.
     *
     * @param   CMSApplicationInterface  $application  The administrator application, whose components declare the contexts.
     * @param   DraftStore               $store        The draft storage.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function __construct(private readonly CMSApplicationInterface $application, private readonly DraftStore $store)
    {
    }

    /**
     * Open a draft for a prepared form.
     *
     * Nothing is stored yet: the draft is kept in the user state of the session and stored when the form first
     * keeps values, so a form that is only viewed leaves no draft.
     *
     * @param   User   $user        The owner of the draft.
     * @param   array  $descriptor  The description of the saved item, as the provider gives it.
     * @param   Date   $now         The current time.
     *
     * @return  array  The draft.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function open(User $user, array $descriptor, Date $now): array
    {
        $draft       = $this->store->prepare((int) $user->id, $descriptor, $now);
        $application = $this->application;

        if ($application instanceof CMSWebApplicationInterface) {
            $cutoff  = (new Date('@' . ($now->getTimestamp() - self::PENDING_TTL), 'UTC'))->toSql();
            $pending = array_filter(
                $this->pendingDrafts($application->getUserState(self::PENDING)),
                static fn (array $kept): bool => $kept['owner_id'] === $draft['owner_id'] && $kept['created'] > $cutoff
            );

            $pending[$draft['draft_id']] = $draft;
            $application->setUserState(self::PENDING, \array_slice($pending, -DraftStore::MAX_OWNER_ROWS, null, true));
        }

        return $draft;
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
        $this->store->deleteOwner($owner);
    }

    /**
     * Execute a request of the draft endpoint.
     *
     * @param   string  $operation  The operation, e.g. preserve.
     * @param   array   $request    The decoded request.
     * @param   User    $user       The current user.
     * @param   Date    $now        The current time.
     * @param   mixed   $pending    The drafts that the user state keeps, read before the request closed the session.
     *
     * @return  array
     *
     * @throws  AutosaveException          When the draft cannot be used.
     * @throws  \InvalidArgumentException  When the request is invalid.
     *
     * @since  __DEPLOY_VERSION__
     */
    public function execute(string $operation, array $request, User $user, Date $now, mixed $pending): array
    {
        $keys = match ($operation) {
            'preserve'                   => ['draft_id', 'client_revision', 'payload'],
            'read'                       => ['draft_id', 'source_id'],
            'detect', 'discard', 'close' => ['draft_id'],
            default                      => throw new \InvalidArgumentException('Unsupported draft operation.'),
        };

        // Detection may name the draft that the browser tab of a new form kept before a reload, and the values that
        // the form shows.
        $optional = $operation === 'detect' ? ['source_id' => true, 'payload' => true] : [];

        if (
            array_diff_key(array_flip($keys), $request) || array_diff_key($request, array_flip($keys), $optional)
            || !\is_string($request['draft_id']) || !\is_string($request['source_id'] ?? '')
        ) {
            throw new \InvalidArgumentException('Invalid draft request.');
        }

        $owner = (int) $user->id;

        if ($operation === 'discard') {
            $this->store->discard($owner, $request['draft_id']);

            return [];
        }

        // A form that continues the draft of its previous page, e.g. after the reload task, closes that draft as a
        // save does. An autosave that the page sent before it was left and that arrives later is then refused, where
        // it would store a deleted draft again. A draft that the page kept in the session is closed too.
        if ($operation === 'close') {
            $this->store->close($this->getDraft($owner, $request['draft_id'], $now, $pending), $now);

            return [];
        }

        $draft   = $this->getDraft($owner, $request['draft_id'], $now, $pending);
        $current = DraftProvider::resolve($this->application, $draft['context'])->read($draft, $user);

        if ($operation === 'preserve') {
            if (!\is_int($request['client_revision']) || $request['client_revision'] < 1) {
                throw new \InvalidArgumentException('Invalid draft revision.');
            }

            if ($current['revision'] !== $draft['baseline_revision']) {
                throw new AutosaveException('base_revision_conflict', 'The item was saved after this form was opened.');
            }

            // The draft keeps the names of the fields that are excluded from its values. A form whose edits are undone
            // sends no values, ordered by its revision like any other autosave.
            $payload = $request['payload'] === null ? null : DraftPayload::normalize($request['payload'], $draft['excluded_fields']);
            $row     = $this->store->preserve($draft, $request['client_revision'], $payload, $now);

            // The autosave can remove drafts that the form offers, e.g. a draft with the values just autosaved.
            return ['modified' => $row['modified'], 'pruned' => $this->store->prune($row)];
        }

        if ($operation === 'detect') {
            // A draft with the values that the form shows holds nothing to restore, e.g. after a reload of a form that
            // shows the values of its session, as an edit form does until it is saved or closed.
            $shown      = isset($request['payload']) ? DraftPayload::normalize($request['payload'], $draft['excluded_fields']) : null;
            $candidates = $this->store->find($draft, $now, $shown);

            // A new form starts fresh. Only the draft that the same browser tab kept, e.g. before a reload, is offered.
            if ($draft['target_id'] === null) {
                $candidates = array_values(array_filter(
                    $candidates,
                    static fn (array $candidate): bool => $candidate['draft_id'] === ($request['source_id'] ?? null)
                ));
            }

            foreach ($candidates as &$candidate) {
                $candidate['conflict'] = $candidate['baseline_revision'] !== $current['revision'];
                unset($candidate['baseline_revision']);
            }

            return ['candidates' => $candidates, 'conflict' => $current['revision'] !== $draft['baseline_revision']];
        }

        $source = $this->store->read($owner, $request['source_id'], $now);

        if (
            $source['context'] !== $draft['context'] || $source['target_id'] !== $draft['target_id']
            || $source['scope'] !== $draft['scope'] || $source['payload'] === null
        ) {
            throw new AutosaveException('scope_conflict', 'The draft does not belong to this form.');
        }

        // Only the owner's own draft values are returned, never values of the saved item.
        return [
            'payload'  => DraftPayload::normalize($source['payload'], $draft['excluded_fields']),
            'conflict' => $source['baseline_revision'] !== $current['revision'],
        ];
    }

    /**
     * Close the submitted form's draft after the model saved it, so that no late autosave stores it again.
     *
     * Only the submitted draft is closed. The user's other drafts of the item, e.g. of another tab, can hold other
     * work, so they stay and are offered as made before the last save, like an older version of the item.
     *
     * Called by the system plugin after a FormController save task, never by a request of the draft endpoint.
     *
     * @param   string       $context  The model context, e.g. com_content.article.
     * @param   string|null  $target   The ID of the item that the submitted form edits, or null for a new item.
     * @param   Date         $now      The current time.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function reconcileSave(string $context, ?string $target, Date $now): void
    {
        $application = $this->application;
        $id          = $application->getInput()->post->get('autosave', [], 'array')['draft_id'] ?? null;

        if (!\is_string($id)) {
            return;
        }

        $owner   = (int) $application->getIdentity()->id;
        $pending = $application instanceof CMSWebApplicationInterface ? $application->getUserState(self::PENDING) : null;

        try {
            $draft = $this->getDraft($owner, $id, $now, $pending);
        } catch (AutosaveException) {
            // A draft that is gone or expired needs no closing.
            return;
        }

        // The draft of another form, e.g. of another item that the request names, stays open.
        if ($draft['context'] === $context && $draft['target_id'] === $target) {
            $this->store->close($draft, $now);
        }
    }

    /**
     * Get a stored draft, or the draft that a shown form keeps in the user state until it keeps values.
     *
     * @param   integer  $owner    The user ID of the owner.
     * @param   string   $id       The draft ID.
     * @param   Date     $now      The current time.
     * @param   mixed    $pending  The drafts that the user state keeps, if any.
     *
     * @return  array  The draft.
     *
     * @throws  AutosaveException  When the owner has no such draft or it has expired.
     *
     * @since   __DEPLOY_VERSION__
     */
    private function getDraft(int $owner, string $id, Date $now, mixed $pending): array
    {
        try {
            $draft = $this->store->read($owner, $id, $now);
        } catch (AutosaveException $exception) {
            $draft = $exception->getErrorCode() === 'draft_not_found' ? $this->pendingDrafts($pending)[$id] ?? null : null;

            if ($draft === null || $draft['owner_id'] !== $owner) {
                throw $exception;
            }
        }

        return $draft;
    }

    /**
     * Read the drafts kept in the user state, which the session may return as objects.
     *
     * @param   mixed  $value  The value of the user state.
     *
     * @return  array  The drafts, by draft ID.
     *
     * @since   __DEPLOY_VERSION__
     */
    private function pendingDrafts(mixed $value): array
    {
        $drafts = [];

        foreach ((array) json_decode(json_encode($value ?? []), true) as $id => $draft) {
            if (\is_array($draft) && array_keys($draft) === self::PENDING_FIELDS && $draft['draft_id'] === $id && \is_int($draft['owner_id'])) {
                $drafts[$id] = $draft;
            }
        }

        return $drafts;
    }
}
