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
 * Scheduled task that finds the courses whose layout has changed.
 *
 * @package    local_shula
 * @copyright  2026 Michael Levinov <michael@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula\task;

use local_shula\service\course_guard;
use local_shula\service\course_registry;
use local_shula\service\layout_snapshot;
use local_shula\service\task_dedupe;

/**
 * Class check_layouts
 *
 * Finds the courses whose layout has changed since Shula last accepted it,
 * and queues a layout snapshot (send_structure_sync) for each.
 *
 * Moodle fires no event when an activity is moved between sections, so no
 * observer can report a move. Every change to a course does raise its cache
 * revision. Each run asks, in one query, which known courses have a revision
 * it has not examined, and looks only at those. Most revision changes leave
 * the layout as it was, so the layout is fingerprinted and a snapshot queued
 * only when the fingerprint differs from the last one Shula accepted.
 *
 * The task itself sends nothing and makes no request. With no course changed
 * a run is that one query.
 */
class check_layouts extends \core\task\scheduled_task {
    /** @var int How many courses one run examines; the rest wait for the next run. */
    public const MAX_COURSES_PER_RUN = 100;

    /** @var string[] The settings without which no snapshot could be sent. */
    private const REQUIRED_SETTINGS = [
        'shula_institution_id',
        'shula_webhook_secret',
        'shula_webhook_endpoint',
        'shula_lti_identifier',
    ];

    /** @var string The task a snapshot is queued as. */
    private const SENDER = '\\local_shula\\task\\send_structure_sync';

    /**
     * Returns the name of the task for display in the Moodle UI.
     *
     * @return string The task name.
     */
    public function get_name() {
        return get_string('task_check_layouts', 'local_shula');
    }

    /**
     * Examines the courses whose cache revision has moved.
     *
     * Running it again with no revision moved in between finds no course and
     * writes nothing. Nothing is thrown: a course that cannot be examined is
     * traced and left for the next run, and the courses after it are still
     * examined.
     */
    public function execute() {
        // Until the plugin is fully configured there is nothing to send, and
        // nothing is examined, so the first configured run finds every course.
        $config = get_config('local_shula');
        foreach (self::REQUIRED_SETTINGS as $setting) {
            if (empty($config->$setting)) {
                return;
            }
        }

        try {
            $moved = course_registry::moved_courses($this->max_courses_per_run());
        } catch (\Throwable $e) {
            mtrace('Shula: the layout check could not list the courses to examine: ' . $e->getMessage());
            return;
        }

        foreach ($moved as $row) {
            try {
                $this->examine($row);
            } catch (\Throwable $e) {
                // The revision is not noted, so the next run examines the
                // course again.
                mtrace("Shula: could not read the layout of course {$row->courseid}: " . $e->getMessage());
            }
        }
    }

    /**
     * Examines one course: queues its snapshot if its layout changed, then
     * notes the revision examined.
     *
     * The revision noted is the one the course had when it was listed. A
     * course changed again since then has a newer one, and the next run
     * examines it again.
     *
     * @param \stdClass $row The course's row from course_registry::moved_courses().
     * @return void
     */
    private function examine(\stdClass $row): void {
        $courseid = (int)$row->courseid;

        if ($this->layout_changed($courseid, $row->layoutfingerprint)) {
            // A snapshot already waiting will read the layout when it runs,
            // so it covers this change too.
            $customdata = ['courseid' => $courseid];
            if (!task_dedupe::is_pending(self::SENDER, $customdata)) {
                $task = new send_structure_sync();
                $task->set_custom_data($customdata);
                \core\task\manager::queue_adhoc_task($task);
            }
        }

        course_registry::set_layout_revision($courseid, (int)$row->cacherev);
    }

    /**
     * Reports whether a course has a layout Shula does not hold yet.
     *
     * @param int         $courseid The course id.
     * @param string|null $accepted The fingerprint of the last snapshot Shula
     *                              accepted for the course; null when it has
     *                              accepted none, which any layout differs from.
     * @return bool False for a course that is gone, marked for deletion or no
     *              longer a Shula course, and for a layout that is the one
     *              Shula holds.
     */
    private function layout_changed(int $courseid, ?string $accepted): bool {
        $course = $this->live_course($courseid);
        if (!$course) {
            return false;
        }

        // The course's last Shula tool may have been removed. The registry
        // keeps the course; a tool that returns sends the whole course.
        if (!\local_shula\observer::is_shula_active_in_course($courseid)) {
            return false;
        }

        return $this->layout_fingerprint($course) !== $accepted;
    }

    /**
     * Returns how many courses one run examines.
     *
     * @return int The limit.
     */
    protected function max_courses_per_run(): int {
        return self::MAX_COURSES_PER_RUN;
    }

    /**
     * Returns a course's record, or null when there is no course to examine.
     *
     * @param int $courseid The course id.
     * @return \stdClass|null The course record, or null when the course is
     *                        missing or marked for deletion.
     */
    protected function live_course(int $courseid): ?\stdClass {
        return course_guard::live_course($courseid);
    }

    /**
     * Fingerprints a course's layout as it is now.
     *
     * @param \stdClass $course The course record.
     * @return string The layout fingerprint.
     */
    protected function layout_fingerprint(\stdClass $course): string {
        return layout_snapshot::fingerprint(layout_snapshot::build_sections(get_fast_modinfo($course)));
    }
}
