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
 * The summary at the top of a category's Shula AI page.
 *
 * @package    local_shula
 * @copyright  2026 Avi Levy <avi@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula\output;

use local_shula\service\category_settings;
use local_shula\service\category_state;

/**
 * Class category_summary
 *
 * Whether Shula AI is on in the category, what decides it, and how many
 * subcategories and courses a change reaches.
 */
class category_summary implements \renderable, \templatable {
    /**
     * Constructor.
     *
     * @param int $categoryid The category id.
     */
    public function __construct(
        /** @var int The category id. */
        private readonly int $categoryid,
    ) {
    }

    /**
     * Exports the data of the template local_shula/category_summary.
     *
     * @param \renderer_base $output The renderer.
     * @return array The template context.
     */
    public function export_for_template(\renderer_base $output): array {
        $resolved = category_state::resolve($this->categoryid);
        $enabled = (bool)$resolved['enabled'];
        $source = $resolved['source'];
        if ($source === null) {
            $sourcetext = get_string('categorystate_source_default', 'local_shula');
        } else {
            $sourcetext = get_string(
                'categorystate_source_category',
                'local_shula',
                \core_course_category::get($source, MUST_EXIST, true)->get_formatted_name()
            );
        }
        $counts = category_settings::counts($this->categoryid);
        return [
            'enabled'    => $enabled,
            'statelabel' => get_string($enabled ? 'categorystate_badge_enabled' : 'categorystate_badge_disabled', 'local_shula'),
            'effective'  => get_string('categorystate_effective', 'local_shula', (object)[
                'state'  => get_string($enabled ? 'categorystate_word_enabled' : 'categorystate_word_disabled', 'local_shula'),
                'source' => $sourcetext,
            ]),
            'reach'      => get_string('categorystate_scope', 'local_shula', (object)$counts),
            'movehint'   => get_string('categorystate_movehint', 'local_shula'),
        ];
    }
}
