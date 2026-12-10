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
 * Adhoc task for sending module-level webhooks in the local_shula plugin.
 *
 * This task synchronizes module-level changes (created, updated, deleted)
 * and specific course-level events with the Shula AI tutor backend.
 *
 * @package    local_shula
 * @copyright  2026 Michael Levinov <michael@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula\task;

use local_shula\service\category_state;

/**
 * Class send_webhook
 *
 * Handles the dispatching of various webhook events to the Shula backend.
 */
class send_webhook extends \core\task\adhoc_task {
    /**
     * Returns the name of the task for display in the Moodle UI.
     *
     * @return string The task name.
     */
    public function get_name() {
        return get_string('task_send_webhook', 'local_shula');
    }

    /**
     * Executes the webhook dispatch task.
     *
     * Processes module-level and course-level events and dispatches the relevant data to the Shula backend.
     */
    public function execute() {
        // A task runner process outlives many tasks: read the switches afresh.
        \local_shula\service\category_state::reset_caches();
        $data = $this->get_custom_data();
        $eventtype = $data->event_type;
        $cmid = $data->cmid;
        $courseid = $data->courseid;
        $modname = $data->modname ?? 'unknown';

        $institutionid = get_config('local_shula', 'shula_institution_id');
        if (!$institutionid) {
            return;
        }

        // A deletion notice carries the course as it was, and always goes,
        // so Shula can retire a course it holds even when Shula AI is off
        // for it; its state is the course's state now (false once the
        // course is gone). Every other event reads the course now. A course
        // deleted, or marked for deletion, since the event was queued leaves
        // nothing to report, and a course Shula AI was turned off for since
        // then sends no content: its state message says so.
        if (isset($data->course_item) && $data->course_item) {
            $courseitem = (array)$data->course_item;
            $courseitem['shula_enabled'] = category_state::is_enabled_for_course((int)$courseid);
        } else {
            $course = \local_shula\service\course_guard::live_course((int)$courseid);
            if (!$course) {
                mtrace("Shula: course {$courseid} is gone or being deleted. Dropping the task.");
                return;
            }
            if (!category_state::is_enabled_for_course((int)$courseid)) {
                mtrace("Shula: Shula AI is disabled for course {$courseid}. Dropping the task.");
                return;
            }
            if (($eventtype === 'file_created' || $eventtype === 'file_updated') && category_state::is_cm_excluded((int)$cmid)) {
                mtrace("Shula: cmid {$cmid} is excluded from Shula AI. Dropping the task.");
                return;
            }
            $courseitem = \local_shula\service\payload_builder::build_course_item($course);
        }

        $payload = null;

        if ($eventtype === 'lti_tool_deleted' || $eventtype === 'course_sync') {
            // Course-level events.
            $payload = [
                'event_type'     => $eventtype,
                'institution_id' => $institutionid,
                'course'         => $courseitem,
            ];
        } else if ($eventtype === 'file_deleted') {
            $payload = [
                'event_type'     => 'file_deleted',
                'institution_id' => $institutionid,
                'course'         => $courseitem,
                'cmid'           => (int)$cmid,
                'modname'        => $modname,
            ];
        } else {
            // A created or updated module, read from the database, so it must
            // still exist.
            $courserecord = \local_shula\service\course_guard::live_course((int)$courseid);
            if (!$courserecord) {
                mtrace("Shula: course {$courseid} is gone or being deleted. Dropping the task.");
                return;
            }
            $modinfo = get_fast_modinfo($courserecord);
            if (!isset($modinfo->cms[$cmid])) {
                mtrace("Shula: cmid {$cmid} not found in modinfo, skipping.");
                return;
            }

            $cm = $modinfo->cms[$cmid];
            mtrace("Shula: Processing webhook for module '{$cm->modname}' (cmid: {$cmid}).");

            $sectioninfo = $modinfo->get_section_info($cm->sectionnum);

            // The section without its other modules, to keep the payload small.
            $sectionitem = \local_shula\service\payload_builder::build_section_item($sectioninfo, $modinfo, false);
            $moduleitem = \local_shula\service\payload_builder::build_module_item($cm);

            $payload = [
                // The module was created or updated.
                'event_type'     => $eventtype,
                'institution_id' => $institutionid,
                'course'         => $courseitem,
                'section'        => $sectionitem,
                'module'         => $moduleitem,
            ];
        }

        if ($payload) {
            try {
                $delivered = $this->send_payload($payload);
            } catch (\moodle_exception $e) {
                // A 4xx is a payload Shula will never accept: drop the task
                // rather than retry it. The status is the exception's $a.
                if ($e->errorcode === 'webhook_failed' && is_numeric($e->a) && $e->a >= 400 && $e->a < 500) {
                    mtrace("Shula: Bad request payload (HTTP {$e->a}). Dropping task to prevent queue stall.");
                    return;
                }

                // Anything else (a 5xx, no response) is thrown, so Moodle
                // retries the task later.
                throw $e;
            }

            // Shula now holds data for this course, so deleting the course later
            // must reach Shula. Not for a deletion notice: it goes out as the
            // course is deleted, and remembering it would bring back the row the
            // deletion removes.
            if ($delivered && $eventtype !== 'lti_tool_deleted') {
                \local_shula\service\course_registry::remember((int)$courseid);
            }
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
