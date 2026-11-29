<?php

/**
 * @package     Joomla.UnitTest
 * @subpackage  Autosave
 *
 * @copyright  (C) 2026 Open Source Matters, Inc. <https://www.joomla.org>
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace Joomla\Tests\Unit\Libraries\Cms\Autosave;

use Joomla\CMS\Application\CMSApplicationInterface;
use Joomla\CMS\Autosave\AutosaveContextResolver;
use Joomla\CMS\Autosave\AutosaveException;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Component\ComponentRecord;
use Joomla\CMS\Extension\MVCComponent;
use Joomla\CMS\MVC\Factory\MVCFactoryInterface;
use Joomla\Tests\Unit\Libraries\Cms\Autosave\Stub\ResolverTestCapableComponent;
use Joomla\Tests\Unit\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Tests that only the contexts an enabled component declares keep drafts.
 *
 * @since  __DEPLOY_VERSION__
 */
class AutosaveContextResolverTest extends UnitTestCase
{
    private mixed $previousComponents;

    protected function setUp(): void
    {
        parent::setUp();
        $components               = new \ReflectionProperty(ComponentHelper::class, 'components');
        $this->previousComponents = $components->getValue();
        $components->setValue(null, [
            'com_example'  => new ComponentRecord(['option' => 'com_example', 'enabled' => 1]),
            'com_disabled' => new ComponentRecord(['option' => 'com_disabled', 'enabled' => 0]),
        ]);
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(ComponentHelper::class, 'components'))->setValue(null, $this->previousComponents);
        parent::tearDown();
    }

    public function testDeclaredContextResolvesItsProvider(): void
    {
        $application = $this->createMock(CMSApplicationInterface::class);
        $application->expects($this->once())->method('bootComponent')->with('com_example')
            ->willReturn($this->component(['com_example.record' => ['scope' => ['extension']]]));

        $this->assertSame('com_example.record', (new AutosaveContextResolver($application))->resolve('com_example.record')->getContext());
    }

    public static function unsupportedProvider(): array
    {
        return [
            'undeclared context'   => ['com_example.other', ['com_example.record' => []]],
            'list instead of map'  => ['com_example.record', ['com_example.record']],
            'options not an array' => ['com_example.record', ['com_example.record' => true]],
            'no component name'    => ['record', ['com_example.record' => []]],
            'failing declaration'  => ['com_example.record', null],
        ];
    }

    #[DataProvider('unsupportedProvider')]
    public function testOtherContextsAreUnsupported(string $context, ?array $contexts): void
    {
        $component = $contexts === null
            ? new ResolverTestCapableComponent([], $this->createStub(MVCFactoryInterface::class), true)
            : $this->component($contexts);

        $this->assertUnsupported($this->applicationReturning($component), $context);
    }

    public function testDisabledOrMissingComponentsAreNeverBooted(): void
    {
        $application = $this->createMock(CMSApplicationInterface::class);
        $application->expects($this->never())->method('bootComponent');

        $this->assertUnsupported($application, 'com_disabled.record');
    }

    public function testComponentWithoutTheInterfaceOrThatFailsToBootIsUnsupported(): void
    {
        $this->assertUnsupported($this->applicationReturning($this->createStub(MVCComponent::class)), 'com_example.record');

        $application = $this->createStub(CMSApplicationInterface::class);
        $application->method('bootComponent')->willThrowException(new \RuntimeException('private boot failure'));
        $this->assertUnsupported($application, 'com_example.record');
    }

    private function component(array $contexts): ResolverTestCapableComponent
    {
        return new ResolverTestCapableComponent($contexts, $this->createStub(MVCFactoryInterface::class));
    }

    private function applicationReturning(object $component): CMSApplicationInterface
    {
        $application = $this->createStub(CMSApplicationInterface::class);
        $application->method('bootComponent')->willReturn($component);

        return $application;
    }

    private function assertUnsupported(CMSApplicationInterface $application, string $context): void
    {
        try {
            (new AutosaveContextResolver($application))->resolve($context);
            $this->fail('The unsupported context was accepted.');
        } catch (AutosaveException $exception) {
            $this->assertSame('unsupported_context', $exception->getErrorCode());
        }
    }
}
