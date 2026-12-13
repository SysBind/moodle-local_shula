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
 * Tests for the task that sends Shula a course's layout snapshot.
 *
 * The task records its payloads instead of sending them (see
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
use local_shula\service\course_registry;
use local_shula\service\layout_snapshot;
use local_shula\service\payload_builder;
use local_shula\task\send_structure_sync;
use local_shula\tests\fixtures\builds_layout_course;
use local_shula\tests\fixtures\recording_send_structure_sync;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/course/lib.php');
require_once(__DIR__ . '/fixtures/builds_layout_course.php');
require_once(__DIR__ . '/fixtures/recording_tasks.php');

/**
 * Class send_structure_sync_test
 *
 * @group local_shula
 * @covers \local_shula\task\send_structure_sync
 */
final class send_structure_sync_test extends advanced_testcase {
    use builds_layout_course;

    /** @var string What the task traces when it drops work for a course that is gone. */
    private const DROPPED = '/^Shula: course \d+ is gone or being deleted\. Dropping the task\.\n$/';

    /** @var \stdClass The course and its activities. */
    private $layout;

    /**
     * Configures the plugin and builds a course Shula knows.
     *
     * @return void
     */
    protected function setUp(): void {
        global $CFG;

        parent::setUp();
        $this->resetAfterTest();
        // A test and the task it runs share one database connection, and some
        // lock types hand the same connection a lock it already holds. This
        // one refuses a second taker whoever asks, as two cron processes
        // refuse each other.
        $CFG->lock_factory = '\\core\\lock\\db_record_lock_factory';
        $this->configure_plugin();
        $this->layout = $this->create_layout_course();
    }

    /**
     * The task shows its own name in Moodle's task lists.
     *
     * @return void
     */
    public function test_the_task_names_itself(): void {
        $this->assertTrue(get_string_manager()->string_exists('task_send_structure_sync', 'local_shula'));
        $this->assertSame('Shula AI: Send course layout', (new send_structure_sync())->get_name());
    }

    /**
     * The snapshot is one request holding the whole layout, with exactly
     * these keys.
     *
     * @return void
     */
    public function test_the_snapshot_holds_the_whole_layout(): void {
        $course = $this->layout->course;
        $task = $this->task_for((int)$course->id);

        $trace = $this->run_task($task);

        $this->assertSame('', $trace);
        $this->assertCount(1, $task->sent);
        $payload = $task->sent[0];
        $this->assertSame(
            ['event_type', 'institution_id', 'layout_version', 'course', 'sections'],
            array_keys($payload)
        );
        $this->assertSame('structure_sync', $payload['event_type']);
        $this->assertSame('inst-test', $payload['institution_id']);
        $this->assertSame((int)$course->cacherev, $payload['layout_version']);
        $this->assertGreaterThan(0, $payload['layout_version']);
        $this->assertSame(['moodle_course_id' => (int)$course->id, 'is_visible' => 1], $payload['course']);
        $this->assertSame(
            payload_builder::build_course_item($course)['is_visible'],
            $payload['course']['is_visible']
        );
        $this->assertSame(layout_snapshot::build_sections(get_fast_modinfo($course)), $payload['sections']);
        $this->assertCount(5, $payload['sections']);
        $this->assertSame(
            [(int)$this->layout->page->cmid, (int)$this->layout->file->cmid, (int)$this->layout->tool->cmid],
            array_column($payload['sections'][3]['modules'], 'course_module_id')
        );
        $this->assert_lock_is_free((int)$course->id);
    }

    /**
     * A hidden course's snapshot says so.
     *
     * @return void
     */
    public function test_a_hidden_course_is_sent_as_hidden(): void {
        global $DB;

        $courseid = (int)$this->layout->course->id;
        $DB->set_field('course', 'visible', 0, ['id' => $courseid]);
        $task = $this->task_for($courseid);

        $this->run_task($task);

        $this->assertCount(1, $task->sent);
        $this->assertSame(['moodle_course_id' => $courseid, 'is_visible' => 0], $task->sent[0]['course']);
    }

    /**
     * A snapshot Shula accepts leaves its fingerprint with the course, and
     * nothing else changes there.
     *
     * @return void
     */
    public function test_an_accepted_snapshot_stores_its_fingerprint(): void {
        $courseid = (int)$this->layout->course->id;
        $before = $this->registry_row($courseid);
        $this->assertNull($before->layoutfingerprint);
        $task = $this->task_for($courseid);

        $this->run_task($task);

        $this->assertCount(1, $task->sent);
        $fingerprint = layout_snapshot::fingerprint($task->sent[0]['sections']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $fingerprint);
        $after = $this->registry_row($courseid);
        $this->assertSame($fingerprint, $after->layoutfingerprint);
        $this->assertSame($before->layoutrevision, $after->layoutrevision);
        $this->assertSame($before->timecreated, $after->timecreated);
        $this->assert_lock_is_free($courseid);
    }

    /**
     * Sending the same layout twice sends it twice and stores the same
     * fingerprint both times.
     *
     * @return void
     */
    public function test_sending_twice_stores_the_same_fingerprint(): void {
        $courseid = (int)$this->layout->course->id;

        $first = $this->task_for($courseid);
        $this->run_task($first);
        $stored = $this->registry_row($courseid)->layoutfingerprint;
        $second = $this->task_for($courseid);
        $this->run_task($second);

        $this->assertCount(1, $first->sent);
        $this->assertSame($first->sent, $second->sent);
        $this->assertNotNull($stored);
        $this->assertSame($stored, $this->registry_row($courseid)->layoutfingerprint);
    }

    /**
     * Without an institution id the task does nothing at all.
     *
     * @return void
     */
    public function test_an_unconfigured_site_sends_nothing(): void {
        $courseid = (int)$this->layout->course->id;
        set_config('shula_institution_id', '', 'local_shula');
        $task = $this->task_for($courseid);

        $trace = $this->run_task_without_writes($task);

        $this->assertSame([], $task->sent);
        $this->assertSame('', $trace);
        $this->assertNull($this->registry_row($courseid)->layoutfingerprint);
    }

    /**
     * A snapshot for a course that is gone is dropped, not retried.
     *
     * @return void
     */
    public function test_a_missing_course_is_dropped(): void {
        global $DB;

        $missing = (int)$DB->get_field_sql('SELECT MAX(id) FROM {course}') + 1000;
        $task = $this->task_for($missing);

        $trace = $this->run_task_without_writes($task);

        $this->assertSame([], $task->sent);
        $this->assertMatchesRegularExpression(self::DROPPED, $trace);
        $this->assertFalse(course_registry::is_known($missing));
    }

    /**
     * A course that stopped using Shula is not sent.
     *
     * The registry keeps such a course, so the task has to ask.
     *
     * @return void
     */
    public function test_a_course_that_stopped_using_shula_is_not_sent(): void {
        global $DB;

        $courseid = (int)$this->layout->course->id;
        $DB->delete_records('lti', ['course' => $courseid]);
        $task = $this->task_for($courseid);

        $trace = $this->run_task_without_writes($task);

        $this->assertSame([], $task->sent);
        $this->assertSame("Shula: course {$courseid} does not use Shula. Dropping the task.\n", $trace);
        $this->assertNull($this->registry_row($courseid)->layoutfingerprint);
    }

    /**
     * A course Shula never accepted data for is never named to it, and the
     * task does not make it known.
     *
     * @return void
     */
    public function test_a_course_shula_does_not_know_is_not_sent(): void {
        $courseid = (int)$this->layout->course->id;
        course_registry::forget($courseid);
        $task = $this->task_for($courseid);

        $trace = $this->run_task_without_writes($task);

        $this->assertSame([], $task->sent);
        $this->assertSame('', $trace);
        $this->assertFalse(course_registry::is_known($courseid));
    }

    /**
     * A snapshot the plugin is not configured to send stores nothing.
     *
     * client::send() returns false without contacting Shula when the webhook
     * endpoint or secret is missing.
     *
     * @return void
     */
    public function test_an_unsent_snapshot_stores_nothing(): void {
        $courseid = (int)$this->layout->course->id;
        $before = $this->registry_row($courseid);
        $task = $this->task_for($courseid);
        $task->accepted = false;

        $this->run_task($task);

        $this->assertCount(1, $task->sent);
        $this->assertEquals($before, $this->registry_row($courseid));
        $this->assert_lock_is_free($courseid);
    }

    /**
     * A snapshot Shula refuses with a 4xx is dropped: nothing is stored and
     * nothing is retried.
     *
     * The fingerprint stays behind the layout, so the next change to the
     * course sends a snapshot again.
     *
     * @dataProvider refused_status_provider
     * @param int $status The status Shula answers with.
     * @return void
     */
    public function test_a_refused_snapshot_is_dropped(int $status): void {
        $courseid = (int)$this->layout->course->id;
        $before = $this->registry_row($courseid);
        $task = $this->task_for($courseid);
        $task->refusal = new \moodle_exception('webhook_failed', 'local_shula', '', $status);

        $trace = $this->run_task($task);

        $this->assertCount(1, $task->sent);
        $this->assertSame("Shula: Bad request payload (HTTP {$status}). Dropping task to prevent queue stall.\n", $trace);
        $this->assertEquals($before, $this->registry_row($courseid));
        $this->assert_lock_is_free($courseid);
    }

    /**
     * Statuses that mean Shula will never accept the snapshot.
     *
     * @return array The status by case name.
     */
    public static function refused_status_provider(): array {
        return [
            'bad request' => [400],
            'not found'   => [404],
        ];
    }

    /**
     * A snapshot that fails retryably is re-thrown for Moodle to retry, and
     * stores nothing.
     *
     * @dataProvider retryable_refusal_provider
     * @param string     $errorcode The client's error code.
     * @param string|int $a         What the client puts in the exception's $a.
     * @return void
     */
    public function test_a_retryable_failure_is_rethrown(string $errorcode, $a): void {
        $courseid = (int)$this->layout->course->id;
        $before = $this->registry_row($courseid);
        $task = $this->task_for($courseid);
        $task->refusal = new \moodle_exception($errorcode, 'local_shula', '', $a);

        try {
            $this->run_task($task);
            $this->fail('Expected the failure to be re-thrown.');
        } catch (\moodle_exception $e) {
            $this->assertSame($task->refusal, $e);
        }

        $this->assertCount(1, $task->sent);
        $this->assertEquals($before, $this->registry_row($courseid));
        $this->assert_lock_is_free($courseid);
    }

    /**
     * Failures client::send() raises that the task must re-throw.
     *
     * @return array Error code and $a by case name.
     */
    public static function retryable_refusal_provider(): array {
        return [
            'server error' => ['webhook_failed', 500],
            'no response'  => ['webhook_transport_failed', 'Connection reset by peer'],
        ];
    }

    /**
     * Two snapshots of one course never overlap: while one holds the
     * course's lock, another fails at once and is left for Moodle to retry.
     *
     * Overlapping, the older layout could be sent second and its fingerprint
     * stored last.
     *
     * @return void
     */
    public function test_a_second_snapshot_of_the_same_course_waits_its_turn(): void {
        $courseid = (int)$this->layout->course->id;
        $before = $this->registry_row($courseid);
        $held = $this->take_lock($courseid);
        $this->assertNotFalse($held, 'The test could not take the lock itself.');
        $task = $this->task_for($courseid);

        try {
            $this->run_task($task);
            $this->fail('Expected the task to fail while the lock is held.');
        } catch (\moodle_exception $e) {
            $this->assertSame('locktimeout', $e->errorcode);
        } finally {
            $held->release();
        }

        $this->assertSame([], $task->sent);
        $this->assertEquals($before, $this->registry_row($courseid));

        // Another course's snapshot is not held up.
        $otherlayout = $this->create_layout_course();
        $held = $this->take_lock($courseid);
        $other = $this->task_for((int)$otherlayout->course->id);
        try {
            $this->run_task($other);
        } finally {
            $held->release();
        }
        $this->assertCount(1, $other->sent);

        // Once the lock is free the snapshot goes out.
        $this->run_task($task);
        $this->assertCount(1, $task->sent);
    }

    /**
     * Without a webhook secret, the real task delegates through send_payload()
     * to client::send(), aborts without network I/O, and leaves no fingerprint.
     *
     * @return void
     */
    public function test_real_task_send_payload_aborts_without_webhook_secret(): void {
        $courseid = (int)$this->layout->course->id;
        $before = $this->registry_row($courseid);
        unset_config('shula_webhook_secret', 'local_shula');

        $task = new send_structure_sync();
        $task->set_custom_data(['courseid' => $courseid]);

        $trace = $this->run_task($task);

        $this->assertStringContainsString('Shula Webhook: Configuration missing. Aborting sync.', $trace);
        $this->assertEquals($before, $this->registry_row($courseid));
        $this->assert_lock_is_free($courseid);
    }

    /**
     * A course deleted after the course lock is acquired is dropped inside
     * send_snapshot() rather than failing when reading modinfo.
     *
     * @return void
     */
    public function test_send_snapshot_drops_a_course_deleted_after_locking(): void {
        global $DB;

        $missing = (int)$DB->get_field_sql('SELECT MAX(id) FROM {course}') + 1000;
        $task = new send_structure_sync();
        $method = new \ReflectionMethod(send_structure_sync::class, 'send_snapshot');
        $method->setAccessible(true);

        ob_start();
        try {
            $method->invoke($task, $missing, 'inst-test');
        } finally {
            $trace = ob_get_clean();
        }

        $this->assertSame("Shula: course {$missing} is gone or being deleted. Dropping the task.\n", $trace);
        $this->assertFalse(course_registry::is_known($missing));
    }

    /**
     * Builds a recording task for a course.
     *
     * @param int $courseid The course id.
     * @return recording_send_structure_sync The task.
     */
    private function task_for(int $courseid): recording_send_structure_sync {
        $task = new recording_send_structure_sync();
        $task->set_custom_data(['courseid' => $courseid]);
        return $task;
    }

    /**
     * Reads a course's registry row.
     *
     * @param int $courseid The course id.
     * @return \stdClass The row.
     */
    private function registry_row(int $courseid): \stdClass {
        global $DB;
        return $DB->get_record(course_registry::TABLE, ['courseid' => $courseid], '*', MUST_EXIST);
    }

    /**
     * Takes a course's layout lock without waiting, as the task does.
     *
     * @param int $courseid The course id.
     * @return \core\lock\lock|bool The lock, or false when it is held.
     */
    private function take_lock(int $courseid) {
        return \core\lock\lock_config::get_lock_factory('local_shula_layout')->get_lock('course_' . $courseid, 0, 120);
    }

    /**
     * Asserts that the task released a course's layout lock.
     *
     * @param int $courseid The course id.
     * @return void
     */
    private function assert_lock_is_free(int $courseid): void {
        $lock = $this->take_lock($courseid);
        $this->assertNotFalse($lock, 'The task left the course locked.');
        $lock->release();
    }

    /**
     * Runs a task with its cron trace captured, and returns that trace.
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

    /**
     * Runs a task that must write nothing to the database, and returns its trace.
     *
     * @param \core\task\adhoc_task $task The task to run.
     * @return string The captured trace.
     */
    private function run_task_without_writes(\core\task\adhoc_task $task): string {
        global $DB;

        $writes = $DB->perf_get_writes();
        $trace = $this->run_task($task);
        $this->assertSame($writes, $DB->perf_get_writes(), 'The task wrote to the database.');
        return $trace;
    }
}
