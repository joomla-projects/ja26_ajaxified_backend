<?php

/**
 * Joomla! Content Management System
 *
 * @copyright  (C) 2026 Open Source Matters, Inc. <https://www.joomla.org>
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace Joomla\CMS\Autosave;

use Joomla\CMS\Application\CMSApplicationInterface;
use Joomla\CMS\Application\CMSWebApplicationInterface;
use Joomla\CMS\Date\Date;
use Joomla\CMS\Table\Table;
use Joomla\CMS\User\User;
use Joomla\Registry\Registry;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Draft operations of the edit forms, and the clean-up after a native save.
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
    private const PENDING_FIELDS = ['draft_id', 'owner_id', 'context', 'target_id', 'scope', 'excluded_fields', 'baseline_revision', 'created_at'];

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
     * @param   AutosaveContextResolver  $resolver  Resolves the provider of a context.
     * @param   DraftStore               $store     The draft storage.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function __construct(private readonly AutosaveContextResolver $resolver, private readonly DraftStore $store)
    {
    }

    /**
     * Open a draft for a prepared form.
     *
     * Nothing is stored yet: the draft is kept in the user state of the session and stored when the form first
     * keeps values, so a form that is only viewed leaves no draft.
     *
     * @param   CMSApplicationInterface  $application  The administrator application, whose session keeps the draft.
     * @param   User                     $user         The owner of the draft.
     * @param   array                    $descriptor   The description of the saved item, as the provider gives it.
     * @param   Date                     $now          The current time.
     *
     * @return  array  The draft binding.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function open(CMSApplicationInterface $application, User $user, array $descriptor, Date $now): array
    {
        $binding = $this->store->prepare((int) $user->id, $descriptor, $now);

        if ($application instanceof CMSWebApplicationInterface) {
            $cutoff  = (new Date('@' . ($now->getTimestamp() - self::PENDING_TTL), 'UTC'))->toSql();
            $pending = array_filter(
                $this->pendingDrafts($application->getUserState(self::PENDING)),
                static fn (array $draft): bool => $draft['owner_id'] === $binding['owner_id'] && $draft['created_at'] > $cutoff
            );

            $pending[$binding['draft_id']] = $binding;
            $application->setUserState(self::PENDING, \array_slice($pending, -DraftStore::MAX_OWNER_ROWS, null, true));
        }

        return $binding;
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
     * @param   string         $operation  The operation, e.g. preserve.
     * @param   array          $request    The decoded request.
     * @param   User           $user       The current user.
     * @param   Date           $now        The current time.
     * @param   Registry|null  $userState  The user state read before the request closed the session.
     *
     * @return  array
     *
     * @throws  AutosaveException          When the draft cannot be used.
     * @throws  \InvalidArgumentException  When the request is invalid.
     *
     * @since  __DEPLOY_VERSION__
     */
    public function execute(string $operation, array $request, User $user, Date $now, ?Registry $userState = null): array
    {
        $keys = match ($operation) {
            'preserve'          => ['draft_id', 'client_revision', 'payload'],
            'read'              => ['draft_id', 'source_id'],
            'detect', 'discard' => ['draft_id'],
            default             => throw new \InvalidArgumentException('Unsupported draft operation.'),
        };

        // Detection may name the draft that the browser tab of a new form kept before a reload.
        $optional = $operation === 'detect' ? ['source_id' => true] : [];

        if (
            array_diff_key(array_flip($keys), $request) || array_diff_key($request, array_flip($keys), $optional)
            || !\is_string($request['draft_id']) || !\is_string($request['source_id'] ?? '')
        ) {
            throw new \InvalidArgumentException('Invalid draft request.');
        }

        $owner = (int) $user->id;

        if ($operation === 'discard') {
            $this->store->discard($owner, $request['draft_id']);

            return ['discarded' => true];
        }

        $binding = $this->binding($owner, $request['draft_id'], $now, $userState);
        $current = $this->provider($binding['context'])->read($binding, $user, $userState);

        if ($operation === 'preserve') {
            if (!\is_int($request['client_revision']) || $request['client_revision'] < 1) {
                throw new \InvalidArgumentException('Invalid draft revision.');
            }

            if ($current['revision'] !== $binding['baseline_revision']) {
                throw new AutosaveException('base_revision_conflict', 'The saved item changed. Recover explicitly in a fresh form.');
            }

            // The binding keeps the names of fields excluded from this form's drafts.
            $payload = DraftPayload::normalize($request['payload'], $binding['excluded_fields']);
            $row     = $this->store->preserve($binding, $request['client_revision'], $payload, $now);
            $this->store->prune($row);

            return ['client_revision' => $row['client_revision'], 'updated_at' => $row['updated_at']];
        }

        if ($operation === 'detect') {
            $candidates = $this->store->find($binding, $now);

            // A new form starts fresh. Only the draft that the same browser tab kept, e.g. before a reload, is offered.
            if ($binding['target_id'] === null) {
                $candidates = array_values(array_filter(
                    $candidates,
                    static fn (array $candidate): bool => $candidate['draft_id'] === ($request['source_id'] ?? null)
                ));
            }

            foreach ($candidates as &$candidate) {
                $candidate['conflict'] = $candidate['baseline_revision'] !== $current['revision'];
                unset($candidate['baseline_revision']);
            }

            return ['candidates' => $candidates, 'conflict' => $current['revision'] !== $binding['baseline_revision']];
        }

        if (!\is_string($request['source_id'])) {
            throw new \InvalidArgumentException('Invalid recovery source.');
        }

        $source = $this->store->read($owner, $request['source_id'], $now);

        if (
            $source['context'] !== $binding['context'] || $source['target_id'] !== $binding['target_id']
            || $source['scope'] !== $binding['scope'] || $source['payload'] === null
        ) {
            throw new AutosaveException('scope_conflict', 'The recovery source does not match this native form.');
        }

        // Only the owner's own draft values are returned, never values of the saved item.
        return [
            'payload'    => DraftPayload::normalize($source['payload'], $binding['excluded_fields']),
            'conflict'   => $source['baseline_revision'] !== $current['revision'],
            'updated_at' => $source['updated_at'],
        ];
    }

    /**
     * Clear the user's drafts of an item after a native model saved it, and close the submitted draft.
     *
     * Called by the system plugin on the model's after save event, never by a browser draft endpoint.
     *
     * @param   CMSApplicationInterface  $application  The native administrator application.
     * @param   string                   $context      The model context, e.g. com_content.article.
     * @param   Table                    $table        The saved table.
     * @param   string                   $task         The controller task, e.g. apply.
     * @param   Date                     $now          The current time.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function reconcileSave(CMSApplicationInterface $application, string $context, Table $table, string $task, Date $now): void
    {
        $result = (int) $table->getId();

        if ($result <= 0 || !\in_array($task, DraftStore::SAVE_TASKS, true)) {
            return;
        }

        // Only a context that keeps drafts is reconciled.
        $this->provider($context);

        $owner = (int) $application->getIdentity()->id;
        $id    = $application->getInput()->post->get('autosave', [], 'array')['draft_id'] ?? null;
        $id    = \is_string($id) ? $id : null;

        // The saved item is the source of truth, and its versions keep its history: the user's other drafts
        // of it are no longer offered.
        $this->store->discardItem($owner, $context, (string) $result, $id);

        if ($id === null) {
            return;
        }

        try {
            $session = $application instanceof CMSWebApplicationInterface ? $application->getSession()->get('registry') : null;
            $binding = $this->binding($owner, $id, $now, $session instanceof Registry ? $session : null);
        } catch (AutosaveException | \RuntimeException) {
            // A draft that is gone or expired needs no closing.
            return;
        }

        if ($binding['context'] === $context) {
            $this->store->close($binding, $now);
        }
    }

    /**
     * Read a draft, or the draft that a shown form keeps in the session until it keeps values.
     */
    private function binding(int $owner, string $id, Date $now, ?Registry $userState): array
    {
        try {
            $binding = $this->store->read($owner, $id, $now);
        } catch (AutosaveException $exception) {
            $binding = $exception->getErrorCode() === 'draft_not_found' && $userState !== null
                ? $this->pendingDrafts($userState->get(self::PENDING))[$id] ?? null
                : null;

            if ($binding === null || $binding['owner_id'] !== $owner) {
                throw $exception;
            }
        }

        return $binding;
    }

    /**
     * Read the drafts kept in the user state, which the session may return as objects.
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

    private function provider(string $context): DraftProvider
    {
        return $this->resolver->resolve($context);
    }
}
