<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * A category_state whose subtree reset fails part-way through.
 *
 * @package    local_shula
 * @category   test
 * @copyright  2026 Avi Levy <avi@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula\tests\fixtures;

use local_shula\service\category_state;

/**
 * Removes the first setting of a reset, then fails on the second.
 */
class failing_category_state extends category_state {
    /** @var int The settings removed so far. */
    public static $removed = 0;

    /**
     * Removes one setting, or fails once one has been removed.
     *
     * @param string $name The setting name.
     * @return void
     * @throws \RuntimeException On the second setting.
     */
    protected static function unset_key(string $name): void {
        if (self::$removed >= 1) {
            throw new \RuntimeException('Simulated failure.');
        }
        parent::unset_key($name);
        self::$removed++;
    }
}
