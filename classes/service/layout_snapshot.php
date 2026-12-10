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
 * A course's layout: which activity sits in which section, and in what order.
 *
 * @package    local_shula
 * @copyright  2026 Michael Levinov <michael@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula\service;

/**
 * Class layout_snapshot
 *
 * Moodle fires no event when an activity is moved, so Shula learns of a move
 * from a snapshot of the whole layout. This class builds the snapshot's
 * sections and the fingerprint that tells whether a layout has changed, and
 * is the only place either is derived.
 */
final class layout_snapshot {
    /** @var string[] What a section says about itself, here as in its own webhook. */
    private const SECTION_KEYS = ['moodle_section_id', 'section_number', 'name', 'summary', 'is_visible', 'unlock_date'];

    /**
     * Lists a course's sections with the activities each holds, in order.
     *
     * Every section is listed, in section order: hidden, empty, orphaned and
     * delegated ones too. A section says about itself what its own webhook
     * says, and an activity what its own webhook says, so Shula reads the
     * same visibility, date and flags from either. No activity's own record
     * and no file is read: a snapshot says where things are, not what they
     * hold.
     *
     * @param \course_modinfo $modinfo The course's modinfo.
     * @return array[] One entry per section: its id, number, name, summary,
     *                 visibility and unlock date, and under 'modules' its
     *                 activities, each with its id, its position in the
     *                 section counted from 1, and the facts of
     *                 payload_builder::build_module_facts().
     */
    public static function build_sections(\course_modinfo $modinfo): array {
        $sections = [];
        foreach ($modinfo->get_section_info_all() as $sectioninfo) {
            $section = array_intersect_key(
                payload_builder::build_section_item($sectioninfo, $modinfo, false),
                array_flip(self::SECTION_KEYS)
            );

            $section['modules'] = [];
            $position = 0;
            foreach ($modinfo->sections[$sectioninfo->section] ?? [] as $cmid) {
                $position++;
                $section['modules'][] = [
                    'course_module_id' => (int)$cmid,
                    'visual_sequence'  => $position,
                ] + payload_builder::build_module_facts($modinfo->cms[$cmid]);
            }

            $sections[] = $section;
        }
        return $sections;
    }

    /**
     * Fingerprints the placement in a list of sections.
     *
     * Placement is each section's id and number, and the ids of its
     * activities in order. The fingerprint changes when, and only when, an
     * activity or a section is added, removed, moved or reordered. It reads
     * no visibility, date, flag, name or summary: each of those has its own
     * event, which reports it.
     *
     * @param array[] $sections The sections, as build_sections() returns them.
     * @return string The SHA-256 of the placement, as 64 lowercase
     *                hexadecimal characters.
     */
    public static function fingerprint(array $sections): string {
        $placement = [];
        foreach ($sections as $section) {
            $placement[] = [
                (int)$section['moodle_section_id'],
                (int)$section['section_number'],
                array_map('intval', array_column($section['modules'], 'course_module_id')),
            ];
        }
        return hash('sha256', json_encode($placement));
    }
}
