# JetBrains Air Cloud Environment Configuration

This directory configures the cloud environment for `moodle-local_shula` (`MOODLE_503_STABLE`) based on `.github/workflows/ci.yml`.

## Startup Script

`.air/cloud/startup.sh` runs automatically before the agent starts and is idempotent across task creation and resume:

- Installs PHP (with `curl`, `gd`, `intl`, `mbstring`, `pgsql`, `soap`, `xml`, `zip`, `bcmath`, `pcov`, `readline`, `sqlite3`), PostgreSQL, Composer, and `en_AU.UTF-8` locale.
- Configures PHP CLI (`max_input_vars=5000`, `opcache.enable_cli=1`, `opcache.jit=disable`).
- Starts PostgreSQL locally with `trust` authentication on `127.0.0.1:5432`.
- Installs `moodlehq/moodle-plugin-ci` (`^4`) and Moodle `MOODLE_503_STABLE` under `~/.moodle-ci/`, symlinking the repository into `public/local/shula` so edits are immediately reflected in test runs.
- Persists `PATH`, `DB`, `MOODLE_BRANCH`, `MOODLE_DIR`, and `PLUGIN_DIR` in `~/.bashrc`.

## Recommended Air Teams UI Settings

Configure the remaining environment parameters in Air Teams (**Settings → Environments**):

- **VM Size**: **Medium** (4 CPUs / 16 GB RAM / 30 GB disk) or **Large** (8 CPUs / 32 GB RAM / 50 GB disk) for fast PHPUnit/Composer/Moodle setup.
- **Internet Access**:
  - Default preset works for PHP, Composer, GitHub, and PHPUnit checks (the startup script automatically falls back if `esm.sh` is unreachable).
  - To run full `npm install` / `moodle-plugin-ci grunt`, add `esm.sh` to **Additional domains** (or select **All domains**).
- **Execution timeout, sec**: `600` (default) is sufficient for initial setup; increase to `900` if network downloads are slow.
- **Exposed ports**: None required for CLI/PHPUnit CI runs.

## Running CI Checks in the Environment

```bash
moodle-plugin-ci phplint
moodle-plugin-ci phpcs --max-warnings 0
moodle-plugin-ci phpdoc --max-warnings 0
moodle-plugin-ci validate
moodle-plugin-ci savepoints
moodle-plugin-ci mustache
moodle-plugin-ci phpunit --fail-on-warning
```
