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
 * Admin settings for the local_shula plugin.
 *
 * Defines the configuration options available in the Moodle Site Administration
 * for the Shula AI tutor integration.
 *
 * @package    local_shula
 * @copyright  2026 Michael Levinov <michael@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

if ($hassiteconfig) {
    $settings = new admin_settingpage('local_shula', get_string('pluginname', 'local_shula'));
    $ADMIN->add('localplugins', $settings);

    $settings->add(new admin_setting_configtext(
        'local_shula/shula_institution_id',
        get_string('institution_id', 'local_shula'),
        get_string('institution_id_desc', 'local_shula'),
        '',
        PARAM_TEXT
    ));

    // A password field, so the secret is masked on the page.
    $settings->add(new admin_setting_configpasswordunmask(
        'local_shula/shula_webhook_secret',
        get_string('webhook_secret', 'local_shula'),
        get_string('webhook_secret_desc', 'local_shula'),
        ''
    ));

    // Only an https address is accepted: the payloads carry course content.
    $settings->add(new \local_shula\admin\https_url_setting(
        'local_shula/shula_webhook_endpoint',
        get_string('webhook_endpoint', 'local_shula'),
        get_string('webhook_endpoint_desc', 'local_shula'),
        ''
    ));

    // The host of the Shula tool's URL, with its port when the URL has one.
    // Empty until the admin enters it: until then no course is reported.
    $settings->add(new \local_shula\admin\tool_host_setting(
        'local_shula/shula_lti_identifier',
        get_string('lti_identifier', 'local_shula'),
        get_string('lti_identifier_desc', 'local_shula'),
        ''
    ));

    $settings->add(new admin_setting_configtext(
        'local_shula/shula_opt_out_tag',
        get_string('opt_out_tag', 'local_shula'),
        get_string('opt_out_tag_desc', 'local_shula'),
        'no-shula',
        PARAM_TEXT
    ));
}
