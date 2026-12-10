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
 * Tests for the "Shula AI" section of the course settings form.
 *
 * The form is core's course_edit_form, built and submitted as course/edit.php
 * does, so the hook dispatch is core's own.
 *
 * @package    local_shula
 * @category   test
 * @copyright  2026 Avi Levy <avi@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula;

use advanced_testcase;
use local_shula\hook\course_form;
use local_shula\service\category_state;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->dirroot . '/course/edit_form.php');

/**
 * Class course_override_test
 */
#[\PHPUnit\Framework\Attributes\CoversClass(course_form::class)]
#[\PHPUnit\Framework\Attributes\Group('local_shula')]
final class course_override_test extends advanced_testcase {
    /** @var string The state message task. */
    private const STATE = '\\local_shula\\task\\send_course_state';

    /** @var \core_course_category A category where Shula AI is on. */
    private $on;

    /** @var \core_course_category A category where Shula AI is off. */
    private $off;

    /**
     * Configures the plugin and two categories.
     *
     * @return void
     */
    protected function setUp(): void {
        global $PAGE;
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $PAGE->set_url('/course/edit.php');
        category_state::reset_caches();
        set_config('shula_institution_id', 'inst-test', 'local_shula');
        set_config('shula_lti_identifier', 'shula-ai.com', 'local_shula');
        $this->on = $this->getDataGenerator()->create_category();
        $this->off = $this->getDataGenerator()->create_category();
        category_state::set_explicit($this->on->id, true);
        category_state::set_explicit($this->off->id, false);
    }

    /**
     * The section is in the form, with the course's setting, for a user who
     * can update the course.
     *
     * @return void
     */
    public function test_the_section_shows_the_course_setting(): void {
        $course = $this->getDataGenerator()->create_course(['category' => $this->on->id]);
        $mform = $this->mform($this->form($course));
        $this->assertTrue($mform->elementExists('local_shula_header'));
        $this->assertTrue($mform->elementExists(course_form::FIELD));
        $this->assertEquals(0, $mform->getElement(course_form::FIELD)->getValue());
        $this->assertFalse($mform->elementExists(course_form::NOTE), 'The note is only for a category that is off.');
        $this->assertFalse($mform->getElement(course_form::FIELD)->isFrozen());

        category_state::set_course_override($course->id, false);
        $mform = $this->mform($this->form($course));
        $this->assertEquals(1, $mform->getElement(course_form::FIELD)->getValue());
    }

    /**
     * In a category that is off, the section is read-only and says why.
     *
     * @return void
     */
    public function test_the_section_is_read_only_when_the_category_is_off(): void {
        $course = $this->getDataGenerator()->create_course(['category' => $this->off->id]);
        $sink = $this->redirectEvents();
        $mform = $this->mform($this->form($course));

        $this->assertTrue($mform->getElement(course_form::FIELD)->isFrozen());
        $this->assertTrue($mform->elementExists(course_form::NOTE));
        $viewed = array_values(array_filter($sink->get_events(), fn($e) => $e instanceof event\course_setting_viewed));
        $this->assertCount(1, $viewed);
        $this->assertFalse($viewed[0]->other['editable']);
        $this->assertSame((int)$course->id, (int)$viewed[0]->objectid);
    }

    /**
     * A new course gets the section from its category, and no view is logged.
     *
     * @return void
     */
    public function test_a_new_course_form(): void {
        $sink = $this->redirectEvents();
        $mform = $this->mform($this->form(null, $this->off));
        $this->assertTrue($mform->getElement(course_form::FIELD)->isFrozen());
        $this->assertSame([], array_filter($sink->get_events(), fn($e) => $e instanceof event\course_setting_viewed));
    }

    /**
     * A user who cannot update the course does not get the section.
     *
     * @return void
     */
    public function test_no_section_without_the_capability(): void {
        $course = $this->getDataGenerator()->create_course(['category' => $this->on->id]);
        $user = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($user);
        $mform = $this->mform($this->form($course));
        $this->assertFalse($mform->elementExists(course_form::FIELD));
    }

    /**
     * Without a category element the form's own context decides.
     *
     * @return void
     */
    public function test_the_context_decides_without_a_category_element(): void {
        $course = $this->getDataGenerator()->create_course(['category' => $this->off->id]);
        $form = $this->form($course, null, false);
        $mform = $this->mform($form);
        $mform->removeElement('category');

        \core\di::get(\core\hook\manager::class)->dispatch(new \core_course\hook\after_form_definition_after_data($form, $mform));

        $this->assertTrue($mform->getElement(course_form::FIELD)->isFrozen());
    }

    /**
     * A disable the category does not allow is refused, unless it is the
     * course's existing setting.
     *
     * @return void
     */
    public function test_the_validation(): void {
        $course = $this->getDataGenerator()->create_course(['category' => $this->off->id]);
        $form = $this->form($course);
        $base = (array)get_course($course->id);
        unset($base['id']);

        $error = [course_form::FIELD => get_string('coursestate_notallowed', 'local_shula')];
        $this->assertSame($error, array_intersect_key(
            $form->validation(['id' => $course->id, course_form::FIELD => 1] + $base, []),
            $error
        ));
        // A category as the autocomplete sends it.
        $this->assertSame($error, array_intersect_key(
            $form->validation(['id' => $course->id, course_form::FIELD => 1, 'category' => [$this->off->id]] + $base, []),
            $error
        ));
        // In a category that is on, it is allowed.
        $this->assertSame([], array_intersect_key(
            $form->validation(['id' => $course->id, course_form::FIELD => 1, 'category' => $this->on->id] + $base, []),
            $error
        ));
        // Unticked is always allowed.
        $this->assertSame([], array_intersect_key(
            $form->validation(['id' => $course->id, course_form::FIELD => 0] + $base, []),
            $error
        ));

        // The course's own existing disable can be resubmitted.
        category_state::set_course_override($course->id, false);
        $this->assertSame([], array_intersect_key(
            $form->validation(['id' => $course->id, course_form::FIELD => 1] + $base, []),
            $error
        ));
    }

    /**
     * The category comes from the context when the data has none.
     *
     * @return void
     */
    public function test_the_validation_reads_the_course_category(): void {
        $course = $this->getDataGenerator()->create_course(['category' => $this->off->id]);
        $form = $this->form($course);
        $data = [course_form::FIELD => 1];
        $hook = new \core_course\hook\after_form_validation($form, $data);
        course_form::after_form_validation($hook);
        $this->assertSame(
            [course_form::FIELD => get_string('coursestate_notallowed', 'local_shula')],
            $hook->get_errors()
        );

        // A user who cannot update the course is not checked here.
        $user = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($user);
        $hook = new \core_course\hook\after_form_validation($form, $data);
        course_form::after_form_validation($hook);
        $this->assertSame([], $hook->get_errors());
    }

    /**
     * A new course in a category that is off cannot be created disabled.
     *
     * @return void
     */
    public function test_the_validation_of_a_new_course(): void {
        $form = $this->form(null, $this->off);
        $hook = new \core_course\hook\after_form_validation($form, [course_form::FIELD => 1]);
        course_form::after_form_validation($hook);
        $this->assertNotEmpty($hook->get_errors());
    }

    /**
     * Saving the section turns the course off and on again, logs it, and
     * tells Shula.
     *
     * @return void
     */
    public function test_saving_turns_the_course_off_and_on(): void {
        global $DB;
        $course = $this->shula_course($this->on);
        $DB->delete_records('task_adhoc');
        $sink = $this->redirectEvents();

        update_course((object)['id' => $course->id, course_form::FIELD => 1]);
        $this->assertFalse(category_state::get_course_override($course->id));
        $this->assertFalse(category_state::is_enabled_for_course($course->id));
        $this->assertSame(1, $DB->count_records('task_adhoc', ['classname' => self::STATE]));

        update_course((object)['id' => $course->id, course_form::FIELD => 1]);
        update_course((object)['id' => $course->id, course_form::FIELD => 0]);
        $this->assertNull(category_state::get_course_override($course->id));

        $events = array_values(array_filter($sink->get_events(), fn($e) => strpos(get_class($e), 'local_shula') === 0));
        $this->assertSame([
            event\course_shula_disabled::class,
            event\course_setting_updated::class,
            event\course_setting_updated::class,
            event\course_shula_enabled::class,
            event\course_setting_updated::class,
        ], array_map('get_class', $events));
        $this->assertSame(['previous' => 'follow', 'new' => 'disabled'], $events[1]->other);
        $this->assertSame(['previous' => 'disabled', 'new' => 'disabled'], $events[2]->other);
        $this->assertSame(['previous' => 'disabled', 'new' => 'follow'], $events[4]->other);
    }

    /**
     * A new course can be created disabled.
     *
     * @return void
     */
    public function test_a_new_course_can_be_created_disabled(): void {
        $course = create_course((object)[
            'fullname' => 'New', 'shortname' => 'new', 'category' => $this->on->id, course_form::FIELD => 1,
        ]);
        $this->assertFalse(category_state::get_course_override($course->id));
    }

    /**
     * Saves without the field, in a category that is off, or by a user who
     * cannot update the course, change nothing.
     *
     * @return void
     */
    public function test_saves_that_change_nothing(): void {
        $course = $this->getDataGenerator()->create_course(['category' => $this->on->id]);
        $offcourse = $this->getDataGenerator()->create_course(['category' => $this->off->id]);
        $sink = $this->redirectEvents();

        update_course((object)['id' => $course->id, 'fullname' => 'Renamed']);
        update_course((object)['id' => $offcourse->id, course_form::FIELD => 1]);
        $this->assertNull(category_state::get_course_override($course->id));
        $this->assertNull(category_state::get_course_override($offcourse->id));

        $user = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($user);
        $hook = new \core_course\hook\after_form_submission((object)['id' => $course->id, course_form::FIELD => 1]);
        course_form::after_form_submission($hook);
        $this->assertNull(category_state::get_course_override($course->id));

        $hook = new \core_course\hook\after_form_submission((object)[course_form::FIELD => 1], true);
        course_form::after_form_submission($hook);

        $this->assertSame([], array_filter($sink->get_events(), fn($e) => strpos(get_class($e), 'local_shula') === 0));
    }

    /**
     * Builds the course settings form as course/edit.php does, and renders it.
     *
     * @param \stdClass|null             $course   The course, or null for a new one.
     * @param \core_course_category|null $category The category of a new course.
     * @param bool                       $render   Whether to render it.
     * @return \course_edit_form The form.
     */
    private function form(?\stdClass $course, ?\core_course_category $category = null, bool $render = true): \course_edit_form {
        global $CFG;
        $editoroptions = ['maxfiles' => EDITOR_UNLIMITED_FILES, 'maxbytes' => $CFG->maxbytes, 'trusttext' => false,
            'noclean' => true];
        if ($course) {
            $course = course_get_format($course->id)->get_course();
            $context = \context_course::instance($course->id);
            $editoroptions['context'] = $context;
            $editoroptions['subdirs'] = 0;
            $course = file_prepare_standard_editor($course, 'summary', $editoroptions, $context, 'course', 'summary', 0);
            $category = \core_course_category::get($course->category);
        } else {
            $editoroptions['context'] = \context_coursecat::instance($category->id);
            $editoroptions['subdirs'] = 0;
            $course = file_prepare_standard_editor(null, 'summary', $editoroptions, null, 'course', 'summary', null);
        }
        $form = new \course_edit_form(null, [
            'course' => $course,
            'category' => $category,
            'editoroptions' => $editoroptions,
            'returnto' => 0,
            'returnurl' => new \moodle_url('/'),
        ]);
        if (!empty($course->id)) {
            $form->set_data($course);
        }
        if ($render) {
            $form->render();
        }
        return $form;
    }

    /**
     * Clearing the box in a submitted form turns the course on again.
     *
     * @return void
     */
    public function test_a_submitted_form_clears_the_setting(): void {
        $course = $this->getDataGenerator()->create_course(['category' => $this->on->id]);
        category_state::set_course_override($course->id, false);
        $values = $this->mform($this->form($course))->exportValues();
        $values[course_form::FIELD] = 0;
        \course_edit_form::mock_submit($values);
        $data = $this->form($course, null, false)->get_data();
        $this->assertNotEmpty($data);
        $this->assertEquals(0, $data->{course_form::FIELD});
    }

    /**
     * Returns a form's QuickForm.
     *
     * @param \moodleform $form The form.
     * @return \MoodleQuickForm The QuickForm.
     */
    private function mform(\moodleform $form): \MoodleQuickForm {
        return (new \ReflectionProperty(\moodleform::class, '_form'))->getValue($form);
    }

    /**
     * Creates a course with the Shula tool.
     *
     * @param \core_course_category $category The category.
     * @return \stdClass The course.
     */
    private function shula_course(\core_course_category $category): \stdClass {
        $course = $this->getDataGenerator()->create_course(['category' => $category->id]);
        $this->getDataGenerator()->create_module('lti', ['course' => $course->id, 'toolurl' => 'https://shula-ai.com/lti/launch']);
        return $course;
    }
}
