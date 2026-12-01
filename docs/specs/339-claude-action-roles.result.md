# Result: spec 339, Claude Action per role

**Status:** the first part of this file is the first report, on 6852f5f0. **Later sections at the end replace it where they differ:** the browser check of 6852f5f0, and **amendment 2, which fixes a major bug (C1) and corrects the proof of `/data` and ad-delivery, what happens when saves overlap, and the steps for going back.** Not released.
**Date:** 2026-12-01
**Branch:** `feat/339-claude-action-roles`, from 1c935051 (not pushed)

## What it does

On **Column Settings → Page Summary Table**, the CEO can tick **Claude Action** for Marketing and for Marketing - OIC, separately. A ticked role gets a `Claude Action` column on `/owner/private` with the action text only. Nobody new sees it until a CEO ticks it after the release.

**How it decides:** `OwnerColumnSettingsController::roleSeesClaudeAction($role)` is the one check. It reads the saved row each time, with no cache. Only `CEO`, or a listed role with a tick, gets a yes. An unknown role, a missing or broken setting, and a failed read mean no.

| File | Change |
|---|---|
| `OwnerColumnSettingsController` | The list is split into `CEO_ONLY` (three columns, always) and `CEO_ONLY_UNTIL_TICKED` (`claude_action`). `CEO_COLUMNS`, both together, is used where the old list was: hiding, saving and placement. `roleListToSave()` saves a tick, `tickedColumns()` reads it, `roleSeesClaudeAction()` decides, and `lockedForRoles()` lists the locked checkboxes. **`loadConfig()` still always hides all four from other roles** |
| `OwnerPrivateController` | `index()` opens the column after the check. `claudeNotesFor()` gives `item-summary` its notes: whole for a CEO, the action only for a ticked role in the `/owner/private` request, or none. `page-range-breakdown` and the breakdown page are unchanged |
| `OwnerPrivateColumns` | The label, and a `$claudeAction` argument that can open only `claude_action` |
| `private.blade.php` | For a ticked role and the CEO's view as Marketing: a text-only cell, `for=owner_private` in the request, and no source or time in the hover text. The new Blade lines print nothing on other pages |
| `column_settings_section.blade.php` | The locked columns now depend on the section |

No new table, column, setting row, JSON field, migration, package, job or permission system.

## R2: what a tick is

A tick is saved as `claude_action:ticked` in that role's existing `visible_by_role` list, in the existing `owner_private_cols` row. A plain `claude_action` is never a tick.

- **Why old data can't turn it on:** `save()` has kept only catalog ids since the first commit of this controller (dfb0b023), and this value isn't one. It isn't in any migration or seed, and no other app code writes this row (only migrations do). Live data and manual database edits weren't checked.
- **The browser never decides.** The page sends a normal `claude_action`. The server checks for a CEO, the table and the role, and then stores the value itself. A posted `claude_action:ticked` is dropped, also from a CEO.
- **Order-only and hidden-only saves** keep existing ticks, and never turn an old plain id into one.
- **Two CEOs saving at once:** the last save wins, as today for every column. A settings tab that was opened before an untick brings the tick back if it's saved later. An order-only save (a column dragged on `/owner/private`) reads the row and then writes it, so one that overlaps an untick can do the same. The first case is tested; the overlapping one isn't. **After an untick, reload the settings page to check it.**
- **Save as default and Reset** copy the row as it is. **A Reset brings back a tick only if a CEO saved that tick in the default after this release.** An old default can't.

| It's never a column in | Test |
|---|---|
| The order, hidden lists, defaults, catalogs and new-column placement of all four tables, including `REPLACED_UNTIL_SAVED` ids and campaigns | S_339_1_14, S_339_1_15 |
| Formatting rules (column, compared column, reference) | S_339_1_14 |
| The settings pages (HTML, script and JSON) and the `/owner/private` source | S_339_1_2, S_339_2_5 |
| Save as default and Reset | S_339_1_12 |
| Duplicates: stored twice, it counts once | S_339_1_14 |
| `/item` and `/item/photo`: the same page with and without a tick | S_339_2_4 |

## Every answer, and who gets the text

| Answer | CEO | Ticked role | Not ticked | Test |
|---|---|---|---|---|
| `/owner/private` source | as before | one header, a text-only cell | no header, no cell | 2_5, 4_2; browser (not ticked only) |
| `item-summary` with `for=owner_private` (load, poll, Refresh, other date forms) | as before | action text only | none | 2_1, 2_2, 2_7, 3_1 |
| `item-summary` without it, or with a made-up flag (`/item`, `/item/photo`) | as before | none | none | 2_2, 2_3, 2_4 |
| `page-range-breakdown`, the breakdown page and the matrix | as before | none | none | 2_2, 2_3, 2_4 |
| `/data`, ad-delivery, the team's Action log | no notes | no notes | no notes | 2_2, 2_3 |
| Snapshots (list, one, save), daily page, settings page | as before | 404 | 404 | 4_1, 1_10 |
| Both edit routes | as before | 404 | 404 | 4_1, `ClaudeActionSaveRouteTest` |
| Other roles / signed out | | 404 / sign-in page or 401 | | 4_4 |

- **`for=owner_private` isn't the access check.** A ticked role can send it from anywhere and get the action text it's already allowed to see. It only keeps `/item` and `/item/photo` as they are. **The access check is the tick.** An unticked role that copies the request gets nothing.
- **Sort and search** use the rows already in the browser. There's no CSV export or copy of the notes on `/owner/private`.
- **The id `claude_action`** was already in every role's page (settings JSON, hover script and CSS), and it stays there. Unticked roles still get it, but not the header or text.
- **Rows:** `item-summary` has no team or person limit. It leaves out excluded pages and pages with no row. Notes are only added to rows that are already in the answer, so a tick adds no rows. Notes of an excluded page, a page with no row and an unknown page were never sent (2_1).
- **Expanded rows in `/owner/private`** show only the campaign, ad set and ad panel, plus a copy of the main header. They have no Claude Action cell of their own and don't use `page-range-breakdown`, so that endpoint didn't change. The copied header goes over the main row's own cell. This comes from reading the code; it wasn't checked in a browser.
- **View as Marketing** follows Marketing's tick and shows a text-only cell. **The CEO's own JSON still has the whole note, so this isn't a test of what a Marketing account receives.** The role tests are.
- **A tab that's open during an untick:** the next load has no text (the JSON is tested in 3_2). From reading the code, the header stays, with `—` in its cells, until that tab is reloaded. Until then, `—` can look as if there's no note.

## Caches

| Cache | Shared by | Notes in it? |
|---|---|---|
| Spec 326 `SummaryDays` (orders, ad spend, J&T counts, RTS projection per day) | all roles | no |
| `/data` answers (not changed, has no notes) | one role | no |
| Ad-delivery answers (10 minutes) | all roles | no |
| `item-summary`: the whole answer isn't cached | | notes and the tick are read on every request |
| Browser: only the column order is kept on `/owner/private` | one browser | no |

S_339_3_1 loads the three roles in all six orders, with warm, refreshed, expired and empty caches, and after each change of the ticks. After each round, it searches **every value in the test's cache** for a note text. None was found. No cache key changed, and nothing clears a cache.

## Compared with the base

A temporary test (not committed) saved 128 answers on the base and on the new code: 16 addresses, for the CEO, Marketing, OIC and another role, once with nothing saved and once with old lists that already had `claude_action`. Two runs on the base gave the same answers. It replaced only the CSRF token, the address root, line endings, `_cache` and `cached_at`.

- **120 of 128 are the same, byte for byte.** This covers every role's `/owner/private` (also view as Marketing), `/item` (two layouts), `/item/photo`, breakdown, matrix and JSON.
- **The other 8 are the CEO's four settings sections, in both states.** Every difference:

| Section | Difference | Rule |
|---|---|---|
| Page Summary | The label `Claude Action (CEO)` → `Claude Action` in `COL_CATALOG` (1 time) and in the formatting editor's lists (2 times) | R10 |
| Page Summary | `COL_CEO_ONLY` no longer has `claude_action` (1 time) | R1 |
| Breakdown, Campaigns, Daily Summary | The same label in the copy of the Page Summary list that every section carries (`COL_CATALOG` 1 time, formatting editor 1 time) | R10 |

Undoing exactly these edits gives the base page back, byte for byte, in all 8. **The Breakdown page never shows its copy of the Page Summary list:** only a formatting reference uses it, and Breakdown has those off. Its own column keeps `Claude Action (CEO)` because `CATALOG['breakdown']` is a separate list, so it didn't need a new label. Its lock and checkbox are unchanged. Campaigns has references on, so its list of Page Summary columns shows the new name.

## Changed tests

| Test | Old | New | Allowed by |
|---|---|---|---|
| `SharedPagesBasePinTest`, only the `/owner/column-settings/owner-private` hash and its note | `ce3572c2…` | `cc36a533…` | Amendment 1.1. In the test's own render, undoing the four edits gives `ce3572c2ec5c8386fbd831d692bd9f4353bb2e56` again. The `/owner/private` hash is unchanged. It still fails with the base's result, `0e827bb9…` |
| `ClaudeActionColumnSettingsTest`, the label | `Claude Action (CEO)` in both sections | `Claude Action` on Page Summary; Breakdown unchanged | R10, amendment 1.2 |
| the same, the locked list | four columns in both sections | three on Page Summary; Breakdown unchanged | R1 |
| the same, a posted team tick | stored and answered: `['action']`; nothing ticked | Page Summary: `['action', 'claude_action:ticked']`, with only `claude_action` shown as ticked. Breakdown unchanged. `loadConfig()` still hides all four in both | R1, amendment 1.4 |

## Tests

Herd PHP 8.4, one file at a time, on 6911144e (the final code and tests; only documents, stories and screenshots came after it).

| Run | Result |
|---|---|
| Red, new tests on the base code (97bb7bec) | Settings: 28 of 30 fail. 23 of them fail only because `roleSeesClaudeAction()` isn't there yet, which proves nothing by itself; the breaks below prove them. 5 fail on a wrong result. Roles: 19 of 64 fail: a ticked role gets `null` or no column, the request isn't marked, or the column can't be opened. The failed-read test fails because nothing read the setting. The 45 that pass are guard tests; the breaks cover them |
| Green | `ClaudeActionRolesSettingsTest` 31 tests (955 assertions) and `ClaudeActionRolesTest` 64 tests (2,560 assertions) pass |
| Required files: `OwnerPrivate`, `Item`, and 6 column-setting files in `MetaAds` and `RtsProjection` | **68 files, 843 tests. 2 fail, both also on the base:** `SharedPagesBasePinTest` (`/owner/private`, same result as the base) and `ItemTableFitScriptTest`. On the base, 66 files with the same 2 failures. The result line of each of those 66 files is the same; only the two new files are added |

| Rule | Tests (S_339) |
|---|---|
| R1 | 1_1, 1_2, 1_8, 1_11 to 1_13, 1_17 |
| R2 | 1_3 to 1_7, 1_9, 1_14, 1_15, 2_2 |
| R3 | 1_16, 2_2 to 2_6, 3_3, 4_4 |
| R4 | 2_1, 2_5, 3_2, 4_1 |
| R5 | 1_2, 1_9, 1_14, 2_1, 2_5, 4_5 |
| R6 | 1_10, 4_1, `ClaudeActionSaveRouteTest` (unchanged). The save command wasn't changed; `ClaudeActionCommandTest` passes |
| R7 | 3_1 to 3_3 (one request at a time) |
| R8 | 4_2, 4_3, and the comparison with the base |
| R9 | 2_3, 2_4, and the comparison with the base |
| R10 | 1_2, `ClaudeActionColumnSettingsTest` |

## One-line breaks

Each break was made alone in the product code, both new test files were run, and the file was put back. Afterwards, the product files were the same as the commit. **All 39 are caught.** In the first run, 33 of 34 were caught. **M14 got through:** no test noticed a tick showing on another section's settings page. S_339_1_7 now checks this and catches it. M35 and M36 were added after that, and M37 to M39 last, for the guard tests that still had no break. The numbers are S_339 tests. M1 to M13 and M15 to M34 ran before S_339_1_17 and the M14 fix were added, and M14, M35 and M36 ran before S_339_1_17.

| # | Break | Caught by | Failed runs |
|---|---|---|---|
| M1 | check: unknown roles pass | 1.8 | 1 |
| M2 | check: a failed read shows | 1.16, 3.3 | 2 |
| M3 | check: a plain old id counts as a tick | 1.3, 1.4, 2.2 | 12 |
| M4 | check: loose comparison | 1.3 | 1 |
| M5 | check: any role's tick counts | 1.1, 1.2, 1.3, 1.8, 1.11, 1.12, 1.13, 2.2, 2.5, 2.6, 2.7, 3.1, 4.3 | 31 |
| M6 | save: the tick is stored for every table | 1.7 | 1 |
| M7 | save: the other CEO columns are stored | 1.9 | 1 |
| M8 | save: not mapped on a partial save | 1.11 | 1 |
| M9 | save: posted tick values are kept | 1.6, 1.7, 1.9 | 5 |
| M10 | save: anyone may save | 1.10 | 1 |
| M11 | reset: anyone may reset | 1.10 | 1 |
| M12 | loadConfig() opens a granted claude_action | 2.4 | 2 |
| M13 | matrix: old plain ids show as ticked | 1.2, 1.4 | 2 |
| M14 | matrix: a tick shows on every table | 1.7 | 3 |
| M15 | placement: claude_action goes last | 1.15 | 1 |
| M16 | locks: Breakdown is unlocked too | 1.2 | 1 |
| M17 | JSON: the tick is not checked | 2.1, 2.2, 2.6, 3.1, 3.2, 3.3 | 23 |
| M18 | JSON: the flag is not checked (/item) | 2.3, 2.4 | 4 |
| M19 | JSON: the whole note goes out | 2.1, 3.1, 3.2 | 9 |
| M20 | JSON: the check is cached | 2.1, 2.6, 3.1, 3.2, 3.3 | 14 |
| M21 | JSON: the notes are cached for everyone | 3.1, 3.2 | 7 |
| M22 | JSON: the CEO notes go to every role | 2.1, 2.2, 2.3, 2.6, 3.1, 3.2, 3.3 | 32 |
| M23 | page: the column is always open | 2.5, 2.6, 2.7, 3.2, 3.3, 4.3 | 10 |
| M24 | page: the preview follows the CEO, not Marketing | 4.3 | 1 |
| M25 | page: the hidden list is emptied | 2.5, 4.3 | 3 |
| M26 | column list: every CEO column opens | 2.5, 4.5 | 3 |
| M27 | view: the CEO cells go to every role | 2.5, 2.6, 3.2, 3.3 | 8 |
| M28 | view: the preview keeps the edit cell | 4.3 | 1 |
| M29 | view: source and time stay in the hover | 2.5, 4.3 | 3 |
| M30 | view: HTML in the text cell | 2.5 | 2 |
| M31 | view: every page sends the request flag | 2.5, 2.7 | 3 |
| M32 | breakdown JSON: open to ticked roles | 2.3, 2.4 | 4 |
| M33 | breakdown page: follows the tick | 2.4 | 2 |
| M34 | edit route: not only the CEO | 4.1 | 2 |
| M35 | save as default: anyone may | 1.10 | 1 |
| M36 | view: the preview guard never hides claude_action | 4.3 | 1 |
| M37 | page: the CEO also gets the text-only cell | 2.7, 4.2 | 2 |
| M38 | access: every signed-in role may open /owner/private | 4.4 | 1 |
| M39 | snapshots: not only the CEO | 4.1 | 2 |

**Guard tests that already passed on the base** now have a break that they catch: 1_10 (M10, M11, M35), 1_15 (M15), 2_2 (M3, M5, M17, M22), 2_3 (M18, M22, M32), 2_4 (M12, M18, M32, M33) 4_1 (M34 for the edit routes, M39 for the snapshots), 4_2 (M37) and 4_4 (M38, for other roles). **Not shown to fail:** the daily page and settings page parts of 4_1, and the signed-out part of 4_4. They pass on the base and on the new code.

## Browser

**Not finished.** It ran twice, which is the limit per step, in the installed headless Chrome. It used three local servers (8339 to 8341), a throwaway SQLite file with made-up data, no `.env`, and a made-up user chosen by a cookie, so the sign-in page wasn't tested. All hosts except 127.0.0.1 were blocked. Alpine (3.17.5) and Tailwind (4.0.8) came from copies already installed on this computer, in other projects; nothing was downloaded. The site loads its own versions of both, so the look is only close.

1. **First run:** it stopped on the first settings page, before any check. My checker matched elements that aren't column rows.
2. **Second run:** 55 checks passed and 17 failed, then it stopped. **All 17 failures were in the cases that needed a tick, because my checker clicked the wrong button.** The first `save()` button on the settings page is **Save target %**, which shows the same "Saved" message. The throwaway database showed `owner_private_cols` unchanged. **So no role was ever ticked, and the browser check says nothing about a ticked role, either way.** The product wasn't changed for this.

**What it does show, with nobody ticked:** 26 of the passes count. The other 29 are from cases that were meant to have a tick, so they're left out.
- Old saved lists with `claude_action` start unticked. Claude Action is unlocked, and the other three are locked.
- Marketing and OIC, at 1600 × 900 and 390 × 844: the bodies Chrome received, including `item-summary`, and the page have no note text, `Claude Action` header, column or edit control, and there are no script errors.

**Screenshots** (both looked at; only made-up data; nobody was ticked when they were taken):
- `339-1-oic-unticked-desktop.png`: OIC's `/owner/private` at 1600 × 900. Four made-up pages, and Action is the last column. No Claude Action column.
- `339-2-oic-unticked-phone.png`: the same page at 390 × 844, scrolled sideways to the last column, which is Action. The table is small at this width.

I deleted three more screenshots. Their names said "ticked", but they showed pages where nobody was ticked.

**S_339_1_17 doesn't replace the browser check,** but it covers the part that failed: it runs the settings page's own script in Node, ticks a box, saves, and gives exactly what the script sent to the real save route. The tick is stored and shows after a reload.

**To finish it:** the checker must click the Save button inside the column list's own section. Everything in "Not verified" below still needs it.

## Must check before releasing 334

Spec 334 (f27b2d75 in `likha-wt334`) wasn't changed or run. This list comes from reading its code and from a trial merge of d0115330 and f27b2d75 that changed no files or branches (it only added unused objects to Git's storage).

1. **Its loader, `_summary_load_js.blade.php`, is shared by `/owner/private` and `/item`.** `for=owner_private` must be sent only by `/owner/private`, and only when `$claudeActionText` is true. Added to the shared file without that condition, it would send the text to `/item`.
2. **Both of its `item-summary` requests need it:** the load (also its "Calculating…" polls and Refresh) and the `since=` poll. Without it in the poll, the text would disappear after an update.
3. **Its saved days** (`SummaryDays`, and the `DayFiles` files on disk) hold only numbers. I found no notes or roles in them. Keep it that way: the notes and the tick must be read for each answer, after the saved numbers, and never be part of a saved or shared answer. Any answer saved later must leave the text out.
4. **`SnapshotRecords`** keeps a hash of the rows, for a CEO only. Keep that limit: a ticked role must not get a record.
5. **`itemSummary()`:** keep `$this->claudeNotesFor($request, $endDate)`. A merge that brings back `$isCEO ? …forDate() : []` would hide the text from ticked roles. Dropping the `isCEO()` check would show it to everyone.
6. **The merge conflicts in** `OwnerPrivateController`, `private.blade.php`, `SummaryDays`, `OwnerPrivateWarm`, `config/owner_private.php` and `qa/stories.md`. Some of this is also because 334 starts from an older commit. `_claude_action_modal_js.blade.php` merged by itself, but it must stay inside the CEO-only part of the page.
7. **Run both new test files on the merged code**, with S_339_3_1 also checking 334's files on disk. S_339_2_7 runs the old loader's text, so it must be changed for the new one. Check that it covers both requests.

## Incepxion

Live e8d6ab00 has the same product files as Likha's base: both controllers, `ItemController`, the snapshots controller, `OwnerPrivateColumns`, the note service, `app/Services/OwnerPrivate`, both view folders and `routes/web.php`. A trial merge of the build commit (d0115330) conflicts **only in `SharedPagesBasePinTest`**. `qa/stories.md` is also different there, so adding the stories may conflict. Nothing was built or tested there.

**Keep Incepxion's hash, and don't copy Likha's.** Work out its new one there: compare the page before and after, undo the same four edits, and check that this gives Incepxion's old hash.

## Separate finding (not changed)

**`page-range-breakdown` and the single-page breakdown page don't check the page key.** CEO, Marketing and OIC can ask for any page key, including an excluded page that `item-summary` leaves out. Marketing and OIC get that page's numbers and the team's Action notes, but no Claude or CEO notes. This was already the case before this spec. Found by reading the code; not tested with an excluded page.

## Merge danger

**Amendment 2 replaces the "Going back" and "Without SQL" parts below.**

- **Release:** code and views only, with no migration or config. Compiled views must be refreshed, as in any release. Nobody new sees the text after it. To check: before any tick, a Marketing account has no Claude Action column. Then the CEO ticks a role, saves and reloads the settings page.
- **Page tabs open during the release:** an old settings tab can't send a tick, because its own script removes it. If it's saved after someone else's tick, it removes that tick.
- **Going back:** the old code ignores `claude_action:ticked` because it isn't a column id, so the column is hidden from other roles at once. Any save of the Page Summary columns in the old code, including dragging a column on `/owner/private`, removes the tick from the live row. If there's no such save, the tick works again after a new release. The default (`owner_private_cols_default`) can still hold it: the old code copies it without reading it. With the new code, a later Reset would bring it back.

**To remove a leftover tick from the saved default** (not run; only tried on made-up rows in an in-memory SQLite database, where only that row changed and the JSON stayed valid). These are changes to a live database, so they need the owner's approval and the deploy process:

1. Look, and keep the result as a backup:
   ```sql
   SELECT `key`, value, updated_at FROM app_settings
   WHERE `key` IN ('owner_private_cols', 'owner_private_cols_default') AND value LIKE '%"claude_action:ticked"%';
   ```
   If there are no rows, stop: nothing is left.
2. If `owner_private_cols_default` is there, remove only the tick. It's always saved last in a role's list, which is why the first `REPLACE` takes the comma before it:
   ```sql
   UPDATE app_settings
   SET value = REPLACE(REPLACE(value, ',"claude_action:ticked"', ''), '"claude_action:ticked"', '')
   WHERE `key` = 'owner_private_cols_default' AND value LIKE '%"claude_action:ticked"%';
   ```
   It should change exactly 1 row.
3. Check it: `SELECT JSON_VALID(value) FROM app_settings WHERE `key` = 'owner_private_cols_default';` gives 1, and step 1 no longer lists that row. If not, put back the value from step 1.
4. If the live row (`owner_private_cols`) is also listed and must go before a new release, run steps 2 and 3 with that key. Or with the new code, untick the role and save.

Without SQL: in the **new** code, untick the role, save, then click **Save as default**. That replaces the **whole** saved default, including its formatting rules, with the current settings, so only do it if that's what you want.

## Not verified

- **In a browser, for a ticked role:** the settings page's ticks and Save, the column and its text (also HTML shown as text), hover, sort, more / less, expanded rows and the compact view, at both sizes. Also the CEO's page, view as Marketing, and a tab that's open during an untick. The page source, JSON, the request (in Node) and the page script (in Node) are tested.
- **Requests at the same time** (S-339.3.4): the check with three servers never ran. The tests send one request at a time. Nothing about the notes or ticks is stored between requests, but that comes from reading the code.
- **MySQL.** All tests use SQLite. The added query is a normal read of one `app_settings` row.
- **Two saves that overlap** (an order-only save and an untick). One full save after another is tested.
- **Live data:** whether any live row already has the tick value.
- **Incepxion:** nothing was built or tested there. **334:** read and trial-merged only.
- **The full test suite,** as the spec says. `ExampleTest` wasn't run. The other notes' pages (`/item`, `/item/photo`) were compared as HTML and JSON, not opened in a browser.

This says what was tested. It doesn't say that no leak is possible.

## Denials, mistakes and clean-up

- **Denials:** none.
- **Mistakes:** (1) The two browser checker errors above. (2) My helper for the breaks was started three times. It missed M14, then stopped on an escaping error before changing anything, then caught M14, M35 and M36. So M14 was tested twice, but **the helper went over the limit of two tries per step.** M37 to M39 were new breaks, run once each after that. (3) One edit of a test needed Python, which isn't installed, so it did nothing. I made it with Node. (4) One of my checks of the settings page comparison had a wrong escape and found nothing. I fixed it before changing the hash. (5) I first marked the browser stories as passed before the check ran. They were corrected before the commit. (6) One new test expected its keys in another order; only the test was wrong.
- **Clean-up:** the temporary tests are deleted and were never committed, my ports are free, and I left nothing running. My temporary folder is deleted at the end. The other worktrees were only read. The two trial merges only added unused objects to the shared Git storage.

---

# Browser check of 6852f5f0 (one more run and one retry, as allowed after the first report)

This replaces "Browser" above for 6852f5f0. **Amendment 2's bug (C1) was found by a separate review, not by this run. This run couldn't find it** (see below).

**The checker** is `tests/perf/browser339.mjs`, with `serve339.php` and `Seed339Test.php`. The last one only fills the throwaway database. phpunit.xml doesn't include it, and it refuses any other database.
- It uses real clicks and typing, and the real login page with made-up accounts, only on 127.0.0.1. Before each click, it checks that nothing covers the point.
- A tick counts only when Save's own answer, the saved row and the boxes after a reload agree. If not, the run stops.
- It reads the body of every answer that Chrome gets. An answer it can't read fails the check.
- Its own clicking and reading code was first tested on made-up pages (`--selftest`: 10 checks before the first run, 16 before the retry). The server was tested with plain HTTP requests. They showed that signing in needed an `everyday_tasks` table in the throwaway database.

| Run | Result |
|---|---|
| 1 | 16 passed, 5 failed, then it stopped (exit 2). **The checker was wrong, not the product.** It counted Alpine's `<template>` as a cell, so it read the Action cell beside Claude Action. The screenshot showed the right text in the right column. Then it waited for a request that never ended. The cause isn't proven; it may be the layout's own chat check during a page change. The checker now reads only real cells, drops the requests of an old page, and names any request that never ends (which fails the check of that role page) |
| 2 (retry) | **220 passed, 0 failed, 0 not run (exit 0)**, with the product code of 6852f5f0 |

**What passed in the retry, at 1600 × 900 and 390 × 844:**
- **Settings:** Marketing only, OIC only, both, then neither, each saved and reloaded. The other three columns stay locked. The Breakdown settings checkbox stays locked and unticked. Old lists start unticked. Save as default and Reset bring back a tick that was saved in the default, and a default without one unticks both.
- **Each role after each save:** a ticked role sees one header and only the action text. HTML, emoji, Filipino text and the long note are exact, and no script runs. A row without an action shows `—`. There's no reason, source, time, CEO note, edit control or edit window, on the page or in any captured answer. An unticked role gets none of the text or the header.
- **Ticked Marketing, with both ticked:** hover, more / less, sort, and the copied header of an expanded row.
- **`/item` as ticked Marketing:** no note text, and no `for=` in its request. All its answers were 200.
- **CEO:** all the notes and edit buttons. View as Marketing follows Marketing's tick, with a text-only cell. The CEO's own JSON still has the reason, as expected.
- **A tab that's open during an untick:** the old text stays on the screen until Refresh. Refresh brings no text. Then the header stays, with `—` in all four rows, until a full reload. After that, there's no column or text.

**What this run doesn't show:**
- **C1.** Both made-up roles always had other columns, so the page never sent a save without role lists.
- **The campaign panel.** Its own two requests answered 500 on SQLite at both sizes. So the check that the panel has nothing of Claude in it only looked at an error, and isn't proof.
- A real phone. 390 × 844 is a window size, without touch.
- The site's own versions of Alpine and Tailwind. The copies on this computer are 3.17.5 and 4.0.8, so the look is only close. One Font Awesome stylesheet was blocked.
- The staff home page. It answers 500 on this database, because it has no `roles` table, and the check doesn't use it.
- Requests at the same time.

This run's screenshots weren't committed. The ones of the new code replace them.

---

# Amendment 2: an untick is always saved

**Product code:** 217390e2. **Final code, tests and checker:** 2c2816bc, which only corrects labels in the browser check. Documents and screenshots come after it. Red tests: b1eaf3d2.

| Item | Change | Red (code before the fix) → green |
|---|---|---|
| **C1** | `_col_settings_alpine_helpers.blade.php`: for Page Summary only, the page also sends an empty field for each role. The server drops the empty value, but sees that the list was sent | `3_4` (6 runs) and `1_18` (4 runs): the old tick stayed in the saved row, and the field was missing → pass |
| **Old tabs** | `save()`: a Page Summary save that is a **form** without role lists drops the ticks and leaves the other columns | `1_21`: the ticks stayed → pass |
| **C2** | `tickedColumns()`: only a real list counts (`array_is_list()`) | a new case in `1_3`: a keyed list counted as a tick → pass |
| **C3** | `oneAtATime()`: Save, Save as default and Reset of a table first lock its live row, then read and write in the same transaction | `1_22` (4 runs): no lock → pass. The lock itself is proven on MySQL, below |
| **C4** | Tests only: every address in the "no text" lists must answer 200 | Ad-delivery now answers 200 with made-up columns and data. `/owner/private/data` is out of the proof |
| **C5** | Tests only: both C1 cases, from the page's own script to the real form save, `item-summary`, `/owner/private` and the settings page after a reload; and lists posted empty directly | Above. Posting empty lists (`1_19`, 5 runs) already worked; break M41 covers it |
| **C6** | This file only | See "Going back" below |

On the code before the fix, 16 runs failed (10 in the settings tests and 6 in the roles tests), each for the reason above. The other new tests already passed: `1_19` and `1_20`, and the 200 checks. Breaks M41, M42 and M54 cover them.

## Old tabs: the answer

**They can be told apart, so this isn't a known limit for ticks.** The settings page sends its save as a form. All four senders of an order-only save (`/owner/private`, two on `/item`, and the Daily Summary page) send JSON. In the Git history I searched, none was ever a form. The old view `owner/column_settings.blade.php` has its own save script, but no app code opens it.

So if a Page Summary save is a **form** without role lists, no role had a box ticked on that page. The server removes only the ticks, and the other columns stay as before.
- **JSON saves without lists** (order-only or hidden-only) keep the ticks. This also includes any other JSON sender: if one sent a full save without lists, it would look the same. I found none.
- **Still reload the settings tab after the release.** In an old tab, **Reset to defaults** and Save removes the ticks but keeps the roles' other columns, as before. An old tab that still has a tick on screen can also save that tick again, as with any column.

## C3: the lock

`tests/perf/lock339.php` runs the real controller in separate processes, on separate connections, on a throwaway MySQL 8.0.42 at `REPEATABLE-READ` (127.0.0.1, port 3340, made-up data). It holds the first step just before it writes, starts the others, then lets it continue. "Old" is the controller of 6852f5f0.

| Case | Old | New |
|---|---|---|
| 1. A dragged column overlaps an untick | **The live row is ticked again** | The untick waits; not ticked |
| 2. An untick overlaps a dragged column | Not ticked | The dragged column waits; not ticked |
| 3. Reset overlaps an untick, then Save as default | **The live row is ticked again** | Both wait; neither row is ticked |
| 4. Save as default overlaps an untick, then Save as default | **The default is ticked again** | Both wait; neither row is ticked |
| 5. Another table or another setting, while a save is held | Runs at once | Runs at once |
| 6. Two first saves (no live row) | One is saved; the other gets error 1062 | The same |
| 7. Two first saves of the default (with a live row) | One is saved; the other gets error 1062 | The second waits; both are saved |
| 8. The first saves of two different tables | Both are saved | Both are saved, with no wait |
| 9. A first save, and another setting's first value | Both are saved | Both are saved, with no wait |

- **So Save as default and Reset could bring back a tick too** (cases 3 and 4). They now take the same lock.
- **My first version wasn't safe.** It also locked missing rows, which locks the gap around them. In case 8, one of the two tables' first saves then failed with a deadlock (1213), and in case 9 the other setting had to wait. The final version locks only a live row that already exists.
- **Without a live row,** nothing is locked and there's no transaction, as before. Two first saves at the same time: one is saved, and the other gets error 1062 and saves nothing. In this case an overlap isn't protected. This also applies if the row is added just after the check.
- The check that the row exists comes before the transaction. At `REPEATABLE-READ`, an ordinary read inside it, before the lock, would fix what the later reads see.
- The lock only makes saves of the same table wait. If one waits longer than MySQL's lock timeout, it fails with an error and saves nothing (not tested).
- **Last save wins** for saves that don't overlap, as before. A settings tab that still shows a tick can save it again.

## Page differences

I saved 168 answers before and after the fix: 14 addresses, for the CEO, Marketing, OIC and another role, with nothing saved, with old lists, and with a tick. **156 are identical.** The other 12 are the CEO's four settings pages (Page Summary, Breakdown, Campaigns and Daily Summary), in the three states. **Each one has exactly one added line and no other change:**

``if (this.table === 'owner_private') fd.append(`visible_by_role[${role}][]`, '');``

On the other three pages, the line is there but does nothing. `1_20` shows that they send and save the same as before.

**Every difference on the Page Summary settings page from before this spec:** the label in `COL_CATALOG` (1 time) and in the formatting editor (2 times), under R10; and `COL_CEO_ONLY` without `claude_action` (1 time) and the line above (1 time), under R1. In the pin test's own render, the new hash is `925f706201251a90f0dd8d550c1baed6bcf6544f`. Without the line, it's `cc36a533…` again. Without the other four as well, it's `ce3572c2…`. **Only that hash and its note changed.** `/owner/private` still gives `0e827bb9…` and still fails, as on the base. Work out Incepxion's hash there.

## C4: the two addresses

- **Ad-delivery** answered 500 only because the test database didn't have `botcake_ad_id` and some advertising columns. With them, it answers 200, and has no note text.
- **`/owner/private/data`** still can't run on SQLite: it uses `::int` unless the database is MySQL. Only product code could change that. **So it's out of the proof, and was only read:** it doesn't read any notes, and its cache is separate for each role. The table of answers above no longer counts 2_2 and 2_3 as proof for it.

## Tests

On 2c2816bc, one file at a time: **68 files, 866 tests.** The same 2 fail as on the base: `SharedPagesBasePinTest` (`/owner/private` only, with the base's result) and `ItemTableFitScriptTest`. `ClaudeActionRolesSettingsTest` has 49 tests (1,265 assertions) and `ClaudeActionRolesTest` has 69 (2,964 assertions). The existing Claude Action files pass. `ClaudeActionColumnSettingsTest` wasn't changed again.

## One-line breaks

Each break was made alone in the product code, both 339 test files were run, and the file was put back. Afterwards, the product files were the same as the commit. **All 54 are caught:** the 39 from before, run again, and 15 new ones (M40 to M54). M41 is "ignore `visible_by_role` when all its lists are empty". For M47 to M53, the tests only check the order of the queries. The MySQL proof checks the lock itself, but these breaks weren't run on MySQL.

**M5 was run twice.** In the batch, it was caught by 10 runs, all in the settings file: the failures of the roles file weren't recorded. The batch doesn't record how each file ends, so the cause isn't known. When it was run again, both files finished, and 37 runs failed. The table has the second run. A "caught" always names a test that failed, but **the number of failed runs of other breaks could be too low.**

| # | Break | Caught by (S_339) | Failed runs |
|---|---|---|---|
| M1 | check: unknown roles pass | 1.8 | 1 |
| M2 | check: a failed read shows | 1.16, 3.3 | 2 |
| M3 | check: a plain old id counts as a tick | 1.3, 1.4, 1.17, 2.2 | 13 |
| M4 | check: loose comparison | 1.3 | 1 |
| M5 | check: any role's tick counts | 1.1, 1.2, 1.3, 1.8, 1.11, 1.12, 1.13, 1.17, 1.18, 2.2, 2.5, 2.6, 2.7, 3.1, 3.4, 4.3 (run again) | 37 |
| M6 | save: the tick is stored for every table | 1.7 | 1 |
| M7 | save: the other CEO columns are stored | 1.9 | 1 |
| M8 | save: not mapped on a partial save | 1.11, 1.21 | 2 |
| M9 | save: posted tick values are kept | 1.6, 1.7, 1.9 | 5 |
| M10 | save: anyone may save | 1.10 | 1 |
| M11 | reset: anyone may reset | 1.10 | 1 |
| M12 | loadConfig() opens a granted claude_action | 2.4 | 2 |
| M13 | matrix: old plain ids show as ticked | 1.2, 1.4, 1.7, 1.17 | 4 |
| M14 | matrix: a tick shows on every table | 1.7 | 3 |
| M15 | placement: claude_action goes last | 1.15 | 1 |
| M16 | locks: Breakdown is unlocked too | 1.2, 1.17 | 2 |
| M17 | JSON: the tick is not checked | 2.1, 2.2, 2.6, 3.1, 3.2, 3.3, 3.4 | 29 |
| M18 | JSON: the flag is not checked (/item) | 2.3, 2.4 | 4 |
| M19 | JSON: the whole note goes out | 2.1, 3.1, 3.2 | 9 |
| M20 | JSON: the check is cached | 2.1, 2.6, 3.1, 3.2, 3.3, 3.4 | 20 |
| M21 | JSON: the notes are cached for everyone | 3.1, 3.2 | 7 |
| M22 | JSON: the CEO notes go to every role | 2.1, 2.2, 2.3, 2.6, 3.1, 3.2, 3.3, 3.4 | 38 |
| M23 | page: the column is always open | 2.5, 2.6, 2.7, 3.2, 3.3, 3.4, 4.3 | 16 |
| M24 | page: the preview follows the CEO, not Marketing | 4.3 | 1 |
| M25 | page: the hidden list is emptied | 2.5, 4.3 | 3 |
| M26 | column list: every CEO column opens | 2.5, 4.5 | 3 |
| M27 | view: the CEO cells go to every role | 2.5, 2.6, 3.2, 3.3, 3.4 | 14 |
| M28 | view: the preview keeps the edit cell | 4.3 | 1 |
| M29 | view: source and time stay in the hover | 2.5, 4.3 | 3 |
| M30 | view: HTML in the text cell | 2.5 | 2 |
| M31 | view: every page sends the request flag | 2.5, 2.7 | 3 |
| M32 | breakdown JSON: open to ticked roles | 2.3, 2.4 | 4 |
| M33 | breakdown page: follows the tick | 2.4 | 2 |
| M34 | edit route: not only the CEO | 4.1 | 2 |
| M35 | save as default: anyone may | 1.10 | 1 |
| M36 | view: the preview guard never hides claude_action | 4.3 | 1 |
| M37 | page: the CEO also gets the text-only cell | 2.7, 4.2 | 2 |
| M38 | access: every signed-in role may open /owner/private | 4.4 | 1 |
| M39 | snapshots: not only the CEO | 4.1 | 2 |
| M40 | C1: the page sends no empty field | 1.18, 3.4 | 6 |
| M41 | C5: lists that are all empty are ignored | 1.19, 3.4 | 7 |
| M42 | C1: every settings page sends the empty field | 1.20 | 2 |
| M43 | old tab: its form keeps the ticks | 1.21 | 1 |
| M44 | old tab: an order-only save also drops the ticks | 1.11, 1.21 | 2 |
| M45 | old tab: its form also clears the other columns | 1.21 | 1 |
| M46 | C2: a keyed list counts | 1.3 | 1 |
| M47 | C3: no lock | 1.22 | 4 |
| M48 | C3: no transaction | 1.22 | 4 |
| M49 | C3: an ordinary read comes before the lock | 1.22 | 4 |
| M50 | C3: a missing row is locked too | 1.22 | 4 |
| M51 | C3: Save does not wait | 1.22 | 4 |
| M52 | C3: Save as default does not wait | 1.22 | 4 |
| M53 | C3: Reset does not wait | 1.22 | 4 |
| M54 | C4: ad-delivery answers 500 | 2.2, 2.3 | 3 |

## Browser check of the fixed code (2c2816bc)

One run: **322 passed, 8 failed, 0 not run (exit 1).** The checker didn't fail, so the retry wasn't used. It repeated every check of the earlier run, at 1600 × 900 and 390 × 844, with the same results. It also added C1 and the other settings pages.

| C1 setup (each at both sizes) | Before | After the untick or Reset to defaults, and Save |
|---|---|---|
| Case 1: Marketing has only Claude Action | Marketing sees the note | Save's answer, the saved row and the boxes after a reload are empty. Marketing and OIC get no text, header or column, in any answer or on the page |
| Case 1: OIC has only Claude Action | OIC sees the note | The same |
| Case 2: Marketing has only Claude Action | Marketing sees the note | The same |
| Case 2: both have it, with other columns | Both see the note | The same |

Each account was signed in once on the real login page. After each save, it opened a new tab in that session.

**Saving the other settings pages:** Breakdown passed (a box off, then on again). **The 8 failures, 4 at each size, are two old problems, not the checker:**
1. **Campaigns:** a box ticked saved correctly. Unticking it left **both** roles with no column, so the page sent no list and the server kept the old one. It's the same bug as C1, on another table. From reading the code, Breakdown has it too.
2. **Daily Summary:** hiding a column saved correctly. Showing the **last** hidden column sent no `hidden` list, so it stayed hidden. From reading the code, every section has this for the CEO's own list, including Page Summary.

Each one fails two checks: the box after a reload, and that the saved row changed. Both come from code that's older than this spec (1c935051), and they don't show Claude Action to anyone. **They weren't fixed,** because amendment 2 says the other tables' saved data must stay exactly as before. They need their own decision.

**Not proven by this run:** the campaign panel in an expanded row (its own requests answered 500 on SQLite); a real phone (390 × 844 is a window size, without touch); the site's own versions of Alpine and Tailwind (the copies on this computer are 3.17.5 and 4.0.8, and Font Awesome was blocked); and requests at the same time.

**Screenshots** (each looked at; made-up data only):
- `339-settings-marketing-ticked-desktop.png` and `-phone.png`: Claude Action ticked for Marketing and not for OIC (MOIC), with the three columns below it locked. At phone size, the rows are cramped and the boxes don't line up. Some CEO boxes are off there because the C1 check pressed Reset to defaults before the phone checks.
- `339-marketing-ticked-desktop.png` and `-phone.png`: Marketing's page with one Claude Action column. The HTML shows as text, the long note has "more", and the rows without an action show —. At phone size, the whole table fits, but the text is very small.
- `339-oic-ticked-desktop.png` and `-phone.png`: the same for OIC. At desktop size, the Logs and Primary Items buttons show that it's OIC.
- `339-ceo-desktop.png` and `-phone.png`: the CEO's page, with the action, reason, CEO notes and edit buttons. At phone size, it's **too small to read**, so it only shows the layout.
- `339-1-oic-unticked-desktop.png` and `339-2-oic-unticked-phone.png`: kept from the first report. The page for a role that isn't ticked hasn't changed since then.

## Going back and releasing again (this replaces the steps above)

**The old code can keep a tick, and can also put it back:**
- It never shows the column to other roles.
- **Any save of the Page Summary columns** in the old code, also by dragging a column, removes the tick from the **live** row. It doesn't change the default.
- **Save as default** in the old code copies the live row as it is, also with a tick.
- **Reset** in the old code copies the default into the **live** row, also with a tick. The old code still hides it. **When the new code is released again, that role sees the text at once.**

**Before each release of the new code after going back, check both rows first.** These steps weren't run on a live site. They change a live database, so they need the owner's approval and the deploy process:

1. Look at **both** rows, and keep the result as a backup:
   ```sql
   SELECT `key`, value, updated_at FROM app_settings
   WHERE `key` IN ('owner_private_cols', 'owner_private_cols_default');
   ```
2. If neither value has `"claude_action:ticked"`, there's nothing to remove. If one does, ask the owner whether to keep that tick. **If not, remove it from each row that has it,** so that nobody's Reset can bring it back. Run this once for each key, with its name in place of `KEY`. Each run must change exactly 1 row:
   ```sql
   UPDATE app_settings
   SET value = REPLACE(REPLACE(value, ',"claude_action:ticked"', ''), '"claude_action:ticked"', '')
   WHERE `key` = 'KEY' AND value LIKE '%"claude_action:ticked"%';
   ```
   A tick that the new code saves is always last in its list, so the first `REPLACE` also removes the comma before it. If it isn't last, the JSON can break, and step 3 finds that.
3. For each changed row, ``SELECT JSON_VALID(value) FROM app_settings WHERE `key` = 'KEY';`` must give 1. Run step 1 again: no row may have the tick. If either check fails, put back the value from step 1.
4. Release, and check that Marketing and OIC accounts have no Claude Action column, unless the owner kept a tick.

Nobody may save these settings between step 1 and step 4. If someone does, start again at step 1. For the first report, this SQL was tried on made-up rows in an in-memory SQLite database (not on MySQL), where the JSON stayed valid.

**Without SQL** (only in the new code with this fix, so anyone with a tick sees the text until step 2 is done):
1. Reload the settings page. Don't use a tab that was opened before this release.
2. Untick Claude Action for both roles, press the **Save** button below the column list, and reload. Check that both boxes are off. Before this fix (C1), this untick could be ignored when no other column was left.
3. Press **Save Current as Default**, so a later Reset can't bring the tick back. This replaces the **whole** saved default, including the formatting rules. Don't press Reset before this.

## 334 and Incepxion

- **334** (not changed or run): everything in "Must check before releasing 334" still applies. It must also keep `oneAtATime()` and the new script line if it changes these files. I didn't run a new trial merge.
- **Incepxion** (not built there): the product files matched Likha's base in the first report, and this fix changes one more file that matched, `_col_settings_alpine_helpers.blade.php`. I didn't run a new trial merge. Its pin test hash must be worked out there.

## Not verified

- Requests of different roles at the same time; a lock timeout; the lock breaks on MySQL; and a first save that overlaps an untick when there's no live row.
- The SQL above on MySQL, and live data, including whether a live row already has the tick value.
- `/owner/private/data` and the campaign panel (see above); a real phone; and the site's own versions of Alpine, Tailwind and Font Awesome.
- The full test suite, as the spec says, and Incepxion and 334 builds.

This says what was tested. It doesn't say that no leak is possible.

## Denials, mistakes and clean-up (since the first report)

- **Denials:** none. One command was too long for the Windows shell and didn't run. I wrote its files one by one instead.
- **Mistakes:** (1) In the first browser run after the first report, my checker read the wrong cell and then waited for a request that never ended. (2) My first lock could make other tables' first saves fail. I found this on MySQL and changed it before the first commit of the fix. (3) I tried to delete the MySQL data while the server was still stopping, so some files stayed. It worked on the second try, after it had stopped. (4) My new browser checks had a wrong label and searched too much of the saved row. I fixed both before the run. (5) I committed the checker with those two mistakes (217390e2) and corrected it in 2c2816bc. (6) My check of the other settings pages used the last box, which is how it found the two old problems. So it didn't check removing one of several columns on Campaigns and Daily Summary in the browser.
- **Clean-up:** the throwaway MySQL server is stopped and its data deleted. Ports 8339, 9339 and 3340 are free. The `w339` folder is deleted at the end, and no temporary test was committed. The committed helper files are `browser339.mjs`, `serve339.php`, `Seed339Test.php` and `lock339.php` in `tests/perf`. Other worktrees were only read (334, and the copies of Alpine and Tailwind). Nothing was pushed.

---

# Incepxion build

**Base:** 2e4aa2e7 (live Incepxion e8d6ab00, plus 338 release 1 and 340). 77fa5e89 was cherry-picked onto it as 0c8276dc. Nothing was pushed, released or run on a server.

**What differed:**
- The six product files are byte for byte the same as in Likha's e6a12a31 (Git blob ids), before and after the change. No other product file changed.
- The only conflict was `SharedPagesBasePinTest`. 0c8276dc keeps Incepxion's version of it unchanged. Its new hash and note are in the next commit.
- `qa/stories.md` merged by itself. A count of every line shows all the lines from both sides, with none lost or added twice. Nothing was fixed by hand.

**The settings page hash.** The page was saved before and after 339 with the pin test's own `setUp()` and `normalise()`. The page before gives Incepxion's old hash, `f64d3fe3db1b33356af67e7b2bda5a2f1d384aa7`. There are exactly five differences, all on Likha's list. Undone one after another:

| Undone | Hash after it |
|---|---|
| Nothing (the new page) | `6dc7928f5d27adcca122494ebcf8c703952339b0` |
| The added script line (R1, amendment 2) | `03f0ad75a304c52c596ff5ab5fc0d5e008760dae` |
| `COL_CEO_ONLY` without `claude_action` (R1) | `a94a348a80662e442e7b656d02e2697855d16252` |
| The label in `COL_CATALOG` (R10) | `30da5f5677832ae83ceb7fcd6cd73de26822542e` |
| The first label in the formatting editor (R10) | `6be5af8c2a988dd0d1ef77d3b554d4b116e75832` |
| The second label in the formatting editor (R10) | `f64d3fe3db1b33356af67e7b2bda5a2f1d384aa7` |

The result is also byte for byte the page before 339. Only this hash and its note changed. `/owner/private` is byte for byte the same before and after. It still gives `0e827bb9…` and still fails, as on the base.

**Tests, one file at a time:** 68 files, 866 tests. 2 fail, both with the same result on a copy of the base: `SharedPagesBasePinTest` (`/owner/private` only) and one test in `ItemTableFitScriptTest` (size 0, not 45). 1 is skipped, in `ReturnedQueryPerfTest`. The full suite isn't part of this.

**Browser check, one run: 322 passed, 8 failed, 0 not run (exit 1).** The checker's self-test passed first (16 of 16). The run used copies of `browser339.mjs` and `serve339.php` in which only paths changed: where the code and the server file are, and where Laravel's storage and caches go. The 8 failed checks, 4 at each size, are the ones described for Likha above. Likha's own list of names wasn't kept, so they were compared with that description:
- `campaigns settings`: "a box unticked: …" and "the saved row changed with the box, …"
- `daily_summary settings`: "a box ticked: …" and "the saved row changed with the box, …"

Six of the eight screenshots are byte for byte the same as the ones here. The two CEO screenshots show the same things, but some numbers differ, such as Projected RTS. They depend on the time: in a test with the same made-up data, this build and the base give the numbers of Likha's desktop image at 15:30 and this run's at 17:30, on the same day. At phone size, the CEO image is too small to read. This run's screenshots weren't committed.

**Not verified here:** everything in "Not verified" above, except that this is the Incepxion build. The MySQL lock check (`lock339.php`) wasn't run. The campaign panel's own requests answered 500 on SQLite here too.
