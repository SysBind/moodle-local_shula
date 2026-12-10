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
 * Tests for the category menu item and the activity settings section.
 *
 * @package    local_shula
 * @category   test
 * @copyright  2026 Avi Levy <avi@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula;

use advanced_testcase;
use local_shula\service\category_state;
use local_shula\service\payload_builder;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/local/shula/lib.php');
require_once($CFG->dirroot . '/course/moodleform_mod.php');

/**
 * Class navigation_test
 */
#[\PHPUnit\Framework\Attributes\CoversFunction('local_shula_extend_navigation_category_settings')]
#[\PHPUnit\Framework\Attributes\CoversFunction('local_shula_coursemodule_standard_elements')]
#[\PHPUnit\Framework\Attributes\CoversFunction('local_shula_coursemodule_edit_post_actions')]
#[\PHPUnit\Framework\Attributes\Group('local_shula')]
final class navigation_test extends advanced_testcase {
    /** @var \core_course_category A category where Shula AI is on. */
    private $category;

    /** @var \stdClass A course in it. */
    private $course;

    /**
     * Creates a category where Shula AI is on, with a course.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        category_state::reset_caches();
        $this->category = $this->getDataGenerator()->create_category();
        $this->course = $this->getDataGenerator()->create_course(['category' => $this->category->id]);
        category_state::set_explicit($this->category->id, true);
    }

    /**
     * A category manager gets "Shula AI" in the category's More menu.
     *
     * @return void
     */
    public function test_a_category_manager_gets_the_menu_item(): void {
        $this->setAdminUser();
        $context = \context_coursecat::instance($this->category->id);
        $node = \navigation_node::create('root');

        local_shula_extend_navigation_category_settings($node, $context);

        $item = $node->get('local_shula_categorystate');
        $this->assertNotFalse($item);
        $this->assertSame(get_string('categorystate', 'local_shula'), $item->text);
        $this->assertSame(\navigation_node::TYPE_SETTING, $item->type);
        $this->assertEquals(
            new \moodle_url('/local/shula/category.php', ['id' => $this->category->id]),
            $item->action
        );
    }

    /**
     * Anyone else does not: a teacher, or a manager of a sibling category.
     *
     * @return void
     */
    public function test_others_do_not_get_the_menu_item(): void {
        global $DB;
        $user = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $this->setUser($user);
        $node = \navigation_node::create('root');
        local_shula_extend_navigation_category_settings($node, \context_coursecat::instance($this->category->id));
        $this->assertFalse($node->get('local_shula_categorystate'));

        // A manager of a sibling category gets the item there, and not here.
        $sibling = $this->getDataGenerator()->create_category();
        $manager = $this->getDataGenerator()->create_user();
        $roleid = (int)$DB->get_field('role', 'id', ['shortname' => 'manager'], MUST_EXIST);
        role_assign($roleid, $manager->id, \context_coursecat::instance($sibling->id));
        $this->setUser($manager);
        $node = \navigation_node::create('root');
        local_shula_extend_navigation_category_settings($node, \context_coursecat::instance($sibling->id));
        $this->assertNotFalse($node->get('local_shula_categorystate'));
        $node = \navigation_node::create('root');
        local_shula_extend_navigation_category_settings($node, \context_coursecat::instance($this->category->id));
        $this->assertFalse($node->get('local_shula_categorystate'));
    }

    /**
     * A supported activity in a course where Shula AI is on gets the section,
     * with its exclusion.
     *
     * @return void
     */
    public function test_a_supported_activity_gets_the_section(): void {
        $this->setAdminUser();
        $page = $this->getDataGenerator()->create_module('page', ['course' => $this->course->id]);
        category_state::set_cm_excluded($page->cmid, true);

        $mform = $this->section('page', $page->cmid);
        $this->assertTrue($mform->elementExists('local_shula_header'));
        $this->assertEquals(1, $mform->getElement('local_shula_exclude')->getValue());

        // A new activity: no course module yet.
        $mform = $this->section('label', null);
        $this->assertEquals(0, $mform->getElement('local_shula_exclude')->getValue());
    }

    /**
     * No section for an unsupported type, a course where Shula AI is off, or
     * a user who cannot manage activities.
     *
     * @return void
     */
    public function test_no_section_when_it_does_not_apply(): void {
        $this->setAdminUser();
        $this->assertFalse($this->section('lti', null)->elementExists('local_shula_exclude'));

        category_state::set_course_override($this->course->id, false);
        $this->assertFalse($this->section('page', null)->elementExists('local_shula_exclude'));
        category_state::set_course_override($this->course->id, null);

        $user = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->setUser($user);
        $this->assertFalse($this->section('page', null)->elementExists('local_shula_exclude'));
    }

    /**
     * Saving the section excludes and includes the activity, and logs it.
     *
     * @return void
     */
    public function test_saving_the_section(): void {
        $this->setAdminUser();
        $page = $this->getDataGenerator()->create_module('page', ['course' => $this->course->id]);
        $sink = $this->redirectEvents();
        $data = (object)['coursemodule' => $page->cmid, 'modulename' => 'page', 'local_shula_exclude' => 1];

        $this->assertSame($data, local_shula_coursemodule_edit_post_actions($data, $this->course));
        $this->assertTrue(category_state::is_cm_excluded($page->cmid));
        // Saved again unchanged: nothing to log.
        local_shula_coursemodule_edit_post_actions($data, $this->course);
        $data->local_shula_exclude = 0;
        local_shula_coursemodule_edit_post_actions($data, $this->course);
        $this->assertFalse(category_state::is_cm_excluded($page->cmid));

        $events = $sink->get_events();
        $this->assertCount(2, $events);
        $this->assertInstanceOf(event\activity_exclusion_added::class, $events[0]);
        $this->assertInstanceOf(event\activity_exclusion_removed::class, $events[1]);
        $this->assertSame(['modname' => 'page'], $events[0]->other);
        $this->assertSame((int)$page->cmid, (int)$events[0]->objectid);
    }

    /**
     * A field sent where the section was not shown is ignored.
     *
     * @return void
     */
    public function test_a_field_sent_without_the_section_is_ignored(): void {
        $this->setAdminUser();
        $page = $this->getDataGenerator()->create_module('page', ['course' => $this->course->id]);
        $lti = $this->getDataGenerator()->create_module('lti', ['course' => $this->course->id]);

        local_shula_coursemodule_edit_post_actions((object)['coursemodule' => $page->cmid, 'modulename' => 'page'], $this->course);
        local_shula_coursemodule_edit_post_actions((object)['modulename' => 'page', 'local_shula_exclude' => 1], $this->course);
        local_shula_coursemodule_edit_post_actions(
            (object)['coursemodule' => $lti->cmid, 'modulename' => 'lti', 'local_shula_exclude' => 1],
            $this->course
        );
        $this->assertFalse(category_state::is_cm_excluded($lti->cmid));

        category_state::set_course_override($this->course->id, false);
        $data = (object)['coursemodule' => $page->cmid, 'modulename' => 'page', 'local_shula_exclude' => 1];
        local_shula_coursemodule_edit_post_actions($data, $this->course);
        $this->assertFalse(category_state::is_cm_excluded($page->cmid));
        category_state::set_course_override($this->course->id, null);

        $user = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->setUser($user);
        local_shula_coursemodule_edit_post_actions($data, $this->course);
        $this->assertFalse(category_state::is_cm_excluded($page->cmid));
    }

    /**
     * The activity types, each with whether it gets the section: the twelve
     * supported types do, and others, such as lti, h5pactivity and glossary, do not.
     *
     * @return array[] The cases: the type, and whether it gets the section.
     */
    public static function activity_types(): array {
        $cases = [];
        foreach (payload_builder::SUPPORTED_MODNAMES as $modname) {
            $cases[$modname] = [$modname, true];
        }
        foreach (['lti', 'h5pactivity', 'glossary'] as $modname) {
            $cases[$modname] = [$modname, false];
        }
        return $cases;
    }

    /**
     * Each supported type gets the section and saves its exclusion; the other
     * types get neither.
     *
     * @param string $modname  The activity type.
     * @param bool   $expected Whether it gets the section.
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('activity_types')]
    public function test_the_section_is_offered_for_the_supported_types(string $modname, bool $expected): void {
        $this->setAdminUser();
        $cm = $this->getDataGenerator()->create_module($modname, ['course' => $this->course->id]);

        $this->assertSame($expected, $this->section($modname, null)->elementExists('local_shula_exclude'));
        $this->assertSame($expected, $this->section($modname, (int)$cm->cmid)->elementExists('local_shula_exclude'));

        $data = (object)['coursemodule' => $cm->cmid, 'modulename' => $modname, 'local_shula_exclude' => 1];
        local_shula_coursemodule_edit_post_actions($data, $this->course);
        $this->assertSame($expected, category_state::is_cm_excluded((int)$cm->cmid));
        if ($expected) {
            $this->assertEquals(1, $this->section($modname, (int)$cm->cmid)->getElement('local_shula_exclude')->getValue());
        }
    }

    /**
     * The section is hidden when the course's category is off, and when no
     * category above the course has a setting (the default, off).
     *
     * @return void
     */
    public function test_no_section_when_the_category_is_off_or_at_the_default(): void {
        $this->setAdminUser();
        $page = $this->getDataGenerator()->create_module('page', ['course' => $this->course->id]);
        $this->assertTrue($this->section('page', (int)$page->cmid)->elementExists('local_shula_exclude'));

        category_state::set_explicit($this->category->id, false);
        $this->assertFalse($this->section('page', null)->elementExists('local_shula_exclude'));
        $this->assertFalse($this->section('page', (int)$page->cmid)->elementExists('local_shula_exclude'));

        category_state::set_explicit($this->category->id, null);
        $this->assertNull(category_state::get_source((int)$this->category->id));
        $this->assertFalse($this->section('page', null)->elementExists('local_shula_exclude'));
        $this->assertFalse($this->section('page', (int)$page->cmid)->elementExists('local_shula_exclude'));
    }

    /**
     * Runs the activity form callback against a stand-in form.
     *
     * @param string   $modname The activity type.
     * @param int|null $cmid    The course module, or null for a new activity.
     * @return \MoodleQuickForm The QuickForm the callback extended.
     */
    private function section(string $modname, ?int $cmid): \MoodleQuickForm {
        $formwrapper = $this->createMock(\moodleform_mod::class);
        $formwrapper->method('get_current')->willReturn((object)['modulename' => $modname]);
        $formwrapper->method('get_course')->willReturn($this->course);
        $formwrapper->method('get_coursemodule')->willReturn($cmid ? get_coursemodule_from_id('', $cmid) : null);
        $mform = new \MoodleQuickForm('test', 'post', '');
        local_shula_coursemodule_standard_elements($formwrapper, $mform);
        return $mform;
    }
}
