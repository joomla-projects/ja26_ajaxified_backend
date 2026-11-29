<?php

namespace Joomla\Tests\Unit\Libraries\Cms\Autosave\Stub;

use Joomla\CMS\Application\CMSApplicationInterface;
use Joomla\CMS\Autosave\AutosaveServiceInterface;
use Joomla\CMS\Dispatcher\DispatcherInterface;
use Joomla\CMS\Extension\ComponentInterface;
use Joomla\CMS\MVC\Factory\MVCFactoryInterface;
use Joomla\CMS\MVC\Factory\MVCFactoryServiceInterface;

final class ResolverTestCapableComponent implements ComponentInterface, AutosaveServiceInterface, MVCFactoryServiceInterface
{
    /**
     * @param  array<string, mixed>|list<string>  $contexts  Context map or deliberately invalid list.
     */
    public function __construct(
        private readonly array $contexts,
        private readonly MVCFactoryInterface $factory,
        private readonly bool $fail = false
    ) {
    }

    /**
     * @return  array<string, mixed>|list<string>
     */
    public function getAutosaveContexts(): array
    {
        if ($this->fail) {
            throw new \RuntimeException('private context failure');
        }

        return $this->contexts;
    }

    public function getMVCFactory(): MVCFactoryInterface
    {
        return $this->factory;
    }

    public function getDispatcher(CMSApplicationInterface $application): DispatcherInterface
    {
        throw new \LogicException('Not used by this test.');
    }
}
