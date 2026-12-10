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
 * Tests for the delivery behaviour the webhook tasks share.
 *
 * @package    local_shula
 * @category   test
 * @copyright  2026 Avi Levy <avi@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula;

use advanced_testcase;
use local_shula\service\course_registry;
use local_shula\service\webhook_failed_exception;
use local_shula\tests\fixtures\quick_lock_send_webhook;
use local_shula\tests\fixtures\recording_bulk_sync;
use local_shula\tests\fixtures\recording_send_section_webhook;
use local_shula\tests\fixtures\recording_send_webhook;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/fixtures/recording_tasks.php');

/**
 * Locking, coalescing, the event time, the response policy, and the
 * removal of an External tool activity, as the tasks run them.
 *
 * @group local_shula
 * @covers \local_shula\task\send_webhook
 * @covers \local_shula\task\send_section_webhook
 * @covers \local_shula\task\bulk_sync
 * @covers \local_shula\service\webhook_failed_exception
 */
final class delivery_test extends advanced_testcase {
    /** @var string The Shula tool host the tests configure. */
    private const HOST = 'shula-ai.com';

    /** @var int The frozen time a task run outside the queue reports. */
    private const NOW = 1793664000;

    /**
     * Configures the plugin.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        set_config('shula_institution_id', 'inst-test', 'local_shula');
        set_config('shula_lti_identifier', self::HOST, 'local_shula');
        $this->mock_clock_with_frozen(self::NOW);
    }

    /**
     * A task finding its course locked by another is deferred, sending
     * nothing and failing nothing: a copy of it runs a minute later.
     *
     * @return void
     */
    public function test_a_busy_course_lock_defers_the_task_without_sending(): void {
        global $CFG;
        // Postgres advisory locks are re-entrant within one session; row locks
        // are not, so this one process can hold the lock against itself.
        $CFG->lock_factory = '\\core\\lock\\db_record_lock_factory';
        $course = $this->getDataGenerator()->create_course();

        $held = \core\lock\lock_config::get_lock_factory('local_shula')->get_lock('course_' . $course->id, 0);
        $this->assertNotFalse($held);

        $task = new quick_lock_send_webhook();
        $task->set_custom_data(['event_type' => 'course_sync', 'courseid' => (int)$course->id,
            'cmid' => null, 'modname' => null]);
        try {
            $trace = $this->run_task($task);
        } finally {
            $held->release();
        }
        $this->assertSame([], $task->sent);
        $copy = $this->deferred_copy(quick_lock_send_webhook::class);
        $this->assertSame(self::NOW + 60, (int)$copy->nextruntime);
        $this->assertSame(11, (int)$copy->attemptsavailable);
        $this->assertSame($task->get_custom_data_as_string(), $copy->customdata);
        $this->assertStringContainsString("another task is sending course {$course->id}", $trace);

        // Released, the lock lets the task through, and the task frees it again.
        $task = new quick_lock_send_webhook();
        $task->set_custom_data(['event_type' => 'course_sync', 'courseid' => (int)$course->id,
            'cmid' => null, 'modname' => null]);
        $this->run_task($task);
        $this->assertCount(1, $task->sent);
        $this->deferred_copy(quick_lock_send_webhook::class);
        $again = \core\lock\lock_config::get_lock_factory('local_shula')->get_lock('course_' . $course->id, 0);
        $this->assertNotFalse($again);
        $again->release();
    }

    /**
     * A 408 or 429 defers the task, after the delay Shula asked for, capped
     * at an hour; without one, after the backoff's first minute.
     *
     * @dataProvider deferral_provider
     * @param int      $status     The HTTP status.
     * @param int|null $retryafter The Retry-After seconds Shula sent.
     * @param int      $expected   The delay before the deferred copy runs.
     * @return void
     */
    public function test_a_throttled_payload_is_deferred(int $status, ?int $retryafter, int $expected): void {
        $course = $this->getDataGenerator()->create_course();

        foreach ($this->tasks_for($course) as $task) {
            $task->refusal = new webhook_failed_exception($status, $retryafter);
            $trace = $this->run_task($task);

            $this->assertCount(1, $task->sent, get_class($task));
            $this->assertStringContainsString("deferred (HTTP {$status})", $trace);
            $copy = $this->deferred_copy(get_class($task));
            $this->assertSame(self::NOW + $expected, (int)$copy->nextruntime, get_class($task));
            $this->assertSame(11, (int)$copy->attemptsavailable, get_class($task));
        }
        $this->assertFalse(course_registry::is_known((int)$course->id));
    }

    /**
     * Throttling responses and the delay each one sets.
     *
     * @return array Status, Retry-After and expected delay by case name.
     */
    public static function deferral_provider(): array {
        return [
            '429 with a delay'       => [429, 120, 120],
            '429 without a delay'    => [429, null, 60],
            '408 with a long delay'  => [408, 86400, 3600],
            '429 with a zero delay'  => [429, 0, 1],
        ];
    }

    /**
     * Without a Retry-After, the wait doubles with each attempt the task has
     * spent.
     *
     * @return void
     */
    public function test_a_deferral_backs_off_with_the_attempts_spent(): void {
        $course = $this->getDataGenerator()->create_course();
        [$task] = $this->tasks_for($course);
        $task->set_attempts_available(5);
        $task->refusal = new webhook_failed_exception(429);

        $this->run_task($task);

        $copy = $this->deferred_copy(get_class($task));
        $this->assertSame(self::NOW + 60 * 2 ** 7, (int)$copy->nextruntime);
        $this->assertSame(4, (int)$copy->attemptsavailable);
        $this->assertSame(self::NOW, (int)$copy->timecreated);
    }

    /**
     * A task with no attempt left to spend fails rather than deferring, so
     * core records it as failed.
     *
     * @return void
     */
    public function test_a_deferral_without_attempts_left_fails(): void {
        global $DB;
        $course = $this->getDataGenerator()->create_course();
        [$task] = $this->tasks_for($course);
        $task->set_attempts_available(1);
        $task->refusal = new webhook_failed_exception(429, 30);

        try {
            $this->run_task($task);
            $this->fail('The task should have failed.');
        } catch (\moodle_exception $e) {
            $this->assertSame('task_deferred_too_often', $e->errorcode);
        }
        $this->assertCount(1, $task->sent);
        $this->assertSame(0, $DB->count_records('task_adhoc', ['classname' => '\\' . get_class($task)]));
    }

    /**
     * A deferred copy keeps the queue time and user of the task it replaces,
     * so a deletion still reports the time of the change.
     *
     * @return void
     */
    public function test_a_deferred_copy_keeps_the_queue_time(): void {
        global $DB;
        [$course, $cmid] = $this->course_with_page();
        course_registry::remember((int)$course->id);
        $user = $this->getDataGenerator()->create_user();

        $task = new recording_send_webhook();
        $task->set_userid((int)$user->id);
        $task = $this->queued_kind('course_deletion', $course, $cmid, $task);
        $DB->set_field('task_adhoc', 'timecreated', self::NOW - 600, ['id' => $task->get_id()]);
        $task->refusal = new webhook_failed_exception(429, 30);

        $this->run_task($task);
        $DB->delete_records('task_adhoc', ['id' => $task->get_id()]);

        $copy = $this->deferred_copy(recording_send_webhook::class);
        $this->assertSame(self::NOW - 600, (int)$copy->timecreated);
        $this->assertSame((int)$user->id, (int)$copy->userid);
        $this->assertSame(self::NOW + 30, (int)$copy->nextruntime);
        $this->assertSame($task->get_custom_data_as_string(), $copy->customdata);
    }

    /**
     * A queued task whose queue row is already gone gives its copy the
     * current time.
     *
     * @return void
     */
    public function test_a_deferred_copy_of_a_task_without_a_row_is_queued_now(): void {
        global $DB;
        [$course, $cmid] = $this->course_with_page();
        course_registry::remember((int)$course->id);

        $task = $this->queued_kind('course_deletion', $course, $cmid);
        $DB->delete_records('task_adhoc', ['id' => $task->get_id()]);
        $task->refusal = new webhook_failed_exception(408, 30);

        $this->run_task($task);

        $copy = $this->deferred_copy(recording_send_webhook::class);
        $this->assertSame(self::NOW, (int)$copy->timecreated);
        $this->assertSame(self::NOW + 30, (int)$copy->nextruntime);
    }

    /**
     * A redirect is not followed, and the task is dropped, not retried.
     *
     * @return void
     */
    public function test_a_redirected_payload_is_dropped(): void {
        $course = $this->getDataGenerator()->create_course();

        foreach ($this->tasks_for($course) as $task) {
            $task->refusal = new webhook_failed_exception(301);
            $trace = $this->run_task($task);

            $this->assertCount(1, $task->sent, get_class($task));
            $this->assertStringContainsString('redirected (HTTP 301), which is not followed. Dropping the task.', $trace);
        }
        $this->assertFalse(course_registry::is_known((int)$course->id));
    }

    /**
     * A bulk sync stops at the first chunk Shula does not accept.
     *
     * @return void
     */
    public function test_a_bulk_sync_stops_at_a_refused_chunk(): void {
        $course = $this->getDataGenerator()->create_course(['numsections' => 9]);

        $task = new recording_bulk_sync();
        $task->set_custom_data(['courseid' => (int)$course->id]);
        $task->refusal = new webhook_failed_exception(400);
        $this->run_task($task);

        $this->assertCount(1, $task->sent);
    }

    /**
     * A bulk sync whose first chunk is delivered and whose second is refused,
     * deferred or fails stops there, and still remembers the course once,
     * because Shula holds the first chunk.
     *
     * @dataProvider second_chunk_provider
     * @param \moodle_exception $refusal  What Shula answers to the second chunk.
     * @param bool              $rethrown Whether the task fails, so Moodle retries it.
     * @return void
     */
    public function test_a_bulk_sync_failing_after_a_delivered_chunk_remembers_the_course(
        \moodle_exception $refusal,
        bool $rethrown
    ): void {
        $course = $this->getDataGenerator()->create_course(['numsections' => 9]);

        $task = new recording_bulk_sync();
        $task->set_custom_data(['courseid' => (int)$course->id]);
        $task->refusal = $refusal;
        $task->refusalfrom = 2;
        try {
            $this->run_task($task);
            $this->assertFalse($rethrown, 'Expected the failure to reach Moodle.');
        } catch (\moodle_exception $e) {
            $this->assertTrue($rethrown, 'Unexpected failure: ' . $e->errorcode);
            $this->assertSame($refusal, $e);
        }

        $this->assertCount(2, $task->sent);
        $this->assertSame(1, $task->remembered);
        $this->assertTrue(course_registry::is_known((int)$course->id));
    }

    /**
     * Second-chunk answers.
     *
     * @return array The answer and whether it is re-thrown, by case name.
     */
    public static function second_chunk_provider(): array {
        return [
            'refused'  => [new webhook_failed_exception(400), false],
            'deferred' => [new webhook_failed_exception(429, 30), false],
            'failing'  => [new webhook_failed_exception(503), true],
        ];
    }

    /**
     * A bulk sync delivering every chunk remembers its course once, not once
     * per chunk.
     *
     * @return void
     */
    public function test_a_bulk_sync_remembers_its_course_once(): void {
        $course = $this->getDataGenerator()->create_course(['numsections' => 14]);

        $task = new recording_bulk_sync();
        $task->set_custom_data(['courseid' => (int)$course->id]);
        $this->run_task($task);

        $this->assertCount(3, $task->sent);
        $this->assertSame(1, $task->remembered);
        $this->assertTrue(course_registry::is_known((int)$course->id));
    }

    /**
     * A bulk sync Shula refuses from the first chunk does not remember the
     * course.
     *
     * @return void
     */
    public function test_a_bulk_sync_refused_at_the_first_chunk_does_not_remember(): void {
        $course = $this->getDataGenerator()->create_course(['numsections' => 9]);

        $task = new recording_bulk_sync();
        $task->set_custom_data(['courseid' => (int)$course->id]);
        $task->refusal = new webhook_failed_exception(400);
        $this->run_task($task);

        $this->assertCount(1, $task->sent);
        $this->assertSame(0, $task->remembered);
        $this->assertFalse(course_registry::is_known((int)$course->id));
    }

    /**
     * An identical task queued after this one is left the work, unless this
     * one reports a deletion, which is always sent.
     *
     * @dataProvider superseded_provider
     * @param string $eventtype The event type.
     * @param bool   $skipped   Whether the older task is skipped.
     * @return void
     */
    public function test_an_older_identical_task_is_superseded(string $eventtype, bool $skipped): void {
        [$course, $cmid] = $this->course_with_page();
        $data = ['event_type' => $eventtype, 'cmid' => $cmid, 'courseid' => (int)$course->id, 'modname' => 'page'];

        $older = $this->queued(new recording_send_webhook(), $data);
        $newer = $this->queued(new recording_send_webhook(), $data);

        $trace = $this->run_task($older);
        $this->assertSame($skipped ? 0 : 1, count($older->sent));
        if ($skipped) {
            $this->assertStringContainsString("a newer identical '{$eventtype}' task", $trace);
        }

        // The newest one always sends.
        $this->run_task($newer);
        $this->assertCount(1, $newer->sent);
    }

    /**
     * Event types and whether an older identical task is skipped.
     *
     * @return array Event type and skip flag by case name.
     */
    public static function superseded_provider(): array {
        return [
            'file updated' => ['file_updated', true],
            'file created' => ['file_created', true],
            'file deleted' => ['file_deleted', false],
        ];
    }

    /**
     * An older identical section update and bulk sync are superseded too;
     * a section deletion is not.
     *
     * @return void
     */
    public function test_older_section_and_bulk_tasks_are_superseded(): void {
        global $DB;
        [$course] = $this->course_with_page();
        $sectionid = (int)$DB->get_field('course_sections', 'id', ['course' => $course->id, 'section' => 1]);

        foreach (['section_updated' => 0, 'section_deleted' => 1] as $action => $sends) {
            $data = ['courseid' => (int)$course->id, 'sectionid' => $sectionid, 'action' => $action];
            $older = $this->queued(new recording_send_section_webhook(), $data);
            $this->queued(new recording_send_section_webhook(), $data);
            $this->run_task($older);
            $this->assertCount($sends, $older->sent, $action);
        }

        $older = $this->queued(new recording_bulk_sync(), ['courseid' => (int)$course->id]);
        $this->queued(new recording_bulk_sync(), ['courseid' => (int)$course->id]);
        $this->run_task($older);
        $this->assertSame([], $older->sent);
    }

    /**
     * A payload built from the course as it is now reports when it was
     * built, not when its task was queued.
     *
     * @dataProvider snapshot_provider
     * @param string $kind What the task sends.
     * @return void
     */
    public function test_a_snapshot_reports_when_it_was_built(string $kind): void {
        global $DB;
        [$course, $cmid] = $this->course_with_page();

        $task = $this->queued_kind($kind, $course, $cmid);
        $DB->set_field('task_adhoc', 'timecreated', self::NOW - 600, ['id' => $task->get_id()]);

        $this->run_task($task);

        $this->assertNotEmpty($task->sent);
        foreach ($task->sent as $payload) {
            $this->assertSame(self::NOW, $payload['occurred_at']);
        }
    }

    /**
     * The payloads built from the current state.
     *
     * @return array The task kind by case name.
     */
    public static function snapshot_provider(): array {
        return [
            'course sync'     => ['course_sync'],
            'file created'    => ['file_created'],
            'file updated'    => ['file_updated'],
            'section created' => ['section_created'],
            'section updated' => ['section_updated'],
            'bulk sync'       => ['bulk_sync'],
        ];
    }

    /**
     * A deletion reports when it was queued, not when it ran, and the current
     * time when it runs outside the queue.
     *
     * @dataProvider deletion_provider
     * @param string $kind What the task sends.
     * @return void
     */
    public function test_a_deletion_reports_when_it_was_queued(string $kind): void {
        global $DB;
        [$course, $cmid] = $this->course_with_page();
        course_registry::remember((int)$course->id);

        $task = $this->queued_kind($kind, $course, $cmid);
        $DB->set_field('task_adhoc', 'timecreated', self::NOW - 600, ['id' => $task->get_id()]);
        $this->run_task($task);
        $this->assertCount(1, $task->sent);
        $this->assertSame(self::NOW - 600, $task->sent[0]['occurred_at']);

        // The same task outside the queue has no queue row to read.
        $task->sent = [];
        $task->set_id(0);
        $this->run_task($task);
        $this->assertCount(1, $task->sent);
        $this->assertSame(self::NOW, $task->sent[0]['occurred_at']);
    }

    /**
     * The deletions.
     *
     * @return array The task kind by case name.
     */
    public static function deletion_provider(): array {
        return [
            'file deleted'          => ['file_deleted'],
            'section deleted'       => ['section_deleted'],
            'Shula ended in course' => ['lti_tool_check'],
            'course deletion'       => ['course_deletion'],
        ];
    }

    /**
     * Removing an External tool activity while another Shula tool remains
     * reports the activity like any other.
     *
     * @return void
     */
    public function test_removing_a_tool_while_shula_remains_reports_the_activity(): void {
        [$course, $cmid] = $this->course_with_page();
        $this->add_shula_tool($course);

        $task = $this->lti_check($course, $cmid);
        $this->run_task($task);

        $this->assertCount(1, $task->sent);
        $this->assertSame('file_deleted', $task->sent[0]['event_type']);
        $this->assertSame($cmid, $task->sent[0]['cmid']);
        $this->assertSame('lti', $task->sent[0]['modname']);
    }

    /**
     * Without an activity to name, a check in a course still using Shula
     * sends nothing.
     *
     * @return void
     */
    public function test_a_check_without_an_activity_in_a_shula_course_sends_nothing(): void {
        [$course] = $this->course_with_page();
        $this->add_shula_tool($course);

        $task = $this->lti_check($course, null);
        $this->run_task($task);

        $this->assertSame([], $task->sent);
    }

    /**
     * The end of Shula in a course Shula never heard of sends nothing.
     *
     * @return void
     */
    public function test_ending_shula_in_a_course_shula_never_heard_of_sends_nothing(): void {
        [$course, $cmid] = $this->course_with_page();

        $task = $this->lti_check($course, $cmid);
        $trace = $this->run_task($task);

        $this->assertSame([], $task->sent);
        $this->assertStringContainsString('never reached Shula', $trace);
    }

    /**
     * The end of Shula in a course Shula holds data for withdraws the course,
     * and does not remember it again.
     *
     * @return void
     */
    public function test_ending_shula_in_a_known_course_withdraws_it(): void {
        [$course, $cmid] = $this->course_with_page();
        course_registry::remember((int)$course->id);

        $task = $this->lti_check($course, $cmid);
        $this->run_task($task);

        $this->assertCount(1, $task->sent);
        $this->assertSame('lti_tool_deleted', $task->sent[0]['event_type']);
        $this->assertArrayNotHasKey('cmid', $task->sent[0]);
    }

    /**
     * Without an institution id, a task sends nothing.
     *
     * @return void
     */
    public function test_nothing_is_sent_without_an_institution_id(): void {
        $course = $this->getDataGenerator()->create_course();
        set_config('shula_institution_id', '', 'local_shula');

        foreach ($this->tasks_for($course) as $task) {
            $this->run_task($task);
            $this->assertSame([], $task->sent, get_class($task));
        }
    }

    /**
     * A module event for a module that is gone by the time the task runs
     * sends nothing.
     *
     * @return void
     */
    public function test_a_module_event_for_a_module_gone_sends_nothing(): void {
        [$course, $cmid] = $this->course_with_page();

        $task = new recording_send_webhook();
        $task->set_custom_data(['event_type' => 'file_updated', 'courseid' => (int)$course->id,
            'cmid' => $cmid + 1000, 'modname' => 'page']);
        $trace = $this->run_task($task);

        $this->assertSame([], $task->sent);
        $this->assertStringContainsString('not found in modinfo', $trace);
    }

    /**
     * The task's real send goes through the client, which sends nothing
     * without a secret, so the course is not remembered.
     *
     * @return void
     */
    public function test_the_real_send_without_a_secret_sends_nothing(): void {
        $course = $this->getDataGenerator()->create_course();

        $task = new \local_shula\task\send_webhook();
        $task->set_custom_data(['event_type' => 'course_sync', 'courseid' => (int)$course->id,
            'cmid' => null, 'modname' => null]);
        $trace = $this->run_task($task);

        $this->assertStringContainsString('Configuration missing', $trace);
        $this->assertFalse(course_registry::is_known((int)$course->id));
    }

    /**
     * A section event names a section of its own course only.
     *
     * @return void
     */
    public function test_a_section_of_another_course_is_not_sent(): void {
        global $DB;
        $course = $this->getDataGenerator()->create_course(['numsections' => 1]);
        $other = $this->getDataGenerator()->create_course(['numsections' => 1]);
        $foreign = (int)$DB->get_field('course_sections', 'id', ['course' => $other->id, 'section' => 1]);

        $task = new recording_send_section_webhook();
        $task->set_custom_data(['courseid' => (int)$course->id, 'sectionid' => $foreign, 'action' => 'section_updated']);
        $this->run_task($task);

        $this->assertSame([], $task->sent);
    }

    /**
     * Creates a course with a page in section 1.
     *
     * @return array The course record and the page's cmid.
     */
    private function course_with_page(): array {
        global $DB;
        $course = $this->getDataGenerator()->create_course(['numsections' => 1]);
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id, 'section' => 1]);
        return [$DB->get_record('course', ['id' => $course->id], '*', MUST_EXIST), (int)$page->cmid];
    }

    /**
     * Adds an External tool activity on the Shula tool host.
     *
     * @param \stdClass $course The course.
     * @return void
     */
    private function add_shula_tool(\stdClass $course): void {
        $this->getDataGenerator()->create_module('lti', [
            'course' => $course->id,
            'toolurl' => 'https://' . self::HOST . '/lti/launch',
        ]);
    }

    /**
     * Builds the check queued when an External tool activity is removed.
     *
     * @param \stdClass $course The course.
     * @param int|null  $cmid   The removed activity.
     * @return recording_send_webhook The task.
     */
    private function lti_check(\stdClass $course, ?int $cmid): recording_send_webhook {
        $task = new recording_send_webhook();
        $task->set_custom_data(['event_type' => 'lti_tool_check', 'courseid' => (int)$course->id,
            'cmid' => $cmid, 'modname' => 'lti']);
        return $task;
    }

    /**
     * Builds one task of each kind for a course.
     *
     * @param \stdClass $course The course.
     * @return array The tasks.
     */
    private function tasks_for(\stdClass $course): array {
        global $DB;
        $webhook = new recording_send_webhook();
        $webhook->set_custom_data(['event_type' => 'course_sync', 'courseid' => (int)$course->id,
            'cmid' => null, 'modname' => null]);
        $section = new recording_send_section_webhook();
        $section->set_custom_data(['courseid' => (int)$course->id, 'action' => 'section_updated',
            'sectionid' => (int)$DB->get_field('course_sections', 'id', ['course' => $course->id, 'section' => 0])]);
        $bulk = new recording_bulk_sync();
        $bulk->set_custom_data(['courseid' => (int)$course->id]);
        return [$webhook, $section, $bulk];
    }

    /**
     * Queues a recording task of one kind, for a course with a page in
     * section 1.
     *
     * @param string    $kind   What the task sends.
     * @param \stdClass $course The course.
     * @param int       $cmid   The page.
     * @param recording_send_webhook|null $webhook The send_webhook task to queue, or null for a new one.
     * @return \core\task\adhoc_task The queued task.
     */
    private function queued_kind(
        string $kind,
        \stdClass $course,
        int $cmid,
        ?recording_send_webhook $webhook = null
    ): \core\task\adhoc_task {
        global $DB;
        $courseid = (int)$course->id;
        $sectionid = (int)$DB->get_field('course_sections', 'id', ['course' => $courseid, 'section' => 1]);
        switch ($kind) {
            case 'section_created':
            case 'section_updated':
            case 'section_deleted':
                return $this->queued(
                    new recording_send_section_webhook(),
                    ['courseid' => $courseid, 'sectionid' => $sectionid, 'action' => $kind]
                );
            case 'bulk_sync':
                return $this->queued(new recording_bulk_sync(), ['courseid' => $courseid]);
            case 'course_sync':
                return $this->queued(
                    new recording_send_webhook(),
                    ['event_type' => $kind, 'courseid' => $courseid, 'cmid' => null, 'modname' => null]
                );
            case 'lti_tool_check':
                return $this->queued(
                    new recording_send_webhook(),
                    ['event_type' => $kind, 'courseid' => $courseid, 'cmid' => $cmid, 'modname' => 'lti']
                );
            case 'course_deletion':
                return $this->queued($webhook ?? new recording_send_webhook(), ['event_type' => 'lti_tool_deleted',
                    'courseid' => $courseid, 'cmid' => null, 'modname' => 'course',
                    'course_item' => ['moodle_course_id' => $courseid]]);
            default:
                return $this->queued(
                    new recording_send_webhook(),
                    ['event_type' => $kind, 'courseid' => $courseid, 'cmid' => $cmid, 'modname' => 'page']
                );
        }
    }

    /**
     * Queues a task, and gives it the queue id it would run with.
     *
     * @param \core\task\adhoc_task $task The recording task.
     * @param array                 $data Its custom data.
     * @return \core\task\adhoc_task The task, with its queue id.
     */
    private function queued(\core\task\adhoc_task $task, array $data): \core\task\adhoc_task {
        $task->set_custom_data($data);
        $task->set_id((int)\core\task\manager::queue_adhoc_task($task));
        return $task;
    }

    /**
     * Returns the one copy a deferral queued, for a task class.
     *
     * @param string $classname The task's class.
     * @return \stdClass The copy's queue row.
     */
    private function deferred_copy(string $classname): \stdClass {
        global $DB;
        $rows = $DB->get_records('task_adhoc', ['classname' => '\\' . ltrim($classname, '\\')]);
        $this->assertCount(1, $rows);
        return reset($rows);
    }

    /**
     * Runs a task with its trace captured.
     *
     * @param \core\task\adhoc_task $task The task.
     * @return string The trace.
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
