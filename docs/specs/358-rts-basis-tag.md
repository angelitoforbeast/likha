# 358 — RTS% gets a basis tag: Updated (from data) or Placeholder (no data yet)

## Why
On `/owner/private`, the CEO and Marketing-OIC set an RTS% per page + item + price (`OwnerPrivateController::saveItemSetting`, scope `rts` or `all`; stored in `page_item_settings.rts_pct` with `comment`, logged in `page_item_settings_log` with `old_rts_pct`/`new_rts_pct`). Some of these numbers come from real data (J&T returns, the "Use Mira RTS" button); others are only a stand-in because a new item has no data yet. Today the screen can't tell them apart. The owner wants the person who sets the RTS to tag it, so everyone sees which numbers are real and which are placeholders.

## Stories and cases
**RB1 (P1).** As the CEO or Marketing-OIC setting an RTS%, I must pick a basis: **Updated** (based on data) or **Placeholder** (no data yet), and I still write the required comment.
- H: pick Updated + comment + RTS% → saved; the tag is stored with that setting.
- H: pick Placeholder + comment + RTS% → saved with Placeholder.
- N: no basis picked → not saved; a clear message beside the field, the same way a missing comment is handled today.
- N: no comment → still refused exactly as today (the comment stays required; the tag does not replace it).
- E: the "Use Mira RTS" button (`source=mira_rts`) pre-selects **Updated**; the person can still change it before saving.
- E: a remark-only save (RTS% blank, which today carries forward the previous effective RTS) carries forward the previous basis too.
- E: every place that saves RTS gets the same field: the RTS modal on `/owner/private` (`resources/views/owner/private.blade.php`, scope `rts`), the inline edit and the matrix modal (`private-breakdown-matrix.blade.php`, scope `all`). List every save path you find in the plan.

**RB2 (P1).** As anyone who can view `/owner/private`, I see the basis on each RTS% value: a small tag beside the number (e.g. "Updated" / "Placeholder"), visually distinct, with Placeholder clearly marked as not real data.
- E: settings saved before this change have no basis → show no tag (or a neutral "—"); never guess one.
- E: the default RTS when nothing is set (`$DEFAULT_RTS_PCT` = 30) is not a saved setting → no tag, unchanged from today.

**RB3 (P2).** The edit log (`/owner/private` edit logs, `resources/views/owner/edit_logs.blade.php`) shows the basis of each RTS change (old → new when it changed).

## Decisions already made (don't reopen)
| Decision | Reason |
|---|---|
| A person picks the tag; the system does not decide it | The owner: a person sets whether it's updated or only a value for now, because there's no data yet |
| The comment stays required, as a separate field | The owner: the comment is still needed |
| Two values only: Updated, Placeholder | That's what the owner described |

## Constraints
- **Lean schema:** no new table. A nullable column on `page_item_settings` (e.g. `rts_basis` varchar(16), values `updated`/`placeholder`) and the same on `page_item_settings_log` for old/new is the expected shape; propose the exact columns in the plan. Nullable so old rows stay valid.
- Nothing that computes with RTS% may change (projections, cost, profit). The tag is display and record only.
- Keep the write-access rule: only who can save RTS today (CEO + Marketing-OIC, `checkWriteAccess`) can set the tag. Marketing role still view-only.
- The cache-version bump that RTS saves already do must still happen.
- Laravel conventions of this repo; feature tests in `tests/Feature`.
- Known base test failures on be241b74: `ExampleTest`, `ItemTableFitScriptTest`, `SharedPagesBasePinTest`. Confirm them on base and add no new failures.

## Threat model and risk
- Untrusted: the request fields (validate `rts_basis` as `in:updated,placeholder`).
- Trusted: logged-in CEO / Marketing-OIC.
- Risk tier: low-medium (owner-facing data entry; no money computation changes).

## Allowed commands
- `composer install`
- `php artisan test` (with filters)
- `vendor/bin/phpunit`
- `php artisan route:list`
- `git add`, `git commit`, `git push -u origin feat/358-rts-basis-tag`

## Done when
1. Feature tests for RB1 (every case, every save path) and RB2/RB3 pass. The full suite adds no new failures compared with base be241b74.
2. Migrations are additive, nullable, with working `down()`.
3. Screenshots or rendered-HTML evidence in the result of: the RTS modal with the basis field, a row showing an Updated tag, a row showing a Placeholder tag, an old row with no tag, and the edit log entry.
4. Branch pushed; no PR needed unless the reviewer asks.

## Out of scope
Any automatic tagging, changing how RTS% is used in calculations, other columns (cogs, promo).

## Budget
Medium job. At most 2 attempts at the same failing step; then stop and report what you tried and what you need.
