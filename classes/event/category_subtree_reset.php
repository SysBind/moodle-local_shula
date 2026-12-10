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
 * Event: shula ai subcategory settings reset.
 *
 * @package    local_shula
 * @copyright  2026 Avi Levy <avi@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula\event;

/**
 * Class category_subtree_reset
 *
 * The settings below a category were cleared by "Disable this category and reset all subcategories".
 *
 * @property-read array $other {
 *      - categoriescleared
 *      - coursescleared
 *      - cmscleared
 * }
 */
class category_subtree_reset extends shula_event {
    /**
     * Sets the basic properties of the event.
     *
     * @return void
     */
    protected function init() {
        $this->data['crud'] = 'd';
        $this->data['edulevel'] = self::LEVEL_OTHER;
        $this->data['objecttable'] = 'course_categories';
    }

    /**
     * Returns the keys this event's other data must carry, with their kind.
     *
     * @return array<string, string|string[]> The keys and their kinds.
     */
    protected static function other_keys(): array {
        return [
            'categoriescleared' => 'int',
            'coursescleared' => 'int',
            'cmscleared' => 'int',
        ];
    }

    /**
     * Returns the localised name of the event.
     *
     * @return string The name.
     */
    public static function get_name() {
        return get_string('event_category_subtree_reset', 'local_shula');
    }

    /**
     * Returns a description of what happened, with ids only.
     *
     * @return string The description.
     */
    public function get_description() {
        return "The user with id '{$this->userid}' reset the Shula AI settings below the category with id " .
            "'{$this->objectid}': {$this->other['categoriescleared']} subcategory, " .
            "{$this->other['coursescleared']} course and {$this->other['cmscleared']} activity settings " .
            "cleared.";
    }

    /**
     * Returns the page the event is about.
     *
     * @return \moodle_url The URL.
     */
    public function get_url() {
        return new \moodle_url('/local/shula/category.php', ['id' => $this->objectid]);
    }

    /**
     * Returns the restore mapping of the object id.
     *
     * Categories are not part of a course backup.
     *
     * @return array|int The mapping.
     */
    public static function get_objectid_mapping() {
        return \core\event\base::NOT_MAPPED;
    }
}
