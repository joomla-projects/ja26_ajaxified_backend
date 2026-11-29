<?php

/**
 * @package     Joomla.Administrator
 * @subpackage  com_workflow
 *
 * @copyright   (C) 2026 Open Source Matters, Inc. <https://www.joomla.org>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace Joomla\Component\Workflow\Administrator\Extension;

use Joomla\CMS\Autosave\AutosaveServiceInterface;
use Joomla\CMS\Extension\MVCComponent;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

final class WorkflowComponent extends MVCComponent implements AutosaveServiceInterface
{
    /**
     * Returns the contexts whose edit forms keep drafts.
     *
     * @return  array
     *
     * @since   __DEPLOY_VERSION__
     */
    public function getAutosaveContexts(): array
    {
        return [
            'com_workflow.workflow'   => ['scope' => ['extension']],
            'com_workflow.stage'      => ['scope' => ['workflow_id', 'extension'], 'form' => 'com_workflow.state'],
            'com_workflow.transition' => ['scope' => ['workflow_id', 'extension']],
        ];
    }
}
