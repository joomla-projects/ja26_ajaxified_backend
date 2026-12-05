<?php

/**
 * @package     Joomla.IntegrationTest
 * @copyright   (C) 2026 Open Source Matters, Inc. <https://www.joomla.org>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace Joomla\Tests\Integration\Plugin\System\Autosave\Extension;

use Joomla\CMS\Autosave\AutosaveException;
use Joomla\CMS\Dispatcher\ComponentDispatcherFactoryInterface;
use Joomla\CMS\Event\Model\AfterSaveEvent;
use Joomla\CMS\MVC\Factory\MVCFactoryInterface;
use Joomla\CMS\Table\Table;
use Joomla\Database\DatabaseInterface;
use Joomla\Input\Input;
use Joomla\Plugin\System\Autosave\Extension\Autosave;
use Joomla\Tests\Integration\DBTestInterface;
use Joomla\Tests\Integration\IntegrationTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;

/**
 * A native save clears the user's drafts of the saved item and closes the draft submitted with the form.
 */
class NativeContextSaveTest extends IntegrationTestCase implements DBTestInterface
{
    use NativeControllerFixture;

    #[DataProvider('saves')]
    public function testANativeSaveClearsTheDraftsOfTheSavedItem(string $component, string $entity, string $task, string $outcome): void
    {
        $name       = strtolower($entity);
        $context    = $component . '.' . $name;
        $create     = $task === 'create';
        $result     = $create || $task === 'save2copy' ? 84 : 42;
        $descriptor = [
            'context'  => $context, 'target' => $create ? null : '42', 'scope' => $create ? ['container' => 'where-it-belongs'] : [],
            'revision' => $create ? null : 'rendered', 'excluded_fields' => [],
        ];

        $submitted = $this->stored(7, $descriptor, 'Submitted');
        $otherTab  = $this->stored(7, $descriptor, 'Another tab');
        // Drafts of another user and of another item are never cleared by this save.
        $foreign   = $this->stored(8, $descriptor, 'Another user');
        $elsewhere = $this->stored(7, ['target' => '43', 'scope' => []] + $descriptor, 'Another item');

        // ComponentDispatcher splits a task such as article.apply into the controller and its task before the save.
        $request = match ($outcome) {
            'no task'           => ['controller' => '', 'task' => ''],
            'task without item' => ['controller' => '', 'task' => 'apply'],
            'not a save task'   => ['controller' => $name, 'task' => 'publish'],
            default             => ['controller' => $name, 'task' => $create ? 'apply' : $task],
        };
        $input = new Input(['option' => $component, 'id' => $create ? '' : '42'] + $request);

        if ($outcome !== 'absent') {
            $input->post->set('autosave', ['draft_id' => $submitted['draft_id']]);
        }

        [$app] = $this->controllerApplication($input);
        $app->method('isClient')->willReturnCallback(static fn (string $client): bool => $client === ($outcome === 'site' ? 'site' : 'administrator'));
        // A failure never fails the native save, and only the class of the exception is logged.
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($outcome === 'unavailable' ? $this->once() : $this->never())->method('warning')
            ->with('Optional draft reconciliation failed.', ['exception_class' => \RuntimeException::class]);
        $app->method('getLogger')->willReturn($logger);
        // Clearing the drafts of a native save never loads the saved item again.
        $factory = $this->createMock(MVCFactoryInterface::class);
        $factory->expects($this->never())->method('createModel');
        $class  = 'Joomla\\Component\\' . ucfirst(substr($component, 4)) . '\\Administrator\\Extension\\' . ucfirst(substr($component, 4)) . 'Component';
        $native = new $class($this->createStub(ComponentDispatcherFactoryInterface::class));
        $native->setMVCFactory($factory);
        $app->method('bootComponent')->willReturn($native);

        $unavailable = $this->createStub(DatabaseInterface::class);
        $unavailable->method('createQuery')->willThrowException(new \RuntimeException('Draft storage unavailable'));
        $plugin = new Autosave(['params' => '{}']);
        $plugin->setApplication($app);
        $plugin->setDatabase($outcome === 'unavailable' ? $unavailable : $this->db);

        $table = $this->createStub(Table::class);
        $table->method('getId')->willReturn($result);
        $handler = self::handler($context);
        $plugin->$handler(new AfterSaveEvent($handler, [
            'context' => $outcome === 'nested' ? 'com_categories.category' : $context,
            'subject' => $outcome === 'no table' ? new \stdClass() : $table,
            'isNew'   => $result !== 42,
            'data'    => [],
        ]));

        // The saved item is the source of truth. A new item or a copy is another item, so the drafts it was
        // created from stay; the submitted form is closed in every case.
        $saved = \in_array($outcome, ['success', 'absent'], true);
        $this->assertSame(!$saved || $create || $task === 'save2copy', $this->exists(7, $otherTab['draft_id']));
        $this->assertTrue($this->exists(8, $foreign['draft_id']), 'Another user keeps their draft.');
        $this->assertTrue($this->exists(7, $elsewhere['draft_id']), 'Another item keeps its draft.');

        if ($outcome === 'absent') {
            $this->assertSame($create || $task === 'save2copy', $this->exists(7, $submitted['draft_id']));

            return;
        }

        $this->assertSame($saved ? 1 : 0, $this->store->read(7, $submitted['draft_id'], $this->now)['saved']);
    }

    /**
     * Every context is saved through the same handler, so one context of each save event is saved.
     */
    public static function saves(): array
    {
        $cases = [];

        foreach ([['com_content', 'Article'], ['com_modules', 'Module'], ['com_users', 'Group']] as [$component, $entity]) {
            $cases[$component . '.' . $entity] = [$component, $entity, 'apply', 'success'];
        }

        foreach (['save', 'save2new', 'save2copy', 'save2menu', 'editAssociations', 'create'] as $task) {
            $cases['Article ' . $task] = ['com_content', 'Article', $task, 'success'];
        }

        foreach (['absent', 'unavailable', 'site', 'nested', 'no task', 'task without item', 'not a save task', 'no table'] as $outcome) {
            $cases['Article ' . $outcome] = ['com_content', 'Article', 'apply', $outcome];
        }

        $cases['new Article without draft'] = ['com_content', 'Article', 'create', 'absent'];

        return $cases;
    }

    private function stored(int $owner, array $descriptor, string $title): array
    {
        return $this->store->preserve($this->store->prepare($owner, $descriptor, $this->now), 1, [['jform[title]', $title]], $this->now);
    }

    private function exists(int $owner, string $id): bool
    {
        try {
            $this->store->read($owner, $id, $this->now);

            return true;
        } catch (AutosaveException $exception) {
            $this->assertSame('draft_not_found', $exception->getErrorCode());

            return false;
        }
    }

    private static function handler(string $context): string
    {
        return ['com_modules.module' => 'onExtensionAfterSave', 'com_users.group' => 'onUserAfterSaveGroup'][$context] ?? 'onContentAfterSave';
    }
}
