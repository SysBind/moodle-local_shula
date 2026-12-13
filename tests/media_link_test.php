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
 * PHPUnit tests for signed media links.
 *
 * @package    local_shula
 * @category   test
 * @copyright  2026 Michael Levinov <michael@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula;

use advanced_testcase;
use local_shula\local\media_link;
use local_shula\local\media_link_refused;

/**
 * Class media_link_test
 *
 * Checks which signed links are accepted, and that the signed string matches
 * the one Shula builds.
 *
 * @group local_shula
 * @covers \local_shula\local\media_link
 * @covers \local_shula\local\media_link_refused
 */
final class media_link_test extends advanced_testcase {
    /** @var string The secret the site shares with Shula in these tests. */
    private const SECRET = 'test_secret';

    /** @var int The time the tests run at. */
    private const NOW = 1800000000;

    /** @var \stdClass The student the links are signed for. */
    private \stdClass $student;

    /** @var \stored_file A video in a File resource. */
    private \stored_file $video;

    /**
     * Configures the secret, and builds a student and a File resource holding a video.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        set_config('shula_webhook_secret', self::SECRET, 'local_shula');

        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $this->student = $generator->create_and_enrol($course, 'student');
        $resource = $generator->create_module('resource', ['course' => $course->id]);
        $this->video = $this->add_file((int)$resource->cmid, 'mod_resource', 'content', 'הרצאה 1.mp4');
    }

    /**
     * Stores a file in an activity's file area.
     *
     * @param int    $cmid      The activity's course-module id.
     * @param string $component The owning component.
     * @param string $filearea  The file area.
     * @param string $filename  The file name; its extension sets the MIME type.
     * @param string $filepath  The folder inside the area.
     * @param string $content   The file's bytes.
     * @return \stored_file The stored file.
     */
    private function add_file(
        int $cmid,
        string $component,
        string $filearea,
        string $filename,
        string $filepath = '/',
        string $content = 'video bytes'
    ): \stored_file {
        return get_file_storage()->create_file_from_string([
            'contextid' => \context_module::instance($cmid)->id,
            'component' => $component,
            'filearea'  => $filearea,
            'itemid'    => 0,
            'filepath'  => $filepath,
            'filename'  => $filename,
        ], $content);
    }

    /**
     * Returns the path pluginfile.php takes for a file.
     *
     * @param \stored_file $file The file.
     * @return string The path, with the item id left out for an intro area.
     */
    private static function path_of(\stored_file $file): string {
        $itemid = $file->get_filearea() === 'intro' ? '' : '/' . $file->get_itemid();
        return '/' . $file->get_contextid() . '/' . $file->get_component() . '/' . $file->get_filearea()
            . $itemid . $file->get_filepath() . $file->get_filename();
    }

    /**
     * Returns a correctly signed link's values for a file, with some replaced before signing.
     *
     * @param \stored_file $file      The file.
     * @param array        $overrides Values to sign instead: path, u, f, h or e.
     * @return array The values path, u, f, h, e and s.
     */
    private function link_for(\stored_file $file, array $overrides = []): array {
        $link = $overrides + [
            'path' => self::path_of($file),
            'u'    => (string)$this->student->id,
            'f'    => (string)$file->get_id(),
            'h'    => $file->get_contenthash(),
            'e'    => (string)(self::NOW + 60),
        ];
        $link['s'] = media_link::sign(self::SECRET, $link['u'], $link['f'], $link['h'], $link['e'], $link['path']);
        return $link;
    }

    /**
     * Checks a link at the tests' time.
     *
     * @param array $link The values path, u, f, h, e and s.
     * @return \stdClass The user the link is for.
     */
    private static function check(array $link): \stdClass {
        return media_link::check($link['path'], $link['u'], $link['f'], $link['h'], $link['e'], $link['s'], self::NOW);
    }

    /**
     * Asserts that a link is refused with a status.
     *
     * @param int   $status The expected HTTP status.
     * @param array $link   The values path, u, f, h, e and s.
     * @return void
     */
    private function assert_refused(int $status, array $link): void {
        try {
            self::check($link);
        } catch (media_link_refused $refused) {
            $this->assertSame($status, $refused->getCode());
            $this->assertSame('', $refused->getMessage());
            return;
        }
        $this->fail('The link was accepted.');
    }

    /**
     * The signed string and its signature match the vector Shula signs the same way.
     *
     * @return void
     */
    public function test_signature_matches_the_shared_vector(): void {
        $path = '/55/mod_resource/content/0/הרצאה 1.mp4';
        $values = ['42', '1337', 'da39a3ee5e6b4b0d3255bfef95601890afd80709', '1900000000', $path];

        $this->assertSame(
            "shula-media-v1\n42\n1337\nda39a3ee5e6b4b0d3255bfef95601890afd80709\n1900000000\n"
                . '/55/mod_resource/content/0/הרצאה 1.mp4',
            media_link::canonical_string(...$values)
        );
        $this->assertSame(
            '1afed6feef20f2665563095007be6994c2daa3b7dcd03cbab164cd4488bccfbe',
            media_link::sign('shared-test-vector-secret', ...$values)
        );
    }

    /**
     * A signed, unexpired link to a video returns the student it names.
     *
     * @return void
     */
    public function test_valid_link_returns_its_user(): void {
        $user = self::check($this->link_for($this->video));

        $this->assertSame((int)$this->student->id, (int)$user->id);
    }

    /**
     * A link is good up to the second it expires, and refused after it.
     *
     * @return void
     */
    public function test_expired_link_is_refused(): void {
        self::check($this->link_for($this->video, ['e' => (string)self::NOW]));

        $this->assert_refused(403, $this->link_for($this->video, ['e' => (string)(self::NOW - 1)]));
    }

    /**
     * Changing any value after signing breaks the signature.
     *
     * @return void
     */
    public function test_altered_values_are_refused(): void {
        $other = $this->getDataGenerator()->create_user();
        $second = $this->add_file(
            (int)$this->getDataGenerator()->create_module('resource', ['course' => $this->video_course_id()])->cmid,
            'mod_resource',
            'content',
            'other.mp4',
            '/',
            'other bytes'
        );
        $altered = [
            'u'    => (string)$other->id,
            'f'    => (string)$second->get_id(),
            'h'    => $second->get_contenthash(),
            'e'    => (string)(self::NOW + 3600),
            'path' => self::path_of($second),
            's'    => str_repeat('0', 64),
        ];

        foreach ($altered as $key => $value) {
            $link = $this->link_for($this->video);
            $link[$key] = $value;
            $this->assert_refused(403, $link);
        }
    }

    /**
     * Returns the id of the course holding the video.
     *
     * @return int The course id.
     */
    private function video_course_id(): int {
        return (int)\context::instance_by_id($this->video->get_contextid())->get_course_context()->instanceid;
    }

    /**
     * Values that are not plain numbers are refused even when signed.
     *
     * @return void
     */
    public function test_signed_non_numeric_values_are_refused(): void {
        $this->assert_refused(403, $this->link_for($this->video, ['u' => $this->student->id . ' ']));
        $this->assert_refused(403, $this->link_for($this->video, ['e' => '1e10']));
    }

    /**
     * A link with a bad signature is refused the same way whether or not its file exists.
     *
     * Otherwise the answer would tell anyone which paths hold a file.
     *
     * @return void
     */
    public function test_bad_signature_does_not_reveal_whether_a_file_exists(): void {
        $missing = '/' . $this->video->get_contextid() . '/mod_resource/content/0/missing.mp4';
        foreach ([self::path_of($this->video), $missing, '/1/mod_forum/attachment/0/x.mp4'] as $path) {
            $link = $this->link_for($this->video, ['path' => $path]);
            $link['s'] = str_repeat('0', 64);
            $this->assert_refused(403, $link);
        }
    }

    /**
     * The student named in a link must be able to open the activity the file belongs to.
     *
     * @return void
     */
    public function test_activity_access_is_required(): void {
        $path = self::path_of($this->video);
        $cmid = (int)\context::instance_by_id($this->video->get_contextid())->instanceid;
        $outsider = $this->getDataGenerator()->create_user();

        $this->setUser($this->student);
        media_link::require_activity_access($path);

        $this->setUser($outsider);
        $this->assert_access_refused($path);

        set_coursemodule_visible($cmid, 0);
        $this->setUser($this->student);
        $this->assert_access_refused($path);
    }

    /**
     * Asserts that the current user is refused the activity of a path, with a 403.
     *
     * @param string $path The file's pluginfile.php path.
     * @return void
     */
    private function assert_access_refused(string $path): void {
        try {
            media_link::require_activity_access($path);
        } catch (media_link_refused $refused) {
            $this->assertSame(403, $refused->getCode());
            return;
        }
        $this->fail('The activity was opened.');
    }

    /**
     * No link is accepted while the site has no secret.
     *
     * An empty secret would let anyone sign.
     *
     * @return void
     */
    public function test_no_secret_refuses_every_link(): void {
        set_config('shula_webhook_secret', '', 'local_shula');
        $link = $this->link_for($this->video);
        $link['s'] = media_link::sign('', $link['u'], $link['f'], $link['h'], $link['e'], $link['path']);

        $this->assert_refused(403, $link);
    }

    /**
     * A link signed for another file's id is refused: the file was deleted and uploaded again.
     *
     * @return void
     */
    public function test_replaced_file_is_refused(): void {
        $link = $this->link_for($this->video);
        $cmid = (int)\context::instance_by_id($this->video->get_contextid())->instanceid;
        $this->video->delete();
        $replacement = $this->add_file($cmid, 'mod_resource', 'content', 'הרצאה 1.mp4');

        $this->assertNotSame((string)$replacement->get_id(), $link['f']);
        $this->assertSame($replacement->get_contenthash(), $link['h']);
        $this->assert_refused(404, $link);
    }

    /**
     * A link is refused once its file is overwritten: the row stays and the content changes.
     *
     * @return void
     */
    public function test_overwritten_file_is_refused(): void {
        $link = $this->link_for($this->video);
        $cmid = (int)\context::instance_by_id($this->video->get_contextid())->instanceid;
        $newbytes = $this->add_file($cmid, 'mod_resource', 'content', 'draft.mp4', '/', 'new bytes');
        $this->video->replace_file_with($newbytes);

        $this->assertSame((string)$this->video->get_id(), $link['f']);
        $this->assert_refused(404, $link);
        self::check($this->link_for($this->video));
    }

    /**
     * A file that is not a video is refused.
     *
     * @return void
     */
    public function test_non_video_is_refused(): void {
        $cmid = (int)\context::instance_by_id($this->video->get_contextid())->instanceid;
        $slides = $this->add_file($cmid, 'mod_resource', 'content', 'slides.pdf');

        $this->assert_refused(404, $this->link_for($slides));
    }

    /**
     * A video outside the teacher file areas is refused.
     *
     * @return void
     */
    public function test_area_outside_the_teacher_areas_is_refused(): void {
        $courseid = $this->video_course_id();
        $forum = $this->getDataGenerator()->create_module('forum', ['course' => $courseid]);
        $attachment = $this->add_file((int)$forum->cmid, 'mod_forum', 'attachment', 'clip.mp4');
        $workshop = $this->getDataGenerator()->create_module('workshop', ['course' => $courseid]);
        $submission = $this->add_file((int)$workshop->cmid, 'mod_workshop', 'submission_attachment', 'clip.mp4');

        $this->assert_refused(404, $this->link_for($attachment));
        $this->assert_refused(404, $this->link_for($submission));
    }

    /**
     * A path that names no file is refused.
     *
     * @return void
     */
    public function test_malformed_paths_are_refused(): void {
        $contextid = $this->video->get_contextid();

        foreach (
            [
                '/',
                "/{$contextid}/mod_resource/content",
                "/{$contextid}/mod_resource/content/0",
                "/{$contextid}/mod_resource/content/0/",
                "/{$contextid}/mod_resource/content/x/הרצאה 1.mp4",
                "/x/mod_resource/content/0/הרצאה 1.mp4",
                "/{$contextid}/mod_resource/content/0/missing.mp4",
            ] as $path
        ) {
            $this->assert_refused(404, $this->link_for($this->video, ['path' => $path]));
        }
    }

    /**
     * A link for an account that cannot log in is refused.
     *
     * @return void
     */
    public function test_inactive_users_are_refused(): void {
        global $DB;
        $generator = $this->getDataGenerator();
        $suspended = $generator->create_user(['suspended' => 1]);
        $nologin = $generator->create_user(['auth' => 'nologin']);
        $unconfirmed = $generator->create_user(['confirmed' => 0]);
        $deleted = $generator->create_user();
        delete_user($deleted);
        $missing = (int)$DB->get_field_sql('SELECT MAX(id) FROM {user}') + 1;

        foreach ([$suspended->id, $nologin->id, $unconfirmed->id, $deleted->id, guest_user()->id, $missing] as $userid) {
            $this->assert_refused(403, $this->link_for($this->video, ['u' => (string)$userid]));
        }
    }

    /**
     * An intro area's path has no item id, and a folder's path keeps its folders.
     *
     * @return void
     */
    public function test_intro_and_folder_paths_are_read(): void {
        $courseid = $this->video_course_id();
        $cmid = (int)\context::instance_by_id($this->video->get_contextid())->instanceid;
        $intro = $this->add_file($cmid, 'mod_resource', 'intro', 'welcome.webm');
        $folder = $this->getDataGenerator()->create_module('folder', ['course' => $courseid]);
        $nested = $this->add_file((int)$folder->cmid, 'mod_folder', 'content', 'clip.mp4', '/week 1/part a/');

        $this->assertSame("/{$intro->get_contextid()}/mod_resource/intro/welcome.webm", self::path_of($intro));
        $this->assertSame((int)$intro->get_id(), (int)media_link::locate_file(self::path_of($intro))->get_id());
        self::check($this->link_for($intro));

        $this->assertSame(
            "/{$nested->get_contextid()}/mod_folder/content/0/week 1/part a/clip.mp4",
            self::path_of($nested)
        );
        self::check($this->link_for($nested));
    }
}
