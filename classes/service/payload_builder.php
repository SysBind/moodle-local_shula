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
 * Payload builder for the local_shula plugin.
 *
 * This class is responsible for constructing the JSON payloads sent to the Shula AI
 * tutor backend, ensuring they match the expected schema.
 *
 * @package    local_shula
 * @copyright  2026 Michael Levinov <michael@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula\service;

/**
 * Class payload_builder
 *
 * Constructs hierarchical JSON structures representing Moodle courses, sections, and modules.
 */
class payload_builder {
    /**
     * The activity types Shula reads content from.
     *
     * The single list behind the teacher file areas and the activity-level
     * exclusion. External tool activities are not on it: they are how a
     * course uses Shula, not course material.
     */
    public const SUPPORTED_MODNAMES = [
        'resource', 'page', 'folder', 'assign', 'book', 'scorm',
        'imscp', 'lesson', 'url', 'forum', 'quiz', 'label',
    ];

    /** The teacher-authored file areas of each supported activity type. */
    private const TEACHER_FILEAREAS = [
        'resource' => ['content', 'intro'],
        'page'     => ['content', 'intro'],
        'folder'   => ['content', 'intro'],
        'assign'   => ['introattachment', 'intro'],
        'book'     => ['chapter', 'intro'],
        'scorm'    => ['package', 'intro'],
        'imscp'    => ['content', 'intro'],
        'lesson'   => ['page_contents', 'intro'],
        'url'      => ['intro'],
        'forum'    => ['intro'],
        'quiz'     => ['intro'],
        'label'    => ['intro'],
    ];

    /**
     * Reports whether Shula reads content from an activity type.
     *
     * @param string $modname The module name, such as 'page'.
     * @return bool True for a type on SUPPORTED_MODNAMES.
     */
    public static function is_supported_modname(string $modname): bool {
        return in_array($modname, self::SUPPORTED_MODNAMES, true);
    }

    /**
     * Builds the stand-in for an activity excluded from Shula.
     *
     * It is sent instead of the activity, not left out, so Shula does not
     * read the absence as a deletion: Shula stops updating the activity and
     * keeps what it has.
     *
     * @param \cm_info $cm The course module.
     * @return array The stub: cmid, modname and shula_excluded.
     */
    public static function build_excluded_stub($cm): array {
        return [
            'cmid'           => (int)$cm->id,
            'modname'        => $cm->modname,
            'shula_excluded' => true,
        ];
    }

    /**
     * Builds the top-level MoodleCourseItem schema.
     *
     * @param \stdClass $course The Moodle course record.
     * @return array The course item payload.
     */
    public static function build_course_item($course) {
        global $CFG;

        $effectivelang = !empty($CFG->lang) ? $CFG->lang : 'en';

        // A course language stored as the string 'null' means none was set.
        if (!empty($course->lang) && $course->lang !== 'null') {
            $effectivelang = $course->lang;
        }

        return [
            'moodle_course_id' => (int)$course->id,
            'fullname'         => $course->fullname,
            'categoryid'       => (int)$course->category,
            'is_visible'       => (int)$course->visible,
            'summary'          => $course->summary,
            'summaryformat'    => (int)$course->summaryformat,
            'lang'             => $effectivelang,
            'format'           => $course->format,
            // The section the 'topics' and 'weeks' formats highlight.
            'current_marker'   => isset($course->marker) ? (int)$course->marker : 0,
            // Whether Shula AI is on for the course now (task 05 state contract).
            'shula_enabled'    => category_state::is_enabled_for_course((int)$course->id),
        ];
    }

    /**
     * Builds the MoodleSectionItem schema.
     *
     * @param \section_info $sectioninfo The section info from modinfo.
     * @param \course_modinfo $modinfo The fast_modinfo object for the course.
     * @param bool $includemodules If false, skips building child modules to save payload size.
     * @return array The section item payload.
     */
    public static function build_section_item($sectioninfo, $modinfo, $includemodules = true) {
        $sectionitem = [
            'moodle_section_id' => (int)$sectioninfo->id,
            'section_number'    => (int)$sectioninfo->section,
            'name'              => $sectioninfo->name,
            'summary'           => $sectioninfo->summary,
            'is_visible'        => (int)$sectioninfo->visible,
            // When the section becomes available, if a date restricts it.
            'unlock_date'       => self::extract_unlock_date($sectioninfo->availability),
            // The rule's shape and its dates only: Shula reads nothing else, and
            // another condition (a profile field's value) can hold personal data.
            'availability_rule' => self::build_availability_rule($sectioninfo->availability),
            'modules'           => [],
        ];

        if ($includemodules && !empty($modinfo->sections[$sectioninfo->section])) {
            foreach ($modinfo->sections[$sectioninfo->section] as $cmid) {
                $cm = $modinfo->cms[$cmid];
                if (category_state::is_cm_excluded((int)$cm->id)) {
                    $sectionitem['modules'][] = self::build_excluded_stub($cm);
                    continue;
                }
                $sectionitem['modules'][] = self::build_module_item($cm);
            }
        }

        return $sectionitem;
    }

    /**
     * Builds the Module item natively.
     * Retrieves generic data, instance ID, and attached physical files.
     *
     * @param \cm_info $cm The course module object from modinfo.
     * @return array The module item payload.
     */
    public static function build_module_item($cm) {
        global $DB;

        $instance = $DB->get_record($cm->modname, ['id' => $cm->instance]);

        if (!$instance) {
            debugging("local_shula: Module instance {$cm->instance} for {$cm->modname} no longer exists.", DEBUG_DEVELOPER);
            return [
                'course_module_id' => (int)$cm->id,
                'instance_id'      => (int)$cm->instance,
                'name'             => $cm->name,
                'modname'          => $cm->modname,
                'deleted'          => true,
                'shula_managed'    => managed_module::is_managed_idnumber($cm->idnumber),
                'files_count'      => 0,
                'files_size'       => 0,
                'files'            => [],
            ];
        }

        // The opt-out tag, 'no-shula' unless the admin set another.
        $targettag = get_config('local_shula', 'shula_opt_out_tag');
        if (empty($targettag)) {
            $targettag = 'no-shula';
        }

        $isoptedout = false;
        if (class_exists('\core_tag_tag')) {
            $tags = \core_tag_tag::get_item_tags('core', 'course_modules', $cm->id);
            foreach ($tags as $tag) {
                if (strtolower(trim($tag->rawname)) === strtolower(trim($targettag))) {
                    $isoptedout = true;
                    break;
                }
            }
        }

        // A module Shula published is recognised by its idnumber prefix, a
        // compile-time constant, and by nothing else. The opt-out tag above is
        // compared against a live admin setting, so renaming that setting would
        // silently release every previously tagged module and feed Shula its own
        // output. This flag cannot be turned off from the Moodle UI, and it does
        // not depend on visibility either: a teacher can show a hidden module with
        // one click.
        $isshulamanaged = managed_module::is_managed_idnumber($cm->idnumber);

        $moduleitem = [
            'course_module_id'  => (int)$cm->id,
            'instance_id'       => (int)$cm->instance,
            'name'              => $cm->name,
            'modname'           => $cm->modname,
            'is_visible'        => (int)$cm->visible,
            'unlock_date'       => self::extract_unlock_date($cm->availability),
            'ai_restricted'     => $isoptedout,
            'shula_managed'     => $isshulamanaged,
            'availability_rule' => self::build_availability_rule($cm->availability),
            'files_count'       => 0,
            'files_size'        => 0,
            'files'             => [],
        ];

        // Items are attached only for a module that is neither opted out nor
        // Shula's own. bulk_sync routes every module through this method, so this
        // also covers restores, where course_module_created never fires.
        if (!$isoptedout && !$isshulamanaged) {
            $physicalfiles = self::build_file_items_from_cm($cm);

            // An activity students cannot see, hidden itself or in a hidden
            // section, goes without its text: Shula never ingests it, and the
            // event that shows it again sends the text back. The section is read
            // as well, because an activity left available in a hidden section
            // has its own flag set. The course is never read: showing a course
            // sends no modules, so text withheld for it would never come back.
            $section = $cm->get_section_info();
            $withholdtext = !$cm->visible || ($section !== null && !$section->visible);
            $virtualitems = self::build_virtual_items_from_cm($cm, $instance, $withholdtext);

            $allitems = array_merge($physicalfiles, $virtualitems);

            foreach ($allitems as $item) {
                $moduleitem['files_size'] += $item['file_size'];
                $moduleitem['files'][] = $item;
            }
            $moduleitem['files_count'] = count($allitems);
        }

        return $moduleitem;
    }

    /**
     * Helper to dynamically construct ContentItemSchemas for native Moodle instances.
     * Evaluates descriptions, pages, and URLs, filtering out empty HTML noise.
     *
     * @param \cm_info $cm The course module object.
     * @param \stdClass $instance The module instance record.
     * @param bool $withholdtext Send the items without their text, for an
     *             activity students cannot see. Everything else about each item
     *             stays, so Shula keeps the items and what it derived from them.
     * @return array Array of virtual content items.
     */
    public static function build_virtual_items_from_cm($cm, $instance, $withholdtext = false) {
        $virtualitems = [];

        // The activity's description, as an item of its own.
        if (!empty($instance->intro)) {
            $cleanintro = trim(strip_tags($instance->intro));
            if ($cleanintro !== '') {
                $virtualitems[] = [
                    'item_id'        => (int)$cm->instance,
                    // Its own type, so it never collides with the instance's item.
                    'type'           => 'description',
                    'name'           => $cm->name . ' (Description)',
                    'time_created'   => isset($instance->timecreated) ? (int)$instance->timecreated : 0,
                    'time_modified'  => isset($instance->timemodified) ? (int)$instance->timemodified : 0,
                    'mime_type'      => 'text/html',
                    'file_size'      => strlen($instance->intro),
                    'fileurl'        => null,
                    'content'        => $instance->intro,
                    'license'        => null,
                ];
            }
        }

        // The instance's own content: the text of a page or label, or the
        // address of a URL or external tool.
        $hascontent = false;
        $contentvalue = null;
        $fileurlvalue = null;

        if ($cm->modname === 'page' || $cm->modname === 'label') {
            if (!empty($instance->content)) {
                $cleancontent = trim(strip_tags($instance->content));
                if ($cleancontent !== '') {
                    $hascontent = true;
                    $contentvalue = $instance->content;
                }
            }
        } else if ($cm->modname === 'url') {
            if (!empty($instance->externalurl)) {
                $hascontent = true;
                $fileurlvalue = $instance->externalurl;
            }
        } else if ($cm->modname === 'lti') {
            $url = !empty($instance->securetoolurl) ? $instance->securetoolurl
                : (!empty($instance->toolurl) ? $instance->toolurl : null);
            if ($url) {
                $hascontent = true;
                $fileurlvalue = $url;
            }
        }

        if ($hascontent) {
            $virtualitems[] = [
                'item_id'        => (int)$cm->instance,
                // The module's own type: 'page', 'label', 'url' or 'lti'.
                'type'           => $cm->modname,
                'name'           => $cm->name,
                'time_created'   => isset($instance->timecreated) ? (int)$instance->timecreated : 0,
                'time_modified'  => isset($instance->timemodified) ? (int)$instance->timemodified : 0,
                'mime_type'      => $contentvalue ? 'text/html' : 'url',
                'file_size'      => $contentvalue ? strlen($contentvalue) : 0,
                'fileurl'        => $fileurlvalue,
                'content'        => $contentvalue,
                'license'        => null,
            ];
        }

        if ($withholdtext) {
            $virtualitems = array_map(fn(array $item) => array_replace($item, ['content' => null]), $virtualitems);
        }

        return $virtualitems;
    }

    /**
     * Returns the strict allowlist of fileareas that only contain teacher-authored content.
     *
     * This mapping ensures that the AI tutor only ingests content provided by educators
     * (e.g., resource contents, assignment instructions) while explicitly ignoring
     * student-contributed files (e.g., forum attachments, assignment submissions, wiki edits).
     *
     * A method of its own, so a test pins the list.
     *
     * @return array<string, string[]> Associative array where keys are Moodle components (mod_*)
     *                                 and values are arrays of allowed fileareas.
     */
    public static function get_safe_teacher_fileareas(): array {
        $fileareas = [];
        foreach (self::SUPPORTED_MODNAMES as $modname) {
            $fileareas['mod_' . $modname] = self::TEACHER_FILEAREAS[$modname];
        }
        return $fileareas;
    }

    /**
     * Queries Moodle's File Storage API to build the files attached to the context.
     *
     * This method filters files based on the security allowlist defined in
     * get_safe_teacher_fileareas() to prevent accidental ingestion of student data.
     *
     * @param \cm_info $cm The course module object from modinfo.
     * @return array Array of file items, in the shape Shula expects.
     */
    public static function build_file_items_from_cm($cm) {
        global $DB;
        $fs = get_file_storage();
        $context = \context_module::instance($cm->id);

        $component = 'mod_' . $cm->modname;
        $teacherareas = self::get_safe_teacher_fileareas();

        // If this module type has no known safe content areas, skip file ingestion entirely.
        if (!isset($teacherareas[$component])) {
            debugging("local_shula: skipping files for unsupported module type '$component'", DEBUG_DEVELOPER);
            return [];
        }

        $fileareas = $teacherareas[$component];
        [$insql, $inparams] = $DB->get_in_or_equal($fileareas, SQL_PARAMS_QM);

        // Filter strictly by context, component, AND filearea.
        $sql = "SELECT * FROM {files}
                WHERE contextid = ?
                  AND component = ?
                  AND filename != ?
                  AND filearea {$insql}";

        $params = array_merge([$context->id, $component, '.'], $inparams);
        $filerecords = $DB->get_records_sql($sql, $params);

        $fileitems = [];

        foreach ($filerecords as $record) {
            $file = $fs->get_file_instance($record);

            $url = \moodle_url::make_webservice_pluginfile_url(
                $file->get_contextid(),
                $file->get_component(),
                $file->get_filearea(),
                $file->get_itemid(),
                $file->get_filepath(),
                $file->get_filename(),
                false
            );

            $fileitems[] = [
                'item_id'        => (int)$file->get_id(),
                'type'           => 'file',
                'name'           => $file->get_filename(),
                'fileurl'        => $url->out(false),
                'mime_type'      => $file->get_mimetype(),
                'file_size'      => (int)$file->get_filesize(),
                'time_created'   => (int)$file->get_timecreated(),
                'time_modified'  => (int)$file->get_timemodified(),
                'license'        => $file->get_license(),
            ];
        }

        return $fileitems;
    }

    /**
     * Builds the access rule a section or activity sends to Shula: its shape and its dates.
     *
     * Shula reads a rule's root operator, its children and their show flags, and
     * each date condition, nothing else. Every other condition goes as its type
     * alone, in its own slot, so the children and their show flags still line
     * up, and a restriction on a profile field does not carry the value it
     * tests. A node with a type is a condition and anything else a group, as
     * core reads it (core_availability\tree::__construct).
     *
     * The unlock date is not derived from this: extract_unlock_date() still
     * reads the full rule.
     *
     * @param string|null $availabilityjson The raw JSON from Moodle's availability column.
     * @return array|null The rule as sent, or null when there is none or it is not a rule.
     */
    public static function build_availability_rule($availabilityjson) {
        if (empty($availabilityjson)) {
            return null;
        }
        $rule = json_decode($availabilityjson, true);
        // A rule is a JSON object; a list, an empty object or a scalar is not one.
        if (!is_array($rule) || array_is_list($rule)) {
            return null;
        }
        return self::trim_availability_node($rule);
    }

    /**
     * Keeps one node of an access rule to what Shula reads, in its original key order.
     *
     * @param mixed $node A condition or a group, as json_decode() returned it.
     * @return array The node as sent: a group's op, children and show flags, a
     *               date's type, direction and time, any other condition's type.
     *               A child that is neither sends nothing but keeps its slot.
     */
    private static function trim_availability_node($node) {
        if (!is_array($node)) {
            return [];
        }
        if (isset($node['type'])) {
            $keep = $node['type'] === 'date' ? ['type', 'd', 't'] : ['type'];
            return array_intersect_key($node, array_flip($keep));
        }
        $group = [];
        foreach ($node as $key => $value) {
            if ($key === 'c' && is_array($value)) {
                $group['c'] = array_map(fn($child) => self::trim_availability_node($child), array_values($value));
            } else if (in_array($key, ['op', 'show', 'showc'], true)) {
                $group[$key] = $value;
            }
        }
        return $group;
    }

    /**
     * Recursively parses Moodle's availability JSON to extract the strict
     * "Available from" Unix timestamp.
     *
     * Moodle stores rules like: {"op":"&","c":[{"type":"date","d":">=","t":1718064000}]}
     *
     * @param string $availabilityjson The raw JSON from Moodle's availability column.
     * @return int|null The unlock timestamp or null if none found.
     */
    private static function extract_unlock_date($availabilityjson) {
        if (empty($availabilityjson)) {
            return null;
        }

        $data = json_decode($availabilityjson, true);
        if (json_last_error() !== JSON_ERROR_NONE || empty($data)) {
            return null;
        }

        $unlockdate = null;

        // Walk the rule's tree of groups and conditions.
        $walk = function ($node) use (&$walk, &$unlockdate) {
            if (isset($node['c']) && is_array($node['c'])) {
                foreach ($node['c'] as $child) {
                    $walk($child);
                }
            } else if (isset($node['type']) && $node['type'] === 'date') {
                // A direction of ">=" or ">" means "available from".
                if (isset($node['d']) && ($node['d'] === '>=' || $node['d'] === '>')) {
                    $t = (int)$node['t'];
                    // Of several start dates, the latest applies.
                    if ($unlockdate === null || $t > $unlockdate) {
                        $unlockdate = $t;
                    }
                }
            }
        };

        $walk($data);
        return $unlockdate;
    }
}
