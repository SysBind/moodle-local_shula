# local_shula developer tools

Two read-mostly CLI tools for this plugin's CI and for agents working on it. Neither is part of the plugin's
runtime. Both bootstrap Moodle's `config.php` without a database (`ABORT_AFTER_CONFIG`), so run them from the
plugin as installed in a Moodle tree (`local/shula/tests/tools/...`).

| Tool | Purpose | Mutates |
| --- | --- | --- |
| `mds_inventory.php` | Lists the Moodle design system (`mds-`) classes a core ships; checks the plugin uses no other. | `write` only |
| `coverage_gate.php` | Fails when a class Phase 5 added or changed is below 100% line coverage. | never |

## Rules for agents

* Start with `php <tool> schema`: commands, options, types, enums, outputs and exit codes, as JSON.
* Output is JSON by default. Errors are JSON too: `{"ok": false, "error": {"code", "message"}}`, exit code 2.
* Always pass `--fields=...` when you only need some fields, and `--ndjson` for long lists
  (one `{"type": "item"}` line per row, then one `{"type": "summary"}` line).
* For `coverage_gate.php check`, add `--failures-only --fields=file,percent,missed`.
* Always run `mds_inventory.php write --dry-run` first; it reports `changed` without writing. `write` can only
  write `tests/tools/design-system-inventory/<branch>.txt`.
* Options can be sent as one JSON object: `--json='{"command": "check", "clover": "clover.xml"}'`, or on stdin
  with `--json=-`. Flags override the JSON payload.
* Paths are refused when they hold `..`, control characters, percent-encoding, `?` or `#`. The tools treat
  their caller as untrusted, and strip control characters from anything they echo back from files.

## Examples

```sh
php local/shula/tests/tools/mds_inventory.php check --inventory=local/shula/tests/tools/design-system-inventory/MOODLE_503_STABLE.txt
php local/shula/tests/tools/mds_inventory.php write --branch=MOODLE_503_STABLE --dry-run
php local/shula/tests/tools/coverage_gate.php check --clover=/tmp/clover.xml --failures-only --fields=file,percent,missed
```

The files the coverage gate checks are listed in `coverage-gate.json`. Lines before a class declaration (the
`MOODLE_INTERNAL` check and `require_once` lines) are not counted: PHPUnit loads each covered class to read its
attributes before it records coverage.
