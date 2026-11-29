<?php

/**
 * @package     Joomla.IntegrationTest
 * @copyright   (C) 2026 Open Source Matters, Inc. <https://www.joomla.org>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace Joomla\Tests\Integration\Component\Autosave\Administrator;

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
use Joomla\Tests\Unit\Component\Autosave\Administrator\NativeContextDraftTest;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;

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
        $key        = $entity === 'Language' ? 'lang_id' : ($entity === 'Filter' ? 'filter_id' : 'id');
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
        $input = new Input(['option' => $component, $key => $create ? '' : '42', 'controller' => $name, 'task' => $create ? 'apply' : $task]);

        if ($outcome !== 'absent') {
            $input->post->set('autosave', ['draft_id' => $submitted['draft_id']]);
        }

        [$app] = $this->controllerApplication($input);
        $app->method('isClient')->willReturnCallback(static fn (string $client): bool => $client === ($outcome === 'site' ? 'site' : 'administrator'));
        $app->method('getLogger')->willReturn(new NullLogger());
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
        $handler = self::handler($component, $entity);
        $plugin->$handler(new AfterSaveEvent($handler, [
            'context' => $outcome === 'nested' ? ($context === 'com_content.article' ? 'com_categories.category' : 'com_content.article') : $context,
            'subject' => $table,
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

    public static function saves(): array
    {
        $cases = [];

        foreach (array_merge([['com_content', 'Article'], ['com_categories', 'Category']], NativeContextDraftTest::contexts()) as [$component, $entity]) {
            $cases[$component . '.' . $entity] = [$component, $entity, 'apply', 'success'];
        }

        foreach (['save', 'save2new', 'save2copy', 'save2menu', 'editAssociations', 'create'] as $task) {
            $cases['Article ' . $task] = ['com_content', 'Article', $task, 'success'];
        }

        foreach (['absent', 'unavailable', 'site', 'nested'] as $outcome) {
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

    private static function handler(string $component, string $entity): string
    {
        if (\in_array($component . '.' . $entity, ['com_languages.Language', 'com_modules.Module', 'com_templates.Style'], true)) {
            return 'onExtensionAfterSave';
        }

        return $component . '.' . $entity === 'com_users.Group' ? 'onUserAfterSaveGroup' : 'onContentAfterSave';
    }
}
