# local_shula developer tools

A read-only CLI tool for this plugin's CI and for agents working on it. It is not part of the plugin's
runtime. It bootstraps Moodle's `config.php` without a database (`ABORT_AFTER_CONFIG`), so run it from the
plugin as installed in a Moodle tree (`local/shula/tests/tools/...`).

| Tool | Purpose | Mutates |
| --- | --- | --- |
| `coverage_gate.php` | Fails when a class Phase 5 added or changed is below 100% line coverage. | never |

## Rules for agents

* Start with `php <tool> schema`: commands, options, types, enums, outputs and exit codes, as JSON.
* Output is JSON by default. Errors are JSON too: `{"ok": false, "error": {"code", "message"}}`, exit code 2.
* Always pass `--fields=...` when you only need some fields, and `--ndjson` for long lists
  (one `{"type": "item"}` line per row, then one `{"type": "summary"}` line).
* For `coverage_gate.php check`, add `--failures-only --fields=file,percent,missed`.
* Options can be sent as one JSON object: `--json='{"command": "check", "clover": "clover.xml"}'`, or on stdin
  with `--json=-`. Flags override the JSON payload.
* Paths are refused when they hold `..`, control characters, percent-encoding, `?` or `#`. The tool treats
  its caller as untrusted, and strip control characters from anything they echo back from files.

## Examples

```sh
php local/shula/tests/tools/coverage_gate.php check --clover=/tmp/clover.xml --failures-only --fields=file,percent,missed
```

The files the coverage gate checks are listed in `coverage-gate.json`. Lines before a class declaration (the
`MOODLE_INTERNAL` check and `require_once` lines) are not counted: PHPUnit loads each covered class to read its
attributes before it records coverage.

The design system check (`mds_inventory.php`) is on the MOODLE_503_STABLE branch only: Moodle 4.5 has no Moodle
design system, and this branch's templates use Bootstrap classes.
