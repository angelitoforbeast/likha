# 364 result: Supply Finance access per user, change log, delivery reports, a cleaner page

Branch `feat/364-supply-access-logs`, from `origin/main` `329ff5b5`. Pushed to `origin` only. No PR, not merged,
not deployed, no server touched, no `.env`.

Commits, oldest first:
- `b75c4076` the spec;
- `46ff4d21` the plan (`docs/plans/364-supply-access-logs.md`);
- `06d306fb` the feature and its tests;
- `17c57361` a fix (received vs ordered compares counted lines only) and the four screenshots;
- this result file.

## What shipped
**Access (SA1, SA2)**
- `app/Support/SupplyAccess.php` is the one place that decides. Every controller action starts with
  `SupplyAccess::authorize('view'|'encode'|'full'|'ceo', $isPage)`.
  - The CEO role (any case) is always the top level. Other users get their grant row from `app_settings`
    (`supply.access.user.<id>`, value `view` / `encode` / `full`). Any other value counts as no grant.
  - No level: a page answers 404 and a write answers 403, as before. A level that is too low answers 403.
  - Grant and revoke clear the page-access rule's cache (`AccessRule::forget()`).
- Access panel on `/finance/supply`, CEO only: the CEO-role users listed as Full (fixed), the granted users
  with a level picker and Remove, and an "Add user" picker (users with an employee profile, not CEO).
- Sidebar: `NavMenu::links($role, $userId)` adds the active `supply_finance` link for a granted user. The
  layout passes no user id under the CEO's "view as", so "view as" still shows that role's own menu.
- Page-access rule (spec 294): new `AccessRule::decideFor($role, $path, $userId)`. It calls the unchanged
  `decide()` and turns a non-allow into allow when the path is `finance/supply` or below and the user has a
  grant. The granted ids are part of the rule's cached state, so a cached request still makes no
  `app_settings` query. `RecordPageAccess` calls `decideFor`.

**Change log (SA3)**
- New table `supply_finance_logs`. `app/Support/SupplyFinanceLog::write()` adds one row per changed field
  (old and new value, cut at 500 characters) inside the same transaction as the change. If the log write
  fails, the change is rolled back.
- Logged actions: supplier added / edited, order added / edited / delivered / counted / deleted / restored,
  payment added / edited / deleted / restored, file added / removed, access granted / changed / removed.
  A file row stores the original file name as the new or old value, field `file:<row id>`.
- `GET /finance/supply/log` (Full and CEO): newest first, filters by user, supplier, action and date range
  (Manila days), 50 per page. The supplier page has a History tab (Full and CEO) with that supplier's
  latest 200 rows. No route edits or deletes a log row. Page views are not logged here.

**Reversible delete (SA4)**
- Orders and payments use `SoftDeletes`, with `deleted_by`. Items and files stay.
- "Show deleted" on the supplier page (Full and CEO) shows them greyed with Restore.
- No action in this feature removes a file from storage. Removing a receipt or report file only deletes its
  row and logs it. `updatePayment` with `remove_receipt_ids` now unlinks only (before, it deleted the files).

**Delivery report files (SA5)**
- `supply_payment_receipts` holds both kinds: `supply_payment_id` is nullable, plus `supply_order_id`
  and `uploaded_by`. `SupplyOrder::reports()` reads them.
- Count needs at least one file on the order: uploaded with the count, or already there. Without one, the
  count is refused with a message on the file field (in Filipino) and
  nothing changes. Files are jpg, jpeg,
  png, webp or pdf, 8 MB at most, several at once, pasted (Ctrl+V), dropped or picked.
- The order shows thumbnails that open full size (a PDF shows a "PDF" tile). Encode and up can add files
  later, Full and CEO can unlink one.
- Variance per item on the order, and "received / ordered" in the deliveries table. Only counted lines are
  compared, so a discount line or a line never counted does not show as a shortfall.

**The page (SA6)**
- Index: totals on top, then a Deliveries table across suppliers (date, supplier, items, ordered total,
  status, received vs ordered, report icon, encoded by) with filters supplier / status / from / to and
  50 per page, then the supplier table, then the Access section for the CEO. A Log link shows for Full
  and CEO.
- Supplier page: Orders and History tabs. One line per order that expands to its items, files, count form
  and actions; `#order-<id>` in the URL opens that order. Payments as a compact list with thumbnails.
- 1366 px: no horizontal scroll on the index, a supplier page (Full and Encode) or the Log (the main
  element's `scrollWidth` equals its `clientWidth`). Not checked at phone width.
- Totals and balances use the same formula. Only soft-deleted rows are left out, also in the `/item`
  supply reads (see "Story changes").

**Other**
- Migration `364300` hides the `supply_finance` link from `Marketing - OIC`.

## Routes
New routes, all under `/finance/supply`, all with numeric id constraints:

| Method and path | Name | Who may call it |
|---|---|---|
| `GET log` | `finance.supply.log` | Full, CEO. View and Encode: 403. No grant: 404 |
| `POST orders/{order}/files` | `finance.supply.orders.files.store` | Encode, Full, CEO |
| `POST orders/{order}/restore` | `finance.supply.orders.restore` | Full, CEO |
| `POST payments/{payment}/restore` | `finance.supply.payments.restore` | Full, CEO |
| `DELETE files/{file}` | `finance.supply.files.unlink` | Full, CEO |
| `POST access` | `finance.supply.access.store` | CEO |
| `DELETE access/{user}` | `finance.supply.access.destroy` | CEO |

Existing routes keep their paths and names; they now check the level:

| Route | Who may call it |
|---|---|
| `GET /finance/supply`, `GET suppliers/{supplier}` | View and up (no grant: 404) |
| supplier store | Encode and up; an opening balance other than 0 or an opening note needs Full |
| supplier update | Full, CEO |
| order store, update, deliver, count | Encode and up |
| order delete | Full, CEO |
| payment store, update, delete | Full, CEO |

A refused write answers 403 (404 with no grant on a page) and changes nothing. `AccessLevelsTest` checks
17 write routes against 5 levels (none, View, Encode, Full, CEO) on a snapshot of every table, log rows
included.

## Migrations
All four are guarded with `hasTable` / `hasColumn` and have a working `down()`.

| File | Up | Down |
|---|---|---|
| `2026_12_08_364000_create_supply_finance_logs_table` | new table `supply_finance_logs`, indexes `(created_at)` and `(supplier_id, created_at)` | drops the table |
| `2026_12_08_364100_add_soft_delete_to_supply_orders_and_payments` | `deleted_at` (indexed) and `deleted_by` on `supply_orders` and `supply_payments` | drops the four columns |
| `2026_12_08_364200_add_order_files_to_supply_payment_receipts` | drops the FK on `supply_payment_id`, makes it nullable, adds the FK back (cascade); adds `supply_order_id` (FK to `supply_orders`, cascade) and `uploaded_by` | deletes the order-file rows (`supply_payment_id` null), drops `uploaded_by` and `supply_order_id`, makes `supply_payment_id` NOT NULL with its FK |
| `2026_12_08_364300_hide_supply_finance_nav_link_from_marketing_oic` | sets that one `nav_link_role_visibility` row to not visible | sets it visible again |

Checked on a local MySQL 8.4 container with rows in the tables: `migrate`, `migrate:rollback` of these
four, and `migrate` again all ran clean. After rollback the payment FK was NOT NULL again, the order-file
row was gone, the payment receipt stayed, and the nav row went 1 → 0 → 1. `MigrationsTest` runs up, down
and up twice on sqlite.

## Tests
New, in `tests/Feature/SupplyFinance/` (all pass): `AccessLevelsTest`, `AccessPanelTest`, `ChangeLogTest`,
`SoftDeleteTest`, `DeliveryReportTest`, `TotalsUnchangedTest`, `MigrationsTest`, on a shared
`SupplyFinanceTestCase` that builds the tables with the real migrations. 134 tests, 515 assertions.

`TotalsUnchangedTest` builds one made-up fixture with live and soft-deleted orders and payments, works out the
expected index cards, supplier balances and stock-in by hand with the base formulas (in comments in the test),
and compares them with the new pages. It also checks that the `/item` stock and supplier-price reads leave
deleted orders out.

### Full suite
Run per test folder with JUnit and summed (one `phpunit` process per folder, `memory_limit=2G`), base first,
then the branch, one after the other with nothing else heavy running. A single-process run of the base ran
out of the 1 GB memory limit.

| | Tests | Failures | Errors | Skipped |
|---|---|---|---|---|
| Base `329ff5b5` (its own worktree, a real copy of `vendor`) | 8,809 | 3 | 0 | 27 |
| Branch `17c57361` | 8,943 | 3 | 0 | 27 |

- **The same three failures on both**, the known base failures:
  - `ExampleTest::test_the_application_returns_a_successful_response`;
  - `Item\ItemTableFitScriptTest::test_every_catalog_column_id_has_a_minimum_width_and_a_place_in_the_drop_order`;
  - `OwnerPrivate\SharedPagesBasePinTest::test_S_42_4_…` with data set `/owner/private`.
- The Chatblast Speed tests passed in both runs.
- The 134 extra tests are the new `tests/Feature/SupplyFinance` folder. Every other folder has the same
  number of tests on both.

## Story changes
- **Supplier edit is Full only.** SA2 lists "add a supplier" for Encode, not edit. The edit form also holds
  the opening balance.
- **Count on an order that already has a report file needs no new file.** SA5 asks for at least one file;
  a file added earlier with "Add files" counts.
- **The `/item` supply reads leave out deleted orders.** `ItemController` (suppliers, worklist) and
  `ItemStockService` (received, incoming) join `supply_orders` with raw queries, so `SoftDeletes` does not
  reach them. `LiveSupplyOrders::only()` adds `deleted_at is null` there (only when the column exists).
  Without it a deleted order would still count as stock-in on `/item`, against SA4.
- **`ItemTestCase` builds the 364 log and soft-delete tables.** The Item tests that write supply orders
  now go through the log, so their fixture needs `supply_finance_logs` and `deleted_at`.
- **Received vs ordered compares counted lines only.** Lines without a received quantity (a discount line,
  for example) are left out on both sides.
- **A failed log write rolls the change back.** SA3 says every write is logged; a change without its log
  row is refused instead.
- **`AccessRule::decideFor()` was added beside `decide()`** instead of changing `decide()`'s signature:
  the page-access tests extend `AccessRule` and override `decide(?string, string)`.
- **Supplier update keeps the opening balance, opening note and notes when they are not in the request**,
  so a form without those fields cannot reset them.
- **The index's "recent orders" and "recent payments" lists are gone**, replaced by the Deliveries table
  (SA6). Payments stay on each supplier page.

## Merge danger
- **Migrations before code.** The models use `SoftDeletes`, so every order and payment query reads
  `deleted_at`. Run the four migrations before the new code serves a request.
- **Rollback order, newest first:** `364300`, `364200`, `364100`, `364000`. Roll back the code first.
- **Rolling back `364100` brings soft-deleted orders and payments back** into every total, balance and
  stock-in, with nothing to show they were deleted. Hard-delete them first if they should stay gone.
- **Rolling back `364200` deletes the order-file rows** (delivery reports). The files stay on disk under
  `storage/app/public/supply_reports/`, but nothing links to them any more.
- **Rolling back `364000` drops the log.**
- **`364200` changes a foreign key on production MySQL** (drop FK, change the column, add FK). The table has
  a handful of rows, so it is quick, but it is the one migration that touches an existing constraint.
- **Page-access cache:** a new grant or a removal reaches cached rule state at once on the same server
  (`forget()`), and within the 60-second cache on any other.
- **Shared files touched:** `components/layout.blade.php`, `NavMenu`, `AccessRule`, `RecordPageAccess`,
  `ItemController`, `ItemStockService`, `tests/Feature/Item/ItemTestCase.php`. A branch that changes
  these needs a rebase check.
- **Incepxion** runs the same repository through `release/incx-*` branches; this branch was not checked
  against them.

## Screenshots (made-up data, 1366 px)
- `364-supply-access-logs-index-ceo.png`: the index as the CEO, with the Access panel.
- `364-supply-access-logs-supplier-ceo-expanded.png`: a supplier page with an expanded order and its report thumbnails.
- `364-supply-access-logs-log-ceo.png`: the Log.
- `364-supply-access-logs-supplier-encode.png`: a supplier page as an Encode user (no payment, delete or History controls).

## Not done
- Phone width was not checked.
