<?php

/**
 * @package     Joomla.IntegrationTest
 * @copyright   (C) 2026 Open Source Matters, Inc. <https://www.joomla.org>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace Joomla\Tests\Integration\Libraries\Cms\Autosave;

use Joomla\CMS\Autosave\AutosaveException;
use Joomla\CMS\Autosave\DraftStore;
use Joomla\CMS\Date\Date;
use Joomla\Database\DatabaseFactory;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\QueryMonitorInterface;
use Joomla\Tests\Integration\DBTestInterface;
use Joomla\Tests\Integration\IntegrationTestCase;

/** Draft storage on the real database, including writes of another request between our statements. */
class DraftStoreTest extends IntegrationTestCase implements DBTestInterface
{
    use DraftDatabaseFixture;

    private DatabaseInterface $db;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = $this->getDBDriver();
        $this->initializeStore();
    }

    protected function tearDown(): void
    {
        $this->db->setMonitor(null);
        parent::tearDown();
    }

    public function testAShownFormLeavesNoRowUntilItsFirstAutosave(): void
    {
        $binding = $this->store->prepare(7, $this->descriptor(), $this->now);

        $this->assertSame(0, $this->rows());
        $this->assertDraftError('draft_not_found', fn () => $this->store->read(7, $binding['draft_id'], $this->now));

        $this->store->preserve($binding, 1, [['jform[title]', 'One']], $this->now);
        $row = $this->store->read(7, $binding['draft_id'], $this->now);

        $this->assertSame([1, [['jform[title]', 'One']], 0], [$row['client_revision'], $row['payload'], $row['saved']]);
        $this->assertDraftError('draft_not_found', fn () => $this->store->read(8, $binding['draft_id'], $this->now));
    }

    public function testOnlyANewerRevisionReplacesTheValuesAndARepeatIsAcknowledged(): void
    {
        $binding = $this->store->prepare(7, $this->descriptor(), $this->now);
        $this->store->preserve($binding, 2, [['jform[title]', 'Two']], $this->now);

        $this->assertSame(2, $this->store->preserve($binding, 2, [['jform[title]', 'Two']], $this->now)['client_revision']);
        $this->assertDraftError('revision_conflict', fn () => $this->store->preserve($binding, 2, [['jform[title]', 'Other']], $this->now));
        $this->assertDraftError('revision_conflict', fn () => $this->store->preserve($binding, 1, [['jform[title]', 'Old']], $this->now));

        $this->store->preserve($binding, 3, [['jform[title]', 'Three']], $this->now);
        $this->assertSame([['jform[title]', 'Three']], $this->store->read(7, $binding['draft_id'], $this->now)['payload']);
    }

    public function testUndoSupersedesAnEarlierWriteInEitherArrivalOrder(): void
    {
        $open = $this->store->prepare(7, $this->descriptor(), $this->now);

        foreach ([true, false] as $writeFirst) {
            $binding = $this->store->prepare(7, $this->descriptor(), $this->now);
            $payload = [['jform[title]', 'Edited']];

            if ($writeFirst) {
                $this->store->preserve($binding, 1, $payload, $this->now);
            }

            $this->store->preserve($binding, 2, null, $this->now);
            $this->assertDraftError('revision_conflict', fn () => $this->store->preserve($binding, 1, $payload, $this->now));
            $this->store->preserve($binding, 2, null, $this->now);
            $this->assertNull($this->store->read(7, $binding['draft_id'], $this->now)['payload']);
            $this->assertSame([], $this->store->find($open, $this->now));

            $this->store->preserve($binding, 3, $payload, $this->now);
            $this->assertSame([$binding['draft_id']], array_column($this->store->find($open, $this->now), 'draft_id'));
            $this->store->discard(7, $binding['draft_id']);
        }
    }

    public function testTwoRequestsOfTheSameFormStoreItsDraftOnce(): void
    {
        $binding = $this->store->prepare(7, $this->descriptor(), $this->now);
        $peer    = new DraftStore($this->peer());
        $this->beforeStatement('INSERT', fn () => $peer->preserve($binding, 1, [['jform[title]', 'Peer']], $this->now));

        $this->store->preserve($binding, 2, [['jform[title]', 'Newer']], $this->now);

        $this->assertSame(1, $this->rows());
        $this->assertSame([['jform[title]', 'Newer']], $this->store->read(7, $binding['draft_id'], $this->now)['payload']);
    }

    public function testASavedFormRefusesLaterAutosavesEvenBeforeItsFirstOne(): void
    {
        foreach ([true, false] as $stored) {
            $binding = $this->store->prepare(7, $this->descriptor(), $this->now);

            if ($stored) {
                $this->store->preserve($binding, 1, [['jform[title]', 'Kept']], $this->now);
            }

            $this->store->close($binding, $this->now);
            $row = $this->store->read(7, $binding['draft_id'], $this->now);

            $this->assertSame([1, null], [$row['saved'], $row['payload']]);
            $this->assertDraftError('draft_retired', fn () => $this->store->preserve($binding, 9, [['jform[title]', 'Late']], $this->now));
        }
    }

    public function testAnAutosaveRacingTheSaveCannotStoreItsValuesAgain(): void
    {
        $binding = $this->store->prepare(7, $this->descriptor(), $this->now);
        $this->store->preserve($binding, 1, [['jform[title]', 'One']], $this->now);
        $peer = new DraftStore($this->peer());
        $this->beforeStatement('UPDATE', fn () => $peer->close($binding, $this->now));

        $this->assertDraftError('draft_retired', fn () => $this->store->preserve($binding, 2, [['jform[title]', 'Late']], $this->now));
        $this->assertNull($this->store->read(7, $binding['draft_id'], $this->now)['payload']);
    }

    public function testFindListsTheOwnersOtherUnsavedDraftsOfTheSameItemNewestFirst(): void
    {
        $open  = $this->store->prepare(7, $this->descriptor(), $this->now);
        $older = $this->stored(7, $this->descriptor(), 'Older', $this->now);
        $newer = $this->stored(7, $this->descriptor(), 'Newer', $this->later(60));
        $this->stored(8, $this->descriptor(), 'Other owner', $this->now);
        $this->stored(7, ['target' => '43'] + $this->descriptor(), 'Other item', $this->now);
        $this->store->close($this->stored(7, $this->descriptor(), 'Saved', $this->now), $this->now);

        $this->assertSame([$newer['draft_id'], $older['draft_id']], array_column($this->store->find($open, $this->now), 'draft_id'));
        $this->assertSame([$newer['draft_id']], array_column($this->store->find($open, $this->later(DraftStore::IDLE_TTL + 1)), 'draft_id'));

        // A new item is found by where it belongs, so every new form of that kind offers it.
        $creation = ['target' => null, 'scope' => ['extension' => 'com_content']] + $this->descriptor();
        $unsaved  = $this->stored(7, $creation, 'New', $this->now);
        $this->stored(7, ['scope' => ['extension' => 'com_users']] + $creation, 'Elsewhere', $this->now);

        $this->assertSame([$unsaved['draft_id']], array_column($this->store->find($this->store->prepare(7, $creation, $this->now), $this->now), 'draft_id'));
    }

    public function testPruneKeepsOneCopyOfTheSameValuesAndTheOwnersNewestDrafts(): void
    {
        $copy   = $this->stored(7, $this->descriptor(), 'Same', $this->now);
        $latest = $this->stored(7, $this->descriptor(), 'Same', $this->later(1));

        // The form learns that a draft it may offer is gone, and only then.
        $this->assertTrue($this->store->prune($latest));
        $this->assertFalse($this->store->prune($latest));
        $this->assertDraftError('draft_not_found', fn () => $this->store->read(7, $copy['draft_id'], $this->now));

        for ($index = 0; $index < DraftStore::MAX_OWNER_ROWS; $index++) {
            $last = $this->stored(7, ['target' => (string) (100 + $index)] + $this->descriptor(), 'Item', $this->later(10 + $index));
        }

        $this->stored(8, $this->descriptor(), 'Other owner', $this->now);
        $this->assertTrue($this->store->prune($last));

        $this->assertSame(DraftStore::MAX_OWNER_ROWS, $this->rows(7));
        $this->assertDraftError('draft_not_found', fn () => $this->store->read(7, $latest['draft_id'], $this->now));
        $this->assertSame(1, $this->rows(8));
    }

    public function testDiscardsDeleteOnlyTheOwnersDrafts(): void
    {
        $cleared = $this->stored(7, $this->descriptor(), 'Other tab', $this->now);
        $this->stored(7, $this->descriptor(), 'Other tab to keep', $this->now);
        $foreign = $this->stored(8, $this->descriptor(), 'Other owner', $this->now);

        $this->assertDraftError('draft_not_found', fn () => $this->store->discard(7, $foreign['draft_id']));

        $this->store->discard(7, $cleared['draft_id']);
        $this->assertDraftError('draft_not_found', fn () => $this->store->read(7, $cleared['draft_id'], $this->now));
        $this->assertSame(1, $this->rows(7));

        $this->store->deleteOwner(7);
        $this->assertSame([0, 1], [$this->rows(7), $this->rows(8)]);
    }

    public function testExpiryAndSizeLimits(): void
    {
        $binding = $this->store->prepare(7, $this->descriptor(), $this->now);
        $this->store->preserve($binding, 1, [['jform[title]', 'One']], $this->now);

        $this->assertDraftError('draft_expired', fn () => $this->store->read(7, $binding['draft_id'], $this->later(DraftStore::IDLE_TTL)));
        $this->assertDraftError('draft_expired', fn () => $this->store->preserve($binding, 2, [['jform[title]', 'Two']], $this->later(DraftStore::ABSOLUTE_TTL)));
        $this->assertDraftError(
            'payload_too_large',
            fn () => $this->store->preserve($binding, 2, [['jform[text]', str_repeat('a', DraftStore::MAX_PAYLOAD_BYTES)]], $this->now)
        );
    }

    private function descriptor(): array
    {
        return ['context' => 'com_content.article', 'target' => '42', 'scope' => [], 'excluded_fields' => [], 'revision' => str_repeat('b', 64)];
    }

    private function stored(int $owner, array $descriptor, string $title, Date $at): array
    {
        return $this->store->preserve($this->store->prepare($owner, $descriptor, $at), 1, [['jform[title]', $title]], $at);
    }

    private function later(int $seconds): Date
    {
        return new Date('@' . ($this->now->getTimestamp() + $seconds), 'UTC');
    }

    private function rows(?int $owner = null): int
    {
        return (int) $this->db->setQuery('SELECT COUNT(*) FROM #__autosave_drafts' . ($owner ? ' WHERE owner_id = ' . $owner : ''))->loadResult();
    }

    private function assertDraftError(string $code, callable $operation): void
    {
        try {
            $operation();
            $this->fail('Expected ' . $code . '.');
        } catch (AutosaveException $exception) {
            $this->assertSame($code, $exception->getErrorCode());
        }
    }

    private function peer(): DatabaseInterface
    {
        return (new DatabaseFactory())->getDriver(getenv('JTEST_DB_ENGINE') ?: JTEST_DB_ENGINE, [
            'database' => getenv('JTEST_DB_NAME') ?: JTEST_DB_NAME,
            'host'     => getenv('JTEST_DB_HOST') ?: JTEST_DB_HOST,
            'user'     => getenv('JTEST_DB_USER') ?: JTEST_DB_USER,
            'password' => getenv('JTEST_DB_PASSWORD') ?: JTEST_DB_PASSWORD,
            'prefix'   => $this->db->getPrefix(),
        ]);
    }

    /** Let another connection write just before our next statement of a kind, e.g. UPDATE, without timing sleeps. */
    private function beforeStatement(string $prefix, callable $operation): void
    {
        $this->db->setMonitor(new class ($prefix, $operation) implements QueryMonitorInterface {
            private bool $called = false;

            public function __construct(private string $prefix, private $operation)
            {
            }

            public function startQuery(string $sql, ?array $boundParams = null): void
            {
                if (!$this->called && str_starts_with($sql, $this->prefix)) {
                    $this->called = true;
                    ($this->operation)();
                }
            }

            public function stopQuery(): void
            {
            }
        });
    }
}
