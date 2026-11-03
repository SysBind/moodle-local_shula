# Phase 2: Implementation Plan - PHPUnit Modernization

## Task Breakdown
1. **Audit All Test Files**:
   - Inspect all PHP files in `public/local/shula/tests/` to identify all docblock annotations:
     - `@covers` / `@coversClass` / `@coversFunction`
     - `@dataProvider`
     - `@group`
2. **Apply PHP 8 Attributes**:
   - Replace class-level `@covers \local_shula\...` with `#[\PHPUnit\Framework\Attributes\CoversClass(\local_shula\...::class)]`.
   - Replace `@group local_shula` with `#[\PHPUnit\Framework\Attributes\Group('local_shula')]`.
   - Replace method-level `@dataProvider provider_name` with `#[\PHPUnit\Framework\Attributes\DataProvider('provider_name')]`.
3. **Syntax Verification**:
   - Run `php -l` across all modified test files to ensure syntactically valid PHP 8 attribute usage.
4. **Execution Verification**:
   - Run PHPUnit test suite using strict diagnostic flags.
   - Confirm zero deprecations and zero notices.
5. **Update Validation Dossier**:
   - Record test run counts, execution output, and approval status.
