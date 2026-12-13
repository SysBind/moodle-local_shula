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
 * Tests for the webhook tasks: what they send, and what they drop.
 *
 * Every task here records its payloads instead of sending them (see
 * fixtures/recording_tasks.php), so a test asserts exactly what would have
 * reached Shula, or that nothing would have.
 *
 * @package    local_shula
 * @category   test
 * @copyright  2026 Michael Levinov <michael@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula;

use advanced_testcase;
use local_shula\service\course_guard;
use local_shula\service\course_registry;
use local_shula\service\payload_builder;
use local_shula\tests\fixtures\recording_bulk_sync;
use local_shula\tests\fixtures\recording_send_section_webhook;
use local_shula\tests\fixtures\recording_send_webhook;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/fixtures/recording_tasks.php');

/**
 * Class webhook_tasks_test
 *
 * @group local_shula
 * @covers \local_shula\task\send_webhook
 * @covers \local_shula\task\send_section_webhook
 * @covers \local_shula\task\bulk_sync
 * @covers \local_shula\service\course_guard
 */
final class webhook_tasks_test extends advanced_testcase {
    /** @var string The institution id the tasks put in every payload. */
    private const INSTITUTION = 'inst-test';

    /** @var string What a task traces when it drops work for a course that is gone. */
    private const DROPPED = '/Shula: course \d+ is gone or being deleted\. Dropping the task\./';

    /** @var int The frozen time, which every payload of a task run directly reports as occurred_at. */
    private const NOW = 1793664000;

    /** @var int The id a section deletion reports; the row is gone by then. */
    private const DELETED_SECTIONID = 777;

    /**
     * Configures the institution id.
     *
     * Every task returns before it reads the course when the id is missing, so
     * without it a drop test would pass for the wrong reason.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        set_config('shula_institution_id', self::INSTITUTION, 'local_shula');
        // A task run directly has no queue row, so occurred_at is the clock's time.
        $this->mock_clock_with_frozen(self::NOW);
    }

    /**
     * Each task shows its own name in Moodle's task lists, from the plugin's
     * strings, rather than the label core builds from the class name.
     *
     * @return void
     */
    public function test_each_task_names_itself(): void {
        $tasks = [
            \local_shula\task\send_webhook::class => 'task_send_webhook',
            \local_shula\task\send_section_webhook::class => 'task_send_section_webhook',
            \local_shula\task\bulk_sync::class => 'task_bulk_sync',
        ];
        foreach ($tasks as $class => $stringid) {
            $this->assertTrue(get_string_manager()->string_exists($stringid, 'local_shula'), $stringid);
            $this->assertSame(get_string($stringid, 'local_shula'), (new $class())->get_name(), $class);
        }
    }

    /**
     * Without an institution id, no task sends or remembers a course.
     *
     * @dataProvider task_kind_provider
     * @param string $kind Which task carries the payload.
     * @return void
     */
    public function test_a_missing_institution_id_stops_delivery(string $kind): void {
        [$course] = $this->live_course_with_page();
        $task = $this->task_for($kind, $course);
        unset_config('shula_institution_id', 'local_shula');

        $trace = $this->run_task($task);

        $this->assertSame([], $task->sent);
        $this->assertFalse(course_registry::is_known((int)$course->id));
        if ($kind === 'send_section_webhook') {
            $this->assertSame("Shula: Plugin not configured. Aborting section webhook task.\n", $trace);
        } else {
            $this->assertSame('', $trace);
        }
    }

    /**
     * An event for a course that is gone is dropped, not retried.
     *
     * The task read the course with MUST_EXIST, so it threw on every attempt
     * until Moodle stopped retrying it, about 34 hours later. A course id is
     * never reused, so there is nothing left to report.
     *
     * @dataProvider course_event_provider
     * @param string $eventtype The event the task carries.
     * @return void
     */
    public function test_send_webhook_drops_a_missing_course(string $eventtype): void {
        $task = new recording_send_webhook();
        $task->set_custom_data([
            'event_type' => $eventtype,
            'courseid'   => $this->missing_courseid(),
            'cmid'       => 12345,
            'modname'    => 'page',
        ]);

        $trace = $this->run_task($task);

        $this->assertSame([], $task->sent);
        $this->assertMatchesRegularExpression(self::DROPPED, $trace);
    }

    /**
     * The events send_webhook reads the course for.
     *
     * @return array Event type by case name.
     */
    public static function course_event_provider(): array {
        return [
            'course sync'  => ['course_sync'],
            'file created' => ['file_created'],
            'file updated' => ['file_updated'],
            'file deleted' => ['file_deleted'],
        ];
    }

    /**
     * A module event carrying a course snapshot is dropped too.
     *
     * The snapshot spares the first read of the course, but the module branch
     * reads it again for modinfo, and that read used MUST_EXIST as well.
     *
     * @return void
     */
    public function test_send_webhook_drops_a_module_event_for_a_missing_course_despite_a_snapshot(): void {
        $courseid = $this->missing_courseid();
        $task = new recording_send_webhook();
        $task->set_custom_data([
            'event_type'  => 'file_updated',
            'courseid'    => $courseid,
            'cmid'        => 12345,
            'modname'     => 'page',
            'course_item' => ['moodle_course_id' => $courseid, 'fullname' => 'Deleted course'],
        ]);

        $trace = $this->run_task($task);

        $this->assertSame([], $task->sent);
        $this->assertMatchesRegularExpression(self::DROPPED, $trace);
    }

    /**
     * A deletion notice still goes out for a course that is gone.
     *
     * It carries a snapshot taken while the course still existed, so it is the
     * one message about a missing course that must not be dropped.
     *
     * @return void
     */
    public function test_send_webhook_still_sends_a_deletion_notice_for_a_missing_course(): void {
        $courseid = $this->missing_courseid();
        $snapshot = ['moodle_course_id' => $courseid, 'fullname' => 'Deleted course'];

        $task = new recording_send_webhook();
        $task->set_custom_data([
            'event_type'  => 'lti_tool_deleted',
            'courseid'    => $courseid,
            'cmid'        => null,
            'modname'     => 'course',
            'course_item' => $snapshot,
        ]);

        $this->run_task($task);

        $this->assertSame([[
            'event_type'     => 'lti_tool_deleted',
            'institution_id' => self::INSTITUTION,
            'course'         => $snapshot,
            'occurred_at'    => self::NOW,
        ]], $task->sent);
    }

    /**
     * A course sync for a live course is sent once, exactly as before.
     *
     * @return void
     */
    public function test_send_webhook_sends_a_course_sync_for_a_live_course(): void {
        [$course] = $this->live_course_with_page();

        $task = new recording_send_webhook();
        $task->set_custom_data([
            'event_type' => 'course_sync',
            'courseid'   => $course->id,
            'cmid'       => null,
            'modname'    => null,
        ]);
        $this->run_task($task);

        $this->assertSame([[
            'event_type'     => 'course_sync',
            'institution_id' => self::INSTITUTION,
            'course'         => payload_builder::build_course_item($course),
            'occurred_at'    => self::NOW,
        ]], $task->sent);
    }

    /**
     * A module event for a live course is sent once, exactly as before.
     *
     * @dataProvider module_event_provider
     * @param string $eventtype The module event the task carries.
     * @return void
     */
    public function test_send_webhook_sends_a_module_event_for_a_live_course(string $eventtype): void {
        [$course, $cmid] = $this->live_course_with_page();

        $task = new recording_send_webhook();
        $task->set_custom_data([
            'event_type' => $eventtype,
            'courseid'   => $course->id,
            'cmid'       => $cmid,
            'modname'    => 'page',
        ]);
        $this->run_task($task);

        $modinfo = get_fast_modinfo($course);
        $cm = $modinfo->get_cm($cmid);
        $this->assertSame([[
            'event_type'     => $eventtype,
            'institution_id' => self::INSTITUTION,
            'course'         => payload_builder::build_course_item($course),
            'section'        => payload_builder::build_section_item(
                $modinfo->get_section_info($cm->sectionnum),
                $modinfo,
                false
            ),
            'module'         => payload_builder::build_module_item($cm),
            'occurred_at'    => self::NOW,
        ]], $task->sent);
    }

    /**
     * A queued creation or update cannot send a module that has since been deleted.
     *
     * @dataProvider module_event_provider
     * @param string $eventtype The module event the task carries.
     * @return void
     */
    public function test_send_webhook_drops_an_event_for_a_deleted_module(string $eventtype): void {
        global $DB;
        [$course, $cmid] = $this->live_course_with_page();
        $task = new recording_send_webhook();
        $task->set_custom_data([
            'event_type' => $eventtype,
            'courseid'   => $course->id,
            'cmid'       => $cmid,
            'modname'    => 'page',
        ]);
        course_delete_module($cmid);
        $this->assertFalse($DB->record_exists('course_modules', ['id' => $cmid]));

        $trace = $this->run_task($task);

        $this->assertSame([], $task->sent);
        $this->assertStringContainsString("Shula: cmid {$cmid} not found in modinfo, skipping.", $trace);
        $this->assertFalse(course_registry::is_known((int)$course->id));
    }

    /**
     * The module events that require a live module.
     *
     * @return array Event type by case name.
     */
    public static function module_event_provider(): array {
        return [
            'created' => ['file_created'],
            'updated' => ['file_updated'],
        ];
    }

    /**
     * A file deletion for a live course is sent once, exactly as before.
     *
     * @return void
     */
    public function test_send_webhook_sends_a_file_deletion_for_a_live_course(): void {
        [$course, $cmid] = $this->live_course_with_page();

        $task = new recording_send_webhook();
        $task->set_custom_data([
            'event_type' => 'file_deleted',
            'courseid'   => $course->id,
            'cmid'       => $cmid,
            'modname'    => 'page',
        ]);
        $this->run_task($task);

        $this->assertSame([[
            'event_type'     => 'file_deleted',
            'institution_id' => self::INSTITUTION,
            'course'         => payload_builder::build_course_item($course),
            'cmid'           => $cmid,
            'modname'        => 'page',
            'occurred_at'    => self::NOW,
        ]], $task->sent);
    }

    /**
     * A section event for a course that is gone is dropped, not retried.
     *
     * @dataProvider section_action_provider
     * @param string $action The section action the task carries.
     * @return void
     */
    public function test_send_section_webhook_drops_a_missing_course(string $action): void {
        $task = new recording_send_section_webhook();
        $task->set_custom_data([
            'courseid'  => $this->missing_courseid(),
            'sectionid' => 12345,
            'action'    => $action,
        ]);

        $trace = $this->run_task($task);

        $this->assertSame([], $task->sent);
        $this->assertMatchesRegularExpression(self::DROPPED, $trace);
    }

    /**
     * The actions send_section_webhook handles.
     *
     * @return array Action by case name.
     */
    public static function section_action_provider(): array {
        return [
            'created' => ['section_created'],
            'updated' => ['section_updated'],
            'deleted' => ['section_deleted'],
        ];
    }

    /**
     * A section creation or update for a live course is sent once.
     *
     * @dataProvider section_write_action_provider
     * @param string $action The section action the task carries.
     * @return void
     */
    public function test_send_section_webhook_sends_an_event_for_a_live_course(string $action): void {
        global $DB;
        [$course] = $this->live_course_with_page();
        $section = $DB->get_record('course_sections', ['course' => $course->id, 'section' => 1], '*', MUST_EXIST);

        $task = new recording_send_section_webhook();
        $task->set_custom_data([
            'courseid'  => $course->id,
            'sectionid' => $section->id,
            'action'    => $action,
        ]);
        $this->run_task($task);

        $modinfo = get_fast_modinfo($course);
        $this->assertSame([[
            'event_type'     => $action,
            'institution_id' => self::INSTITUTION,
            'course'         => payload_builder::build_course_item($course),
            'section'        => payload_builder::build_section_item($modinfo->get_section_info(1), $modinfo, true),
            'occurred_at'    => self::NOW,
        ]], $task->sent);
    }

    /**
     * A queued creation or update cannot send a section that has since been deleted.
     *
     * @dataProvider section_write_action_provider
     * @param string $action The section action the task carries.
     * @return void
     */
    public function test_send_section_webhook_drops_an_event_for_a_deleted_section(string $action): void {
        global $DB;
        [$course] = $this->live_course_with_page();
        $section = $DB->get_record('course_sections', ['course' => $course->id, 'section' => 1], '*', MUST_EXIST);
        $task = new recording_send_section_webhook();
        $task->set_custom_data([
            'courseid'  => $course->id,
            'sectionid' => $section->id,
            'action'    => $action,
        ]);
        $this->assertTrue(course_delete_section($course, $section, true));
        $this->assertFalse($DB->record_exists('course_sections', ['id' => $section->id]));

        $trace = $this->run_task($task);

        $this->assertSame([], $task->sent);
        $this->assertStringContainsString('Shula: Section not found in DB, skipping.', $trace);
        $this->assertFalse(course_registry::is_known((int)$course->id));
    }

    /**
     * The section actions that require a live section.
     *
     * @return array Action by case name.
     */
    public static function section_write_action_provider(): array {
        return [
            'created' => ['section_created'],
            'updated' => ['section_updated'],
        ];
    }

    /**
     * A section deletion for a live course is sent once, exactly as before.
     *
     * @return void
     */
    public function test_send_section_webhook_sends_a_deletion_for_a_live_course(): void {
        [$course] = $this->live_course_with_page();

        $task = $this->section_deletion_task($course);
        $this->run_task($task);

        $this->assertSame([[
            'event_type'     => 'section_deleted',
            'institution_id' => self::INSTITUTION,
            'course'         => payload_builder::build_course_item($course),
            'section_id'     => self::DELETED_SECTIONID,
            'occurred_at'    => self::NOW,
        ]], $task->sent);
    }

    /**
     * A section deletion Shula refuses with a 4xx is dropped, not retried.
     *
     * The deletion was sent outside the task's try, so its 4xx escaped and
     * Moodle retried a payload Shula would never accept.
     *
     * @return void
     */
    public function test_send_section_webhook_drops_a_refused_deletion(): void {
        [$course] = $this->live_course_with_page();

        $task = $this->section_deletion_task($course);
        $task->refusal = new \moodle_exception('webhook_failed', 'local_shula', '', 404);
        $trace = $this->run_task($task);

        $this->assertCount(1, $task->sent);
        $this->assertStringContainsString('Bad request payload (HTTP 404). Dropping task', $trace);
        $this->assertFalse(course_registry::is_known((int)$course->id));
    }

    /**
     * A section deletion that fails retryably is still re-thrown for Moodle to retry.
     *
     * @dataProvider retryable_refusal_provider
     * @param string     $errorcode The client's error code.
     * @param string|int $a         What the client puts in the exception's $a.
     * @return void
     */
    public function test_send_section_webhook_rethrows_a_retryable_deletion_failure(string $errorcode, $a): void {
        [$course] = $this->live_course_with_page();

        $task = $this->section_deletion_task($course);
        $task->refusal = new \moodle_exception($errorcode, 'local_shula', '', $a);

        try {
            $this->run_task($task);
            $this->fail('Expected the failure to be re-thrown.');
        } catch (\moodle_exception $e) {
            $this->assertSame($task->refusal, $e);
        }

        $this->assertCount(1, $task->sent);
        $this->assertFalse(course_registry::is_known((int)$course->id));
    }

    /**
     * Failures client::send() raises that the tasks must re-throw.
     *
     * @return array Error code and $a by case name.
     */
    public static function retryable_refusal_provider(): array {
        return [
            'server error boundary'              => ['webhook_failed', 500],
            'server error'                       => ['webhook_failed', 503],
            'non-numeric status'                 => ['webhook_failed', '404 not found'],
            'no response'                        => ['webhook_transport_failed', 'Connection reset by peer'],
            'different error with client status' => ['webhook_transport_failed', 404],
        ];
    }

    /**
     * A bulk sync for a course that is gone is dropped, not retried.
     *
     * A retried bulk sync is also what revives a deleted course in Shula: any
     * bulk sync cancels the deletion grace there.
     *
     * @return void
     */
    public function test_bulk_sync_drops_a_missing_course(): void {
        $task = new recording_bulk_sync();
        $task->set_custom_data(['courseid' => $this->missing_courseid()]);

        $trace = $this->run_task($task);

        $this->assertSame([], $task->sent);
        $this->assertMatchesRegularExpression(self::DROPPED, $trace);
    }

    /**
     * A bulk sync for a live course sends every section, five per chunk.
     *
     * Every request also names all of the course's sections and shares one sync
     * id. Shula retires a section only when that list leaves it out, so a
     * request that carried its own five sections alone would retire the rest
     * of the course.
     *
     * @return void
     */
    public function test_bulk_sync_sends_a_live_course_in_chunks(): void {
        [$course] = $this->live_course_with_page(6);

        $task = new recording_bulk_sync();
        $task->set_custom_data(['courseid' => $course->id]);
        $this->run_task($task);

        $modinfo = get_fast_modinfo($course);
        $sections = [];
        $allsectionids = [];
        foreach ($modinfo->get_section_info_all() as $sectioninfo) {
            $sections[] = payload_builder::build_section_item($sectioninfo, $modinfo, true);
            $allsectionids[] = (int)$sectioninfo->id;
        }
        $chunks = array_chunk($sections, 5);
        $this->assertCount(2, $chunks, 'Seven sections must span two chunks.');
        $this->assertCount(7, $allsectionids);

        $this->assertCount(2, $task->sent);
        $syncid = $task->sent[0]['sync_id'];
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/', $syncid);

        $expected = [];
        foreach ($chunks as $index => $chunk) {
            $expected[] = [
                'event_type'      => 'bulk_sync',
                'institution_id'  => self::INSTITUTION,
                'course'          => payload_builder::build_course_item($course),
                'sections'        => $chunk,
                'chunk_index'     => $index + 1,
                'total_chunks'    => 2,
                'sync_id'         => $syncid,
                'all_section_ids' => $allsectionids,
                'occurred_at'     => self::NOW,
            ];
        }
        $this->assertSame($expected, $task->sent);
    }

    /**
     * The section list a bulk sync sends is the course's, not the request's.
     *
     * Each request's own sections are a subset of the list, the requests
     * together carry each listed section exactly once, and a section deleted
     * in Moodle is in neither.
     *
     * @return void
     */
    public function test_bulk_sync_lists_every_section_in_every_request(): void {
        global $DB;

        [$course] = $this->live_course_with_page(11);
        $deleted = $DB->get_record('course_sections', ['course' => $course->id, 'section' => 4], '*', MUST_EXIST);
        course_delete_section($course, $deleted, true);

        $task = new recording_bulk_sync();
        $task->set_custom_data(['courseid' => $course->id]);
        $this->run_task($task);

        $live = array_map('intval', $DB->get_fieldset_select('course_sections', 'id', 'course = ?', [$course->id]));
        sort($live);
        $this->assertCount(11, $live);
        $this->assertNotContains((int)$deleted->id, $live);

        $this->assertCount(3, $task->sent);
        $carried = [];
        foreach ($task->sent as $payload) {
            $listed = $payload['all_section_ids'];
            sort($listed);
            $this->assertSame($live, $listed);
            $this->assertSame($task->sent[0]['sync_id'], $payload['sync_id']);
            foreach ($payload['sections'] as $section) {
                $this->assertContains($section['moodle_section_id'], $payload['all_section_ids']);
                $carried[] = (int)$section['moodle_section_id'];
            }
        }
        sort($carried);
        $this->assertSame($live, $carried);
    }

    /**
     * Two bulk syncs of one course do not share a sync id.
     *
     * @return void
     */
    public function test_each_bulk_sync_has_its_own_sync_id(): void {
        [$course] = $this->live_course_with_page();

        $first = new recording_bulk_sync();
        $first->set_custom_data(['courseid' => $course->id]);
        $this->run_task($first);
        $second = new recording_bulk_sync();
        $second->set_custom_data(['courseid' => $course->id]);
        $this->run_task($second);

        $this->assertNotSame($first->sent[0]['sync_id'], $second->sent[0]['sync_id']);
    }

    /**
     * A payload Shula accepts remembers its course.
     *
     * The remembered course is what a later deletion notice is sent for.
     *
     * @dataProvider task_kind_provider
     * @param string $kind Which task delivers the payload.
     * @return void
     */
    public function test_a_delivered_payload_remembers_the_course(string $kind): void {
        [$course] = $this->live_course_with_page();

        $this->run_task($this->task_for($kind, $course));

        $this->assertTrue(course_registry::is_known((int)$course->id));
    }

    /**
     * A payload the plugin is not configured to send remembers nothing.
     *
     * client::send() returns false without contacting Shula when the webhook
     * endpoint or secret is missing, so Shula holds no data for the course.
     *
     * @dataProvider task_kind_provider
     * @param string $kind Which task builds the payload.
     * @return void
     */
    public function test_an_unsent_payload_does_not_remember_the_course(string $kind): void {
        [$course] = $this->live_course_with_page();
        $task = $this->task_for($kind, $course);
        $task->accepted = false;

        $this->run_task($task);

        $this->assertCount(1, $task->sent);
        $this->assertFalse(course_registry::is_known((int)$course->id));
    }

    /**
     * A payload Shula refuses remembers nothing.
     *
     * A refused first bulk chunk also stops all remaining chunks.
     *
     * @dataProvider client_refusal_provider
     * @param string     $kind   Which task delivers the payload.
     * @param string|int $status The HTTP status Shula returns.
     * @return void
     */
    public function test_a_refused_payload_does_not_remember_the_course(string $kind, $status): void {
        [$course] = $this->live_course_with_page($kind === 'bulk_sync' ? 6 : 2);
        $task = $this->task_for($kind, $course);
        $task->refusal = new \moodle_exception('webhook_failed', 'local_shula', '', $status);

        $trace = $this->run_task($task);

        $this->assertCount(1, $task->sent);
        $this->assertFalse(course_registry::is_known((int)$course->id));
        $eventtype = match ($kind) {
            'send_webhook' => 'course_sync',
            'send_section_webhook' => 'section_updated',
            'bulk_sync' => 'bulk_sync',
        };
        $expected = "Shula: '{$eventtype}' refused: Bad request payload (HTTP {$status})";
        if ($kind === 'bulk_sync') {
            $this->assertSame(1, $task->sent[0]['chunk_index']);
            $this->assertSame(2, $task->sent[0]['total_chunks']);
            $this->assertStringNotContainsString('Bulk sync completed', $trace);
        }
        $this->assertStringContainsString($expected . '. Dropping task to prevent queue stall.', $trace);
    }

    /**
     * Numeric 4xx responses are permanent failures for every task.
     *
     * @return array Task kind and HTTP status by case name.
     */
    public static function client_refusal_provider(): array {
        $cases = [];
        foreach (self::task_kind_provider() as $name => [$kind]) {
            foreach ([400, '404', 499] as $status) {
                $cases[$name . ' HTTP ' . $status] = [$kind, $status];
            }
        }
        return $cases;
    }

    /**
     * Failures outside the permanent 4xx case escape unchanged for Moodle to retry.
     *
     * @dataProvider task_retryable_refusal_provider
     * @param string     $kind      Which task delivers the payload.
     * @param string     $errorcode The client's error code.
     * @param string|int $a         What the client puts in the exception's $a.
     * @return void
     */
    public function test_a_retryable_failure_is_rethrown(string $kind, string $errorcode, $a): void {
        [$course] = $this->live_course_with_page($kind === 'bulk_sync' ? 6 : 2);
        $task = $this->task_for($kind, $course);
        $task->refusal = new \moodle_exception($errorcode, 'local_shula', '', $a);

        try {
            $this->run_task($task);
            $this->fail('Expected the failure to be re-thrown.');
        } catch (\moodle_exception $e) {
            $this->assertSame($task->refusal, $e);
        }

        $this->assertCount(1, $task->sent);
        $this->assertFalse(course_registry::is_known((int)$course->id));
        if ($kind === 'bulk_sync') {
            $this->assertSame(1, $task->sent[0]['chunk_index']);
            $this->assertSame(2, $task->sent[0]['total_chunks']);
        }
    }

    /**
     * Every delivery task must preserve every retryable refusal.
     *
     * @return array Task kind, error code and $a by case name.
     */
    public static function task_retryable_refusal_provider(): array {
        $cases = [];
        foreach (self::task_kind_provider() as $name => [$kind]) {
            foreach (self::retryable_refusal_provider() as $failure => [$errorcode, $a]) {
                $cases[$name . ': ' . $failure] = [$kind, $errorcode, $a];
            }
        }
        return $cases;
    }

    /**
     * The tasks that deliver payloads for a course.
     *
     * @return array Task kind by case name.
     */
    public static function task_kind_provider(): array {
        return [
            'course event'  => ['send_webhook'],
            'section event' => ['send_section_webhook'],
            'bulk sync'     => ['bulk_sync'],
        ];
    }

    /**
     * Delivering a deletion notice does not remember the course.
     *
     * The notice goes out as the course is deleted, and its row is forgotten
     * with the course. Remembering it on delivery would bring the row back for
     * a course that no longer exists.
     *
     * @return void
     */
    public function test_a_delivered_deletion_notice_does_not_remember_the_course(): void {
        [$course] = $this->live_course_with_page();
        $task = new recording_send_webhook();
        $task->set_custom_data([
            'event_type'  => 'lti_tool_deleted',
            'courseid'    => $course->id,
            'cmid'        => null,
            'modname'     => 'course',
            'course_item' => payload_builder::build_course_item($course),
        ]);

        $this->run_task($task);

        $this->assertCount(1, $task->sent);
        $this->assertFalse(course_registry::is_known((int)$course->id));
    }

    /**
     * The deletion flag reads correctly on every course-record shape.
     *
     * A 4.5 record has no deletioninprogress property. A 5.x record carries it
     * as the string the database returns, and the column may be NULL. This is
     * the only way the 5.x branch runs on 4.5, which has no such column.
     *
     * @dataProvider deletion_flag_provider
     * @param array $fields   The course record's fields.
     * @param bool  $expected Whether the course reads as marked for deletion.
     * @return void
     */
    public function test_course_guard_reads_the_deletion_flag(array $fields, bool $expected): void {
        $this->assertSame($expected, course_guard::is_being_deleted((object)$fields));
    }

    /**
     * Course-record shapes across Moodle versions.
     *
     * @return array Record fields and expected verdict by case name.
     */
    public static function deletion_flag_provider(): array {
        return [
            'moodle 4.5, no column'  => [['id' => '5'], false],
            'moodle 5.x, marked'     => [['id' => '5', 'deletioninprogress' => '1'], true],
            'moodle 5.x, not marked' => [['id' => '5', 'deletioninprogress' => '0'], false],
            'moodle 5.x, null'       => [['id' => '5', 'deletioninprogress' => null], false],
        ];
    }

    /**
     * live_course() returns a live course's full record, and null for a missing one.
     *
     * @return void
     */
    public function test_course_guard_returns_only_a_live_course(): void {
        global $DB;
        [$course] = $this->live_course_with_page();

        $this->assertEquals(
            $DB->get_record('course', ['id' => $course->id]),
            course_guard::live_course((int)$course->id)
        );
        $this->assertNull(course_guard::live_course($this->missing_courseid()));
    }

    /**
     * Creates a course with a page in section 1.
     *
     * @param int $numsections How many sections beyond section 0.
     * @return array The course record as the tasks read it, and the page's cmid.
     */
    private function live_course_with_page(int $numsections = 2): array {
        global $DB;

        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['numsections' => $numsections]);
        $page = $generator->create_module('page', ['course' => $course->id, 'section' => 1]);

        // Re-read: adding the module moved the course's cache revision.
        return [$DB->get_record('course', ['id' => $course->id], '*', MUST_EXIST), (int)$page->cmid];
    }

    /**
     * Without a webhook secret, each real task delegates through send_payload()
     * to client::send(), aborts cleanly without network I/O, and remembers nothing.
     *
     * @dataProvider task_kind_provider
     * @param string $kind Which real task carries the payload.
     * @return void
     */
    public function test_real_task_send_payload_aborts_without_webhook_secret(string $kind): void {
        [$course] = $this->live_course_with_page();
        unset_config('shula_webhook_secret', 'local_shula');
        $task = $this->real_task_for($kind, $course);

        $trace = $this->run_task($task);

        $this->assertStringContainsString('Shula Webhook: Configuration missing. Aborting sync.', $trace);
        $this->assertFalse(course_registry::is_known((int)$course->id));
    }

    /**
     * Builds one real task of a kind, carrying a payload for a live course.
     *
     * @param string    $kind   send_webhook, send_section_webhook or bulk_sync.
     * @param \stdClass $course The course record.
     * @return \core\task\adhoc_task The real task instance.
     */
    private function real_task_for(string $kind, \stdClass $course): \core\task\adhoc_task {
        global $DB;

        switch ($kind) {
            case 'send_webhook':
                $task = new \local_shula\task\send_webhook();
                $task->set_custom_data([
                    'event_type' => 'course_sync',
                    'courseid'   => $course->id,
                    'cmid'       => null,
                    'modname'    => null,
                ]);
                return $task;
            case 'send_section_webhook':
                $task = new \local_shula\task\send_section_webhook();
                $task->set_custom_data([
                    'courseid'  => $course->id,
                    'sectionid' => $DB->get_field(
                        'course_sections',
                        'id',
                        ['course' => $course->id, 'section' => 1],
                        MUST_EXIST
                    ),
                    'action'    => 'section_updated',
                ]);
                return $task;
            case 'bulk_sync':
                $task = new \local_shula\task\bulk_sync();
                $task->set_custom_data(['courseid' => $course->id]);
                return $task;
        }
        throw new \coding_exception('Unknown task kind: ' . $kind);
    }

    /**
     * Builds one recording task of a kind, carrying a payload for a live course.
     *
     * @param string    $kind   send_webhook, send_section_webhook or bulk_sync.
     * @param \stdClass $course The course record.
     * @return recording_send_webhook|recording_send_section_webhook|recording_bulk_sync The task.
     */
    private function task_for(string $kind, \stdClass $course) {
        global $DB;

        switch ($kind) {
            case 'send_webhook':
                $task = new recording_send_webhook();
                $task->set_custom_data([
                    'event_type' => 'course_sync',
                    'courseid'   => $course->id,
                    'cmid'       => null,
                    'modname'    => null,
                ]);
                return $task;
            case 'send_section_webhook':
                $task = new recording_send_section_webhook();
                $task->set_custom_data([
                    'courseid'  => $course->id,
                    'sectionid' => $DB->get_field(
                        'course_sections',
                        'id',
                        ['course' => $course->id, 'section' => 1],
                        MUST_EXIST
                    ),
                    'action'    => 'section_updated',
                ]);
                return $task;
            case 'bulk_sync':
                $task = new recording_bulk_sync();
                $task->set_custom_data(['courseid' => $course->id]);
                return $task;
        }
        throw new \coding_exception('Unknown task kind: ' . $kind);
    }

    /**
     * Builds a section deletion task for a course.
     *
     * @param \stdClass $course The course record.
     * @return recording_send_section_webhook The task.
     */
    private function section_deletion_task(\stdClass $course): recording_send_section_webhook {
        $task = new recording_send_section_webhook();
        $task->set_custom_data([
            'courseid'  => $course->id,
            'sectionid' => self::DELETED_SECTIONID,
            'action'    => 'section_deleted',
        ]);
        return $task;
    }

    /**
     * Returns a course id no course has.
     *
     * @return int The id.
     */
    private function missing_courseid(): int {
        global $DB;
        return (int)$DB->get_field_sql('SELECT MAX(id) FROM {course}') + 1000;
    }

    /**
     * Runs a task with its cron trace captured, and returns that trace.
     *
     * The tasks trace through mtrace(), and this suite is strict about output.
     * The trace is also what tells a deliberate drop from an early exit.
     *
     * @param \core\task\adhoc_task $task The task to run.
     * @return string The captured trace.
     */
    private function run_task(\core\task\adhoc_task $task): string {
        ob_start();
        try {
            $task->execute();
        } finally {
            $trace = ob_get_clean();
        }
        return $trace;
    }
}
