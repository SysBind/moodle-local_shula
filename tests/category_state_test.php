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
 * Tests for the storage and resolution of the Shula AI settings.
 *
 * @package    local_shula
 * @category   test
 * @copyright  2026 Avi Levy <avi@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula;

use advanced_testcase;
use local_shula\service\category_state;
use local_shula\tests\fixtures\failing_category_state;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/fixtures/failing_category_state.php');

/**
 * Class category_state_test
 */
#[\PHPUnit\Framework\Attributes\CoversClass(category_state::class)]
#[\PHPUnit\Framework\Attributes\Group('local_shula')]
final class category_state_test extends advanced_testcase {
    /** @var \core_course_category Top-level category. */
    private $top;

    /** @var \core_course_category Child of top. */
    private $child;

    /** @var \core_course_category Child of child. */
    private $grandchild;

    /**
     * Builds top > child > grandchild.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        category_state::reset_caches();
        $generator = $this->getDataGenerator();
        $this->top = $generator->create_category();
        $this->child = $generator->create_category(['parent' => $this->top->id]);
        $this->grandchild = $generator->create_category(['parent' => $this->child->id]);
    }

    /**
     * With no setting anywhere, Shula AI is off.
     *
     * @return void
     */
    public function test_the_default_is_disabled(): void {
        $this->assertFalse(category_state::DEFAULT_ENABLED);
        $this->assertFalse(category_state::is_enabled_for_category($this->grandchild->id));
        $this->assertNull(category_state::get_source($this->grandchild->id));
        $this->assertSame(['enabled' => false, 'source' => null], category_state::resolve($this->top->id));
    }

    /**
     * A category with no setting inherits from the nearest one above it.
     *
     * @return void
     */
    public function test_the_nearest_explicit_setting_decides(): void {
        category_state::set_explicit($this->top->id, true);
        $this->assertTrue(category_state::is_enabled_for_category($this->grandchild->id));
        $this->assertSame((int)$this->top->id, category_state::get_source($this->grandchild->id));

        category_state::set_explicit($this->child->id, false);
        $this->assertFalse(category_state::is_enabled_for_category($this->grandchild->id));
        $this->assertSame((int)$this->child->id, category_state::get_source($this->grandchild->id));
        $this->assertTrue(category_state::is_enabled_for_category($this->top->id));

        category_state::set_explicit($this->child->id, null);
        $this->assertNull(category_state::get_explicit($this->child->id));
        $this->assertTrue(category_state::is_enabled_for_category($this->grandchild->id));
        $this->assertFalse(get_config('local_shula', 'category_state_' . $this->child->id));
    }

    /**
     * The per-request memo is cleared by reset_caches(), and a category that
     * does not exist has the default.
     *
     * @return void
     */
    public function test_the_memo_and_a_missing_category(): void {
        $this->assertFalse(category_state::is_enabled_for_category($this->top->id));
        // Written behind the API's back: the memo still answers.
        set_config('category_state_' . $this->top->id, '1', 'local_shula');
        $this->assertFalse(category_state::is_enabled_for_category($this->top->id));
        category_state::reset_caches();
        $this->assertTrue(category_state::is_enabled_for_category($this->top->id));

        $this->assertSame(['enabled' => false, 'source' => null], category_state::resolve(999999));
    }

    /**
     * A setting holding anything but 0 or 1 is ignored, with a debugging message.
     *
     * @return void
     */
    public function test_an_unexpected_value_is_ignored(): void {
        set_config('category_state_' . $this->top->id, 'yes', 'local_shula');
        $this->assertNull(category_state::get_explicit($this->top->id));
        $this->assertDebuggingCalled(
            'local_shula: ignoring the unexpected value of the setting category_state_' . $this->top->id . '.'
        );
    }

    /**
     * A course follows its category, and can be turned off on its own.
     *
     * @return void
     */
    public function test_a_course_follows_its_category_and_can_be_disabled(): void {
        $course = $this->getDataGenerator()->create_course(['category' => $this->grandchild->id]);
        $this->assertFalse(category_state::is_enabled_for_course($course->id));
        $this->assertNull(category_state::get_course_source($course->id));

        category_state::set_explicit($this->top->id, true);
        $this->assertTrue(category_state::is_enabled_for_course($course->id));
        $this->assertSame((int)$this->top->id, category_state::get_course_source($course->id));
        $this->assertNull(category_state::get_course_override($course->id));

        category_state::set_course_override($course->id, false);
        $this->assertFalse(category_state::get_course_override($course->id));
        $this->assertFalse(category_state::is_enabled_for_course($course->id));
        // The course's own disable decides, not a category.
        $this->assertNull(category_state::get_course_source($course->id));

        // With the category off, the category decides.
        category_state::set_explicit($this->child->id, false);
        $this->assertSame((int)$this->child->id, category_state::get_course_source($course->id));

        category_state::set_course_override($course->id, null);
        $this->assertNull(category_state::get_course_override($course->id));
    }

    /**
     * A course cannot be turned on at course level.
     *
     * @return void
     */
    public function test_a_course_cannot_be_enabled_on_its_own(): void {
        $this->expectException(\coding_exception::class);
        category_state::set_course_override(2, true);
    }

    /**
     * The site course, and a course that does not exist, have the default.
     *
     * @return void
     */
    public function test_the_site_course_and_a_missing_course_have_the_default(): void {
        category_state::set_explicit($this->top->id, true);
        $this->assertFalse(category_state::is_enabled_for_course(SITEID));
        $this->assertFalse(category_state::is_enabled_for_course(999999));
        $this->assertNull(category_state::get_course_source(999999));
    }

    /**
     * Any context resolves to its category or course, or to the default.
     *
     * @return void
     */
    public function test_a_context_resolves_to_its_category_or_course(): void {
        category_state::set_explicit($this->child->id, true);
        $course = $this->getDataGenerator()->create_course(['category' => $this->grandchild->id]);
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);

        $this->assertTrue(category_state::is_enabled_for_context(\context_coursecat::instance($this->child->id)));
        $this->assertFalse(category_state::is_enabled_for_context(\context_coursecat::instance($this->top->id)));
        $this->assertTrue(category_state::is_enabled_for_context(\context_course::instance($course->id)));
        $this->assertTrue(category_state::is_enabled_for_context(\context_module::instance($page->cmid)));
        $this->assertFalse(category_state::is_enabled_for_context(\context_system::instance()));
    }

    /**
     * An activity can be excluded and included again.
     *
     * @return void
     */
    public function test_an_activity_can_be_excluded(): void {
        $this->assertFalse(category_state::is_cm_excluded(42));
        category_state::set_cm_excluded(42, true);
        $this->assertTrue(category_state::is_cm_excluded(42));
        $this->assertSame('1', get_config('local_shula', 'cm_exclude_42'));
        category_state::set_cm_excluded(42, false);
        $this->assertFalse(category_state::is_cm_excluded(42));
        $this->assertFalse(get_config('local_shula', 'cm_exclude_42'));
    }

    /**
     * The subtree helpers list a category, its descendants and their courses.
     *
     * @return void
     */
    public function test_the_subtree_helpers(): void {
        $c1 = $this->getDataGenerator()->create_course(['category' => $this->child->id]);
        $c2 = $this->getDataGenerator()->create_course(['category' => $this->grandchild->id]);
        $this->getDataGenerator()->create_course(['category' => $this->top->id]);

        $this->assertSame(
            [(int)$this->child->id, (int)$this->grandchild->id],
            category_state::subtree_category_ids($this->child->id)
        );
        $this->assertSame([(int)$c1->id, (int)$c2->id], category_state::subtree_course_ids($this->child->id));
        $this->assertSame([], category_state::subtree_category_ids(999999));
        $this->assertSame([], category_state::subtree_course_ids(999999));

        category_state::set_explicit($this->grandchild->id, true);
        category_state::set_explicit($this->top->id, false);
        // Course and activity settings carry the same kind of key, and are not categories.
        set_config('course_state_' . $this->grandchild->id, '0', 'local_shula');
        set_config('category_state_x', '1', 'local_shula');
        $this->assertSame([(int)$this->grandchild->id], category_state::descendant_explicit_ids($this->top->id));
        $this->assertSame([], category_state::descendant_explicit_ids($this->grandchild->id));
        $this->assertSame([], category_state::descendant_explicit_ids(999999));
    }

    /**
     * "Disable this category only" leaves every setting below it.
     *
     * @return void
     */
    public function test_disable_this_category_only_keeps_the_settings_below(): void {
        $course = $this->getDataGenerator()->create_course(['category' => $this->grandchild->id]);
        category_state::set_explicit($this->grandchild->id, true);
        category_state::set_course_override($course->id, false);

        $this->assertSame(0, category_state::disable($this->top->id, false));

        $this->assertFalse(category_state::get_explicit($this->top->id));
        $this->assertTrue(category_state::get_explicit($this->grandchild->id));
        $this->assertFalse(category_state::get_course_override($course->id));
    }

    /**
     * "Disable this category and reset all subcategories" clears every
     * subcategory, course and activity setting below it, and nothing else.
     *
     * @return void
     */
    public function test_disable_and_reset_clears_everything_below_and_nothing_else(): void {
        $generator = $this->getDataGenerator();
        $inside = $generator->create_course(['category' => $this->grandchild->id]);
        $insidepage = $generator->create_module('page', ['course' => $inside->id]);
        $other = $generator->create_category();
        $outside = $generator->create_course(['category' => $other->id]);
        $outsidepage = $generator->create_module('page', ['course' => $outside->id]);

        category_state::set_explicit($this->child->id, true);
        category_state::set_explicit($this->grandchild->id, true);
        category_state::set_explicit($other->id, true);
        category_state::set_course_override($inside->id, false);
        category_state::set_course_override($outside->id, false);
        category_state::set_cm_excluded($insidepage->cmid, true);
        category_state::set_cm_excluded($outsidepage->cmid, true);

        $counts = category_state::disable_with_counts($this->top->id, true);

        $this->assertSame(['categories' => 2, 'courses' => 1, 'cms' => 1], $counts);
        $this->assertFalse(category_state::get_explicit($this->top->id));
        $this->assertNull(category_state::get_explicit($this->child->id));
        $this->assertNull(category_state::get_explicit($this->grandchild->id));
        $this->assertNull(category_state::get_course_override($inside->id));
        $this->assertFalse(category_state::is_cm_excluded($insidepage->cmid));
        $this->assertFalse(category_state::is_enabled_for_course($inside->id));
        // Outside the subtree, nothing changed.
        $this->assertTrue(category_state::get_explicit($other->id));
        $this->assertFalse(category_state::get_course_override($outside->id));
        $this->assertTrue(category_state::is_cm_excluded($outsidepage->cmid));
    }

    /**
     * A reset of a subtree with no courses, or with no exclusions, still works.
     *
     * @return void
     */
    public function test_disable_and_reset_of_an_empty_subtree(): void {
        category_state::set_explicit($this->grandchild->id, true);
        $this->assertSame(1, category_state::disable($this->child->id, true));

        $course = $this->getDataGenerator()->create_course(['category' => $this->grandchild->id]);
        // The child's own disable, from the first reset, is cleared too.
        $this->assertSame(
            ['categories' => 1, 'courses' => 0, 'cms' => 0],
            category_state::disable_with_counts($this->top->id, true)
        );
        $this->assertFalse(category_state::is_enabled_for_course($course->id));
    }

    /**
     * A reset that fails part-way leaves every setting as it was, the
     * category's own included.
     *
     * @return void
     */
    public function test_a_failed_reset_changes_nothing(): void {
        $this->preventResetByRollback();
        category_state::set_explicit($this->top->id, true);
        category_state::set_explicit($this->child->id, true);
        category_state::set_explicit($this->grandchild->id, false);
        failing_category_state::$removed = 0;

        try {
            failing_category_state::disable_with_counts($this->top->id, true);
            $this->fail('The reset should have failed.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Simulated failure.', $e->getMessage());
        }

        $this->assertSame(1, failing_category_state::$removed);
        $this->assertTrue(category_state::get_explicit($this->top->id));
        $this->assertTrue(category_state::get_explicit($this->child->id));
        $this->assertFalse(category_state::get_explicit($this->grandchild->id));
    }

    /**
     * The settings of deleted categories are removed.
     *
     * @return void
     */
    public function test_orphaned_settings_are_removed(): void {
        $this->assertSame(0, category_state::remove_orphans());
        category_state::set_explicit($this->top->id, true);
        set_config('category_state_999999', '1', 'local_shula');

        $this->assertSame(1, category_state::remove_orphans());
        $this->assertFalse(get_config('local_shula', 'category_state_999999'));
        $this->assertTrue(category_state::get_explicit($this->top->id));
        $this->assertSame(0, category_state::remove_orphans());
    }
}
