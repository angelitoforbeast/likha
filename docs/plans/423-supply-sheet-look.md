# 423 plan: Supply Finance list like the sheet, sticky header, site read for the bot

Base `c37e8ce1`, branch `feat/423-supply-sheet-look`. Spec: `docs/specs/423-supply-sheet-look.md`.

## Where things live today

- `SupplyFinanceController::transactions()` merges orders and payments in SQL (UNION ALL), pages them 50 a page, then
  loads only the page's ids with what the rows show. `index()` adds the summary strip; `show()` the supplier page.
- `balanceMap()`: per supplier, opening + delivered/counted totals - payments (deleted rows left out by the models).
- `partials/tx-table.blade.php` renders one row per order ("3 items"); its header is `hidden ... xl:grid` inside an
  `overflow-hidden` wrapper, so it can never stick; the layout wraps every page in `max-w-7xl`.

## Design

### One service for the page and the read: `App\Services\SupplyFinance\SupplyLedger`

- `filters(array $query, array $can, ?int $supplierId)`: today's filter rules (type, supplier, from, to, deleted for
  Full/CEO), junk ignored.
- `page(array $filters, array $can, ?int $page)`: today's UNION ALL query and paging, moved as is; then the page's
  models, history and file names (as today), plus the payment states of the page's suppliers and the pcs/box of the
  page's items, and `rows`: the flat line rows built by `SupplyLines`.
- `summary()`: the summary strip (moved from `index()`, same formulas).
- `balanceMap()`: moved from the controller, unchanged; the controller calls the service.
- The controller's `transactions()` becomes a thin call; `index()`/`show()` pass the same view data as before plus
  `txRows`, `txStates`.

### Paging by orders

The paged unit stays the record (an order or a payment), 50 a page. An order is one record, so its lines are always on
the same page: the lines are expanded after paging, in PHP. In the Orders and Not counted chips that is exactly 50
orders a page; in All it is 50 records (orders and payments). Ruling recorded.

### Line rows: `App\Services\SupplyFinance\SupplyLines`

One array per row, used by the Blade table and by the read (so both show the same thing):
`kind` (`line` | `no_items` | `payment`), ids, date, item, supplier, qty, pcs/box, boxes (qty / pcs, 2 decimals, null
when unset), price, total, status, variance (counted line: received, ordered, diff), payment state, deleted, PO/ref,
method, files (names only). An order with no lines gives one `no_items` row.

### Payment state: `App\Services\SupplyFinance\PaymentStates`

Per supplier, from all of the supplier's live rows (3 statements for any number of suppliers: suppliers, orders,
payments; deleted rows left out exactly as `balanceMap()` leaves them out). In cents (integers), so every compare is at
2 decimals:

1. A payment tagged to a live order of the same supplier (and company) pays that order first, up to what it still
   owes; the excess goes to the pool. A tag to a deleted order, another supplier's or another company's order counts
   as untagged.
2. The pool (untagged money + tagged excess + any negative opening balance or negative order total, i.e. credits)
   pays the opening balance first, then delivered/counted orders oldest first (order_date, then id).
3. An order still `ordered` takes only tagged money: with none it is `not_due` ("Not due yet", grey).
4. State: `paid` (nothing left), `partial` (some paid, "₱x left"), `unpaid`, `not_due`; a deleted order (Show deleted)
   shows "—". Supplier: opening left, credit (pool left over), prepaid (tagged money on `ordered` orders).

Agreement with `balanceMap()`: opening left + Σ left of delivered/counted orders - credit - prepaid = balance, for
every supplier (proved in the plan's algebra and in a test).

### Pcs/box

- Migration `2026_12_17_423000_add_pcs_per_box_to_supply_item_settings.php`: one nullable unsigned int column, guarded
  (hasTable/hasColumn) so plain `php artisan migrate` runs it once; down drops it.
- Matched by item key: `ItemBaseKey::key(settings.item_name) === ItemBaseKey::key(line.item_name)` (the key /item and
  /jnt/supply already use for these rows), company rows only (`Company::table`), lowest id wins on a duplicate.
- Set from the order detail: `POST /finance/supply/items/pcs-per-box` (`item_id` = a line of a live order of the
  company, `pcs_per_box` blank = clear, else integer 1..100000). Encode and up. Updates every settings row of that key,
  or inserts one (base name, the company's host columns). Logged as `order_updated` on that order, field
  `item:<name>:pcs_per_box`.

### Delivered date

- "Mark delivered" posts `delivered_on` (date input, default today in Manila, max today). Missing = today. Future =
  validation error, nothing changes. Today keeps the time now; a past day is stored at 12:00 of that day.
- The order edit form shows "Delivered on" to Full and CEO for delivered/counted orders; `updateOrder` with
  `delivered_on` needs Full (403 for Encode, as the opening balance on a supplier).
- The detail shows "Delivered" with the date. The Suppliers tab's "Last delivery" already reads `delivered_at`.

### The table, the sticky header, full width

- Columns (xl): Date | Item | Supplier | Qty | Boxes | Pcs/box | Price/pc | Total | Status | Payment; the supplier page
  drops Supplier. Phones and anything under xl keep stacked rows.
- Each order is one group (`id="tx-order-N"`, the anchor as today) of its line rows plus the detail; a click on any of
  its lines opens the detail. The row actions (Count, Mark delivered, Restore) move into the detail, where they already
  were (data-action markers kept there).
- Sticky header: the wrapper loses `overflow-hidden` (an overflow box is the sticky element's scroll container, so the
  header could never stick); the header is `sticky top-16 z-20` (the fixed top bar is 4rem; the body is the page's
  scroller). Groups and the count/edit forms get `scroll-margin-top` so an anchor or a form scrolled into view is not
  under the header.
- Full width: the layout's container is `w-full` on `finance.supply.index` and `finance.supply.show` only.

### Site read `finance-supply`

- `App\Services\SiteReads\Pages\FinanceSupplyRead implements PageRead, PageReadLimits, PageReadAccess`; key
  `finance-supply`, navPath `/finance/supply`; params type, supplier, from, to, page (each validated, else 422).
- Access: the new optional `PageReadAccess` interface lets a read replace the guard's role-menu check
  (`NavAccess::allows`) with its own; this read uses `SupplyAccess` view or higher (the same rule that opens the site
  page, `AccessRule::decideFor`), else 403 `actor`. Reads without the interface are unchanged.
- Data: `summary`, `filters`, `rows`, `suppliers`, `pagination` (shape in the result). Rows cut at whole records within
  2,000 (`capped`). No URLs, file names only; no writes.

## Slices

S-A1 rows, S-A2 sticky/full width, S-A3 payment state, S-A4 pcs/box, S-A5 unchanged parts, S-A6 access, S-A7 delivered
date, S-A8 read. Tests in `tests/Feature/SupplyFinance/Slice423/`, one per case, named with the case id.
