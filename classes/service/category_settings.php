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
 * Saving a category's Shula AI setting.
 *
 * @package    local_shula
 * @copyright  2026 Avi Levy <avi@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula\service;

/**
 * Class category_settings
 *
 * What the category page does on save, apart from the page itself: the
 * setting, its event, the follow-up resync and the clean-up of settings left
 * by deleted categories. save() expects its caller to have checked
 * moodle/category:manage in the category's context and the session key;
 * require_manager() and confirm_reset() do those checks.
 */
final class category_settings {
    /** Form value: inherit from the parent category. */
    public const STATE_INHERIT = 'inherit';

    /** Form value: enabled. */
    public const STATE_ENABLED = '1';

    /** Form value: disabled. */
    public const STATE_DISABLED = '0';

    /** Disable scope (a): disable this category and reset all subcategories. */
    public const SCOPE_RESET = 'reset';

    /** Disable scope (b): disable this category only. */
    public const SCOPE_ONLY = 'only';

    /**
     * Returns a category its Shula AI page may be opened for, by the current
     * user: one they hold moodle/category:manage in.
     *
     * @param int $categoryid The category id.
     * @return \core_course_category The category, hidden or not.
     * @throws \moodle_exception For an unknown category.
     * @throws \required_capability_exception For a user who cannot manage it.
     */
    public static function require_manager(int $categoryid): \core_course_category {
        $category = \core_course_category::get($categoryid, MUST_EXIST, true);
        require_capability('moodle/category:manage', \context_coursecat::instance($category->id));
        return $category;
    }

    /**
     * Applies the confirmed "disable and reset all subcategories".
     *
     * The confirmation page posts here, so the request must carry the session
     * key, from a user who manages the category.
     *
     * @param int $categoryid The category id.
     * @return void
     * @throws \moodle_exception Without a valid session key, or for an unknown category.
     * @throws \required_capability_exception For a user who cannot manage it.
     */
    public static function confirm_reset(int $categoryid): void {
        require_sesskey();
        $category = self::require_manager($categoryid);
        self::save($category->id, self::STATE_DISABLED, self::SCOPE_RESET);
    }

    /**
     * Saves a category's setting.
     *
     * @param int         $categoryid The category id.
     * @param string      $state      STATE_INHERIT, STATE_ENABLED or STATE_DISABLED.
     * @param string|null $scope      For STATE_DISABLED, SCOPE_RESET or SCOPE_ONLY.
     * @return void
     * @throws \coding_exception For an unknown state, or a disable without a scope.
     */
    public static function save(int $categoryid, string $state, ?string $scope = null): void {
        $context = \context_coursecat::instance($categoryid);
        $old = category_state::get_explicit($categoryid);
        $previous = $old === null ? self::STATE_INHERIT : ($old ? self::STATE_ENABLED : self::STATE_DISABLED);

        if ($state === self::STATE_DISABLED) {
            if ($scope !== self::SCOPE_RESET && $scope !== self::SCOPE_ONLY) {
                throw new \coding_exception('Disabling a category needs a scope.');
            }
            $counts = category_state::disable_with_counts($categoryid, $scope === self::SCOPE_RESET);
            \local_shula\event\category_disabled::create([
                'context'  => $context,
                'objectid' => $categoryid,
                'other'    => ['previous' => $previous, 'scope' => $scope],
            ])->trigger();
            if ($scope === self::SCOPE_RESET) {
                \local_shula\event\category_subtree_reset::create([
                    'context'  => $context,
                    'objectid' => $categoryid,
                    'other'    => [
                        'categoriescleared' => $counts['categories'],
                        'coursescleared'    => $counts['courses'],
                        'cmscleared'        => $counts['cms'],
                    ],
                ])->trigger();
            }
            $new = false;
            $resyncscope = $scope === self::SCOPE_RESET ? category_sync::SCOPE_SUBTREE : category_sync::SCOPE_THIS_ONLY;
        } else if ($state === self::STATE_ENABLED || $state === self::STATE_INHERIT) {
            $new = $state === self::STATE_ENABLED ? true : null;
            category_state::set_explicit($categoryid, $new);
            $event = $new ? \local_shula\event\category_enabled::class : \local_shula\event\category_inherit_set::class;
            $event::create([
                'context'  => $context,
                'objectid' => $categoryid,
                'other'    => ['previous' => $previous],
            ])->trigger();
            // Branches with their own setting keep it, so their state did not change.
            $resyncscope = category_sync::SCOPE_THIS_ONLY;
        } else {
            throw new \coding_exception("Unknown category state '{$state}'.");
        }

        category_state::remove_orphans();
        category_sync::after_state_change($categoryid, $old, $new, $resyncscope);
    }

    /**
     * Returns the numbers the page shows for a category.
     *
     * @param int $categoryid The category id.
     * @return array{categories: int, courses: int, explicit: int} The number of
     *               subcategories, of courses in the category and below it,
     *               and of subcategories with their own setting.
     */
    public static function counts(int $categoryid): array {
        $categories = category_state::subtree_category_ids($categoryid);
        return [
            'categories' => max(0, count($categories) - 1),
            'courses'    => count(category_state::subtree_course_ids($categoryid)),
            'explicit'   => count(category_state::descendant_explicit_ids($categoryid)),
        ];
    }

    /**
     * Returns the form value of a category's own setting.
     *
     * @param int $categoryid The category id.
     * @return string STATE_INHERIT, STATE_ENABLED or STATE_DISABLED.
     */
    public static function current_state(int $categoryid): string {
        $explicit = category_state::get_explicit($categoryid);
        if ($explicit === null) {
            return self::STATE_INHERIT;
        }
        return $explicit ? self::STATE_ENABLED : self::STATE_DISABLED;
    }
}
