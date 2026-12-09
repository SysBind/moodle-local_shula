# Changelog

All notable changes to the `local_shula` plugin are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/), and this project adheres to
Semantic Versioning.

## [2.3.0] - 2026-12-10

Phase 5: a per-category Shula AI switch, with course and activity settings under it.

### Added

* A "Shula AI" item in each category's More menu (`local/shula/category.php`, for users with
  `moodle/category:manage`): inherit from the parent category, enabled, or disabled for the category and
  everything below it. Disabling asks whether to reset all subcategories (with a confirmation that shows how
  many settings and courses it reaches) or to disable the category only. Shula AI is off where no category
  above a course enables it.
* A "Shula AI" section in the course settings form (`moodle/course:update`) to turn Shula AI off for one
  course. It is read-only when the course's category is off.
* A "Shula AI" section in the settings form of supported activities (`moodle/course:manageactivities`) to
  exclude one activity from Shula AI. Its existing data at Shula is kept; it is no longer updated.
* Course state messages to Shula (`course_enabled` / `course_disabled`), sent when a change reaches a course
  that uses the Shula tool, so Shula can refuse launches from a course where it is off.
* `shula_enabled` on every course item, and a stub `{cmid, modname, shula_excluded: true}` in place of an
  excluded activity in section and bulk payloads.
* Fourteen events in the site logs for every change and view of these settings and for each state message.
* Ad hoc tasks `category_resync` (brings a category's courses up to date, in batches) and
  `send_course_state`.

### Changed

* Course, section, file and bulk sync tasks are dropped at run time for a course where Shula AI is off, and
  for an excluded activity. Deletion notices are still sent.
* A course moved to another category is brought up to date with its new category's setting.

### Upgrade notes

* No database change. Settings are stored in the plugin's configuration. After upgrading, Shula AI is off
  until an administrator enables it on a category (for example the top-level categories).

## [2.1.1] - 2026-12-09

Preparation of the `MOODLE_503_STABLE` branch for the Moodle Marketplace
([#1](https://github.com/SysBind/moodle-local_shula/issues/1)).

### Changed

* Requires Moodle 5.3 (`2026100500`) and declares support for Moodle 5.3 only (`[503, 503]`). Moodle 4.5 LTS
  sites use the `MOODLE_405_STABLE` branch: 2.1.0 declared 4.5 support it could not have, since it required 5.3.
* CI runs against `MOODLE_503_STABLE`, and Composer requires Moodle 5.3.

### Added

* The GPL v3 licence file.
* README sections for the external Shula service, support and the issue tracker, and the licence.

## [2.1.0] - 2026-11-03

### Added

* Support for Moodle 5.3+ (`MOODLE_503_STABLE`, branch 503) alongside Moodle 4.5 LTS.
* Spec-Driven Development (SDD) documentation and architecture specifications under `.spec/`.

### Changed

* Raised minimum required Moodle version to `2026100200` (Moodle 5.3 baseline) with supported branches `[405, 503]`.
* Modernized the full PHPUnit test suite to native PHP 8 attributes (`#[\PHPUnit\Framework\Attributes\CoversClass]`, `#[\PHPUnit\Framework\Attributes\DataProvider]`, `#[\PHPUnit\Framework\Attributes\Group]`), removing deprecated docblock annotations.
* Enhanced PHPUnit test runner compliance with strict diagnostics (`--fail-on-notice --display-deprecations`).

## [2.0.0] - 2026-11-02

Upgrading from 1.4.0: re-enter the Shula tool host (Site administration > Plugins > Local plugins > Shula AI).
It now takes the host of the Shula tool URL, with its port if it has one, such as `tool.example.com`; values
from 1.4.0 were fragments of a URL and no longer match any course.

### Added

* A web service, *Shula AI file access*, through which Shula downloads course files with a token: file downloads
  only, no web service function, open only to the users an admin authorises. The README lists the setup, with
  the role's permissions.

### Removed

* Publication: the plugin no longer adds Shula's books and page to courses, or checks Shula every minute.
  The upgrade lifts the editing restrictions publication put on those activities; they stay as ordinary
  activities and are never sent back to Shula.
* The chat drawer, with its setting, page, script and styles. The plugin shows nothing on Moodle's pages.
* The Hebrew and Arabic strings, which move to lang.moodle.org. Until they are published there, those sites
  show the plugin's administrator strings in English.

### Changed

* A course is a Shula course when one of its External tool activities uses a tool on the configured host:
  the host matched exactly, in any case, and the port only when given. Look-alike hosts no longer match.
* The Shula tool host and the webhook endpoint are empty by default; a new site sends nothing until both are set.
* Access restrictions are sent as their shape and dates; any other condition as its type alone, so a
  profile-field restriction no longer sends the value it tests.
* Hidden activities, and those in hidden sections, are sent without their page, label and description text;
  showing them again sends it.

### Fixed

* A webhook counts as delivered only on a 2xx; no answer or a server error is retried.
* Deleting a course tells Shula, for courses Shula has received data for.
* Tasks for a deleted course are dropped instead of failing on every retry.
* A task Moodle has given up on no longer blocks identical tasks.
* Activities restored from a backup file or the recycle bin are sent to Shula.
* The section webhook task has its own name in Moodle's task lists.

### Privacy

* The privacy provider implements core's userlist interface and declares all data sent to Shula.

## [1.4.0] - 2026-09-16

### Added

* A chat drawer that could open over the pages of a Shula course. It shipped switched off, with a preview mode for
  teachers only; the live mode was not yet connected.

## [1.3.0] - 2026-09-03

### Added

* Publication: the plugin could add Shula's concept map and lecture summaries to a Shula course, as hidden,
  read-only books and a page, checked for updates every minute.

### Changed

* Requires Moodle 4.5.

### Fixed

* The privacy provider could not load.
* Checking for an identical pending task failed on PostgreSQL.
* Adding the Shula tool to a course could skip that course's first full sync.

### Known issue

* Deleting a course did not notify Shula.

## [1.2.6] - 2026-06-14

### Security

* The Shula tool identifier is escaped before it is matched, so a wildcard in the setting cannot match every course.
* Webhooks carry the time they were sent and a signature version.
* An identical webhook task is not queued again while one is pending.

### Privacy

* The plugin declares the data it sends to Shula through Moodle's Privacy API.

### Fixed

* A webhook for an activity deleted while its task was waiting no longer fails.
* A webhook Shula refuses as invalid (a 4xx) is dropped instead of retried; a server error is still retried.
* The missing webhook error string is added.
* A full course sync is sent in batches of five sections.

### Changed

* Declares support for Moodle 4.1 to 4.5.
* The unused course-created listener is removed.
* Log lines carry a `[SHULA]` prefix instead of emoji.
