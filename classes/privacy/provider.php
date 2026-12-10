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
 * Privacy provider for the local_shula plugin.
 *
 * @package    local_shula
 * @copyright  2026 Michael Levinov <michael@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\userlist;

/**
 * Privacy Subsystem for local_shula.
 *
 * The plugin keeps no personal data in Moodle: its tables are keyed on a
 * course and have no user column. It sends course content to Shula, declared
 * here as the shula_backend external location. That content can carry
 * personal data, such as teacher-written text that names someone, but Shula
 * holds it, so the request methods have nothing to find, export or delete.
 * Core's own plugins that only send data out (search_solr, aiprovider_openai)
 * take the same shape.
 */
class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\core_userlist_provider,
    \core_privacy\local\request\plugin\provider {
    /**
     * Describes what the plugin sends to Shula.
     *
     * Every key of the webhook payloads falls under one of these fields. The
     * key-to-field map lives in tests/privacy/provider_test.php, which fails
     * when a payload key is covered by no declared field.
     *
     * @param collection $collection The initialised collection to use.
     * @return collection The collection, with the Shula location added.
     */
    public static function get_metadata(collection $collection): collection {
        $collection->add_external_location_link(
            'shula_backend',
            [
                'site'         => 'privacy:metadata:shula:site',
                'course'       => 'privacy:metadata:shula:course',
                'structure'    => 'privacy:metadata:shula:structure',
                'availability' => 'privacy:metadata:shula:availability',
                'materials'    => 'privacy:metadata:shula:materials',
            ],
            'privacy:metadata:shula'
        );

        return $collection;
    }

    /**
     * Get the list of contexts that contain user information for the specified user.
     *
     * None do. The plugin keeps nothing about any user in Moodle, and what it
     * sent to Shula is held there.
     *
     * @param int $userid The user to search.
     * @return contextlist Empty contextlist.
     */
    public static function get_contexts_for_userid(int $userid): contextlist {
        return new contextlist();
    }

    /**
     * Get the list of users who have data within a context.
     *
     * Adds nobody, for the same reason as get_contexts_for_userid().
     *
     * @param userlist $userlist The userlist to add users to.
     * @return void
     */
    public static function get_users_in_context(userlist $userlist) {
        return;
    }

    /**
     * Exports all user data for the specified user in the given contexts.
     *
     * A deliberate no-op. The plugin stores no personal data locally: its
     * tables are keyed on a course and carry no user column at all.
     *
     * @param approved_contextlist $contextlist The approved contexts to export.
     * @return void
     */
    public static function export_user_data(approved_contextlist $contextlist) {
        return;
    }

    /**
     * Deletes all data for all users in the specified context.
     *
     * A deliberate no-op, for the same reason as export_user_data(). The
     * course registry row in particular must outlive any privacy deletion:
     * it is what sends Shula the course's deletion notice. The plugin's rows
     * go with the course, through observer::course_deleted_cleanup() -- a
     * housekeeping concern rather than a privacy one.
     *
     * @param \context $context The context to delete data for.
     * @return void
     */
    public static function delete_data_for_all_users_in_context(\context $context) {
        return;
    }

    /**
     * Deletes all user data for the specified user in the given contexts.
     *
     * A deliberate no-op, for the same reason as export_user_data().
     *
     * @param approved_contextlist $contextlist The approved contexts and user.
     * @return void
     */
    public static function delete_data_for_user(approved_contextlist $contextlist) {
        return;
    }

    /**
     * Deletes the data of several users within one context.
     *
     * A deliberate no-op, for the same reason as export_user_data().
     *
     * @param approved_userlist $userlist The approved context and users.
     * @return void
     */
    public static function delete_data_for_users(approved_userlist $userlist) {
        return;
    }
}
