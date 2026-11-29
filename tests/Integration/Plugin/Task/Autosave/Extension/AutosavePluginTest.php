<?php

/**
 * @package     Joomla.IntegrationTest
 * @copyright   (C) 2026 Open Source Matters, Inc. <https://www.joomla.org>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace Joomla\Tests\Integration\Plugin\Task\Autosave\Extension;

use Joomla\CMS\Application\CMSApplicationInterface;
use Joomla\CMS\Date\Date;
use Joomla\CMS\Language\Language;
use Joomla\Component\Scheduler\Administrator\Event\ExecuteTaskEvent;
use Joomla\Component\Scheduler\Administrator\Task\Status;
use Joomla\Component\Scheduler\Administrator\Task\Task;
use Joomla\Database\DatabaseInterface;
use Joomla\Plugin\Task\Autosave\Extension\Autosave;
use Joomla\Tests\Integration\DBTestInterface;
use Joomla\Tests\Integration\IntegrationTestCase;
use Joomla\Tests\Integration\Libraries\Cms\Autosave\DraftDatabaseFixture;

/**
 * The cleanup task deletes the expired drafts on the real database.
 */
class AutosavePluginTest extends IntegrationTestCase implements DBTestInterface
{
    use DraftDatabaseFixture;

    private DatabaseInterface $db;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = $this->getDBDriver();
        $this->initializeStore();
    }

    public function testExpiredDraftsAreDeletedAndLiveDraftsKept(): void
    {
        $descriptor = ['context' => 'com_content.article', 'target' => null, 'scope' => [], 'excluded_fields' => [], 'revision' => null];
        $now        = new Date('now', 'UTC');
        $live       = $this->store->preserve($this->store->prepare(7, $descriptor, $now), 1, [['jform[title]', 'live']], $now);
        $old        = new Date('-8 days', 'UTC');

        for ($index = 0; $index < 3; $index++) {
            $this->store->preserve($this->store->prepare(8, $descriptor, $old), 1, [['jform[title]', 'expired ' . $index]], $old);
        }

        $this->assertSame(Status::OK, $this->runTask($this->db));
        $this->assertSame([$live['draft_id']], $this->db->setQuery('SELECT draft_id FROM #__autosave_drafts')->loadColumn());
    }

    public function testAStorageFailureIsReportedToTheScheduler(): void
    {
        $db = $this->createStub(DatabaseInterface::class);
        $db->method('createQuery')->willReturnCallback(fn () => $this->db->createQuery());
        $db->method('setQuery')->willThrowException(new \RuntimeException('Private SQL and credentials'));

        $this->assertSame(Status::KNOCKOUT, $this->runTask($db));
    }

    private function runTask(DatabaseInterface $db): int
    {
        $app = $this->createStub(CMSApplicationInterface::class);
        $app->method('getLanguage')->willReturn($this->createStub(Language::class));
        $plugin = new Autosave([]);
        $plugin->setApplication($app);
        $plugin->setDatabase($db);
        $task              = $this->createStub(Task::class);
        $task->logCategory = 'autosave-cleanup-test';
        $task->method('get')->willReturnMap([['id', null, 1], ['type', null, 'autosave.cleanup']]);
        $event = new ExecuteTaskEvent('test', ['subject' => $task, 'params' => (object) []]);
        $plugin->standardRoutineHandler($event);

        return $event->getResultSnapshot()['status'];
    }
}
