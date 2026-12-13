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

/**
 * Class send_webhook
 *
 * Handles the dispatching of various webhook events to the Shula backend.
 */
class send_webhook extends \core\task\adhoc_task {
    use delivery;

    /** Event types that report current state, so a newer identical task covers them. */
    private const COALESCED = ['file_created', 'file_updated', 'course_sync', 'lti_tool_check'];

    /** Event types that report a deletion, stamped with the time they were queued. */
    private const DELETIONS = ['file_deleted', 'lti_tool_deleted'];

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
        $data = $this->get_custom_data();
        $eventtype = (string)($data->event_type ?? '');
        $courseid = (int)($data->courseid ?? 0);

        $institutionid = get_config('local_shula', 'shula_institution_id');
        if (!$institutionid) {
            return;
        }

        if (in_array($eventtype, self::COALESCED, true) && $this->is_superseded()) {
            mtrace("Shula: a newer identical '{$eventtype}' task for course {$courseid} is queued. Skipping this one.");
            return;
        }

        $this->with_course_lock($courseid, function () use ($data, $eventtype, $courseid, $institutionid): void {
            $this->dispatch($data, $eventtype, $courseid, (string)$institutionid);
        });
    }

    /**
     * Builds and sends the payload, holding the course's lock.
     *
     * @param \stdClass $data          The task's custom data.
     * @param string    $eventtype     The event type.
     * @param int       $courseid      The course id.
     * @param string    $institutionid The institution id.
     * @return void
     */
    private function dispatch(\stdClass $data, string $eventtype, int $courseid, string $institutionid): void {
        $cmid = isset($data->cmid) ? (int)$data->cmid : null;
        $modname = (string)($data->modname ?? 'unknown');

        // A deletion notice carries the course as it was; every other event
        // reads it now. A course deleted, or marked for deletion, since the
        // event was queued leaves nothing to report.
        if ($eventtype === 'lti_tool_deleted' && !empty($data->course_item)) {
            $payload = [
                'event_type'     => $eventtype,
                'institution_id' => $institutionid,
                'course'         => (array)$data->course_item,
                'occurred_at'    => $this->occurred_at(),
            ];
            // No remember(): the notice goes out as the course is deleted, and
            // remembering it would bring back the row the deletion removes.
            $this->deliver($payload, $eventtype);
            return;
        }

        $course = \local_shula\service\course_guard::live_course($courseid);
        if (!$course) {
            mtrace("Shula: course {$courseid} is gone or being deleted. Dropping the task.");
            return;
        }

        if ($eventtype === 'lti_tool_check') {
            $eventtype = $this->resolve_lti_check($courseid, $cmid);
            if ($eventtype === null) {
                return;
            }
        }

        $courseitem = \local_shula\service\payload_builder::build_course_item($course);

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
            $modinfo = get_fast_modinfo($course);
            if ($cmid === null || !isset($modinfo->cms[$cmid])) {
                mtrace("Shula: cmid {$cmid} not found in modinfo, skipping.");
                return;
            }

            $cm = $modinfo->cms[$cmid];
            mtrace("Shula: Processing webhook for module '{$cm->modname}' (cmid: {$cmid}).");

            $sectioninfo = $modinfo->get_section_info($cm->sectionnum);

            $payload = [
                // The module was created or updated.
                'event_type'     => $eventtype,
                'institution_id' => $institutionid,
                'course'         => $courseitem,
                // The section without its other modules, to keep the payload small.
                'section'        => \local_shula\service\payload_builder::build_section_item($sectioninfo, $modinfo, false),
                'module'         => \local_shula\service\payload_builder::build_module_item($cm),
            ];
        }
        // A deletion reports when it was queued; anything read now, when it
        // was read.
        $payload['occurred_at'] = $this->occurred_at(!in_array($eventtype, self::DELETIONS, true));

        // Shula now holds data for this course, so deleting the course later
        // must reach Shula. Not for the end of Shula in a course.
        if ($this->deliver($payload, $eventtype) === delivery_outcome::DELIVERED && $eventtype !== 'lti_tool_deleted') {
            $this->remember_live_course($courseid);
        }
    }

    /**
     * Decides what the removal of an External tool activity means for Shula.
     *
     * Read when the task runs, so a burst of changes in the course is judged
     * on its final state.
     *
     * @param int      $courseid The course id.
     * @param int|null $cmid     The removed activity's course module id.
     * @return string|null file_deleted when the course still uses Shula,
     *                     lti_tool_deleted when Shula held data for a course
     *                     that no longer uses it, null when there is nothing
     *                     to report.
     */
    private function resolve_lti_check(int $courseid, ?int $cmid): ?string {
        $identifier = (string)get_config('local_shula', 'shula_lti_identifier');
        if ($identifier !== '' && \local_shula\service\shula_lti::course_uses_shula_lti($courseid, $identifier)) {
            // Another Shula tool remains: the activity is reported like any other.
            return $cmid ? 'file_deleted' : null;
        }
        if (!\local_shula\service\course_registry::is_known($courseid)) {
            mtrace("Shula: course {$courseid} never reached Shula. Nothing to withdraw.");
            return null;
        }
        return 'lti_tool_deleted';
    }
}
