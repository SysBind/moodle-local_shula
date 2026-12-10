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
 * Event: shula ai category disabled.
 *
 * @package    local_shula
 * @copyright  2026 Avi Levy <avi@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula\event;

/**
 * Class category_disabled
 *
 * A category was set to Disabled, with the scope chosen.
 *
 * @property-read array $other {
 *      - previous
 *      - scope
 * }
 */
class category_disabled extends shula_event {
    /**
     * Sets the basic properties of the event.
     *
     * @return void
     */
    protected function init() {
        $this->data['crud'] = 'u';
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
            'previous' => ['1', '0', 'inherit'],
            'scope' => ['reset', 'only'],
        ];
    }

    /**
     * Returns the localised name of the event.
     *
     * @return string The name.
     */
    public static function get_name() {
        return get_string('event_category_disabled', 'local_shula');
    }

    /**
     * Returns a description of what happened, with ids only.
     *
     * @return string The description.
     */
    public function get_description() {
        $scope = $this->other['scope'] === 'reset' ? 'disable this category and reset all subcategories'
            : 'disable this category only';
        return "The user with id '{$this->userid}' disabled Shula AI for the category with id '{$this->objectid}' "
            . "(scope: {$scope}; previous setting: {$this->other['previous']}).";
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
