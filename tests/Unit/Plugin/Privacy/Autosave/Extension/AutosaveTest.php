<?php

/**
 * @package     Joomla.UnitTest
 * @copyright   (C) 2026 Open Source Matters, Inc. <https://www.joomla.org>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace Joomla\Tests\Unit\Plugin\Privacy\Autosave\Extension;

use Joomla\CMS\Event\Privacy\ExportRequestEvent;
use Joomla\CMS\Event\Privacy\RemoveDataEvent;
use Joomla\CMS\User\User;
use Joomla\Component\Privacy\Administrator\Table\RequestTable;
use Joomla\Database\DatabaseDriver;
use Joomla\Database\Mysqli\MysqliQuery;
use Joomla\Plugin\Privacy\Autosave\Extension\Autosave;
use Joomla\Tests\Unit\UnitTestCase;

/** Privacy requests must export and remove only the drafts of the requested user. */
class AutosaveTest extends UnitTestCase
{
    private array $queries = [];

    private array $bounds = [];

    public function testSubscribesToNativePrivacyEvents(): void
    {
        $this->assertSame(
            ['onPrivacyExportRequest' => 'onPrivacyExportRequest', 'onPrivacyRemoveData' => 'onPrivacyRemoveData'],
            Autosave::getSubscribedEvents()
        );
    }

    public function testExportReturnsTheDraftsOfTheRequestedUser(): void
    {
        $plugin = $this->plugin([['draft_id' => 'a', 'context' => 'com_content.article', 'payload' => '[]']]);
        $event  = new ExportRequestEvent('onPrivacyExportRequest', ['subject' => $this->request(), 'user' => $this->user(42)]);

        $plugin->onPrivacyExportRequest($event);

        $domains = $event->getArgument('result');
        $this->assertCount(1, $domains);
        $this->assertCount(1, $domains[0][0]->getItems());
        $this->assertSame('autosave_drafts', $domains[0][0]->name);
        $this->assertStringContainsString('SELECT', $this->queries[0]);
        $this->assertStringContainsString('#__autosave_drafts', $this->queries[0]);
        $this->assertStringContainsString('owner_id = :id', $this->queries[0]);
        $this->assertSame(42, $this->bounds[0][':id']);
    }

    public function testRemoveDeletesTheDraftsOfTheRequestedUser(): void
    {
        $plugin = $this->plugin([]);
        $event  = new RemoveDataEvent('onPrivacyRemoveData', ['subject' => $this->request(), 'user' => $this->user(42)]);

        $plugin->onPrivacyRemoveData($event);

        $this->assertStringContainsString('DELETE', $this->queries[0]);
        $this->assertStringContainsString('#__autosave_drafts', $this->queries[0]);
        $this->assertStringContainsString('owner_id = :id', $this->queries[0]);
        $this->assertSame(42, $this->bounds[0][':id']);
    }

    public function testRequestsWithoutAUserDoNotQueryTheDatabase(): void
    {
        $plugin = $this->plugin([]);

        $plugin->onPrivacyExportRequest(new ExportRequestEvent('onPrivacyExportRequest', ['subject' => $this->request(), 'user' => null]));
        $plugin->onPrivacyRemoveData(new RemoveDataEvent('onPrivacyRemoveData', ['subject' => $this->request(), 'user' => null]));

        $this->assertSame([], $this->queries);
    }

    private function plugin(array $rows): Autosave
    {
        $database = $this->createStub(DatabaseDriver::class);
        $database->method('createQuery')->willReturnCallback(fn () => new MysqliQuery($database));
        $database->method('quoteName')->willReturnCallback(static fn ($name) => $name);
        $database->method('setQuery')->willReturnCallback(
            function ($query) use ($database) {
                $this->queries[] = (string) $query;
                $this->bounds[]  = array_map(static fn ($bound) => $bound->value, $query->getBounded());

                return $database;
            }
        );
        $database->method('loadAssocList')->willReturn($rows);
        $database->method('execute')->willReturn(true);

        $plugin = new Autosave(['params' => '{}']);
        $plugin->setDatabase($database);

        return $plugin;
    }

    private function request(): RequestTable
    {
        return (new \ReflectionClass(RequestTable::class))->newInstanceWithoutConstructor();
    }

    private function user(int $id): User
    {
        $user     = new User();
        $user->id = $id;

        return $user;
    }
}
