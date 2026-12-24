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
 * Tests for the self-ingestion guard: modules Shula itself published.
 *
 * Publication is gone, but the modules it published (plugin 1.3 and 1.4)
 * can remain in a course, and they carry Shula's own output. Their reserved
 * idnumber prefix still
 * keeps them out of every webhook and flags them in every payload. These tests
 * defeat the opt-out tag and unhide the module on purpose, because those are
 * exactly the conditions under which an older guard failed.
 *
 * @package    local_shula
 * @category   test
 * @copyright  2026 Michael Levinov <michael@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula;

use advanced_testcase;
use local_shula\service\payload_builder;
use local_shula\service\managed_module;

/**
 * Class managed_module_test
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\local_shula\observer::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_shula\service\managed_module::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_shula\service\payload_builder::class)]
#[\PHPUnit\Framework\Attributes\Group('local_shula')]
final class managed_module_test extends advanced_testcase {
    /** @var \stdClass The course under test. */
    private $course;

    /**
     * Sets up a Shula-active course.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        // Shula AI is off by default: these tests run in a category where it is on.
        set_config('category_state_' . \core_course_category::get_default()->id, 1, 'local_shula');
        \local_shula\service\category_state::reset_caches();
        // Moodle defers non-internal event observers until the surrounding
        // database transaction commits, and PHPUnit wraps each test in one --
        // so without this the observers under test never run and every
        // assertion about them passes vacuously.
        $this->preventResetByRollback();
        $this->setAdminUser();

        set_config('shula_institution_id', 'inst-uuid', 'local_shula');
        set_config('shula_webhook_secret', 'secret', 'local_shula');
        set_config('shula_lti_identifier', 'shula-ai.com', 'local_shula');
        // The observer caches each course's Shula check in a static for the
        // request, and course ids repeat across tests once the database resets.
        (new \ReflectionProperty(observer::class, 'activecoursecache'))->setValue(null, []);

        $this->course = $this->getDataGenerator()->create_course();
        $this->getDataGenerator()->create_module('lti', [
            'course' => $this->course->id,
            'toolurl' => 'https://shula-ai.com/lti/launch',
        ]);
    }

    /**
     * Counts pending adhoc tasks of one class.
     *
     * @param string $classname The fully qualified class name.
     * @return int How many are pending.
     */
    private function pending(string $classname): int {
        global $DB;
        return $DB->count_records('task_adhoc', ['classname' => $classname]);
    }

    /**
     * The prefix is the one the published modules carry, read as a literal.
     *
     * The other tests build idnumbers from the constant, so they would follow it
     * anywhere; the modules plugin 1.3 and 1.4 published keep the old value.
     *
     * @return void
     */
    public function test_the_prefix_is_the_one_published_modules_carry(): void {
        $this->assertTrue(managed_module::is_managed_idnumber('shula:94911e00-adcf-4f79-9ab1-5a3583346606:gate'));
        foreach (['shula-1:gate', 'Shula:1:gate', 'myshula:1', '', null, 123] as $idnumber) {
            $this->assertFalse(managed_module::is_managed_idnumber($idnumber), var_export($idnumber, true));
        }
    }

    /**
     * A managed module creates no webhook task.
     *
     * @return void
     */
    public function test_managed_module_creation_queues_no_webhook(): void {
        global $DB;
        $DB->delete_records('task_adhoc');

        $this->getDataGenerator()->create_module('page', [
            'course' => $this->course->id,
            'idnumber' => managed_module::IDNUMBER_PREFIX . 'abc:gate',
        ]);

        $this->assertSame(0, $this->pending('\\local_shula\\task\\send_webhook'));
    }

    /**
     * An ordinary teacher module still queues exactly one webhook.
     *
     * @return void
     */
    public function test_teacher_module_still_queues_one_webhook(): void {
        global $DB;
        $DB->delete_records('task_adhoc');

        $this->getDataGenerator()->create_module('page', ['course' => $this->course->id]);

        $this->assertSame(1, $this->pending('\\local_shula\\task\\send_webhook'));
    }

    /**
     * Updating and deleting a managed module are both suppressed.
     *
     * @return void
     */
    public function test_managed_module_update_and_delete_are_suppressed(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/lib.php');

        $page = $this->getDataGenerator()->create_module('page', [
            'course' => $this->course->id,
            'idnumber' => managed_module::IDNUMBER_PREFIX . 'abc:gate',
        ]);
        $DB->delete_records('task_adhoc');

        set_coursemodule_visible($page->cmid, 0);
        $this->assertSame(0, $this->pending('\\local_shula\\task\\send_webhook'));

        \core_courseformat\formatactions::cm($this->course->id)->delete($page->cmid);
        $this->assertSame(0, $this->pending('\\local_shula\\task\\send_webhook'));
    }

    /**
     * The payload flag survives a renamed opt-out tag and a visible module.
     *
     * @return void
     */
    public function test_shula_managed_flag_ignores_the_opt_out_tag(): void {
        // The flag must not depend on the opt-out tag, which an admin can rename.
        set_config('shula_opt_out_tag', 'renamed-by-an-admin', 'local_shula');

        $page = $this->getDataGenerator()->create_module('page', [
            'course' => $this->course->id,
            'idnumber' => managed_module::IDNUMBER_PREFIX . 'abc:gate',
            'content' => '<p>gate body</p>',
            'visible' => 1,
        ]);

        $modinfo = get_fast_modinfo($this->course);
        $item = payload_builder::build_module_item($modinfo->cms[$page->cmid]);

        $this->assertTrue($item['shula_managed']);
        $this->assertSame(1, (int)$item['is_visible']);
        $this->assertFalse($item['ai_restricted']);
        // A managed module contributes no content at all.
        $this->assertSame(0, $item['files_count']);
        $this->assertSame([], $item['files']);
    }

    /**
     * An ordinary module is not flagged and still carries its content.
     *
     * @return void
     */
    public function test_teacher_module_is_not_flagged(): void {
        $page = $this->getDataGenerator()->create_module('page', [
            'course' => $this->course->id,
            'content' => '<p>teacher content</p>',
        ]);

        $modinfo = get_fast_modinfo($this->course);
        $item = payload_builder::build_module_item($modinfo->cms[$page->cmid]);

        $this->assertFalse($item['shula_managed']);
        $this->assertGreaterThan(0, $item['files_count']);
    }

    /**
     * Bulk sync preserves the flag, which is the restore path's cover.
     *
     * course_module_created never fires during a restore, so this is the only
     * mechanism protecting it.
     *
     * @return void
     */
    public function test_bulk_sync_section_payload_preserves_the_flag(): void {
        $this->getDataGenerator()->create_module('page', [
            'course' => $this->course->id,
            'idnumber' => managed_module::IDNUMBER_PREFIX . 'abc:gate',
            'visible' => 1,
        ]);
        $this->getDataGenerator()->create_module('page', ['course' => $this->course->id]);

        $modinfo = get_fast_modinfo($this->course);
        $section = payload_builder::build_section_item($modinfo->get_section_info(0), $modinfo, true);
        // The course's Shula LTI module has no allowlisted fileareas, which the
        // payload builder reports at developer level. Expected, not a defect.
        $this->resetDebugging();

        $flags = [];
        foreach ($section['modules'] as $module) {
            $flags[] = $module['shula_managed'];
        }
        $this->assertContains(true, $flags);
        $this->assertContains(false, $flags);
    }

    /**
     * The deleted-instance payload shape also carries the flag.
     *
     * @return void
     */
    public function test_deleted_instance_shape_carries_the_flag(): void {
        global $DB;

        $page = $this->getDataGenerator()->create_module('page', [
            'course' => $this->course->id,
            'idnumber' => managed_module::IDNUMBER_PREFIX . 'abc:gate',
        ]);
        $modinfo = get_fast_modinfo($this->course);
        $cm = $modinfo->cms[$page->cmid];
        // Remove the instance behind the module's back.
        $DB->delete_records('page', ['id' => $page->id]);

        $item = payload_builder::build_module_item($cm);
        $this->assertDebuggingCalled();

        $this->assertTrue($item['deleted']);
        $this->assertTrue($item['shula_managed']);
    }

    /**
     * A course restore queues one bulk sync and nothing else.
     *
     * @return void
     */
    public function test_course_restore_queues_one_bulk_sync_and_nothing_else(): void {
        global $DB;
        $DB->delete_records('task_adhoc');

        $event = \core\event\course_restored::create([
            'objectid' => $this->course->id,
            'courseid' => $this->course->id,
            'context' => \context_course::instance($this->course->id),
            'other' => [
                'type' => \backup::TYPE_1COURSE,
                'target' => \backup::TARGET_NEW_COURSE,
                'mode' => \backup::MODE_GENERAL,
                'operation' => \backup::OPERATION_RESTORE,
                'samesite' => true,
            ],
        ]);
        observer::course_restored($event);

        $this->assertSame(1, $this->pending('\\local_shula\\task\\bulk_sync'));
        $this->assertSame(
            1,
            $DB->count_records('task_adhoc', ['component' => 'local_shula']),
            'A course restore queued more than the bulk sync.'
        );
    }
}
