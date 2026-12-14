# WP Branches For Post 2.3.5

## Highlights

- **Backslash-safe branching & merging (#57):** Properly slash baseline snapshots, restored metadata, and review notes before `update_post_meta()` so posts containing backslashes (such as Windows paths or escaped block attributes) can be branched, rebased, and merged cleanly.
- **Independent editorial approval & attachment visibility (#58):** Prevent the user who requested a review from approving their own request even if they did not create the branch; verify `read_post` capability before exposing featured image titles or thumbnail URLs in merge reviews; escape the workflow admin-bar title.
- **Complete user-facing translations (#56):** Make remaining workflow, conflict-resolution, and scheduled-merge messages translatable, fix synced-pattern pluralization with `_n()`, expose readable `state_label` and `schedule_error_message` fields alongside existing REST keys, and update Japanese (`ja`), Simplified Chinese (`zh_CN`), and Traditional Chinese (`zh_TW`) catalogs.
- **WordPress 7.2 compatibility (#59):** Verified against WordPress 7.2 on PHP 8.2, 8.3, and 8.4 and updated `Tested up to: 7.2`.
- **Documentation & dependencies (#51, #60, #61):** Cleaned up workflow/merge/sync PHPDoc comments, updated `@wordpress/*` packages, and remediated high/critical development dependency advisories.

## Compatibility

- WordPress **6.6+** (tested through **7.2**)
- PHP **8.2+** (tested on **8.2**, **8.3**, and **8.4**)
