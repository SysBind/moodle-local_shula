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

$string['institution_id'] = 'Shula institution ID';
$string['institution_id_desc'] = 'The institution ID, a UUID, that Shula assigned to this site.';
$string['lti_identifier'] = 'Shula tool host';
$string['lti_identifier_desc'] = 'The host of the Shula tool URL, with its port if the URL has one (e.g. tool.example.com, or localhost:8000 for local development). A course is reported to Shula when one of its External tool activities uses a tool on this host. Leave empty to report no course.';
$string['lti_identifier_invalid'] = 'Enter only the host of the Shula tool URL, with its port if the URL has one, such as tool.example.com or localhost:8000: no scheme and no path.';
$string['opt_out_tag'] = 'AI exclusion tag';
$string['opt_out_tag_desc'] = 'Teachers can add this tag to an activity or resource to keep its content from Shula: Shula still receives its name, but none of its text or files. Useful for copyrighted PDFs or private exam answers.';
$string['pluginname'] = 'Shula AI';
$string['privacy:metadata:shula'] = 'For each course that uses the Shula LTI tool, the plugin sends the course\'s structure and teacher-provided content to the Shula service configured by the site administrator. Hidden sections and activities are included, without the text of their pages, labels and descriptions. It sends no user accounts, enrolments, grades or submissions. Teacher-written text and file names are sent as written, with any personal data they contain.';
$string['privacy:metadata:shula:availability'] = 'The shape of the access restrictions on sections and activities, and their date conditions. Every other condition is sent as its type only, such as profile or group, without the value it tests.';
$string['privacy:metadata:shula:course'] = 'The course id, full name, category, summary, language, format, visibility and highlighted section. When a course is deleted, only its id, short name, id number and category are sent.';
$string['privacy:metadata:shula:materials'] = 'Page and label text, activity descriptions, the addresses of URL and external tool activities, and teacher-provided files with their names, types, sizes, content hashes, dates and licences. Shula downloads the files through web service links. Activities carrying the AI exclusion tag, and modules Shula itself published into the course, are sent without this content. Hidden activities, and those in hidden sections, are sent without their page, label and description text.';
$string['privacy:metadata:shula:site'] = 'The address of this Moodle site and the institution id Shula assigned to it.';
$string['privacy:metadata:shula:structure'] = 'Each section\'s id, number, name, summary and visibility, and each activity\'s id, name, type and visibility.';
$string['task_bulk_sync'] = 'Shula AI: Process course bulk sync';
$string['task_check_layouts'] = 'Shula AI: Check course layouts';
$string['task_deferred_too_often'] = 'The Shula task was deferred until it had no attempts left, so it is recorded as failed.';
$string['task_send_section_webhook'] = 'Shula AI: Send section webhook';
$string['task_send_structure_sync'] = 'Shula AI: Send course layout';
$string['task_send_webhook'] = 'Shula AI: Send individual file webhook';
$string['webhook_endpoint'] = 'Webhook endpoint';
$string['webhook_endpoint_desc'] = 'The full URL of the Shula webhook, which Shula provides with the institution ID and the signing secret (e.g. https://shula.example.com/api/v1/webhook/moodle/). Nothing is sent while it is empty. Only https addresses are accepted.';
$string['webhook_endpoint_https'] = 'Enter the full https address of the Shula webhook, such as https://shula.example.com/api/v1/webhook/moodle/.';
$string['webhook_failed'] = 'The Shula outbound sync dispatch failed: HTTP error status {$a}';
$string['webhook_secret'] = 'Webhook signing secret';
$string['webhook_secret_desc'] = 'The cryptographic secret used to generate the HMAC-SHA256 signature for outgoing webhooks. This must exactly match the webhook signing secret generated for this institution.';
$string['webhook_transport_failed'] = 'The Shula outbound sync received no HTTP response from the webhook endpoint: {$a}';
