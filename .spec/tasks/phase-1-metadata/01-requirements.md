# Phase 1: Plugin Metadata & Documentation Requirements

## 1. Scope
### In Scope
- Update `public/local/shula/version.php`:
  - Require Moodle 5.3 baseline: `$plugin->requires = 2026100200;`.
  - Support branches 405 (Moodle 4.5 LTS) and 503 (Moodle 5.3+): `$plugin->supported = [405, 503];`.
  - Increment version to `2026110301`.
  - Set release string to `'2.1.0'`.
- Update `public/local/shula/README.md`:
  - Update Moodle compatibility statement to explicitly include Moodle 5.3+.
- Update `public/local/shula/CHANGELOG.md`:
  - Add release entry for `v2.1.0` detailing Moodle 5.3 compatibility, baseline bump, and PHPUnit 11 modernisation.

### Out of Scope
- Code modifications to observer or service logic.
- Database table modifications in `install.xml`.

---

## 2. Decisions & Rationale
- **Supported Branches `[405, 503]`**: Retaining 405 in supported array maximizes utility by preserving compatibility for existing Moodle 4.5 LTS institutions while enabling full Moodle 5.3 operation.
- **Version Bump Strategy**: Using `2026110301` adheres to Moodle's YYYYMMDDXX convention, preventing upgrade collision while triggering Moodle's plugin upgrade routine cleanly.

---

## 3. Context & Guidance
- `version.php` must strictly conform to Moodle version standards.
- PHP syntax must be verified using `php -l`.
