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
 * Shared delivery behaviour for the plugin's adhoc tasks.
 *
 * @package    local_shula
 * @copyright  2026 Avi Levy <avi@sysbind.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_shula\task;

use local_shula\service\webhook_failed_exception;

/**
 * Coalescing, per-course locking, the payload time and the response policy the
 * three webhook tasks share.
 *
 * A task that uses this trait extends \core\task\adhoc_task.
 */
trait delivery {
    /**
     * Seconds to wait for another task working on the same course.
     *
     * Methods rather than constants: a trait may only declare constants from
     * PHP 8.2, and Moodle 4.5 supports PHP 8.1. The outcomes of deliver() are
     * in delivery_outcome for the same reason.
     *
     * @return int The timeout.
     */
    protected function lock_timeout(): int {
        return 10;
    }

    /**
     * Seconds before a task that found its course busy runs again.
     *
     * @return int The delay.
     */
    protected function busy_retry_delay(): int {
        return 60;
    }

    /**
     * The longest Retry-After delay honoured, in seconds.
     *
     * @return int The cap.
     */
    protected function max_retry_after(): int {
        return 3600;
    }

    /**
     * Reports whether an identical task queued after this one is still pending.
     *
     * Such a task reads the same current state when it runs, so this one has
     * nothing to add. A task run outside the queue has no id and is never
     * superseded.
     *
     * @return bool True when this run can be skipped.
     */
    protected function is_superseded(): bool {
        $id = (int)$this->get_id();
        if ($id <= 0) {
            return false;
        }
        return \local_shula\service\task_dedupe::newer_is_pending(
            '\\' . static::class,
            (string)$this->get_custom_data_as_string(),
            $id
        );
    }

    /**
     * Runs work while holding the course's lock.
     *
     * Two tasks for the same course never build and send at the same time, so
     * Shula receives one course's messages in the order they were built. When
     * the lock stays busy the work is not run: the task is deferred (see
     * defer()), a wait rather than a failure, so a burst of edits in one
     * course does not log failed tasks or grow core's fail delay.
     *
     * @param int      $courseid The course id.
     * @param callable $work     The work to run.
     * @return void
     */
    protected function with_course_lock(int $courseid, callable $work): void {
        $factory = \core\lock\lock_config::get_lock_factory('local_shula');
        $lock = $factory->get_lock('course_' . $courseid, $this->lock_timeout());
        if (!$lock) {
            mtrace("Shula: another task is sending course {$courseid}. The task will be retried later.");
            $this->defer($this->busy_retry_delay());
            return;
        }
        try {
            $work();
        } finally {
            $lock->release();
        }
    }

    /**
     * The time a payload's content stands for, as a Unix timestamp.
     *
     * A payload built from the course as it is now (a snapshot) is stamped
     * with the time it is built. A pending task absorbs later identical
     * changes, before its first run and after a failure or a deferral, so
     * the state it sends can be newer than the time it was queued, and Shula
     * discards a message older than the last one it saw.
     *
     * A deletion reports the time it was queued, read from the task's own
     * queue row, so a retried deletion still reports the time of the change
     * rather than the time of the retry. A deletion run outside the queue
     * reports the current time.
     *
     * @param bool $snapshot True for a payload built from the current state.
     * @return int The timestamp.
     */
    protected function occurred_at(bool $snapshot = false): int {
        global $DB;

        $now = \core\di::get(\core\clock::class)->time();
        if ($snapshot) {
            return $now;
        }
        $id = (int)$this->get_id();
        if ($id > 0) {
            $timecreated = (int)$DB->get_field('task_adhoc', 'timecreated', ['id' => $id]);
            if ($timecreated > 0) {
                return $timecreated;
            }
        }
        return $now;
    }

    /**
     * Sends a payload and applies the response policy.
     *
     * - A 2xx is delivered.
     * - A 408 or 429 defers the task (see defer()), after the delay the
     *   response asked for (capped), or an exponential backoff.
     * - Any other 3xx or 4xx is a payload Shula will never accept: dropped.
     * - Anything else (a 5xx, no response) is thrown, so Moodle retries.
     *
     * @param array  $payload   The payload.
     * @param string $eventtype The event type, for the trace.
     * @return int One of the delivery_outcome constants.
     * @throws \moodle_exception For a failure Moodle should retry.
     */
    protected function deliver(array $payload, string $eventtype): int {
        try {
            return $this->send_payload($payload) ? delivery_outcome::DELIVERED : delivery_outcome::UNSENT;
        } catch (\moodle_exception $e) {
            if ($e->errorcode !== 'webhook_failed' || !is_numeric($e->a)) {
                throw $e;
            }
            $status = (int)$e->a;
            if ($status === 408 || $status === 429) {
                $retryafter = $e instanceof webhook_failed_exception ? $e->retryafter : null;
                if ($retryafter !== null) {
                    $retryafter = max(1, min($this->max_retry_after(), $retryafter));
                }
                $this->defer($retryafter);
                mtrace("Shula: '{$eventtype}' deferred (HTTP {$status}). The task will be retried later.");
                return delivery_outcome::DEFERRED;
            }
            if ($status >= 300 && $status < 400) {
                mtrace("Shula: '{$eventtype}' redirected (HTTP {$status}), which is not followed. Dropping the task.");
                return delivery_outcome::DROPPED;
            }
            if ($status >= 400 && $status < 500) {
                mtrace("Shula: '{$eventtype}' refused: Bad request payload (HTTP {$status}). "
                    . 'Dropping task to prevent queue stall.');
                return delivery_outcome::DROPPED;
            }
            throw $e;
        }
    }

    /**
     * Runs the task again after a delay, without recording a failure.
     *
     * Moodle 4.5 has no soft retry for adhoc tasks, so the task queues a copy
     * of itself, with the same custom data and user, to run after the delay,
     * and this run then completes. The copy has one attempt fewer and keeps
     * this run's queue time, so a deletion still reports the time of the
     * change. A task with no attempt left to spend fails instead, so core
     * records it as failed rather than deferring it forever.
     *
     * Without a delay, the wait starts at one minute and doubles with each
     * attempt spent, as core's fail delay does.
     *
     * @param int|null $delay Seconds to wait, or null for the backoff.
     * @return void
     * @throws \moodle_exception When the task has no attempt left.
     */
    protected function defer(?int $delay): void {
        global $DB;

        $attempts = $this->get_attempts_available();
        if ($attempts <= 1) {
            throw new \moodle_exception('task_deferred_too_often', 'local_shula');
        }
        if ($delay === null) {
            $delay = MINSECS * 2 ** max(0, 12 - $attempts);
        }

        $next = new static();
        $next->set_custom_data_as_string($this->get_custom_data_as_string());
        $next->set_userid($this->get_userid());
        $next->set_attempts_available($attempts - 1);
        $next->set_next_run_time(\core\di::get(\core\clock::class)->time() + $delay);
        $nextid = \core\task\manager::queue_adhoc_task($next);

        $id = (int)$this->get_id();
        if ($id > 0) {
            $timecreated = $DB->get_field('task_adhoc', 'timecreated', ['id' => $id]);
            if ($timecreated) {
                $DB->set_field('task_adhoc', 'timecreated', $timecreated, ['id' => $nextid]);
            }
        }
    }

    /**
     * Remembers a course once Shula holds data for it, if the course is still
     * live.
     *
     * Called inside the course lock: a course deleted while its payload was
     * on the way is not brought back into the registry.
     *
     * @param int $courseid The course id.
     * @return void
     */
    protected function remember_live_course(int $courseid): void {
        if (\local_shula\service\course_guard::live_course($courseid)) {
            \local_shula\service\course_registry::remember($courseid);
        }
    }

    /**
     * Sends one payload to Shula.
     *
     * A seam: the tests subclass this task to record a payload, or refuse it,
     * without a live Shula.
     *
     * @param array $payload The webhook payload.
     * @return bool True when Shula accepted the payload, false when the plugin
     *              is not configured to send it.
     * @throws \moodle_exception From client::send(), for any payload Shula did
     *                           not accept.
     */
    protected function send_payload(array $payload): bool {
        return \local_shula\service\client::send($payload);
    }
}
