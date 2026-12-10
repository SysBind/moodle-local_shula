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
 * Callbacks core still calls through lib.php: the category menu item and the
 * activity settings section.
 *
 * Moodle 4.5 and 5.3 have no hook for either: the category settings menu and
 * the activity form are extended through these functions only.
 *
 * @package    local_shula
 * @copyright  2026 Avi Levy <avi@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use local_shula\service\category_state;
use local_shula\service\payload_builder;

/**
 * Adds "Shula AI" to a category's More menu, for its managers.
 *
 * @param navigation_node   $parentnode The category's settings node.
 * @param context_coursecat $context    The category's context.
 * @return void
 */
function local_shula_extend_navigation_category_settings(navigation_node $parentnode, context_coursecat $context): void {
    if (!has_capability('moodle/category:manage', $context)) {
        return;
    }
    $parentnode->add_node(navigation_node::create(
        get_string('categorystate', 'local_shula'),
        new moodle_url('/local/shula/category.php', ['id' => $context->instanceid]),
        navigation_node::TYPE_SETTING,
        null,
        'local_shula_categorystate',
        new pix_icon('i/settings', '')
    ));
}

/**
 * Adds the "Shula AI" section to the settings form of a supported activity,
 * where Shula AI is on for the course.
 *
 * @param moodleform_mod   $formwrapper The activity form.
 * @param MoodleQuickForm  $mform       Its QuickForm.
 * @return void
 */
function local_shula_coursemodule_standard_elements($formwrapper, $mform): void {
    $modname = (string)($formwrapper->get_current()->modulename ?? '');
    if (!payload_builder::is_supported_modname($modname)) {
        return;
    }
    $course = $formwrapper->get_course();
    if (!category_state::is_enabled_for_course((int)$course->id)) {
        return;
    }
    $cm = $formwrapper->get_coursemodule();
    $context = $cm ? context_module::instance($cm->id) : context_course::instance($course->id);
    if (!has_capability('moodle/course:manageactivities', $context)) {
        return;
    }

    $mform->addElement('header', 'local_shula_header', get_string('activityexclusion_header', 'local_shula'));
    $mform->addElement('advcheckbox', 'local_shula_exclude', get_string('activityexclusion', 'local_shula'));
    $mform->addHelpButton('local_shula_exclude', 'activityexclusion', 'local_shula');
    $mform->setType('local_shula_exclude', PARAM_BOOL);
    $mform->setDefault('local_shula_exclude', $cm && category_state::is_cm_excluded((int)$cm->id) ? 1 : 0);
}

/**
 * Saves the activity's exclusion.
 *
 * Only when the section was on the form: a supported activity in a course
 * where Shula AI is on, saved by a user with moodle/course:manageactivities.
 * A field sent without those is ignored.
 *
 * @param stdClass $data   The submitted activity data.
 * @param stdClass $course The course.
 * @return stdClass The data, unchanged.
 */
function local_shula_coursemodule_edit_post_actions($data, $course) {
    if (!property_exists($data, 'local_shula_exclude') || empty($data->coursemodule)) {
        return $data;
    }
    $modname = (string)($data->modulename ?? '');
    if (!payload_builder::is_supported_modname($modname) || !category_state::is_enabled_for_course((int)$course->id)) {
        return $data;
    }
    $cmid = (int)$data->coursemodule;
    $context = context_module::instance($cmid);
    if (!has_capability('moodle/course:manageactivities', $context)) {
        return $data;
    }

    $exclude = !empty($data->local_shula_exclude);
    if ($exclude === category_state::is_cm_excluded($cmid)) {
        return $data;
    }
    category_state::set_cm_excluded($cmid, $exclude);
    $event = $exclude ? \local_shula\event\activity_exclusion_added::class : \local_shula\event\activity_exclusion_removed::class;
    $event::create([
        'context'  => $context,
        'objectid' => $cmid,
        'other'    => ['modname' => $modname],
    ])->trigger();
    return $data;
}
