<?php

/**
 * @package     Joomla.IntegrationTest
 * @copyright   (C) 2026 Open Source Matters, Inc. <https://www.joomla.org>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace Joomla\Tests\Integration\Libraries\Cms\Autosave;

use Joomla\CMS\Application\CMSApplication;
use Joomla\CMS\Autosave\DraftProvider;
use Joomla\CMS\Autosave\DraftService;
use Joomla\CMS\Autosave\DraftView;
use Joomla\CMS\Event\Application\AfterDispatchEvent;
use Joomla\CMS\Event\Model\PrepareFormEvent;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\Form;
use Joomla\CMS\MVC\Factory\MVCFactoryInterface;
use Joomla\CMS\MVC\Model\AdminModel;
use Joomla\CMS\User\User;
use Joomla\Input\Input;
use Joomla\Plugin\System\Autosave\Extension\Autosave;
use Joomla\Registry\Registry;
use Joomla\Tests\Integration\IntegrationTestCase;
use Joomla\Tests\Unit\Libraries\Cms\Autosave\DraftRowFixture;
use Joomla\Tests\Unit\Libraries\Cms\Autosave\Stub\ResolverTestCapableComponent;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;

/**
 * Draft controls and configuration for the native edit form of a request.
 */
class DraftPresentationTest extends IntegrationTestCase implements \Joomla\Tests\Integration\DBTestInterface
{
    use \Joomla\Tests\Unit\Libraries\Cms\Autosave\DraftPresentationFixture;

    use \Joomla\Tests\Integration\Libraries\Cms\Autosave\DraftDatabaseFixture;

    use DraftRowFixture;

    private \Joomla\Database\DatabaseInterface $db;

    #[DataProvider('storageAvailability')]
    public function testConfigurationOpensOnlyMetadataAndKeepsNativeErrorValues(bool $available, int $interval, int $expectedInterval): void
    {
        $this->db = $this->getDBDriver();
        $this->initializeStore();
        $item        = (object) ['id' => 42, 'title' => 'Canonical value', 'checked_out' => 0];
        $application = $this->createStub(CMSApplication::class);
        $application->method('getName')->willReturn('draftviewtest');
        $application->method('isClient')->willReturnCallback(static fn (string $client): bool => $client === 'administrator');
        $application->method('getClientId')->willReturn(1);
        $application->method('getInput')->willReturn(new Input());
        $application->method('getLanguage')->willReturn(Factory::getLanguage());
        $application->method('getUserState')->willReturnCallback(self::heldForEditing(...));
        $session = new Registry();
        $application->method('setUserState')->willReturnCallback(static fn (string $key, $value) => $session->set($key, $value));
        $application->method('bootComponent')->willReturn($this->component(['com_workflow.transition' => ['scope' => ['workflow_id', 'extension']]], $item, !$available));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($available ? $this->never() : $this->once())->method('warning')
            ->with('Optional draft form setup failed.', ['exception_class' => \RuntimeException::class]);

        $application->method('getLogger')->willReturn($logger);
        Factory::$application = $application;
        $user                 = $this->user('Asia/Kolkata');
        $form                 = new Form('com_workflow.transition', ['control' => 'jform']);
        $form->load('<form><fieldset><field name="title" type="text"/></fieldset></form>');
        $form->bind(['title' => 'Native validation-error value']);
        $revision = $available ? DraftProvider::resolve($application, 'com_workflow.transition')->describe($form, $item, $user)['revision'] : null;
        $helper   = new DraftView(new DraftService($application, $this->store));
        Factory::getContainer()->set('DraftviewtestRouter', new \Joomla\CMS\Router\Router());
        $document = $this->document();
        $application->method('getDocument')->willReturn($document);

        $helper->configure($application, $document, $user, 'com_workflow.transition', $form, $item, $interval);

        $configuration = $document->getScriptOptions('plg_system_autosave');
        $this->assertSame($expectedInterval, $configuration['interval']);
        $this->assertSame($available, $configuration['available']);
        $this->assertSame('transition.reload', $configuration['reloadTask']);
        $this->assertSame('Native validation-error value', $form->getValue('title'));
        $this->assertStringNotContainsString('Canonical value', json_encode($configuration));
        $this->assertStringNotContainsString('Native validation-error value', json_encode($configuration));

        if ($available) {
            // Joomla formats the dates of drafts on the server, so the script needs no language or time zone.
            $this->assertArrayNotHasKey('timeZone', $configuration);
            $this->assertArrayNotHasKey('locale', $configuration);
            // Showing the form stores no draft; the session keeps it until the form keeps values.
            $this->assertSame(0, (int) $this->db->setQuery('SELECT COUNT(*) FROM #__autosave_drafts')->loadResult());
            $pending = json_decode(json_encode($session->get(DraftService::PENDING)), true);
            $this->assertSame([$configuration['draftId']], array_keys($pending));
            $this->assertSame($revision, $pending[$configuration['draftId']]['baseline_revision']);
            $this->assertSame(7, $pending[$configuration['draftId']]['owner_id']);
        } else {
            $this->assertSame('service_unavailable', $configuration['errorCode']);
        }
    }

    public static function storageAvailability(): array
    {
        return [[true, 45, 45000], [false, 45, 45000], [true, 0, 5000], [true, 900, 300000]];
    }

    #[DataProvider('editForms')]
    public function testThePluginPlacesControlsBeforeEveryNativeEditForm(string $context, string $formName, string $layout): void
    {
        $this->db = $this->getDBDriver();
        $this->initializeStore();
        [$option, $view]           = explode('.', $context);
        [$app, $document, $plugin] = $this->request(['option' => $option, 'view' => $view, 'layout' => $layout]);
        $app->method('bootComponent')->willReturn($this->component([$context => []], (object) ['id' => 42, 'title' => 'Saved', 'checked_out' => 0]));
        $native = '<form action="index.php?option=' . $option . '" method="post" name="adminForm" id="item-form"></form>';
        $document->setBuffer($native, 'component');

        $plugin->onContentPrepareForm(new PrepareFormEvent('onContentPrepareForm', ['subject' => $this->form($formName), 'data' => ['id' => 42]]));
        $plugin->onAfterDispatch(new AfterDispatchEvent('onAfterDispatch', ['subject' => $app]));

        $this->assertStringStartsWith('<div id="' . DraftView::CONTROLS_ID . '"', $document->getBuffer('component'));
        $this->assertStringEndsWith($native, $document->getBuffer('component'));
        $options = $document->getScriptOptions('plg_system_autosave');
        $this->assertTrue($options['available']);
        $this->assertSame($context, $options['context']);
        $this->assertSame(DraftView::FORM_NAME, $options['formId']);
        $this->assertSame($view . '.reload', $options['reloadTask']);
        $this->assertContains($view . '.apply', $options['saveTasks']);
        $this->assertContains('plg_system_autosave.draft-form', array_keys($document->getWebAssetManager()->getAssets('script', true)));
        $this->assertSame([], $this->db->setQuery('SELECT context FROM #__autosave_drafts')->loadAssocList(), 'Showing a form stores no draft.');
    }

    /**
     * The status is shown in the page toolbar, which stays in sight while the form scrolls. A page without the
     * toolbar module, as a modal edit layout, shows it with the controls above the form.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[DataProvider('statusPlacements')]
    public function testTheStatusIsShownInThePageToolbar(bool $toolbar, string $tmpl, bool $inToolbar): void
    {
        $this->db = $this->getDBDriver();
        $this->initializeStore();
        [$app, $document, $plugin] = $this->request(['option' => 'com_content', 'view' => 'article', 'layout' => 'edit', 'tmpl' => $tmpl]);
        $app->method('bootComponent')->willReturn($this->component(['com_content.article' => []], (object) ['id' => 42, 'title' => 'Saved', 'checked_out' => 0]));
        $document->setBuffer('<form name="adminForm" id="item-form"></form>', 'component');

        // The view builds the page toolbar during dispatch; the toolbar module renders it afterwards.
        if ($toolbar) {
            $document->getToolbar('toolbar')->apply('article.apply');
            $document->getToolbar('toolbar')->cancel('article.cancel');
            $document->getToolbar('toolbar')->inlinehelp();
            $document->getToolbar('toolbar')->help('Articles:_Edit');
        }

        $plugin->onContentPrepareForm(new PrepareFormEvent('onContentPrepareForm', ['subject' => $this->form('com_content.article'), 'data' => ['id' => 42]]));
        $plugin->onAfterDispatch(new AfterDispatchEvent('onAfterDispatch', ['subject' => $app]));

        $status   = 'id="' . DraftView::CONTROLS_ID . '-status"';
        $rendered = $toolbar ? $document->getToolbar('toolbar')->render() : '';
        $this->assertSame($inToolbar, str_contains($rendered, $status));
        $this->assertSame(!$inToolbar, str_contains($document->getBuffer('component'), $status));

        if ($inToolbar) {
            // The status ends the action buttons, before the help buttons that the toolbar aligns to the right.
            $this->assertGreaterThan(strpos($rendered, 'id="toolbar-cancel"'), strpos($rendered, $status));
            $this->assertLessThan(strpos($rendered, 'id="toolbar-inlinehelp"'), strpos($rendered, $status));
            $this->assertLessThan(strpos($rendered, 'id="toolbar-help"'), strpos($rendered, 'id="toolbar-inlinehelp"'));
        }
    }

    public static function statusPlacements(): array
    {
        return [
            'edit page with toolbar' => [true, '', true],
            'page without toolbar'   => [false, '', false],
            'modal edit layout'      => [true, 'component', false],
        ];
    }

    /**
     * Each context with the name its model gives the edit form.
     */
    public static function editForms(): array
    {
        $forms = [
            'com_banners.banner'      => 'com_banners.banner', 'com_banners.client' => 'com_banners.client',
            'com_contact.contact'     => 'com_contact.contact',
            'com_content.article'     => 'com_content.article', 'com_fields.field' => 'com_fields.field.com_content.article',
            'com_fields.group'        => 'com_fields.group.com_content.article', 'com_finder.filter' => 'com_finder.filter',
            'com_guidedtours.step'    => 'com_guidedtours.step', 'com_guidedtours.tour' => 'com_guidedtours.tour',
            'com_languages.language'  => 'com_languages.language', 'com_menus.item' => 'com_menus.item',
            'com_menus.menu'          => 'com_menus.menu', 'com_modules.module' => 'com_modules.module',
            'com_newsfeeds.newsfeed'  => 'com_newsfeeds.newsfeed', 'com_plugins.plugin' => 'com_plugins.plugin',
            'com_privacy.request'     => 'com_privacy.request', 'com_redirect.link' => 'com_redirect.link',
            'com_scheduler.task'      => 'com_scheduler.task',
            'com_tags.tag'            => 'com_tags.tag', 'com_templates.style' => 'com_templates.style',
            'com_users.group'         => 'com_users.group', 'com_users.level' => 'com_users.level',
            'com_users.note'          => 'com_users.note',
            'com_workflow.transition' => 'com_workflow.transition', 'com_workflow.workflow' => 'com_workflow.workflow',
        ];
        $cases = [];

        foreach ($forms as $context => $form) {
            $cases[$context] = [$context, $form, 'edit'];
        }

        $cases['com_content.article modal'] = ['com_content.article', 'com_content.article', 'modal'];

        return $cases;
    }

    #[DataProvider('otherRequests')]
    public function testOtherRequestsAndFormsGetNoControls(array $request, string $form, string $client = 'administrator'): void
    {
        $this->db = $this->getDBDriver();
        $this->initializeStore();
        $this->installApplication($this->createStub(CMSApplication::class), $client);
        [$app, $document, $plugin] = $this->request($request);
        $app->method('bootComponent')->willReturn($this->component(['com_content.article' => []], (object) ['id' => 42]));
        $document->setBuffer('native', 'component');

        $plugin->onContentPrepareForm(new PrepareFormEvent('onContentPrepareForm', ['subject' => new Form($form), 'data' => []]));
        $plugin->onAfterDispatch(new AfterDispatchEvent('onAfterDispatch', ['subject' => $app]));

        $this->assertSame('native', $document->getBuffer('component'));
        $this->assertSame([], $document->getScriptOptions('plg_system_autosave'));
        $this->assertSame(0, (int) $this->db->setQuery('SELECT COUNT(*) FROM #__autosave_drafts')->loadResult());
    }

    public static function otherRequests(): array
    {
        $edit = ['option' => 'com_content', 'view' => 'article', 'layout' => 'edit'];

        return [
            'site'               => [$edit, 'com_content.article', 'site'],
            'save request'       => [$edit + ['task' => 'article.apply'], 'com_content.article'],
            'pagebreak layout'   => [['layout' => 'pagebreak'] + $edit, 'com_content.article'],
            'modalreturn layout' => [['layout' => 'modalreturn'] + $edit, 'com_content.article'],
            'list view'          => [['view' => 'articles'] + $edit, 'com_content.articles.filter'],
            'form of other item' => [$edit, 'com_users.note'],
        ];
    }

    /**
     * An edit form as a model loads it; core Form rejects a form without XML.
     */
    private function form(string $name): Form
    {
        $form = new Form($name, ['control' => 'jform']);
        $form->load('<form><fieldset><field name="title" type="text"/></fieldset></form>');

        return $form;
    }

    /**
     * The user state of a session in which FormController holds record 42 for editing.
     */
    private static function heldForEditing(string $key, mixed $default = null): mixed
    {
        return str_contains($key, '.edit.') && str_ends_with($key, '.id') ? [42] : $default;
    }

    /**
     * A component whose model loads the given item from its table, as FormController::getModel() creates it.
     */
    private function component(array $contexts, object $item, bool $failing = false): ResolverTestCapableComponent
    {
        $model = $this->createStub(AdminModel::class);
        $model->method('getTable')->willReturnCallback(fn () => $failing ? throw new \RuntimeException('Storage unavailable') : $this->row($item));
        $factory = $this->createStub(MVCFactoryInterface::class);
        $factory->method('createModel')->willReturn($model);

        return new ResolverTestCapableComponent($contexts, $factory);
    }

    /**
     * An administrator request with the plugin listening to it.
     */
    private function request(array $request): array
    {
        $app = Factory::getApplication();

        foreach ($request as $name => $value) {
            $app->getInput()->set($name, $value);
        }

        $app->method('getIdentity')->willReturn($this->user('UTC'));
        $app->method('getUserState')->willReturnCallback(self::heldForEditing(...));
        $app->method('getTemplate')->willReturnCallback(
            static fn ($params = false) => $params ? (object) ['template' => 'atum', 'parent' => '', 'params' => new \Joomla\Registry\Registry()] : 'atum'
        );
        Factory::getContainer()->set('DraftpresentationtestRouter', new \Joomla\CMS\Router\Router());
        $document = $this->document();
        $app->method('getDocument')->willReturn($document);
        Factory::$document = $document;
        $plugin            = new Autosave(['params' => '{}']);
        $plugin->setApplication($app);
        $plugin->setDatabase($this->db);

        return [$app, $document, $plugin];
    }

    private function user(string $timeZone): User
    {
        $user        = $this->createStub(User::class);
        $user->id    = 7;
        $user->guest = false;
        $user->method('authorise')->willReturn(true);
        $user->method('getParam')->willReturn('UTC');
        $user->method('getTimezone')->willReturn(new \DateTimeZone($timeZone));

        return $user;
    }
}
