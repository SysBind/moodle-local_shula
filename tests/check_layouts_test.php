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
 * Tests for the layout check: which courses it has a snapshot sent for.
 *
 * Moodle fires no event when an activity is moved, but every change to a
 * course raises its cache revision. The check examines the courses whose
 * revision moved and queues a snapshot only where the layout itself changed.
 *
 * @package    local_shula
 * @category   test
 * @copyright  2026 Michael Levinov <michael@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula;

use advanced_testcase;
use local_shula\service\course_registry;
use local_shula\task\check_layouts;
use local_shula\task\send_structure_sync;
use local_shula\tests\fixtures\builds_layout_course;
use local_shula\tests\fixtures\recording_send_structure_sync;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/course/lib.php');
require_once(__DIR__ . '/fixtures/builds_layout_course.php');
require_once(__DIR__ . '/fixtures/recording_tasks.php');

/**
 * Class check_layouts_test
 *
 * @group local_shula
 * @covers \local_shula\task\check_layouts
 * @covers \local_shula\service\course_registry
 */
final class check_layouts_test extends advanced_testcase {
    use builds_layout_course;

    /** @var string The task class a snapshot is queued as. */
    private const SENDER = '\\local_shula\\task\\send_structure_sync';

    /** @var \stdClass The course and its activities. */
    private $layout;

    /** @var int The course id. */
    private $courseid;

    /**
     * Configures the plugin and builds a course Shula knows.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->configure_plugin();
        $this->layout = $this->create_layout_course();
        $this->courseid = (int)$this->layout->course->id;
    }

    /**
     * The task shows its own name in Moodle's task lists, and examines 100
     * courses a run unless told otherwise.
     *
     * @return void
     */
    public function test_the_task_names_itself(): void {
        $this->assertTrue(get_string_manager()->string_exists('task_check_layouts', 'local_shula'));
        $this->assertSame('Shula AI: Check course layouts', (new check_layouts())->get_name());
        $this->assertSame(100, check_layouts::MAX_COURSES_PER_RUN);

        $limit = new \ReflectionMethod(check_layouts::class, 'max_courses_per_run');
        $limit->setAccessible(true);
        $this->assertSame(100, $limit->invoke(new check_layouts()));
    }

    /**
     * A moved activity has one snapshot sent, whose version is above the
     * last one's and which lists the activity under its new section only.
     *
     * The run of the check that first sees the move queues the snapshot, and
     * the next run queues nothing more.
     *
     * @dataProvider movable_activity_provider
     * @param string $which The activity to move: the tool, the page or the file.
     * @return void
     */
    public function test_a_moved_activity_has_one_snapshot_sent(string $which): void {
        $baseline = $this->send_baseline();
        $cmid = (int)$this->layout->$which->cmid;
        $target = (int)$this->section_record($this->courseid, 4)->id;
        $this->assertContains($cmid, self::cmids_under($baseline, (int)$this->section_record($this->courseid, 3)->id));

        $this->move($this->layout->$which, 4);

        $this->run_check();
        $this->assertSame('[{"courseid":' . $this->courseid . '}]', json_encode($this->queued_senders()));

        $payloads = $this->run_queued_senders();
        $this->assertCount(1, $payloads);
        $this->assertSame('structure_sync', $payloads[0]['event_type']);
        $this->assertGreaterThan($baseline['layout_version'], $payloads[0]['layout_version']);
        $this->assertSame($this->cacherev(), $payloads[0]['layout_version']);
        $holding = [];
        foreach ($payloads[0]['sections'] as $section) {
            if (in_array($cmid, array_column($section['modules'], 'course_module_id'), true)) {
                $holding[] = $section['moodle_section_id'];
            }
        }
        $this->assertSame([$target], $holding);

        $this->run_check();
        $this->assertSame([], $this->queued_senders());
    }

    /**
     * The activities of the course's third section.
     *
     * @return array The activity by case name.
     */
    public static function movable_activity_provider(): array {
        return [
            'a Shula tool' => ['tool'],
            'a page'       => ['page'],
            'a file'       => ['file'],
        ];
    }

    /**
     * A revision that moved without the layout changing sends nothing.
     *
     * The check notes the new revision, so the next run does not look again,
     * and leaves the fingerprint of the last accepted snapshot alone.
     *
     * @dataProvider revision_only_provider
     * @param string $change What moves the revision.
     * @return void
     */
    public function test_a_revision_bump_alone_sends_nothing(string $change): void {
        $this->send_baseline();
        $before = $this->registry_row();
        $this->assertSame($this->cacherev(), (int)$before->layoutrevision);
        $this->assertNotNull($before->layoutfingerprint);
        $page = $this->layout->page;

        switch ($change) {
            case 'course cache rebuilt':
                rebuild_course_cache($this->courseid);
                break;
            case 'every course cache rebuilt':
                rebuild_course_cache(0);
                break;
            case 'activity hidden':
                set_coursemodule_visible($page->cmid, 0);
                break;
            case 'activity renamed':
                set_coursemodule_name($page->cmid, 'Reading, second edition');
                break;
            case 'activity moved and moved back':
                $this->move($page, 4);
                $this->move($page, 3, $this->layout->file);
                break;
            default:
                $this->fail('Unknown change: ' . $change);
        }
        $this->assertNotSame((int)$before->layoutrevision, $this->cacherev(), 'The revision did not move.');

        $this->run_check();

        $this->assertSame([], $this->queued_senders());
        $after = $this->registry_row();
        $this->assertSame($this->cacherev(), (int)$after->layoutrevision);
        $this->assertSame($before->layoutfingerprint, $after->layoutfingerprint);
    }

    /**
     * What moves a course's revision and leaves its layout.
     *
     * @return array The change by case name.
     */
    public static function revision_only_provider(): array {
        $changes = [
            'course cache rebuilt', 'every course cache rebuilt', 'activity hidden',
            'activity renamed', 'activity moved and moved back',
        ];
        return array_combine($changes, array_map(fn(string $change): array => [$change], $changes));
    }

    /**
     * A course marked for deletion is noted and has nothing sent.
     *
     * Moodle 4.5 never marks a course, so the check is handed the answer a
     * later version's marked course gets.
     *
     * @return void
     */
    public function test_a_course_being_deleted_is_noted_and_not_sent(): void {
        $check = new class extends check_layouts {
            /**
             * Answers as for a course marked for deletion.
             *
             * @param int $courseid The course id.
             * @return \stdClass|null Always null.
             */
            protected function live_course(int $courseid): ?\stdClass {
                return null;
            }
        };

        $trace = $this->run_check($check);

        $this->assertSame('', $trace);
        $this->assertSame([], $this->queued_senders());
        $this->assertSame($this->cacherev(), (int)$this->registry_row()->layoutrevision);
        $this->assertNull($this->registry_row()->layoutfingerprint);
    }

    /**
     * A course that stopped using Shula is noted and has nothing sent.
     *
     * @return void
     */
    public function test_a_course_that_stopped_using_shula_is_noted_and_not_sent(): void {
        global $DB;

        $DB->delete_records('lti', ['course' => $this->courseid]);

        $this->run_check();

        $this->assertSame([], $this->queued_senders());
        $this->assertSame($this->cacherev(), (int)$this->registry_row()->layoutrevision);
        $this->assertNull($this->registry_row()->layoutfingerprint);
    }

    /**
     * A layout Shula already holds is noted and not sent again.
     *
     * @return void
     */
    public function test_an_unchanged_layout_is_noted_and_not_sent(): void {
        $this->send_baseline();
        $fingerprint = $this->registry_row()->layoutfingerprint;
        rebuild_course_cache($this->courseid, true);
        $this->assertNotSame((int)$this->registry_row()->layoutrevision, $this->cacherev());

        $this->run_check();

        $this->assertSame([], $this->queued_senders());
        $this->assertSame($this->cacherev(), (int)$this->registry_row()->layoutrevision);
        $this->assertSame($fingerprint, $this->registry_row()->layoutfingerprint);
    }

    /**
     * A changed layout whose snapshot is already waiting is noted, and no
     * second snapshot is queued.
     *
     * @return void
     */
    public function test_a_changed_layout_with_a_snapshot_pending_queues_no_second(): void {
        $pending = new send_structure_sync();
        $pending->set_custom_data(['courseid' => $this->courseid]);
        \core\task\manager::queue_adhoc_task($pending);

        $this->run_check();

        $this->assertCount(1, $this->queued_senders());
        $this->assertSame($this->cacherev(), (int)$this->registry_row()->layoutrevision);
        $this->assertNull($this->registry_row()->layoutfingerprint);
    }

    /**
     * A snapshot that is already being sent read the layout before it
     * changed, so it does not stand in for a new one.
     *
     * @return void
     */
    public function test_a_snapshot_being_sent_does_not_cover_a_changed_layout(): void {
        global $DB;

        $running = new send_structure_sync();
        $running->set_custom_data(['courseid' => $this->courseid]);
        $runningid = \core\task\manager::queue_adhoc_task($running);
        $DB->set_field('task_adhoc', 'timestarted', time(), ['id' => $runningid]);

        $this->run_check();

        $this->assertCount(2, $this->queued_senders());
        $this->assertSame(1, $DB->count_records_select(
            'task_adhoc',
            'classname = :cls AND timestarted IS NULL',
            ['cls' => self::SENDER]
        ));
    }

    /**
     * A changed layout with no snapshot waiting queues exactly one, and is noted.
     *
     * A course Shula has accepted no snapshot for always counts as changed,
     * so the first run after a course becomes known sends its layout.
     *
     * @return void
     */
    public function test_a_changed_layout_queues_one_snapshot(): void {
        global $DB;

        $this->assertSame(0, (int)$this->registry_row()->layoutrevision);
        $this->assertNull($this->registry_row()->layoutfingerprint);

        $trace = $this->run_check();

        $this->assertSame('', $trace);
        $rows = $DB->get_records('task_adhoc', ['classname' => self::SENDER]);
        $this->assertCount(1, $rows);
        $this->assertSame('{"courseid":' . $this->courseid . '}', reset($rows)->customdata);
        $this->assertSame($this->cacherev(), (int)$this->registry_row()->layoutrevision);
        // The check never stores a fingerprint: only an accepted snapshot does.
        $this->assertNull($this->registry_row()->layoutfingerprint);

        // The second run finds nothing to examine.
        $this->run_check();
        $this->assertCount(1, $this->queued_senders());
    }

    /**
     * A course whose layout cannot be read is skipped and said so, is looked
     * at again on the next run, and does not stop the courses after it.
     *
     * @return void
     */
    public function test_a_course_whose_layout_cannot_be_read_is_skipped(): void {
        $second = (int)$this->create_layout_course()->course->id;
        $check = new class extends check_layouts {
            /** @var int The course whose layout cannot be read. */
            public $broken = 0;

            /**
             * Fails for the broken course.
             *
             * @param \stdClass $course The course record.
             * @return string The layout fingerprint.
             */
            protected function layout_fingerprint(\stdClass $course): string {
                if ((int)$course->id === $this->broken) {
                    throw new \moodle_exception('invalidrecord', 'error', '', 'course_sections');
                }
                return parent::layout_fingerprint($course);
            }
        };
        $check->broken = $this->courseid;

        $trace = $this->run_check($check);

        $this->assertSame(1, substr_count($trace, "\n"));
        $this->assertStringStartsWith("Shula: could not read the layout of course {$this->courseid}: ", $trace);
        $this->assertSame([['courseid' => $second]], $this->queued_senders());
        $this->assertSame(0, (int)$this->registry_row()->layoutrevision);
        $this->assertSame($this->cacherev($second), (int)$this->registry_row($second)->layoutrevision);

        // The next run looks at the skipped course again.
        $this->run_check();
        $this->assertSame([['courseid' => $second], ['courseid' => $this->courseid]], $this->queued_senders());
        $this->assertSame($this->cacherev(), (int)$this->registry_row()->layoutrevision);
    }

    /**
     * A course whose revision is 0 is never examined, so version 0 is never sent.
     *
     * @return void
     */
    public function test_a_course_at_revision_zero_is_never_examined(): void {
        global $DB;

        $DB->set_field('course', 'cacherev', 0, ['id' => $this->courseid]);

        $this->assertSame([], course_registry::moved_courses(100));
        $this->run_check();

        $this->assertSame([], $this->queued_senders());
        $this->assertSame(0, (int)$this->registry_row()->layoutrevision);
    }

    /**
     * With nothing moved the check costs one read and changes nothing.
     *
     * @return void
     */
    public function test_a_run_with_nothing_moved_is_one_read(): void {
        global $DB;

        $this->send_baseline();
        $before = $this->registry_row();
        get_config('local_shula');
        $reads = $DB->perf_get_reads();
        $writes = $DB->perf_get_writes();

        $trace = $this->run_check();

        $this->assertLessThanOrEqual(1, $DB->perf_get_reads() - $reads);
        $this->assertSame(0, $DB->perf_get_writes() - $writes);
        $this->assertSame('', $trace);
        $this->assertSame([], $this->queued_senders());
        $this->assertEquals($before, $this->registry_row());
    }

    /**
     * Until the plugin is fully configured the check does not even look, and
     * catches up on the first run after it is.
     *
     * @dataProvider required_setting_provider
     * @param string $setting The setting left empty.
     * @return void
     */
    public function test_an_unconfigured_site_is_not_examined(string $setting): void {
        global $DB;

        set_config($setting, '', 'local_shula');
        get_config('local_shula');
        $reads = $DB->perf_get_reads();
        $writes = $DB->perf_get_writes();

        $trace = $this->run_check();

        $this->assertSame(0, $DB->perf_get_reads() - $reads);
        $this->assertSame(0, $DB->perf_get_writes() - $writes);
        $this->assertSame('', $trace);
        $this->assertSame([], $this->queued_senders());
        $this->assertSame(0, (int)$this->registry_row()->layoutrevision);

        $this->configure_plugin();
        $this->run_check();
        $this->assertSame([['courseid' => $this->courseid]], $this->queued_senders());
    }

    /**
     * The settings without which nothing can be sent.
     *
     * @return array The setting by case name.
     */
    public static function required_setting_provider(): array {
        return [
            'no institution id' => ['shula_institution_id'],
            'no signing secret' => ['shula_webhook_secret'],
            'no endpoint'       => ['shula_webhook_endpoint'],
            'no tool host'      => ['shula_lti_identifier'],
        ];
    }

    /**
     * A run examines no more courses than its limit, oldest known first, and
     * the next run takes the rest.
     *
     * @return void
     */
    public function test_a_run_stops_at_its_limit(): void {
        $second = (int)$this->create_layout_course()->course->id;
        $third = (int)$this->create_layout_course()->course->id;
        $this->assertLessThan($this->registry_row($second)->id, $this->registry_row()->id);
        $this->assertLessThan($this->registry_row($third)->id, $this->registry_row($second)->id);
        $check = new class extends check_layouts {
            /**
             * Lowers the limit to two courses.
             *
             * @return int The limit.
             */
            protected function max_courses_per_run(): int {
                return 2;
            }
        };

        $this->run_check($check);

        $this->assertSame([['courseid' => $this->courseid], ['courseid' => $second]], $this->queued_senders());
        $this->assertSame($this->cacherev(), (int)$this->registry_row()->layoutrevision);
        $this->assertSame($this->cacherev($second), (int)$this->registry_row($second)->layoutrevision);
        $this->assertSame(0, (int)$this->registry_row($third)->layoutrevision);

        $this->run_check($check);

        $this->assertSame(
            [['courseid' => $this->courseid], ['courseid' => $second], ['courseid' => $third]],
            $this->queued_senders()
        );
        $this->assertSame($this->cacherev($third), (int)$this->registry_row($third)->layoutrevision);
    }

    /**
     * When listing moved courses fails, the check traces the error and stops
     * without queuing snapshots or advancing any course's layout revision.
     *
     * @return void
     */
    public function test_a_failure_listing_moved_courses_is_traced_and_stops_the_run(): void {
        $check = new class extends check_layouts {
            /**
             * Fails before moved courses can be read.
             *
             * @return int Never returns.
             */
            protected function max_courses_per_run(): int {
                throw new \RuntimeException('simulated listing failure');
            }
        };

        $trace = $this->run_check($check);

        $this->assertSame(
            "Shula: the layout check could not list the courses to examine: simulated listing failure\n",
            $trace
        );
        $this->assertSame([], $this->queued_senders());
        $this->assertSame(0, (int)$this->registry_row()->layoutrevision);
    }

    /**
     * Lists the activity ids a snapshot holds under one section.
     *
     * @param array $payload   The snapshot.
     * @param int   $sectionid The section id.
     * @return int[] The ids, in order.
     */
    private static function cmids_under(array $payload, int $sectionid): array {
        foreach ($payload['sections'] as $section) {
            if ($section['moodle_section_id'] === $sectionid) {
                return array_column($section['modules'], 'course_module_id');
            }
        }
        return [];
    }

    /**
     * Has the course's first snapshot sent and accepted, so Shula holds its layout.
     *
     * @return array The snapshot.
     */
    private function send_baseline(): array {
        $this->run_check();
        $payloads = $this->run_queued_senders();
        $this->assertCount(1, $payloads);
        $this->assertNotNull($this->registry_row()->layoutfingerprint);
        return $payloads[0];
    }

    /**
     * Runs the check with its cron trace captured, and returns that trace.
     *
     * @param check_layouts|null $check The check to run; a plain one if none.
     * @return string The captured trace.
     */
    private function run_check(?check_layouts $check = null): string {
        $check = $check ?? new check_layouts();
        ob_start();
        try {
            $check->execute();
        } finally {
            $trace = ob_get_clean();
        }
        return $trace;
    }

    /**
     * Returns the custom data of every queued snapshot task, oldest first.
     *
     * @return array[] The decoded custom data.
     */
    private function queued_senders(): array {
        global $DB;

        $out = [];
        foreach ($DB->get_records('task_adhoc', ['classname' => self::SENDER], 'id') as $row) {
            $out[] = json_decode($row->customdata, true);
        }
        return $out;
    }

    /**
     * Runs every queued snapshot task as cron would, recording what it sends.
     *
     * @return array[] The payloads sent, in order.
     */
    private function run_queued_senders(): array {
        global $DB;

        $payloads = [];
        foreach ($DB->get_records('task_adhoc', ['classname' => self::SENDER], 'id') as $row) {
            $task = new recording_send_structure_sync();
            $task->set_custom_data(json_decode($row->customdata));
            ob_start();
            try {
                $task->execute();
            } finally {
                ob_end_clean();
            }
            $DB->delete_records('task_adhoc', ['id' => $row->id]);
            $payloads = array_merge($payloads, $task->sent);
        }
        return $payloads;
    }

    /**
     * Moves an activity to a section, as dragging it on the course page does.
     *
     * @param \stdClass      $activity The generator's record for the activity.
     * @param int            $number   The number of the section to move it to.
     * @param \stdClass|null $before   The activity to place it before; at the end if none.
     * @return void
     */
    private function move(\stdClass $activity, int $number, ?\stdClass $before = null): void {
        global $DB;

        $cm = $DB->get_record('course_modules', ['id' => $activity->cmid], '*', MUST_EXIST);
        $beforecm = $before ? $DB->get_record('course_modules', ['id' => $before->cmid], '*', MUST_EXIST) : null;
        moveto_module($cm, $this->section_record((int)$cm->course, $number), $beforecm);
    }

    /**
     * Reads a course's registry row.
     *
     * @param int|null $courseid The course id; the test's own course if none.
     * @return \stdClass The row.
     */
    private function registry_row(?int $courseid = null): \stdClass {
        global $DB;
        return $DB->get_record(course_registry::TABLE, ['courseid' => $courseid ?? $this->courseid], '*', MUST_EXIST);
    }

    /**
     * Reads a course's cache revision as it is now.
     *
     * @param int|null $courseid The course id; the test's own course if none.
     * @return int The revision.
     */
    private function cacherev(?int $courseid = null): int {
        global $DB;
        return (int)$DB->get_field('course', 'cacherev', ['id' => $courseid ?? $this->courseid], MUST_EXIST);
    }
}
