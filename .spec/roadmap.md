# local_shula Implementation Roadmap

This roadmap tracks all implementation phases for modernizing `local_shula` to full Moodle 5.3 compatibility under Spec-Driven Development (SDD).

**Status Legend:**
- `[ ]` Pending
- `[*]` In Progress
- `[x]` Complete / Approved

---

## Phases

### Phase 1: SDD Foundation & Environment Setup
- [x] Establish `.spec/` directory with `specification.md`, `tech-stack.md`, and `roadmap.md`.
- [x] Set up phased task dossiers under `.spec/tasks/` (`phase-1-metadata`, `phase-2-phpunit-modernization`, `phase-3-core-api-audit`).
- [x] Verification: Directory and spec structure conforms to SDD guidelines.

### Phase 2: Metadata, Version & Documentation Update
- [x] Update `version.php` to `$plugin->requires = 2026100200` and `$plugin->supported = [405, 503]`.
- [x] Bump plugin release version to `2026110301` / `2.1.0`.
- [x] Update `README.md` and `CHANGELOG.md` with Moodle 5.3 release notes.
- [x] Verification: `php -l version.php` clean, metadata validated.
- [x] 2.1.1: correct the metadata to `$plugin->requires = 2026100500` (Moodle 5.3) and `$plugin->supported = [503, 503]`, point CI and Composer at Moodle 5.3, and add the Marketplace listing requirements (licence file, issue tracker, external service) ([#1](https://github.com/SysBind/moodle-local_shula/issues/1)).

### Phase 3: PHPUnit Modernization (PHP 8 Attributes & Strict Diagnostics)
- [x] Modernize all test files in `tests/` from `@covers` / `@dataProvider` docblocks to `#[\PHPUnit\Framework\Attributes\CoversClass]` and `#[\PHPUnit\Framework\Attributes\DataProvider]`.
- [x] Audit tests for missing assertions, early returns, and guard clauses to ensure 100% functional and branch coverage.
- [x] Verification: Zero docblock annotations remaining, clean syntax across all test suites.

### Phase 4: Core APIs, Hooks, Observers & Security Audit
- [x] Audit `db/hooks.php` and `classes/hook/course_deletion.php` against Moodle 5.3 hook dispatch APIs.
- [x] Audit `db/events.php` and `classes/observer.php` for course/section/module/recyclebin events.
- [x] Audit adhoc task execution (`send_webhook`, `send_section_webhook`, `bulk_sync`).
- [x] Audit privacy provider (`classes/privacy/provider.php`) and backup/restore steps.
- [x] Run static analysis (`phplint`, `phpcs --standard=moodle`) and security check (no superglobals, sanitized input/output).
- [x] Verification: Clean static analysis and security compliance report.

---

## Phase Task Log & Approvals

| Phase | Task Folder | Status | Approver | Timestamp |
| :--- | :--- | :--- | :--- | :--- |
| Foundation | `.spec/` | Complete | User / Plan | 2026-11-03 02:15:00 |
| Metadata | `.spec/tasks/phase-1-metadata/` | Complete | User / Plan | 2026-11-03 02:20:00 |
| PHPUnit | `.spec/tasks/phase-2-phpunit-modernization/` | Complete | User / Plan | 2026-11-03 02:28:00 |
| Core Audit | `.spec/tasks/phase-3-core-api-audit/` | Complete | User / Plan | 2026-11-03 02:32:00 |
