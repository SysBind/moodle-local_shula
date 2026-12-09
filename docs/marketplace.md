# Moodle Marketplace submission preparation

This checklist is based on the [Moodle Marketplace Plugin Submission Guidelines](https://moodle.atlassian.net/wiki/external/ODRhYjAyNTY4NDVmNGJlNjljN2ViMzkwYzdmYmIwMGI), published 17 November 2026. It is an owner handoff, not a claim that the listing is approved or ready to publish.

## Listing draft

- **Name:** Shula AI for Moodle
- **Component:** `local_shula`
- **Short description:** Connects Moodle courses that use the Shula External tool to Shula, an AI tutor, by sending signed background updates containing course structure and teacher-provided content.
- **Full description:** This local plugin synchronizes the structure and teacher-provided content of Moodle 4.5 courses using a configured Shula LTI tool. It delivers updates through Moodle cron using signed webhooks and provides a restricted Moodle web service through which Shula can download referenced course files. It does not change Moodle course content or add a user-facing Moodle page. Moodle 4.5, a running cron, and a Shula subscription for the institution are required. The README documents installation, configuration, privacy boundaries, and the role and token required for file access.
- **Supported Moodle versions:** Moodle 4.5 only, as declared in `version.php`.
- **License:** GNU GPL v3 or later; the full licence is in `LICENSE`.
- **Dependencies:** Moodle core only; no Composer command or bundled third-party library is required to install or run the ZIP.
- **Source code:** <https://github.com/sysbind/moodle-local_shula>
- **Issue tracker candidate:** <https://github.com/sysbind/moodle-local_shula/issues>
- **Documentation candidate:** the repository `README.md`.

The README is the proposed source for the Marketplace description. Keep the explicit Shula subscription requirement and the privacy details visible in the listing; the plugin sends course structure, teacher-provided content, and limited availability-restriction metadata to Shula, as described in the README and Privacy API provider.

## Owner decisions and materials still required

1. **Confirm the Shula service and listing type before submission.** The README states that institutions need a Shula subscription. The guidelines require a paid Marketplace listing if the paid service is provided by the plugin provider, and customers must be able to purchase it through Marketplace; a free listing cannot require an off-site provider subscription. Confirm whether Shula is provider-owned or an independent third-party service. If it is provider-owned and paid, arrange Marketplace sales and listing terms before submission. If it is third-party, provide the service name, how users obtain credentials, configuration instructions, unconfigured-service limitations, and the relevant privacy/legal links.
2. **Verify access to the candidate source and issue tracker.** Marketplace requires an accessible issue tracker. Confirm that the issue URL is public and functional, or replace it with an accessible tracker; if source access is private, arrange reviewer access.
3. **Provide screenshots.** Capture genuine screenshots of the plugin's settings and relevant Moodle configuration in a safe demo site. Redact institution IDs, endpoints, tokens, signing secrets, personal data, and course content; no screenshots are included in this repository yet.
4. **Prepare reviewer access.** Provide the reviewer with the information or demo credentials required to test the integration. Share credentials through the Marketplace review process only; never commit them to the repository.
5. **Confirm intellectual-property rights and legal details.** The submitter must have rights to all submitted code and screenshots and accept the Marketplace provider terms. Confirm the provider's privacy/service terms and any institutional or data-processing links before filling in the listing.
6. **Complete the Marketplace listing and publish it.** The account owner must choose the final free/paid classification, submit the ZIP and listing information, pass Marketplace's archive validation and Moodle plugin CI checks, respond to review requests, and publish the listing after approval.

## Branch-specific badges and release tags

Each `MOODLE_XXX_STABLE` branch must use its own exact branch name in both README badge images and their links.
When preparing another maintenance branch, update all four URLs together rather than copying the badges unchanged.
For example, `MOODLE_503_STABLE` uses that branch for CI and the `MOODLE_503_STABLE-v*` release-tag filter.

The [Shields release badge](https://shields.io/badges/git-hub-release) filters tag names, not Git branch ancestry.
Name release tags `<branch>-v<plugin-version>` and create them on the corresponding branch's reviewed release commit.
For this branch and release:

```sh
git switch MOODLE_405_STABLE
git tag -a MOODLE_405_STABLE-v2.0.1 -m "Shula 2.0.1 for Moodle 4.5"
```

Publish a non-prerelease GitHub release from that existing tag. The badge selects the latest matching release by
date, and its link lists only matching published, non-prerelease tags. Unprefixed tags and other branches' tags
are intentionally excluded; until a matching release is published, the badge will not display a release.

## Release archive

Create the ZIP from the release commit or tag so the archive matches the reviewed source. Run this from the release commit; `HEAD` must contain the reviewed version. The root must be a single `shula/` directory, which Moodle installs as `local/shula`:

```sh
git archive --format=zip --prefix=shula/ --output=local_shula-2.0.1.zip HEAD
```

The `.gitattributes` rules exclude CI configuration, tests, and `docs/marketplace.md`; runtime files, `README.md`, `CHANGELOG.md`, and `LICENSE` remain in the ZIP. The plugin has no Composer manifest or Composer installation step; Moodle reads its requirements from `version.php`. Inspect the archive before uploading and use the exact artifact that passes Marketplace validation.

## Validation status

- Repository metadata and release notes are kept in sync by `tests/packaging_test.php`.
- `.github/workflows/ci.yml` runs Moodle plugin CI against Moodle 4.5, PHP 8.1–8.3, MariaDB, and PostgreSQL; `.gitlab-ci.yml` retains Moodle plugin CI without the Composer package build template.
- CI uses Composer only to install the separate `moodlehq/moodle-plugin-ci` tool and Moodle's test dependencies, not to install Moodle core or this plugin as Composer packages.
- Local PHPUnit, PHP syntax, and database checks still need to run in an environment with PHP and Moodle's supported database services. Marketplace review, screenshots, reviewer access, public issue tracker access, service classification, and final account submission remain owner actions.