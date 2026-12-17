# Spec 423 result: supply sheet look, sticky header, site read

Branch `feat/423-supply-sheet-look`, from origin/main `c37e8ce1`. Spec `docs/specs/423-supply-sheet-look.md`, plan
`docs/plans/423-supply-sheet-look.md`.

## What shipped

- **Rows per item line** (`/finance/supply` and the supplier page): Date | Item | Supplier | Qty | Boxes | Pcs/box |
  Price/pc | Total | Status | Payment. A payment is one row (−₱). An order with no lines is one "(no items)" row. A row
  click opens the order detail. The supplier name links to the supplier page. Chips, summary strip and filters work as
  before. Paging is still 50 records (orders and payments) a page, so an order's lines are never split.
- **Payment state per order** (`App\Services\SupplyFinance\PaymentStates`), worked out per supplier from all of the
  supplier's live rows (not the page, not the filters). Tagged money pays its order first, and the excess goes to the
  pool. Untagged money and credits pay the opening balance first, then delivered/counted orders oldest first
  (order_date, then id). Labels: Paid (green), Partial "₱x left" (amber), Unpaid (red), Not due yet (grey, an ordered
  order with no tagged money), "—" (a deleted order under Show deleted). The supplier page shows "Opening balance ₱x
  left" and/or "Credit ₱x" when they are not zero.
- **One service for page and read** (`SupplyLedger`): filters, the page of records, states, rows, `balanceMap()` (moved
  from the controller unchanged) and the summary strip. The controller and the site read both call it.
- **Sticky header** under the fixed top bar (`sticky top-16 z-20`, opaque). The list no longer has an overflow box.
  The table is full width on Transactions and the supplier page only (`data-wide-page` branch in the layout).
  Below `xl` the rows are stacked. The count and edit forms and the record anchors have `scroll-mt-32`, so they stop
  below the header.
- **Pcs/box**: one nullable unsigned int column `supply_item_settings.pcs_per_box` (migration
  `2026_12_17_423000_add_pcs_per_box_to_supply_item_settings.php`, plain `php artisan migrate`, guarded by
  hasTable/hasColumn). Encode and up set it per line in the order detail. `POST /finance/supply/items/pcs-per-box`
  takes `item_id` and `pcs_per_box`: 1..100000, whole number, blank clears it. It is matched by item key. Boxes =
  Qty ÷ Pcs/box, at most 2 decimals, blank when unset.
- **Delivered date**: Mark delivered has a date field (default today in Manila, `max` today). The server refuses a
  future day or a bad date with "The delivered date cannot be in the future." The value is stored in `delivered_at` and
  logged. Full and CEO can change it on the order edit form of a delivered or counted order; Encode posting it gets 403.
  The detail shows "Delivered <date>". "Last delivery" on the Suppliers tab already reads `MAX(delivered_at)`.
- **Row actions moved into the detail**: Mark delivered, Count, Restore. They keep their `data-action` markers.
- **Site read** `finance-supply` (`App\Services\SiteReads\Pages\FinanceSupplyRead`), registered in
  `config/site_page_reads.php`. A new optional interface, `PageReadAccess`, lets a read replace the role-menu check;
  this read uses SupplyAccess view instead. Reads without the interface are unchanged.
- **Screenshots** in `docs/specs/423-assets/`:
  - `transactions-1440.jpg`
  - `transactions-1440-scrolled-sticky-header.jpg`
  - `transactions-390.jpg`

  These were rendered from the real Blade views with invented rows by a PHPUnit render on sqlite, served as static
  HTML on 127.0.0.1 and opened in the app's browser pane. There is no local `.env` or app database. No live server or
  database was used. The 1440 images are the 1440×900 viewport scaled to the pane (800×500).

## Cases (66 tests, `tests/Feature/SupplyFinance/Slice423/`)

| Story | Cases | Test file | Pass |
|------|------|------|------|
| S-A1 rows | 10 | `RowsTest` (S_A1_1..10) | 10/10 |
| S-A2 sticky / width | 7 | `StickyHeaderTest` (S_A2_1..7) | 7/7 |
| S-A3 payment state | 15 | `PaymentStateTest` (S_A3_1..15) | 15/15 |
| S-A4 pcs/box | 6 | `PcsPerBoxTest` (S_A4_1,2,3,4,6), `CompanyTest::S_A4_5` | 6/6 |
| S-A5 unchanged parts | 10 | `UnchangedTest` (S_A5_1..6, 8..10), `CompanyTest::S_A5_7` | 10/10 |
| S-A6 access | 7 | `AccessTest` (S_A6_1..5), `CompanyTest::S_A6_6, S_A6_7` | 7/7 |
| S-A7 delivered date | 5 | `DeliveredDateTest` (S_A7_1..5) | 5/5 |
| S-A8 site read | 6 | `FinanceSupplyReadTest` (S_A8_1..6) | 6/6 |

Every test name starts with its case ID (for example `test_S_A3_6_the_opening_balance_is_paid_first_and_the_states_add_up_to_the_suppliers_balance`).

### Red lines watched (before the build, at `e2a09663` with base code)

The red run had 66 tests: 33 errors and 29 failures. Four were green already, because they cover behavior that must
stay the same: S_A5_3 summary strip, S_A5_5 filters in the URL, S_A5_7 other company's supplier 404, S_A6_4 no grant
404. Examples of the red lines:

- S-A1/S-A3/S-A5 (page cases): `ErrorException: Undefined array key "txRows"`
- S-A4.1: `RouteNotFoundException: Route [finance.supply.items.pcs] not defined.`
- S-A4.2/S-A6.5: `Expected response status code [403] but received 404.`
- S-A8.1..6: `Expected response status code [200] but received 404.` (no `finance-supply` key)
- S-A2.1: no `data-tx-head` element. S-A2.3: `'<div class="overflow-hidden rounded-xl border ..." data-tx-list>' does not match`
- S-A7.1: `Failed asserting that two strings are equal.` (delivered_at was now, not the given day). S-A7.3: `Session is missing expected key [errors].`

After the build there were 8 more reds, each fixed:

- Money came out as int when whole (`50` vs `50.0`); divided by `100.0`.
- Two test fixture slips:
  - the labels helper kept page order instead of order id order;
  - the read test picked the newer "ordered" line of the same item.
- Detail amounts showed `₱-500.00`; the list's formatter now signs negatives (`−₱500.00`) in the detail as well.
- An unencoded `/` and an array parameter in the 422 test were refused by the signed-query rules first (401). The
  date is now sent encoded. The array case asserts the 401 the signing layer gives every read.

## Other tests touched

These changed by design:

- `TransactionsListTest::test_amounts_carry_their_sign`: a line total has no "+" now. It still checks −₱ on payments
  and no sign on an ordered order.
- `EnglishTextTest::test_flash_messages_are_english`: the deliver flash is now "Marked as delivered on M j, Y."
- `tests/Feature/Company/scan-allow.php`: 7 reviewed "no read" reasons for the new methods. They are SupplyAccess
  checks, the SupplyLedger handle, and ItemBaseKey string helpers. The reads themselves go through BelongsToCompany
  models or `Company::table`.

Targeted runs, all green:

- `tests/Feature/SupplyFinance`: 270 tests
- `CompanyScanTest`
- `CompanyMove/CatalogTest`
- `Company/368b/E`
- `tests/Feature/SiteRead`: 323 tests, including `PageReadAccessTest`, which loops the config
- `tests/Feature/SiteReads`: 30 tests

## Full suite

`bash C:/tools/likha-prun.sh`, in a copy that loads this worktree's classes, both runs 2026-12-17.

Why the copy: `vendor` is a junction to likha-wt418. Composer's autoloader resolves `App\`, `Tests\` and the base path to that worktree. A scratch bootstrap (`APP_BASE_PATH` plus a prepended PSR-4 loader for this worktree) and a copy of the runner with `--bootstrap` fixed this. Neither `vendor` nor the runner was changed. Base is a clean export of `c37e8ce1` with the same junction and bootstrap.

| Run | Units | Nonzero exits | Tests | Failing tests |
|------|------|------|------|------|
| base `c37e8ce1` | 429 | 8 | 11347 | 11 |
| this branch | 429 | 7 | 11413 (+66) | 10 |

No new failures.

- One test failed only in the parallel run: `NightRun\AstraReplayCommandTest::test_S_31_3`. It compares the size of the shared `storage/logs/laravel.log`, which another parallel unit wrote at the same second. It passes alone (19/19).
- Two base failures passed on the branch. Both are timing or order tests, unrelated:
  - `SequencePoolThroughputTest` BP_2_H
  - `FreezeSentinelTest`
- The 9 failures common to both runs are unrelated to Supply Finance and fail on base too:
  - Chatblast ChatbotDataSpeed
  - Chatblast CopyValues ×2
  - ExampleTest
  - ItemTableFitScript
  - OwnerPrivate 395 ×4

The supplier column width was widened after this run. That is a CSS class change only. `tests/Feature/SupplyFinance` was re-run after it: 270/270.

## Rulings

1. Ruling: the paging unit stays the record (order or payment), 50 a page. Lines are expanded after paging — so an order's lines are never split and the page count is today's — cost if wrong: a page with big orders is long (up to 50 orders × their lines).
2. Ruling: the row actions (Mark delivered, Count, Restore) move into the order detail, with their `data-action` markers — one row per line has no single place for an order's buttons — cost if wrong: one more click to count or deliver.
3. Ruling: the variance shows per line ("received / ordered ±n" on each line) — the rows are lines — cost if wrong: none for the totals; the order-level sum is gone from the row.
4. Ruling: a line total carries no "+" sign; payments keep "−₱"; negative amounts (discount lines) show "−₱x" in rows and detail — "+" on every line was noise in a sheet — cost if wrong: one test changed (`test_amounts_carry_their_sign`).
5. Ruling: the proof paperclip / "No report" sits in the first line's Status cell — one indicator per order — cost if wrong: cosmetic.
6. Ruling: pcs/box is matched by `ItemBaseKey::key` against `supply_item_settings.item_name`, company rows, lowest id first. Saving updates every company row of that key. With no row, a row is inserted with the base name and the column defaults (lead 7, safety 3, the same defaults /jnt/supply and /item use when a row is missing) — it is the key /item and /jnt/supply already use — cost if wrong: an item that relied on "no row" gets a row with the same default numbers (no visible change).
7. Ruling: a pcs/box change is logged as `order_updated` on the order it was set from, field `item:<line name>:pcs_per_box`; blank clears it — the Supply Finance log is per order/payment and has no item entity — cost if wrong: the change shows in that order's history only.
8. Ruling: a past delivered day is stored at 12:00 Manila; today keeps the time now — a date-only input with no time — cost if wrong: "delivered" times of back-dated orders read 12:00 PM.
9. Ruling: Encode posting `delivered_on` to the order update gets 403 (the whole save is refused). Only a delivered or counted order takes a delivered date (else 422) — the spec gives the edit to Full and CEO — cost if wrong: an Encode user with a crafted form gets an error instead of a silent ignore.
10. Ruling: a tag to a deleted order, another supplier's order or another company's order counts as untagged money — money is never lost or shared across suppliers — cost if wrong: such a payment pays the opening/oldest orders instead.
11. Ruling: payment dates are not compared with order dates; an early payment still pays — the balance itself ignores dates — cost if wrong: a prepayment shows an old order as paid.
12. Ruling: a negative opening balance and negative delivered order totals are credits in the pool — so the states always add up to `balanceMap()` — cost if wrong: none on the balance; a credit order shows "Paid".
13. Ruling: invariant `opening_left + Σ left − credit − prepaid = balanceMap balance` (prepaid = tagged money on orders not delivered yet), checked in S-A3.6 — states must agree with balanceMap() — cost if wrong: n/a (tested).
14. Ruling: navPath handling — the new optional `PageReadAccess` interface replaces the role-menu check (`NavAccess::allows`) with SupplyAccess view for this read only; the site_user, status, rules and team checks are unchanged; reads without the interface behave as before — the page itself opens by grant, not by menu — cost if wrong: one guard branch to revert in `SitePageReadController::person`.
15. Ruling: the read caps rows at 2000, cut at whole records (`data.capped`, `meta.capped`), 6 s budget — a page is at most 50 records, so the cap only bites on very large orders — cost if wrong: a huge page is cut short and says so.
16. Ruling: the full-width layout applies only to `finance.supply.index` and `finance.supply.show` — other tabs (Stock-in, Settings, Suppliers) are out of scope — cost if wrong: those tabs keep max-w-7xl.
17. Ruling: the supplier page shows "Opening balance ₱x left" / "Credit ₱x" only when not zero — no noise for settled suppliers — cost if wrong: cosmetic.
18. Ruling: the read is view-only for everyone (no history, no Show deleted, even for Full) and never returns file URLs, only the names files were added under — spec: no URLs, no writes — cost if wrong: the bot can't show deleted rows.
19. Ruling: array query parameters are refused by the signed-query rules (401) before the read's 422 — the same for every page read — cost if wrong: none.
20. Ruling (process): the slices share the controller and the two partials, so they were committed as one test commit, one page commit and one read commit rather than one commit per slice — `git add -p` is interactive and not available — cost if wrong: a bisect lands on a larger commit.

## Read JSON shape (for bot spec 110)

`GET /api/gateway/site/reads/page/finance-supply?type=&supplier=&from=&to=&page=&site_user=<id>` (signed like every page read).

Access:
- `site_user` must be an active user with a SupplyAccess grant of view or higher, or the CEO. Otherwise the answer is
  403 `{"v":1,"error":"actor"}`.
- A role menu link alone does not give access.

Parameters (anything else gives 422 `filters`):
- `type`: one of `all`, `orders`, `payments`, `uncounted`.
- `supplier`: a positive integer.
- `from`, `to`: `YYYY-MM-DD`.
- `page`: 1..999999.

```json
{
  "key": "finance-supply",
  "built_at": "2026-12-10T12:00:00+08:00",
  "data": {
    "summary": {
      "payable": 170.0, "payable_holder": null, "payable_suppliers": 1,
      "not_counted_count": 1, "not_counted_amount": 130.0,
      "paid_this_month": 300.0, "month": "December 2026"
    },
    "filters": { "type": "all", "supplier": 12, "from": null, "to": null, "page": 1 },
    "supplier": {
      "id": 12, "name": "Sample Supplier A", "opening": 100.0, "delivered": 370.0, "paid": 300.0,
      "balance": 170.0, "not_delivered": 60.0, "opening_left": 0.0, "credit": 0.0
    },
    "rows": [
      {
        "kind": "line", "record": "order-41", "order_id": 41, "payment_id": null, "line_id": 77,
        "date": "2026-11-01", "item": "Test Item One", "item_key": "test item one",
        "supplier_id": 12, "supplier": "Sample Supplier A",
        "qty": 30, "boxes": 2.5, "pcs_per_box": 12, "price": 5.0, "total": 150.0,
        "status": "delivered", "received": null, "variance": null,
        "payment_state": "paid", "payment_label": "Paid", "payment_left": 0.0,
        "deleted": false, "order_no": null, "delivered_on": "2026-11-03",
        "method": null, "reference_no": null, "notes": null, "tag_order_id": null,
        "files": ["delivery-report.png"]
      },
      {
        "kind": "payment", "record": "payment-9", "order_id": null, "payment_id": 9, "line_id": null,
        "date": "2026-12-02", "item": null, "item_key": null, "supplier_id": 12, "supplier": "Sample Supplier A",
        "qty": null, "boxes": null, "pcs_per_box": null, "price": null, "total": 300.0,
        "status": "payment", "received": null, "variance": null,
        "payment_state": "none", "payment_label": "", "payment_left": 0.0,
        "deleted": false, "order_no": null, "delivered_on": null,
        "method": "Cash", "reference_no": null, "notes": null, "tag_order_id": null, "files": []
      }
    ],
    "suppliers": [ { "id": 12, "name": "Sample Supplier A" } ],
    "pagination": { "page": 1, "per_page": 50, "last_page": 1, "total": 5, "records": 5 },
    "capped": false
  },
  "meta": { "rows": 6, "capped": false }
}
```

Row notes:
- Every row has every key, in the order above (`SupplyLines::KEYS`).
- `kind` is `line`, `no_items` (an order with no lines: `item` null, `total` 0.0) or `payment`.
- `record` groups an order's lines. `rows` is the page's rows in page order, newest first.
- `payment_state` values:

  | Value | Label |
  |---|---|
  | `paid` | Paid |
  | `partial` | Partial ₱x left |
  | `unpaid` | Unpaid |
  | `not_due` | Not due yet |
  | `none` | — (deleted order; not in the read, which has no Show deleted) |

- `payment_left` is the order's amount still owed. Every line of an order carries the same state.
- `received` and `variance` are set on counted lines (variance = received − ordered).
- `boxes` is Qty ÷ Pcs/box rounded to 2 decimals, or null.
- `files` holds file names only, never paths or URLs.
- A payment row: `total` is the amount paid, positive (the page prints it as −₱); `payment_state` is `none` with an empty label; `method` is the label (Cash, GCash, Bank transfer, Check); `tag_order_id` is set only for a tag to a live order of the same supplier.
- `summary` is the page's strip.
- `supplier` is null unless `supplier=` is given and is the company's.
- `meta.rows` is the number of rows. `capped` is true when rows were cut at 2000 (whole records).

## Deferred minors

- The bot screen (spec 110) is not built here, as out of scope.
- No per-item pcs/box screen exists outside the order detail. /item does not show pcs/box.
- The order detail's line table scrolls sideways on a phone because of the pcs/box column. Rows stay stacked.
- `PaymentStates::forSuppliers` runs 3 statements per page over the page's suppliers' full history. The cost is fine
  at today's sizes; with one supplier holding many thousands of orders it would want a cache.
- The supplier column wraps long names at 1440 (shown whole, as S-A1.8 asks).

## Merge danger

- **Door:** two-way.
  - The only schema change is one nullable column added by a guarded migration.
  - The `down()` migration drops it. Rolling back the code leaves an unused nullable column, which is harmless.
  - No data is rewritten. Payment states are computed on read, not stored.
- **Blast radius:**
  - The Supply Finance Transactions tab and the supplier page: list layout, actions moved into the detail, the
    deliver form now has a date.
  - The layout's `<main>` for those two routes.
  - The site page read guard: only reads that implement `PageReadAccess`, which today is `finance-supply` only.
  - Mark delivered now also logs `delivered_at`.
  - Other pages and other reads are untouched.
- **Revert:**
  - Revert the four code commits on main:
    - `fix(supply-finance) wider supplier column`
    - `feat(site-reads) ...`
    - `feat(supply-finance) ...`
    - `test(supply-finance) ...`
  - The column may stay. To drop it, run `php artisan migrate:rollback --path=database/migrations/2026_12_17_423000_add_pcs_per_box_to_supply_item_settings.php`.
  - Delivered dates entered meanwhile stay valid data. Pcs/box values are lost only if the column is dropped.
