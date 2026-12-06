# Result: spec 358, RTS% gets a basis tag

**Status: built, tested, pushed. Waiting for review.**
**Branch:** `feat/358-rts-basis-tag`, from `be241b74`.

## Plan

### What I found (read on be241b74)

**Every save path for RTS%.** There is one server endpoint, `POST /owner/private/item-setting` → `OwnerPrivateController::saveItemSetting`, plus the delete endpoint. No other code writes `page_item_settings.rts_pct` (the only other writer, `DailyPrimaryItemService`, backfills `mode_cod_int` only).

| # | Where | Scope sent | Today |
|---|---|---|---|
| S1 | `/owner/private` RTS section of the edit modal, `private.blade.php` `submitScoped('rts')` | `rts` | live |
| S2 | Breakdown matrix modal, `private-breakdown-matrix.blade.php` `submitScoped('rts')` | `rts` (not `all` as the spec says) | live |
| S3 | Per-page breakdown, `private-breakdown.blade.php` `saveEdit()` (click the RTS value in a day row) | `rts`, comment fixed to "edited from breakdown" | live; the spec doesn't name it |
| S4 | `/owner/private` old inline edit, `private.blade.php` `save()` | `all` (default) | **dead**: `startEdit()` is never called from the markup, and it sends no `mode_cod_int`, so the server would refuse it with 422 anyway |
| S5 | "Use Mira RTS" button (`source=mira_rts`) | `rts` | **the button is gone**: removed in `fd8c8a5d` (Oct 23). The server still accepts `source=mira_rts` |
| S6 | Promo-only save (`scope=promo`) | `promo` | writes the row with the carried-forward RTS, so it must carry the basis too |
| S7 | `apply_through` cascade inside S1–S3 | `rts`/`all` | copies `rts_pct` to later same-price rows, so it must copy the basis too |
| S8 | `deleteItemSetting` `field=rts` | – | sets `rts_pct` NULL (or deletes the row); must clear the basis too and log the old one |

**Where RTS% is shown on `/owner/private`.** (a) the Set RTS% cell of the main table (`private.blade.php`, `col.id==='rts_set'`, data from `itemSummary`); (b) the breakdown matrix cells (`renderBreakdownMatrix`); (c) the per-page breakdown day rows (`pageRangeBreakdown` → `private-breakdown.blade.php`); (d) the edit log (`edit_logs.blade.php`).

### Schema (one migration, additive, nullable)

`2026_12_06_358000_add_rts_basis_to_page_item_settings.php`:
- `page_item_settings.rts_basis` `varchar(16) NULL`, after `rts_pct`.
- `page_item_settings_log.old_rts_basis` and `new_rts_basis`, `varchar(16) NULL`, after `new_rts_pct`.
- Each add guarded by `hasColumn`; `down()` drops the three columns. Values: `updated`, `placeholder`; NULL = saved before 358 (no tag).
- `PageItemSetting::$fillable` gets `rts_basis`.

### Server (`saveItemSetting`, `deleteItemSetting`)

- Validation for `all`/`rts`: `rts_basis` → `nullable|in:updated,placeholder`. Then: when an RTS% above 0 is typed and no basis was sent → 422 with `errors.rts_basis` = "Pick a basis: Updated or Placeholder." (the same shape as a missing comment). The comment rule is untouched.
- RTS% = 0 (the explicit clear that deletes the row) does not need a basis: nothing is kept to tag.
- Remark-only (RTS% blank): basis optional. Not sent → the basis of the row the RTS is carried from (same alias-aware, same-price lookup that picks `$carryRts`, so the number and its tag always come from one row). Sent → that value (lets someone re-tag an old value without retyping it). See Q2.
- `source=mira_rts` with no basis → `updated`; an explicit basis wins. See Q1.
- Promo-only save (S6): the basis is carried with the RTS, from the same row.
- `apply_through` cascade (S7): `rts_basis` cascades with `rts_pct`.
- Delete RTS (S8): `rts_basis` → NULL with `rts_pct`; the log row gets `old_rts_basis`.
- Log: `old_rts_basis` from the exact-date row read before the write, `new_rts_basis` = what was saved.
- `checkWriteAccess()` and `bumpCacheVersion()` stay where they are; nothing new before or after them.
- Nothing that computes with RTS% changes: the basis is read next to `rts_pct` and passed through to the payload, never into a formula.

### Read side

- `itemSummary`, `renderBreakdownMatrix`, `pageRangeBreakdown`: add `rts_basis` to the selected columns and return it from the same row the RTS value is resolved from (so a back-filled value shows its source row's tag). Payload key `rts_basis`: `'updated' | 'placeholder' | null`. When no setting exists (default 30%), it is null.
- `editLogs`: select the two new columns; the "RTS changed" filter also matches a change of basis with the same number.

### UI

- **Picker** (S1, S2, S3): two radio buttons "Updated (from data)" / "Placeholder (no data yet)" beside the RTS% field, nothing pre-picked when opening (a person picks; the modal does not guess). Client check mirrors the comment check: RTS% above 0 typed and no basis → the same red message line under the RTS section, no request sent. With RTS% blank the picker shows "keeps: Updated/Placeholder/none" under it and stays optional. S3 gets a small `<select>` in its edit box with the same rule.
- **Tag** (RB2): a small pill after the number. Updated = green text on light green. Placeholder = amber, dashed border, italic, title "Placeholder: no data yet, not real data". NULL → no tag. Main table and per-page breakdown use the full words; matrix cells are narrow, so there I'd use "Upd" / "Plc" with the full word on hover (Q3).
- **Edit log** (RB3): under the RTS old → new value, "Updated → Placeholder" when it changed, the one tag when it stayed, nothing when both are NULL.
- S4 (dead inline edit) and S5 (no button): see Q4 and Q1.

### Tests (`tests/Feature/OwnerPrivate/RtsBasisTagTest.php`, sqlite like the rest)

- RB1: Updated and Placeholder saved and logged via `scope=rts` and `scope=all`; no basis → 422 `errors.rts_basis`, no row, no log; bad value (`foo`) → 422; no comment → 422 `errors.comment` as today; `mira_rts` default and override; remark-only carries the basis (from the exact row and from an earlier row) and honours a sent one; promo-only carries it; `apply_through` cascades it; RTS 0 clears without a basis; delete RTS nulls it and logs the old one; Marketing role 403; cache version bumped.
- No-compute-change: the same seed with Updated vs Placeholder gives identical `itemSummary` numbers (every key except `rts_basis`).
- RB2: payload `rts_basis` for Updated, Placeholder, a pre-358 row (NULL) and a default-30 row (NULL) in `itemSummary`, the matrix HTML and `pageRangeBreakdown`; the blade markup has the picker and sends `rts_basis` in S1, S2, S3.
- RB3: edit-log HTML shows "Updated → Placeholder" and a single tag.
- Full suite before (on be241b74) and after; compare the failure lists.

### Questions (please rule before I start)

- **Q1. "Use Mira RTS" no longer exists in the UI** (removed in `fd8c8a5d`). My plan: server-only rule, `source=mira_rts` without a basis saves `updated`, an explicit basis wins; tested through the endpoint. No button is brought back. OK?
- **Q2. Remark-only save:** basis optional; absent → carried from the same row as the RTS; sent → used. The alternative is "always carried, a sent basis is ignored". I recommend mine (it is the only way to tag an existing pre-358 value without retyping it). OK?
- **Q3. Matrix cells:** short "Upd"/"Plc" pills with the full word on hover, because the cells are narrow. Or full words everywhere?
- **Q4. Old inline edit (S4)** is unreachable and already fails server-side. I'd leave it untouched (the server rule covers `scope=all` anyway) and not revive or delete it. OK?
- **Q5. Spec 326 golden payloads** (`tests/Feature/OwnerPrivate/fixtures/326/*.json`) are compared key by key, so a new `rts_basis` key in the row payload breaks `SummaryDaysTest`. I'd drop `rts_basis` in `SummaryDaysTestCase::normal()` (one line, with the reason) rather than rewrite nine golden files. OK?
- **Q6. Screenshot evidence (done-when 3):** the main table and matrix render with Alpine in the browser, so server HTML only shows templates. The allowed commands don't include `php artisan serve` / `migrate`. May I run the app locally (`php artisan serve` on a throwaway sqlite DB seeded by a test-style seeder, no `.env` read, nothing live) and take screenshots in the in-app browser? If not, I'll give rendered-HTML evidence for the edit log and matrix (server-rendered) and blade-markup + payload evidence for the main table.

## What shipped

- **Migration** `database/migrations/2026_12_06_358000_add_rts_basis_to_page_item_settings.php`: `page_item_settings.rts_basis`, `page_item_settings_log.old_rts_basis`, `new_rts_basis`, all `varchar(16) NULL`, each add guarded by `hasColumn`; `down()` drops the three.
- **Save** (`OwnerPrivateController::saveItemSetting`, scopes `all` and `rts`): `rts_basis` is `in:updated,placeholder`, required when RTS% above 0 is typed (422 `errors.rts_basis` = "Pick a basis: Updated or Placeholder."), except for `source=mira_rts`, which saves `updated` unless a basis is sent. RTS% 0 needs none. A remark-only save takes a sent basis, or carries the basis from the row the RTS is carried from. Promo-only saves carry it the same way, and `apply_through` copies it with `rts_pct`. The comment rule, `checkWriteAccess()` and `bumpCacheVersion()` are unchanged.
- **Delete RTS** (`deleteItemSetting`): clears `rts_basis` with `rts_pct` and logs `old_rts_basis`.
- **Log**: `old_rts_basis` / `new_rts_basis` on every RTS write (`ItemSettingsLog::OPTIONAL`); the edit log's "changed only" filter also counts a change of basis with the same number.
- **Read side**: `itemSummary`, `renderBreakdownMatrix` and `pageRangeBreakdown` return `rts_basis` from the same row the RTS value comes from, so a back-filled day shows its source row's tag. No formula reads it.
- **UI**:
  - Main table Set RTS% cell: an "Updated" or "Placeholder" pill after the number, and a line in the tooltip.
  - Breakdown matrix: "Upd" / "Plc" pills with the full word on hover.
  - Per-page breakdown day rows: the full word, clipped with an ellipsis when the column is narrow; the full word shows on hover.
  - Edit log: old → new pills when the basis changed, one pill when it stayed.
  - The Placeholder pill is amber, dashed and italic, with the hover text "Placeholder: no data yet, not real data".
  - Pickers: the RTS modal and the matrix modal have two radio buttons; the per-page edit box has a `<select>`. Nothing is pre-picked. Typing RTS% above 0 with no basis shows the red message and sends nothing. With RTS% blank, the picker shows the current basis.
  - The dead inline edit is untouched.
- **Tests**:
  - New: `tests/Feature/OwnerPrivate/RtsBasisSaveTest.php` (24 tests) and `RtsBasisDisplayTest.php` (8 tests).
  - Changed: `ItemSettingsLogTest` and `SummaryDaysTestCase::saveRts()` now send `rts_basis`; `SummaryDaysTestCase::normal()` drops `rts_basis` (see Rulings, Q5).

## Evidence per done-when item

**1. Tests.** `RtsBasisSaveTest`: OK (24 tests, 111 assertions). `RtsBasisDisplayTest`: OK (8 tests, 62 assertions). Cases:
- RB1 happy:
  - Updated and Placeholder are saved and logged through `scope=rts` and `scope=all`.
  - A basis change is logged old → new.
- RB1 negative:
  - No basis returns 422 on `rts` and on `all`, with no row and no log written.
  - `foo` returns 422.
  - No comment returns 422 as before.
  - Marketing gets 404 (as today for every write), with nothing written.
  - Marketing - OIC is allowed.
- RB1 edge:
  - `mira_rts` defaults to `updated`, and an explicit basis wins.
  - A remark-only save carries the basis of the same-date row, or of the earlier row the RTS comes from.
  - A remark-only save uses a basis when one is sent.
  - A remark-only save over an untagged value stays untagged.
  - RTS 0 clears without a basis.
  - A promo-only save carries the basis.
  - `apply_through` copies the basis.
  - Delete clears the basis and logs the old one.
  - The cache version still bumps.
- RB1, every save path in the view source: the picker exists in S1, S2 and S3, nothing is pre-picked, the client check and message are there, and `fd.append('rts_basis', …)` is sent.
- RB2:
  - The `itemSummary` payload for Updated, Placeholder, a pre-358 row (null) and a default-30 row (null), for CEO and Marketing - OIC.
  - Every number is identical with the basis stripped.
  - Matrix pills: one Upd and one Plc.
  - The per-page breakdown includes a back-filled day.
- RB3:
  - The edit-log HTML shows Placeholder → Updated.
  - The changed-only filter catches a basis-only change.

Full suite, run per test folder (one run of the whole suite dies on memory in zipstream on this machine), JUnit parsed:

| Run | Tests | Failed |
|---|---|---|
| be241b74 (base) | 8476 | 3 |
| this branch | 8508 (+32, the new tests) | 3 |

The failure lists are identical (`diff` is empty), and they are the three known failures:
- `ExampleTest::test_the_application_returns_a_successful_response`
- `Item\ItemTableFitScriptTest::test_every_catalog_column_id_has_a_minimum_width_and_a_place_in_the_drop_order`
- `OwnerPrivate\SharedPagesBasePinTest::test_S_42_4_… with data set "/owner/private"`

No new failures.

**2. Migration.** `test_S_358_0_the_migration_adds_three_nullable_columns_and_down_removes_them` runs `up()`, checks the three columns exist and accept NULL, runs `down()`, and checks they are gone.

**3. Screenshots.** They were taken from `php artisan serve` on 127.0.0.1 with a throwaway sqlite DB seeded with fake pages. The server was stopped and the DB deleted afterwards.
- [358-rts-modal-basis-field.jpg](358-rts-modal-basis-field.jpg): the RTS modal with the Basis field, nothing picked.
- [358-rts-modal-no-basis-refused.jpg](358-rts-modal-no-basis-refused.jpg): RTS typed with no basis is refused on the client.
- [358-rts-modal-saved-updated.jpg](358-rts-modal-saved-updated.jpg): saved as Updated.
- [358-main-table-tags.jpg](358-main-table-tags.jpg): the main table, with Updated 32%, Placeholder 30%, the old row's 25% with no tag, and the default page.
- [358-matrix-pills.png](358-matrix-pills.png): matrix Upd / Plc pills, and the old row with no pill.
- [358-matrix-modal-saved-placeholder.jpg](358-matrix-modal-saved-placeholder.jpg): matrix modal saved as Placeholder.
- [358-page-breakdown-no-basis-refused.png](358-page-breakdown-no-basis-refused.png): the per-page breakdown edit box refuses a missing basis.
- [358-page-breakdown-narrow-tag.png](358-page-breakdown-narrow-tag.png): the per-page breakdown tag in its narrow column.
- [358-edit-log-basis.jpg](358-edit-log-basis.jpg): the edit log, showing Placeholder → Updated, a new Placeholder, and an old entry with no tag.

**4. Pushed.** Branch `feat/358-rts-basis-tag` pushed to origin. No PR.

## Story changes

- The matrix modal saves with `scope=rts`, not `all` as the spec says. Both scopes are covered.
- The per-page breakdown edit box (S3) is a live save path the spec does not name. It got the picker and the same rule.
- Marketing is refused with 404 (the existing `checkWriteAccess` answer), not 403.
- These existing tests now send `rts_basis => 'updated'`, because their RTS saves would otherwise be refused: `ItemSettingsLogTest` (one save) and `SummaryDaysTestCase::saveRts()`.

## Rulings

Given with the go:
- Q1: server-only. `source=mira_rts` without a basis saves `updated`; an explicit basis wins. No button brought back.
- Q2: remark-only: basis optional; carried from the same row as the RTS when absent, used when sent.
- Q3: matrix cells use short "Upd"/"Plc" pills with the full word on hover; full words elsewhere.
- Q4: the dead inline edit stays untouched.
- Q5: drop `rts_basis` in `SummaryDaysTestCase::normal()` with the reason; no golden rewrite.
- Q6: `php artisan serve` (127.0.0.1) and `php artisan migrate` only against a throwaway local sqlite DB seeded by a test-style seeder; no `.env` read, nothing live. Stop the server and delete the DB afterwards.
- Also: RTS% 0 (clear) needs no basis; the picker starts with nothing selected.

## Merge danger

- **Run the migration before or with the code.** The code checks `Schema::hasColumn` before it reads or writes the new columns, so it also runs without them; it just saves no basis.
- **New required field.** Any client that posts RTS% above 0 without `rts_basis` now gets 422. That includes scripts and old open tabs; a hard refresh fixes a tab. `source=mira_rts` is exempt.
- **Cache payload gains `rts_basis`.** Payloads cached before the deploy have no tag until the cache version bumps; any save bumps it.
- **`SharedPagesBasePinTest`** pins `/owner/private` byte for byte and already fails on be241b74. The view changes here change those bytes further; it still fails the same way, and the failure is not new. Whoever re-pins it next takes the 358 markup with it.
- **Narrow per-page breakdown column.** With every column shown, the tag is clipped with an ellipsis; the full word is on hover.
