<?php

/**
 * @package     Joomla.UnitTest
 * @copyright   (C) 2026 Open Source Matters, Inc. <https://www.joomla.org>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace Joomla\Tests\Unit\Plugin\System\Autosave\Extension;

use Joomla\CMS\Application\CMSApplication;
use Joomla\CMS\Autosave\AutosaveException;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Component\ComponentRecord;
use Joomla\CMS\Event\Model\AfterSaveEvent;
use Joomla\CMS\MVC\Factory\MVCFactoryInterface;
use Joomla\CMS\Table\Table;
use Joomla\CMS\User\User;
use Joomla\Database\DatabaseInterface;
use Joomla\Input\Input;
use Joomla\Plugin\System\Autosave\Extension\Autosave;
use Joomla\Tests\Unit\Libraries\Cms\Autosave\Stub\ResolverTestCapableComponent;
use Joomla\Tests\Unit\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;

/** Native save events clear drafts only for the form the request saved, and never fail the save. */
class AutosaveSaveEventTest extends UnitTestCase
{
    private const CONTEXTS = ['com_content.article' => [], 'com_modules.module' => [], 'com_users.group' => []];

    private mixed $previousComponents;

    protected function setUp(): void
    {
        parent::setUp();
        $components               = new \ReflectionProperty(ComponentHelper::class, 'components');
        $this->previousComponents = $components->getValue();
        $components->setValue(null, array_map(
            static fn (string $option): ComponentRecord => new ComponentRecord(['option' => $option, 'enabled' => 1]),
            ['com_content' => 'com_content', 'com_modules' => 'com_modules', 'com_users' => 'com_users']
        ));
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(ComponentHelper::class, 'components'))->setValue(null, $this->previousComponents);
        parent::tearDown();
    }

    #[DataProvider('unrelatedSaves')]
    public function testUnrelatedSavesDoNotTouchTheDrafts(string $client, string $task, string $context, bool $table): void
    {
        $db = $this->createMock(DatabaseInterface::class);
        $db->expects($this->never())->method($this->anything());

        $this->plugin($client, $task, $db)->onContentAfterSave($this->event('onContentAfterSave', $context, $table));
    }

    public static function unrelatedSaves(): array
    {
        return [
            'site client'           => ['site', 'article.apply', 'com_content.article', true],
            'no task'               => ['administrator', '', 'com_content.article', true],
            'task without its item' => ['administrator', 'apply', 'com_content.article', true],
            'another saved item'    => ['administrator', 'article.apply', 'com_categories.category', true],
            'not a save task'       => ['administrator', 'article.publish', 'com_content.article', true],
            'no saved table'        => ['administrator', 'article.apply', 'com_content.article', false],
        ];
    }

    #[DataProvider('handlers')]
    public function testFailuresKeepTheNativeSaveAndLogOnlyTheExceptionClass(string $handler, string $context): void
    {
        [$option, $name] = explode('.', $context);
        $db              = $this->createStub(DatabaseInterface::class);
        $db->method('createQuery')->willThrowException(new \RuntimeException('Private SQL, request and credentials'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')
            ->with('Optional draft reconciliation failed.', ['exception_class' => \RuntimeException::class]);

        $this->plugin('administrator', $name . '.apply', $db, $logger, $option)->$handler($this->event($handler, $context, true));
    }

    public static function handlers(): array
    {
        return [
            ['onContentAfterSave', 'com_content.article'],
            ['onExtensionAfterSave', 'com_modules.module'],
            ['onUserAfterSaveGroup', 'com_users.group'],
        ];
    }

    /**
     * A manual save is the source of truth, so it clears the drafts of the saved item even without draft metadata.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testSavesWithoutDraftMetadataClearTheDraftsOfTheItem(): void
    {
        $db = $this->createMock(DatabaseInterface::class);
        $db->expects($this->once())->method('createQuery')
            ->willThrowException(new AutosaveException('draft_not_found', 'Stop once the drafts of the item are cleared.'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('warning');

        $this->plugin('administrator', 'article.save', $db, $logger)->onContentAfterSave($this->event('onContentAfterSave', 'com_content.article', true));
    }

    private function plugin(string $client, string $task, DatabaseInterface $db, ?LoggerInterface $logger = null, string $option = 'com_content'): Autosave
    {
        $user     = new User();
        $user->id = 7;
        $app      = $this->createStub(CMSApplication::class);
        $app->method('isClient')->willReturnCallback(static fn (string $name): bool => $name === $client);
        // ComponentDispatcher splits a task such as article.apply into the controller and its task before the save.
        $request = str_contains($task, '.') ? array_combine(['controller', 'task'], explode('.', $task, 2)) : ['task' => $task];
        $app->method('getInput')->willReturn(new Input(['option' => $option, 'id' => 42] + $request));
        $app->method('getLogger')->willReturn($logger ?? $this->createStub(LoggerInterface::class));
        $app->method('getIdentity')->willReturn($user);
        $app->method('bootComponent')->willReturn(new ResolverTestCapableComponent(self::CONTEXTS, $this->createStub(MVCFactoryInterface::class)));

        $plugin = new Autosave(['params' => '{}']);
        $plugin->setApplication($app);
        $plugin->setDatabase($db);

        return $plugin;
    }

    private function event(string $name, string $context, bool $table): AfterSaveEvent
    {
        $item = $this->createStub(Table::class);
        $item->method('getId')->willReturn(42);

        return new AfterSaveEvent($name, [
            'context' => $context,
            'subject' => $table ? $item : new \stdClass(),
            'isNew'   => false,
            'data'    => [],
        ]);
    }
}
