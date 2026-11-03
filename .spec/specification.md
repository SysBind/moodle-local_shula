# local_shula Plugin Specification

## 1. Executive Summary & Goals
The `local_shula` plugin integrates Moodle learning environments with the Shula AI tutor platform. It acts as an automated, event-driven bridge that:
1. Configures and provisions Shula AI LTI external tools for interactive student assistance.
2. Listens to Moodle course, module, section, and recycle bin lifecycle events.
3. Asynchronously dispatches signed HMAC webhook payloads to the Shula AI backend via Moodle's adhoc task subsystem.
4. Generates secure, short-lived webservice file tokens allowing Shula AI to securely ingest course materials without storing personal student credentials.

This specification documents the architecture, lifecycle hooks, data contracts, and compatibility requirements for Moodle 5.3+ (`MOODLE_503_STABLE`, PHP 8.4+, PHPUnit 11+).

---

## 2. Architecture & System Boundaries

### 2.1 Component Flow
```mermaid
graph TD
    A[Teacher / Admin Action] --> B[Moodle 5.3 Core Events & Hooks]
    B --> C[\local_shula\observer & \local_shula\hook\course_deletion]
    C --> D[Deduplication & Course Guard: \local_shula\service\task_dedupe & course_guard]
    D --> E[Adhoc Tasks Queue: bulk_sync / send_webhook / send_section_webhook]
    E --> F[Cron Runner: \core\task\manager]
    F --> G[Service Layer: payload_builder & client]
    G --> H[Signed HMAC Webhook to Shula AI API]
    H --> I[Shula AI Backend Ingestion via webservice/pluginfile.php Token]
```

### 2.2 System Invariants
- **Headless Operation**: The plugin renders no standalone end-user pages or course blocks.
- **Asynchronous Execution**: Webhook deliveries never block synchronous HTTP requests; all external communication is deferred to adhoc tasks.
- **Zero Superglobals**: All input validation adheres strictly to Moodle core APIs (`required_param`, `optional_param`); direct `$_GET`/`$_POST`/`$_REQUEST` is forbidden.
- **Database Abstraction**: Database operations strictly utilize `$DB` (`moodle_database`), maintaining total vendor independence across PostgreSQL and MySQL.
- **Privacy By Design**: No personal student identification or private submission data is transmitted or retained; `\local_shula\privacy\provider` implements `null_provider`.

---

## 3. Event Observers & Hook Listeners

### 3.1 Registered Event Observers (`db/events.php`)
The plugin monitors the following Moodle core events via `\local_shula\observer`:
1. `\core\event\course_module_created` -> Queues `send_webhook` (action: `module_created`).
2. `\core\event\course_module_updated` -> Queues `send_webhook` (action: `module_updated`).
3. `\core\event\course_module_deleted` -> Queues `send_webhook` (action: `module_deleted`).
4. `\core\event\course_section_created` -> Queues `send_section_webhook` (action: `section_created`).
5. `\core\event\course_section_updated` -> Queues `send_section_webhook` (action: `section_updated`).
6. `\core\event\course_section_deleted` -> Queues `send_section_webhook` (action: `section_deleted`).
7. `\core\event\course_restored` -> Queues `bulk_sync` for restored course.
8. `\tool_recyclebin\event\course_bin_item_created` -> Queues `send_webhook` (module moved to recycle bin).
9. `\tool_recyclebin\event\course_bin_item_restored` -> Queues `send_webhook` (module restored from recycle bin).
10. `\tool_recyclebin\event\category_bin_item_created` -> Queues `send_webhook` (course moved to recycle bin).
11. `\tool_recyclebin\event\category_bin_item_restored` -> Queues `send_webhook` (course restored from recycle bin).

### 3.2 Core Hook Listeners (`db/hooks.php`)
- **Hook**: `\core_course\hook\before_course_deleted`
- **Listener Callback**: `\local_shula\hook\course_deletion::before_course_deleted`
- **Action**: Verifies if the deleted course is registered in `{local_shula_course}`, queues course deletion webhook, and purges local tracking records.

---

## 4. Adhoc Tasks & Background Processing

### 4.1 `\local_shula\task\send_webhook`
- Dispatches granular course and activity lifecycle updates.
- Payload includes course ID, module ID, action type, timestamp, and activity metadata.
- Employs exponential backoff retry logic if the Shula backend endpoint is unreachable.

### 4.2 `\local_shula\task\send_section_webhook`
- Dispatches section structure updates (section number, title, visibility, availability).

### 4.3 `\local_shula\task\bulk_sync`
- Recursively inspects all modules and sections in a course.
- Assembles full course outline and syncs state with Shula AI backend.
- Triggered upon initial course registration, course restore, or manual administrator sync.

---

## 5. Webhook Protocol & Security

### 5.1 Request Signing
- All outbound requests utilize HMAC-SHA256 signature headers computed with the configured webhook secret.
- Timestamp header (`X-Shula-Timestamp`) mitigates replay attacks.
- Transport is enforced over HTTPS via Moodle's `\curl` wrapper.

### 5.2 Content Access & File Tokens
- Course resource files (PDF, docx, etc.) are accessed using generated webservice pluginfile tokens.
- Tokens are restricted strictly to read-only capabilities for the specific course resources.

---

## 6. Moodle 5.3 Compatibility Requirements
1. **Metadata**: Declare `$plugin->requires = 2026100200` (Moodle 5.3 baseline) and `$plugin->supported = [405, 503]`.
2. **PHP 8.4+ Standards**: Full adherence to PHP 8.4, eliminating dynamic properties and deprecated function signatures.
3. **PHPUnit 11 Attribute Modernization**: All unit tests must replace `@covers` and `@dataProvider` docblock annotations with native PHP 8 attributes (`#[\PHPUnit\Framework\Attributes\CoversClass]`, `#[\PHPUnit\Framework\Attributes\DataProvider]`).
4. **Strict Notice Compliance**: Test suite execution must pass cleanly with `--fail-on-notice --display-deprecations`.
