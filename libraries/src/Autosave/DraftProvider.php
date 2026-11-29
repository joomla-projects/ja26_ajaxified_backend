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
use Joomla\CMS\Filter\InputFilter;
use Joomla\CMS\Form\Form;
use Joomla\CMS\MVC\Factory\MVCFactoryInterface;
use Joomla\CMS\MVC\Model\AdminModel;
use Joomla\CMS\Table\Table;
use Joomla\CMS\User\User;
use Joomla\Registry\Registry;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Describes the drafts of an item that an AdminModel saves to a table, e.g. an article.
 *
 * Access follows FormController: an existing item can be drafted only while the controller holds its ID
 * for editing, which FormController::edit() does after allowEdit() and the checkout succeeded.
 *
 * @since  __DEPLOY_VERSION__
 */
final class DraftProvider
{
    /**
     * Table columns that change without the item itself being saved.
     *
     * Nested tables rewrite lft, rgt, level and path when other nodes move.
     *
     * @var    string[]
     * @since  __DEPLOY_VERSION__
     */
    private const VOLATILE_COLUMNS = ['checked_out', 'checked_out_time', 'hits', 'lft', 'rgt', 'level', 'path'];

    /**
     * Constructor.
     *
     * @param   string                   $context      The draft context, e.g. com_content.article.
     * @param   string[]                 $scope        The request variables that tell where a new item belongs, e.g. extension.
     * @param   MVCFactoryInterface      $factory      The MVC factory of the component.
     * @param   CMSApplicationInterface  $application  The administrator application.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function __construct(
        private readonly string $context,
        private readonly array $scope,
        private readonly MVCFactoryInterface $factory,
        private readonly CMSApplicationInterface $application
    ) {
    }

    /**
     * Get the draft context, e.g. com_content.article.
     *
     * @return  string
     *
     * @since   __DEPLOY_VERSION__
     */
    public function getContext(): string
    {
        return $this->context;
    }

    /**
     * Describe the saved item of a form that is displayed for editing and check the user's access to it.
     *
     * A draft stores the whole form, except password and file fields.
     *
     * @param   Form    $form  The prepared edit form.
     * @param   object  $item  The form data, holding the ID of a saved item.
     * @param   User    $user  The current user.
     *
     * @return  array{context: string, target: ?string, scope: array, revision: ?string}
     *
     * @throws  AutosaveException
     *
     * @since   __DEPLOY_VERSION__
     */
    public function describe(Form $form, object $item, User $user): array
    {
        $table  = $this->table();
        $key    = $table->getKeyName();
        $target = empty($item->$key) ? null : (string) $item->$key;
        $scope  = [];

        $this->authorise($user, $target, $this->application instanceof CMSWebApplicationInterface ? $this->application->getUserState($this->editKey()) : []);

        // A saved item is identified by its ID; a new item by where it belongs, e.g. the extension of a category.
        if ($target === null) {
            $input = $this->application->getInput();

            foreach ($this->scope as $name) {
                $scope[$name] = $input->getCmd($name, InputFilter::getInstance()->clean((string) $form->getValue($name, null, ''), 'cmd'));
            }
        }

        return $this->descriptor($table, $target, $scope, $user);
    }

    /**
     * Describe the saved item of a stored draft again and recheck access.
     *
     * @param   array{context: string, target_id: ?string, scope: array}  $binding    The native item identity and scope.
     * @param   User                                                      $user       The current user.
     * @param   Registry|null                                             $userState  The user state read before the request closed the session.
     *
     * @return  array{context: string, target: ?string, scope: array, revision: ?string}
     *
     * @throws  AutosaveException
     *
     * @since   __DEPLOY_VERSION__
     */
    public function read(array $binding, User $user, ?Registry $userState = null): array
    {
        if ($binding['context'] !== $this->context) {
            throw new AutosaveException('scope_conflict', 'The draft context changed.');
        }

        $target = $binding['target_id'];

        if ($target !== null && (!\is_string($target) || preg_match('/^[1-9][0-9]*$/D', $target) !== 1 || (int) $target > 4294967295)) {
            throw new AutosaveException('invalid_target', 'The native record identity is invalid.');
        }

        if ($userState !== null) {
            $held = $userState->get($this->editKey());
        } else {
            $held = $this->application instanceof CMSWebApplicationInterface ? $this->application->getUserState($this->editKey()) : [];
        }

        $this->authorise($user, $target, $held);

        return $this->descriptor($this->table(), $target, $target === null ? $binding['scope'] : [], $user);
    }

    /**
     * Get the table of the item from its model, as FormController::getModel() creates it.
     */
    private function table(): Table
    {
        $model = $this->factory->createModel(substr($this->context, strpos($this->context, '.') + 1), 'Administrator', ['ignore_request' => true]);

        if (!$model instanceof AdminModel) {
            throw new AutosaveException('unsupported_context', 'The native model is unavailable.');
        }

        $table = $model->getTable();

        if (!$table instanceof Table) {
            throw new AutosaveException('unsupported_context', 'The native table is unavailable.');
        }

        return $table;
    }

    /**
     * Describe the item with the revision of its saved row.
     *
     * Every save through the model writes the row, so the revision changes whenever the item is saved,
     * also when only its tags or custom fields changed.
     */
    private function descriptor(Table $table, ?string $target, array $scope, User $user): array
    {
        $revision = null;

        if ($target !== null) {
            if (!$table->load($target)) {
                throw new AutosaveException('target_not_found', 'The native record was not found.');
            }

            $row = [];

            foreach (array_keys($table->getFields()) as $column) {
                if (!\in_array($column, self::VOLATILE_COLUMNS, true)) {
                    $row[$column] = $table->$column;
                }
            }

            ksort($row);

            $revision = hash('sha256', json_encode([$this->context, $target, $scope, $row], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            // Read the checkout without changing it.
            $checkedOut = $table->getColumnAlias('checked_out');

            if (!empty($table->$checkedOut) && (int) $table->$checkedOut !== (int) $user->id) {
                throw new AutosaveException('checkout_conflict', 'The native record is checked out by another user.');
            }
        }

        return [
            'context'  => $this->context,
            'target'   => $target,
            'scope'    => $scope,
            'revision' => $revision,
        ];
    }

    /**
     * Check access as BaseController::checkEditId() does for the edit layout.
     *
     * A new item has no ID to hold, so like its native form it is not checked before FormController saves it.
     *
     * @param   User         $user    The user.
     * @param   string|null  $target  The item ID, or null for a new item.
     * @param   mixed        $held    The IDs that the controller holds for editing.
     */
    private function authorise(User $user, ?string $target, mixed $held): void
    {
        if ((int) $user->id <= 0 || $user->guest) {
            throw new AutosaveException('forbidden', 'Native component access is denied.');
        }

        if ($target !== null && !\in_array((int) $target, array_map('intval', (array) $held), true)) {
            throw new AutosaveException('forbidden', 'The item is not open for editing.');
        }
    }

    /**
     * Get the user state key under which FormController holds the edited IDs, e.g. com_content.edit.article.id.
     */
    private function editKey(): string
    {
        [$option, $name] = explode('.', $this->context, 2);

        return $option . '.edit.' . $name . '.id';
    }
}
