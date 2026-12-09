---
name: local-shula-devtools
description: Use when checking local_shula's Phase 5 coverage gate with tests/tools/coverage_gate.php.
metadata:
  version: "1.0.0"
  tools: [coverage_gate.php]
---

# local_shula developer tools

## Workflow: coverage gate

1. Run PHPUnit with a Clover report (`--coverage-clover clover.xml`).
2. `php local/shula/tests/tools/coverage_gate.php check --clover=clover.xml --failures-only --fields=file,percent,missed`.
3. Exit 1 lists each file below the threshold with the `missed` line numbers. Add tests; do not lower the threshold.

## Invariants

* JSON is the default output; never parse anything else.
* Always use `--fields`, and `--ndjson` for long lists.
* Paths with `..`, `%xx`, `?`, `#` or control characters are refused (exit 2).
