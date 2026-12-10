# Shula AI for Moodle (local_shula)

[![pipeline status](https://github.com/SysBind/moodle-local_shula/actions/workflows/ci.yml/badge.svg?branch=MOODLE_503_STABLE)](https://github.com/SysBind/moodle-local_shula/actions/workflows/ci.yml?query=branch%3AMOODLE_503_STABLE)
[![coverage report](https://img.shields.io/endpoint?url=https%3A%2F%2Fraw.githubusercontent.com%2FSysBind%2Fmoodle-local_shula%2Fbadges%2Fcoverage-MOODLE_503_STABLE.json)](https://github.com/SysBind/moodle-local_shula/actions/workflows/ci.yml?query=branch%3AMOODLE_503_STABLE)
[![Latest Release](https://img.shields.io/github/v/release/SysBind/moodle-local_shula)](https://github.com/SysBind/moodle-local_shula/releases)


Connects a Moodle site to Shula, an AI tutor that students and teachers open through an External tool (LTI)
activity. For each course that uses the Shula tool, the plugin sends Shula the course's structure and
teacher-provided content whenever they change, so the tutor works from the current material. It changes nothing
in Moodle's courses and shows nothing on Moodle's pages.

Requires Moodle 5.3. For Moodle 4.5 LTS, use the `MOODLE_405_STABLE` branch.

---

## Requirements

* **Moodle 5.3**, with cron running.
* **The Shula service.** The plugin sends course data to Shula, an external AI service, and is useful only with
  it. Your institution needs a Shula subscription and must register its Moodle site with Shula, which issues the
  institution ID, webhook signing secret and webhook endpoint the plugin needs (see
  [Installation & Configuration](#installation--configuration)). Until the webhook endpoint and the Shula tool host
  are set, the plugin sends nothing and has no other effect on the site.
* **Databases:** the plugin uses only Moodle's database API and works with every database Moodle supports,
  including MySQL and PostgreSQL.
* No other plugins and no Composer step: install the ZIP package as usual.

---

## How it works

* **Events:** the plugin listens to Moodle's course, section and activity events and queues a webhook for each
  change in a Shula course.

* **Which courses:** a course is a Shula course when one of its External tool activities uses a tool on the
  configured Shula tool host. Nothing about any other course is sent.

* **Background delivery:** webhooks are sent by adhoc tasks, so **a running Moodle cron is required** (every minute
  is typical). A delivery that gets no response or a server error is retried by Moodle; one Shula refuses as invalid
  (a 4xx) is dropped.

* **Payloads:** JSON, nested as course, sections, activities, then each activity's files and text. A full course
  sync is sent in batches of five sections.

* **Course restores:** a whole-course restore (an import included) queues one full sync. Any other restore that adds
  activities to a Shula course queues one full sync once it has run: an activity or a section restored from a backup
  file, at once or asynchronously, and an activity restored from the course recycle bin. The plugin's restore hook
  (`backup/moodle2/restore_local_shula_plugin.class.php`) does this, as no event reports such activities. A
  duplicated activity is reported as a new one.

* **Course deletion:** when a course Shula has received data for is deleted, Shula is told, so it can remove its
  copy. Courses Shula never received data for are never named to it.

---

## Turning Shula AI on or off per category

* **Off until enabled:** Shula AI is off for every course until an administrator, or anyone with
  `moodle/category:manage` in a category, turns it on. A course follows the nearest category above it that has its
  own setting; with none on the path, the course is off.

* **Where:** open a category, then **More > Shula AI**. Each category is set to **Inherit from the parent category**,
  **Enabled for this category and everything below it** or **Disabled for this category and everything below it**. The page shows the setting in effect, where it comes from, and how many subcategories
  and courses it reaches.

* **Disabling a category** asks how far it reaches:
  * **Disable this category and reset all subcategories** clears the own settings of the subcategories, courses
    and activities below, after a confirmation page that gives the counts.
  * **Disable this category only** keeps any subcategory that has its own setting as it is.

* **Course level:** a user with `moodle/course:update` can tick **Turn off Shula AI for this course** in the course
  settings. A course can only be turned off at this level. When its category is off, the box is read-only and says
  why.

* **Activity level:** in a course where Shula AI is on, a user with `moodle/course:manageactivities` can tick
  **Exclude this activity from Shula AI** in the activity settings of a supported activity. Shula keeps what it already
  has for the activity, but gets no new content for it.

* **What turning off does:** Moodle stops sending the course's content, and tells Shula the course is off, so Shula
  refuses launches from it with "Shula AI is turned off for this course. Please contact your administrator." Content
  Shula already holds is not deleted. Teachers can still add the Shula tool. Turning a course on again queues a full
  sync of a course Shula already holds content for.

* **Moving a course** to another category applies the new category's setting straight away.

### Backend contract

Shula must accept these messages, and the extra `shula_enabled` field, before this release is deployed: the plugin
drops a message Shula refuses with a 4xx.

* `course_enabled` and `course_disabled` give a course's state. `state_source_categoryid` is the category whose own
  setting decides it, or `null` when the course's own setting or the default does.

  ```json
  {
    "event_type": "course_disabled",
    "institution_id": "inst-1",
    "course": {
      "moodle_course_id": 42,
      "fullname": "Biology 101",
      "categoryid": 7,
      "is_visible": 1,
      "summary": "",
      "summaryformat": 1,
      "lang": "en",
      "format": "topics",
      "current_marker": 0,
      "shula_enabled": false
    },
    "state_source_categoryid": 7,
    "issuer": "https://moodle.example.edu",
    "sent_at": 1765360800
  }
  ```

  `course_enabled` has the same shape, with `"shula_enabled": true`.

* Every other payload's course item carries `shula_enabled` too. Only `course_enabled` turns a course on; any payload
  with `"shula_enabled": false` turns it off. Shula applies the message with the latest `sent_at`, and on a tie,
  off wins.

* An excluded activity is sent as a stub in section and full-sync payloads, so Shula stops updating it without
  treating it as deleted:

  ```json
  {"cmid": 311, "modname": "resource", "shula_excluded": true}
  ```

### Logged events

Every change is in the site logs (**Site administration > Reports > Logs**): a category enabled, disabled, set to
inherit, or reset below; the category page and the reset confirmation viewed; the course setting viewed and updated,
and a course turned off or on; an activity excluded or included again; and each state message Shula accepted or
refused.

### Developer tools

`tests/tools/` has two command-line tools for the plugin's developers, described in `tests/tools/AGENTS.md`:
`coverage_gate.php` checks a Clover report against the files listed in `tests/tools/coverage-gate.json`, and
`mds_inventory.php` checks the design system classes the templates use against this Moodle (Moodle 5.3 and later).

---

## Security & Privacy

* **Teacher-provided files only:** files are read only from an allowlist of teacher-authored file areas (for example
  `mod_resource/content` and `mod_assign/introattachment`). Student files, such as forum attachments, wiki pages or
  assignment submissions, are never sent.

* **Data sent to Shula:** course structure and teacher-provided content, plus the shape and dates of access
  restrictions. Any other condition is sent as its type only, so a restriction on a profile field sends no email
  address or other value. Hidden activities, and those in hidden sections, are sent without the text of their pages,
  labels and descriptions; showing them again sends the text. No user accounts, enrolments, grades or submissions are
  sent. This is declared in the Privacy API as the `shula_backend` external location, and the plugin keeps no
  personal data in its own tables. The Shula AI settings of categories, courses and activities are site settings,
  not personal data; who changed one is in Moodle's own logs.

* **Signed requests:** every webhook is signed with HMAC-SHA256 over its body (`X-Moodle-Signature`). The body
  carries the time it was sent (`sent_at`), and Shula rejects a request outside its time window or one it has
  already received. `X-Signature-Version` names the signing scheme.

* **Opt-out tag:** a teacher can add the configured tag (default `no-shula`) to an activity or resource. Shula then
  receives its name, but none of its text or files.

* **Tests:** a PHPUnit suite covers these boundaries.

---

## Languages

The plugin ships its English strings. Hebrew and Arabic translations are contributed on lang.moodle.org, Moodle's
translation site, once the plugin is approved, and reach sites through their language packs; until then those sites
show the plugin's few administrator strings in English. The plugin works on right-to-left sites, and Shula's tutor,
which students and teachers see, is available in Hebrew, Arabic and English.

---

## Installation & Configuration

The integration needs credentials both ways: Moodle signs the webhooks it sends with a secret, and Shula needs a
token to download the files those webhooks refer to.

**Before you start:** a Shula subscription for your institution, Moodle 5.3 with cron running, and site
administrator access to enable web services and create a user, a role and a token.

### Step 1: Install and Configure the Plugin (Webhook Push)

1. Register your Moodle site as an institution with Shula. Shula gives you an **institution ID**, a **webhook
   signing secret** and the **webhook endpoint** URL.

2. Install the plugin through Moodle's Site administration, or place its folder in your Moodle's `local/shula`
   directory.

3. Make sure **Moodle cron runs frequently** (for example every minute), so the webhook tasks are sent.

4. Go to **Site administration > Plugins > Local plugins > Shula AI** and enter:

   * **Shula Institution ID:** the institution ID Shula gave you.
   * **Webhook Signing Secret:** the signing secret Shula gave you.
   * **Webhook Endpoint:** the webhook URL Shula gave you, such as
     `https://shula.example.com/api/v1/webhook/moodle/`. Nothing is sent while it is empty.
   * **Shula tool host:** the host of the Shula tool URL, with its port if the URL has one (for example
     `tool.example.com`, or `localhost:8000` for local development). A course is synced when one of its External
     tool activities uses a tool on this host. Empty by default: until it is set, no course is synced.
   * **AI Exclusion Tag:** the tag that keeps an activity's content from Shula (default `no-shula`).

### Step 2: Give Shula Access to the Course Files (File Pull)

The webhooks name course files; Shula downloads them through Moodle's web services, with a token for the
**Shula AI file access** service the plugin installs. That service can download files and nothing else: it offers
no web service function, and only the users you authorise for it can use it.

1. Enable web services: **Site administration > General > Advanced features > Enable web services**. The downloads
   go through `webservice/pluginfile.php`, which needs no web service protocol.

2. Create a user for Shula, for example `shula`. With Moodle's **Web services authentication** method enabled and set
   on this account, it cannot log in to the site.

3. Create a role for that user (**Site administration > Users > Permissions > Define roles**), assignable in the
   System context, that allows:

   * `moodle/course:view`: open every course without being enrolled;
   * `moodle/course:viewhiddencourses`: courses still hidden while a teacher prepares them;
   * `moodle/course:ignoreavailabilityrestrictions`: activities and sections restricted by date or another condition;
   * `mod/assign:view` and `mod/book:read`: assignment attachments and book chapters.

   Every other file the plugin names is one any authenticated user can read. Assign the role to the user in the
   System context (**Site administration > Users > Permissions > Assign system roles**).

4. Authorise the user for the service: **Site administration > Server > Web services > External services**, then
   **Authorised users** for *Shula AI file access*.

5. Create a token for the user and the *Shula AI file access* service (**Site administration > Server > Web services
   > Manage tokens**), and send it to Shula securely.

SCORM packages stay out of reach with these permissions: Moodle serves a package only to users who can manage the
activity, and that role should not have it.

---

## Debugging

With Moodle's developer debugging on (`DEBUG_DEVELOPER`), the plugin writes every payload it sends, as formatted
JSON, to the adhoc task's log. Otherwise it logs one line per delivery.

---

## Support & Issue Tracker

* Source code: <https://github.com/SysBind/moodle-local_shula>
* Report bugs and request features: <https://github.com/SysBind/moodle-local_shula/issues>

---

## License

Copyright 2026 Michael Levinov <michael@sysbind.co.il>. Licensed under the GNU General Public License v3 or later; see [LICENSE](LICENSE).
