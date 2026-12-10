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
        // A task runner process outlives many tasks: read the switches afresh.
        \local_shula\service\category_state::reset_caches();
        global $DB;

        $data = $this->get_custom_data();
        $courseid = $data->courseid;
        $sectionid = $data->sectionid;
        // For example 'section_updated'.
        $action = $data->action;

        $institutionid = get_config('local_shula', 'shula_institution_id');
        if (!$institutionid) {
            mtrace("Shula: Plugin not configured. Aborting section webhook task.");
            return;
        }

        mtrace("Shula: Starting section webhook task for section ID {$sectionid} in course {$courseid}");

        // A course deleted, or marked for deletion, since the event was queued
        // leaves nothing to report.
        $course = \local_shula\service\course_guard::live_course((int)$courseid);
        if (!$course) {
            mtrace("Shula: course {$courseid} is gone or being deleted. Dropping the task.");
            return;
        }
        if (!\local_shula\service\category_state::is_enabled_for_course((int)$courseid)) {
            mtrace("Shula: Shula AI is disabled for course {$courseid}. Dropping the task.");
            return;
        }
        $courseitem = \local_shula\service\payload_builder::build_course_item($course);

        if ($action === 'section_deleted') {
            // The section row is already gone, so its id is all there is to send.
            $payload = [
                'event_type'     => $action,
                'institution_id' => $institutionid,
                'course'         => $courseitem,
                'section_id'     => (int)$sectionid,
            ];
        } else {
            // A created or updated section, sent with all its modules.
            $sectionrecord = $DB->get_record('course_sections', ['id' => $sectionid]);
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

        // One try for every action, section_deleted included: a 4xx is a
        // payload Shula will never accept, whichever action carried it.
        try {
            $delivered = $this->send_payload($payload);
        } catch (\moodle_exception $e) {
            // The status is the exception's $a.
            if ($e->errorcode === 'webhook_failed' && is_numeric($e->a) && $e->a >= 400 && $e->a < 500) {
                mtrace("Shula: Bad request payload (HTTP {$e->a}). Dropping task to prevent queue stall.");
                return;
            }

            // Anything else (a 5xx, no response) is thrown, so Moodle retries
            // the task later.
            throw $e;
        }

        // Shula now holds data for this course, so deleting the course later
        // must reach Shula.
        if ($delivered) {
            \local_shula\service\course_registry::remember((int)$courseid);
        }
    }

    /**
     * Sends one payload to Shula.
     *
     * A seam: the tests subclass this task to record a payload, or refuse it,
     * without a live Shula.
     *
     * @param array $payload The webhook payload.
     * @return bool True when Shula accepted the payload, false when the plugin
     *              is not configured to send it.
     * @throws \moodle_exception From client::send(), for any payload Shula did
     *                           not accept.
     */
    protected function send_payload(array $payload): bool {
        return \local_shula\service\client::send($payload);
    }
}
