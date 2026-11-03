# Phase 3: Core API, Hooks & Observers Audit Requirements

## 1. Scope
### In Scope
- Audit all hook definitions and listeners:
  - `db/hooks.php`
  - `classes/hook/course_deletion.php` (verifying compatibility with `\core_course\hook\before_course_deleted`).
- Audit all event observers:
  - `db/events.php`
  - `classes/observer.php` (verifying event signature compatibility and handlers).
- Audit adhoc tasks:
  - `classes/task/send_webhook.php`
  - `classes/task/send_section_webhook.php`
  - `classes/task/bulk_sync.php`
  - Ensure compatibility with `\core\task\adhoc_task::execute()`.
- Audit privacy provider:
  - `classes/privacy/provider.php` (verifying `\core_privacy\local\metadata\null_provider` interface).
- Audit backup/restore:
  - `backup/moodle2/restore_local_shula_plugin.class.php`.
- Audit services and settings:
  - `classes/service/*.php`
  - `classes/admin/tool_host_setting.php`
  - `settings.php`
- Security and Coding Standards:
  - Verify zero access to `$_GET`, `$_POST`, `$_REQUEST`.
  - Validate clean syntax on PHP 8.4+.

### Out of Scope
- Redesigning webhook payload structures.
- Changing Shula API contract.

---

## 2. Decisions & Rationale
- **Systemic API Verification**: Ensuring all core hook and event listeners strictly align with Moodle 5.3 guarantees seamless event propagation and eliminates silent task dropouts.
- **Strict Security Compliance**: Enforcing zero superglobal access protects against parameter tampering and injection vulnerabilities.

---

## 3. Context & Guidance
- Reference Moodle 5.3 `UPGRADING.md` and `public/course/upgrade.txt`.
- Adhere to `moodle-peer-review` and `moodle-security-check` guidelines.
