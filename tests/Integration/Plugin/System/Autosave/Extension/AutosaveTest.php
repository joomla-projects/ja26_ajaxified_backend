<?php

/**
 * @package     Joomla.IntegrationTest
 * @copyright   (C) 2026 Open Source Matters, Inc. <https://www.joomla.org>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace Joomla\Tests\Integration\Plugin\System\Autosave\Extension;

use Joomla\CMS\Application\CMSApplication;
use Joomla\CMS\Autosave\DraftProvider;
use Joomla\CMS\Date\Date;
use Joomla\CMS\Factory;
use Joomla\CMS\MVC\Factory\MVCFactoryInterface;
use Joomla\CMS\MVC\Model\AdminModel;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\CMS\Table\Table;
use Joomla\CMS\User\User;
use Joomla\Database\DatabaseInterface;
use Joomla\Event\Dispatcher;
use Joomla\Plugin\System\Autosave\Extension\Autosave;
use Joomla\Registry\Registry;
use Joomla\Session\SessionInterface;
use Joomla\Tests\Integration\IntegrationTestCase;
use Joomla\Tests\Integration\Libraries\Cms\Autosave\DraftDatabaseFixture;
use Joomla\Tests\Integration\Plugin\System\Autosave\Extension\Stub\AutosaveTestInput;
use Joomla\Tests\Unit\Libraries\Cms\Autosave\DraftRowFixture;
use Joomla\Tests\Unit\Libraries\Cms\Autosave\Stub\ResolverTestCapableComponent;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;

/** Actual administrator com_ajax dispatch, native response and real draft store. */
class AutosaveTest extends IntegrationTestCase implements \Joomla\Tests\Integration\DBTestInterface
{
    use DraftDatabaseFixture;

    use DraftRowFixture;

    private DatabaseInterface $db;
    private mixed $previousApplication;
    private mixed $previousPlugins;
    private ResolverTestCapableComponent $component;
    private Table $record;
    private int $loads      = 0;
    private bool $held      = true;
    private bool $failModel = false;
    private array $descriptor;
    private string $draftId;
    private bool $released           = false;
    private bool $releasedBeforeLoad = false;
    private bool $written            = false;

    // PluginHelper caches imports by dispatcher identity; keep identities unique for this process.
    private static array $dispatchers = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousApplication = Factory::$application;
        $plugins                   = new \ReflectionProperty(PluginHelper::class, 'plugins');
        $this->previousPlugins     = $plugins->getValue();
        $plugins->setValue(null, [(object) ['type' => 'system', 'name' => 'autosave', 'params' => '{}', 'id' => 1]]);
        $this->db = $this->getDBDriver();
        $this->initializeStore();
        $this->now = new Date('now', 'UTC');
        // The item is loaded through the component's own model and table, as FormController::getModel() creates it.
        $model        = $this->createStub(AdminModel::class);
        $this->record = $this->row((object) ['id' => 42, 'title' => 'Canonical', 'checked_out' => 0]);
        $model->method('getTable')->willReturnCallback(fn () => $this->record);
        $factory = $this->createStub(MVCFactoryInterface::class);
        $factory->method('createModel')->willReturnCallback(function () use ($model) {
            $this->loads++;
            $this->releasedBeforeLoad = $this->released;

            if ($this->failModel) {
                throw new \RuntimeException('Private SQL and credentials');
            }

            return $model;
        });
        $this->component = new ResolverTestCapableComponent(['com_example.record' => []], $factory);
        $application     = $this->createStub(CMSApplication::class);
        $application->method('bootComponent')->willReturn($this->component);
        (new \ReflectionProperty(\Joomla\CMS\Component\ComponentHelper::class, 'components'))->setValue(
            null,
            ['com_example' => new \Joomla\CMS\Component\ComponentRecord(['option' => 'com_example', 'enabled' => 1])]
        );
        $user             = new User();
        $user->id         = 7;
        $user->guest      = 0;
        $revision         = DraftProvider::resolve($application, 'com_example.record')
            ->read(['context' => 'com_example.record', 'target_id' => '42', 'scope' => []], $user)['revision'];
        $this->descriptor = ['context' => 'com_example.record', 'target' => '42', 'scope' => [], 'revision' => $revision, 'excluded_fields' => []];
        $this->draftId    = $this->stored(7, 'Own')['draft_id'];
        $this->loads      = 0;
    }

    /**
     * Store a draft of the owner, as its first autosave does.
     */
    private function stored(int $owner, string $title, ?Date $at = null): array
    {
        $at ??= $this->now;

        return $this->store->preserve($this->store->prepare($owner, $this->descriptor, $at), 1, [['jform[title]', $title]], $at);
    }

    /**
     * The user state of a session in which FormController holds record 42 for editing.
     */
    private function heldState(): Registry
    {
        return new Registry($this->held ? ['com_example' => ['edit' => ['record' => ['id' => [42]]]]] : []);
    }

    protected function tearDown(): void
    {
        Factory::$application = $this->previousApplication;
        (new \ReflectionProperty(PluginHelper::class, 'plugins'))->setValue(null, $this->previousPlugins);
        parent::tearDown();
    }

    #[DataProvider('transportFailures')]
    public function testInvalidRequestsNeverLoadTheItem(array $options, string $code, int $status): void
    {
        [$body, $headers] = $this->request('draft.detect', ['draft_id' => $this->draftId], $options);
        $this->assertSame(0, $this->loads, 'The item is never loaded for an invalid request.');
        $this->assertFalse($body['success']);
        $this->assertSame($code, $body['data']['code']);
        $this->assertSame($status, $headers['status']);
    }

    public function testComAjaxRefusesAUserWhoIsNotLoggedInBeforeTheEndpoint(): void
    {
        // The administrator answers a request of an expired session with an error that names no code, as the
        // endpoint never runs. The script reports such an error as an expired session.
        [$body] = $this->request('draft.detect', ['draft_id' => $this->draftId], ['guest' => true, 'owner' => 0]);

        $this->assertSame(0, $this->loads);
        $this->assertFalse($body['success']);
        $this->assertNull($body['data']);
    }

    public static function transportFailures(): array
    {
        return [
            'frontend'       => [['client' => 0], 'authentication_required', 401],
            'backend denied' => [['backend' => false], 'forbidden', 403],
            'method'         => [['method' => 'GET'], 'invalid_token', 403],
            'invalid token'  => [['validToken' => false], 'invalid_token', 403],
            'unknown task'   => [['task' => 'draft.resume'], 'invalid_request', 400],
            'native save'    => [['task' => 'article.save'], 'invalid_request', 400],
            'malformed'      => [['raw' => '{"draft_id":'], 'invalid_request', 400],
            'depth'          => [['raw' => str_repeat('{"nested":', 33) . '0' . str_repeat('}', 33)], 'invalid_request', 400],
            'scalar root'    => [['raw' => 'true'], 'invalid_request', 400],
        ];
    }

    public function testTheOperationsUseOneNativeEnvelopeAndReleaseTheSessionUnwrittenBeforeProviderWork(): void
    {
        [$detect] = $this->request('draft.detect', ['draft_id' => $this->draftId]);
        $this->assertSame(1, $this->loads);
        $this->assertTrue($this->releasedBeforeLoad, 'The session is released before the item is loaded.');
        // A request that wrote the session could write an older session over the request of a page that is left.
        $this->assertFalse($this->written, 'The session is released without writing it.');
        $this->assertTrue($detect['success']);
        $this->assertSame(['candidates' => [], 'conflict' => false], $detect['data']);
        [$obsolete, $headers] = $this->request('draft.detect', ['draft_id' => $this->draftId, 'cursor' => str_repeat('a', 32)]);
        $this->assertFalse($obsolete['success']);
        $this->assertSame('invalid_request', $obsolete['data']['code']);
        $this->assertSame(400, $headers['status']);
        $source  = $this->stored(7, 'Earlier')['draft_id'];
        [$saved] = $this->request('draft.preserve', ['draft_id' => $source, 'client_revision' => 2, 'payload' => [['jform[title]', 'Private selected value']]]);
        $this->assertTrue($saved['success']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $saved['data']['modified']);
        [$read] = $this->request('draft.read', ['draft_id' => $this->draftId, 'source_id' => $source]);
        $this->assertTrue($read['success']);
        $this->assertSame([['jform[title]', 'Private selected value']], $read['data']['payload']);
        [$close] = $this->request('draft.close', ['draft_id' => $source]);
        $this->assertSame([], $close['data']);
        $this->assertSame(1, (int) $this->db->setQuery('SELECT saved FROM #__autosave_drafts WHERE draft_id = ' . $this->db->quote($source))->loadResult());
        [$discard] = $this->request('draft.discard', ['draft_id' => $source]);
        $this->assertSame([], $discard['data']);
        $this->assertSame(0, (int) $this->db->setQuery('SELECT COUNT(*) FROM #__autosave_drafts WHERE draft_id = ' . $this->db->quote($source))->loadResult());
    }

    #[DataProvider('missingBindings')]
    public function testForeignMissingAndExpiredIdsCannotReachProvider(string $kind, string $code, int $status): void
    {
        $id = match ($kind) {
            'foreign' => $this->stored(8, 'Foreign')['draft_id'],
            'expired' => $this->stored(7, 'Expired', new Date('-8 days', 'UTC'))['draft_id'],
            default   => str_repeat('a', 32),
        };
        [$body, $headers] = $this->request('draft.detect', ['draft_id' => $id]);
        $this->assertSame(0, $this->loads, 'The item is never loaded for another owner\'s or a missing draft.');
        $this->assertFalse($body['success']);
        $this->assertSame($code, $body['data']['code']);
        $this->assertSame($status, $headers['status']);
    }

    public static function missingBindings(): array
    {
        return [['foreign', 'draft_not_found', 404], ['missing', 'draft_not_found', 404], ['expired', 'draft_expired', 410]];
    }

    public function testAFormKeepsAutosavingWhenItsItemIsClosedInAnotherTab(): void
    {
        // Closing the item in another tab releases its ID for editing; the native save of this form still works.
        $this->held = false;
        [$body]     = $this->request('draft.preserve', ['draft_id' => $this->draftId, 'client_revision' => 2, 'payload' => [['jform[title]', 'Kept']]]);
        $this->assertTrue($body['success']);
        $this->assertSame([['jform[title]', 'Kept']], $this->store->read(7, $this->draftId, $this->now)['payload']);

        // An item that another user checked out meanwhile is not autosaved.
        $this->record->checked_out = 99;
        [$body, $headers]          = $this->request('draft.preserve', ['draft_id' => $this->draftId, 'client_revision' => 3, 'payload' => [['jform[title]', 'Denied']]]);
        $this->assertSame('checkout_conflict', $body['data']['code']);
        $this->assertSame(409, $headers['status']);
        $this->assertSame([['jform[title]', 'Kept']], $this->store->read(7, $this->draftId, $this->now)['payload']);
    }

    public function testUnexpectedFailuresExposeNeitherPayloadNorInternalMessages(): void
    {
        $this->failModel = true;
        $logger          = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')
            ->with('An unexpected Autosave request failure occurred.', ['exception_class' => \RuntimeException::class]);
        [$body, $headers] = $this->request('draft.detect', ['draft_id' => $this->draftId], ['logger' => $logger]);
        $this->assertSame(500, $headers['status']);
        $this->assertSame('internal_error', $body['data']['code']);
        $this->assertSame('The Autosave request could not be completed.', $body['message']);
        $this->assertStringNotContainsString('Private', json_encode($body));
    }

    private function request(string $task, array $payload, array $options = []): array
    {
        $input       = new AutosaveTestInput($options['task'] ?? $task, $options['raw'] ?? json_encode($payload), $options['method'] ?? 'POST', $options['contentType'] ?? 'Application/JSON; charset=utf-8', $options['token'] ?? 'token', $options['length'] ?? null);
        $user        = $this->createMock(User::class);
        $user->id    = $options['owner'] ?? 7;
        $user->guest = $options['guest'] ?? false;
        $user->method('authorise')->with('core.login.admin')->willReturn($options['backend'] ?? true);
        // As User::getTimezone() does, the user always has a time zone, in which the endpoint shows dates.
        $user->method('getTimezone')->willReturn(new \DateTimeZone('UTC'));
        $this->released = false;
        $session        = $this->createStub(SessionInterface::class);
        $session->method('get')->willReturnCallback(fn (string $name) => $name === 'registry' ? $this->heldState() : null);
        $session->method('abort')->willReturnCallback(function (): bool {
            $this->released = true;

            return true;
        });
        $session->method('close')->willReturnCallback(function (): void {
            $this->written = true;
        });
        $headers = [];
        $app     = $this->createMock(CMSApplication::class);
        $app->method('getName')->willReturn(($options['client'] ?? 1) === 1 ? 'administrator' : 'site');
        $app->method('isClient')->with('administrator')->willReturn(($options['client'] ?? 1) === 1);
        $app->method('getClientId')->willReturn($options['client'] ?? 1);
        $app->method('getInput')->willReturn($input);
        $app->method('getIdentity')->willReturn($user);
        $app->method('getSession')->willReturn($session);
        $app->method('checkToken')->willReturn($options['validToken'] ?? true);
        $app->method('bootComponent')->willReturn($this->component);
        $app->method('setHeader')->willReturnCallback(static function (string $name, mixed $value) use (&$headers): void {
            $headers[$name] = $value;
        });
        $app->expects($this->never())->method('close');
        $app->expects($this->never())->method('sendHeaders');
        $app->expects($this->never())->method('getMessageQueue');
        if (isset($options['logger'])) {
            $app->method('getLogger')->willReturn($options['logger']);
        }
        $dispatcher          = new Dispatcher();
        self::$dispatchers[] = $dispatcher;
        $app->method('getDispatcher')->willReturn($dispatcher);
        $plugin = new Autosave(['params' => '{}']);
        $plugin->setApplication($app);
        $plugin->setDatabase($this->db);
        $app->method('bootPlugin')->with('autosave', 'system')->willReturn($plugin);
        Factory::$application = $app;
        ob_start();
        try {
            // The administrator wrapper requires this unchanged core route once per HTTP request.
            // Include its target directly so repeated requests execute within this test process.
            require JPATH_SITE . '/components/com_ajax/ajax.php';
            $raw = ob_get_contents();
        } finally {
            ob_end_clean();
        }
        $body = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        $this->assertSame(['success', 'message', 'messages', 'data'], array_keys($body));
        $this->assertNull($body['messages']);

        // A request that com_ajax refuses never reaches the endpoint.
        if ($body['data'] !== null) {
            $this->assertSame('no-store', $headers['Cache-Control']);
        }

        return [$body, $headers];
    }
}
