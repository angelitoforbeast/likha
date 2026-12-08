# Plan 365: Supply Finance redesign (top tabs, one Transactions list, English text)

Spec: `docs/specs/365-supply-finance-redesign.md`. Base: `ab14667f`. No migration, no new table, no change to
`SupplyAccess`, `SupplyFinanceLog` or any write action other than its flash/validation wording.

## Routes (all existing routes keep path and name)
| Method | Path | Name | Who |
|---|---|---|---|
| GET | /finance/supply | finance.supply.index (Transactions) | View and up |
| GET | /finance/supply/suppliers | finance.supply.suppliers | View and up |
| GET | /finance/supply/stock-in | finance.supply.stock-in | View and up |
| GET | /finance/supply/settings | finance.supply.settings | Full, CEO (Access part: CEO only) |
| GET | /finance/supply/log | finance.supply.log (unchanged name) | Full, CEO; renders the Settings view on its Activity log part |

`/finance/supply/{supplier}` stays the supplier page (`whereNumber`, so the new words never collide). The spec
names `/finance/supply/suppliers/{supplier}` as the "existing" supplier page, but that path only exists as PUT
(update). I keep the real existing GET route and mark Suppliers active on it. Every new page calls
`SupplyAccess::authorize(level, true)`: 404 without a grant, 403 below the level. `AccessRule` lets granted users
on every `finance/supply*` path (`SupplyAccess::covers`), so the new paths are covered; a test checks it.

## Views
- `finance/supply/partials/shell.blade.php`: header, flash/errors, tab bar (real links, `aria-current` on the active
  one, scrolls sideways on a phone), the **New** menu (New order / New payment / New supplier by level) and the
  three forms as dialogs (shared Alpine store so the Suppliers "Pay" button opens New payment for one supplier).
- `partials/tx-table.blade.php`: the Transactions list (div grid rows: a table on md+, stacked cards on a phone;
  click a row to expand its detail under it). Used by Transactions and by the supplier page.
- `partials/tx-detail-order.blade.php`, `partials/tx-detail-payment.blade.php`: items, files with thumbnails,
  upload, count form, edit form, delete/restore, the record's history (Full, CEO).
- `index.blade.php` (Transactions), `suppliers.blade.php`, `show.blade.php` (supplier page), `stock-in.blade.php`,
  `settings.blade.php` (Access + Activity log; `log.blade.php` removed, `log` renders `settings`).
- `partials/log-table.blade.php`: kept, English empty state.
- One `fileDrop()` script in the shell.

## Merged list query
A `UNION ALL` of `supply_orders` and `supply_payments` with one column set
(`kind`, `id`, `supplier_id`, `tx_date`, `amount`, `status`, `created_at`), each side filtered first (supplier,
date range, chip, deleted), wrapped as a subquery, ordered `tx_date desc, created_at desc, id desc` and paginated
50 a page (`?page=`). Only the page's ids are then loaded with their relations (orders: supplier, items, reports;
payments: supplier, receipts), their encoders' names and (Full) their log rows: a fixed number of queries per page.
Soft-deleted rows only with "Show deleted" (Full, CEO).

## Numbers
Summary strip: Payable now = Σ balance from the existing `balanceMap()`; Not counted = live orders with status
`delivered`; Paid this month = today's query. The old view variables (`totalPayable`, `totalOrdered`,
`totalDelivered`, `totalOpening`, `paidThisMonth`, `rows`; `bal`, `stockIn` on the supplier page) stay so
`TotalsUnchangedTest` keeps checking the same formulas.

## Text
All page text, flashes and validation messages English; Filipino comments in the controller translated too
(the "Done when" grep covers the controller file).

## Tests (new, `tests/Feature/SupplyFinance/`)
- `RedesignTabsTest` (R1, R5): each tab's status per level (none/View/Encode/Full/CEO), active tab, New menu
  items per level, Settings hidden below Full, Access part CEO-only, `/log` still renders.
- `TransactionsListTest` (R2): merged newest-first order, chips/supplier/date filters in the URL, pagination,
  row actions per level, amount signs, summary numbers equal to the base formulas, show deleted, no N+1
  (query count flat when rows grow).
- `SuppliersTabTest` (R3), `StockInTest` (R4), `EnglishTextTest` (R6).
- Existing tests: only `AccessPanelTest::test_access_panel_is_shown_to_the_ceo_only` moves from `/finance/supply`
  to `/finance/supply/settings` (R5 moves the panel), plus any wording R6 changes.

## Screenshots (R7)
Local `php artisan serve` on a throwaway sqlite file filled with made-up data, the built-in browser at 1366 and
390 px. Committed beside the spec as `365-supply-finance-redesign-*.png`.
