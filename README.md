# Shula AI for Moodle (local_shula)

[![Moodle plugin CI (MOODLE_405_STABLE)](https://github.com/sysbind/moodle-local_shula/actions/workflows/ci.yml/badge.svg?branch=MOODLE_405_STABLE)](https://github.com/sysbind/moodle-local_shula/actions/workflows/ci.yml?query=branch%3AMOODLE_405_STABLE)
[![Latest Release (MOODLE_405_STABLE)](https://img.shields.io/github/v/release/sysbind/moodle-local_shula?filter=MOODLE_405_STABLE-v*&sort=date&display_name=tag)](https://github.com/sysbind/moodle-local_shula/releases?q=tag%3AMOODLE_405_STABLE-v+draft%3Afalse+prerelease%3Afalse)

[Source code](https://github.com/sysbind/moodle-local_shula) · [Report issues](https://github.com/sysbind/moodle-local_shula/issues) · [License](LICENSE)

Connects a Moodle site to Shula, an AI tutor that students and teachers open through an External tool (LTI)
activity. For each course that uses the Shula tool, the plugin sends Shula the course's structure and
teacher-provided content whenever they change, so the tutor works from the current material. It changes nothing
in Moodle's courses and shows nothing on Moodle's pages.

Requires Moodle 4.5, the only Moodle version this release declares support for in `version.php`. The plugin is
licensed under GNU GPL v3 or later. Installation uses Moodle's plugin installer or the `local/shula` directory;
the plugin has no Composer dependencies or third-party libraries to install.

---

## How it works

* **Events:** the plugin listens to Moodle's course, section and activity events and queues a webhook for each
  change in a Shula course.

* **Which courses:** a course is a Shula course when one of its External tool activities uses a tool on the
  configured Shula tool host. Nothing about any other course is sent. The first Shula tool added to a course sends
  the whole course; a Shula tool added to it later, one per section for example, is sent like any other activity.

* **Moved activities:** Moodle reports no event when an activity is moved to another section or reordered. A
  scheduled task, *Shula AI: Check course layouts*, runs with cron and looks at the Shula courses that changed
  since its last run. When the place of an activity or a section changed, it has a snapshot of the course's layout
  sent: every section with its activities in order, and no text or files. While no course changed, a run is one
  database query and no request. It can be rescheduled under **Site administration > Server > Tasks > Scheduled
  tasks**; a moved activity reaches Shula within about two runs.

* **Background delivery:** webhooks are sent by adhoc tasks, so **a running Moodle cron is required** (every minute
  is typical). A delivery that gets no response or a server error is retried by Moodle; one Shula refuses as invalid
  (a 4xx) is dropped.

* **Payloads:** JSON, nested as course, sections, activities, then each activity's files and text. A full course
  sync is sent in batches of five sections.

* **Course restores:** a whole-course restore (an import included) queues one full sync. Any other restore that adds
  activities to a Shula course queues one full sync once it has run: an activity or a section restored from a backup
  file, at once or asynchronously, and an activity restored from the course recycle bin. The plugin's restore hook
  (`backup/moodle2/restore_local_shula_plugin.class.php`) does this, as no event reports such activities. A
  duplicated activity is reported as a new one. A restore that deletes a course's contents and brings no Shula tool
  back tells Shula the course stopped using it, if Shula has received data for the course.

* **Video playback:** Shula keeps no copy of a course's videos. To play a lecture in the tutor, Shula gives the
  student a link to `local/shula/media.php` on this site, signed with the webhook secret. The link names one
  student and one video file, and expires after a few hours. The script checks the link, then lets Moodle serve the
  file as that student, so the activity's own access rules apply to every request: a student who can no longer open
  the activity can no longer play the video. When a student asks the tutor about a moment in a video, Shula's
  server reads one frame at that moment through the same student's link and gives it to the AI model with the
  question. Moodle checks the student's access for that request as it does for playback, and Shula keeps no copy of
  the frame. Those requests come from Shula's server address. Shula turns this on for a site once the site runs a
  release of the plugin that has the script. Videos are large and are requested in many parts, so configuring
  X-Sendfile (`$CFG->xsendfile` in `config.php`) is advised: the web server then sends the bytes instead of PHP.

* **Course deletion:** when a course Shula has received data for is deleted, Shula is told, so it can remove its
  copy. Courses Shula never received data for are never named to it.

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
  personal data in its own tables.

* **Outgoing requests:** webhooks are sent through Moodle's cURL wrapper, so the site's *cURL blocked hosts list* and
  *cURL allowed ports list* (**Site administration > General > Security > HTTP security**) apply to them. Keep
  Moodle's default blocked hosts, which cover private and loopback addresses, and add any internal hosts your
  network exposes. The webhook endpoint must be an `https` address, and redirects are not followed.

* **Signed requests:** every webhook is signed with HMAC-SHA256 over its body (`X-Moodle-Signature`). The body
  carries the time it was sent (`sent_at`), and Shula rejects a request outside its time window or one it has
  already received. `X-Signature-Version` names the signing scheme.

* **Signed video links:** `media.php` serves only videos, only from the teacher file areas above, and only through
  Moodle's own file serving with the student's permissions. A link is refused once it expires, when any of its
  values is changed, when its file was replaced or overwritten after the link was signed, and when the student's
  account is deleted, suspended or not allowed to log in. A refusal is an empty 403 or 404. A link is as good as
  the student's access to that one video until it expires, so treat it like any link to a course file. Shula's
  server uses a student's link the same way to read single frames during a chat (see Video playback above).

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

**Before you start:** a Shula subscription for your institution, Moodle 4.5 with cron running, and site
administrator access to enable web services and create a user, a role and a token.

### Step 1: Install and Configure the Plugin (Webhook Push)

1. Register your Moodle site as an institution with Shula. Shula gives you an **institution ID**, a **webhook
   signing secret** and the **webhook endpoint** URL.

2. Install the plugin through Moodle's Site administration, or place its folder in your Moodle's `local/shula`
   directory.

3. Make sure **Moodle cron runs frequently** (for example every minute), so the webhook tasks are sent.

4. Go to **Site administration > Plugins > Local plugins > Shula AI** and enter:

   * **Shula institution ID:** the institution ID Shula gave you.
   * **Webhook signing secret:** the signing secret Shula gave you.
   * **Webhook endpoint:** the webhook URL Shula gave you, such as
     `https://shula.example.com/api/v1/webhook/moodle/`. Nothing is sent while it is empty.
   * **Shula tool host:** the host of the Shula tool URL, with its port if the URL has one (for example
     `tool.example.com`, or `localhost:8000` for local development). A course is synced when one of its External
     tool activities uses a tool on this host. Empty by default: until it is set, no course is synced.
   * **AI exclusion tag:** the tag that keeps an activity's content from Shula (default `no-shula`).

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
