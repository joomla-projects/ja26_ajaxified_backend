<?php

/**
 * @package     Joomla.UnitTest
 * @subpackage  Autosave
 *
 * @copyright   (C) 2026 Open Source Matters, Inc. <https://www.joomla.org>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace Joomla\Tests\Unit\Libraries\Cms\Autosave;

use Joomla\CMS\Table\Table;

/**
 * Table rows for draft revisions, without a database.
 *
 * @since  __DEPLOY_VERSION__
 */
trait DraftRowFixture
{
    /**
     * A table row holding the scalar columns of an item, as Table::load() would,
     * plus the columns that change without the item being saved.
     *
     * @param   object  $item  The item.
     * @param   string  $key   The primary key of the table.
     *
     * @return  Table
     *
     * @since   __DEPLOY_VERSION__
     */
    private function row(object $item, string $key = 'id'): Table
    {
        $row     = $this->createStub(Table::class);
        $columns = array_filter((array) $item, static fn ($value) => \is_scalar($value) || $value === null)
            + ['lft' => 1, 'rgt' => 2, 'hits' => 0, 'checked_out_time' => null];

        foreach ($columns as $column => $value) {
            $row->$column = $value;
        }

        $row->method('load')->willReturn(true);
        $row->method('getKeyName')->willReturn($key);
        $row->method('getColumnAlias')->willReturnArgument(0);
        $row->method('getFields')->willReturn(array_fill_keys(array_keys($columns), null));

        return $row;
    }
}
