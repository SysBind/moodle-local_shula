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
use local_shula\service\course_registry;
use local_shula\service\payload_builder;
use restore_controller;
use restore_dbops;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
require_once($CFG->dirroot . '/local/shula/backup/moodle2/restore_local_shula_plugin.class.php');

/**
 * Class restore_test
 *
 * @group local_shula
 * @covers \local_shula\observer
 * @covers \restore_local_shula_plugin
 */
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
        course_delete_module($page->cmid);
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
        course_delete_module($page->cmid);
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
        course_delete_module($page->cmid);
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
     * The course stopped using Shula when the tool was deleted. The restore
     * brings the tool back, and the bulk sync it queues also ends Shula's
     * deletion grace for the course.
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
        course_delete_module($lticmid);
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
     * A Shula course restored as a new course queues one bulk sync of it.
     *
     * The restore creates the sections first, and each one fires a section
     * event while the course has no activity yet, the Shula tool included.
     * course_restored fires once everything is restored, and must ask then.
     *
     * @return void
     */
    public function test_a_shula_course_restored_as_a_new_course_queues_one_bulk_sync(): void {
        $source = $this->shula_course_with_page();
        $folder = $this->backup_to_folder(backup::TYPE_1COURSE, (int)$source->id);
        $newid = (int)restore_dbops::create_new_course('Restored', 'restored', $source->category);
        $this->clear_tasks();

        $this->restore_folder($folder, $newid, backup::TARGET_NEW_COURSE);

        $this->assertTrue($this->is_shula_active($newid), 'The new course must have the Shula tool.');
        $this->assertSame([['courseid' => $newid]], $this->queued(self::BULK_SYNC));
    }

    /**
     * A Shula course restored into a course without the tool queues one bulk
     * sync of that course.
     *
     * @return void
     */
    public function test_a_shula_course_restored_into_a_course_without_the_tool_queues_one_bulk_sync(): void {
        $folder = $this->backup_to_folder(backup::TYPE_1COURSE, (int)$this->shula_course_with_page()->id);
        $target = $this->getDataGenerator()->create_course();
        $this->clear_tasks();

        $this->restore_folder($folder, (int)$target->id);

        $this->assertSame([['courseid' => (int)$target->id]], $this->queued(self::BULK_SYNC));
    }

    /**
     * The same restore run asynchronously, in cron, queues one bulk sync.
     *
     * @return void
     */
    public function test_a_shula_course_restored_asynchronously_queues_one_bulk_sync(): void {
        $folder = $this->backup_to_folder(backup::TYPE_1COURSE, (int)$this->shula_course_with_page()->id);
        $target = $this->getDataGenerator()->create_course();
        $this->clear_tasks();

        $this->restore_folder_async($folder, (int)$target->id);

        $this->assertSame([['courseid' => (int)$target->id]], $this->queued(self::BULK_SYNC));
    }

    /**
     * A Shula course imported into a course without the tool queues one bulk
     * sync of that course.
     *
     * An import is a whole-course backup and restore in import mode, which the
     * restore hook leaves to course_restored.
     *
     * @return void
     */
    public function test_a_shula_course_imported_into_a_course_without_the_tool_queues_one_bulk_sync(): void {
        global $USER;

        $source = $this->shula_course_with_page();
        $target = $this->getDataGenerator()->create_course();
        $bc = new backup_controller(
            backup::TYPE_1COURSE,
            $source->id,
            backup::FORMAT_MOODLE,
            backup::INTERACTIVE_NO,
            backup::MODE_IMPORT,
            $USER->id
        );
        $backupid = $bc->get_backupid();
        $bc->execute_plan();
        $bc->destroy();
        $this->clear_tasks();

        $this->restore_folder($backupid, (int)$target->id, backup::TARGET_EXISTING_ADDING, backup::MODE_IMPORT);

        $this->assertSame([['courseid' => (int)$target->id]], $this->queued(self::BULK_SYNC));
    }

    /**
     * A copy of a Shula course queues one bulk sync of the copy.
     *
     * A course copy is a backup and a restore as a new course, run by one
     * adhoc task in cron.
     *
     * @return void
     */
    public function test_a_copy_of_a_shula_course_queues_one_bulk_sync_of_the_copy(): void {
        global $DB;

        $source = $this->shula_course_with_page();
        $this->clear_tasks();

        \copy_helper::create_copy(\copy_helper::process_formdata((object)[
            'courseid'  => $source->id,
            'fullname'  => 'Copy of the Shula course',
            'shortname' => 'shulacopy',
            'category'  => $source->category,
            'visible'   => 1,
            'startdate' => 0,
            'enddate'   => 0,
            'idnumber'  => '',
            'userdata'  => 0,
        ]));
        $copytasks = \core\task\manager::get_adhoc_tasks('\\core\\task\\asynchronous_copy_task');
        $this->assertCount(1, $copytasks, 'The copy must be queued as one task.');
        ob_start();
        try {
            reset($copytasks)->execute();
        } finally {
            ob_end_clean();
        }

        $copyid = (int)$DB->get_field('course', 'id', ['shortname' => 'shulacopy'], MUST_EXIST);
        $this->assertTrue($this->is_shula_active($copyid), 'The copy must have the Shula tool.');
        $this->assertSame([['courseid' => $copyid]], $this->queued(self::BULK_SYNC));
    }

    /**
     * A restore that first deletes a Shula course's contents queues one bulk
     * sync.
     *
     * Core deletes the old activities and sections without an event for any of
     * them, so the bulk sync is also how Shula learns they are gone.
     *
     * @return void
     */
    public function test_a_restore_that_replaces_a_shula_course_s_contents_queues_one_bulk_sync(): void {
        global $DB;

        $folder = $this->backup_to_folder(backup::TYPE_1COURSE, (int)$this->shula_course_with_page()->id);
        $target = $this->shula_course_with_page();
        // Shula knows the course, and the restore brings the tool back, so no
        // notice that the course stopped using Shula may go out either.
        course_registry::remember((int)$target->id);
        $oldcmids = $DB->get_fieldset_select('course_modules', 'id', 'course = ?', [$target->id]);
        $this->clear_tasks();

        $this->restore_folder($folder, (int)$target->id, backup::TARGET_EXISTING_DELETING);

        $newcmids = $DB->get_fieldset_select('course_modules', 'id', 'course = ?', [$target->id]);
        $this->assertNotEmpty($newcmids);
        $this->assertSame([], array_intersect($oldcmids, $newcmids), 'The restore must replace every activity.');
        $this->assertSame([['courseid' => (int)$target->id]], $this->queued(self::BULK_SYNC));
        $this->assertSame([], $this->queued(self::SEND_WEBHOOK), 'No activity is reported one by one.');
    }

    /**
     * A restore that deletes a known course's contents and brings no Shula
     * tool back queues one notice that the course stopped using Shula.
     *
     * Core deletes the old activities without an event for any of them, the
     * Shula tool included, so nothing else tells Shula. The notice is the one
     * that deleting the tool by hand queues.
     *
     * @dataProvider deleting_targets
     * @param int $target The restore target.
     * @return void
     */
    public function test_a_restore_that_removes_the_tool_from_a_known_course_queues_one_notice(int $target): void {
        global $DB;

        $folder = $this->backup_to_folder(backup::TYPE_1COURSE, (int)$this->course_with_page()->id);
        $course = $this->shula_course_with_page();
        course_registry::remember((int)$course->id);
        $this->clear_tasks();

        $this->restore_folder($folder, (int)$course->id, $target);

        $this->assertFalse($this->is_shula_active((int)$course->id), 'The restore must remove the Shula tool.');
        $record = $DB->get_record('course', ['id' => $course->id], '*', MUST_EXIST);
        $this->assertSame([[
            'event_type'  => 'lti_tool_deleted',
            'courseid'    => (int)$course->id,
            'cmid'        => null,
            'modname'     => 'lti',
            'course_item' => json_decode(json_encode(payload_builder::build_course_item($record)), true),
        ]], $this->queued(self::SEND_WEBHOOK));
        $this->assertSame([], $this->queued(self::BULK_SYNC));
    }

    /**
     * The two restore targets that delete the course's contents first.
     *
     * @return array[] One restore target per case.
     */
    public static function deleting_targets(): array {
        return [
            'into an existing course' => [backup::TARGET_EXISTING_DELETING],
            'into the current course' => [backup::TARGET_CURRENT_DELETING],
        ];
    }

    /**
     * The same restore run asynchronously, in cron, queues the notice.
     *
     * @return void
     */
    public function test_a_restore_that_removes_the_tool_asynchronously_queues_one_notice(): void {
        $folder = $this->backup_to_folder(backup::TYPE_1COURSE, (int)$this->course_with_page()->id);
        $course = $this->shula_course_with_page();
        course_registry::remember((int)$course->id);
        $this->clear_tasks();

        $this->restore_folder_async($folder, (int)$course->id, backup::TARGET_EXISTING_DELETING);

        $this->assertFalse($this->is_shula_active((int)$course->id), 'The restore must remove the Shula tool.');
        $this->assertSame(['lti_tool_deleted'], array_column($this->queued(self::SEND_WEBHOOK), 'event_type'));
        $this->assertSame([], $this->queued(self::BULK_SYNC));
    }

    /**
     * The same restore of a course Shula never accepted data for names the
     * course to no one.
     *
     * @return void
     */
    public function test_a_restore_that_removes_the_tool_from_an_unknown_course_queues_nothing(): void {
        $folder = $this->backup_to_folder(backup::TYPE_1COURSE, (int)$this->course_with_page()->id);
        $course = $this->shula_course_with_page();
        $this->clear_tasks();

        $this->restore_folder($folder, (int)$course->id, backup::TARGET_EXISTING_DELETING);

        $this->assertFalse($this->is_shula_active((int)$course->id), 'The restore must remove the Shula tool.');
        $this->assertSame(0, $this->count_plugin_tasks());
    }

    /**
     * A restore that only adds to a known course without the tool queues
     * nothing.
     *
     * The course lost its tool earlier, and Shula heard of it then. Only a
     * restore that deletes the course's contents can remove the tool.
     *
     * @return void
     */
    public function test_a_restore_that_adds_to_a_known_course_without_the_tool_queues_nothing(): void {
        $folder = $this->backup_to_folder(backup::TYPE_1COURSE, (int)$this->course_with_page()->id);
        $course = $this->course_with_page();
        course_registry::remember((int)$course->id);
        $this->clear_tasks();

        $this->restore_folder($folder, (int)$course->id);

        $this->assertSame(0, $this->count_plugin_tasks());
    }

    /**
     * A course restored as a new course without the Shula tool is reported to
     * no one.
     *
     * @return void
     */
    public function test_a_course_without_the_tool_restored_as_a_new_course_queues_nothing(): void {
        global $DB;

        $source = $this->getDataGenerator()->create_course(['numsections' => 2]);
        $this->getDataGenerator()->create_module('page', ['course' => $source->id, 'section' => 1]);
        $folder = $this->backup_to_folder(backup::TYPE_1COURSE, (int)$source->id);
        $newid = (int)restore_dbops::create_new_course('Restored', 'restored', $source->category);
        $this->clear_tasks();

        $this->restore_folder($folder, $newid, backup::TARGET_NEW_COURSE);

        $this->assertSame(0, $DB->count_records_select(
            'task_adhoc',
            $DB->sql_like('classname', ':cls'),
            ['cls' => '%local_shula%']
        ));
    }

    /**
     * A bulk sync that is already running does not cover a restore.
     *
     * It read the course before the restore added to it. Only a bulk sync
     * that has not started will send what the restore added.
     *
     * @return void
     */
    public function test_a_running_bulk_sync_does_not_cover_a_restore(): void {
        global $DB;

        $course = $this->shula_course();
        $folder = $this->backup_to_folder(backup::TYPE_1ACTIVITY, (int)$this->other_course_page()->cmid);
        $this->clear_tasks();
        $running = new \local_shula\task\bulk_sync();
        $running->set_custom_data(['courseid' => (int)$course->id]);
        $runningid = \core\task\manager::queue_adhoc_task($running);
        $DB->set_field('task_adhoc', 'timestarted', time(), ['id' => $runningid]);

        $this->restore_folder($folder, (int)$course->id);

        $this->assertCount(2, $this->queued(self::BULK_SYNC));
        $this->assertSame(1, $DB->count_records_select(
            'task_adhoc',
            'classname = :cls AND timestarted IS NULL',
            ['cls' => self::BULK_SYNC]
        ), 'One bulk sync that has not started must be left to send the restored activity.');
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

        duplicate_module(get_course($course->id), get_fast_modinfo($course->id)->get_cm($page->cmid));

        $this->assertSame([], $this->queued(self::BULK_SYNC));
        $events = array_column($this->queued(self::SEND_WEBHOOK), 'event_type');
        $this->assertContains('file_created', $events);
    }

    /**
     * Processing the plugin's module path element is a no-op because the plugin
     * backs nothing up.
     *
     * @return void
     */
    public function test_process_local_shula_module_is_a_no_op(): void {
        global $DB;

        $this->clear_tasks();
        $plugin = (new \ReflectionClass(\restore_local_shula_plugin::class))->newInstanceWithoutConstructor();
        $writes = $DB->perf_get_writes();

        $result = $plugin->process_local_shula_module([]);

        $this->assertNull($result);
        $this->assertSame($writes, $DB->perf_get_writes());
        $this->assertSame(0, $this->count_plugin_tasks());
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
     * Creates a course with a Shula LTI activity and a page in section 1.
     *
     * @return \stdClass The course record.
     */
    private function shula_course_with_page(): \stdClass {
        $course = $this->shula_course();
        $this->getDataGenerator()->create_module('page', ['course' => $course->id, 'section' => 1]);
        return $course;
    }

    /**
     * Creates a course without the Shula tool, with a page in section 1.
     *
     * @return \stdClass The course record.
     */
    private function course_with_page(): \stdClass {
        $course = $this->getDataGenerator()->create_course();
        $this->getDataGenerator()->create_module('page', ['course' => $course->id, 'section' => 1]);
        return $course;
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
     * Restores an unpacked backup into a course, with its output captured.
     *
     * @param string $folder   The unpacked backup's folder.
     * @param int    $courseid The course to restore into.
     * @param int    $target   The restore target; by default, adding to an
     *                         existing course.
     * @param int    $mode     The restore mode; by default, a restore from a
     *                         backup file.
     * @return void
     */
    private function restore_folder(
        string $folder,
        int $courseid,
        int $target = backup::TARGET_EXISTING_ADDING,
        int $mode = backup::MODE_GENERAL
    ): void {
        global $USER;

        $rc = new restore_controller($folder, $courseid, backup::INTERACTIVE_NO, $mode, $USER->id, $target);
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
     * @param int    $target   The restore target; by default, adding to an
     *                         existing course.
     * @return void
     */
    private function restore_folder_async(
        string $folder,
        int $courseid,
        int $target = backup::TARGET_EXISTING_ADDING
    ): void {
        global $DB, $USER;

        $rc = new restore_controller(
            $folder,
            $courseid,
            backup::INTERACTIVE_NO,
            backup::MODE_ASYNC,
            $USER->id,
            $target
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
