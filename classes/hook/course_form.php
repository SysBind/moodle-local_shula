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
 * The "Shula AI" section of the course settings form.
 *
 * @package    local_shula
 * @copyright  2026 Avi Levy <avi@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula\hook;

use core_course\hook\after_form_definition;
use core_course\hook\after_form_definition_after_data;
use core_course\hook\after_form_submission;
use core_course\hook\after_form_validation;
use local_shula\service\category_state;
use local_shula\service\category_sync;

/**
 * Class course_form
 *
 * Lets a user with moodle/course:update turn Shula AI off for one course. The
 * course can only be turned off: when its category chain is off the course
 * is off whatever it says, and the section is shown read-only.
 *
 * The submission hook runs for every create_course() and update_course() call
 * (web services, the command line, uploads), so it acts only when its own
 * field is in the data.
 */
final class course_form {
    /** The name of the checkbox. */
    public const FIELD = 'local_shula_disable';

    /** The name of the explanation shown when the category is off. */
    public const NOTE = 'local_shula_categoryoff';

    /**
     * Adds the section to the form.
     *
     * @param after_form_definition $hook The hook.
     * @return void
     */
    public static function after_form_definition(after_form_definition $hook): void {
        $context = $hook->formwrapper->get_context();
        if (!has_capability('moodle/course:update', $context)) {
            return;
        }

        $mform = $hook->mform;
        $mform->addElement('header', 'local_shula_header', get_string('coursestate_header', 'local_shula'));
        $mform->addElement('advcheckbox', self::FIELD, get_string('coursestate_disable', 'local_shula'));
        $mform->addHelpButton(self::FIELD, 'coursestate_disable', 'local_shula');
        $mform->setType(self::FIELD, PARAM_BOOL);
        $courseid = self::course_id($context);
        $mform->setDefault(self::FIELD, $courseid && category_state::get_course_override($courseid) === false ? 1 : 0);
        $mform->addElement('static', self::NOTE, '', get_string('coursestate_categoryoff', 'local_shula'));
    }

    /**
     * Makes the section read-only when the course's category is off, and
     * logs the view.
     *
     * @param after_form_definition_after_data $hook The hook.
     * @return void
     */
    public static function after_form_definition_after_data(after_form_definition_after_data $hook): void {
        $mform = $hook->mform;
        if (!$mform->elementExists(self::FIELD)) {
            return;
        }

        $context = $hook->formwrapper->get_context();
        $categoryid = self::selected_category($mform, $context);
        $editable = category_state::is_enabled_for_category($categoryid);
        if ($editable) {
            $mform->removeElement(self::NOTE);
        } else {
            $mform->freeze(self::FIELD);
        }

        $courseid = self::course_id($context);
        if ($courseid && !$hook->formwrapper->is_submitted()) {
            \local_shula\event\course_setting_viewed::create([
                'context'  => $context,
                'objectid' => $courseid,
                'other'    => ['editable' => $editable],
            ])->trigger();
        }
    }

    /**
     * Refuses a course-level disable that the category does not allow.
     *
     * The field is read-only then; a disable arriving anyway is a forged
     * request, unless it is the course's existing setting resubmitted.
     *
     * @param after_form_validation $hook The hook.
     * @return void
     */
    public static function after_form_validation(after_form_validation $hook): void {
        $data = $hook->get_data();
        if (empty($data[self::FIELD])) {
            return;
        }
        $context = $hook->formwrapper->get_context();
        if (!has_capability('moodle/course:update', $context)) {
            return;
        }
        $courseid = self::course_id($context);
        if ($courseid && category_state::get_course_override($courseid) === false) {
            return;
        }
        $categoryid = isset($data['category']) ? (int)(is_array($data['category']) ? reset($data['category']) : $data['category'])
            : self::category_of_context($context);
        if (!category_state::is_enabled_for_category($categoryid)) {
            $hook->add_errors([self::FIELD => get_string('coursestate_notallowed', 'local_shula')]);
        }
    }

    /**
     * Saves the section.
     *
     * @param after_form_submission $hook The hook.
     * @return void
     */
    public static function after_form_submission(after_form_submission $hook): void {
        global $DB;

        $data = $hook->get_data();
        if (!property_exists($data, self::FIELD) || empty($data->id)) {
            return;
        }
        $courseid = (int)$data->id;
        $categoryid = isset($data->category) ? (int)$data->category
            : (int)$DB->get_field('course', 'category', ['id' => $courseid], MUST_EXIST);
        $capcontext = $hook->isnewcourse ? \context_coursecat::instance($categoryid) : \context_course::instance($courseid);
        if (!has_capability('moodle/course:update', $capcontext)) {
            return;
        }
        // A course in a category that is off has nothing to choose.
        if (!category_state::is_enabled_for_category($categoryid)) {
            return;
        }

        $previous = category_state::get_course_override($courseid) === false ? 'disabled' : 'follow';
        $new = empty($data->{self::FIELD}) ? 'follow' : 'disabled';
        $context = \context_course::instance($courseid);

        if ($previous !== $new) {
            category_state::set_course_override($courseid, $new === 'disabled' ? false : null);
            $event = $new === 'disabled' ? \local_shula\event\course_shula_disabled::class
                : \local_shula\event\course_shula_enabled::class;
            $event::create(['context' => $context, 'objectid' => $courseid])->trigger();
            category_sync::after_course_change($courseid);
        }

        \local_shula\event\course_setting_updated::create([
            'context'  => $context,
            'objectid' => $courseid,
            'other'    => ['previous' => $previous, 'new' => $new],
        ])->trigger();
    }

    /**
     * Returns the course a form context belongs to.
     *
     * @param \context $context The form's context: the course's, or the
     *                          category's for a new course.
     * @return int The course id, or 0 for a new course.
     */
    private static function course_id(\context $context): int {
        return $context->contextlevel == CONTEXT_COURSE ? (int)$context->instanceid : 0;
    }

    /**
     * Returns the category of a form context.
     *
     * @param \context $context The course or category context.
     * @return int The category id.
     */
    private static function category_of_context(\context $context): int {
        global $DB;

        if ($context->contextlevel == CONTEXT_COURSECAT) {
            return (int)$context->instanceid;
        }
        return (int)$DB->get_field('course', 'category', ['id' => $context->instanceid], MUST_EXIST);
    }

    /**
     * Returns the category selected in the form, or the context's.
     *
     * @param \MoodleQuickForm $mform   The form.
     * @param \context         $context The form's context.
     * @return int The category id.
     */
    private static function selected_category(\MoodleQuickForm $mform, \context $context): int {
        if ($mform->elementExists('category')) {
            $value = $mform->getElementValue('category');
            if (is_array($value)) {
                $value = reset($value);
            }
            if ($value) {
                return (int)$value;
            }
        }
        return self::category_of_context($context);
    }
}
