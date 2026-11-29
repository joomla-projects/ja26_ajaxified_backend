<?php

/**
 * @package Joomla.UnitTest
 * @copyright (C) 2026 Open Source Matters, Inc. <https://www.joomla.org>
 * @license GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace Joomla\Tests\Unit\Component\Autosave\Administrator;

use Joomla\CMS\Application\CMSApplication;
use Joomla\CMS\Autosave\AutosaveException;
use Joomla\CMS\Autosave\DraftProvider;
use Joomla\CMS\Dispatcher\ComponentDispatcherFactoryInterface;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\Form;
use Joomla\CMS\Language\Language;
use Joomla\CMS\MVC\Factory\MVCFactoryInterface;
use Joomla\CMS\Table\Table;
use Joomla\CMS\User\User;
use Joomla\Input\Input;
use Joomla\Registry\Registry;
use Joomla\Tests\Unit\Libraries\Cms\Autosave\DraftRowFixture;
use Joomla\Tests\Unit\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The default provider describes every native item that an AdminModel saves to a table.
 */
class NativeContextDraftTest extends UnitTestCase
{
    use DraftRowFixture;

    private mixed $previousApplication;
    private mixed $previousLanguage;
    private array $held = [];
    private Input $input;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousApplication = Factory::$application;
        $this->previousLanguage    = Factory::$language;
        Factory::$language         = new Language('en-GB', false);
        $this->input               = new Input();
    }

    protected function tearDown(): void
    {
        Factory::$application = $this->previousApplication;
        Factory::$language    = $this->previousLanguage;
        parent::tearDown();
    }

    #[DataProvider('allContexts')]
    public function testRevisionFollowsTheSavedRow(string $component, string $entity, string $first): void
    {
        [$provider, $form, $item, $row] = $this->fixture($component, $entity);
        $descriptor                     = $provider->describe($form, $item, $this->user());

        $this->assertSame($component . '.' . strtolower($entity), $descriptor['context']);
        $this->assertSame('42', $descriptor['target']);
        $this->assertSame([], $descriptor['scope'], 'A saved item is identified by its ID.');
        $this->assertNotNull($descriptor['revision']);

        foreach (['lft', 'rgt', 'hits', 'checked_out_time'] as $name) {
            $row->$name = 'changed without a save';
        }

        $this->assertSame($descriptor['revision'], $provider->describe($form, $item, $this->user())['revision']);

        $row->$first = 'Saved by another user';

        $this->assertNotSame($descriptor['revision'], $provider->describe($form, $item, $this->user())['revision']);
    }

    #[DataProvider('allContexts')]
    public function testOnlyAnItemHeldForEditingCanBeDrafted(string $component, string $entity, string $first): void
    {
        [$provider, $form, $item] = $this->fixture($component, $entity);
        $context                  = $component . '.' . strtolower($entity);
        $editKey                  = $component . '.edit.' . strtolower($entity) . '.id';

        $this->held = [];
        $this->assertForbidden(fn () => $provider->describe($form, $item, $this->user()));

        $this->held = [$editKey => [42]];
        $this->assertSame('42', $provider->describe($form, $item, $this->user())['target']);

        // The endpoint reads the user state before it closes the session.
        $binding    = ['context' => $context, 'target_id' => '42', 'scope' => []];
        $this->held = [];
        $this->assertSame('42', $provider->read($binding, $this->user(), new Registry([$component => ['edit' => [strtolower($entity) => ['id' => [42]]]]]))['target']);
        $this->assertForbidden(fn () => $provider->read($binding, $this->user(), new Registry()));
    }

    #[DataProvider('allContexts')]
    public function testCheckoutByAnotherUserIsAConflict(string $component, string $entity, string $first): void
    {
        [$provider, $form, $item, $row] = $this->fixture($component, $entity);
        $row->checked_out               = 99;

        try {
            $provider->describe($form, $item, $this->user());
            $this->fail('A record checked out by another user admitted a draft.');
        } catch (AutosaveException $exception) {
            $this->assertSame('checkout_conflict', $exception->getErrorCode());
        }

        $row->checked_out = 7;
        $this->assertSame('42', $provider->describe($form, $item, $this->user())['target']);
    }

    #[DataProvider('allContexts')]
    public function testNewItemIsScopedByWhereItBelongs(string $component, string $entity, string $first): void
    {
        [$provider, $form, $item, , $scope] = $this->fixture($component, $entity);
        $item->id                           = $item->lang_id = $item->filter_id = 0;

        foreach ($scope as $name) {
            $this->input->set($name, 'request-' . $name);
        }

        $created = $provider->describe($form, $item, $this->user());

        $this->assertNull($created['target']);
        $this->assertNull($created['revision']);
        $this->assertSame(array_combine($scope, array_map(static fn ($name) => 'request-' . $name, $scope)) ?: [], $created['scope']);

        // A draft of a creation keeps the scope it was opened with.
        $read = $provider->read(['context' => $created['context'], 'target_id' => null, 'scope' => $created['scope']], $this->user(), new Registry());
        $this->assertSame($created['scope'], $read['scope']);
        $this->assertNull($read['revision']);
    }

    public function testModuleTypeOfANewModuleComesFromItsForm(): void
    {
        [$provider, $form, $item] = $this->fixture('com_modules', 'Module');
        $item->id                 = 0;
        $form->bind(['module' => 'mod_custom', 'client_id' => 0]);
        $this->input->set('client_id', '0');

        $this->assertSame(['client_id' => '0', 'module' => 'mod_custom'], $provider->describe($form, $item, $this->user())['scope']);
    }

    #[DataProvider('allContexts')]
    public function testMalformedIdentityCannotReachTheNativeModel(string $component, string $entity, string $first): void
    {
        [$provider] = $this->fixture($component, $entity, false);

        foreach (['0', '-1', '01', ' 1', '1.0', 'foreign', '4294967296'] as $target) {
            try {
                $provider->read(['context' => $provider->getContext(), 'target_id' => $target, 'scope' => []], $this->user(), new Registry());
                $this->fail('An invalid native identity was accepted.');
            } catch (AutosaveException $exception) {
                $this->assertSame('invalid_target', $exception->getErrorCode());
            }
        }

        try {
            $provider->read(['context' => 'com_example.other', 'target_id' => '42', 'scope' => []], $this->user(), new Registry());
            $this->fail('A draft of another context was read.');
        } catch (AutosaveException $exception) {
            $this->assertSame('scope_conflict', $exception->getErrorCode());
        }
    }

    public function testGuestsCannotDraft(): void
    {
        [$provider, $form, $item] = $this->fixture('com_content', 'Article');
        $guest                    = $this->user();
        $guest->guest             = true;

        $this->assertForbidden(fn () => $provider->describe($form, $item, $guest));
    }

    /**
     * Every core context declares the options of the component that saves it.
     */
    public static function allContexts(): array
    {
        $cases = [];

        foreach (array_merge([['com_content', 'Article', 'title'], ['com_categories', 'Category', 'title']], self::contexts()) as [$component, $entity, $first]) {
            $cases[$component . '.' . strtolower($entity)] = [$component, $entity, $first];
        }

        return $cases;
    }

    public static function contexts(): array
    {
        return [
            ['com_banners', 'Banner', 'name'],
            ['com_banners', 'Client', 'name'],
            ['com_contact', 'Contact', 'name'],
            ['com_fields', 'Field', 'title'],
            ['com_fields', 'Group', 'title'],
            ['com_finder', 'Filter', 'title'],
            ['com_guidedtours', 'Tour', 'title'],
            ['com_guidedtours', 'Step', 'title'],
            ['com_languages', 'Language', 'title'],
            ['com_menus', 'Item', 'title'],
            ['com_menus', 'Menu', 'title'],
            ['com_modules', 'Module', 'title'],
            ['com_newsfeeds', 'Newsfeed', 'name'],
            ['com_redirect', 'Link', 'old_url'],
            ['com_tags', 'Tag', 'title'],
            ['com_templates', 'Style', 'title'],
            ['com_users', 'Group', 'title'],
            ['com_users', 'Level', 'title'],
            ['com_users', 'Note', 'subject'],
            ['com_workflow', 'Workflow', 'title'],
            ['com_workflow', 'Stage', 'title'],
            ['com_workflow', 'Transition', 'title'],
        ];
    }

    private function fixture(string $component, string $entity, bool $model = true): array
    {
        $name    = strtolower($entity);
        $context = $component . '.' . $name;
        $prefix  = 'Joomla\\Component\\' . ucfirst(substr($component, 4)) . '\\Administrator\\';
        $key     = $entity === 'Language' ? 'lang_id' : ($entity === 'Filter' ? 'filter_id' : 'id');

        $this->held = [$component . '.edit.' . $name . '.id' => [42]];
        $app        = $this->createStub(CMSApplication::class);
        $app->method('getInput')->willReturn($this->input);
        $app->method('getUserState')->willReturnCallback(fn ($stateKey, $default = null) => $this->held[$stateKey] ?? $default);
        Factory::$application = $app;

        $item = (object) ['id' => 42, 'lang_id' => 42, 'filter_id' => 42, 'title' => 'Canonical', 'name' => 'Canonical',
            'subject'          => 'Canonical', 'old_url' => 'https://example.org/old', 'catid' => 3, 'user_id' => 7,
            'context'          => 'com_content.article', 'extension' => 'com_content.article', 'menutype' => 'mainmenu',
            'client_id'        => 0, 'module' => 'mod_custom', 'created_by' => 7, 'checked_out' => 0, 'parent_id' => 1,
            'modified'         => '2026-10-13 00:00:00'];
        $row = $this->row($item, $key);

        $native = $this->createMock($prefix . 'Model\\' . $entity . 'Model');
        $native->expects($this->never())->method('save');
        $native->expects($this->never())->method('validate');
        $native->method('getTable')->willReturn($row);
        $factory = $this->createMock(MVCFactoryInterface::class);
        $factory->expects($model ? $this->atLeastOnce() : $this->never())->method('createModel')
            ->with($name, 'Administrator', ['ignore_request' => true])->willReturn($native);

        $form = new Form($context, ['control' => 'jform']);
        $form->load('<form><field name="module" type="hidden"/><field name="client_id" type="hidden"/></form>');

        $componentClass = $prefix . 'Extension\\' . ucfirst(substr($component, 4)) . 'Component';
        $options        = (new $componentClass($this->createStub(ComponentDispatcherFactoryInterface::class)))->getAutosaveContexts()[$context];
        $scope          = $options['scope'] ?? [];

        return [new DraftProvider($context, $scope, $factory, $app), $form, $item, $row, $scope];
    }

    private function user(): User
    {
        $user        = new User();
        $user->id    = 7;
        $user->guest = false;

        return $user;
    }

    private function assertForbidden(callable $call): void
    {
        try {
            $call();
            $this->fail('Drafting was not denied.');
        } catch (AutosaveException $exception) {
            $this->assertSame('forbidden', $exception->getErrorCode());
        }
    }
}
