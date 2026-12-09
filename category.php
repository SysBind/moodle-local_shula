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
 * A category's Shula AI setting.
 *
 * @package    local_shula
 * @copyright  2026 Shula AI
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use local_shula\form\category_state_form;
use local_shula\output\category_summary;
use local_shula\service\category_settings;

require_once(__DIR__ . '/../../config.php');

$id = required_param('id', PARAM_INT);
$confirm = optional_param('confirm', 0, PARAM_BOOL);

require_login();
$category = core_course_category::get($id, MUST_EXIST, true);
$context = context_coursecat::instance($category->id);
require_capability('moodle/category:manage', $context);

$url = new moodle_url('/local/shula/category.php', ['id' => $category->id]);
$PAGE->set_url($url);
$PAGE->set_category_by_id($category->id);
$PAGE->set_pagelayout('admin');
$PAGE->set_title(get_string('categorystate_heading', 'local_shula', $category->get_formatted_name()));
$PAGE->set_heading(format_string($category->name, true, ['context' => $context]));
$PAGE->navbar->add(get_string('categorystate', 'local_shula'), $url);

// Step two of "disable and reset all subcategories": the confirmed POST.
if ($confirm) {
    require_sesskey();
    category_settings::save($category->id, category_settings::STATE_DISABLED, category_settings::SCOPE_RESET);
    redirect($url, get_string('categorystate_saved', 'local_shula'), null, \core\output\notification::NOTIFY_SUCCESS);
}

$form = new category_state_form($url);
$form->set_data(['id' => $category->id, 'state' => category_settings::current_state($category->id)]);

if ($form->is_cancelled()) {
    redirect(new moodle_url('/course/index.php', ['categoryid' => $category->id]));
}

if ($data = $form->get_data()) {
    $scope = $data->disablescope ?? null;
    if ($data->state === category_settings::STATE_DISABLED && $scope === category_settings::SCOPE_RESET) {
        $counts = category_settings::counts($category->id);
        \local_shula\event\category_reset_confirmation_viewed::create([
            'context'  => $context,
            'objectid' => $category->id,
            'other'    => ['categories' => $counts['categories'], 'courses' => $counts['courses']],
        ])->trigger();

        $continue = new single_button(
            new moodle_url($url, ['confirm' => 1, 'sesskey' => sesskey()]),
            get_string('disablescope_confirm_button', 'local_shula'),
            'post',
            single_button::BUTTON_DANGER
        );
        echo $OUTPUT->header();
        echo $OUTPUT->confirm(
            get_string('disablescope_confirm', 'local_shula', (object)[
                'explicit'   => $counts['explicit'],
                'categories' => $counts['categories'],
                'courses'    => $counts['courses'],
            ]),
            $continue,
            $url
        );
        echo $OUTPUT->footer();
        exit;
    }

    category_settings::save($category->id, $data->state, $scope);
    redirect($url, get_string('categorystate_saved', 'local_shula'), null, \core\output\notification::NOTIFY_SUCCESS);
}

\local_shula\event\category_settings_viewed::create(['context' => $context, 'objectid' => $category->id])->trigger();

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('categorystate_heading', 'local_shula', $category->get_formatted_name()));
echo $OUTPUT->render_from_template(
    'local_shula/category_summary',
    (new category_summary($category->id))->export_for_template($OUTPUT)
);
$form->display();
echo $OUTPUT->footer();
