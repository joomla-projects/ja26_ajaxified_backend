<?php

/**
 * @package   Joomla.UnitTest
 * @copyright (C) 2026 Open Source Matters, Inc. <https://www.joomla.org>
 * @license   GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace Joomla\Tests\Unit\Libraries\Cms\Autosave;

use Joomla\CMS\Application\CMSApplication;
use Joomla\CMS\Document\HtmlDocument;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Language;
use Joomla\CMS\WebAsset\WebAssetManager;
use Joomla\CMS\WebAsset\WebAssetRegistry;
use Joomla\Input\Input;

trait DraftPresentationFixture
{
    use NativeReadFixture;

    private mixed $previousApplication;

    private mixed $previousLanguage;

    private mixed $previousDocument;

    private array $previousServer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->installNativeReadFixture();
        $this->previousServer      = $_SERVER;
        $_SERVER['HTTP_HOST']      = 'localhost';
        $_SERVER['REQUEST_URI']    = '/administrator/index.php';
        $_SERVER['SCRIPT_NAME']    = '/administrator/index.php';
        $this->previousApplication = Factory::$application;
        $this->previousLanguage    = Factory::$language;
        $this->previousDocument    = Factory::$document;
        Factory::$document         = null;
        $language                  = new Language('en-GB', false);
        $language->load('plg_system_autosave', JPATH_ADMINISTRATOR);
        Factory::$language = $language;
        $this->installApplication($this->createStub(CMSApplication::class));
    }

    /**
     * Use the given application, of the administrator unless another client is given.
     */
    private function installApplication(CMSApplication $app, string $client = 'administrator'): CMSApplication
    {
        $app->method('getName')->willReturn('draftpresentationtest');
        $app->method('isClient')->willReturnCallback(static fn (string $name): bool => $name === $client);
        $app->method('getClientId')->willReturn(1);
        $app->method('getLanguage')->willReturn(Factory::$language);
        $app->method('getInput')->willReturn(new Input());
        Factory::$application = $app;

        return $app;
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->previousServer;
        \Joomla\CMS\Uri\Uri::reset();
        Factory::$application = $this->previousApplication;
        Factory::$language    = $this->previousLanguage;
        Factory::$document    = $this->previousDocument;
        $this->restoreNativeReadFixture();
        parent::tearDown();
    }

    private static function registerSourceAssetManifests(WebAssetRegistry $registry, array $names): void
    {
        foreach ($names as $name) {
            $registry->addRegistryFile('media_source/' . $name . '/joomla.asset.json');
        }
    }

    private function document(): HtmlDocument
    {
        $registry = new WebAssetRegistry();
        $registry->addRegistryFile('media/plg_system_autosave/joomla.asset.json');

        self::registerSourceAssetManifests($registry, ['system', 'plg_system_autosave']);

        // Core always registers media/vendor/joomla.asset.json, which is only present after a build.
        $manager = new WebAssetManager($registry);
        $manager->registerScript('diff', '');

        return new HtmlDocument(['webAssetManager' => $manager]);
    }
}
