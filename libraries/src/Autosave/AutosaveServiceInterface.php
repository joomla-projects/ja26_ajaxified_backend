<?php

/**
 * Joomla! Content Management System
 *
 * @copyright  (C) 2026 Open Source Matters, Inc. <https://www.joomla.org>
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace Joomla\CMS\Autosave;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * The interface for a component whose administrator edit forms keep drafts.
 *
 * @since  __DEPLOY_VERSION__
 */
interface AutosaveServiceInterface
{
    /**
     * Returns the contexts whose edit forms keep drafts, with their options.
     *
     * The context names the component and the view, model and controller of its edit form,
     * e.g. com_content.article. The options are:
     * - scope:    The request variables that tell where a new item belongs, as the controller
     *             appends them to the edit URL, e.g. ['extension'] for a category.
     * - form:     The start of the form name, when the model does not name its form after the context.
     *
     * The model of the context saves the item to a table, as AdminModel does.
     *
     * @return  array<string, array{scope?: string[], form?: string}>
     *
     * @since   __DEPLOY_VERSION__
     */
    public function getAutosaveContexts(): array;
}
