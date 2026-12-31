# WP Branches For Post 2.3.6

## Highlights

- **Conservative recursive container-block merge (#71):** When both the original and working branch independently edit different child blocks inside the same container block (such as `core/group`, `core/columns`, or `core/column`), `Block_Merge` now recursively merges `innerBlocks` (up to depth 4) when outer attributes, wrapper markup, and shared-reference invariants remain intact. Overlapping child edits, container attribute changes, reordered/duplicate blocks, freeform markup, and nested synced patterns continue to fail closed as normal conflicts.
- **Workflow lifecycle action hooks (#71):** Added five action hooks (`wbfp_workflow_review_requested`, `wbfp_workflow_approved`, `wbfp_workflow_changes_requested`, `wbfp_workflow_scheduled`, and `wbfp_scheduled_merge_failed`) so sites can attach custom notifications or audit logging without modifying plugin UI or translations.
- **Documentation & dependencies (#69, #70):** Updated all `@wordpress/*` packages (including `@wordpress/scripts` 38.0.1 and `@wordpress/components` 45.2.1), remediated high-severity `npm audit` advisories, and synced `README.md` and `ARCHITECTURE.md` with the current implementation.

## Compatibility

- WordPress **6.6+** (tested through **7.2**)
- PHP **8.2+** (tested on **8.2**, **8.3**, and **8.4**)
