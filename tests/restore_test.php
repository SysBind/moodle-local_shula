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
 * Tests for what Shula hears about restores.
 *
 * Activities go to the course recycle bin, or into a backup file, and come
 * back through core's own backup and restore, so the events under test are
 * the ones core fires.
 *
 * @package    local_shula
 * @category   test
 * @copyright  2026 Michael Levinov <michael@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula;

use advanced_testcase;
use backup;
use backup_controller;
use restore_controller;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');

/**
 * Class restore_test
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\local_shula\observer::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\restore_local_shula_plugin::class)]
#[\PHPUnit\Framework\Attributes\Group('local_shula')]
final class restore_test extends advanced_testcase {
    /** @var string The task class a full course sync is queued as. */
    private const BULK_SYNC = '\\local_shula\\task\\bulk_sync';

    /** @var string The task class a module event is sent as. */
    private const SEND_WEBHOOK = '\\local_shula\\task\\send_webhook';

    /**
     * Configures the plugin and the course recycle bin.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        // Moodle defers non-internal event observers until the surrounding
        // database transaction commits, and PHPUnit wraps each test in one --
        // so without this the observers under test never run.
        $this->preventResetByRollback();
        $this->setAdminUser();

        set_config('shula_institution_id', 'inst-uuid', 'local_shula');
        set_config('shula_lti_identifier', 'shula-ai.com', 'local_shula');
        set_config('coursebinenable', 1, 'tool_recyclebin');
        // The observers queue nothing until the endpoint is set too.
        set_config('shula_webhook_endpoint', 'https://shula.invalid/api/v1/webhook/moodle/', 'local_shula');
    }

    /**
     * An activity restored from the recycle bin queues one bulk sync.
     *
     * The restore fires no course_module_created, and course_restored fires for
     * whole-course restores only, so this event is the only sign of it.
     *
     * @return void
     */
    public function test_restoring_an_activity_from_the_bin_queues_one_bulk_sync(): void {
        global $DB;
        $course = $this->shula_course();
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        \core_courseformat\formatactions::cm($course->id)->delete($page->cmid);
        $DB->delete_records('task_adhoc');

        $this->restore_from_bin((int)$course->id);

        $this->assertSame([['courseid' => (int)$course->id]], $this->queued(self::BULK_SYNC));
    }

    /**
     * A restore in a course that does not use Shula names it to no one.
     *
     * @return void
     */
    public function test_restoring_from_the_bin_in_a_non_shula_course_queues_nothing(): void {
        global $DB;
        $course = $this->getDataGenerator()->create_course();
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        \core_courseformat\formatactions::cm($course->id)->delete($page->cmid);
        $DB->delete_records('task_adhoc');

        $this->restore_from_bin((int)$course->id);

        $this->assertSame([], $this->queued(self::BULK_SYNC));
    }

    /**
     * A bulk sync already pending covers the restore; none is stacked on it.
     *
     * @return void
     */
    public function test_a_pending_bulk_sync_is_not_stacked(): void {
        global $DB;
        $course = $this->shula_course();
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        \core_courseformat\formatactions::cm($course->id)->delete($page->cmid);
        $DB->delete_records('task_adhoc');
        $pending = new \local_shula\task\bulk_sync();
        $pending->set_custom_data(['courseid' => (int)$course->id]);
        \core\task\manager::queue_adhoc_task($pending);

        $this->restore_from_bin((int)$course->id);

        $this->assertCount(1, $this->queued(self::BULK_SYNC));
    }

    /**
     * Restoring the Shula tool itself makes the course Shula's again.
     *
     * Deleting the tool cached the course as not Shula-active; the restore
     * must look again, and the bulk sync it queues also ends Shula's deletion
     * grace for the course.
     *
     * @return void
     */
    public function test_restoring_the_shula_tool_from_the_bin_queues_a_bulk_sync(): void {
        global $DB;
        $course = $this->shula_course();
        $lticmid = (int)$DB->get_field(
            'course_modules',
            'id',
            ['course' => $course->id, 'module' => $DB->get_field('modules', 'id', ['name' => 'lti'])],
            MUST_EXIST
        );
        \core_courseformat\formatactions::cm($course->id)->delete($lticmid);
        $DB->delete_records('task_adhoc');

        $this->restore_from_bin((int)$course->id);

        $this->assertSame([['courseid' => (int)$course->id]], $this->queued(self::BULK_SYNC));
    }

    /**
     * A new section in a Shula course still queues its webhook.
     *
     * Pins the section observer across the removal of the restore guard,
     * which never ran: core sets neither flag it read.
     *
     * @return void
     */
    public function test_a_new_section_in_a_shula_course_still_queues_its_webhook(): void {
        global $DB;
        $course = $this->shula_course();
        $DB->delete_records('task_adhoc');

        $section = course_create_section($course->id);

        // Equal, not identical: the observer passes the event's course id on as
        // core gives it, a string or an int depending on the call path.
        $this->assertEquals([[
            'courseid'  => (int)$course->id,
            'sectionid' => (int)$section->id,
            'action'    => 'section_created',
        ]], $this->queued('\\local_shula\\task\\send_section_webhook'));
    }

    /**
     * An activity restored from a backup file into a Shula course queues one
     * bulk sync.
     *
     * The restore inserts the activity without firing course_module_created, and
     * course_restored fires for whole-course restores only.
     *
     * @return void
     */
    public function test_an_activity_restored_from_a_backup_file_queues_one_bulk_sync(): void {
        $course = $this->shula_course();
        $folder = $this->backup_to_folder(backup::TYPE_1ACTIVITY, (int)$this->other_course_page()->cmid);
        $this->clear_tasks();

        $this->restore_folder($folder, (int)$course->id);

        $this->assertSame([['courseid' => (int)$course->id]], $this->queued(self::BULK_SYNC));
    }

    /**
     * What a restore remembers about its courses is cleared when the next
     * restore starts, so it stays bounded in a long-lived process, and the
     * next restore checks the course again.
     *
     * @return void
     */
    public function test_each_restore_starts_with_a_clean_record(): void {
        global $CFG;
        require_once($CFG->dirroot . '/local/shula/backup/moodle2/restore_local_shula_plugin.class.php');
        $course = $this->shula_course();
        $other = $this->shula_course();
        $folder = $this->backup_to_folder(backup::TYPE_1ACTIVITY, (int)$this->other_course_page()->cmid);
        $synced = new \ReflectionProperty(\restore_local_shula_plugin::class, 'synced');

        $this->clear_tasks();
        $this->restore_folder($folder, (int)$course->id);
        $this->assertSame([(int)$course->id => true], $synced->getValue());

        // The first bulk sync ran; the next restore into another course
        // forgets the first restore's courses.
        $this->clear_tasks();
        $folder = $this->backup_to_folder(backup::TYPE_1ACTIVITY, (int)$this->other_course_page()->cmid);
        $this->restore_folder($folder, (int)$other->id);
        $this->assertSame([(int)$other->id => true], $synced->getValue());
        $this->assertSame([['courseid' => (int)$other->id]], $this->queued(self::BULK_SYNC));

        // A restore into the first course again checks it again.
        $this->clear_tasks();
        $folder = $this->backup_to_folder(backup::TYPE_1ACTIVITY, (int)$this->other_course_page()->cmid);
        $this->restore_folder($folder, (int)$course->id);
        $this->assertSame([(int)$course->id => true], $synced->getValue());
        $this->assertSame([['courseid' => (int)$course->id]], $this->queued(self::BULK_SYNC));
    }

    /**
     * Data under the plugin's own path, which no backup holds, restores
     * nothing and queues nothing.
     *
     * @return void
     */
    public function test_data_under_the_plugin_path_restores_nothing(): void {
        global $CFG;
        require_once($CFG->dirroot . '/local/shula/backup/moodle2/restore_local_shula_plugin.class.php');
        $this->clear_tasks();

        $plugin = (new \ReflectionClass(\restore_local_shula_plugin::class))->newInstanceWithoutConstructor();
        $this->assertNull($plugin->process_local_shula_module(['id' => 1]));

        $this->assertSame([], $this->queued(self::BULK_SYNC));
    }

    /**
     * The same restore run asynchronously, as the restore page runs it when
     * enableasyncbackup is on (core's default), queues one bulk sync.
     *
     * @return void
     */
    public function test_an_asynchronous_restore_queues_one_bulk_sync(): void {
        $course = $this->shula_course();
        $folder = $this->backup_to_folder(backup::TYPE_1ACTIVITY, (int)$this->other_course_page()->cmid);
        $this->clear_tasks();

        $this->restore_folder_async($folder, (int)$course->id);

        $this->assertSame([['courseid' => (int)$course->id]], $this->queued(self::BULK_SYNC));
    }

    /**
     * A section restored into a section that already exists queues one bulk
     * sync for all its activities.
     *
     * Core fires course_section_updated for the merge, and the section webhook
     * carries the section's activities, but it is queued before they are
     * restored; the bulk sync is queued after.
     *
     * @return void
     */
    public function test_a_section_restore_queues_one_bulk_sync_for_all_its_activities(): void {
        global $DB;
        $course = $this->shula_course();
        $other = $this->getDataGenerator()->create_course(['numsections' => 1]);
        $this->getDataGenerator()->create_module('page', ['course' => $other->id, 'section' => 1]);
        $this->getDataGenerator()->create_module('label', ['course' => $other->id, 'section' => 1]);
        $sectionid = (int)$DB->get_field('course_sections', 'id', ['course' => $other->id, 'section' => 1], MUST_EXIST);
        $folder = $this->backup_to_folder(backup::TYPE_1SECTION, $sectionid);
        $this->clear_tasks();

        $this->restore_folder($folder, (int)$course->id);

        $this->assertSame([['courseid' => (int)$course->id]], $this->queued(self::BULK_SYNC));
    }

    /**
     * Restoring the Shula tool itself into a course makes it Shula's.
     *
     * An earlier lookup in the same request found the course not Shula's, so the
     * check must look again.
     *
     * @return void
     */
    public function test_restoring_the_shula_tool_into_a_course_makes_it_shula_s(): void {
        global $DB;
        $source = $this->shula_course();
        $lticmid = (int)$DB->get_field(
            'course_modules',
            'id',
            ['course' => $source->id, 'module' => $DB->get_field('modules', 'id', ['name' => 'lti'])],
            MUST_EXIST
        );
        $folder = $this->backup_to_folder(backup::TYPE_1ACTIVITY, $lticmid);
        $course = $this->getDataGenerator()->create_course();
        $this->assertFalse($this->is_shula_active((int)$course->id));
        $this->clear_tasks();

        $this->restore_folder($folder, (int)$course->id);

        $this->assertSame([['courseid' => (int)$course->id]], $this->queued(self::BULK_SYNC));
    }

    /**
     * An activity restored into a course that does not use Shula is
     * reported to no one.
     *
     * @return void
     */
    public function test_an_activity_restored_into_a_course_without_shula_queues_nothing(): void {
        global $DB;
        $course = $this->getDataGenerator()->create_course();
        $folder = $this->backup_to_folder(backup::TYPE_1ACTIVITY, (int)$this->other_course_page()->cmid);
        $this->clear_tasks();

        $this->restore_folder($folder, (int)$course->id);

        $this->assertSame(0, $DB->count_records_select(
            'task_adhoc',
            $DB->sql_like('classname', ':cls'),
            ['cls' => '%local_shula%']
        ));
    }

    /**
     * A whole-course restore queues only course_restored's bulk sync.
     *
     * Core calls the restore hook for every activity of a course restore too.
     *
     * @return void
     */
    public function test_a_course_restore_queues_only_its_own_bulk_sync(): void {
        $course = $this->shula_course();
        $other = $this->getDataGenerator()->create_course();
        $this->getDataGenerator()->create_module('page', ['course' => $other->id]);
        $folder = $this->backup_to_folder(backup::TYPE_1COURSE, (int)$other->id);
        $this->clear_tasks();

        $this->restore_folder($folder, (int)$course->id);

        $this->assertCount(1, $this->queued(self::BULK_SYNC));
    }

    /**
     * Duplicate queues no bulk sync; its copy is announced as a new activity.
     *
     * Duplicate is an import-mode backup and restore of one activity, which core
     * follows with course_module_created.
     *
     * @return void
     */
    public function test_duplicate_queues_no_bulk_sync(): void {
        $course = $this->shula_course();
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $this->clear_tasks();

        \core_courseformat\formatactions::cm($course->id)->duplicate($page->cmid);

        $this->assertSame([], $this->queued(self::BULK_SYNC));
        $events = array_column($this->queued(self::SEND_WEBHOOK), 'event_type');
        $this->assertContains('file_created', $events);
    }

    /**
     * Creates a course with a Shula LTI activity in it.
     *
     * @return \stdClass The course record.
     */
    private function shula_course(): \stdClass {
        $course = $this->getDataGenerator()->create_course();
        $this->getDataGenerator()->create_module('lti', [
            'course'  => $course->id,
            'toolurl' => 'https://shula-ai.com/lti/launch',
        ]);
        return $course;
    }

    /**
     * Restores the course recycle bin's only item, with its output captured.
     *
     * @param int $courseid The course whose bin holds the item.
     * @return void
     */
    private function restore_from_bin(int $courseid): void {
        $bin = new \tool_recyclebin\course_bin($courseid);
        $items = $bin->get_items();
        $this->assertCount(1, $items, 'The bin must hold exactly the deleted activity.');

        ob_start();
        try {
            $bin->restore_item(reset($items));
        } finally {
            ob_end_clean();
        }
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
     * Empties the adhoc task queue, so a test sees only what its restore queues.
     *
     * @return void
     */
    private function clear_tasks(): void {
        global $DB;
        $DB->delete_records('task_adhoc');
    }

    /**
     * Creates a page in a course that does not use Shula, to be backed up.
     *
     * @return \stdClass The page, with its cmid.
     */
    private function other_course_page(): \stdClass {
        $other = $this->getDataGenerator()->create_course();
        return $this->getDataGenerator()->create_module('page', ['course' => $other->id]);
    }

    /**
     * Asks the observer whether a course uses Shula, read afresh each call.
     *
     * @param int $courseid The course id.
     * @return bool The observer's answer.
     */
    private function is_shula_active(int $courseid): bool {
        $method = new \ReflectionMethod(observer::class, 'is_shula_active_in_course');
        return $method->invoke(null, $courseid);
    }

    /**
     * Backs one item up to a file, as the backup page does, and unpacks it for
     * a restore.
     *
     * @param string $type The backup type.
     * @param int    $id   The course, section or course module id.
     * @return string The unpacked backup's folder under the backup temp directory.
     */
    private function backup_to_folder(string $type, int $id): string {
        global $USER;

        $bc = new backup_controller(
            $type,
            $id,
            backup::FORMAT_MOODLE,
            backup::INTERACTIVE_NO,
            backup::MODE_GENERAL,
            $USER->id
        );
        $bc->execute_plan();
        $file = $bc->get_results()['backup_destination'];
        $bc->destroy();

        $folder = 'local_shula_' . random_string(10);
        $file->extract_to_pathname(get_file_packer('application/vnd.moodle.backup'), make_backup_temp_directory($folder));
        return $folder;
    }

    /**
     * Restores an unpacked backup into an existing course, adding to it, with
     * its output captured.
     *
     * @param string $folder   The unpacked backup's folder.
     * @param int    $courseid The course to restore into.
     * @return void
     */
    private function restore_folder(string $folder, int $courseid): void {
        global $USER;

        $rc = new restore_controller(
            $folder,
            $courseid,
            backup::INTERACTIVE_NO,
            backup::MODE_GENERAL,
            $USER->id,
            backup::TARGET_EXISTING_ADDING
        );
        ob_start();
        try {
            $rc->execute_precheck();
            $rc->execute_plan();
        } finally {
            ob_end_clean();
            $rc->destroy();
        }
    }

    /**
     * Restores an unpacked backup as the restore page does when backups run
     * asynchronously: the saved controller is run by asynchronous_restore_task.
     *
     * @param string $folder   The unpacked backup's folder.
     * @param int    $courseid The course to restore into.
     * @return void
     */
    private function restore_folder_async(string $folder, int $courseid): void {
        global $DB, $USER;

        $rc = new restore_controller(
            $folder,
            $courseid,
            backup::INTERACTIVE_NO,
            backup::MODE_ASYNC,
            $USER->id,
            backup::TARGET_EXISTING_ADDING
        );
        $rc->execute_precheck();
        $restoreid = $rc->get_restoreid();
        $rc->destroy();

        $task = new \core\task\asynchronous_restore_task();
        $task->set_custom_data(['backupid' => $restoreid]);
        ob_start();
        try {
            $task->execute();
        } finally {
            ob_end_clean();
        }
        $this->assertEquals(
            backup::STATUS_FINISHED_OK,
            $DB->get_field('backup_controllers', 'status', ['backupid' => $restoreid]),
            'The restore must finish.'
        );
    }
}
