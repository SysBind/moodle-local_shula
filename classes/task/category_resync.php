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
 * Adhoc task that follows up a category's Shula AI change.
 *
 * @package    local_shula
 * @copyright  2026 Avi Levy <avi@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula\task;

use local_shula\service\category_state;
use local_shula\service\category_sync;
use local_shula\service\course_registry;

/**
 * Class category_resync
 *
 * Walks the courses a category change affects, a batch per run. For each
 * course with a Shula tool it queues the state message, and for each such
 * course that is now on and known to Shula, a full sync. A full batch queues
 * the next one.
 *
 * Custom data: categoryid, offset, and scope. With scope this_only, branches
 * under a subcategory that has its own setting are skipped: their state did
 * not change.
 */
class category_resync extends \core\task\adhoc_task {
    /** Courses handled per run. */
    public const BATCH_SIZE = 200;

    /**
     * Returns the name of the task for display in the Moodle UI.
     *
     * @return string The task name.
     */
    public function get_name() {
        return get_string('task_category_resync', 'local_shula');
    }

    /**
     * Runs one batch.
     *
     * @return void
     */
    public function execute() {
        $data = $this->get_custom_data();
        $categoryid = (int)$data->categoryid;
        $offset = (int)($data->offset ?? 0);
        $scope = (string)($data->scope ?? category_sync::SCOPE_SUBTREE);

        // A long cron run must see the latest settings.
        category_state::reset_caches();

        $courseids = self::affected_course_ids($categoryid, $scope);
        $batchsize = $this->batch_size();
        $batch = array_slice($courseids, $offset, $batchsize);

        foreach ($batch as $courseid) {
            if (!category_sync::course_uses_shula($courseid)) {
                continue;
            }
            category_sync::queue_course_state($courseid);
            if (category_state::is_enabled_for_course($courseid) && course_registry::is_known($courseid)) {
                category_sync::queue_bulk_sync($courseid);
            }
        }

        if (count($courseids) > $offset + $batchsize) {
            $next = new category_resync();
            $next->set_custom_data(['categoryid' => $categoryid, 'offset' => $offset + $batchsize, 'scope' => $scope]);
            \core\task\manager::queue_adhoc_task($next);
        }

        mtrace("Shula: resync of category {$categoryid} handled " . count($batch) . " courses from offset {$offset}.");
    }

    /**
     * Returns the courses a change to a category affects.
     *
     * @param int    $categoryid The category id.
     * @param string $scope      category_sync::SCOPE_SUBTREE or SCOPE_THIS_ONLY.
     * @return int[] The course ids, in ascending order.
     */
    public static function affected_course_ids(int $categoryid, string $scope): array {
        global $DB;

        $categoryids = category_state::subtree_category_ids($categoryid);
        if (!$categoryids) {
            return [];
        }

        if ($scope === category_sync::SCOPE_THIS_ONLY) {
            $skip = [];
            foreach (category_state::descendant_explicit_ids($categoryid) as $explicitid) {
                $skip = array_merge($skip, category_state::subtree_category_ids($explicitid));
            }
            // The category itself is never skipped: it is not its own descendant.
            $categoryids = array_values(array_diff($categoryids, $skip));
        }

        [$insql, $params] = $DB->get_in_or_equal($categoryids, SQL_PARAMS_NAMED);
        return array_map('intval', $DB->get_fieldset_select('course', 'id', "category $insql ORDER BY id", $params));
    }

    /**
     * Returns how many courses one run handles.
     *
     * A seam: a test subclass makes the batch small.
     *
     * @return int The batch size.
     */
    protected function batch_size(): int {
        return self::BATCH_SIZE;
    }
}
