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
 * Event observers for the local_shula plugin.
 *
 * This file registers the various Moodle events that the plugin listens to
 * and maps them to the observer class methods.
 *
 * @package    local_shula
 * @copyright  2026 Michael Levinov <michael@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$observers = [
    [
        'eventname'   => '\core\event\course_module_created',
        'callback'    => '\local_shula\observer::course_module_created',
        'internal'    => false,
    ],
    [
        'eventname'   => '\core\event\course_module_deleted',
        'callback'    => '\local_shula\observer::course_module_deleted',
        'internal'    => false,
    ],
    [
        'eventname'   => '\core\event\course_restored',
        'callback'    => '\local_shula\observer::course_restored',
        'internal'    => false,
    ],
    [
        // An activity restored from the course recycle bin fires no
        // course_module_created, and course_restored covers whole courses only.
        'eventname'   => '\tool_recyclebin\event\course_bin_item_restored',
        'callback'    => '\local_shula\observer::course_bin_item_restored',
        'internal'    => false,
    ],
    [
        'eventname'   => '\core\event\course_updated',
        'callback'    => '\local_shula\observer::course_updated',
        'internal'    => false,
    ],
    [
        'eventname'   => '\core\event\course_section_created',
        'callback'    => '\local_shula\observer::course_section_created',
        'internal'    => false,
    ],
    [
        'eventname'   => '\core\event\course_section_updated',
        'callback'    => '\local_shula\observer::course_section_updated',
        'internal'    => false,
    ],
    [
        'eventname'   => '\core\event\course_section_deleted',
        'callback'    => '\local_shula\observer::course_section_deleted',
        'internal'    => false,
    ],
    [
        'eventname'   => '\core\event\course_module_updated',
        'callback'    => '\local_shula\observer::course_module_updated',
        'internal'    => false,
    ],
    [
        // Cleanup only. The deletion notice to Shula is queued earlier, from the
        // before_course_deleted hook (db/hooks.php), while the course still exists.
        'eventname'   => '\core\event\course_deleted',
        'callback'    => '\local_shula\observer::course_deleted_cleanup',
        'internal'    => false,
    ],
];
