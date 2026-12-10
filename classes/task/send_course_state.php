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
 * Adhoc task that tells Shula whether a course is on or off.
 *
 * @package    local_shula
 * @copyright  2026 Avi Levy <avi@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula\task;

use local_shula\service\category_state;
use local_shula\service\category_sync;
use local_shula\service\course_guard;
use local_shula\service\payload_builder;

/**
 * Class send_course_state
 *
 * Custom data: courseid only. The state is read when the task runs, never
 * when it is queued, so a task queued while the course was on and run after
 * it was turned off sends course_disabled: nothing queued earlier can turn a
 * course back on.
 *
 * The message is sent for every course with a Shula tool, known to Shula or
 * not, and it never registers the course: a state message is not content.
 */
class send_course_state extends \core\task\adhoc_task {
    /**
     * Returns the name of the task for display in the Moodle UI.
     *
     * @return string The task name.
     */
    public function get_name() {
        return get_string('task_send_course_state', 'local_shula');
    }

    /**
     * Sends the course's current state.
     *
     * @return void
     * @throws \moodle_exception When Shula did not answer, or answered with an
     *                           error other than a 4xx, so Moodle retries.
     */
    public function execute() {
        $data = $this->get_custom_data();
        $courseid = (int)$data->courseid;

        $institutionid = get_config('local_shula', 'shula_institution_id');
        if (!$institutionid) {
            return;
        }

        $course = course_guard::live_course($courseid);
        if (!$course) {
            mtrace("Shula: course {$courseid} is gone or being deleted. Dropping the task.");
            return;
        }
        if (!category_sync::course_uses_shula($courseid)) {
            mtrace("Shula: course {$courseid} has no Shula tool. Dropping the task.");
            return;
        }

        category_state::reset_caches();
        $enabled = category_state::is_enabled_for_course($courseid);
        $state = $enabled ? 'enabled' : 'disabled';

        $payload = [
            'event_type'              => $enabled ? 'course_enabled' : 'course_disabled',
            'institution_id'          => $institutionid,
            'course'                  => payload_builder::build_course_item($course),
            'state_source_categoryid' => category_state::get_course_source($courseid),
        ];

        try {
            $delivered = $this->send_payload($payload);
        } catch (\moodle_exception $e) {
            $status = ($e->errorcode === 'webhook_failed' && is_numeric($e->a)) ? (int)$e->a : 0;
            $this->log_failure($course, $state, $status);
            if ($status >= 400 && $status < 500) {
                mtrace("Shula: Bad request payload (HTTP {$status}). Dropping task to prevent queue stall.");
                return;
            }
            throw $e;
        }

        if ($delivered) {
            \local_shula\event\course_state_sent::create([
                'context'  => \context_course::instance($courseid),
                'objectid' => $courseid,
                'userid'   => 0,
                'other'    => ['state' => $state],
            ])->trigger();
        }
    }

    /**
     * Logs a state message Shula did not accept.
     *
     * @param \stdClass $course The course.
     * @param string    $state  enabled or disabled.
     * @param int       $status The HTTP status, 0 when no response arrived.
     * @return void
     */
    private function log_failure(\stdClass $course, string $state, int $status): void {
        \local_shula\event\course_state_send_failed::create([
            'context'  => \context_course::instance((int)$course->id),
            'objectid' => (int)$course->id,
            'userid'   => 0,
            'other'    => ['state' => $state, 'httpstatus' => $status],
        ])->trigger();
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
