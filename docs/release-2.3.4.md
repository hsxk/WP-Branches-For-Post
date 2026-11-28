# WP Branches For Post 2.3.4 — release candidate

Maintenance only; no new editorial features, schema changes, or translation changes.

## Scope
- Include already merged WordPress dependency/build-tool updates (#37–#41).
- Include the independently green api-fetch 8.1.0 dependency candidate (#47) and its complete npm lockfile; revalidate the final combined release HEAD.
- Defer optional editor/plugins/i18n major upgrades (#45/#46/#48) to separate maintenance after this patch: their individual CI passed, but combined compatibility and dependency resolution have not been validated. Defer element #49 pending multilingual browser regression (its initial run timed out).
- No changes to approved translation strings; remove redundant old release announcements from the readme, retain changelog and existing guides.
- Keep PHP 8.2 and WordPress 6.6 minimum support.
- Synchronize PHP header and constant, README Stable tag, package manifest and lockfile version.

## Release gates (all must pass on the final HEAD)
- PHP lint and WordPress Coding Standards on PHP 8.2/8.3/8.4; Composer and npm audit.
- JavaScript/CSS lint; deterministic npm install and reproducible committed editor build.
- Approved translations and WordPress Plugin Check.
- Real WordPress integration matrix including 6.6 and 7.1.3, taxonomy and Polylang-style regressions, plugin coexistence.
- Gutenberg/Classic Editor, multilingual browser tests, 35-case tutorial screenshot contract.
- Actual release ZIP allow/deny audit, archive integrity and packaged version/source checks; artifact review.

Do not publish until all gates are green. After approval, merge the release preparation PR and use the existing release/v2.3.4 workflow from the exact merged commit; do not create the publishing branch during preparation.
