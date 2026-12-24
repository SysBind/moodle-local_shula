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
 * Tests for the course deletion notice.
 *
 * Every test deletes a real course through core's delete_course(), so the
 * hook dispatch, the order of deletion and the course_deleted event are
 * core's own.
 *
 * @package    local_shula
 * @category   test
 * @copyright  2026 Michael Levinov <michael@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula;

use advanced_testcase;
use local_shula\service\course_registry;
use local_shula\service\payload_builder;

/**
 * Class course_deletion_test
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\local_shula\hook\course_deletion::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_shula\service\course_registry::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_shula\observer::class)]
#[\PHPUnit\Framework\Attributes\Group('local_shula')]
final class course_deletion_test extends advanced_testcase {
    /** @var string The task class a deletion notice is queued as. */
    private const SEND_WEBHOOK = '\\local_shula\\task\\send_webhook';

    /**
     * Resets the database after each test.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        // Shula AI is off by default: these tests run in a category where it is on.
        set_config('category_state_' . \core_course_category::get_default()->id, 1, 'local_shula');
        \local_shula\service\category_state::reset_caches();
    }

    /**
     * Deleting a course Shula knows queues one deletion notice with a snapshot.
     *
     * The notice is built before Moodle removes anything, so it carries the
     * course as it was, and send_webhook sends it without reading the course.
     *
     * @return void
     */
    public function test_deleting_a_known_course_queues_one_notice_with_a_snapshot(): void {
        global $DB;
        $course = $this->getDataGenerator()->create_course();
        course_registry::remember((int)$course->id);
        $record = $DB->get_record('course', ['id' => $course->id], '*', MUST_EXIST);
        $DB->delete_records('task_adhoc');

        $this->delete_quietly($record);

        $this->assertFalse($DB->record_exists('course', ['id' => $course->id]));
        $this->assertSame([[
            'event_type'  => 'lti_tool_deleted',
            'courseid'    => (int)$course->id,
            'cmid'        => null,
            'modname'     => 'course',
            'course_item' => json_decode(json_encode(payload_builder::build_course_item($record)), true),
        ]], $this->queued_notices());
    }

    /**
     * Deleting a course Shula never accepted data for names it to no one.
     *
     * @return void
     */
    public function test_deleting_an_unknown_course_queues_nothing(): void {
        global $DB;
        $course = $this->getDataGenerator()->create_course();
        $DB->delete_records('task_adhoc');

        $this->delete_quietly($course);

        $this->assertFalse($DB->record_exists('course', ['id' => $course->id]));
        $this->assertSame([], $this->queued_notices());
    }

    /**
     * A deleted course is forgotten, so the table never outlives its courses.
     *
     * @return void
     */
    public function test_course_deletion_forgets_the_course(): void {
        // The forgetting runs from a non-internal observer, which Moodle defers
        // until the surrounding transaction commits. PHPUnit wraps each test in
        // one, so the observer would never fire without this.
        $this->preventResetByRollback();
        $course = $this->getDataGenerator()->create_course();
        course_registry::remember((int)$course->id);

        $this->delete_quietly($course);

        $this->assertFalse(course_registry::is_known((int)$course->id));
    }

    /**
     * Nothing the hook callback does can stop delete_course() halfway.
     *
     * Moodle runs hook callbacks without a try/catch, so an exception escaping
     * one would leave the course half deleted. Here the snapshot cannot be
     * built -- the record lacks its summary, and the test turns the warning into
     * an exception -- and the course must still be deleted, with nothing queued
     * and the failure reported.
     *
     * The incomplete record also draws core's own debugging() from the
     * course_deleted event's snapshot check, so the test looks for the
     * plugin's message rather than counting calls.
     *
     * @return void
     */
    public function test_a_failing_notice_never_stops_the_deletion(): void {
        global $DB;
        $course = $this->getDataGenerator()->create_course();
        course_registry::remember((int)$course->id);
        $record = $DB->get_record('course', ['id' => $course->id], '*', MUST_EXIST);
        unset($record->summary);
        $DB->delete_records('task_adhoc');

        set_error_handler(function (int $errno, string $errstr, string $errfile, int $errline): bool {
            throw new \ErrorException($errstr, 0, $errno, $errfile, $errline);
        }, E_WARNING);
        try {
            $this->delete_quietly($record);
        } finally {
            restore_error_handler();
        }

        $messages = array_map(fn($debugging) => $debugging->message, $this->getDebuggingMessages());
        $this->resetDebugging();
        $this->assertNotEmpty(
            preg_grep('/^local_shula: could not queue the deletion notice for course \d+/', $messages),
            'The callback must report the failure it kept from delete_course().'
        );
        $this->assertFalse($DB->record_exists('course', ['id' => $course->id]));
        $this->assertSame([], $this->queued_notices());
    }

    /**
     * The registry keeps one row per course and drops it on request.
     *
     * @return void
     */
    public function test_the_registry_remembers_a_course_once_and_forgets_it(): void {
        global $DB;
        $course = $this->getDataGenerator()->create_course();
        $this->assertFalse(course_registry::is_known((int)$course->id));

        course_registry::remember((int)$course->id);
        course_registry::remember((int)$course->id);

        $this->assertSame(1, $DB->count_records(course_registry::TABLE, ['courseid' => $course->id]));
        $this->assertTrue(course_registry::is_known((int)$course->id));

        course_registry::forget((int)$course->id);

        $this->assertFalse(course_registry::is_known((int)$course->id));
    }

    /**
     * Non-positive course ids are ignored and never written to the registry.
     *
     * @return void
     */
    public function test_the_registry_ignores_non_positive_course_ids(): void {
        global $DB;

        course_registry::remember(0);
        course_registry::remember(-1);

        $this->assertSame(0, $DB->count_records(course_registry::TABLE));
    }

    /**
     * A write exception caused by a concurrent insert for the same course is
     * swallowed once the re-check confirms the row exists.
     *
     * @return void
     */
    public function test_remember_swallows_write_exception_when_concurrent_insert_wins(): void {
        global $DB;

        $mockdb = $this->createMock(\moodle_database::class);
        $mockdb->expects($this->exactly(2))
            ->method('record_exists')
            ->with(course_registry::TABLE, ['courseid' => 42])
            ->willReturnOnConsecutiveCalls(false, true);
        $mockdb->expects($this->once())
            ->method('insert_record')
            ->with(
                course_registry::TABLE,
                $this->callback(fn($record): bool => (int)$record->courseid === 42)
            )
            ->willThrowException(new \dml_write_exception('duplicate key'));

        $realdb = $DB;
        $DB = $mockdb;
        try {
            course_registry::remember(42);
        } finally {
            $DB = $realdb;
        }
    }

    /**
     * A write exception that leaves the course absent from the registry is a
     * real failure and must be rethrown unchanged.
     *
     * @return void
     */
    public function test_remember_rethrows_write_exception_when_course_is_still_absent(): void {
        global $DB;

        $expected = new \dml_write_exception('disk full');
        $mockdb = $this->createMock(\moodle_database::class);
        $mockdb->expects($this->exactly(2))
            ->method('record_exists')
            ->with(course_registry::TABLE, ['courseid' => 42])
            ->willReturnOnConsecutiveCalls(false, false);
        $mockdb->expects($this->once())
            ->method('insert_record')
            ->with(
                course_registry::TABLE,
                $this->callback(fn($record): bool => (int)$record->courseid === 42)
            )
            ->willThrowException($expected);

        $caught = null;
        $realdb = $DB;
        $DB = $mockdb;
        try {
            course_registry::remember(42);
        } catch (\dml_write_exception $e) {
            $caught = $e;
        } finally {
            $DB = $realdb;
        }

        $this->assertSame($expected, $caught);
    }

    /**
     * Deletes a course through core, with its output captured.
     *
     * @param \stdClass $course The course record handed to delete_course().
     * @return void
     */
    private function delete_quietly(\stdClass $course): void {
        ob_start();
        try {
            delete_course($course, false);
        } finally {
            ob_end_clean();
        }
    }

    /**
     * Returns the custom data of every queued send_webhook task, oldest first.
     *
     * @return array[] The decoded custom data.
     */
    private function queued_notices(): array {
        global $DB;

        $notices = [];
        foreach ($DB->get_records('task_adhoc', ['classname' => self::SEND_WEBHOOK], 'id') as $row) {
            $notices[] = json_decode($row->customdata, true);
        }
        return $notices;
    }
}
