# Changelog

All notable changes to the `local_shula` plugin are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/), and this project adheres to
Semantic Versioning.

## [2.3.0] - 2026-12-13

Event observers now queue lightweight adhoc tasks, which read the course when they run. Re-check the webhook
endpoint after upgrading: only an `https` address with a plain host is accepted, and the plugin sends nothing while
the institution ID, the webhook endpoint or the Shula tool host is empty. Cron must be running for changes to reach
Shula.

### Changed

* Event observers only queue work, and never let a failure reach the request that fired the event.
* Identical pending tasks are queued once, and a task that a newer identical one supersedes is skipped.
  Deletions are always sent.
* Tasks for the same course are sent one at a time, under a course lock. A task that finds its course busy
  waits and runs again a minute later, without counting as a failed task: it queues a copy of itself to run
  after the delay, keeping its original queue time.
* Every payload carries `occurred_at`: the time it was built for a payload read from the course as it is, and
  the time its task was queued for a deletion.
* Removing an External tool activity is checked when the task runs, against the course as it is then.
  Shula hears of a course only if it already holds data for it.
* A course deletion notice carries only the course id, short name, id number and category.
* The webhook endpoint setting accepts only `https` addresses with a plain host, and redirects are not followed.
* HTTP 408 and 429 responses retry later, honouring `Retry-After` (capped at one hour). Other 3xx and 4xx
  responses drop the task. Logs carry the event type and the HTTP status only.
* A restore checks each course once rather than once per restored activity, and keeps no record of earlier
  restores.
* A bulk sync remembers its course once per run, also when a later chunk is not accepted.

## [2.2.1] - 2026-12-10

### Changed

* Prepare the package and documentation for Moodle Marketplace submission. No synchronization or database behavior changed.
* Remove the plugin Composer manifest; installation uses Moodle's plugin installer and `version.php` metadata.
* Include the full PHPUnit suite in release archives and expand the GitHub Actions validation gates and edge-case tests.
* Use sentence case for administrator settings and task names.

## [2.2.0] - 2026-11-28

### Added

* Course videos can play inside the Shula tutor without Shula keeping a copy. Shula gives the student a link to
  `local/shula/media.php` on this site, signed with the webhook secret, naming one student and one video file and
  expiring after a few hours. The script checks the link, then lets Moodle serve the file as that student, so the
  activity's own access rules apply to every request. It serves only videos, only from the teacher file areas, and
  answers every refusal with an empty 403 or 404. Shula turns this on for a site once the site runs this release;
  until then, and for any video it cannot play in the page, the tutor links to the file in Moodle.
* Each file sent to Shula now carries `content_hash`, Moodle's hash of the file's content. A signed link is bound
  to it, so a link stops working when its file is replaced or overwritten.

### Changed

* Videos are large and are requested in many parts, so configuring X-Sendfile (`$CFG->xsendfile` in `config.php`)
  is advised on a site that uses video playback.

## [2.0.1] - 2026-11-17

### Added

* A moved activity now reaches Shula. Moodle reports no event when an activity is moved to another section or
  reordered, so Shula kept it where it was. A scheduled task, *Shula AI: Check Course Layouts*, runs with cron,
  looks at the Shula courses that changed since its last run, and has a snapshot of a course's layout sent when
  the place of an activity or a section in it changed. It makes no request while nothing moved. The upgrade adds
  two columns to the plugin's table, and the first run after it sends each Shula course's layout once.

### Changed

* A Shula tool added to a course that already has one is sent as one activity. Every External tool added to a
  Shula course sent the whole course again, so a tool in each section sent it once per section. The first Shula
  tool in a course, and one that returns to a course whose last one was removed, still send the whole course.

### Fixed

* A full course sync no longer makes Shula retire most of a course. The sync is sent five sections per request,
  and Shula read every section missing from a request as deleted, so a course with five or more topics was left
  with only its last few sections after each full sync. Every request now carries `all_section_ids`, the ids of
  all the course's sections, and `sync_id`, shared by the requests of one sync. Needs the matching Shula
  release, which retires only a section that list leaves out.
* A Shula course restored as a new course, copied, or restored or imported into a course without the Shula tool
  is now sent to Shula. Such a restore asked whether the course used Shula before it had restored the tool, kept
  that answer for the rest of the request, and queued nothing. A restore that replaces a Shula course's contents
  was missed the same way, so Shula kept the replaced activities.
* A restore that deletes a course's contents and brings no Shula tool back now tells Shula the course stopped
  using it. Core deletes the tool without an event, so Shula kept the old content until the Moodle course was
  deleted. The notice is the one deleting the tool by hand sends, and goes out only for a course Shula has
  accepted data for.
* The plugin asks whether a course uses Shula each time it needs to know. It kept its first answer for the rest
  of the request, and a cron process is one request for every task it runs.
* A change made while an identical task was being sent is no longer lost. The duplicate check counted the running
  task as pending, although it had already read the content it sends, and queued nothing for the change.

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
