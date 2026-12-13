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
 * Tests for observer guards and task queue boundaries.
 *
 * @package    local_shula
 * @category   test
 * @copyright  2026 Michael Levinov <michael@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula;

use advanced_testcase;
use local_shula\service\managed_module;
use ReflectionMethod;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');

/**
 * Exercises public callbacks with real courses, modules and queued tasks.
 *
 * @group local_shula
 * @covers \local_shula\observer
 */
final class observer_edge_cases_test extends advanced_testcase {
    /** @var string The task class for course and module webhooks. */
    private const SEND_WEBHOOK = '\\local_shula\\task\\send_webhook';

    /** @var string The task class for section webhooks. */
    private const SEND_SECTION_WEBHOOK = '\\local_shula\\task\\send_section_webhook';

    /** @var string The task class for a full course sync. */
    private const BULK_SYNC = '\\local_shula\\task\\bulk_sync';

    /**
     * Configures Shula without committing PHPUnit's transaction.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('shula_institution_id', 'inst-uuid', 'local_shula');
        set_config('shula_lti_identifier', 'shula-ai.com', 'local_shula');
        // The observers queue nothing until the endpoint is set too.
        set_config('shula_webhook_endpoint', 'https://shula.invalid/api/v1/webhook/moodle/', 'local_shula');
        // Call observers explicitly: non-internal observers are deferred in
        // PHPUnit's transaction, which would make negative assertions vacuous.
    }

    /**
     * Repeated course updates keep the pending task, without hiding other courses.
     *
     * @return void
     */
    public function test_course_updates_queue_one_sync_per_active_course(): void {
        $first = $this->shula_course();
        $second = $this->shula_course();
        $firstevent = $this->course_updated_event($first);
        $secondevent = $this->course_updated_event($second);
        $this->clear_tasks();

        observer::course_updated($firstevent);

        $expected = [[
            'classname' => self::SEND_WEBHOOK,
            'customdata' => [
                'event_type' => 'course_sync',
                'courseid' => (int)$first->id,
                'cmid' => null,
                'modname' => null,
            ],
        ]];
        $this->assertSame($expected, $this->queued());
        $pending = $this->queued_tasks();

        observer::course_updated($firstevent);

        $this->assertEquals($pending, $this->queued_tasks(), 'A duplicate must preserve the existing task, including its id.');

        observer::course_updated($secondevent);

        $expected[] = [
            'classname' => self::SEND_WEBHOOK,
            'customdata' => [
                'event_type' => 'course_sync',
                'courseid' => (int)$second->id,
                'cmid' => null,
                'modname' => null,
            ],
        ];
        $this->assertSame($expected, $this->queued());
    }

    /**
     * An update to a course without the tool queues no Shula task.
     *
     * @return void
     */
    public function test_inactive_course_update_queues_nothing(): void {
        $course = $this->getDataGenerator()->create_course();
        $event = $this->course_updated_event($course);
        $this->clear_tasks();

        observer::course_updated($event);

        $this->assertSame([], $this->queued());
    }

    /**
     * A deleted section is reported only when its course uses Shula.
     *
     * @dataProvider active_course_provider
     * @param bool $active Whether the course has the Shula tool.
     * @return void
     */
    public function test_section_deletion_queues_only_for_active_courses(bool $active): void {
        global $DB;

        $course = $active ? $this->shula_course() : $this->getDataGenerator()->create_course();
        $section = course_create_section($course->id);
        $sink = $this->redirectEvents();
        $this->assertTrue(course_delete_section($course, $section, true));
        $events = array_values(array_filter($sink->get_events(), static function (\core\event\base $event): bool {
            return $event instanceof \core\event\course_section_deleted;
        }));
        $sink->close();
        $this->assertCount(1, $events);
        $this->assertFalse($DB->record_exists('course_sections', ['id' => $section->id]));
        $this->clear_tasks();

        observer::course_section_deleted($events[0]);

        $expected = $active ? [[
            'classname' => self::SEND_SECTION_WEBHOOK,
            'customdata' => [
                'courseid' => (int)$events[0]->courseid,
                'sectionid' => (int)$events[0]->objectid,
                'action' => 'section_deleted',
            ],
        ]] : [];
        $this->assertSame($expected, $this->queued());
    }

    /**
     * Courses with and without the Shula tool.
     *
     * @return array
     */
    public static function active_course_provider(): array {
        return [
            'active course' => [true],
            'inactive course' => [false],
        ];
    }

    /**
     * Missing deletion snapshots fall back to the row, when one still exists.
     *
     * @dataProvider deletion_without_snapshot_provider
     * @param bool $managed Whether Shula published the module.
     * @param bool $deleted Whether the module row has already been deleted.
     * @param bool $active Whether the course has the Shula tool.
     * @param bool $reported Whether a deletion webhook should be queued.
     * @return void
     */
    public function test_module_deletion_without_snapshot(
        bool $managed,
        bool $deleted,
        bool $active,
        bool $reported
    ): void {
        global $DB;

        $course = $active ? $this->shula_course() : $this->getDataGenerator()->create_course();
        $page = $this->getDataGenerator()->create_module('page', [
            'course' => $course->id,
            'idnumber' => $managed ? managed_module::IDNUMBER_PREFIX . 'legacy:gate' : 'teacher-page',
        ]);
        // A newly constructed event deliberately carries no record snapshots.
        $event = $this->module_event(\core\event\course_module_deleted::class, $page);
        if ($deleted) {
            course_delete_module($page->cmid);
        }
        $this->assertSame(!$deleted, $DB->record_exists('course_modules', ['id' => $page->cmid]));
        $this->clear_tasks();

        observer::course_module_deleted($event);

        $expected = $reported ? [[
            'classname' => self::SEND_WEBHOOK,
            'customdata' => [
                'event_type' => 'file_deleted',
                'cmid' => (int)$event->contextinstanceid,
                'courseid' => (int)$course->id,
                'modname' => 'page',
            ],
        ]] : [];
        $this->assertSame($expected, $this->queued());

        // Events replayed from the log cannot supply snapshots at all.
        $this->clear_tasks();
        $restored = \core\event\base::restore($event->get_data(), []);
        $this->assertInstanceOf(\core\event\course_module_deleted::class, $restored);
        $this->assertTrue($restored->is_restored());
        observer::course_module_deleted($restored);
        $this->assertSame($expected, $this->queued());
    }

    /**
     * The table fallback must distinguish ordinary, managed and missing rows.
     *
     * @return array
     */
    public static function deletion_without_snapshot_provider(): array {
        return [
            'ordinary live row' => [false, false, true, true],
            'managed live row' => [true, false, true, false],
            'already deleted ordinary row' => [false, true, true, true],
            'ordinary module in inactive course' => [false, false, false, false],
        ];
    }

    /**
     * Restoring a course without the tool does not queue a sync or removal notice.
     *
     * @return void
     */
    public function test_inactive_course_restore_queues_nothing(): void {
        $course = $this->getDataGenerator()->create_course();
        $event = $this->course_restored_event($course);
        $this->clear_tasks();

        observer::course_restored($event);

        $this->assertSame([], $this->queued());

        $data = $event->get_data();
        unset($data['other']['target']);
        $restored = \core\event\base::restore($data, []);
        $this->assertInstanceOf(\core\event\course_restored::class, $restored);
        observer::course_restored($restored);
        $this->assertSame([], $this->queued());
    }

    /**
     * A pending bulk sync covers only its own restored course.
     *
     * @return void
     */
    public function test_pending_restore_sync_is_preserved_without_hiding_another_course(): void {
        $first = $this->shula_course();
        $second = $this->shula_course();
        $this->clear_tasks();
        $task = new \local_shula\task\bulk_sync();
        $task->set_custom_data(['courseid' => (int)$first->id]);
        \core\task\manager::queue_adhoc_task($task);
        $pending = $this->queued_tasks();

        observer::course_restored($this->course_restored_event($first));

        $this->assertEquals($pending, $this->queued_tasks(), 'The pending bulk sync must not be replaced or duplicated.');

        observer::course_restored($this->course_restored_event($second));

        $this->assertSame([
            ['classname' => self::BULK_SYNC, 'customdata' => ['courseid' => (int)$first->id]],
            ['classname' => self::BULK_SYNC, 'customdata' => ['courseid' => (int)$second->id]],
        ], $this->queued());
        $pending = $this->queued_tasks();

        observer::course_restored($this->course_restored_event($second));

        $this->assertEquals($pending, $this->queued_tasks());
    }

    /**
     * Updates ignore managed modules and inactive courses, but report ordinary modules.
     *
     * @dataProvider module_update_provider
     * @param bool $managed Whether Shula published the module.
     * @param bool $active Whether the course has the Shula tool.
     * @param bool $reported Whether an update webhook should be queued.
     * @return void
     */
    public function test_module_update_guards(bool $managed, bool $active, bool $reported): void {
        $course = $active ? $this->shula_course() : $this->getDataGenerator()->create_course();
        $page = $this->getDataGenerator()->create_module('page', [
            'course' => $course->id,
            'idnumber' => $managed ? managed_module::IDNUMBER_PREFIX . 'legacy:gate' : 'teacher-page',
        ]);
        $event = $this->module_event(\core\event\course_module_updated::class, $page);
        $this->clear_tasks();

        observer::course_module_updated($event);

        $expected = $reported ? [[
            'classname' => self::SEND_WEBHOOK,
            'customdata' => [
                'event_type' => 'file_updated',
                'cmid' => (int)$event->contextinstanceid,
                'courseid' => (int)$course->id,
                'modname' => 'page',
            ],
        ]] : [];
        $this->assertSame($expected, $this->queued());
    }

    /**
     * Both early returns and the ordinary-module control.
     *
     * @return array
     */
    public static function module_update_provider(): array {
        return [
            'managed module in active course' => [true, true, false],
            'ordinary module in inactive course' => [false, false, false],
            'ordinary module in active course' => [false, true, true],
        ];
    }

    /**
     * Module queue deduplication retains distinct modules and event types.
     *
     * @return void
     */
    public function test_duplicate_module_updates_preserve_other_modules_and_event_types(): void {
        $course = $this->shula_course();
        $first = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $second = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $updated = $this->module_event(\core\event\course_module_updated::class, $first);
        $created = $this->module_event(\core\event\course_module_created::class, $first);
        $otherupdated = $this->module_event(\core\event\course_module_updated::class, $second);
        $this->clear_tasks();

        observer::course_module_updated($updated);

        $expected = [[
            'classname' => self::SEND_WEBHOOK,
            'customdata' => [
                'event_type' => 'file_updated',
                'cmid' => (int)$updated->contextinstanceid,
                'courseid' => (int)$course->id,
                'modname' => 'page',
            ],
        ]];
        $this->assertSame($expected, $this->queued());
        $pending = $this->queued_tasks();

        observer::course_module_updated($updated);

        $this->assertEquals($pending, $this->queued_tasks(), 'A duplicate module update must preserve the pending task.');

        observer::course_module_created($created);
        observer::course_module_updated($otherupdated);

        $expected[] = [
            'classname' => self::SEND_WEBHOOK,
            'customdata' => [
                'event_type' => 'file_created',
                'cmid' => (int)$created->contextinstanceid,
                'courseid' => (int)$course->id,
                'modname' => 'page',
            ],
        ];
        $expected[] = [
            'classname' => self::SEND_WEBHOOK,
            'customdata' => [
                'event_type' => 'file_updated',
                'cmid' => (int)$otherupdated->contextinstanceid,
                'courseid' => (int)$course->id,
                'modname' => 'page',
            ],
        ];
        $this->assertSame($expected, $this->queued());
    }

    /**
     * Invalid ids cannot identify a managed module.
     *
     * @return void
     */
    public function test_invalid_module_ids_are_not_managed(): void {
        $course = $this->getDataGenerator()->create_course();
        $page = $this->getDataGenerator()->create_module('page', [
            'course' => $course->id,
            'idnumber' => managed_module::IDNUMBER_PREFIX . 'legacy:gate',
        ]);
        // Real module contexts cannot carry nonpositive ids, so this guard
        // cannot be reached through a valid public module event.
        $method = new ReflectionMethod(observer::class, 'is_shula_managed_module');
        $method->setAccessible(true);
        $this->assertTrue($method->invoke(null, (int)$page->cmid));

        foreach ([0, -1] as $cmid) {
            $this->assertFalse($method->invoke(null, $cmid), var_export($cmid, true));
        }
    }

    /**
     * Creates a course that uses the configured Shula host.
     *
     * @return \stdClass The generated course.
     */
    private function shula_course(): \stdClass {
        $course = $this->getDataGenerator()->create_course();
        $this->getDataGenerator()->create_module('lti', [
            'course' => $course->id,
            'toolurl' => 'https://shula-ai.com/lti/launch',
        ]);
        return $course;
    }

    /**
     * Builds a course update event for a generated course.
     *
     * @param \stdClass $course The course.
     * @return \core\event\course_updated The event.
     */
    private function course_updated_event(\stdClass $course): \core\event\course_updated {
        return \core\event\course_updated::create([
            'objectid' => (int)$course->id,
            'courseid' => (int)$course->id,
            'context' => \context_course::instance($course->id),
            'other' => [
                'shortname' => $course->shortname,
                'fullname' => $course->fullname,
            ],
        ]);
    }

    /**
     * Builds a whole-course restore event with core's restore metadata.
     *
     * @param \stdClass $course The restored course.
     * @return \core\event\course_restored The event.
     */
    private function course_restored_event(\stdClass $course): \core\event\course_restored {
        return \core\event\course_restored::create([
            'objectid' => (int)$course->id,
            'courseid' => (int)$course->id,
            'context' => \context_course::instance($course->id),
            'other' => [
                'type' => \backup::TYPE_1COURSE,
                'target' => \backup::TARGET_NEW_COURSE,
                'mode' => \backup::MODE_GENERAL,
                'operation' => \backup::OPERATION_RESTORE,
                'samesite' => true,
            ],
        ]);
    }

    /**
     * Builds a module event without attaching a record snapshot.
     *
     * @param string $eventclass The core module event class.
     * @param \stdClass $page The generated page module.
     * @return \core\event\base The event.
     */
    private function module_event(string $eventclass, \stdClass $page): \core\event\base {
        return $eventclass::create([
            'objectid' => (int)$page->cmid,
            'courseid' => (int)$page->course,
            'context' => \context_module::instance($page->cmid),
            'other' => [
                'modulename' => 'page',
                'instanceid' => (int)$page->id,
                'name' => $page->name,
            ],
        ]);
    }

    /**
     * Removes tasks emitted while generating the fixtures.
     *
     * @return void
     */
    private function clear_tasks(): void {
        global $DB;
        $DB->delete_records('task_adhoc');
    }

    /**
     * Reads actual queue rows, including ids, to detect replacement of pending tasks.
     *
     * @return array The queued tasks in insertion order.
     */
    private function queued_tasks(): array {
        global $DB;
        return $DB->get_records('task_adhoc', [], 'id');
    }

    /**
     * Reads every queued task, so assertions also reject unrelated task classes.
     *
     * @return array The queued classes and decoded payloads.
     */
    private function queued(): array {
        $queued = [];
        foreach ($this->queued_tasks() as $row) {
            $queued[] = [
                'classname' => $row->classname,
                'customdata' => json_decode($row->customdata, true),
            ];
        }
        return $queued;
    }
}
