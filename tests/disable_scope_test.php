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
 * Tests for saving a category's setting, the disable scope, the page summary
 * and the form.
 *
 * @package    local_shula
 * @category   test
 * @copyright  2026 Shula AI
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula;

use advanced_testcase;
use local_shula\form\category_state_form;
use local_shula\output\category_summary;
use local_shula\service\category_settings;
use local_shula\service\category_state;

/**
 * Class disable_scope_test
 */
#[\PHPUnit\Framework\Attributes\CoversClass(category_settings::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(category_summary::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(category_state_form::class)]
#[\PHPUnit\Framework\Attributes\Group('local_shula')]
final class disable_scope_test extends advanced_testcase {
    /** @var string The resync task. */
    private const RESYNC = '\\local_shula\\task\\category_resync';

    /** @var \core_course_category Top-level category. */
    private $top;

    /** @var \core_course_category Child of top, explicitly enabled. */
    private $child;

    /** @var \stdClass A course in the child. */
    private $course;

    /**
     * Builds top > child (enabled) with a course disabled at course level.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        category_state::reset_caches();
        $generator = $this->getDataGenerator();
        $this->top = $generator->create_category(['name' => 'Top']);
        $this->child = $generator->create_category(['parent' => $this->top->id, 'name' => 'Child']);
        $this->course = $generator->create_course(['category' => $this->child->id]);
        category_state::set_explicit($this->child->id, true);
        category_state::set_course_override($this->course->id, false);
    }

    /**
     * Enabling logs the previous setting and queues a resync of the category only.
     *
     * @return void
     */
    public function test_enable_and_inherit(): void {
        $sink = $this->redirectEvents();
        category_settings::save($this->top->id, category_settings::STATE_ENABLED);
        $this->assertTrue(category_state::get_explicit($this->top->id));
        $this->assertSame(category_settings::STATE_ENABLED, category_settings::current_state($this->top->id));

        category_settings::save($this->top->id, category_settings::STATE_INHERIT);
        $this->assertNull(category_state::get_explicit($this->top->id));
        $this->assertSame(category_settings::STATE_INHERIT, category_settings::current_state($this->top->id));

        $events = $sink->get_events();
        $this->assertInstanceOf(event\category_enabled::class, $events[0]);
        $this->assertSame('inherit', $events[0]->other['previous']);
        $this->assertInstanceOf(event\category_inherit_set::class, $events[1]);
        $this->assertSame('1', $events[1]->other['previous']);
        $this->assertSame(
            [['categoryid' => (int)$this->top->id, 'offset' => 0, 'scope' => 'this_only']],
            $this->queued()
        );
    }

    /**
     * "This category only" keeps every setting below and logs the scope.
     *
     * @return void
     */
    public function test_disable_this_category_only(): void {
        $sink = $this->redirectEvents();
        category_settings::save($this->top->id, category_settings::STATE_DISABLED, category_settings::SCOPE_ONLY);

        $this->assertSame(category_settings::STATE_DISABLED, category_settings::current_state($this->top->id));
        $this->assertTrue(category_state::get_explicit($this->child->id));
        $this->assertFalse(category_state::get_course_override($this->course->id));
        $events = $sink->get_events();
        $this->assertCount(1, $events);
        $this->assertInstanceOf(event\category_disabled::class, $events[0]);
        $this->assertSame(['previous' => 'inherit', 'scope' => 'only'], $events[0]->other);
        $this->assertSame('this_only', $this->queued()[0]['scope']);
    }

    /**
     * "Reset all subcategories" clears everything below and logs what it cleared.
     *
     * @return void
     */
    public function test_disable_and_reset(): void {
        set_config('category_state_999999', '1', 'local_shula');
        $sink = $this->redirectEvents();
        category_settings::save($this->top->id, category_settings::STATE_DISABLED, category_settings::SCOPE_RESET);

        $this->assertNull(category_state::get_explicit($this->child->id));
        $this->assertNull(category_state::get_course_override($this->course->id));
        $this->assertFalse(get_config('local_shula', 'category_state_999999'), 'Orphans are removed on save.');
        $events = $sink->get_events();
        $this->assertInstanceOf(event\category_disabled::class, $events[0]);
        $this->assertSame('reset', $events[0]->other['scope']);
        $this->assertInstanceOf(event\category_subtree_reset::class, $events[1]);
        $this->assertSame(['categoriescleared' => 1, 'coursescleared' => 1, 'cmscleared' => 0], $events[1]->other);
        $this->assertSame('subtree', $this->queued()[0]['scope']);
    }

    /**
     * A disable without a scope, and an unknown state, are coding errors.
     *
     * @return void
     */
    public function test_a_disable_needs_a_scope(): void {
        $this->expectException(\coding_exception::class);
        category_settings::save($this->top->id, category_settings::STATE_DISABLED);
    }

    /**
     * An unknown state is a coding error.
     *
     * @return void
     */
    public function test_an_unknown_state_is_refused(): void {
        $this->expectException(\coding_exception::class);
        category_settings::save($this->top->id, 'maybe');
    }

    /**
     * The page counts the subcategories, courses and settings below a category.
     *
     * @return void
     */
    public function test_the_counts(): void {
        $this->assertSame(['categories' => 1, 'courses' => 1, 'explicit' => 1], category_settings::counts($this->top->id));
        $this->assertSame(['categories' => 0, 'courses' => 0, 'explicit' => 0], category_settings::counts(999999));
    }

    /**
     * The summary says the state and what decides it.
     *
     * @return void
     */
    public function test_the_summary(): void {
        global $PAGE;
        $output = $PAGE->get_renderer('core');

        $data = (new category_summary($this->top->id))->export_for_template($output);
        $this->assertFalse($data['enabled']);
        $this->assertSame('Disabled', $data['statelabel']);
        $this->assertSame('Shula AI is currently disabled here (site default).', $data['effective']);
        $this->assertSame('This applies to 1 subcategories and 1 courses.', $data['reach']);

        $data = (new category_summary($this->child->id))->export_for_template($output);
        $this->assertTrue($data['enabled']);
        $this->assertSame('Enabled', $data['statelabel']);
        $this->assertSame('Shula AI is currently enabled here (set on Child).', $data['effective']);

        $html = $output->render_from_template('local_shula/category_summary', $data);
        $this->assertStringContainsString('data-state="enabled"', $html);
    }

    /**
     * The form requires a state, and a scope when disabling.
     *
     * @return void
     */
    public function test_the_form_validation(): void {
        $form = new category_state_form(new \moodle_url('/local/shula/category.php', ['id' => $this->top->id]));

        $this->assertSame([], $form->validation(['state' => 'inherit'], []));
        $this->assertSame([], $form->validation(['state' => '1'], []));
        $this->assertSame([], $form->validation(['state' => '0', 'disablescope' => 'reset'], []));
        $this->assertSame([], $form->validation(['state' => '0', 'disablescope' => 'only'], []));
        $this->assertSame(
            ['disablescopegroup' => get_string('disablescope_required', 'local_shula')],
            $form->validation(['state' => '0'], [])
        );
        $this->assertSame(
            ['stategroup' => get_string('categorystate_invalid', 'local_shula')],
            $form->validation(['state' => 'on'], [])
        );
        $this->assertSame(
            ['stategroup' => get_string('categorystate_invalid', 'local_shula')],
            $form->validation([], [])
        );
    }

    /**
     * A submitted form returns the choices; the scope has no default.
     *
     * @return void
     */
    public function test_the_form_submission(): void {
        $url = new \moodle_url('/local/shula/category.php', ['id' => $this->top->id]);
        category_state_form::mock_submit(['id' => $this->top->id, 'state' => '0', 'disablescope' => 'only']);
        $data = (new category_state_form($url))->get_data();
        $this->assertSame('0', $data->state);
        $this->assertSame('only', $data->disablescope);

        category_state_form::mock_submit(['id' => $this->top->id, 'state' => '0']);
        $this->assertNull((new category_state_form($url))->get_data());
    }

    /**
     * Returns the custom data of the queued resyncs.
     *
     * @return array[] Their custom data.
     */
    private function queued(): array {
        global $DB;
        $records = $DB->get_records('task_adhoc', ['classname' => self::RESYNC], 'id ASC');
        return array_values(array_map(fn($r) => json_decode($r->customdata, true), $records));
    }
}
