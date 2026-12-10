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
 * Tells Shula when a course it knows is deleted.
 *
 * @package    local_shula
 * @copyright  2026 Michael Levinov <michael@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula\hook;

use core_course\hook\before_course_deleted;
use local_shula\service\category_state;
use local_shula\service\course_registry;
use local_shula\service\payload_builder;

/**
 * Class course_deletion
 *
 * Runs on core's before_course_deleted hook, which delete_course() dispatches
 * before it removes any content: the course record is still whole and its
 * activities still exist. On Moodle 5.x the hook runs once, when the deletion
 * is requested, even when cron removes the course later.
 *
 * The notice is the same lti_tool_deleted message that removing the course's
 * Shula tool sends, with the course snapshot taken here, so send_webhook
 * delivers it without reading a course that is gone by then.
 */
final class course_deletion {
    /**
     * Queues the deletion notice for a course Shula has accepted data for,
     * and removes the course's own Shula AI setting.
     *
     * Moodle dispatches hooks without a try/catch, so an exception escaping
     * this method would stop delete_course() halfway. Nothing may escape: a
     * notice that cannot be queued is reported and the deletion goes on.
     *
     * @param before_course_deleted $hook The hook, carrying the course record.
     * @return void
     */
    public static function before_course_deleted(before_course_deleted $hook): void {
        try {
            $course = $hook->course;
            // The course's own Shula AI setting goes with it.
            if (category_state::get_course_override((int)$course->id) !== null) {
                category_state::set_course_override((int)$course->id, null);
            }
            if (!course_registry::is_known((int)$course->id)) {
                // Shula never accepted data for this course, so there is
                // nothing to withdraw, and its id is not Shula's to know.
                return;
            }

            $task = new \local_shula\task\send_webhook();
            $task->set_custom_data([
                'event_type'  => 'lti_tool_deleted',
                'courseid'    => (int)$course->id,
                'cmid'        => null,
                'modname'     => 'course',
                'course_item' => payload_builder::build_course_item($course),
            ]);
            \core\task\manager::queue_adhoc_task($task);
        } catch (\Throwable $e) {
            debugging('local_shula: could not queue the deletion notice for course '
                . ($hook->course->id ?? '?') . ': ' . $e->getMessage(), DEBUG_NORMAL);
        }
    }
}
