# Result: spec 358, RTS% gets a basis tag

**Status: planning. No code yet.**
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

## Evidence per done-when item

## Story changes

## Rulings

## Merge danger
