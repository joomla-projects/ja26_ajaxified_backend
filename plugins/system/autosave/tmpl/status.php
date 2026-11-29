<?php

/**
 * @package     Joomla.Plugin
 * @subpackage  System.autosave
 *
 * @copyright   (C) 2026 Open Source Matters, Inc. <https://www.joomla.org>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

\defined('_JEXEC') or die;

use Joomla\CMS\Autosave\DraftView;
use Joomla\CMS\Language\Text;

/**
 * The autosave status, shown at the end of the page toolbar, which stays in sight while the form scrolls.
 *
 * Routine autosaves change the text silently; only a state that needs attention is announced.
 * An unchanged form shows nothing.
 */
$statusStates = [
    'clean'       => [null, null],
    'detecting'   => [null, null],
    'dirty'       => ['PLG_SYSTEM_AUTOSAVE_DRAFT_STATE_PRESERVING', 'icon-spinner icon-spin'],
    'preserving'  => ['PLG_SYSTEM_AUTOSAVE_DRAFT_STATE_PRESERVING', 'icon-spinner icon-spin'],
    'preserved'   => ['PLG_SYSTEM_AUTOSAVE_DRAFT_STATE_PRESERVED', 'icon-check'],
    'offline'     => ['PLG_SYSTEM_AUTOSAVE_DRAFT_STATE_OFFLINE', 'icon-exclamation-triangle'],
    'conflict'    => ['PLG_SYSTEM_AUTOSAVE_DRAFT_STATE_CONFLICT', 'icon-exclamation-triangle'],
    'unavailable' => ['PLG_SYSTEM_AUTOSAVE_DRAFT_STATE_UNAVAILABLE', 'icon-exclamation-triangle'],
    'discarded'   => ['PLG_SYSTEM_AUTOSAVE_DRAFT_STATE_DISCARDED', 'icon-times'],
];
?>
<div id="<?php echo DraftView::CONTROLS_ID; ?>-status" class="d-flex align-items-center gap-2 ms-3" data-draft-status-bar>
    <span data-draft-status aria-busy="false" title="<?php echo htmlspecialchars(Text::_('PLG_SYSTEM_AUTOSAVE_DRAFT_SAVE_HELP'), ENT_QUOTES, 'UTF-8'); ?>">
        <?php foreach ($statusStates as $statusState => [$statusText, $statusIcon]) : ?>
            <span data-draft-state="<?php echo $statusState; ?>" <?php echo $statusState === 'unavailable' ? '' : 'hidden'; ?>>
                <?php if ($statusText !== null) : ?>
                    <span class="<?php echo $statusIcon; ?>" aria-hidden="true"></span>
                    <?php echo Text::_($statusText); ?>
                <?php endif; ?>
            </span>
        <?php endforeach; ?>
    </span>
    <button type="button" class="btn btn-primary" data-draft-action="retry" hidden>
        <span class="icon-refresh" aria-hidden="true"></span>
        <?php echo Text::_('PLG_SYSTEM_AUTOSAVE_ACTION_RETRY'); ?>
    </button>
    <span class="visually-hidden" role="status" data-draft-announce></span>
</div>
