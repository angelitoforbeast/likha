# 365 — Supply Finance redesign: top tabs, one Transactions list, English text

## Why
Spec 364 (live, base `ab14667f`) added per-user access, a change log, delivery report files and reversible delete to `/finance/supply`, but kept the old layout. The owner finds the page ugly and hard to read. What is wrong today (looked at the live page at 1512 px, 2026-12-09):
- The content sits in a narrow centred column (`max-w-6xl`, about 660 px of a 1350 px area) with 10–11 px text; most of the screen is empty.
- Columns that say nothing: Status is "delivered" on every row, Received and Report are "—" on every row, Encoded by is the same person on every row.
- Too many numbers at once: four summary cards, five money columns on the supplier table (Ordered and Delivered show the same amount), a small grey formula line.
- The main job of the new staff user (count a delivery and attach the stock delivery report screenshot) has no visible button in the list.
- The "tabs" (Deliveries, Suppliers, Access, Log) are anchors; every section is stacked anyway. On a supplier page, orders sit on the left, payments squeezed on the right, half the screen blank.
- Some text is Filipino ("Access mo", "Wala pang na-count", the count validation message). The owner wants all page text in English.

The owner's direction: an app-like page with a tab/nav bar at the top — **Transactions** first, then **Suppliers**, then the rest (stock-in, settings).

## Stories and cases
**R1 (P1). Top tab bar.**
- H: every Supply Finance page shows the same header and a tab bar under it: **Transactions** (default, `/finance/supply`), **Suppliers** (`/finance/supply/suppliers`), **Stock-in** (`/finance/supply/stock-in`), **Settings** (`/finance/supply/settings`). Each tab is a real link (own URL, back button works, the active tab is marked). A supplier page (`/finance/supply/suppliers/{supplier}`, existing route) shows Suppliers as active.
- H: on the right of the tab bar, a **New** button with the actions the user's level allows: New order (Encode and up), New payment (Full, CEO), New supplier (Encode and up; opening balance only for Full/CEO, as today).
- E: Settings is shown only to Full and CEO. View and Encode users don't see it, and its URLs answer 403 for them (404 without a grant, as for every Supply Finance page).

**R2 (P1). Transactions: one list of orders and payments.**
- H: a summary strip on top with three numbers: **Payable now** (total balance across suppliers; with the supplier name when one supplier holds all of it), **Not counted** (delivered orders without a count), **Paid this month**. Same formulas as today.
- H: one table, newest first, of every supply order and every payment across suppliers: date, type (Order / Payment, with an icon), supplier, details (item count and order no. for an order; method and note for a payment), amount (`+` for an order that counts toward the balance, `−` for a payment, plain grey for an order still only "ordered"), status (Ordered / Delivered / Counted for orders, with the received-vs-ordered variance when counted), proof (report file count for an order, receipt count for a payment), encoded by.
- H: row action in the last column: **Count** on a delivered, uncounted order (Encode and up); **Mark delivered** on an ordered one (Encode and up); otherwise nothing. Count opens the existing count flow (received qty per item + delivery report files, paste / drop / pick, at least one file).
- H: filters: chips All / Orders / Payments / Not counted, a supplier picker and a date range; 50 rows per page; the filters stay in the URL.
- H: clicking a row opens its detail (a side panel or an expanded row — the worker picks, same pattern everywhere): items, files with thumbnails, upload more files, edit / delete / restore as the level allows, and that record's history from `supply_finance_logs` (Full and CEO).
- H: "Show deleted" toggle for Full and CEO shows soft-deleted rows greyed with Restore.
- N: a View user sees the list and details but no Count, Mark delivered, New, edit, delete or upload controls; the server already refuses those writes (spec 364) and keeps doing so.

**R3 (P1). Suppliers.**
- H: one row or card per supplier: name, contact, terms, balance (red when above 0, a check when 0), paid share of delivered + opening, last delivery date, number of orders. Sorted by balance, highest first. Pay button (Full, CEO) opens New payment for that supplier.
- H: a supplier page: a header with that supplier's four numbers (opening, delivered, paid, balance) and the balance formula in a readable line, edit supplier (Full, CEO), and below it the same Transactions table filtered to this supplier, plus a History tab (Full, CEO) as today.
- E: a supplier with no orders and no payments shows at the bottom, muted.

**R4 (P2). Stock-in.**
- H: every counted line across suppliers: count date, supplier, item, ordered qty, received qty, variance, unit cost, line total; filters by supplier and date range; totals at the bottom. Empty state in English when nothing was counted yet.

**R5 (P1). Settings.**
- H: two sub-sections: **Access** (CEO only; the existing panel: CEO-role users fixed at Full, granted users with level and Remove, Add user) and **Activity log** (Full and CEO; the existing log with its filters). `GET /finance/supply/log` keeps its name and either renders the same view or redirects to the Settings log.

**R6 (P1). English everywhere.**
- H: every label, button, empty state, tooltip, flash and validation message on these pages is English (e.g. "Attach at least one delivery report file before counting."). Money stays in pesos (₱).

**R7 (P1). Look.**
- H: uses the full width of the app's content area (no narrow centred column); body text at least 13–14 px, key numbers at least 20 px; the same layout, fonts, colours and buttons as other Likha pages (`<x-layout>`, Tailwind classes already in use). One primary button per view.
- H: at 1366 px no horizontal scroll on any tab. At 390 px (phone) every tab is usable: the table turns into stacked rows or scrolls inside its own box, the tab bar scrolls sideways, buttons can be tapped.

## Decisions already made (don't reopen)
| Decision | Reason |
|---|---|
| Top tabs: Transactions (default), Suppliers, Stock-in, Settings | The owner's own layout request |
| Orders and payments in one Transactions list | The owner asked for "transactions" as the main view |
| Page text in English | The owner's rule for app pages |
| Access levels, log, soft delete, report files and every server-side check from 364 stay exactly as they are | They are live and tested; this spec is a redesign |
| No new table and no migration | Nothing in this spec needs new data |
| Totals and balances keep today's formulas (soft-deleted rows excluded) | Money numbers must not move |

## Constraints
- Base `origin/main` `ab14667f`. Branch `feat/365-supply-redesign` (already created in this worktree).
- Keep every existing route, its path and name. Add the new GET routes (`suppliers`, `stock-in`, `settings`) under `/finance/supply/`, each going through `SupplyAccess::authorize(...)`, with the level in R1/R5.
- The page-access rule (`AccessRule::decideFor`) already allows granted users on `finance/supply*`; check the new paths stay covered.
- Queries: the Transactions list must not load every row into PHP; merge orders and payments in SQL (UNION with a shared column set, or two bounded queries merged per page) and paginate. Tables are small today (16 orders, 9 payments) but must stay fast at 10,000 rows each. Eager-load what the rows show (no N+1).
- Escape everything shown; file names are untrusted text.
- The 134 existing tests in `tests/Feature/SupplyFinance/` keep passing; change only assertions on wording that R6 changes. Add tests for R1 (tab visibility and status codes per level: none, View, Encode, Full, CEO), R2 (merged list order, filters, row actions per level, totals equal to today's on the fixture), R3, R4, R5.
- Known base test failures on main: `ExampleTest`, `ItemTableFitScriptTest`, `SharedPagesBasePinTest`; Speed* tests in Chatblast can fail only inside full runs under load. Add no new failures compared with base `ab14667f`. Run tests with `php -d memory_limit=2G vendor/bin/phpunit`.
- Commit messages and anything committed name no person, no assistant and no session; no `Co-Authored-By`, `Claude-Session` or "Generated with" lines.
- No real names, supplier names, amounts or phone numbers in tests or screenshots; use made-up data.

## Threat model and risk
- Untrusted: query params of filters and pagination, form fields and files from granted users.
- Trusted: the CEO role.
- Risk tier: medium (money pages, but no change to permissions or data).

## Allowed commands
- `composer install`, `php artisan test`, `php -d memory_limit=2G vendor/bin/phpunit ...`, `php artisan route:list`, `php artisan serve` and `npm run build` for a local look
- `git add`, `git commit`, `git push -u origin feat/365-supply-redesign`

## Done when
1. All R1–R7 cases have feature tests (or, for R7, screenshots) and pass; the full suite adds no new failures compared with base `ab14667f`.
2. Screenshots with made-up data, committed beside the spec: each of the four tabs at 1366 px as CEO, Transactions with a row's detail open, the Count flow, Transactions as a View user, and Transactions and Suppliers at 390 px.
3. `git grep -n -i -E "utang|wala pang|access mo|na-count|bayad" -- resources/views/finance/supply app/Http/Controllers/SupplyFinanceController.php` returns nothing (English everywhere).
4. The result file `docs/specs/365-supply-finance-redesign.result.md` lists every new route with who may call it, every changed view, the query approach for the merged list, story changes if any, and Merge danger (no migration; rollback is the previous commit).
5. Branch pushed; no PR needed.

## Out of scope
Changing access levels or who has the CEO role, new data fields, reading report images with AI, notifications, other finance pages, `/jnt/supply`.

## Budget
Medium job. At most 2 attempts at the same failing step; then stop and report what you tried and what you need.
