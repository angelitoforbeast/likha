# Plan 364: Supply Finance access per user, change log, delivery reports, cleaner page

Spec: `docs/specs/364-supply-access-logs.md`. Base: 329ff5b5.

## Migrations (all idempotent, each with a working `down()`)
1. `2026_12_08_364000_create_supply_finance_logs_table.php`: `supply_finance_logs` (id, user_id, role, action, entity, entity_id, supplier_id, field, old_value, new_value, created_at), indexes `created_at` and `(supplier_id, created_at)`. Shape of `item_edit_logs`. `down()` drops it.
2. `2026_12_08_364100_add_soft_delete_to_supply_orders_and_payments.php`: `deleted_at` (nullable timestamp, indexed) and `deleted_by` (nullable unsigned big int) on `supply_orders` and `supply_payments`. `down()` drops the columns (soft-deleted rows come back).
3. `2026_12_08_364200_add_order_files_to_supply_payment_receipts.php`: `supply_payment_id` becomes nullable (FK dropped, column changed, FK re-added), new nullable `supply_order_id` (FK to `supply_orders`, cascade on delete, indexed), new nullable `uploaded_by`. `down()` deletes the order-file rows (the files stay on disk), drops the two columns and makes `supply_payment_id` NOT NULL again.
4. `2026_12_08_364300_hide_supply_finance_nav_link_from_marketing_oic.php`: sets `is_visible = false` on the `Marketing - OIC` row of the `supply_finance` link. `down()` sets it back to true.

## Permission helper: `App\Support\SupplyAccess`
- Levels: `view` < `encode` < `full`. CEO role (normalized, as the controller does today) is always `full` and the only one who manages access.
- Grants: `app_settings` rows, key `supply.access.user.<id>`, value `view|encode|full`. Any other value is read as no grant.
- `level(?User)`, `can(?User, string $ability)`, `grants()` (list for the Access panel), `grant(userId, level)`, `revoke(userId)`.
- Abilities: `view`; `encode` (add supplier without opening balance, add/edit order, deliver, count, add order files); `full` (edit supplier, opening balance, payments, delete, restore, unlink file, read log); `manage` (CEO only).
- The controller calls `SupplyAccess::require($ability)` at the top of every action: no access at all → 404 on pages and 403 on writes (today's behaviour); access but a lower level → 403.
- Every check is server-side; views get a `$can` array and only hide what the server refuses anyway.

## Log helper: `App\Support\SupplyFinanceLog`
- `write(action, entity, entityId, supplierId, changes)`: one row per changed field (old → new), one row with field `-` for actions without field changes (deliver, delete, restore, grant). Role at the time from the employee profile. File rows hold the original file name only.
- Written inside the same DB transaction as the change: if the log row cannot be written, the change is rolled back (a money log should not miss rows silently).
- No route updates or deletes log rows.

## Routes (existing routes and names unchanged)
| Method | Path | Name | Who |
|---|---|---|---|
| GET | /finance/supply/log | finance.supply.log | Full, CEO |
| POST | /finance/supply/orders/{order}/files | finance.supply.orders.files.store | Encode, Full, CEO |
| DELETE | /finance/supply/files/{file} | finance.supply.files.unlink | Full, CEO |
| POST | /finance/supply/orders/{order}/restore | finance.supply.orders.restore | Full, CEO |
| POST | /finance/supply/payments/{payment}/restore | finance.supply.payments.restore | Full, CEO |
| POST | /finance/supply/access | finance.supply.access.store | CEO |
| DELETE | /finance/supply/access/{user} | finance.supply.access.destroy | CEO |

Changed existing routes: `deleteOrder`/`deletePayment` soft-delete; `saveCount` takes `reports[]` and refuses a count when the order would have no report file; `updatePayment` removing a receipt unlinks the row only (the file stays on disk).

## Totals
- `SupplyOrder` and `SupplyPayment` use Eloquent `SoftDeletes` (with `deleted_by`), so every Eloquent read in the controller skips deleted rows; the formulas stay as they are.
- `/item` reads supply orders with raw queries (`ItemController::suppliers/worklist`, `ItemStockService::receivedByKey/incomingByKey`). Before, a deleted order was gone from them; now they get `whereNull('o.deleted_at')` (only when the column exists) so a deleted order still does not count there.

## Nav and page-access rule
- `NavMenu::links($role, $userId)`: a granted user also gets the `supply_finance` link (not under "view as").
- `AccessRule::decide($role, $path, $userId)`: a granted user on `/finance/supply*` is `allow`; the middleware passes the user id.

## Views
- `index`: totals on top (unchanged numbers), tabs Deliveries / Suppliers / Access (CEO) / Log link (Full). Deliveries table across suppliers: date, supplier, items, ordered total, status, received vs ordered (variance), report icon, encoded by; filters supplier, status, date range (GET query). Supplier table as today.
- `show`: totals, tabs Orders / Payments / History (Full). Orders as one-line rows that expand to items, report thumbnails, add files, count form (with report upload, paste), edit form, actions. Payments as a compact list with thumbnails. "Show deleted" toggle (Full) shows deleted rows greyed with Restore.
- `log`: filters user, supplier, action, date range; paginated, newest first.
- 1366 px without a horizontal scroll; tables scroll inside their own box on a phone.

## Tests (`tests/Feature/SupplyFinance/`)
- `SupplyFinanceTestCase`: sqlite, users/profiles by hand, real supply migrations plus the four new ones, `Storage::fake('public')`.
- `AccessLevelsTest`: each level (none, view, encode, full, CEO) × each write route (dataProvider), expected status, nothing changed on 403; pages 404 for no grant.
- `AccessPanelTest`: CEO grants, changes, removes; non-CEO cannot; Access panel only for CEO; grant rows in `app_settings`; invalid level refused; nav link shows for a granted user and goes away on removal; AccessRule allow for a granted user.
- `ChangeLogTest`: log rows per action with old → new values, role, supplier; file rows hold the name only; log page CEO/Full only, filters; no update/delete route for log rows; History tab rows.
- `SoftDeleteTest`: delete hides, excluded from totals and stock-in, items and files kept, restore brings back and is logged; show-deleted toggle Full only; no file removed from storage by delete or unlink.
- `DeliveryReportTest`: count needs a file; files stored on the order; add more later; unlink by Full only; type and size rules; variance shown; escaped file names.
- `TotalsUnchangedTest`: a fixture computed with the formulas of base 329ff5b5 (written out in the test) equals the new index and show numbers; deleted rows excluded.
- `MigrationsTest`: the four migrations run twice (idempotent) and roll back cleanly.
- `PageLayoutTest`: index and show render the new sections; Encode view hides payment/delete controls.
