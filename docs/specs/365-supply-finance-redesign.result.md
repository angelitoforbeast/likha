# 365 result: Supply Finance redesign (tabs, one Transactions list, English)

Branch `feat/365-supply-redesign`, from `origin/main` `ab14667f`. Pushed to `origin` only. No PR, not merged,
not deployed, no server touched, no `.env`.

Commits, oldest first:
- `b178da73` the spec, unchanged;
- `bda2294a` the plan (`docs/plans/365-supply-finance-redesign.md`);
- `eac140bc` the feature and its tests;
- the commit that adds this result file and the screenshots.

## What shipped
**R1 Tab bar.** Every page includes `partials/shell.blade.php`: tabs Transactions, Suppliers, Stock-in and
Settings (Full and CEO only). Each tab is a plain link with `aria-current="page"` on the active one. The
supplier page marks Suppliers. On the right is **New**: New order and New supplier for Encode and up, and
New payment for Full and CEO. The opening balance field shows only for Full and CEO, as before. On a phone,
New sits on its own row above the tabs, and the four tabs fit at 390 px.

**R2 Transactions** (`/finance/supply`)
- Summary strip, with today's formulas:
  - **Payable now** names the supplier when one supplier holds all of it.
  - **Not counted** gives the number and amount of delivered orders without a count, and links to the
    Not counted chip.
  - **Paid this month**.
- One list of orders and payments, newest first. Columns: date, type with icon, supplier, details, amount,
  status, proof, encoded by, action.
  - An order that counts toward the balance shows `+₱`.
  - An order still only "ordered" shows grey, with no sign.
  - A payment shows `−₱`.
  - Counted orders show received / ordered and the variance.
- Row action: **Count** on a delivered, uncounted order, and **Mark delivered** on an ordered one. Both are
  for Encode and up.
- Count opens the existing count flow in the row's detail: received quantity per item, and delivery report
  files (paste, drop or pick, at least one file).
- Filters stay in the URL, 50 rows a page:
  - chips: All, Orders, Payments, Not counted
  - supplier picker
  - date range
- Clicking a row expands it in place. The supplier page uses the same pattern.
  - Shows: items, file thumbnails, upload more files, edit, delete and restore as the level allows.
  - Shows that record's history from `supply_finance_logs` for Full and CEO.
- **Show deleted** (Full and CEO) shows soft-deleted rows greyed, with Restore.
- A View user sees the list and the details. They get no Count, Mark delivered, New, edit, delete or upload
  controls. The server checks from spec 364 are unchanged.

**R3 Suppliers** (`/finance/supply/suppliers`)
- One row per supplier. Each row shows:
  - name, contact and terms
  - balance: red above 0, with a check at 0
  - paid share of delivered + opening
  - last delivery date
  - number of orders
  - **Pay** for Full and CEO; it opens New payment with that supplier chosen
- Sorted by balance, highest first. Suppliers with no orders and no payments come last and are muted.
- The supplier page (`/finance/supply/{supplier}`):
  - The header shows the four numbers and the formula line.
  - Orders not delivered yet are named apart, since they are not in the balance.
  - Edit supplier and Pay are for Full and CEO.
  - Sub-tabs: Transactions (the same table, filtered to this supplier), Stock-in, and History (Full and
    CEO, latest 200 rows as before).

**R4 Stock-in** (`/finance/supply/stock-in`)
- Every counted line from live orders: count date, supplier, item, ordered, received, variance, unit cost
  and line total.
- Filters: supplier, and count date range in Manila days.
- Totals row at the bottom. 100 lines a page. English empty state.

**R5 Settings** (`/finance/supply/settings`)
- The CEO sees **Access** (the existing panel, moved here from the index) and **Activity log**.
- A Full user sees the Activity log; their Settings tab links to `/finance/supply/log`.
- `GET /finance/supply/log` keeps its name and renders the Settings page on the log section, with the
  filters as before.
- The old `log.blade.php` view is gone; `settings.blade.php` replaces it.

**R6 English.**
- All labels, buttons, empty states, tooltips, flashes and validation messages in the views and the
  controller are English. Examples: "Attach at least one delivery report file before counting.", "Order
  deleted. You can restore it with Show deleted."
- Code comments in the controller were translated too.
- The `git grep` from "Done when" 3 returns nothing.

**R7 Look.**
- Full content width, inside `<x-layout>`, using Tailwind classes already in use.
- Body text is 13–14 px and key numbers 20 px or more.
- One primary (blue) button per view: New.
- No horizontal scroll at 1366 px on any tab, as CEO and as View: the screenshot script checks that
  `scrollWidth` equals `clientWidth`.
- At 390 px:
  - Transactions and the supplier rows turn into stacked cards.
  - The Stock-in and log tables scroll inside their own box.
  - Row and filter buttons are 36 px high (`h-9`); New is 40 px.

## Routes
New routes, all `GET`, all under the existing `finance/supply` group and its middleware:

| Method and path | Name | Who may call it |
|---|---|---|
| `GET /finance/supply/suppliers` | `finance.supply.suppliers` | View, Encode, Full, CEO. No grant: 404 |
| `GET /finance/supply/stock-in` | `finance.supply.stock-in` | View, Encode, Full, CEO. No grant: 404 |
| `GET /finance/supply/settings` | `finance.supply.settings` | Full, CEO (the CEO also sees Access). View and Encode: 403. No grant: 404 |

No route was removed or renamed.
- `GET /finance/supply` and `GET /finance/supply/{supplier}` keep their names and levels.
- `GET /finance/supply/log` keeps its name and levels: Full and CEO; View and Encode 403; no grant 404.
- Every write route is unchanged.

The page-access rule (`AccessRule::decideFor`) covers the three new paths. They sit under `finance/supply`,
and `RedesignTabsTest::test_the_new_paths_are_supply_finance_pages_for_the_page_access_rule` checks it.

## Views
Changed:
- `resources/views/finance/supply/index.blade.php`: rewritten; Transactions tab.
- `resources/views/finance/supply/show.blade.php`: rewritten; the supplier page.
- `resources/views/finance/supply/partials/log-table.blade.php`: English empty state, restyled.

New:
- `resources/views/finance/supply/suppliers.blade.php`
- `resources/views/finance/supply/stock-in.blade.php`
- `resources/views/finance/supply/settings.blade.php`
- `partials/shell.blade.php`: tab bar, New menu, flash messages.
- `partials/new-forms.blade.php`: New order, New payment and New supplier dialogs, the item-name
  datalist, and the peso and file-drop scripts.
- `partials/tx-table.blade.php`: the merged list, chips, filters and rows. The index and the supplier page
  share it.
- `partials/tx-order.blade.php`: order detail with items, files, count form and edit form.
- `partials/tx-payment.blade.php`: payment detail.
- `partials/record-history.blade.php`
- `partials/drop-zone.blade.php`

Deleted: `resources/views/finance/supply/log.blade.php`. `settings.blade.php` now renders the log.

Controller: `SupplyFinanceController`.
- New actions: `suppliers()`, `stockIn()`, `settings()`.
- New private helpers: `shell()`, `transactions()`, `supplierRows()`, `settingsView()`.
- `index()`, `show()` and `log()` were rewritten to use them.
- Messages are now English.
- No formula changed. Balances still come from the same per-supplier sums, and soft-deleted rows are still
  left out.

## Query approach for the merged list
`transactions()` in `SupplyFinanceController`:
1. Two narrow selects with the same columns: `kind, id, supplier_id, tx_date, created_at`.
   - One reads `supply_orders`, with `order_date` as `tx_date`.
   - One reads `supply_payments`, with `paid_date` as `tx_date`.
   - Each carries the filters: supplier, from, and to (as `< to + 1 day`, so a date stored with a time
     falls inside the day), plus `deleted_at IS NULL` unless Show deleted is on.
   - The Not counted chip adds `status = 'delivered'` to the order side.
2. `UNION ALL` of the two for the All chip; one side alone for the other chips.
3. Wrapped with `DB::query()->fromSub(...)`, ordered by `tx_date desc, created_at desc, kind desc, id desc`
   (a stable order), and `paginate(50)->withQueryString()`.
   - Only the 50 keys of the page come back to PHP.
4. That page's orders and payments are loaded by id with eager loads:
   - orders: `supplier:id,name`, `items`, `reports`
   - payments: `supplier:id,name`, `receipts`
5. Encoder names and history rows (Full and CEO, grouped by record) are read in one query each, for the
   page's ids only. File names come from the `file_added` log rows, are untrusted, and are shown escaped.

The query count of a page does not grow with the rows.
`TransactionsListTest::test_a_page_costs_the_same_queries_with_few_or_many_rows` checks this: same count
with few rows and with 60+ rows. No new index and no migration.

## Tests
- `tests/Feature/SupplyFinance/`: **204 tests, 3486 assertions, all pass**. That is the 134 from before plus
  70 new:
  - `RedesignTabsTest` (R1, R5): every tab and status code for no grant, View, Encode, Full and CEO; Settings
    tab visibility; the New menu by level; the opening balance field; the log URL.
  - `TransactionsListTest` (R2):
    - merged order, signs, chips, supplier and date filters, "to" day bounds, 50 a page
    - row actions and detail controls by level
    - summary strip equal to today's formulas on the fixture
    - Show deleted
    - query count
  - `SuppliersTabTest` (R3): sort with idle suppliers last, row fields, settled check, Pay by level,
    supplier page numbers and formula, preselected supplier.
  - `StockInTest` (R4): lines, variance, totals, filters, English empty state.
  - `EnglishTextTest` (R6): the grep words absent from views and controller; the count-without-report
    message; flash messages; empty states.
- Full suite, per folder (one phpunit process per folder):

| | Tests | Failures | Errors | Skipped |
|---|---|---|---|---|
| Base `ab14667f` | 8943 | 3 | 0 | 27 |
| Branch `feat/365-supply-redesign` | 9013 | 3 | 0 | 27 |

The branch adds the 70 new tests and no new failure. The same three known base failures remain: `ExampleTest`, `ItemTableFitScriptTest`, and `SharedPagesBasePinTest` (`/owner/private`). No Chatblast Speed test failed in either run.

## Screenshots
Beside the spec, all with made-up users, suppliers, amounts and phone numbers.
- At 1366 px:
  - `365-supply-finance-redesign-transactions-1366-ceo.png`
  - `365-supply-finance-redesign-suppliers-1366-ceo.png`
  - `365-supply-finance-redesign-stock-in-1366-ceo.png`
  - `365-supply-finance-redesign-settings-access-1366-ceo.png`
  - `365-supply-finance-redesign-settings-log-1366-ceo.png`
  - `365-supply-finance-redesign-transactions-detail-1366-ceo.png` (a row's detail open, with history)
  - `365-supply-finance-redesign-count-flow-1366-encode.png` (Count opened by an Encode user)
  - `365-supply-finance-redesign-transactions-1366-view.png` (View user: no controls)
  - Extra: `365-supply-finance-redesign-supplier-page-1366-ceo.png` and
    `365-supply-finance-redesign-suppliers-pay-dialog-1366-ceo.png`
- At 390 px:
  - `365-supply-finance-redesign-transactions-390-ceo.png`
  - `365-supply-finance-redesign-suppliers-390-ceo.png`
  - Extra: `365-supply-finance-redesign-stock-in-390-ceo.png` and
    `365-supply-finance-redesign-settings-log-390-ceo.png`

The red "Server storage" bar at the top comes from the app layout. It reflects the disk of the machine that
took the shots, not these pages.

## Story changes
- **Supplier page URL.** R1 names the supplier page as `/finance/supply/suppliers/{supplier}`, "existing
  route". Only `PUT /finance/supply/suppliers/{supplier}` (update) exists there. The existing page is
  `GET /finance/supply/{supplier}` (`finance.supply.show`), and I kept it: adding a GET at the PUT path
  would be a new route the spec did not ask for. The Suppliers tab is marked active on it.
- **Supplier page sub-tabs.** Before, the supplier page showed the stock-in lines of its orders. That kept
  its own **Stock-in** sub-tab beside Transactions and History, so nothing it showed is lost.
- **AccessPanelTest.** `test_access_panel_is_shown_to_the_ceo_only` now reads `/finance/supply/settings`,
  because R5 moved the panel from the index to Settings. No other existing assertion changed.
- **Show view data.** The view variable `orders` on the supplier page now holds the current page of that
  supplier's orders: the merged list pages by 50. `SoftDeleteTest` reads it and passes.
