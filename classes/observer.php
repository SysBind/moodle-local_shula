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
 * @copyright  2024 Shula AI
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula;

/**
 * Class observer
 *
 * Handles Moodle events related to courses, modules, and sections.
 *
 * Every callback only decides whether to queue an adhoc task: the payload is
 * built and sent by the task, under cron. Each callback is guarded, so nothing
 * it does can reach core's event dispatcher, which catches \Exception only,
 * and so can never break the teacher's request. The plugin sends nothing until
 * the institution id, the webhook endpoint and the Shula tool host are all set,
 * and no callback queues work before that.
 */
class observer {
    /**
     * Reports a failure a callback kept from core, for developers.
     *
     * @param \core\event\base $event The event being observed.
     * @param \Throwable       $e     The failure.
     * @return void
     */
    private static function report(\core\event\base $event, \Throwable $e): void {
        debugging('local_shula: observer failed for ' . $event->eventname . ': ' . $e->getMessage(), DEBUG_DEVELOPER);
    }

    /**
     * Reports whether the plugin is configured to send anything at all.
     *
     * @return bool True when the institution id, the webhook endpoint and the
     *              Shula tool host are all set.
     */
    private static function is_configured(): bool {
        foreach (['shula_institution_id', 'shula_webhook_endpoint', 'shula_lti_identifier'] as $name) {
            if (trim((string)get_config('local_shula', $name)) === '') {
                return false;
            }
        }
        return true;
    }

    /**
     * Determines whether a course module was published by Shula.
     *
     * Such a module carries Shula's own output and is never reported back. It
     * is recognised by the reserved idnumber prefix, read from a compile-time
     * constant, which already works during course_module_created (Moodle fires
     * it inside add_moduleinfo). The plugin no longer publishes, but modules
     * published by plugin 1.3 and 1.4 can remain in a course.
     *
     * @param int $cmid The course module id.
     * @return bool True when the module belongs to Shula and must not be
     *              reported back to Shula.
     */
    private static function is_shula_managed_module(int $cmid): bool {
        global $DB;

        if ($cmid <= 0) {
            return false;
        }
        $idnumber = $DB->get_field('course_modules', 'idnumber', ['id' => $cmid]);
        return $idnumber !== false && \local_shula\service\managed_module::is_managed_idnumber($idnumber);
    }

    /**
     * Determines whether a deleted course module was published by Shula.
     *
     * The course_modules row is already gone, so only the event's own
     * snapshot can tell. An event without one counts as not managed.
     *
     * @param \core\event\course_module_deleted $event The event object.
     * @return bool True when the snapshot marks the module as Shula's.
     */
    private static function was_shula_managed_module(\core\event\course_module_deleted $event): bool {
        try {
            $snapshot = $event->get_record_snapshot('course_modules', $event->objectid);
        } catch (\coding_exception $e) {
            return false;
        }
        return is_object($snapshot) && isset($snapshot->idnumber)
            && \local_shula\service\managed_module::is_managed_idnumber($snapshot->idnumber);
    }

    /**
     * Determines if Shula LTI tool is active within a given course.
     *
     * True when one of the course's External tool activities uses a tool on
     * the configured Shula tool host (\local_shula\service\shula_lti). Read
     * afresh on every call: a cached answer goes stale as soon as the tool is
     * added or removed in the same request.
     *
     * @param int $courseid The Moodle course ID.
     * @return bool True if Shula is active, false otherwise.
     */
    private static function is_shula_active_in_course(int $courseid): bool {
        $identifier = (string)get_config('local_shula', 'shula_lti_identifier');
        if ($identifier === '' || $courseid <= 0) {
            return false;
        }
        return \local_shula\service\shula_lti::course_uses_shula_lti($courseid, $identifier);
    }

    /**
     * Forgets a deleted course.
     *
     * The registry row is what the deletion notice reads. The notice itself is
     * queued earlier, from the before_course_deleted hook, while the course
     * still exists. Runs whatever the configuration, so the table never
     * outlives its courses.
     *
     * XMLDB foreign keys are documentation on some supported databases, so they
     * must never be the only cleanup mechanism.
     *
     * @param \core\event\course_deleted $event The event object.
     */
    public static function course_deleted_cleanup(\core\event\course_deleted $event) {
        try {
            \local_shula\service\course_registry::forget((int)$event->courseid);
        } catch (\Throwable $e) {
            self::report($event, $e);
        }
    }

    /**
     * Observer for course update events.
     *
     * @param \core\event\course_updated $event The event object.
     */
    public static function course_updated(\core\event\course_updated $event) {
        try {
            $courseid = (int)$event->courseid;
            if (!self::is_configured() || !self::is_shula_active_in_course($courseid)) {
                return;
            }
            self::queue_once(new \local_shula\task\send_webhook(), [
                'event_type' => 'course_sync',
                'courseid'   => $courseid,
                'cmid'       => null,
                'modname'    => null,
            ]);
        } catch (\Throwable $e) {
            self::report($event, $e);
        }
    }

    /**
     * Observer for course module creation events.
     *
     * @param \core\event\course_module_created $event The event object.
     */
    public static function course_module_created(\core\event\course_module_created $event) {
        try {
            if (!self::is_configured()) {
                return;
            }
            $courseid = (int)$event->courseid;
            $cmid = (int)$event->contextinstanceid;

            // A module Shula published is never reported back to Shula, or
            // Shula would read its own output as course material.
            if (self::is_shula_managed_module($cmid) || !self::is_shula_active_in_course($courseid)) {
                return;
            }

            $modname = (string)($event->other['modulename'] ?? 'unknown');
            if ($modname === 'lti') {
                // The tool created here may be what makes the course use
                // Shula: send the whole course.
                self::queue_once(new \local_shula\task\bulk_sync(), ['courseid' => $courseid]);
                return;
            }
            self::queue_module_task('file_created', $courseid, $cmid, $modname);
        } catch (\Throwable $e) {
            self::report($event, $e);
        }
    }

    /**
     * Observer for course module deletion events.
     *
     * Removing an External tool activity may end Shula in the course. That is
     * decided when the task runs, on the course's state then, and only a
     * course Shula holds data for is ever named to it.
     *
     * @param \core\event\course_module_deleted $event The event object.
     */
    public static function course_module_deleted(\core\event\course_module_deleted $event) {
        try {
            if (!self::is_configured() || self::was_shula_managed_module($event)) {
                return;
            }
            $courseid = (int)$event->courseid;
            $cmid = (int)$event->contextinstanceid;
            $modname = (string)($event->other['modulename'] ?? 'unknown');

            $known = \local_shula\service\course_registry::is_known($courseid);
            if ($modname === 'lti') {
                if ($known || self::is_shula_active_in_course($courseid)) {
                    self::queue_once(new \local_shula\task\send_webhook(), [
                        'event_type' => 'lti_tool_check',
                        'courseid'   => $courseid,
                        'cmid'       => $cmid,
                        'modname'    => 'lti',
                    ]);
                }
                return;
            }

            if ($known || self::is_shula_active_in_course($courseid)) {
                self::queue_module_task('file_deleted', $courseid, $cmid, $modname);
            }
        } catch (\Throwable $e) {
            self::report($event, $e);
        }
    }

    /**
     * Observer for course restore events.
     *
     * @param \core\event\course_restored $event The event object.
     */
    public static function course_restored(\core\event\course_restored $event) {
        try {
            self::sync_restored_course((int)$event->courseid);
        } catch (\Throwable $e) {
            self::report($event, $e);
        }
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
        try {
            self::sync_restored_course((int)$event->courseid);
        } catch (\Throwable $e) {
            self::report($event, $e);
        }
    }

    /**
     * Queues one bulk sync for a course a restore added to, if the course
     * uses Shula.
     *
     * A restore inserts activities without firing course_module_created, so a
     * bulk sync of the course is how Shula hears of them. Called by the
     * restore observers and by the restore hook
     * (backup/moodle2/restore_local_shula_plugin.class.php). A bulk sync
     * already pending covers the call. Never throws: a restore must not fail
     * because of Shula.
     *
     * @param int $courseid The course the restore added to.
     * @return bool True when the course uses Shula and a bulk sync for it is
     *              queued or pending.
     */
    public static function sync_restored_course(int $courseid): bool {
        try {
            if (!self::is_configured() || !self::is_shula_active_in_course($courseid)) {
                return false;
            }
            self::queue_once(new \local_shula\task\bulk_sync(), ['courseid' => $courseid]);
            return true;
        } catch (\Throwable $e) {
            debugging('local_shula: could not queue the sync of restored course ' . $courseid . ': '
                . $e->getMessage(), DEBUG_DEVELOPER);
            return false;
        }
    }

    /**
     * Queues a module-level webhook task, unless an identical one is pending.
     *
     * @param string $eventtype The type of event (e.g., 'file_created').
     * @param int    $courseid  The course id.
     * @param int    $cmid      The course module id.
     * @param string $modname   The module type.
     * @return void
     */
    private static function queue_module_task(string $eventtype, int $courseid, int $cmid, string $modname): void {
        self::queue_once(new \local_shula\task\send_webhook(), [
            'event_type' => $eventtype,
            'cmid'       => $cmid,
            'courseid'   => $courseid,
            'modname'    => $modname,
        ]);
    }

    /**
     * Queues a task, unless an identical one is pending and not yet started.
     *
     * @param \core\task\adhoc_task $task       The task.
     * @param array                 $customdata Its custom data.
     * @return void
     */
    private static function queue_once(\core\task\adhoc_task $task, array $customdata): void {
        if (\local_shula\service\task_dedupe::is_pending('\\' . get_class($task), $customdata)) {
            return;
        }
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
     * A created or updated section is sent as it is when the task runs, so an
     * identical pending task covers it. A deletion is always queued.
     *
     * @param \core\event\base $event  The Moodle event object.
     * @param string           $action The action performed (e.g., 'section_created').
     * @return void
     */
    private static function handle_section_event(\core\event\base $event, string $action): void {
        try {
            $courseid = (int)$event->courseid;
            if (!self::is_configured() || !self::is_shula_active_in_course($courseid)) {
                return;
            }

            $customdata = [
                'courseid'  => $courseid,
                // The event's object is the section.
                'sectionid' => (int)$event->objectid,
                'action'    => $action,
            ];
            $task = new \local_shula\task\send_section_webhook();
            if ($action === 'section_deleted') {
                $task->set_custom_data($customdata);
                \core\task\manager::queue_adhoc_task($task);
                return;
            }
            self::queue_once($task, $customdata);
        } catch (\Throwable $e) {
            self::report($event, $e);
        }
    }

    /**
     * Observer for course module update events, hiding and showing included.
     *
     * @param \core\event\course_module_updated $event The event object.
     */
    public static function course_module_updated(\core\event\course_module_updated $event) {
        try {
            if (!self::is_configured()) {
                return;
            }
            $courseid = (int)$event->courseid;
            $cmid = (int)$event->contextinstanceid;

            // Never report a module Shula published.
            if (self::is_shula_managed_module($cmid) || !self::is_shula_active_in_course($courseid)) {
                return;
            }
            self::queue_module_task('file_updated', $courseid, $cmid, (string)($event->other['modulename'] ?? 'unknown'));
        } catch (\Throwable $e) {
            self::report($event, $e);
        }
    }
}
