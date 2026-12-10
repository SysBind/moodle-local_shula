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
 * Tests for what a new activity queues, an External tool above all.
 *
 * The first Shula tool in a course makes it a Shula course, and the whole
 * course is sent. A teacher may then add a Shula tool to every section; each
 * of those is one activity like any other.
 *
 * @package    local_shula
 * @category   test
 * @copyright  2026 Michael Levinov <michael@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula;

use advanced_testcase;
use local_shula\service\course_registry;
use local_shula\tests\fixtures\builds_layout_course;
use local_shula\tests\fixtures\recording_send_webhook;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/fixtures/builds_layout_course.php');
require_once(__DIR__ . '/fixtures/recording_tasks.php');

/**
 * Class later_link_test
 *
 * @group local_shula
 * @covers \local_shula\observer
 */
final class later_link_test extends advanced_testcase {
    use builds_layout_course;

    /** @var string The task class a whole-course sync is queued as. */
    private const BULK_SYNC = '\\local_shula\\task\\bulk_sync';

    /** @var string The task class one activity is sent as. */
    private const SEND_WEBHOOK = '\\local_shula\\task\\send_webhook';

    /**
     * Configures the plugin.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        // Moodle defers non-internal event observers until the surrounding
        // database transaction commits, and PHPUnit wraps each test in one,
        // so without this the observer under test never runs.
        $this->preventResetByRollback();
        $this->setAdminUser();
        $this->configure_plugin();
    }

    /**
     * A Shula tool added to a course that already has one, and that Shula
     * knows, is sent as one activity, with what a launch names it by.
     *
     * @return void
     */
    public function test_a_later_shula_tool_is_sent_as_one_activity(): void {
        global $DB;

        $course = $this->getDataGenerator()->create_course(['numsections' => 4]);
        $this->create_shula_tool((int)$course->id, 1);
        course_registry::remember((int)$course->id);
        $this->clear_tasks();

        $tool = $this->create_shula_tool((int)$course->id, 3);

        $this->assertSame([], $this->queued(self::BULK_SYNC));
        $queued = $this->queued(self::SEND_WEBHOOK);
        $this->assertCount(1, $queued);
        $this->assertSame('file_created', $queued[0]['event_type']);
        $this->assertEquals($tool->cmid, $queued[0]['cmid']);
        $this->assertEquals($course->id, $queued[0]['courseid']);
        $this->assertSame('lti', $queued[0]['modname']);
        $this->assertSame(1, $this->count_plugin_tasks());

        $task = new recording_send_webhook();
        $task->set_custom_data($queued[0]);
        ob_start();
        try {
            $task->execute();
        } finally {
            ob_end_clean();
        }
        // An External tool has no teacher file areas, and the builder says so.
        $this->resetDebugging();

        $this->assertCount(1, $task->sent);
        $this->assertSame('file_created', $task->sent[0]['event_type']);
        $this->assertSame('lti', $task->sent[0]['module']['modname']);
        $this->assertSame((int)$tool->id, $task->sent[0]['module']['instance_id']);
        $this->assertSame((int)$DB->get_field('course_modules', 'instance', ['id' => $tool->cmid]), (int)$tool->id);
        $this->assertSame(3, $task->sent[0]['section']['section_number']);
    }

    /**
     * The first Shula tool in a course still sends the whole course.
     *
     * @return void
     */
    public function test_the_first_shula_tool_sends_the_whole_course(): void {
        $course = $this->getDataGenerator()->create_course(['numsections' => 4]);
        $this->clear_tasks();

        $this->create_shula_tool((int)$course->id, 1);

        $this->assertSame([['courseid' => (int)$course->id]], $this->normalised($this->queued(self::BULK_SYNC)));
        $this->assertSame([], $this->queued(self::SEND_WEBHOOK));
        $this->assertSame(1, $this->count_plugin_tasks());
    }

    /**
     * A new activity queues exactly what its kind and its course call for.
     *
     * @dataProvider new_activity_provider
     * @param bool   $hastool  Whether the course already has a Shula tool.
     * @param bool   $known    Whether Shula has accepted data for the course.
     * @param string $activity What is created: a page, a Shula tool or another vendor's tool.
     * @param string $expected What must be queued: nothing, the course, or the activity.
     * @return void
     */
    public function test_a_new_activity_queues_what_its_course_calls_for(
        bool $hastool,
        bool $known,
        string $activity,
        string $expected
    ): void {
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['numsections' => 4]);
        if ($hastool) {
            $this->create_shula_tool((int)$course->id, 1);
        }
        if ($known) {
            course_registry::remember((int)$course->id);
        }
        $this->clear_tasks();

        switch ($activity) {
            case 'page':
                $created = $generator->create_module('page', ['course' => $course->id, 'section' => 3]);
                $modname = 'page';
                break;
            case 'shula tool':
                $created = $this->create_shula_tool((int)$course->id, 3);
                $modname = 'lti';
                break;
            case 'vendor tool':
                $created = $generator->create_module('lti', [
                    'course'  => $course->id,
                    'section' => 3,
                    'toolurl' => 'https://vendor.example.org/launch',
                ]);
                $modname = 'lti';
                break;
            default:
                $this->fail('Unknown activity: ' . $activity);
        }

        $bulksyncs = $this->normalised($this->queued(self::BULK_SYNC));
        $webhooks = $this->normalised($this->queued(self::SEND_WEBHOOK));
        switch ($expected) {
            case 'nothing':
                $this->assertSame([], $bulksyncs);
                $this->assertSame([], $webhooks);
                $this->assertSame(0, $this->count_plugin_tasks());
                break;
            case 'course':
                $this->assertSame([['courseid' => (int)$course->id]], $bulksyncs);
                $this->assertSame([], $webhooks);
                $this->assertSame(1, $this->count_plugin_tasks());
                break;
            case 'activity':
                $this->assertSame([], $bulksyncs);
                $this->assertSame([[
                    'event_type' => 'file_created',
                    'cmid'       => (int)$created->cmid,
                    'courseid'   => (int)$course->id,
                    'modname'    => $modname,
                ]], $webhooks);
                $this->assertSame(1, $this->count_plugin_tasks());
                break;
            default:
                $this->fail('Unknown expectation: ' . $expected);
        }
    }

    /**
     * Each kind of new activity, in each kind of course.
     *
     * @return array Whether the course has a Shula tool, whether Shula knows
     *               it, what is created and what must be queued, by case name.
     */
    public static function new_activity_provider(): array {
        return [
            'a page in a course without Shula'               => [false, false, 'page', 'nothing'],
            'a page in a course without Shula that it knew'  => [false, true, 'page', 'nothing'],
            'a page in a Shula course'                       => [true, true, 'page', 'activity'],
            'a page in a Shula course Shula does not know'   => [true, false, 'page', 'activity'],
            'a vendor tool in a course without Shula'        => [false, false, 'vendor tool', 'nothing'],
            'a vendor tool in a course Shula knew'           => [false, true, 'vendor tool', 'nothing'],
            'a Shula tool in a Shula course it does not know' => [true, false, 'shula tool', 'course'],
            'a vendor tool in a Shula course it does not know' => [true, false, 'vendor tool', 'course'],
            'the first Shula tool of a course'               => [false, false, 'shula tool', 'course'],
            'the Shula tool that brings Shula back'          => [false, true, 'shula tool', 'course'],
            'a later Shula tool'                             => [true, true, 'shula tool', 'activity'],
            'a vendor tool in a Shula course Shula knows'    => [true, true, 'vendor tool', 'activity'],
        ];
    }

    /**
     * Returns the custom data of every queued task of one class, oldest first.
     *
     * @param string $classname The fully qualified task class name.
     * @return array[] The decoded custom data.
     */
    private function queued(string $classname): array {
        global $DB;

        $out = [];
        foreach ($DB->get_records('task_adhoc', ['classname' => $classname], 'id') as $row) {
            $out[] = json_decode($row->customdata, true);
        }
        return $out;
    }

    /**
     * Reads the ids in queued custom data as whole numbers, however they were stored.
     *
     * @param array[] $queued Custom data, as queued() returns it.
     * @return array[] The same, with cmid and courseid as integers.
     */
    private function normalised(array $queued): array {
        foreach ($queued as &$data) {
            foreach (['cmid', 'courseid'] as $key) {
                if (isset($data[$key])) {
                    $data[$key] = (int)$data[$key];
                }
            }
        }
        return $queued;
    }

    /**
     * Counts the queued tasks of every class of this plugin.
     *
     * @return int The number of queued tasks.
     */
    private function count_plugin_tasks(): int {
        global $DB;

        return $DB->count_records_select(
            'task_adhoc',
            $DB->sql_like('classname', ':cls'),
            ['cls' => '%local_shula%']
        );
    }

    /**
     * Empties the adhoc task queue, so a test sees only what its activity queues.
     *
     * @return void
     */
    private function clear_tasks(): void {
        global $DB;
        $DB->delete_records('task_adhoc');
    }
}
