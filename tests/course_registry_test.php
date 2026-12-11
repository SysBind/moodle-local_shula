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
 * Tests for failures while remembering a course.
 *
 * @package    local_shula
 * @category   test
 * @copyright  2026 Michael Levinov <michael@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula;

use advanced_testcase;
use local_shula\service\course_registry;

/**
 * Class course_registry_test
 *
 * @group local_shula
 * @covers \local_shula\service\course_registry
 */
final class course_registry_test extends advanced_testcase {
    /**
     * Only a concurrent registration makes an insertion failure harmless.
     *
     * The database double induces the failed insert without a real SQL error,
     * which would abort PostgreSQL's surrounding test transaction. Existence
     * checks and the competing writer's insert still use the real database.
     *
     * @dataProvider write_failure_provider
     * @param bool $concurrentinsert Whether another delivery wins the insertion race.
     * @return void
     */
    public function test_remember_only_swallows_a_concurrent_insert_failure(bool $concurrentinsert): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $courseid = (int)$course->id;
        $this->assertFalse(course_registry::is_known($courseid));

        $realdb = $DB;
        $winner = (object)[
            'courseid'          => $courseid,
            'timecreated'       => 1234567890,
            'layoutrevision'    => 17,
            'layoutfingerprint' => str_repeat('a', 64),
        ];
        $failure = new \dml_write_exception($concurrentinsert ? 'Duplicate courseid' : 'Unrelated write failure');
        $database = $this->createMock(\moodle_database::class);
        // Moodle tracks real writes using the prefix on the global database.
        $database->method('get_prefix')->willReturn($realdb->get_prefix());
        $database->expects($this->exactly(2))
            ->method('record_exists')
            ->with(course_registry::TABLE, ['courseid' => $courseid])
            ->willReturnCallback([$realdb, 'record_exists']);
        $database->expects($this->once())
            ->method('insert_record')
            ->with(course_registry::TABLE, $this->callback(function (\stdClass $record) use ($courseid): bool {
                $this->assertSame($courseid, $record->courseid);
                $this->assertIsInt($record->timecreated);
                $this->assertSame(0, $record->layoutrevision);
                $this->assertNull($record->layoutfingerprint);
                return true;
            }))
            ->willReturnCallback(function () use ($realdb, $winner, $failure, $concurrentinsert) {
                if ($concurrentinsert) {
                    $winner->id = $realdb->insert_record(course_registry::TABLE, clone $winner);
                }
                throw $failure;
            });

        $caught = null;
        try {
            $DB = $database;
            course_registry::remember($courseid);
        } catch (\dml_write_exception $e) {
            $caught = $e;
        } finally {
            $DB = $realdb;
        }

        if ($concurrentinsert) {
            $this->assertNull($caught, 'A concurrent registration must make the write failure harmless.');
            $this->assertTrue(course_registry::is_known($courseid));
            $this->assertSame(1, $DB->count_records(course_registry::TABLE, ['courseid' => $courseid]));
            $this->assertEquals($winner, $DB->get_record(course_registry::TABLE, ['courseid' => $courseid], '*', MUST_EXIST));
        } else {
            $this->assertSame($failure, $caught, 'An unrelated write failure must escape unchanged.');
            $this->assertFalse(course_registry::is_known($courseid));
            $this->assertSame(0, $DB->count_records(course_registry::TABLE, ['courseid' => $courseid]));
        }
    }

    /**
     * Whether an insertion failure has a concurrent registration behind it.
     *
     * @return array Concurrent insertion flag by case name.
     */
    public static function write_failure_provider(): array {
        return [
            'concurrent unique insertion' => [true],
            'unrelated write failure'     => [false],
        ];
    }
}
