<?php

/**
 * @package     Joomla.IntegrationTest
 * @copyright   (C) 2026 Open Source Matters, Inc. <https://www.joomla.org>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace Joomla\Tests\Integration\Libraries\Cms\Autosave;

use Joomla\CMS\Application\CMSApplication;
use Joomla\CMS\Autosave\AutosaveException;
use Joomla\CMS\Autosave\DraftProvider;
use Joomla\CMS\Autosave\DraftService;
use Joomla\CMS\Dispatcher\ComponentDispatcherFactoryInterface;
use Joomla\CMS\Form\Form;
use Joomla\CMS\MVC\Factory\MVCFactoryInterface;
use Joomla\CMS\User\User;
use Joomla\Component\Content\Administrator\Extension\ContentComponent;
use Joomla\Component\Content\Administrator\Model\ArticleModel;
use Joomla\Database\DatabaseInterface;
use Joomla\Input\Input;
use Joomla\Registry\Registry;
use Joomla\Session\SessionInterface;
use Joomla\Tests\Integration\DBTestInterface;
use Joomla\Tests\Integration\IntegrationTestCase;
use Joomla\Tests\Unit\Libraries\Cms\Autosave\DraftRowFixture;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The draft operations of an Article form, through the service, on the real database.
 */
class DraftServiceTest extends IntegrationTestCase implements DBTestInterface
{
    use DraftDatabaseFixture;
    use DraftRowFixture;

    private DatabaseInterface $db;
    private DraftService $service;
    private DraftProvider $provider;
    private User $user;
    private object $item;
    private bool $allowed = true;
    private CMSApplication $app;
    private Input $input;
    private Registry $session;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = $this->getDBDriver();
        $this->initializeStore();
        $this->user        = $this->createStub(User::class);
        $this->user->id    = 7;
        $this->user->guest = false;
        $this->user->method('getAuthorisedCategories')->willReturn([]);
        $this->item = (object) ['id' => 42, 'title' => 'saved', 'catid' => 2, 'version' => 5, 'checked_out' => 0];
        $model      = $this->createMock(ArticleModel::class);
        $model->expects($this->never())->method('save');
        // The revision follows the saved row; it reflects $this->item as it is at each read.
        $model->method('getTable')->willReturnCallback(fn () => $this->row($this->item));
        $factory = $this->createStub(MVCFactoryInterface::class);
        $factory->method('createModel')->willReturn($model);
        $component = new ContentComponent($this->createStub(ComponentDispatcherFactoryInterface::class));
        $component->setMVCFactory($factory);
        // FormController holds the IDs of the articles that are open for editing; the session keeps shown drafts.
        $this->session = new Registry();
        $this->input   = new Input();
        $session       = $this->createStub(SessionInterface::class);
        $session->method('get')->willReturnCallback(fn (string $name) => $name === 'registry' ? $this->userState() : null);
        $app = $this->createStub(CMSApplication::class);
        $app->method('bootComponent')->willReturn($component);
        $app->method('getInput')->willReturnCallback(fn () => $this->input);
        $app->method('getIdentity')->willReturn($this->user);
        $app->method('getSession')->willReturn($session);
        $app->method('getUserState')->willReturnCallback(fn (string $key, $default = null) => $this->userState()->get($key, $default));
        $app->method('setUserState')->willReturnCallback(fn (string $key, $value) => $this->session->set($key, $value));
        $this->app      = $app;
        $this->provider = DraftProvider::resolve($app, 'com_content.article');
        $this->service  = new DraftService($app, $this->store);
    }

    public function testAShownFormStoresItsDraftOnlyWhenItKeepsValues(): void
    {
        $shown = $this->open();

        $this->assertSame(0, (int) $this->db->setQuery('SELECT COUNT(*) FROM #__autosave_drafts')->loadResult());
        $this->assertSame([], $this->execute('detect', ['draft_id' => $shown['draft_id']])['candidates']);

        $this->write($shown, 1, 'first edit');

        $next       = $this->open();
        $candidates = $this->execute('detect', ['draft_id' => $next['draft_id']]);

        $this->assertSame([$shown['draft_id']], array_column($candidates['candidates'], 'draft_id'));
        $this->assertSame([false, false], [$candidates['conflict'], $candidates['candidates'][0]['conflict']]);
        $this->assertSame(
            [['jform[title]', 'first edit']],
            $this->execute('read', ['draft_id' => $next['draft_id'], 'source_id' => $shown['draft_id']])['payload']
        );
    }

    public function testIdenticalValuesOfAnItemAreKeptOnce(): void
    {
        foreach ([$this->open(), $this->open(), $this->open()] as $form) {
            $this->write($form, 1, 'same values');
        }

        $this->assertSame(1, (int) $this->db->setQuery('SELECT COUNT(*) FROM #__autosave_drafts')->loadResult());
    }

    public function testADraftWithTheValuesThatTheFormShowsIsNotOffered(): void
    {
        // The previous page autosaved its values, and the reloaded form shows them from its session.
        $previous = $this->open();
        $this->write($previous, 1, 'shown values');
        $form   = $this->open()['draft_id'];
        $detect = fn (string $title): array => array_column(
            $this->execute('detect', ['draft_id' => $form, 'payload' => [['jform[title]', $title]]])['candidates'],
            'draft_id'
        );

        $this->assertSame([], $detect('shown values'));

        // The draft is kept, as the form does not autosave the values it opened with, and is offered to a form
        // that shows other values.
        $this->assertSame([$previous['draft_id']], $detect('other values'));
        $this->assertDraftError('invalid_payload', fn () => $this->execute('detect', ['draft_id' => $form, 'payload' => [['task', 'article.save']]]));
    }

    public function testASavedItemPausesTheFormAndMarksItsOlderDrafts(): void
    {
        $older = $this->open();
        $this->write($older, 1, 'before the save');
        $form              = $this->open();
        $this->item->title = 'saved by someone else';

        $this->assertDraftError('base_revision_conflict', fn () => $this->write($form, 1, 'later edit'));
        $this->assertTrue($this->execute('detect', ['draft_id' => $this->open()['draft_id']])['candidates'][0]['conflict']);
    }

    public function testAnUndoIsOrderedByItsRevisionInEitherArrivalOrder(): void
    {
        foreach ([true, false] as $editFirst) {
            $form = $this->open();

            if ($editFirst) {
                $this->write($form, 1, 'undone edit');
            }

            // The undo has no values and the next revision; it is not offered, and the earlier edit cannot replace it.
            $this->execute('preserve', ['draft_id' => $form['draft_id'], 'client_revision' => 2, 'payload' => null]);
            $this->assertDraftError('revision_conflict', fn () => $this->write($form, 1, 'undone edit'));
            $this->assertSame([], $this->execute('detect', ['draft_id' => $this->open()['draft_id']])['candidates']);

            // A later edit of the same form is offered again.
            $this->write($form, 3, 'next edit');
            $this->assertSame([$form['draft_id']], array_column($this->execute('detect', ['draft_id' => $this->open()['draft_id']])['candidates'], 'draft_id'));
            $this->execute('discard', ['draft_id' => $form['draft_id']]);
        }
    }

    public function testAFormClosesTheDraftOfThePageItContinues(): void
    {
        // The previous page stored its draft, or only kept it in the session; its last autosave arrives late.
        foreach ([true, false] as $stored) {
            $previous = $this->open();

            if ($stored) {
                $this->write($previous, 1, 'before the reload');
            }

            $this->execute('close', ['draft_id' => $previous['draft_id']]);

            $this->assertDraftError('draft_retired', fn () => $this->write($previous, 2, 'late autosave'));
            $this->assertSame([], $this->execute('detect', ['draft_id' => $this->open()['draft_id']])['candidates']);
        }

        $this->assertDraftError('draft_not_found', fn () => $this->execute('close', ['draft_id' => str_repeat('a', 32)]));
    }

    public function testOnlyTheOwnerReadsTheDraftsOfAnItem(): void
    {
        $draft = $this->open();
        $this->write($draft, 1, 'private');
        $other = $this->open();

        // The form opened while the item was held for editing; closing it in another tab does not stop the form.
        $this->allowed = false;
        $this->assertSame([$draft['draft_id']], array_column($this->execute('detect', ['draft_id' => $other['draft_id']])['candidates'], 'draft_id'));
        $this->assertDraftError('forbidden', fn () => $this->open());
        $this->allowed = true;

        $this->user->id = 8;
        $this->assertDraftError('draft_not_found', fn () => $this->execute('read', ['draft_id' => $other['draft_id'], 'source_id' => $draft['draft_id']]));
        $this->user->id = 7;

        // A draft of another item cannot be read into this form.
        $item       = $this->item;
        $this->item = (object) (['id' => 84] + (array) $item);
        $elsewhere  = $this->open();
        $this->item = $item;
        $this->assertDraftError('scope_conflict', fn () => $this->execute('read', ['draft_id' => $elsewhere['draft_id'], 'source_id' => $draft['draft_id']]));
    }

    public function testANewFormStartsFreshAndOffersOnlyTheDraftItsBrowserTabKept(): void
    {
        $this->item = (object) ['id' => 0];
        $first      = $this->open();
        $this->write($first, 1, 'new article');
        $other = $this->open();
        $this->write($other, 1, 'another new article');
        $form = $this->open()['draft_id'];

        $this->assertSame([], $this->execute('detect', ['draft_id' => $form])['candidates']);
        $this->assertSame(
            [$first['draft_id']],
            array_column($this->execute('detect', ['draft_id' => $form, 'source_id' => $first['draft_id']])['candidates'], 'draft_id')
        );

        // A draft of an existing item is never offered to a new form.
        $this->item = (object) ['id' => 42, 'title' => 'saved', 'catid' => 2, 'version' => 5, 'checked_out' => 0];
        $saved      = $this->open();
        $this->write($saved, 1, 'existing article');
        $this->assertSame([], $this->execute('detect', ['draft_id' => $form, 'source_id' => $saved['draft_id']])['candidates']);
    }

    public function testASaveClosesOnlyTheSubmittedForm(): void
    {
        $otherTab = $this->open();
        $this->write($otherTab, 1, 'other tab');

        foreach ([false, true] as $stored) {
            $submitted = $this->open();

            if ($stored) {
                $this->write($submitted, 1, 'submitted');
            }

            $this->input = new Input(['id' => 42]);
            $this->input->post->set('autosave', ['draft_id' => $submitted['draft_id']]);
            $this->service->reconcileSave('com_content.article', '42', $this->now);

            $this->assertNull($this->store->read(7, $submitted['draft_id'], $this->now)['payload']);
            $this->assertDraftError('draft_retired', fn () => $this->write($submitted, 2, 'late'));
        }

        $this->item->title = 'submitted';
        $fresh             = $this->open()['draft_id'];
        $candidates        = $this->execute('detect', ['draft_id' => $fresh])['candidates'];
        $this->assertSame([$otherTab['draft_id']], array_column($candidates, 'draft_id'));
        $this->assertTrue($candidates[0]['conflict']);
        $this->assertSame(
            [['jform[title]', 'other tab']],
            $this->execute('read', ['draft_id' => $fresh, 'source_id' => $otherTab['draft_id']])['payload']
        );
    }

    #[DataProvider('invalidRequests')]
    public function testRequestsMustMatchTheirOperation(string $operation, array $request): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->service->execute($operation, $request + ['draft_id' => $this->open()['draft_id']], $this->user, $this->now, $this->userState());
    }

    public static function invalidRequests(): array
    {
        return [
            'unknown operation'   => ['resume', []],
            'missing values'      => ['preserve', ['client_revision' => 1]],
            'unknown key'         => ['detect', ['creation_id' => str_repeat('a', 32)]],
            'source not a string' => ['detect', ['source_id' => 1]],
            'revision not a int'  => ['preserve', ['client_revision' => '1', 'payload' => []]],
            'revision too small'  => ['preserve', ['client_revision' => 0, 'payload' => []]],
        ];
    }

    /**
     * Show the edit form, as the plugin does, and return its draft.
     */
    private function open(): array
    {
        $form = new Form('com_content.article', ['control' => 'jform']);
        $form->loadFile(JPATH_ADMINISTRATOR . '/components/com_content/forms/article.xml');
        $descriptor                    = $this->provider->describe($form, $this->item, $this->user);
        $descriptor['excluded_fields'] = [];

        return $this->service->open($this->user, $descriptor, $this->now);
    }

    /**
     * The user state of a request, which holds the IDs open for editing and the drafts of shown forms.
     */
    private function userState(): Registry
    {
        $state = clone $this->session;
        $state->set('com_content.edit.article.id', $this->allowed ? [42, 84] : []);

        return $state;
    }

    private function execute(string $operation, array $request): array
    {
        return $this->service->execute($operation, $request, $this->user, $this->now, $this->userState());
    }

    private function write(array $draft, int $revision, string $title): array
    {
        return $this->execute('preserve', ['draft_id' => $draft['draft_id'], 'client_revision' => $revision, 'payload' => [['jform[title]', $title]]]);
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
}
