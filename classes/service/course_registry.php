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
 * The courses Shula has accepted data for.
 *
 * @package    local_shula
 * @copyright  2026 Michael Levinov <michael@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula\service;

/**
 * Class course_registry
 *
 * A course is remembered once Shula accepts a payload for it, and forgotten
 * when Moodle deletes it. The deletion notice reads this table rather than the
 * course's LTI activities, because by the time a course is deleted those can
 * already be gone or orphaned: deleting the tool type, editing its URL or
 * restoring under another tool name all leave the course looking non-Shula,
 * with no event. Courses Shula never accepted data for are never named to it.
 *
 * Each row also holds what the layout check knows about its course: the cache
 * revision it last examined, written by the check alone, and the fingerprint
 * of the last layout snapshot Shula accepted, written by the sender alone.
 */
final class course_registry {
    /** The table name. */
    public const TABLE = 'local_shula_course';

    /**
     * Remembers a course Shula has just accepted a payload for.
     *
     * @param int $courseid The Moodle course id.
     * @return void
     */
    public static function remember(int $courseid): void {
        global $DB;

        if ($courseid <= 0 || self::is_known($courseid)) {
            return;
        }

        try {
            $DB->insert_record(self::TABLE, (object)[
                'courseid'          => $courseid,
                'timecreated'       => time(),
                // The layout check has not examined the course, and Shula
                // has accepted no layout snapshot for it.
                'layoutrevision'    => 0,
                'layoutfingerprint' => null,
            ]);
        } catch (\dml_write_exception $e) {
            // Two deliveries for the same course can race between the check
            // and the insert. The unique key keeps one row, which is all this
            // table needs; anything else is a real failure.
            if (!self::is_known($courseid)) {
                throw $e;
            }
        }
    }

    /**
     * Reports whether Shula has accepted data for a course.
     *
     * @param int $courseid The Moodle course id.
     * @return bool True when the course is remembered.
     */
    public static function is_known(int $courseid): bool {
        global $DB;
        return $DB->record_exists(self::TABLE, ['courseid' => $courseid]);
    }

    /**
     * Forgets a course, once Moodle has deleted it.
     *
     * @param int $courseid The Moodle course id.
     * @return void
     */
    public static function forget(int $courseid): void {
        global $DB;
        $DB->delete_records(self::TABLE, ['courseid' => $courseid]);
    }

    /**
     * Records the cache revision at which the layout check examined a course.
     *
     * @param int $courseid The Moodle course id.
     * @param int $revision The course's cache revision as the check read it.
     * @return void
     */
    public static function set_layout_revision(int $courseid, int $revision): void {
        global $DB;
        $DB->set_field(self::TABLE, 'layoutrevision', $revision, ['courseid' => $courseid]);
    }

    /**
     * Records the fingerprint of the layout snapshot Shula has just accepted.
     *
     * @param int    $courseid    The Moodle course id.
     * @param string $fingerprint The snapshot's layout fingerprint.
     * @return void
     */
    public static function set_layout_fingerprint(int $courseid, string $fingerprint): void {
        global $DB;
        $DB->set_field(self::TABLE, 'layoutfingerprint', $fingerprint, ['courseid' => $courseid]);
    }

    /**
     * Lists the known courses whose cache revision is not the one the layout
     * check last examined.
     *
     * One query for the whole site, whatever the number of courses. Every
     * change to a course raises its cache revision, a move of an activity
     * included, which fires no event. The comparison is "differs", not
     * "exceeds", because core can also set a revision back. A course at
     * revision 0 has never had its cache built and is never listed, the
     * check's own starting value being 0.
     *
     * @param int $limit The most courses to return.
     * @return \stdClass[] One row per course, oldest registry row first, with
     *                     the course id under 'courseid', its revision now
     *                     under 'cacherev', and the fingerprint of the last
     *                     snapshot Shula accepted, or null, under
     *                     'layoutfingerprint'.
     */
    public static function moved_courses(int $limit): array {
        global $DB;

        $sql = "SELECT r.id, r.courseid, r.layoutfingerprint, c.cacherev
                  FROM {" . self::TABLE . "} r
                  JOIN {course} c ON c.id = r.courseid
                 WHERE c.cacherev <> r.layoutrevision
              ORDER BY r.id";
        return $DB->get_records_sql($sql, [], 0, $limit);
    }
}
