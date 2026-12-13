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
 * Adhoc task for sending section-level webhooks in the local_shula plugin.
 *
 * This task synchronizes section-specific changes (created, updated, deleted)
 * with the Shula AI tutor backend.
 *
 * @package    local_shula
 * @copyright  2026 Michael Levinov <michael@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula\task;

/**
 * Class send_section_webhook
 *
 * Lightweight adhoc task that sends a section-level payload to Shula.
 */
class send_section_webhook extends \core\task\adhoc_task {
    use delivery;

    /**
     * Returns the name of the task for display in the Moodle UI.
     *
     * @return string The task name.
     */
    public function get_name() {
        return get_string('task_send_section_webhook', 'local_shula');
    }

    /**
     * Executes the section webhook task.
     *
     * Processes section-level events and dispatches the relevant data to the Shula backend.
     */
    public function execute() {
        $data = $this->get_custom_data();
        $courseid = (int)($data->courseid ?? 0);
        $sectionid = (int)($data->sectionid ?? 0);
        // For example 'section_updated'.
        $action = (string)($data->action ?? '');

        $institutionid = get_config('local_shula', 'shula_institution_id');
        if (!$institutionid) {
            mtrace("Shula: Plugin not configured. Aborting section webhook task.");
            return;
        }

        // A created or updated section is sent as it is when the task runs, so
        // a newer identical task covers this one. A deletion is never skipped.
        if ($action !== 'section_deleted' && $this->is_superseded()) {
            mtrace("Shula: a newer identical '{$action}' task for course {$courseid} is queued. Skipping this one.");
            return;
        }

        mtrace("Shula: Starting section webhook task for section ID {$sectionid} in course {$courseid}");

        $this->with_course_lock($courseid, function () use ($courseid, $sectionid, $action, $institutionid): void {
            $this->dispatch($courseid, $sectionid, $action, (string)$institutionid);
        });
    }

    /**
     * Builds and sends the payload, holding the course's lock.
     *
     * @param int    $courseid      The course id.
     * @param int    $sectionid     The section id.
     * @param string $action        The section action.
     * @param string $institutionid The institution id.
     * @return void
     */
    private function dispatch(int $courseid, int $sectionid, string $action, string $institutionid): void {
        global $DB;

        // A course deleted, or marked for deletion, since the event was queued
        // leaves nothing to report.
        $course = \local_shula\service\course_guard::live_course($courseid);
        if (!$course) {
            mtrace("Shula: course {$courseid} is gone or being deleted. Dropping the task.");
            return;
        }
        $courseitem = \local_shula\service\payload_builder::build_course_item($course);

        if ($action === 'section_deleted') {
            // The section row is already gone, so its id is all there is to send.
            $payload = [
                'event_type'     => $action,
                'institution_id' => $institutionid,
                'course'         => $courseitem,
                'section_id'     => $sectionid,
            ];
        } else {
            // A created or updated section, sent with all its modules.
            $sectionrecord = $DB->get_record('course_sections', ['id' => $sectionid, 'course' => $courseid]);
            if (!$sectionrecord) {
                mtrace("Shula: Section not found in DB, skipping.");
                return;
            }

            $modinfo = get_fast_modinfo($course);
            $sectioninfo = $modinfo->get_section_info($sectionrecord->section);
            $sectionitem = \local_shula\service\payload_builder::build_section_item($sectioninfo, $modinfo, true);

            $payload = [
                'event_type'     => $action,
                'institution_id' => $institutionid,
                'course'         => $courseitem,
                'section'        => $sectionitem,
            ];
        }
        // A deletion reports when it was queued; a section read now, when it
        // was read.
        $payload['occurred_at'] = $this->occurred_at($action !== 'section_deleted');

        // Shula now holds data for this course, so deleting the course later
        // must reach Shula.
        if ($this->deliver($payload, $action) === delivery_outcome::DELIVERED) {
            $this->remember_live_course($courseid);
        }
    }
}
