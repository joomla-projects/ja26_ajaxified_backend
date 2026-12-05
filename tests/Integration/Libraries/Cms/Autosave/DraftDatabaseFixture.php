<?php

/**
 * @package     Joomla.IntegrationTest
 * @copyright   (C) 2026 Open Source Matters, Inc. <https://www.joomla.org>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace Joomla\Tests\Integration\Libraries\Cms\Autosave;

use Joomla\CMS\Autosave\DraftStore;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Component\ComponentRecord;
use Joomla\CMS\Date\Date;
use Joomla\Tests\Integration\DBTestTrait;
use PHPUnit\Framework\Attributes\After;

/**
 * The draft table, an empty draft store and the administrator components, enabled.
 */
trait DraftDatabaseFixture
{
    use DBTestTrait;

    private DraftStore $store;
    private Date $now;
    private mixed $previousComponents;

    public function getSchemasToLoad(): array
    {
        return ['autosave.sql'];
    }

    private function initializeStore(): void
    {
        $this->db->setQuery('DELETE FROM #__autosave_drafts')->execute();
        $this->now   = new Date('2026-10-11 00:00:00', 'UTC');
        $this->store = new DraftStore($this->db);

        // The components that a request has loaded, so that the enabled check reads no extension table.
        $components               = new \ReflectionProperty(ComponentHelper::class, 'components');
        $this->previousComponents = $components->getValue();
        $components->setValue(null, array_map(
            static fn (string $option): ComponentRecord => new ComponentRecord(['option' => $option, 'enabled' => 1]),
            array_combine($options = array_map('basename', glob(JPATH_ADMINISTRATOR . '/components/com_*', GLOB_ONLYDIR)), $options)
        ));
    }

    #[After]
    protected function restoreComponents(): void
    {
        if (isset($this->previousComponents)) {
            (new \ReflectionProperty(ComponentHelper::class, 'components'))->setValue(null, $this->previousComponents);
        }
    }
}
