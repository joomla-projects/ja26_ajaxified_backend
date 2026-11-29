<?php

/**
 * @package   Joomla.UnitTest
 * @copyright (C) 2026 Open Source Matters, Inc. <https://www.joomla.org>
 * @license   GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace Joomla\Tests\Unit\Component\Autosave\Administrator;

use Joomla\CMS\Association\AssociationExtensionInterface;
use Joomla\CMS\Autosave\AutosaveServiceInterface;
use Joomla\CMS\Categories\CategoryFactoryInterface;
use Joomla\CMS\Component\Router\RouterFactoryInterface;
use Joomla\CMS\Dispatcher\ComponentDispatcherFactoryInterface;
use Joomla\CMS\Extension\ComponentInterface;
use Joomla\CMS\HTML\Registry;
use Joomla\CMS\MVC\Factory\MVCFactoryInterface;
use Joomla\Database\DatabaseInterface;
use Joomla\DI\Container;
use Joomla\DI\ServiceProviderInterface;
use Joomla\Tests\Unit\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The unchanged native services boot components that declare their draft contexts.
 */
class ComponentRegistrationTest extends UnitTestCase
{
    #[DataProvider('components')]
    public function testNativeServicesBootComponentsThatDeclareTheirContexts(string $name, array $contexts): void
    {
        $option    = 'com_' . strtolower($name);
        $container = new Container();
        $services  = include JPATH_ADMINISTRATOR . '/components/' . $option . '/services/provider.php';
        $this->assertInstanceOf(ServiceProviderInterface::class, $services);
        $services->register($container);

        foreach (
            [ComponentDispatcherFactoryInterface::class, MVCFactoryInterface::class, DatabaseInterface::class,
                CategoryFactoryInterface::class, RouterFactoryInterface::class, AssociationExtensionInterface::class] as $dependency
        ) {
            $container->set($dependency, $this->createStub($dependency));
        }

        $container->set(Registry::class, new Registry());
        $component = $container->get(ComponentInterface::class);
        $this->assertInstanceOf('Joomla\\Component\\' . $name . '\\Administrator\\Extension\\' . $name . 'Component', $component);
        $this->assertInstanceOf(AutosaveServiceInterface::class, $component);
        $this->assertSame($contexts, $component->getAutosaveContexts());
    }

    /**
     * The scope names the request variables that each controller appends to its edit URL in
     * getRedirectToItemAppend(), or the form field of the same name.
     */
    public static function components(): array
    {
        return [
            'Banners'     => ['Banners', ['com_banners.banner' => [], 'com_banners.client' => []]],
            'Categories'  => ['Categories', ['com_categories.category' => ['scope' => ['extension']]]],
            'Contact'     => ['Contact', ['com_contact.contact' => []]],
            'Content'     => ['Content', ['com_content.article' => []]],
            'Fields'      => ['Fields', ['com_fields.field' => ['scope' => ['context']], 'com_fields.group' => ['scope' => ['context']]]],
            'Finder'      => ['Finder', ['com_finder.filter' => []]],
            'Guidedtours' => ['Guidedtours', ['com_guidedtours.tour' => [], 'com_guidedtours.step' => ['scope' => ['tour_id']]]],
            'Languages'   => ['Languages', ['com_languages.language' => []]],
            'Menus'       => ['Menus', ['com_menus.menu' => ['scope' => ['client_id']], 'com_menus.item' => ['scope' => ['client_id', 'menutype']]]],
            'Modules'     => ['Modules', ['com_modules.module' => ['scope' => ['client_id', 'module']]]],
            'Newsfeeds'   => ['Newsfeeds', ['com_newsfeeds.newsfeed' => []]],
            'Redirect'    => ['Redirect', ['com_redirect.link' => []]],
            'Tags'        => ['Tags', ['com_tags.tag' => []]],
            'Templates'   => ['Templates', ['com_templates.style' => []]],
            'Users'       => ['Users', ['com_users.group' => [], 'com_users.level' => [], 'com_users.note' => ['scope' => ['u_id']]]],
            'Workflow'    => ['Workflow', [
                'com_workflow.workflow' => ['scope' => ['extension']],
                // StageModel names its form com_workflow.state.
                'com_workflow.stage'      => ['scope' => ['workflow_id', 'extension'], 'form' => 'com_workflow.state'],
                'com_workflow.transition' => ['scope' => ['workflow_id', 'extension']],
            ]],
        ];
    }
}
