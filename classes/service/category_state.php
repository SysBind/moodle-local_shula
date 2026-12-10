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
 * Where Shula AI is turned on: categories, courses and activities.
 *
 * @package    local_shula
 * @copyright  2026 Avi Levy <avi@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula\service;

/**
 * Class category_state
 *
 * The one place that reads and writes the Shula AI switches. They are plugin
 * settings in config_plugins, one per object, so saving one never overwrites
 * another and uninstalling the plugin removes them all:
 *
 * - category_state_<categoryid>: 1 enabled, 0 disabled, absent inherit;
 * - course_state_<courseid>: 0 disabled for that course, absent follow the category;
 * - cm_exclude_<cmid>: 1 keep that activity out of Shula, absent include it.
 *
 * The effective state of a course is the category chain, walked from the
 * course's category up to the top, where the nearest explicit setting
 * decides; with none anywhere the course is disabled. A course-level disable
 * can then turn off a course whose chain is enabled, never the reverse.
 *
 * Reads go through get_config(), served from core's config cache, which
 * set_config() and unset_config() invalidate on every node. Category paths
 * come from core_course_category, whose cache core purges when a category
 * moves. Within one request, answers are kept in a static memo, keyed by the
 * category's path so a moved category resolves afresh, that every setter,
 * and reset_caches(), clears.
 */
class category_state {
    /** Prefix of the per-category setting. */
    public const CONFIG_PREFIX = 'category_state_';

    /** Prefix of the per-course setting. */
    public const COURSE_PREFIX = 'course_state_';

    /** Prefix of the per-activity exclusion. */
    public const CM_PREFIX = 'cm_exclude_';

    /** The state of a course when nothing on its path says otherwise. */
    public const DEFAULT_ENABLED = false;

    /** @var array<string, array{enabled: bool, source: ?int}> Resolved categories, by category path. */
    private static $memo = [];

    /** @var array<int, int|null> Each course's category id, or null for no course, by course id. */
    private static $coursecategory = [];

    /**
     * Returns the explicit setting of one category.
     *
     * @param int $categoryid The category id.
     * @return bool|null True enabled, false disabled, null inherit.
     */
    public static function get_explicit(int $categoryid): ?bool {
        return self::read_flag(self::CONFIG_PREFIX . $categoryid);
    }

    /**
     * Sets, or clears, the explicit setting of one category.
     *
     * @param int       $categoryid The category id.
     * @param bool|null $state      True enabled, false disabled, null back to inherit.
     * @return void
     */
    public static function set_explicit(int $categoryid, ?bool $state): void {
        if ($state === null) {
            unset_config(self::CONFIG_PREFIX . $categoryid, 'local_shula');
        } else {
            set_config(self::CONFIG_PREFIX . $categoryid, $state ? '1' : '0', 'local_shula');
        }
        self::reset_caches();
    }

    /**
     * Resolves a category: its effective state and the category that decided it.
     *
     * @param int $categoryid The category id.
     * @return array{enabled: bool, source: ?int} The state, and the id of the
     *               category whose explicit setting decided it, or null when
     *               the default decided.
     */
    public static function resolve(int $categoryid): array {
        // Without the visibility check: cron and observers run with no user
        // who could see a hidden category. Core caches the category, and
        // refreshes it when the category moves.
        $category = \core_course_category::get($categoryid, IGNORE_MISSING, true);
        if (!$category) {
            return ['enabled' => self::DEFAULT_ENABLED, 'source' => null];
        }
        // Keyed by path, so a category moved in this request resolves afresh.
        $path = (string)$category->path;
        if (isset(self::$memo[$path])) {
            return self::$memo[$path];
        }

        $result = ['enabled' => self::DEFAULT_ENABLED, 'source' => null];
        $ids = array_reverse(array_filter(explode('/', $path)));
        foreach ($ids as $id) {
            $explicit = self::get_explicit((int)$id);
            if ($explicit !== null) {
                $result = ['enabled' => $explicit, 'source' => (int)$id];
                break;
            }
        }

        self::$memo[$path] = $result;
        return $result;
    }

    /**
     * Reports whether Shula AI is on for a category and everything below it
     * that has no setting of its own.
     *
     * @param int $categoryid The category id.
     * @return bool The effective state.
     */
    public static function is_enabled_for_category(int $categoryid): bool {
        return self::resolve($categoryid)['enabled'];
    }

    /**
     * Returns the category whose explicit setting decides a category's state.
     *
     * @param int $categoryid The category id.
     * @return int|null The deciding category's id, or null when the default decides.
     */
    public static function get_source(int $categoryid): ?int {
        return self::resolve($categoryid)['source'];
    }

    /**
     * Reports whether Shula AI is on for a course: the category chain first,
     * then the course-level disable.
     *
     * @param int $courseid The course id.
     * @return bool The effective state. The site course, and a course that no
     *              longer exists, have the default.
     */
    public static function is_enabled_for_course(int $courseid): bool {
        $categoryid = self::course_category($courseid);
        if ($categoryid === null) {
            return self::DEFAULT_ENABLED;
        }
        if (!self::is_enabled_for_category($categoryid)) {
            return false;
        }
        return self::get_course_override($courseid) !== false;
    }

    /**
     * Returns the category whose explicit setting decides a course's state.
     *
     * @param int $courseid The course id.
     * @return int|null The deciding category's id, or null when the default,
     *                  or the course's own disable, decides.
     */
    public static function get_course_source(int $courseid): ?int {
        $categoryid = self::course_category($courseid);
        if ($categoryid === null) {
            return null;
        }
        $resolved = self::resolve($categoryid);
        if ($resolved['enabled'] && self::get_course_override($courseid) === false) {
            return null;
        }
        return $resolved['source'];
    }

    /**
     * Reports whether Shula AI is on where a context belongs.
     *
     * @param \context $context Any context.
     * @return bool The state of the category for a category context, of the
     *              owning course for a course, module or block context, and
     *              the default for anything else (system, user).
     */
    public static function is_enabled_for_context(\context $context): bool {
        if ($context->contextlevel == CONTEXT_COURSECAT) {
            return self::is_enabled_for_category((int)$context->instanceid);
        }
        $coursecontext = $context->get_course_context(false);
        if ($coursecontext) {
            return self::is_enabled_for_course((int)$coursecontext->instanceid);
        }
        return self::DEFAULT_ENABLED;
    }

    /**
     * Returns a course's own setting.
     *
     * @param int $courseid The course id.
     * @return bool|null False when the course is disabled at course level,
     *                   null when it follows its category.
     */
    public static function get_course_override(int $courseid): ?bool {
        return self::read_flag(self::COURSE_PREFIX . $courseid) === false ? false : null;
    }

    /**
     * Sets, or clears, a course's own disable.
     *
     * A course can only be turned off at course level: false disables it,
     * null makes it follow its category again.
     *
     * @param int       $courseid The course id.
     * @param bool|null $state    False or null.
     * @return void
     * @throws \coding_exception For true, which a course cannot set.
     */
    public static function set_course_override(int $courseid, ?bool $state): void {
        if ($state === true) {
            throw new \coding_exception('A course can only be disabled at course level.');
        }
        if ($state === null) {
            unset_config(self::COURSE_PREFIX . $courseid, 'local_shula');
        } else {
            set_config(self::COURSE_PREFIX . $courseid, '0', 'local_shula');
        }
        self::reset_caches();
    }

    /**
     * Reports whether an activity is kept out of Shula.
     *
     * @param int $cmid The course module id.
     * @return bool True when it is excluded.
     */
    public static function is_cm_excluded(int $cmid): bool {
        return self::read_flag(self::CM_PREFIX . $cmid) === true;
    }

    /**
     * Excludes an activity from Shula, or includes it again.
     *
     * @param int  $cmid     The course module id.
     * @param bool $excluded True to exclude it.
     * @return void
     */
    public static function set_cm_excluded(int $cmid, bool $excluded): void {
        if ($excluded) {
            set_config(self::CM_PREFIX . $cmid, '1', 'local_shula');
        } else {
            unset_config(self::CM_PREFIX . $cmid, 'local_shula');
        }
        self::reset_caches();
    }

    /**
     * Returns the descendants of a category that have an explicit setting.
     *
     * @param int $categoryid The category id.
     * @return int[] Their ids, in ascending order.
     */
    public static function descendant_explicit_ids(int $categoryid): array {
        $category = \core_course_category::get($categoryid, IGNORE_MISSING, true);
        if (!$category) {
            return [];
        }
        $children = array_flip(array_map('intval', $category->get_all_children_ids()));
        $ids = [];
        foreach (self::ids_with_prefix(self::CONFIG_PREFIX) as $id) {
            if (isset($children[$id])) {
                $ids[] = $id;
            }
        }
        sort($ids);
        return $ids;
    }

    /**
     * Disables a category, optionally resetting everything below it.
     *
     * @param int  $categoryid    The category id.
     * @param bool $resetsubtree  True for "disable this category and reset all
     *                            subcategories", false for "this category only".
     * @return int The number of subcategory settings cleared.
     */
    public static function disable(int $categoryid, bool $resetsubtree): int {
        return static::disable_with_counts($categoryid, $resetsubtree)['categories'];
    }

    /**
     * Disables a category, optionally resetting everything below it, and
     * reports what the reset cleared.
     *
     * The reset clears, in one transaction, every subcategory setting, every
     * course-level disable and every activity exclusion in the subtree, so the
     * whole subtree follows the category's disable. Any failure rolls back
     * all of it, the category's own setting included.
     *
     * @param int  $categoryid    The category id.
     * @param bool $resetsubtree  True to reset the subtree.
     * @return array{categories: int, courses: int, cms: int} The settings cleared.
     */
    public static function disable_with_counts(int $categoryid, bool $resetsubtree): array {
        global $DB;

        $counts = ['categories' => 0, 'courses' => 0, 'cms' => 0];
        if (!$resetsubtree) {
            self::set_explicit($categoryid, false);
            return $counts;
        }

        $categoryids = self::descendant_explicit_ids($categoryid);
        $courseids = [];
        $cmids = [];
        $subtreecourses = self::subtree_course_ids($categoryid);
        if ($subtreecourses) {
            $courseset = array_flip($subtreecourses);
            foreach (self::ids_with_prefix(self::COURSE_PREFIX) as $id) {
                if (isset($courseset[$id])) {
                    $courseids[] = $id;
                }
            }
            $excluded = self::ids_with_prefix(self::CM_PREFIX);
            if ($excluded) {
                [$insql, $params] = $DB->get_in_or_equal($subtreecourses, SQL_PARAMS_NAMED);
                $incourses = array_map('intval', $DB->get_fieldset_select('course_modules', 'id', "course $insql", $params));
                $cmids = array_values(array_intersect($excluded, $incourses));
            }
        }

        $transaction = $DB->start_delegated_transaction();
        try {
            set_config(self::CONFIG_PREFIX . $categoryid, '0', 'local_shula');
            foreach ($categoryids as $id) {
                static::unset_key(self::CONFIG_PREFIX . $id);
            }
            foreach ($courseids as $id) {
                static::unset_key(self::COURSE_PREFIX . $id);
            }
            foreach ($cmids as $id) {
                static::unset_key(self::CM_PREFIX . $id);
            }
            $transaction->allow_commit();
        } catch (\Throwable $e) {
            // Whatever the config cache picked up inside the transaction is
            // wrong once it rolls back.
            \cache_helper::invalidate_by_definition('core', 'config', [], 'local_shula');
            self::reset_caches();
            $transaction->rollback($e);
        }
        self::reset_caches();

        return ['categories' => count($categoryids), 'courses' => count($courseids), 'cms' => count($cmids)];
    }

    /**
     * Returns the ids of every course in a category and all its subcategories.
     *
     * @param int $categoryid The category id.
     * @return int[] The course ids, in ascending order.
     */
    public static function subtree_course_ids(int $categoryid): array {
        global $DB;

        $categoryids = self::subtree_category_ids($categoryid);
        if (!$categoryids) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal($categoryids, SQL_PARAMS_NAMED);
        return array_map('intval', $DB->get_fieldset_select('course', 'id', "category $insql ORDER BY id", $params));
    }

    /**
     * Returns a category and all its subcategories.
     *
     * @param int $categoryid The category id.
     * @return int[] The category ids, the category's own first; empty for a
     *               category that does not exist.
     */
    public static function subtree_category_ids(int $categoryid): array {
        $category = \core_course_category::get($categoryid, IGNORE_MISSING, true);
        if (!$category) {
            return [];
        }
        return array_merge([$categoryid], array_map('intval', $category->get_all_children_ids()));
    }

    /**
     * Removes the settings of categories that no longer exist.
     *
     * A deleted category's setting is harmless, since category ids are never
     * reused, but it would stay in config_plugins forever.
     *
     * @return int The number of settings removed.
     */
    public static function remove_orphans(): int {
        global $DB;

        $ids = self::ids_with_prefix(self::CONFIG_PREFIX);
        if (!$ids) {
            return 0;
        }
        [$insql, $params] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED);
        $existing = array_map('intval', $DB->get_fieldset_select('course_categories', 'id', "id $insql", $params));
        $removed = 0;
        foreach (array_diff($ids, $existing) as $id) {
            unset_config(self::CONFIG_PREFIX . $id, 'local_shula');
            $removed++;
        }
        if ($removed) {
            self::reset_caches();
        }
        return $removed;
    }

    /**
     * Clears the per-request memo.
     *
     * Other requests see a change through core's config cache, which
     * set_config() and unset_config() invalidate, and core_course_category's
     * cache, which core purges when a category moves.
     *
     * @return void
     */
    public static function reset_caches(): void {
        self::$memo = [];
        self::$coursecategory = [];
    }

    /**
     * Removes one setting.
     *
     * A seam: a test subclass makes it fail part-way through a reset.
     *
     * @param string $name The setting name.
     * @return void
     */
    protected static function unset_key(string $name): void {
        unset_config($name, 'local_shula');
    }

    /**
     * Reads a 0/1 setting.
     *
     * @param string $name The setting name.
     * @return bool|null True for 1, false for 0, null when it is absent or holds anything else.
     */
    private static function read_flag(string $name): ?bool {
        $value = get_config('local_shula', $name);
        if ($value === false) {
            return null;
        }
        if ($value === '1') {
            return true;
        }
        if ($value === '0') {
            return false;
        }
        debugging("local_shula: ignoring the unexpected value of the setting {$name}.", DEBUG_DEVELOPER);
        return null;
    }

    /**
     * Returns the ids carried by every setting with a prefix.
     *
     * @param string $prefix The setting prefix.
     * @return int[] The ids, in ascending order.
     */
    private static function ids_with_prefix(string $prefix): array {
        $ids = [];
        foreach (array_keys((array)get_config('local_shula')) as $name) {
            if (strpos($name, $prefix) === 0) {
                $suffix = substr($name, strlen($prefix));
                if (ctype_digit($suffix)) {
                    $ids[] = (int)$suffix;
                }
            }
        }
        sort($ids);
        return $ids;
    }

    /**
     * Returns a course's category, read once per request.
     *
     * @param int $courseid The course id.
     * @return int|null The category id, or null for the site course or a
     *                  course that does not exist.
     */
    private static function course_category(int $courseid): ?int {
        global $DB;

        if ($courseid == SITEID || $courseid <= 0) {
            return null;
        }
        if (!array_key_exists($courseid, self::$coursecategory)) {
            $category = $DB->get_field('course', 'category', ['id' => $courseid]);
            self::$coursecategory[$courseid] = $category === false ? null : (int)$category;
        }
        return self::$coursecategory[$courseid];
    }
}
