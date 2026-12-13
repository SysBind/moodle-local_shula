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
 * Tests for the privacy provider.
 *
 * The plugin keeps no personal data in Moodle, so the request methods do
 * nothing; what it sends to Shula is declared instead. These tests hold both
 * halves: the provider satisfies core's checks without touching the plugin's
 * course rows, and the declaration names everything the webhooks send.
 *
 * @package    local_shula
 * @category   test
 * @copyright  2026 Michael Levinov <michael@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\metadata\types\external_location;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\core_userlist_provider;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use core_privacy\tests\provider_testcase;
use local_shula\service\client;
use local_shula\service\course_registry;
use local_shula\tests\fixtures\recording_bulk_sync;
use local_shula\tests\fixtures\recording_send_section_webhook;
use local_shula\tests\fixtures\recording_send_structure_sync;
use local_shula\tests\fixtures\recording_send_webhook;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../fixtures/recording_tasks.php');

/**
 * Class provider_test
 *
 * @group local_shula
 * @covers \local_shula\privacy\provider
 */
final class provider_test extends provider_testcase {
    /** @var string The institution id the tasks put in every payload. */
    private const INSTITUTION = 'inst-test';

    /** @var string The email a section's access restriction tests. */
    private const STUDENT_EMAIL = 'student@example.com';

    /**
     * @var string[] The node a container key's contents belong to, whether it
     *               holds one record or a list of them.
     */
    private const NODES = [
        'course'   => 'course',
        'section'  => 'section',
        'sections' => 'section',
        'module'   => 'module',
        'modules'  => 'module',
        'files'    => 'item',
    ];

    /**
     * @var array<string, string|null> Every key the plugin sends, as node.key,
     *      and the field of the shula_backend declaration that covers it. Null
     *      marks a key that says nothing about the course or anyone in it.
     */
    private const DECLARED_AS = [
        // The envelope, including what client::send() adds.
        'payload.event_type'      => null,
        'payload.sent_at'         => null,
        'payload.occurred_at'     => null,
        'payload.chunk_index'     => null,
        'payload.total_chunks'    => null,
        'payload.sync_id'         => null,
        'payload.layout_version'  => null,
        'payload.issuer'          => 'site',
        'payload.institution_id'  => 'site',
        'payload.course'          => 'course',
        'payload.section'         => 'structure',
        'payload.sections'        => 'structure',
        'payload.section_id'      => 'structure',
        'payload.all_section_ids' => 'structure',
        'payload.module'          => 'structure',
        'payload.cmid'            => 'structure',
        'payload.modname'         => 'structure',
        // The course.
        'course.moodle_course_id' => 'course',
        'course.fullname'         => 'course',
        // Sent only in a deletion notice, with the id and the category.
        'course.shortname'        => 'course',
        'course.idnumber'         => 'course',
        'course.categoryid'       => 'course',
        'course.is_visible'       => 'course',
        'course.summary'          => 'course',
        'course.summaryformat'    => 'course',
        'course.lang'             => 'course',
        'course.format'           => 'course',
        'course.current_marker'   => 'course',
        // Sections.
        'section.moodle_section_id' => 'structure',
        'section.section_number'    => 'structure',
        'section.name'              => 'structure',
        'section.summary'           => 'structure',
        'section.is_visible'        => 'structure',
        'section.modules'           => 'structure',
        'section.unlock_date'       => 'availability',
        'section.availability_rule' => 'availability',
        // Activities.
        'module.course_module_id'  => 'structure',
        'module.instance_id'       => 'structure',
        'module.visual_sequence'   => 'structure',
        'module.name'              => 'structure',
        'module.modname'           => 'structure',
        'module.is_visible'        => 'structure',
        'module.deleted'           => 'structure',
        'module.unlock_date'       => 'availability',
        'module.availability_rule' => 'availability',
        'module.ai_restricted'     => 'materials',
        'module.shula_managed'     => 'materials',
        'module.files'             => 'materials',
        'module.files_count'       => 'materials',
        'module.files_size'        => 'materials',
        // Content and files.
        'item.item_id'       => 'materials',
        'item.type'          => 'materials',
        'item.name'          => 'materials',
        'item.content'       => 'materials',
        'item.fileurl'       => 'materials',
        'item.mime_type'     => 'materials',
        'item.file_size'     => 'materials',
        'item.content_hash'  => 'materials',
        'item.time_created'  => 'materials',
        'item.time_modified' => 'materials',
        'item.license'       => 'materials',
    ];

    /**
     * Configures the institution id, without which every task sends nothing.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        set_config('shula_institution_id', self::INSTITUTION, 'local_shula');
    }

    /**
     * The provider supports core's userlist API.
     *
     * Core's privacy suite requires it of every plugin\provider
     * (privacy/tests/privacy/provider_test.php,
     * test_userdata_provider_implements_userlist), and failed for this plugin.
     *
     * @return void
     */
    public function test_provider_supports_the_userlist_api(): void {
        $this->assertTrue(
            is_subclass_of(provider::class, core_userlist_provider::class),
            'Core requires core_userlist_provider of every plugin\\provider.'
        );
    }

    /**
     * No user has data in a course, even one an access rule names by email.
     *
     * The rule reaches Shula without the address, and the plugin keeps
     * nothing about the student in Moodle.
     *
     * @return void
     */
    public function test_get_users_in_context_finds_nobody(): void {
        [, $context] = $this->known_course_restricted_to_a_student();

        $userlist = new userlist($context, 'local_shula');
        provider::get_users_in_context($userlist);

        $this->assertSame([], $userlist->get_userids());
    }

    /**
     * Deleting users' data keeps the plugin's course rows.
     *
     * The rows are keyed on the course and hold no personal data. The
     * registry row is what sends Shula the course's deletion notice later, so
     * a privacy deletion must not take it.
     *
     * @return void
     */
    public function test_delete_data_for_users_keeps_the_course_rows(): void {
        [$course, $context, $student] = $this->known_course_restricted_to_a_student();

        provider::delete_data_for_users(new approved_userlist($context, 'local_shula', [(int)$student->id]));

        $this->assert_course_rows_kept((int)$course->id);
    }

    /**
     * Deleting one user's data also preserves the course-only registry rows.
     *
     * @return void
     */
    public function test_delete_data_for_user_keeps_the_course_rows(): void {
        [$course, $context, $student] = $this->known_course_restricted_to_a_student();

        provider::delete_data_for_user(new approved_contextlist($student, 'local_shula', [(int)$context->id]));

        $this->assert_course_rows_kept((int)$course->id);
    }

    /**
     * Deleting a whole context's user data keeps the plugin's course rows too.
     *
     * @return void
     */
    public function test_delete_data_for_all_users_in_context_keeps_the_course_rows(): void {
        [$course, $context] = $this->known_course_restricted_to_a_student();

        provider::delete_data_for_all_users_in_context($context);

        $this->assert_course_rows_kept((int)$course->id);
    }

    /**
     * No context holds data about a user, even one an access rule names by email.
     *
     * @return void
     */
    public function test_get_contexts_for_userid_is_empty(): void {
        [, , $student] = $this->known_course_restricted_to_a_student();

        $this->assertCount(0, provider::get_contexts_for_userid((int)$student->id));
    }

    /**
     * An export writes nothing, even for a context the plugin holds rows for.
     *
     * @return void
     */
    public function test_export_writes_nothing(): void {
        [, $context, $student] = $this->known_course_restricted_to_a_student();

        $this->export_context_data_for_user((int)$student->id, $context, 'local_shula');

        $this->assertFalse(writer::with_context($context)->has_any_data());
    }

    /**
     * Every string the declaration names exists in the English pack.
     *
     * @return void
     */
    public function test_every_declared_field_has_a_string(): void {
        $location = $this->shula_location();

        $identifiers = array_merge([$location->get_summary()], array_values($location->get_privacy_fields()));
        foreach ($identifiers as $identifier) {
            $this->assertTrue(
                get_string_manager()->string_exists($identifier, 'local_shula'),
                "The declaration names a missing string: {$identifier}."
            );
        }
    }

    /**
     * The declaration covers every key the plugin sends, and nothing else.
     *
     * The payloads come from the real tasks, with only the network send
     * replaced, and one goes through client::send() for the keys it adds. A key
     * mapped to no declared field fails here, so a payload cannot grow past
     * its declaration unnoticed.
     *
     * The fixture's email restriction reaches Shula as its type alone,
     * and the address appears nowhere in what is sent.
     *
     * @return void
     */
    public function test_declaration_covers_every_key_sent(): void {
        $payloads = $this->payloads_for_every_kind_of_node();

        $sent = [];
        foreach ($payloads as $payload) {
            $sent = array_merge($sent, self::sent_keys($payload));
        }
        $sent = array_values(array_unique($sent));

        // The fixture must reach every kind of node, and the personal data the
        // declaration names, or the checks below prove nothing.
        foreach (
            ['payload.issuer', 'payload.institution_id', 'course.summary', 'section.availability_rule',
                'module.files', 'item.content', 'item.fileurl'] as $key
        ) {
            $this->assertContains($key, $sent, "The fixture must send {$key}.");
        }
        $this->assertContains(
            ['op' => '&', 'c' => [['type' => 'profile']], 'showc' => [true]],
            self::sent_rules($payloads),
            'The fixture must send its profile restriction, as its type alone.'
        );
        $this->assertStringNotContainsString(
            self::STUDENT_EMAIL,
            json_encode($payloads),
            'A profile restriction sent the value it tests.'
        );

        $unmapped = array_values(array_diff($sent, array_keys(self::DECLARED_AS)));
        $this->assertSame([], $unmapped, 'Sent, but mapped to no field of the declaration.');

        $needed = array_values(array_unique(array_filter(
            array_map(fn(string $key): ?string => self::DECLARED_AS[$key], $sent)
        )));
        $declared = array_keys($this->shula_location()->get_privacy_fields());
        $this->assertSame(
            [],
            array_values(array_diff($needed, $declared)),
            'Sent, but not declared in get_metadata().'
        );
        $this->assertSame(
            [],
            array_values(array_diff($declared, $needed)),
            'Declared in get_metadata(), but nothing sends it.'
        );
    }

    /**
     * Creates a course Shula knows, whose section 1 is restricted to one
     * enrolled student's email.
     *
     * @return array The course, its context, and the student.
     */
    private function known_course_restricted_to_a_student(): array {
        global $DB;

        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['numsections' => 1]);
        $student = $generator->create_and_enrol($course, 'student', ['email' => self::STUDENT_EMAIL]);
        $DB->set_field(
            'course_sections',
            'availability',
            self::profile_rule(self::STUDENT_EMAIL),
            ['course' => $course->id, 'section' => 1]
        );
        rebuild_course_cache($course->id, true);

        course_registry::remember((int)$course->id);

        return [$course, \context_course::instance($course->id), $student];
    }

    /**
     * Asserts that the registry still holds a course.
     *
     * @param int $courseid The course id.
     * @return void
     */
    private function assert_course_rows_kept(int $courseid): void {
        $this->assertTrue(course_registry::is_known($courseid), 'The course registry row was removed.');
    }

    /**
     * Builds the access rule for a restriction on one email address.
     *
     * @param string $email The address the restriction tests.
     * @return string The rule, as Moodle stores it.
     */
    private static function profile_rule(string $email): string {
        return json_encode([
            'op'    => '&',
            'c'     => [['type' => 'profile', 'sf' => 'email', 'op' => 'isequalto', 'v' => $email]],
            'showc' => [true],
        ]);
    }

    /**
     * Records what the tasks send for a course holding every kind of content.
     *
     * Section 1 carries a summary and an email restriction, and holds a page,
     * a URL, a file resource and the Shula tool. The payloads are a bulk
     * sync, a module event, a module deletion, a section deletion, a layout
     * snapshot, and the bulk sync's first chunk as client::send() posts it.
     *
     * @return array[] The payloads.
     */
    private function payloads_for_every_kind_of_node(): array {
        global $DB;

        // The resource generator stores its file as the current user.
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['numsections' => 1, 'summary' => 'What the course covers.']);
        $page = $generator->create_module('page', ['course' => $course->id, 'section' => 1,
            'intro' => 'Read this first.', 'content' => '<p>The page text.</p>']);
        $generator->create_module('url', ['course' => $course->id, 'section' => 1,
            'externalurl' => 'https://example.com/reading']);
        $generator->create_module('resource', ['course' => $course->id, 'section' => 1]);
        // A layout snapshot goes out only for a Shula course Shula knows.
        set_config('shula_lti_identifier', 'shula.example.com', 'local_shula');
        $generator->create_module('lti', ['course' => $course->id, 'section' => 1,
            'toolurl' => 'https://shula.example.com/lti/launch']);
        course_registry::remember((int)$course->id);
        $DB->set_field(
            'course_sections',
            'summary',
            'What section 1 covers.',
            ['course' => $course->id, 'section' => 1]
        );
        $DB->set_field(
            'course_sections',
            'availability',
            self::profile_rule(self::STUDENT_EMAIL),
            ['course' => $course->id, 'section' => 1]
        );
        rebuild_course_cache($course->id, true);

        $bulk = new recording_bulk_sync();
        $bulk->set_custom_data(['courseid' => $course->id]);

        $created = new recording_send_webhook();
        $created->set_custom_data(['event_type' => 'file_created', 'courseid' => $course->id,
            'cmid' => $page->cmid, 'modname' => 'page']);

        $deleted = new recording_send_webhook();
        $deleted->set_custom_data(['event_type' => 'file_deleted', 'courseid' => $course->id,
            'cmid' => $page->cmid, 'modname' => 'page']);

        $sectiondeleted = new recording_send_section_webhook();
        $sectiondeleted->set_custom_data(['courseid' => $course->id, 'sectionid' => 777,
            'action' => 'section_deleted']);

        $snapshot = new recording_send_structure_sync();
        $snapshot->set_custom_data(['courseid' => $course->id]);

        // A deletion notice, as the before_course_deleted hook queues it.
        $notice = new recording_send_webhook();
        $notice->set_custom_data(['event_type' => 'lti_tool_deleted', 'courseid' => $course->id,
            'cmid' => null, 'modname' => 'course',
            'course_item' => \local_shula\service\payload_builder::build_deletion_item(get_course($course->id))]);

        $payloads = [];
        foreach ([$bulk, $created, $deleted, $sectiondeleted, $snapshot, $notice] as $task) {
            ob_start();
            try {
                $task->execute();
            } finally {
                ob_end_clean();
            }
            $this->assertNotEmpty($task->sent, get_class($task) . ' sent nothing.');
            $payloads = array_merge($payloads, $task->sent);
        }
        // An External tool has no teacher file areas, and the builder says so.
        $this->resetDebugging();
        $this->assertNotEmpty($snapshot->sent[0]['sections'][1]['modules'], 'The snapshot lists no activity.');
        $payloads[] = $this->as_posted($bulk->sent[0]);

        return $payloads;
    }

    /**
     * Sends a payload through client::send() to a stub, and returns the body
     * that would have been posted.
     *
     * @param array $payload The payload a task built.
     * @return array The posted body, decoded.
     */
    private function as_posted(array $payload): array {
        global $CFG;
        require_once($CFG->libdir . '/filelib.php');

        set_config('shula_webhook_secret', 'test_secret', 'local_shula');
        set_config('shula_webhook_endpoint', 'https://shula.invalid/api/v1/webhook/moodle/', 'local_shula');

        $curl = new class extends \curl {
            /** @var string|null The body post() was handed. */
            public $body = null;

            /**
             * Records the body and reports a 200, instead of sending.
             *
             * @param string       $url     Ignored.
             * @param array|string $params  The body.
             * @param array        $options Ignored.
             * @return string The response body.
             */
            public function post($url, $params = '', $options = []) {
                $this->body = $params;
                $this->info = ['http_code' => 200];
                $this->errno = 0;
                return '{}';
            }
        };

        ob_start();
        try {
            $this->assertTrue(client::send($payload, $curl));
        } finally {
            ob_end_clean();
        }

        return json_decode($curl->body, true);
    }

    /**
     * Returns the shula_backend external location the provider declares.
     *
     * @return external_location The declaration.
     */
    private function shula_location(): external_location {
        $collection = provider::get_metadata(new collection('local_shula'));
        foreach ($collection->get_collection() as $item) {
            if ($item instanceof external_location && $item->get_name() === 'shula_backend') {
                return $item;
            }
        }
        $this->fail('get_metadata() declares no shula_backend external location.');
    }

    /**
     * Lists every access rule a set of payloads sends, at any depth.
     *
     * @param array $data The payloads, or a part of them.
     * @return array[] The rules, as sent; a node with no rule adds nothing.
     */
    private static function sent_rules(array $data): array {
        $rules = [];
        foreach ($data as $key => $value) {
            if ($key === 'availability_rule') {
                if ($value !== null) {
                    $rules[] = $value;
                }
            } else if (is_array($value)) {
                $rules = array_merge($rules, self::sent_rules($value));
            }
        }
        return $rules;
    }

    /**
     * Lists every key a payload sends, as node.key.
     *
     * A key's node is the container it sits in: "payload" at the top, then
     * course, section, module or item, whether that container holds one record
     * or a list of them. A container key not in NODES names its own node, so
     * a new nested record surfaces as keys the map does not know. An access
     * rule is one value; payload_builder::build_availability_rule() decides
     * the keys inside it.
     *
     * @param array  $data The payload, or a part of it.
     * @param string $node The node the part belongs to.
     * @return string[] The keys.
     */
    private static function sent_keys(array $data, string $node = 'payload'): array {
        $keys = [];
        foreach ($data as $key => $value) {
            if (is_int($key)) {
                // A list member belongs to the list's node.
                if (is_array($value)) {
                    $keys = array_merge($keys, self::sent_keys($value, $node));
                }
                continue;
            }
            $keys[] = $node . '.' . $key;
            if (is_array($value) && $key !== 'availability_rule') {
                $keys = array_merge($keys, self::sent_keys($value, self::NODES[$key] ?? $key));
            }
        }
        return array_values(array_unique($keys));
    }
}
