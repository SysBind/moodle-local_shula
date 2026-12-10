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
 * Follow-up work after a Shula AI switch changes.
 *
 * @package    local_shula
 * @copyright  2026 Avi Levy <avi@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula\service;

/**
 * Class category_sync
 *
 * Tells Shula about the courses a change affects, and catches up the ones it
 * turns back on. While a course is off, nothing about its content is queued,
 * so turning it on again needs a full sync.
 */
class category_sync {
    /** Every course in the subtree is affected. */
    public const SCOPE_SUBTREE = 'subtree';

    /** Branches under a subcategory with its own setting are not affected. */
    public const SCOPE_THIS_ONLY = 'this_only';

    /**
     * Queues the resync of the courses under a category whose setting changed.
     *
     * @param int       $categoryid The category id.
     * @param bool|null $old        The previous explicit setting (null inherit).
     * @param bool|null $new        The new explicit setting (null inherit).
     * @param string    $scope      SCOPE_SUBTREE or SCOPE_THIS_ONLY.
     * @return void
     * @throws \coding_exception For an unknown scope.
     */
    public static function after_state_change(int $categoryid, ?bool $old, ?bool $new, string $scope = self::SCOPE_SUBTREE): void {
        if ($scope !== self::SCOPE_SUBTREE && $scope !== self::SCOPE_THIS_ONLY) {
            throw new \coding_exception("Unknown resync scope '{$scope}'.");
        }
        self::queue_unless_pending(
            '\\local_shula\\task\\category_resync',
            ['categoryid' => $categoryid, 'offset' => 0, 'scope' => $scope]
        );
    }

    /**
     * Follows up a course-level change: Shula hears the course's state, and a
     * course turned back on is synced in full.
     *
     * @param int $courseid The course id.
     * @return void
     */
    public static function after_course_change(int $courseid): void {
        if (!self::course_uses_shula($courseid)) {
            return;
        }
        self::queue_course_state($courseid);
        if (category_state::is_enabled_for_course($courseid) && course_registry::is_known($courseid)) {
            self::queue_bulk_sync($courseid);
        }
    }

    /**
     * Reports whether a course has a Shula tool, whatever its switches say.
     *
     * @param int $courseid The course id.
     * @return bool True when the tool host is set and the course has a tool on it.
     */
    public static function course_uses_shula(int $courseid): bool {
        $identifier = get_config('local_shula', 'shula_lti_identifier');
        if (empty($identifier)) {
            return false;
        }
        return shula_lti::course_uses_shula_lti($courseid, (string)$identifier);
    }

    /**
     * Queues the state message for a course, unless one is pending.
     *
     * @param int $courseid The course id.
     * @return void
     */
    public static function queue_course_state(int $courseid): void {
        self::queue_unless_pending('\\local_shula\\task\\send_course_state', ['courseid' => $courseid]);
    }

    /**
     * Queues a full sync of a course, unless one is pending.
     *
     * @param int $courseid The course id.
     * @return void
     */
    public static function queue_bulk_sync(int $courseid): void {
        self::queue_unless_pending('\\local_shula\\task\\bulk_sync', ['courseid' => $courseid]);
    }

    /**
     * Queues an adhoc task, unless an identical one is pending.
     *
     * @param string $classname  The task class.
     * @param array  $customdata Its custom data.
     * @return void
     */
    private static function queue_unless_pending(string $classname, array $customdata): void {
        if (task_dedupe::is_pending($classname, $customdata)) {
            return;
        }
        $task = new $classname();
        $task->set_custom_data($customdata);
        \core\task\manager::queue_adhoc_task($task);
    }
}
