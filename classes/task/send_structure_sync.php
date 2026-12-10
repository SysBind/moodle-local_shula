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
 * Adhoc task that sends Shula a snapshot of a course's layout.
 *
 * @package    local_shula
 * @copyright  2026 Michael Levinov <michael@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula\task;

use local_shula\service\course_guard;
use local_shula\service\course_registry;
use local_shula\service\layout_snapshot;
use local_shula\service\payload_builder;

/**
 * Class send_structure_sync
 *
 * Sends one course's layout to Shula: every section, with its activities in
 * order. Moodle fires no event when an activity is moved, so the layout check
 * (check_layouts) queues this task for a course whose layout has changed.
 *
 * A snapshot is one request, never split, because Shula applies it whole. It
 * says where things are and carries no activity's name, text or files.
 */
class send_structure_sync extends \core\task\adhoc_task {
    /** @var string The lock type that keeps two snapshots of one course apart. */
    public const LOCK_TYPE = 'local_shula_layout';

    /** @var int Seconds after which a lock left by a dead process may be taken. */
    public const LOCK_LIFETIME = 120;

    /**
     * Returns the name of the task for display in the Moodle UI.
     *
     * @return string The task name.
     */
    public function get_name() {
        return get_string('task_send_structure_sync', 'local_shula');
    }

    /**
     * Sends the layout snapshot of the task's course, and remembers the
     * fingerprint of a layout Shula accepted.
     *
     * Running it twice sends the same layout twice. Shula applies the first
     * and ignores the second, and the fingerprint stored is the same after
     * both.
     *
     * @throws \moodle_exception When another snapshot of the same course is
     *                           being sent, or the send failed in a way worth
     *                           retrying; Moodle then retries the task.
     */
    public function execute() {
        $courseid = (int)$this->get_custom_data()->courseid;

        $institutionid = get_config('local_shula', 'shula_institution_id');
        if (!$institutionid) {
            return;
        }

        // A course deleted, or marked for deletion, since the task was queued
        // has no layout left to send.
        if (!course_guard::live_course($courseid)) {
            mtrace("Shula: course {$courseid} is gone or being deleted. Dropping the task.");
            return;
        }

        // The course's last Shula tool may have been removed since.
        if (!\local_shula\observer::is_shula_active_in_course($courseid)) {
            mtrace("Shula: course {$courseid} does not use Shula. Dropping the task.");
            return;
        }

        // A course Shula never accepted data for is never named to it.
        if (!course_registry::is_known($courseid)) {
            return;
        }

        // Two snapshots of one course must not overlap, or the older layout
        // could be sent second and its fingerprint stored last. The lock is
        // not waited for: the other snapshot is under way, and Moodle retries
        // this task.
        $lockfactory = \core\lock\lock_config::get_lock_factory(self::LOCK_TYPE);
        $lock = $lockfactory->get_lock('course_' . $courseid, 0, self::LOCK_LIFETIME);
        if (!$lock) {
            throw new \moodle_exception('locktimeout');
        }

        try {
            $this->send_snapshot($courseid, $institutionid);
        } finally {
            $lock->release();
        }
    }

    /**
     * Builds and sends the snapshot of a course, under the course's lock.
     *
     * The course is read here, inside the lock, so the layout sent and the
     * version it is sent under are the course's at one moment.
     *
     * @param int    $courseid      The course id.
     * @param string $institutionid The institution id Shula assigned to this site.
     * @return void
     * @throws \moodle_exception From send_payload(), for anything but a
     *                           payload Shula will never accept.
     */
    private function send_snapshot(int $courseid, string $institutionid): void {
        $course = course_guard::live_course($courseid);
        if (!$course) {
            mtrace("Shula: course {$courseid} is gone or being deleted. Dropping the task.");
            return;
        }

        $sections = layout_snapshot::build_sections(get_fast_modinfo($course));
        $courseitem = payload_builder::build_course_item($course);

        $payload = [
            'event_type'     => 'structure_sync',
            'institution_id' => $institutionid,
            // The course's cache revision, which every change to the layout
            // raises. Shula ignores a snapshot whose version is not above
            // the one it holds.
            'layout_version' => (int)$course->cacherev,
            'course'         => [
                'moodle_course_id' => $courseitem['moodle_course_id'],
                'is_visible'       => $courseitem['is_visible'],
            ],
            'sections'       => $sections,
        ];

        try {
            $delivered = $this->send_payload($payload);
        } catch (\moodle_exception $e) {
            // A 4xx is a payload Shula will never accept: drop the task
            // rather than retry it. The status is the exception's $a. The
            // fingerprint stays as it was, so the next change to the course
            // sends a snapshot again.
            if ($e->errorcode === 'webhook_failed' && is_numeric($e->a) && $e->a >= 400 && $e->a < 500) {
                mtrace("Shula: Bad request payload (HTTP {$e->a}). Dropping task to prevent queue stall.");
                return;
            }

            // Anything else (a 5xx, no response) is thrown, so Moodle
            // retries the task later.
            throw $e;
        }

        // Shula holds this layout now. The layout check compares against it.
        if ($delivered) {
            course_registry::set_layout_fingerprint($courseid, layout_snapshot::fingerprint($sections));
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
