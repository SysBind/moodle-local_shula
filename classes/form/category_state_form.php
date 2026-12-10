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
 * The form of a category's Shula AI setting.
 *
 * @package    local_shula
 * @copyright  2026 Avi Levy <avi@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula\form;

use local_shula\service\category_settings;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/formslib.php');

/**
 * Class category_state_form
 *
 * Three choices: inherit, enabled, disabled. Disabled also asks what happens
 * to the subcategories, with no answer chosen in advance.
 */
class category_state_form extends \moodleform {
    /**
     * Defines the form.
     *
     * @return void
     */
    protected function definition() {
        $mform = $this->_form;

        $mform->addElement('hidden', 'id');
        $mform->setType('id', PARAM_INT);

        $states = [];
        foreach (
            [
                category_settings::STATE_INHERIT  => 'categorystate_inherit',
                category_settings::STATE_ENABLED  => 'categorystate_enabled',
                category_settings::STATE_DISABLED => 'categorystate_disabled',
            ] as $value => $identifier
        ) {
            $states[] = $mform->createElement('radio', 'state', '', get_string($identifier, 'local_shula'), $value);
        }
        $mform->addGroup($states, 'stategroup', get_string('categorystate', 'local_shula'), \html_writer::empty_tag('br'), false);
        $mform->setType('state', PARAM_ALPHANUMEXT);

        $scopes = [
            $mform->createElement(
                'radio',
                'disablescope',
                '',
                get_string('disablescope_reset', 'local_shula'),
                category_settings::SCOPE_RESET
            ),
            $mform->createElement(
                'radio',
                'disablescope',
                '',
                get_string('disablescope_only', 'local_shula'),
                category_settings::SCOPE_ONLY
            ),
        ];
        $mform->addGroup(
            $scopes,
            'disablescopegroup',
            get_string('disablescope', 'local_shula'),
            \html_writer::empty_tag('br'),
            false
        );
        $mform->setType('disablescope', PARAM_ALPHA);
        $mform->addHelpButton('disablescopegroup', 'disablescope', 'local_shula');
        // No default: the choice is made every time a category is disabled.
        $mform->hideIf('disablescopegroup', 'state', 'neq', category_settings::STATE_DISABLED);

        $this->add_action_buttons();
    }

    /**
     * Validates the choices.
     *
     * @param array $data  The submitted data.
     * @param array $files The submitted files.
     * @return array Errors, keyed by element.
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        $state = $data['state'] ?? null;
        $allowed = [category_settings::STATE_INHERIT, category_settings::STATE_ENABLED, category_settings::STATE_DISABLED];
        if (!in_array($state, $allowed, true)) {
            $errors['stategroup'] = get_string('categorystate_invalid', 'local_shula');
        } else if ($state === category_settings::STATE_DISABLED) {
            $scope = $data['disablescope'] ?? null;
            if ($scope !== category_settings::SCOPE_RESET && $scope !== category_settings::SCOPE_ONLY) {
                $errors['disablescopegroup'] = get_string('disablescope_required', 'local_shula');
            }
        }
        return $errors;
    }
}
