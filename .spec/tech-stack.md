# local_shula Tech Stack Definition

## 1. Core Platform & Runtime
- **Target Platform**: Moodle LMS 5.3 (`MOODLE_503_STABLE`, branch 503)
- **Minimum Core Version**: `2026100500` (Moodle 5.3)
- **Supported Branches**: `[503, 503]` (Moodle 5.3; Moodle 4.5 LTS is served by `MOODLE_405_STABLE`)
- **PHP Version**: PHP 8.4+
- **Coding Standard**: Moodle Coding Style (`moodle-peer-review`, `phpcs --standard=moodle`)

---

## 2. Infrastructure & Abstraction Compliance
Per SysBind and Moodle architecture guidelines:
- **Database Abstraction**: Strictly uses Moodle's `$DB` (`moodle_database` DML/DDL layer). No raw vendor-specific SQL dialect or external database drivers are bundled.
- **Cache Abstraction**: Utilizes Moodle Universal Cache (MUC) definitions where applicable, abstracting underlying storage adapters.
- **HTTP Transport**: Uses Moodle core `\curl` client with SSL verification and HMAC signing.

---

## 3. Core APIs & Frameworks
- **Hook Subsystem**: `\core_course\hook\before_course_deleted` listener registered via `db/hooks.php`.
- **Events Subsystem**: Observers registered via `db/events.php` handling course, module, section, and recycle bin lifecycle events.
- **Task Management**: Asynchronous background dispatching through `\core\task\adhoc_task`.
- **Privacy Subsystem**: `\core_privacy\local\metadata\provider` and `\core_privacy\local\request\core_userlist_provider`, declaring the `shula_backend` external location.
- **Backup & Restore**: Moodle 2 restore step controller (`restore_local_shula_plugin.class.php`).

---

## 4. Test & Quality Assurance Stack
- **Unit Testing**: PHPUnit 11+ executed within `moodle-php-1` container.
- **PHPUnit Attributes**: Modern PHP 8 attributes:
  - `#[\PHPUnit\Framework\Attributes\CoversClass(...)]`
  - `#[\PHPUnit\Framework\Attributes\CoversFunction(...)]`
  - `#[\PHPUnit\Framework\Attributes\DataProvider('...')]`
  - `#[\PHPUnit\Framework\Attributes\Group('local_shula')]`
- **PHPUnit Diagnostic Flags**:
  `--display-notices --display-warnings --display-deprecations --display-phpunit-deprecations --fail-on-notice`
- **Coverage**: Xdebug line and branch coverage (`-dxdebug.mode=coverage`).
- **Acceptance Testing (Behat)**:
  - **Behat Suite**: `default`
  - **Plugin Tag**: `@local_shula`
  - *Note*: The plugin is headless (no UI pages or course blocks); acceptance scenarios focus on end-to-end LTI / course lifecycle integration.
