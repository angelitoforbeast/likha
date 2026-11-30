# 331 - result

## Plan

What the code says first:
- `last_send` has one reader: `PageSettingsGrid::build()` puts it in `info.last_send`, and the settings page's script uses it in `tested()`. The browser asks that question again after a live change (Test, a save, the poll). Those answers bring cells, never a new `last_send`. Example: a page has an X for its template at page load and a real send after its setup. Test clears the X, and the page must then show Ready by that send. So the screen needs `last_send` for pages with an X too. `Chatblast::missingByPage()` reads only `tested`.
- The flow and field rows are never written with a `source`, so the script's "set by the check" is the same as the server's. A Ready page never needs `last_send` on the screen.
- On MySQL (utf8mb4_unicode_ci) `LOWER(TRIM(page_name)) = ?` also matches accents ("Nina" = "Niña"). `DISTINCT page_name` returns only one of the spellings the collation calls equal. Filtering that list in PHP alone could lose a real send that counts today and block a Ready page. So the page key itself, with the leading spaces seen in the list, also goes into the IN list, and the collation does the matching as before.

Build:
1. Red tests in `ChatblastReadyReadTest`, one or more per case, with the old logic in `Support/BaseChatblastReady.php`. The mixed data runs twice: on plain SQLite, and with a collation on `page_name` that acts like production's.
2. `ChatblastReady::fresh()`: the answer without the send first. Only on NOT_TESTED with a setup change: one DISTINCT read of `page_name`, then one EXISTS on `page_name IN (...)` with `queued_at >=` the change.
3. `ChatblastReady::states(bool $screen = false)`: the same rule. One DISTINCT read and one grouped read for the pages that need it. `$screen` (used only by `PageSettingsGrid`) also includes pages blocked by another reason.
4. Related tests, stories, result, push.

## What shipped

## Evidence per done-when item

## Story changes

## Rulings

## Merge danger
