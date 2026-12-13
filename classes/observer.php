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
 * Event observer for the local_shula plugin.
 *
 * This class handles various Moodle events and dispatches adhoc tasks to synchronize
 * content with the Shula AI tutor backend.
 *
 * @package    local_shula
 * @copyright  2026 Michael Levinov <michael@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula;

/**
 * Class observer
 *
 * Handles Moodle events related to courses, modules, and sections.
 */
class observer {
    /**
     * Determines whether a course module was published by Shula.
     *
     * Such a module carries Shula's own output and is never reported back. It
     * is recognised by the reserved idnumber prefix, read from a compile-time
     * constant, which already works during course_module_created (Moodle fires
     * it inside add_moduleinfo). The plugin no longer publishes, but modules
     * published by plugin 1.3 and 1.4 can remain in a course.
     *
     * @param int         $cmid     The course module id.
     * @param object|null $snapshot The event's course_modules snapshot, when it
     *                              has one. Required for a deletion event: the
     *                              row is already gone by the time it fires.
     * @return bool True when the module belongs to Shula and must not be
     *              reported back to Shula.
     */
    private static function is_shula_managed_module($cmid, $snapshot = null) {
        global $DB;

        $cmid = (int)$cmid;
        if ($cmid <= 0) {
            return false;
        }

        if (
            $snapshot !== null && isset($snapshot->idnumber)
                && \local_shula\service\managed_module::is_managed_idnumber($snapshot->idnumber)
        ) {
            return true;
        }

        $idnumber = $DB->get_field('course_modules', 'idnumber', ['id' => $cmid]);
        if (
            $idnumber !== false
                && \local_shula\service\managed_module::is_managed_idnumber($idnumber)
        ) {
            return true;
        }

        return false;
    }

    /**
     * Determines if Shula LTI tool is active within a given course.
     *
     * True when one of the course's External tool activities uses a tool on
     * the configured Shula tool host (\local_shula\service\shula_lti).
     *
     * Read from the database on every call. An answer kept for the rest of the
     * request goes stale as soon as the tool is added or removed: a
     * whole-course restore fires section events before it has restored the
     * tool, and a cron process would keep its answers across every task it
     * runs.
     *
     * The plugin's tasks ask the same question before they send anything.
     *
     * @param int $courseid The Moodle course ID.
     * @return bool True if Shula is active, false otherwise.
     */
    public static function is_shula_active_in_course($courseid) {
        $identifier = get_config('local_shula', 'shula_lti_identifier');

        if (empty($identifier)) {
            return false;
        }

        return \local_shula\service\shula_lti::course_uses_shula_lti((int)$courseid, $identifier);
    }

    /**
     * Forgets a deleted course.
     *
     * The registry row is what the deletion notice reads. The notice itself is
     * queued earlier, from the before_course_deleted hook, while the course
     * still exists.
     *
     * XMLDB foreign keys are documentation on some supported databases, so they
     * must never be the only cleanup mechanism.
     *
     * @param \core\event\course_deleted $event The event object.
     */
    public static function course_deleted_cleanup(\core\event\course_deleted $event) {
        \local_shula\service\course_registry::forget((int)$event->courseid);
    }

    /**
     * Observer for course update events.
     *
     * @param \core\event\course_updated $event The event object.
     */
    public static function course_updated(\core\event\course_updated $event) {
        if (!self::is_shula_active_in_course($event->courseid)) {
            return;
        }
        self::queue_course_task('course_sync', $event);
    }

    /**
     * Observer for course module creation events.
     *
     * A new activity in a Shula course is reported as one activity. An
     * External tool is the exception when it may be what makes the course a
     * Shula course: the whole course is then sent.
     *
     * @param \core\event\course_module_created $event The event object.
     */
    public static function course_module_created(\core\event\course_module_created $event) {
        // A module Shula published is never reported back to Shula, or Shula
        // would read its own output as course material.
        if (self::is_shula_managed_module($event->contextinstanceid)) {
            return;
        }

        if (!self::is_shula_active_in_course($event->courseid)) {
            return;
        }

        $modname = $event->other['modulename'] ?? '';
        if ($modname === 'lti' && !self::is_a_later_tool($event)) {
            $task = new \local_shula\task\bulk_sync();
            $task->set_custom_data(['courseid' => $event->courseid]);
            \core\task\manager::queue_adhoc_task($task);
            return;
        }

        self::queue_webhook_task('file_created', $event);
    }

    /**
     * Reports whether a new External tool joins a course that is already a
     * Shula course Shula holds.
     *
     * Both must be true: Shula has accepted data for the course, and the
     * course has a Shula tool other than the one just created. A teacher who
     * adds a Shula tool to every section then sends one activity each time,
     * not the whole course.
     *
     * The registry alone is not enough. It keeps a course after its last
     * Shula tool is removed, and Shula then starts to withdraw the course;
     * only a whole-course sync stops that, so the tool that brings Shula back
     * must send one.
     *
     * @param \core\event\course_module_created $event The creation of an External tool.
     * @return bool True when the tool is one more activity in a Shula course;
     *              false when it may be what makes the course one.
     */
    private static function is_a_later_tool(\core\event\course_module_created $event): bool {
        $courseid = (int)$event->courseid;
        if (!\local_shula\service\course_registry::is_known($courseid)) {
            return false;
        }

        return \local_shula\service\shula_lti::course_uses_shula_lti(
            $courseid,
            (string)get_config('local_shula', 'shula_lti_identifier'),
            (int)$event->other['instanceid']
        );
    }

    /**
     * Observer for course module deletion events.
     *
     * @param \core\event\course_module_deleted $event The event object.
     */
    public static function course_module_deleted(\core\event\course_module_deleted $event) {
        // The course_modules row is already gone by now, so the idnumber has to
        // come from the event's own snapshot.
        $snapshot = null;
        try {
            $snapshot = $event->get_record_snapshot('course_modules', $event->objectid);
        } catch (\coding_exception $e) {
            // The event was raised without a snapshot; fall back to the table.
            $snapshot = null;
        }
        if (self::is_shula_managed_module($event->contextinstanceid, $snapshot)) {
            return;
        }

        $modname = $event->other['modulename'] ?? 'UNKNOWN';
        $active = self::is_shula_active_in_course($event->courseid);

        if ($modname === 'lti') {
            // The activity deleted here may have been the course's last Shula tool.
            if (!$active) {
                self::queue_tool_removed_notice((int)$event->courseid);
                return;
            }
            // Another Shula tool remains in the course: report this deletion
            // like any other.
        }

        if (!$active) {
            return;
        }
        self::queue_webhook_task('file_deleted', $event);
    }

    /**
     * Observer for course restore events.
     *
     * Core fires the event once a whole-course restore has finished: a restore
     * as a new course or into an existing one, an import and a course copy. The
     * course may use Shula only since this restore, which restored the tool.
     * It may also have stopped using Shula because of this restore.
     *
     * @param \core\event\course_restored $event The event object.
     */
    public static function course_restored(\core\event\course_restored $event) {
        $courseid = (int)$event->courseid;

        if (self::restore_removed_the_tool($event)) {
            self::queue_tool_removed_notice($courseid);
            return;
        }

        self::sync_restored_course($courseid);
    }

    /**
     * Reports whether a restore left a course Shula knows without the Shula tool.
     *
     * Only a restore that first deletes the course's contents can do that. Core
     * deletes them without an event for any activity, the Shula tool included,
     * and the backup restored afterwards may not carry the tool. The restore's
     * own event is then the only sign that the course stopped using Shula.
     *
     * A course Shula never accepted data for is not reported: there is nothing
     * to withdraw, and its id is not Shula's to know. The registry cannot tell
     * whether the tool was still there before the restore, so a course that
     * lost it earlier is reported again; Shula then restarts its grace period.
     *
     * @param \core\event\course_restored $event The restore's event.
     * @return bool True when the restore deleted the course's contents, Shula
     *              has accepted data for the course, and the course does not
     *              use Shula now.
     */
    private static function restore_removed_the_tool(\core\event\course_restored $event): bool {
        global $CFG;

        // The event comes from a restore, which has loaded these; a caller
        // that builds the event itself may not have.
        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');

        // Checked for null first: the target "current course, deleting" is 0.
        $target = $event->other['target'] ?? null;
        if ($target === null) {
            return false;
        }
        $deleting = [\backup::TARGET_CURRENT_DELETING, \backup::TARGET_EXISTING_DELETING];
        if (!in_array((int)$target, $deleting, true)) {
            return false;
        }

        $courseid = (int)$event->courseid;
        return \local_shula\service\course_registry::is_known($courseid)
            && !self::is_shula_active_in_course($courseid);
    }

    /**
     * Queues the notice that a course no longer uses Shula.
     *
     * The course goes with the notice as it is now, so Shula can identify it.
     * Shula answers by starting the course's deletion grace period, which the
     * next bulk sync of the course ends.
     *
     * @param int $courseid The course that lost its last Shula tool.
     * @return void
     */
    private static function queue_tool_removed_notice(int $courseid): void {
        global $DB;

        $course = $DB->get_record('course', ['id' => $courseid]);
        $courseitem = $course ? \local_shula\service\payload_builder::build_course_item($course) : null;

        $task = new \local_shula\task\send_webhook();
        $task->set_custom_data([
            'event_type'  => 'lti_tool_deleted',
            'courseid'    => $courseid,
            'cmid'        => null,
            'modname'     => 'lti',
            'course_item' => $courseitem,
        ]);
        \core\task\manager::queue_adhoc_task($task);
    }

    /**
     * Observer for an activity restored from the course recycle bin.
     *
     * The restore recreates the activity without firing course_module_created,
     * and course_restored fires for whole-course restores only. It names the
     * bin item, not the new course module, hence a bulk sync of the course
     * rather than one module event. The bin restores through core's restore,
     * so the restore hook has usually queued that bulk sync already; this
     * then finds it pending.
     *
     * @param \tool_recyclebin\event\course_bin_item_restored $event The event object.
     */
    public static function course_bin_item_restored(\tool_recyclebin\event\course_bin_item_restored $event) {
        self::sync_restored_course((int)$event->courseid);
    }

    /**
     * Queues one bulk sync for a course a restore added activities to, if the
     * course uses Shula.
     *
     * A restore inserts activities without firing course_module_created, so a
     * bulk sync of the course is how Shula hears of them. Called by the
     * restore observers and by the restore hook
     * (backup/moodle2/restore_local_shula_plugin.class.php), which core calls
     * once per restored activity: the first call queues the sync, and the
     * others find it pending.
     *
     * @param int $courseid The course the restore added to.
     * @return void
     */
    public static function sync_restored_course(int $courseid): void {
        // The restored activity may be the Shula tool itself.
        if (!self::is_shula_active_in_course($courseid)) {
            return;
        }

        // A bulk sync already pending covers this restore.
        $customdata = ['courseid' => $courseid];
        if (\local_shula\service\task_dedupe::is_pending('\\local_shula\\task\\bulk_sync', $customdata)) {
            return;
        }

        $task = new \local_shula\task\bulk_sync();
        $task->set_custom_data($customdata);
        \core\task\manager::queue_adhoc_task($task);
    }

    /**
     * Queues a module-level webhook task, unless an identical one is pending.
     *
     * @param string $eventtype The type of event (e.g., 'file_created').
     * @param object $event The Moodle event object.
     */
    private static function queue_webhook_task($eventtype, $event) {
        $customdata = [
            'event_type' => $eventtype,
            'cmid'       => $event->contextinstanceid,
            'courseid'   => $event->courseid,
            'modname'    => $event->other['modulename'] ?? 'unknown',
        ];

        // Through task_dedupe, because customdata is a TEXT column: an equality
        // condition on one raises dml_exception rather than returning false.
        $classname = '\\local_shula\\task\\send_webhook';
        if (\local_shula\service\task_dedupe::is_pending($classname, $customdata)) {
            return;
        }

        $task = new \local_shula\task\send_webhook();
        $task->set_custom_data($customdata);
        \core\task\manager::queue_adhoc_task($task);
    }

    /**
     * Queues a course-level sync task, unless an identical one is pending.
     *
     * @param string $eventtype The type of event (e.g., 'course_sync').
     * @param object $event The Moodle event object.
     */
    private static function queue_course_task($eventtype, $event) {
        $customdata = [
            'event_type' => $eventtype,
            'courseid'   => $event->courseid,
            'cmid'       => null,
            'modname'    => null,
        ];

        // Through task_dedupe, because customdata is a TEXT column: an equality
        // condition on one raises dml_exception rather than returning false.
        $classname = '\\local_shula\\task\\send_webhook';
        if (\local_shula\service\task_dedupe::is_pending($classname, $customdata)) {
            return;
        }

        $task = new \local_shula\task\send_webhook();
        $task->set_custom_data($customdata);
        \core\task\manager::queue_adhoc_task($task);
    }

    /**
     * Observer for course section creation events.
     *
     * @param \core\event\course_section_created $event The event object.
     */
    public static function course_section_created(\core\event\course_section_created $event) {
        self::handle_section_event($event, 'section_created');
    }

    /**
     * Observer for course section update events.
     *
     * @param \core\event\course_section_updated $event The event object.
     */
    public static function course_section_updated(\core\event\course_section_updated $event) {
        self::handle_section_event($event, 'section_updated');
    }

    /**
     * Observer for course section deletion events.
     *
     * @param \core\event\course_section_deleted $event The event object.
     */
    public static function course_section_deleted(\core\event\course_section_deleted $event) {
        self::handle_section_event($event, 'section_deleted');
    }

    /**
     * Queues the section webhook task for a section event in a Shula course.
     *
     * @param object $event The Moodle event object.
     * @param string $action The action performed (e.g., 'section_created').
     */
    private static function handle_section_event($event, $action) {
        if (!self::is_shula_active_in_course($event->courseid)) {
            return;
        }

        $task = new \local_shula\task\send_section_webhook();
        $task->set_custom_data([
            'courseid'  => $event->courseid,
            // The event's object is the section.
            'sectionid' => $event->objectid,
            'action'    => $action,
        ]);
        \core\task\manager::queue_adhoc_task($task);
    }

    /**
     * Observer for course module update events, hiding and showing included.
     *
     * @param \core\event\course_module_updated $event The event object.
     */
    public static function course_module_updated(\core\event\course_module_updated $event) {
        // Never report a module Shula published.
        if (self::is_shula_managed_module($event->contextinstanceid)) {
            return;
        }

        if (!self::is_shula_active_in_course($event->courseid)) {
            return;
        }

        self::queue_webhook_task('file_updated', $event);
    }
}
