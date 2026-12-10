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
 * Hook callback registration for the local_shula plugin.
 *
 * The course deletion notice, and the "Shula AI" section of the course
 * settings form.
 *
 * @package    local_shula
 * @copyright  2026 Michael Levinov <michael@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$callbacks = [
    [
        // Before delete_course() removes anything, so the deletion notice can
        // carry the course as it was.
        'hook'     => \core_course\hook\before_course_deleted::class,
        'callback' => '\local_shula\hook\course_deletion::before_course_deleted',
        'priority' => 0,
    ],
    [
        'hook'     => \core_course\hook\after_form_definition::class,
        'callback' => '\local_shula\hook\course_form::after_form_definition',
        'priority' => 0,
    ],
    [
        'hook'     => \core_course\hook\after_form_definition_after_data::class,
        'callback' => '\local_shula\hook\course_form::after_form_definition_after_data',
        'priority' => 0,
    ],
    [
        'hook'     => \core_course\hook\after_form_validation::class,
        'callback' => '\local_shula\hook\course_form::after_form_validation',
        'priority' => 0,
    ],
    [
        'hook'     => \core_course\hook\after_form_submission::class,
        'callback' => '\local_shula\hook\course_form::after_form_submission',
        'priority' => 0,
    ],
];
