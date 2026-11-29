<?php

/**
 * @package     Joomla.UnitTest
 * @copyright   (C) 2026 Open Source Matters, Inc. <https://www.joomla.org>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace Joomla\Tests\Unit\Plugin\System\Autosave\Extension;

use Joomla\CMS\Application\CMSApplication;
use Joomla\CMS\Autosave\DraftView;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Component\ComponentRecord;
use Joomla\CMS\Dispatcher\ComponentDispatcherFactoryInterface;
use Joomla\CMS\Document\HtmlDocument;
use Joomla\CMS\Event\Application\AfterDispatchEvent;
use Joomla\CMS\Event\Model\PrepareFormEvent;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\Form;
use Joomla\CMS\Language\Language;
use Joomla\CMS\MVC\Factory\MVCFactoryInterface;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\CMS\User\User;
use Joomla\CMS\WebAsset\WebAssetManager;
use Joomla\CMS\WebAsset\WebAssetRegistry;
use Joomla\Component\Content\Administrator\Extension\ContentComponent;
use Joomla\Component\Workflow\Administrator\Extension\WorkflowComponent;
use Joomla\Database\DatabaseInterface;
use Joomla\Input\Input;
use Joomla\Plugin\System\Autosave\Extension\Autosave;
use Joomla\Tests\Unit\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;

/** The plugin places the draft controls before the native edit form that the request displays. */
class AutosaveControlsTest extends UnitTestCase
{
    private const FORM = '<form action="index.php" method="post" name="adminForm" id="item-form"></form>';

    private mixed $previousApplication;
    private mixed $previousLanguage;
    private mixed $previousDocument;
    private mixed $previousPlugins;
    private mixed $previousComponents;
    private HtmlDocument $document;

    protected function setUp(): void
    {
        parent::setUp();
        $plugins                   = new \ReflectionProperty(PluginHelper::class, 'plugins');
        $this->previousPlugins     = $plugins->getValue();
        $this->previousApplication = Factory::$application;
        $this->previousLanguage    = Factory::$language;
        $this->previousDocument    = Factory::$document;
        $plugins->setValue(null, [(object) ['type' => 'system', 'name' => 'autosave', 'params' => '{}', 'id' => 1]]);
        // The toolbar layouts check that the component of the request is enabled, which a request has loaded.
        $components               = new \ReflectionProperty(ComponentHelper::class, 'components');
        $this->previousComponents = $components->getValue();
        $components->setValue(null, [
            'com_content'  => new ComponentRecord(['option' => 'com_content', 'enabled' => 1]),
            'com_workflow' => new ComponentRecord(['option' => 'com_workflow', 'enabled' => 1]),
        ]);
        $language = new Language('en-GB', false);
        $language->load('plg_system_autosave', JPATH_ADMINISTRATOR);
        Factory::$language = $language;

        $registry = new WebAssetRegistry();
        $registry->addRegistryFile('media_source/system/joomla.asset.json');
        $registry->addRegistryFile('media_source/plg_system_autosave/joomla.asset.json');
        $assets = new WebAssetManager($registry);
        // Core always registers media/vendor/joomla.asset.json, which is only present after a build.
        $assets->registerScript('diff', '');
        $this->document = new HtmlDocument(['webAssetManager' => $assets]);
        $this->document->setBuffer(self::FORM, 'component');
        Factory::$document = $this->document;
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(PluginHelper::class, 'plugins'))->setValue(null, $this->previousPlugins);
        (new \ReflectionProperty(ComponentHelper::class, 'components'))->setValue(null, $this->previousComponents);
        Factory::$application = $this->previousApplication;
        Factory::$language    = $this->previousLanguage;
        Factory::$document    = $this->previousDocument;
        parent::tearDown();
    }

    public function testEditLayoutGetsTheControlsBeforeItsUnchangedForm(): void
    {
        [$plugin, $app] = $this->plugin(['option' => 'com_content', 'view' => 'article', 'layout' => 'edit', 'id' => 0]);

        $plugin->onContentPrepareForm(new PrepareFormEvent('onContentPrepareForm', ['subject' => new Form('com_content.article'), 'data' => (object) ['id' => 0]]));
        $plugin->onAfterDispatch(new AfterDispatchEvent('onAfterDispatch', ['subject' => $app]));

        $buffer = $this->document->getBuffer('component');
        $this->assertStringStartsWith('<div id="' . DraftView::CONTROLS_ID . '"', $buffer);
        $this->assertStringEndsWith(self::FORM, $buffer, 'The native form is left as the component rendered it.');

        $configuration = $this->document->getScriptOptions('plg_system_autosave');
        $this->assertSame(DraftView::FORM_NAME, $configuration['formId']);
        $this->assertSame('article.reload', $configuration['reloadTask']);
        $this->assertContains('article.apply', $configuration['saveTasks']);
        $this->assertContains('article.save2copy', $configuration['saveTasks']);
    }

    #[DataProvider('otherRequests')]
    public function testOtherRequestsAndFormsGetNoControls(array $request, string $form, string $client = 'administrator'): void
    {
        [$plugin, $app] = $this->plugin($request, $client);

        $plugin->onContentPrepareForm(new PrepareFormEvent('onContentPrepareForm', ['subject' => new Form($form), 'data' => []]));
        $plugin->onAfterDispatch(new AfterDispatchEvent('onAfterDispatch', ['subject' => $app]));

        $this->assertSame(self::FORM, $this->document->getBuffer('component'));
    }

    public static function otherRequests(): array
    {
        $edit = ['option' => 'com_content', 'view' => 'article', 'layout' => 'edit'];

        return [
            'site'               => [$edit, 'com_content.article', 'site'],
            'save request'       => [$edit + ['task' => 'article.apply'], 'com_content.article'],
            'list layout'        => [['layout' => 'default'] + $edit, 'com_content.article'],
            'list view'          => [['view' => 'articles'] + $edit, 'com_content.articles.filter'],
            'form of other item' => [$edit, 'com_users.note'],
            'stage context name' => [['option' => 'com_workflow', 'view' => 'stage', 'layout' => 'edit'], 'com_workflow.stage'],
        ];
    }

    public function testStageFormIsFoundByTheNameItsModelGivesIt(): void
    {
        [$plugin, $app] = $this->plugin(['option' => 'com_workflow', 'view' => 'stage', 'layout' => 'edit']);

        $plugin->onContentPrepareForm(new PrepareFormEvent('onContentPrepareForm', ['subject' => new Form('com_workflow.state'), 'data' => []]));
        $plugin->onAfterDispatch(new AfterDispatchEvent('onAfterDispatch', ['subject' => $app]));

        $this->assertStringStartsWith('<div id="' . DraftView::CONTROLS_ID . '"', $this->document->getBuffer('component'));
    }

    private function plugin(array $request, string $client = 'administrator'): array
    {
        $user     = new User();
        $user->id = 7;
        $app      = $this->createStub(CMSApplication::class);
        $app->method('isClient')->willReturnCallback(static fn (string $name): bool => $name === $client);
        $app->method('getInput')->willReturn(new Input($request));
        $app->method('getDocument')->willReturn($this->document);
        $app->method('getIdentity')->willReturn($user);
        $app->method('getLanguage')->willReturn(Factory::$language);
        $app->method('getTemplate')->willReturn((object) ['template' => 'atum', 'parent' => '']);
        $app->method('getLogger')->willReturn($this->createStub(LoggerInterface::class));
        $app->method('bootComponent')->willReturnCallback(function (string $option) {
            $class     = $option === 'com_workflow' ? WorkflowComponent::class : ContentComponent::class;
            $component = new $class($this->createStub(ComponentDispatcherFactoryInterface::class));
            $component->setMVCFactory($this->createStub(MVCFactoryInterface::class));

            return $component;
        });
        Factory::$application = $app;

        $plugin = new Autosave(['params' => '{}']);
        $plugin->setApplication($app);
        $plugin->setDatabase($this->createStub(DatabaseInterface::class));

        return [$plugin, $app];
    }
}
