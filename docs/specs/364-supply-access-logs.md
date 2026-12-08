# 364 — Supply Finance: access per user, a log of every change, delivery report screenshots, a cleaner page

## Why
`/finance/supply` (SupplyFinanceController, views `resources/views/finance/supply/`) tracks suppliers, supply orders (ordered → delivered → counted = stock-in) and partial payments with receipts. The owner wants one more staff user to work in it, with every action logged, and the user will attach a screenshot of the stock delivery report. The owner also finds the page hard to read.

What the code and production show today (read-only look, 2026-12-08):
- Access is by role only: `checkAccess()`/`checkWriteAccess()` allow employee role `CEO`, nobody else. There is no per-user grant. The nav link `supply_finance` is visible to `CEO` and also to `Marketing - OIC` in `nav_link_role_visibility`, but that role gets 404 on the page.
- No history: edits overwrite, `deleteOrder` hard-deletes the order and its items, `deletePayment` hard-deletes the payment, its receipt rows and the receipt files. Only `created_by` / `paid_by` on create.
- Data: 3 suppliers, 16 orders (all status `delivered`, none counted), 44 order items, 9 payments, 9 receipts. Last change 2026-08-19.
- No place for a delivery report image: files exist only on payments (`supply_payment_receipts`).
- Layout: each order is a tall card, so a supplier page is a long scroll; the index has a supplier table plus "recent" lists, and no single view of all deliveries.

## Stories and cases
**SA1 (P1). As the owner, I give one staff user access to Supply Finance at a level I choose, and take it away again.**
- H: on `/finance/supply` the CEO sees an "Access" panel: every user with the CEO role listed as Full (fixed, not editable), then the granted users with their level, and an "Add user" picker (any user with an employee profile) with level View / Encode / Full. Change level and Remove work.
- H: a granted user sees the Supply Finance link in the sidebar and can open the pages; once removed, the link is gone and the pages answer 404 as today.
- E: a user with no grant and no CEO role keeps today's behaviour (404 on the pages, 403 on writes).
- E: the page-access rule of spec 294 (`App\Support\AccessRule`, mode `record` or `enforce`) treats a granted user on `/finance/supply*` as allowed (no `would_block` row for them).

**SA2 (P1). Levels.**
- View: sees everything (suppliers, orders, payments, receipts, delivery reports, logs are NOT included), changes nothing.
- Encode: View + add a supplier (name, contact, terms, notes only — not the opening balance), add and edit orders, mark delivered, Count / Receive with delivery report files. Cannot add, edit or delete payments, cannot delete or restore anything, cannot change an opening balance, cannot see the log or the Access panel.
- Full: everything Encode can, plus payments, opening balance, delete and restore, and the log. Only the CEO manages the Access panel.
- N: every write endpoint checks the level on the server (not only by hiding buttons); a forbidden write answers 403 and changes nothing. Test each level against each write route.

**SA3 (P1). Every change is logged and can be read.**
- H: every write (supplier add/edit, order add/edit/deliver/count/delete/restore, payment add/edit/delete/restore, file added/removed, access granted/changed/removed) writes log rows: when, user, their role at the time, action, the record (supplier / order / payment, with id and supplier), and for edits each changed field with old → new value. File rows record the file name only.
- H: a "Log" view (CEO and Full) lists the rows newest first with filters by user, supplier, action and date range, paginated; each supplier page has a "History" tab with that supplier's rows.
- E: the log is append-only: no route edits or deletes a log row.
- E: viewing pages is not logged here (the existing `staff_events` already records requests).

**SA4 (P1). Delete becomes reversible.**
- H: deleting an order or a payment hides it (soft delete with who and when); it no longer counts in totals, balances or stock-in. Its items and files stay. A "Show deleted" toggle (Full/CEO) shows them greyed with a Restore button; Restore brings it back and is logged.
- E: no file is removed from storage by any action in this feature (removing a file from a payment or order only unlinks it and logs it; the file stays on disk).

**SA5 (P1). Delivery report screenshot on the order.**
- H: Count / Receive asks for the received quantity per item and at least one delivery report file; files can be pasted (Ctrl+V) or uploaded, several at once, jpg/jpeg/png/webp/pdf, max 8 MB each — the same way payment receipts work today.
- H: the order shows its report files as thumbnails that open full size; Encode/Full can add more files later; Full/CEO can unlink one (logged).
- N: Count without any file is refused with a clear message; existing orders keep working without files until they are counted.
- E: an order with received ≠ ordered shows the difference per item (variance) on the order and in the deliveries table.

**SA6 (P2). A page that reads at a glance.**
- H: `/finance/supply` keeps the totals on top, then a "Deliveries" table across all suppliers: date, supplier, items (count), ordered total, status, received vs ordered (variance), report attached (icon), encoded by. Filters: supplier, status, date range. Then the supplier table. Access panel and Log are tabs or clearly separate sections, shown only to who may see them.
- H: the supplier page shows orders as compact table rows (one line per order, expand to see items, files and actions) instead of tall cards; payments as a compact list with receipt thumbnails; a History tab.
- H: follows the look of other Likha pages (same layout, fonts, colours, buttons); works at 1366 px wide without a horizontal scroll and is usable on a phone.
- E: every number and total stays exactly as it is computed today (balance = opening + delivered/counted − paid; ordered pipeline; paid this month), except that soft-deleted rows are excluded.

## Decisions already made (don't reopen)
| Decision | Reason |
|---|---|
| Access per user with three levels; CEO role is always Full | The owner wants to give one user access without making them CEO |
| Grants stored as rows in the existing `app_settings` (one row per user, e.g. key `supply.access.user.<id>`, value `view`/`encode`/`full`), validated in code | The owner's rule: no new table when existing rows do the job; rules live in rows he can see |
| One new append-only table for the log, shaped like the existing `item_edit_logs` (id, user_id, role, action, entity, entity_id, supplier_id, field, old_value, new_value, created_at; indexes on created_at and on supplier_id+created_at) | A log of before/after values is a different shape from settings; `item_edit_logs` is the precedent. This is the only new table |
| Delivery report files reuse `supply_payment_receipts`: make `supply_payment_id` nullable, add nullable `supply_order_id` (FK, indexed) and `uploaded_by`; a row belongs to exactly one of the two | No second file table |
| Soft delete: add `deleted_at` + `deleted_by` to `supply_orders` and `supply_payments` | Reversible delete without a new table |
| Set the `Marketing - OIC` row of the `supply_finance` nav link to not visible | Today it shows a link that answers 404 |

## Constraints
- Migrations: small tables (tens of rows), plain Laravel schema changes are fine; every migration idempotent (`hasTable`/`hasColumn` guards) with a working `down()`. No data rewrite except the one nav visibility row.
- Don't change how totals and balances are computed beyond excluding soft-deleted rows. Prove it with a test that compares today's numbers on a fixture with the new code.
- Keep every existing route and its name; add new ones under `/finance/supply/...`.
- Server-side permission checks in one place (a small helper or policy used by every action); the views only hide what the server already refuses.
- Escape everything shown; uploaded file names are untrusted text.
- Laravel conventions of this repo; feature tests in `tests/Feature/SupplyFinance/`.
- Known base test failures on main: `ExampleTest`, `ItemTableFitScriptTest`, `SharedPagesBasePinTest`; Speed* tests in Chatblast can fail only inside full runs under load and pass alone. Confirm on base 329ff5b5 and add no new failures. Run the full suite with nothing else heavy running.
- Commit messages and anything committed name no person, no assistant and no session; no `Co-Authored-By`, `Claude-Session` or "Generated with" lines.
- No real names, supplier names, amounts or phone numbers in tests or screenshots; use made-up data.

## Threat model and risk
- Untrusted: every form field and uploaded file from a granted user (the new surface: someone who is not the owner can now write); query params of the filters.
- Trusted: the CEO role.
- Risk tier: medium. Money records and a new writer; no change to other pages' access.

## Allowed commands
- `composer install`, `php artisan test` (with filters), `vendor/bin/phpunit`, `php artisan route:list`, `php artisan serve` for a local look
- `git add`, `git commit`, `git push -u origin feat/364-supply-access-logs`

## Done when
1. Feature tests cover SA1–SA5 (each level × each write route; log rows per action; soft delete and restore; count needs a file; totals unchanged on a fixture) and pass. The full suite adds no new failures compared with base 329ff5b5.
2. Migrations are idempotent with working `down()`; `php artisan migrate` then `migrate:rollback` of only these files runs clean on a local database.
3. Screenshots at 1366 px of the index (CEO view with Access panel), a supplier page with an expanded order showing report thumbnails, the Log, and the Encode-level view, committed beside the spec (made-up data).
4. The result file lists every new route with who may call it, every migration, and Merge danger (rollback order; that soft-deleted rows return on rollback of the columns).
5. Branch pushed; no PR needed.

## Out of scope
Reading the delivery report image with AI, notifications, other finance pages, `/jnt/supply`, changing who has the CEO role.

## Budget
Medium-to-large job. At most 2 attempts at the same failing step; then stop and report what you tried and what you need.
