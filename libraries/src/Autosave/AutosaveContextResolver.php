<?php

/**
 * Joomla! Content Management System
 *
 * @copyright  (C) 2026 Open Source Matters, Inc. <https://www.joomla.org>
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace Joomla\CMS\Autosave;

use Joomla\CMS\Application\CMSApplicationInterface;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\MVC\Factory\MVCFactoryServiceInterface;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Resolve the draft provider of a context that an enabled component declares.
 *
 * @since  __DEPLOY_VERSION__
 */
final class AutosaveContextResolver
{
    /**
     * Constructor.
     *
     * @param   CMSApplicationInterface  $application  The current application.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function __construct(private readonly CMSApplicationInterface $application)
    {
    }

    /**
     * Resolve a context, e.g. com_content.article, to the provider of its drafts.
     *
     * @param   string  $context  The context.
     *
     * @return  DraftProvider
     *
     * @throws  AutosaveException  When no enabled component declares the context.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function resolve(string $context): DraftProvider
    {
        $option = strstr($context, '.', true);

        try {
            $component = $option && ComponentHelper::isEnabled($option) ? $this->application->bootComponent($option) : null;
            $contexts  = $component instanceof AutosaveServiceInterface ? $component->getAutosaveContexts() : [];
        } catch (\Throwable) {
            $component = null;
        }

        if (!$component instanceof MVCFactoryServiceInterface || !\is_array($contexts[$context] ?? null)) {
            throw new AutosaveException('unsupported_context', 'The Autosave context is not supported.');
        }

        $scope = array_values(array_filter((array) ($contexts[$context]['scope'] ?? []), 'is_string'));

        return new DraftProvider($context, $scope, $component->getMVCFactory(), $this->application);
    }
}
