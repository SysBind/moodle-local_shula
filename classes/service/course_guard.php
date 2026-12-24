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
 * Whether a course is still there for the plugin's tasks to work on.
 *
 * @package    local_shula
 * @copyright  2026 Michael Levinov <michael@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula\service;

/**
 * Class course_guard
 *
 * A task queued for a course can run after the course is gone. Moodle runs it
 * on a later cron pass and retries a failure for about 34 hours, so a task
 * that read its course with MUST_EXIST failed on every attempt. A course id is
 * never reused: a missing course never comes back, and the task has nothing
 * left to do.
 *
 * Moodle 5.x adds a second state. delete_course() first hides the course and
 * sets course.deletioninprogress to 1, and with asynchronous deletion enabled
 * the row stays until cron removes it. Moodle 4.5 has no such column.
 */
final class course_guard {
    /**
     * Returns the course record, or null when there is no course to work on.
     *
     * @param int $courseid The Moodle course id.
     * @return \stdClass|null The full course record, or null when the course
     *                        is missing or marked for deletion.
     */
    public static function live_course(int $courseid): ?\stdClass {
        global $DB;

        $course = $DB->get_record('course', ['id' => $courseid]);
        if (!$course || self::is_being_deleted($course)) {
            return null;
        }
        return $course;
    }

    /**
     * Reports whether Moodle has marked a course for deletion.
     *
     * Moodle 5.x sets course.deletioninprogress to 1, and the column may be
     * NULL. On Moodle 4.5 the property is absent, which empty() reads as not
     * marked, without a notice.
     *
     * @param \stdClass $course A course record.
     * @return bool True when the course is marked for deletion.
     */
    public static function is_being_deleted(\stdClass $course): bool {
        return !empty($course->deletioninprogress);
    }
}
