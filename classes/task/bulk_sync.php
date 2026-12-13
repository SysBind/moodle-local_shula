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
 * Adhoc task for bulk synchronization in the local_shula plugin.
 *
 * This task is triggered to synchronize the entire content of a course with the
 * Shula AI tutor backend.
 *
 * @package    local_shula
 * @copyright  2026 Michael Levinov <michael@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula\task;

/**
 * Class bulk_sync
 *
 * Handles the full synchronization of a Moodle course.
 */
class bulk_sync extends \core\task\adhoc_task {
    /**
     * Returns the name of the task for display in the Moodle UI.
     *
     * @return string The task name.
     */
    public function get_name() {
        return get_string('task_bulk_sync', 'local_shula');
    }

    /**
     * Executes the bulk synchronization task.
     *
     * Builds the full course tree and dispatches it to the Shula backend, five
     * sections per request. Every request carries the same sync id and the ids
     * of all the course's sections, so Shula never reads a section's absence
     * from one request as its deletion.
     */
    public function execute() {
        $data = $this->get_custom_data();
        $courseid = $data->courseid;

        $institutionid = get_config('local_shula', 'shula_institution_id');
        if (!$institutionid) {
            return;
        }

        // A course deleted, or marked for deletion, since the sync was queued
        // has nothing left to sync, and a late bulk sync would revive it in
        // Shula, which cancels a course's deletion grace on any bulk sync.
        $course = \local_shula\service\course_guard::live_course((int)$courseid);
        if (!$course) {
            mtrace("Shula: course {$courseid} is gone or being deleted. Dropping the task.");
            return;
        }
        $modinfo = get_fast_modinfo($course);
        $courseitem = \local_shula\service\payload_builder::build_course_item($course);

        // Five sections per request keep each payload a reasonable size.
        $allsections = $modinfo->get_section_info_all();
        $sectionchunks = array_chunk($allsections, 5);

        // A request carries five sections, not the course, so Shula cannot tell
        // a deleted section from one that travels in another request. Every
        // request therefore names all of the course's sections, and Shula
        // retires only a section this list leaves out. The sync id ties the
        // requests of one sync together in Shula's log.
        $syncid = \core\uuid::generate();
        $allsectionids = [];
        foreach ($allsections as $sectioninfo) {
            $allsectionids[] = (int)$sectioninfo->id;
        }

        mtrace("Shula: Starting paginated bulk sync for course {$courseid} (" . count($allsections) . " sections).");

        foreach ($sectionchunks as $chunkindex => $sectionchunk) {
            $sectionspayload = [];

            foreach ($sectionchunk as $sectioninfo) {
                $sectionspayload[] = \local_shula\service\payload_builder::build_section_item($sectioninfo, $modinfo, true);
            }

            $payload = [
                'event_type'      => 'bulk_sync',
                'institution_id'  => $institutionid,
                'course'          => $courseitem,
                'sections'        => $sectionspayload,
                'chunk_index'     => $chunkindex + 1,
                'total_chunks'    => count($sectionchunks),
                'sync_id'         => $syncid,
                'all_section_ids' => $allsectionids,
            ];

            try {
                $delivered = $this->send_payload($payload);
            } catch (\moodle_exception $e) {
                if ($e->errorcode === 'webhook_failed' && is_numeric($e->a) && $e->a >= 400 && $e->a < 500) {
                    mtrace("Shula: Bad request payload (HTTP {$e->a}) on chunk " . ($chunkindex + 1)
                        . ". Dropping task to prevent queue stall.");
                    return;
                }
                throw $e;
            }

            // Shula now holds data for this course, so deleting the course later
            // must reach Shula.
            if ($delivered) {
                \local_shula\service\course_registry::remember((int)$courseid);
            }
        }

        mtrace("Shula: Bulk sync completed for course {$courseid}.");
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
