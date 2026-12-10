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
 * English strings for the local_shula plugin.
 *
 * @package    local_shula
 * @copyright  2026 Michael Levinov <michael@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['activityexclusion'] = 'Exclude this activity from Shula AI';
$string['activityexclusion_header'] = 'Shula AI';
$string['activityexclusion_help'] = 'Shula AI stops reading this activity\'s content and files. What it already has is kept. The rest of the course is not affected.';
$string['categorystate'] = 'Shula AI';
$string['categorystate_badge_disabled'] = 'Disabled';
$string['categorystate_badge_enabled'] = 'Enabled';
$string['categorystate_disabled'] = 'Disabled for this category and everything below it';
$string['categorystate_effective'] = 'Shula AI is currently {$a->state} here ({$a->source}).';
$string['categorystate_enabled'] = 'Enabled for this category and everything below it';
$string['categorystate_heading'] = 'Shula AI for {$a}';
$string['categorystate_inherit'] = 'Inherit from the parent category';
$string['categorystate_invalid'] = 'Choose one of the options.';
$string['categorystate_movehint'] = 'Moved this category? Save its setting again so its courses are brought up to date.';
$string['categorystate_saved'] = 'Shula AI setting saved.';
$string['categorystate_scope'] = 'This applies to {$a->categories} subcategories and {$a->courses} courses.';
$string['categorystate_source_category'] = 'set on {$a}';
$string['categorystate_source_default'] = 'site default';
$string['categorystate_word_disabled'] = 'disabled';
$string['categorystate_word_enabled'] = 'enabled';
$string['coursestate_categoryoff'] = 'Shula AI is turned off for the category this course is in. Contact your administrator.';
$string['coursestate_disable'] = 'Turn off Shula AI for this course';
$string['coursestate_disable_help'] = 'Shula AI stops reading this course and students can no longer open it here. Leave this unticked to follow the category\'s setting.';
$string['coursestate_header'] = 'Shula AI';
$string['coursestate_notallowed'] = 'Shula AI is already turned off for this course\'s category.';
$string['disablescope'] = 'What should happen to the subcategories?';
$string['disablescope_confirm'] = 'This clears the Shula AI setting on {$a->explicit} of {$a->categories} subcategories and turns Shula AI off for {$a->courses} courses. Continue?';
$string['disablescope_confirm_button'] = 'Disable and reset';
$string['disablescope_help'] = '**Disable this category and reset all subcategories:** clears the Shula AI setting on every subcategory, so the whole category tree is disabled.

**Disable this category only:** subcategories that have their own setting keep it. Subcategories that were explicitly enabled stay enabled.';
$string['disablescope_only'] = 'Disable this category only';
$string['disablescope_only_help'] = 'Subcategories that have their own setting keep it. Subcategories that were explicitly enabled stay enabled.';
$string['disablescope_required'] = 'Choose what happens to the subcategories.';
$string['disablescope_reset'] = 'Disable this category and reset all subcategories';
$string['disablescope_reset_help'] = 'Clears the Shula AI setting on every subcategory, so the whole category tree is disabled.';
$string['event_activity_exclusion_added'] = 'Activity excluded from Shula AI';
$string['event_activity_exclusion_removed'] = 'Activity included in Shula AI again';
$string['event_category_disabled'] = 'Shula AI category disabled';
$string['event_category_enabled'] = 'Shula AI category enabled';
$string['event_category_inherit_set'] = 'Shula AI category set to inherit';
$string['event_category_reset_confirmation_viewed'] = 'Shula AI subcategory reset confirmation viewed';
$string['event_category_settings_viewed'] = 'Shula AI category settings viewed';
$string['event_category_subtree_reset'] = 'Shula AI subcategory settings reset';
$string['event_course_setting_updated'] = 'Shula AI course setting updated';
$string['event_course_setting_viewed'] = 'Shula AI course setting viewed';
$string['event_course_shula_disabled'] = 'Shula AI disabled for a course';
$string['event_course_shula_enabled'] = 'Shula AI course-level disable removed';
$string['event_course_state_send_failed'] = 'Shula AI course state not delivered';
$string['event_course_state_sent'] = 'Shula AI course state sent';
$string['institution_id'] = 'Shula Institution ID';
$string['institution_id_desc'] = 'The institution ID, a UUID, that Shula assigned to this site.';
$string['lti_identifier'] = 'Shula tool host';
$string['lti_identifier_desc'] = 'The host of the Shula tool URL, with its port if the URL has one (e.g. tool.example.com, or localhost:8000 for local development). A course is reported to Shula when one of its External tool activities uses a tool on this host. Leave empty to report no course.';
$string['lti_identifier_invalid'] = 'Enter only the host of the Shula tool URL, with its port if the URL has one, such as tool.example.com or localhost:8000: no scheme and no path.';
$string['opt_out_tag'] = 'AI Exclusion Tag';
$string['opt_out_tag_desc'] = 'Teachers can add this tag to an activity or resource to keep its content from Shula: Shula still receives its name, but none of its text or files. Useful for copyrighted PDFs or private exam answers.';
$string['pluginname'] = 'Shula AI';
$string['privacy:metadata:shula'] = 'For each course that uses the Shula LTI tool, the plugin sends the course\'s structure and teacher-provided content to the Shula service configured by the site administrator. Hidden sections and activities are included, without the text of their pages, labels and descriptions. It sends no user accounts, enrolments, grades or submissions. Teacher-written text and file names are sent as written, with any personal data they contain.';
$string['privacy:metadata:shula:availability'] = 'The shape of the access restrictions on sections and activities, and their date conditions. Every other condition is sent as its type only, such as profile or group, without the value it tests.';
$string['privacy:metadata:shula:course'] = 'The course id, full name, category, summary, language, format, visibility and highlighted section.';
$string['privacy:metadata:shula:materials'] = 'Page and label text, activity descriptions, the addresses of URL and external tool activities, and teacher-provided files with their names, types, sizes, dates and licences. Shula downloads the files through web service links. Activities carrying the AI exclusion tag, and modules Shula itself published into the course, are sent without this content. Hidden activities, and those in hidden sections, are sent without their page, label and description text.';
$string['privacy:metadata:shula:site'] = 'The address of this Moodle site and the institution id Shula assigned to it.';
$string['privacy:metadata:shula:structure'] = 'Each section\'s id, number, name, summary and visibility, and each activity\'s id, name, type and visibility.';
$string['task_bulk_sync'] = 'Shula AI: Process Course Bulk Sync';
$string['task_category_resync'] = 'Shula AI: Bring a category\'s courses up to date';
$string['task_send_course_state'] = 'Shula AI: Send course state';
$string['task_send_section_webhook'] = 'Shula AI: Send Section Webhook';
$string['task_send_webhook'] = 'Shula AI: Send Individual File Webhook';
$string['webhook_endpoint'] = 'Webhook Endpoint';
$string['webhook_endpoint_desc'] = 'The full URL of the Shula webhook, which Shula provides with the institution ID and the signing secret (e.g. https://shula.example.com/api/v1/webhook/moodle/). Nothing is sent while it is empty.';
$string['webhook_failed'] = 'The Shula outbound sync dispatch failed: HTTP Error Status {$a}';
$string['webhook_secret'] = 'Webhook Signing Secret';
$string['webhook_secret_desc'] = 'The cryptographic secret used to generate the HMAC-SHA256 signature for outgoing webhooks. This must exactly match the Webhook Signing Secret generated for this institution.';
$string['webhook_transport_failed'] = 'The Shula outbound sync received no HTTP response from the webhook endpoint: {$a}';
