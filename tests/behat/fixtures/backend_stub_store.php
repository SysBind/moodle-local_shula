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
 * What the Behat backend stub has received.
 *
 * @package    local_shula
 * @category   test
 * @copyright  2026 Avi Levy <avi@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula\tests\behat;

/**
 * Class backend_stub_store
 *
 * Kept in a JSON file in the Behat site's dataroot, which every Behat run
 * resets.
 */
class backend_stub_store {
    /**
     * Returns the file.
     *
     * @return string The path.
     */
    private function file(): string {
        global $CFG;
        return $CFG->dataroot . '/local_shula_backend_stub.json';
    }

    /**
     * Returns every payload received, oldest first.
     *
     * @return array[] The payloads.
     */
    public function all(): array {
        $file = $this->file();
        $data = is_file($file) ? json_decode((string)file_get_contents($file), true) : [];
        return is_array($data) ? $data : [];
    }

    /**
     * Records a payload.
     *
     * @param array $payload The payload.
     * @return void
     */
    public function record(array $payload): void {
        $all = $this->all();
        $all[] = $payload;
        file_put_contents($this->file(), json_encode($all), LOCK_EX);
    }

    /**
     * Forgets everything.
     *
     * @return void
     */
    public function reset(): void {
        @unlink($this->file());
    }

    /**
     * Returns a course's effective state, as the backend would hold it under D5.
     *
     * Keyed by (issuer, institution_id, moodle_course_id). Only the message
     * with the greatest sent_at applies, with disabled winning on a tie. Only
     * course_enabled sets the state to enabled; any non-state payload carrying
     * course.shula_enabled === false marks the course disabled (fail-closed),
     * while course.shula_enabled === true on a content payload never re-enables.
     *
     * @param int         $courseid      The course id.
     * @param string|null $issuer        The Moodle site wwwroot, or null for this site.
     * @param string|null $institutionid The institution UUID, or null for this site's config.
     * @return string|null 'enabled', 'disabled', or null when nothing was recorded.
     */
    public function state(int $courseid, ?string $issuer = null, ?string $institutionid = null): ?string {
        [$issuer, $institutionid] = $this->resolve_scope($issuer, $institutionid);
        $state = null;
        $bestsentat = null;
        foreach ($this->all() as $payload) {
            if (!$this->matches_course($payload, $courseid, $issuer, $institutionid)) {
                continue;
            }
            $eventtype = (string)($payload['event_type'] ?? '');
            $candidate = null;
            if ($eventtype === 'course_disabled') {
                $candidate = 'disabled';
            } else if ($eventtype === 'course_enabled') {
                $candidate = 'enabled';
            } else if (
                isset($payload['course']) && is_array($payload['course'])
                && array_key_exists('shula_enabled', $payload['course'])
                && $payload['course']['shula_enabled'] === false
            ) {
                $candidate = 'disabled';
            }
            if ($candidate === null) {
                continue;
            }
            $sentat = (int)($payload['sent_at'] ?? 0);
            if ($state === null || $sentat > $bestsentat) {
                $state = $candidate;
                $bestsentat = $sentat;
            } else if ($sentat === $bestsentat && $candidate === 'disabled') {
                $state = 'disabled';
            }
        }
        return $state;
    }

    /**
     * Returns the non-excluded activities the stub holds content for in a course.
     *
     * @param int         $courseid      The course id.
     * @param string|null $issuer        The Moodle site wwwroot, or null for this site.
     * @param string|null $institutionid The institution UUID, or null for this site's config.
     * @return array<int, string> Activity names indexed by cmid.
     */
    public function available_activities(int $courseid, ?string $issuer = null, ?string $institutionid = null): array {
        [$issuer, $institutionid] = $this->resolve_scope($issuer, $institutionid);
        return $this->collect_activities($courseid, $issuer, $institutionid)['available'];
    }

    /**
     * Returns the cmids reported with shula_excluded === true for a course.
     *
     * @param int         $courseid      The course id.
     * @param string|null $issuer        The Moodle site wwwroot, or null for this site.
     * @param string|null $institutionid The institution UUID, or null for this site's config.
     * @return int[] Excluded cmids.
     */
    public function excluded_cmids(int $courseid, ?string $issuer = null, ?string $institutionid = null): array {
        [$issuer, $institutionid] = $this->resolve_scope($issuer, $institutionid);
        return $this->collect_activities($courseid, $issuer, $institutionid)['excluded'];
    }

    /**
     * Resolves default issuer and institution_id for this Behat site.
     *
     * @param string|null $issuer        Explicit issuer or null.
     * @param string|null $institutionid Explicit institution id or null.
     * @return array{0: string, 1: string} Resolved [issuer, institution_id].
     */
    private function resolve_scope(?string $issuer, ?string $institutionid): array {
        global $CFG;
        return [
            $issuer ?? (string)$CFG->wwwroot,
            $institutionid ?? (string)get_config('local_shula', 'shula_institution_id'),
        ];
    }

    /**
     * Checks whether a payload matches the D5 composite key (issuer, institution_id, moodle_course_id).
     *
     * Legacy payloads omitting issuer or institution_id fall back gracefully to
     * matching by moodle_course_id only for the absent field.
     *
     * @param array  $payload       The recorded payload.
     * @param int    $courseid      The expected moodle_course_id.
     * @param string $issuer        The expected issuer.
     * @param string $institutionid The expected institution_id.
     * @return bool True when the payload belongs to this composite key.
     */
    private function matches_course(array $payload, int $courseid, string $issuer, string $institutionid): bool {
        if ((int)($payload['course']['moodle_course_id'] ?? 0) !== $courseid) {
            return false;
        }
        if (array_key_exists('issuer', $payload) && (string)$payload['issuer'] !== $issuer) {
            return false;
        }
        if (array_key_exists('institution_id', $payload) && (string)$payload['institution_id'] !== $institutionid) {
            return false;
        }
        return true;
    }

    /**
     * Replays recorded payloads for a course to compute available and excluded activities.
     *
     * @param int    $courseid      The course id.
     * @param string $issuer        The expected issuer.
     * @param string $institutionid The expected institution_id.
     * @return array{available: array<int, string>, excluded: int[]} Activity maps.
     */
    private function collect_activities(int $courseid, string $issuer, string $institutionid): array {
        $available = [];
        $excluded = [];
        foreach ($this->all() as $payload) {
            if (!$this->matches_course($payload, $courseid, $issuer, $institutionid)) {
                continue;
            }
            $eventtype = (string)($payload['event_type'] ?? '');
            if ($eventtype === 'file_deleted') {
                $cmid = (int)($payload['cmid'] ?? 0);
                if ($cmid > 0) {
                    unset($available[$cmid], $excluded[$cmid]);
                }
            } else if ($eventtype === 'file_created' || $eventtype === 'file_updated') {
                $this->record_module($payload['module'] ?? null, $available, $excluded);
            } else if ($eventtype === 'bulk_sync') {
                foreach (($payload['sections'] ?? []) as $section) {
                    foreach (($section['modules'] ?? []) as $module) {
                        $this->record_module($module, $available, $excluded);
                    }
                }
            } else if ($eventtype === 'section_created' || $eventtype === 'section_updated') {
                foreach (($payload['section']['modules'] ?? []) as $module) {
                    $this->record_module($module, $available, $excluded);
                }
            }
        }
        return [
            'available' => $available,
            'excluded'  => array_keys($excluded),
        ];
    }

    /**
     * Updates available and excluded activity maps from one module entry.
     *
     * Follows D5.7 / Q1: an excluded stub marks the cm excluded without adding
     * content or purging anything previously indexed.
     *
     * @param mixed              $module    Module item or excluded stub.
     * @param array<int, string> $available Available activities by cmid.
     * @param array<int, bool>   $excluded  Excluded cmids set.
     * @return void
     */
    private function record_module($module, array &$available, array &$excluded): void {
        if (!is_array($module)) {
            return;
        }
        if (!empty($module['shula_excluded'])) {
            $cmid = (int)($module['cmid'] ?? 0);
            if ($cmid > 0) {
                $excluded[$cmid] = true;
            }
            return;
        }
        $cmid = (int)($module['course_module_id'] ?? 0);
        if ($cmid > 0) {
            $available[$cmid] = (string)($module['name'] ?? '');
            unset($excluded[$cmid]);
        }
    }
}
