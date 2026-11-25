<?php

/**
 * @package     Joomla.UnitTest
 * @copyright   (C) 2026 Open Source Matters, Inc. <https://www.joomla.org>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace Joomla\Tests\Unit\Component\Autosave\Administrator;

use Joomla\CMS\Application\CMSApplication;
use Joomla\CMS\Extension\ComponentInterface;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\Form;
use Joomla\CMS\MVC\Factory\MVCFactoryInterface;
use Joomla\Component\Guidedtours\Administrator\Model\StepModel;
use Joomla\Component\Workflow\Administrator\Model\StageModel;
use Joomla\Component\Workflow\Administrator\Model\TransitionModel;
use Joomla\Component\Workflow\Administrator\Model\WorkflowModel;
use Joomla\Event\Dispatcher;
use Joomla\Input\Input;
use Joomla\Tests\Unit\Libraries\Cms\Autosave\NativeReadFixture;
use Joomla\Tests\Unit\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** Native form state must remain authoritative even when the endpoint request disagrees. */
class NativeFormStateTest extends UnitTestCase
{
    use NativeReadFixture;

    private mixed $previousApplication;

    protected function setUp(): void
    {
        parent::setUp();
        $this->installNativeReadFixture();
        $this->previousApplication = Factory::$application;
        $application               = $this->createMock(CMSApplication::class);
        $application->method('getInput')->willReturn(new Input(['extension' => 'com_users', 'tour_id' => 99]));
        $application->method('getDispatcher')->willReturn(new Dispatcher());
        $application->method('bootComponent')->willReturn($this->createMock(ComponentInterface::class));
        Factory::$application = $application;
    }

    protected function tearDown(): void
    {
        Factory::$application = $this->previousApplication;
        $this->restoreNativeReadFixture();
        parent::tearDown();
    }

    #[DataProvider('formPermissions')]
    public function testOrdinaryFormsRetainEditStateRestrictions(string $class, bool $allowed): void
    {
        $form = new Form('ordinary.permissions');
        $form->load('<form><field name="id" type="hidden"/><field name="published" type="list"/>'
            . '<field name="default" type="radio"/><field name="created" type="calendar"/>'
            . '<field name="modified" type="calendar"/><field name="language" type="text"/>'
            . '<field name="from_stage_id" type="sql"/><field name="to_stage_id" type="sql"/></form>');
        $form->setValue('id', null, 99);
        $model = $this->getMockBuilder($class)
            ->setConstructorArgs([['ignore_request' => true], $this->createMock(MVCFactoryInterface::class)])
            ->onlyMethods(['loadForm', 'getItem', 'canEditState'])->getMock();
        $model->method('loadForm')->willReturn($form);
        $item = (object) ['id' => 42, 'workflow_id' => 7];
        $model->expects($this->once())->method('getItem')->with(42)->willReturn($item);
        $model->expects($this->once())->method('canEditState')
            ->with($this->callback(static fn ($item) => $item->id === 42))->willReturn($allowed);
        $model->setDatabase(Factory::$database);

        $this->assertSame($form, $model->getForm(['id' => 42], false));
        $this->assertSame($allowed ? null : 'true', $form->getFieldAttribute('published', 'disabled'));
        $this->assertSame($allowed ? null : 'unset', $form->getFieldAttribute('published', 'filter'));
        if ($class === TransitionModel::class) {
            $where = $form->getFieldAttribute('from_stage_id', 'sql_where');
            $this->assertStringContainsString('workflow_id = 7', $where);
        }
    }

    public static function formPermissions(): array
    {
        $cases = [];
        foreach ([WorkflowModel::class, StageModel::class, TransitionModel::class, StepModel::class] as $class) {
            foreach ([true, false] as $allowed) {
                $cases[] = [$class, $allowed];
            }
        }

        return $cases;
    }
}
