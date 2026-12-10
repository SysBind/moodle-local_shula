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
 * Recognition of modules Shula itself published into a course.
 *
 * @package    local_shula
 * @copyright  2026 Michael Levinov <michael@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula\service;

/**
 * Recognises a module by the reserved idnumber prefix Shula's publication
 * stamped on every module it created (plugin 1.3 and 1.4).
 *
 * Such a module carries Shula's own output, so it must never be sent back to
 * Shula as course material: the observer reports nothing for it, and the
 * payload builder sends it flagged and without content. The plugin
 * no longer publishes, but modules published earlier can remain in a course.
 */
class managed_module {
    /** @var string The idnumber prefix of a module Shula published. */
    public const IDNUMBER_PREFIX = 'shula:';

    /**
     * Reports whether an idnumber carries the reserved Shula prefix.
     *
     * @param string|null $idnumber The course-module idnumber, possibly null.
     * @return bool True when the module was published by Shula.
     */
    public static function is_managed_idnumber($idnumber): bool {
        if (!is_string($idnumber) || $idnumber === '') {
            return false;
        }
        return strpos($idnumber, self::IDNUMBER_PREFIX) === 0;
    }
}
