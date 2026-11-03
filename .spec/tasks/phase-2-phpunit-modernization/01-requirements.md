# Phase 2: PHPUnit Modernization Requirements

## 1. Scope
### In Scope
- Modernize all 20 test files in `public/local/shula/tests/`:
  1. `availability_rule_test.php`
  2. `client_test.php`
  3. `course_deletion_test.php`
  4. `hidden_text_test.php`
  5. `managed_module_test.php`
  6. `observer_test.php`
  7. `packaging_test.php`
  8. `payload_builder_test.php`
  9. `registrations_test.php`
  10. `restore_test.php`
  11. `services_test.php`
  12. `settings_test.php`
  13. `shula_lti_test.php`
  14. `task_dedupe_test.php`
  15. `upgradelib_test.php`
  16. `webhook_tasks_test.php`
  17. `privacy/provider_test.php` (under `tests/privacy/`)
  18. Any other fixture/test files in `tests/`.
- Replace docblock annotations (`@covers`, `@coversClass`, `@dataProvider`, `@group`) with PHP 8 attributes:
  - `#[\PHPUnit\Framework\Attributes\CoversClass(...)]`
  - `#[\PHPUnit\Framework\Attributes\CoversFunction(...)]`
  - `#[\PHPUnit\Framework\Attributes\DataProvider('...')]`
  - `#[\PHPUnit\Framework\Attributes\Group('local_shula')]`
- Ensure strict compliance with Moodle 5.3 PHPUnit standards:
  - Zero deprecations for PHPUnit annotations.
  - Zero unhandled `debugging()` notices or missing `$this->resetAfterTest()`.
  - Full branch and functional coverage for all plugin logic.

### Out of Scope
- Changing test assertions or business logic unless required for Moodle 5.3 compatibility.

---

## 2. Decisions & Rationale
- **Native PHP 8 Attributes**: In PHPUnit 11 / Moodle 5.3, docblock annotations are deprecated and trigger warnings or failures under `--fail-on-notice --display-phpunit-deprecations`. Native attributes maximize test suite durability and execution speed.
- **Strict Verification Flags**: Running with `--fail-on-notice` guarantees no hidden `debugging()` notices pass unnoticed.

---

## 3. Context & Guidance
- Fully qualify attribute references or import them clearly (`use PHPUnit\Framework\Attributes\CoversClass;`, etc.).
- Maintain existing test semantics and data providers.
