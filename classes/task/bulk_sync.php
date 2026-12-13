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
    use delivery;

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
        $courseid = (int)($data->courseid ?? 0);

        $institutionid = get_config('local_shula', 'shula_institution_id');
        if (!$institutionid) {
            return;
        }

        // A newer identical bulk sync sends the same course as it is then.
        if ($this->is_superseded()) {
            mtrace("Shula: a newer bulk sync for course {$courseid} is queued. Skipping this one.");
            return;
        }

        $this->with_course_lock($courseid, function () use ($courseid, $institutionid): void {
            $this->dispatch($courseid, (string)$institutionid);
        });
    }

    /**
     * Builds and sends the course in chunks, holding the course's lock.
     *
     * @param int    $courseid      The course id.
     * @param string $institutionid The institution id.
     * @return void
     */
    private function dispatch(int $courseid, string $institutionid): void {
        // A course deleted, or marked for deletion, since the sync was queued
        // has nothing left to sync, and a late bulk sync would revive it in
        // Shula, which cancels a course's deletion grace on any bulk sync.
        $course = \local_shula\service\course_guard::live_course($courseid);
        if (!$course) {
            mtrace("Shula: course {$courseid} is gone or being deleted. Dropping the task.");
            return;
        }
        $modinfo = get_fast_modinfo($course);
        $courseitem = \local_shula\service\payload_builder::build_course_item($course);
        // Every chunk carries the time the course was read.
        $occurredat = $this->occurred_at(true);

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

        // Shula holds data for the course once any chunk is delivered, so
        // deleting the course later must reach Shula, even when a later
        // chunk is refused, deferred or fails. Remembered once, after the
        // chunks, still inside the lock.
        $delivered = false;
        try {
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
                    'occurred_at'     => $occurredat,
                ];

                $outcome = $this->deliver($payload, 'bulk_sync');
                if ($outcome === delivery_outcome::DROPPED || $outcome === delivery_outcome::DEFERRED) {
                    // A retry sends every chunk again, from the first.
                    return;
                }
                $delivered = $delivered || $outcome === delivery_outcome::DELIVERED;
            }
        } finally {
            if ($delivered) {
                $this->remember_live_course($courseid);
            }
        }

        mtrace("Shula: Bulk sync completed for course {$courseid}.");
    }
}
