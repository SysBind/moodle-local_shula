---
name: local-shula-devtools
description: Use when checking local_shula's Moodle design system usage or its Phase 5 coverage gate, with tests/tools/mds_inventory.php and tests/tools/coverage_gate.php.
metadata:
  version: "1.0.0"
  tools: [mds_inventory.php, coverage_gate.php]
---

# local_shula developer tools

## Workflow: design system check (MOODLE_503_STABLE and later)

1. `php local/shula/tests/tools/mds_inventory.php schema` to confirm the commands.
2. `php local/shula/tests/tools/mds_inventory.php usage --fields=class` to see what the plugin uses.
3. `php local/shula/tests/tools/mds_inventory.php check` to compare with the core it is installed in, or
   `--inventory=local/shula/tests/tools/design-system-inventory/<branch>.txt` for the committed list.
4. Exit 1 lists `missing` classes: replace each with the core pattern (core form element, Bootstrap class or core
   template). Never re-implement a design system component.
5. To refresh the committed list: `write --branch=<branch> --dry-run`, then `write --branch=<branch>`.

## Workflow: coverage gate

1. Run PHPUnit with a Clover report (`--coverage-clover clover.xml`).
2. `php local/shula/tests/tools/coverage_gate.php check --clover=clover.xml --failures-only --fields=file,percent,missed`.
3. Exit 1 lists each file below the threshold with the `missed` line numbers. Add tests; do not lower the threshold.

## Invariants

* JSON is the default output; never parse anything else.
* Always use `--fields`, and `--ndjson` for long lists.
* Always use `--dry-run` before `write`.
* Paths with `..`, `%xx`, `?`, `#` or control characters are refused (exit 2).
