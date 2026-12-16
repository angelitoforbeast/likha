# 404 result: order pages and jobs read the company's orders through an index

Branch `fix/404-order-scope-speed`, built on `1d777893`. Not pushed, merged or deployed. No migration.

Commits, oldest first:
- `8f8b6c84` docs(specs): the spec;
- `6374ec51` perf(orders): the code and tests;
- this result file, slice 404 in `qa/stories.md` and the 368i fixture re-record.

## Scope change

JntAccountController (the mapping page list, item 1) was **not touched**: spec 400 owns that file (coordinator's note
during the build). It still uses `OrderPages::distinctValues` / scope as on `1d777893`.

## Progress per part

| Part | State |
|---|---|
| 1. Hot callers to the indexed form | Done for ItemStockService (hold count, DISTINCT item_name, and the demand / lifecycle / first-date reads of the same warm run), HoldService, Checker1Summary, Duplicates, NotesBuilder staffFixes, OwnerPrivate pageRangeBreakdown (orders and hold). Also the two other users of the same live-hold read (ItemController `data` and `worklist`). JntAccountController dropped (above). |
| 2. DATE(col) BETWEEN → range | Done in pageRangeBreakdown (macro_output ts_date and the ads_manager_reports `day` of the same screen). HoldService snapshot: STR_TO_DATE(TIMESTAMP) BETWEEN → ts_date range (see "Differences" below). The other callers already used plain ts_date ranges. |
| 3. NotesBuilder chunkById, used columns | Done: `SELECT id, HISTORICAL LOGS ... chunkById` per part (before: `SELECT * ... ORDER BY id LIMIT 500 OFFSET n`). |
| 4. Checker1Summary narrowing | **Not built**: not provable from the code that every write of the log columns updates `updated_at` (below). No index, no migration. |
| 5. Supply search "Unknown column ITEM_NAME" | Fixed and tested. |
| 6. stock:warm spacing | Lock 30 min instead of 10 (interval unchanged); warm skips the two reads whose results it throws away. |

## Queries, before and after

"Part 1" and "part 2" are `OrderPages::scopeParts()` (spec 380): part 1 = `JOIN macro_output_pages mop ON mop.macro_output_id = mo.id AND <mop.host_scope is the company>`; part 2 = `NOT EXISTS (mop of mo.id) AND <PAGE in the company's pages>`. Every order is in exactly one part. MySQL plans part 1 as an eq_ref join and part 2 as an anti-join (one PK lookup per order), each on the ts_date range index, instead of scope()'s `EXISTS(...) OR (NOT EXISTS(...) AND LOWER(TRIM(COALESCE(PAGE,''))) IN (...))`, which is evaluated per row and keeps MySQL off the ts_date index (full scan, 1–9M rows). With one company (or no side table) scopeParts gives one part and **every statement is the same SQL as before** (the 368h one-company fixture checks this; the only changes there are the date ranges of item 2).

Two new helpers in `OrderPages`:
- `rollup($q, $pageCol, $inner, $outer)`: `SELECT <keys>, SUM(cnt)/MIN(first) FROM ( <part 1 grouped> UNION ALL <part 2 grouped> ) parts GROUP BY <keys>`. Sums of counts and minimums of minimums over disjoint parts equal the one-statement result; the outer GROUP BY is on the same macro_output column (same collation, same groups).
- `union($q, $pageCol, $each)`: `<part 1> UNION <part 2>` (UNION removes duplicates as DISTINCT did; ORDER BY / LIMIT apply to the whole union).

| Caller (slow-log shape) | Before | After | Why the new one can use an index |
|---|---|---|---|
| HoldService::unitsByBaseItem (#9, hold snapshot) | scope() + `LEFT JOIN from_jnts` + `STR_TO_DATE(mo.TIMESTAMP,'%H:%i %d-%m-%Y') BETWEEN ? AND ?` GROUP BY item | rollup: each part `LEFT JOIN from_jnts ... mo.ts_date >= ? AND mo.ts_date < ?` GROUP BY item, outer SUM | No function on the column; ts_date range index per part; no per-row OR subqueries |
| HoldService live hold (liveHoldByItem / liveHoldCounts) used by ItemStockService::holdByBase (stock:warm), ItemController data + worklist | scope() + hold filters + `ts_date BETWEEN` GROUP BY item (and page) | rollup of the same filters per part, outer SUM. The /item search filter is applied to every part | as above |
| ItemStockService::values (#14, DISTINCT item_name) | scope() `SELECT DISTINCT item ... ts_date BETWEEN` | union of the two parts' DISTINCT lists | ts_date range per part |
| ItemStockService::demandByBase, lifecycleInputs (#42), firstDates | scope() GROUP BY item with COUNT / SUM(CASE) / MIN(ts_date) | rollup, outer SUM / MIN | ts_date range per part |
| Checker1Summary (#10) | scope() `SELECT id, status_logs, HISTORICAL LOGS WHERE <log LIKE '%date%'> ORDER BY id`, chunkById | per part, the same columns and LIKE, chunkById by id; counts added over the parts (the user lists are sorted after, as before) | Part 1 drives from macro_output_pages; part 2 is an anti-join instead of two subqueries per row. The LIKE itself still reads every order of the company (item 4) |
| Duplicates::macroRows (#8/#18, per encoded order) | scope() `... ts_date = ? AND (phone IN / name) ORDER BY id LIMIT 50` (planned as a PK scan, 3.4M rows) | union of the two parts (each with the same filters), `ORDER BY id LIMIT 50` over the union | Each part reads only the day's rows by the ts_date index; the order by id is on the small union |
| NotesBuilder::staffFixes (#22/#35) | scope() `SELECT * ... ts_date >= ? AND log LIKE ... ORDER BY id LIMIT 500 OFFSET n` | per part `SELECT id, HISTORICAL LOGS ... WHERE id > last ORDER BY id LIMIT 500` (chunkById); the found ids are sorted by id as before | ts_date range, keyset paging (no OFFSET re-read), two columns instead of the whole row |
| OwnerPrivate pageRangeBreakdown orders (#19/#25) | scope() `... PAGE key = ? AND DATE(mo.ts_date) BETWEEN ? AND ?` GROUP BY DATE(ts_date), item | per part `... mo.ts_date >= ? AND mo.ts_date < end+1` (DATE() only in SELECT / GROUP BY); the rows of the parts are added by the screen's existing `+=` loops | ts_date range index; no per-row OR |
| OwnerPrivate pageRangeBreakdown hold | scope() + `LEFT JOIN from_jnts` + `DATE(mo.ts_date) BETWEEN` | per part, ts_date range | as above |
| OwnerPrivate pageRangeBreakdown ads | `ads_manager_reports ... DATE(day) BETWEEN ? AND ?` | `day >= ? AND day < end+1` | item 2 on the same screen (`day` is a DATE column) |
| JntSupplyController search (#5) | `->where('mo.\`ITEM_NAME\`', 'like', ...)`: the already quoted column was quoted again (`` ```ITEM_NAME``` ``) → "Unknown column" | `->whereRaw("mo.\`ITEM_NAME\` LIKE ?")` | bug fix only (read not moved to parts; not in the list) |

## Item 4: Checker1Summary narrowing (not built)

To narrow by `updated_at`, every write of `status_logs` / `HISTORICAL LOGS` must also set `updated_at` to now. Writes found:
- Eloquent (set updated_at): MacroOutputController::updateField (`$record->save()`), LiveOrder::write, AstraEncoder, ImportMacro / ImportLikhaFromGoogleSheet (OrderPages::create, `$existing->update`), MacroOutputController::bulkUpdate (`MacroOutput::where('id',$id)->update($fields)`).
- Raw UPDATEs of macro_output (BotcakeCustomerMatcher, OrdersPhoneTenDigits) do not touch the log columns.
- CompanyMove Copier copies whole rows with their own updated_at (its comment: "updated_at is not kept by every write").

Gaps that stop the proof: `updateField` accepts any `field`, so `field=updated_at` sets it to a client value (Eloquent keeps a dirty updated_at); `bulkUpdate` merges client fields last, so a client `updated_at` wins and the log columns can be written directly with an old updated_at. So it is left as is.

Proposed follow-up (not built): deny `updated_at` (and the log columns) in those two endpoints, then add an online index on `macro_output.updated_at` (ALGORITHM=INPLACE, LOCK=NONE, `migrate --path` like the other later/ indexes) and filter `updated_at >= start OR updated_at IS NULL` per part.

## Item 6: stock:warm

Today: `stock:warm` every 10 minutes (`5-59/10`, :05, :15, ...), `withoutOverlapping(10)`, `runInBackground`, once per company (Likha and Incepxion entries). The slow log of 2026-12-15/16 shows its order reads alone at avg 77 s (max 580 s) for the hold count, 46 s (max 398 s) for the DISTINCT names and 10 s (max 303 s) for lifecycle, so a run can last more than 10 minutes; the 10-minute lock then expires and the next tick starts a second run beside it.

Choice: keep the 10-minute interval (the page cache lasts 15 minutes; warming less often would let the page hit cold reads), make the lock 30 minutes so a long run makes the next ticks skip instead of overlap, and in warm mode skip the two reads whose results the warm run throws away (lifecycle counts and item values; the cached inputs it keeps are hold, demand, incoming, categories and first dates). With the faster reads above a run should be well under 10 minutes; confirm on production.

## Differences from today (to review)

- HoldService::unitsByBaseItem (the hold snapshot) now filters by `ts_date` instead of `STR_TO_DATE(TIMESTAMP)`, as `/jnt/hold` does since spec 380. ts_date is set by the trigger from the date part of TIMESTAMP, so the orders are the same for well-formed TIMESTAMPs; an order with a malformed TIMESTAMP (STR_TO_DATE gives NULL, so it was left out before) is counted if its ts_date is in range. Test: equal on the test data.
- Duplicates::macroRows returns plain rows instead of MacroOutput models; its only caller reads `id`, `FULL NAME`, `PHONE NUMBER`, `CITY`, `BARANGAY` as properties (unchanged result).
- With MySQL's case-insensitive collation, an item spelled differently in the two parts (`Soap` / `soap`) is one group as before; the name shown for the group is MySQL's pick, as before (callers group by the lower-cased base item anyway).

## Company boundary

Every changed read stays inside `OrderPages::scopeParts` of the current company (or the screen's company for pageRangeBreakdown and the order's company for Duplicates); no statement reads both companies. Two scan allow-list lines:
- `ItemStockService::holdByBase`: reason updated (now `HoldService::liveHoldByItem`).
- new `HoldService::holdFilters@from_jnts`: it joins from_jnts by waybill onto an order query its callers already keep to the company (liveHoldQuery: scope(); liveHoldCounts: each rollup part).

## Tests

- New `tests/Feature/Company/404/OrderScopeSpeedTest.php`, 22 tests: two companies; orders with and without a macro_output_pages row, on a page of each company, on a channel name with rows for both, with no row and no company, on a page of no company, on an empty page, cancelled, older days. For each caller and each company it runs the query as on `1d777893` (the old SQL, rebuilt in the test) and the statements the caller sends now (taken from the query log and run again) and compares rows (S-404.1); it checks that no statement sent has `or (not exists` or DATE() on ts_date in WHERE (S-404.2); NotesBuilder: no OFFSET and no SELECT *, ids in id order; Duplicates: the first 50 by id over both parts; the Supply search page answers 200 and the velocity query has `` `ITEM_NAME` LIKE ? `` (S-404.3); one company: rollup/union are one statement without the side table.
- Updated: `368h/OneCompanySqlTest` and `368i/OneCompanySqlTest` fixtures (re-recorded: only the three date ranges of pageRangeBreakdown changed, `DATE(x) BETWEEN a AND b` → `x >= a AND x < b+1`); `368h/ReviewFixesCompanyTest::readRows` now adds up the rows of every part statement; `fixtures/schedule-one-company.json` (stock:warm lock 30).
- Touched folders: `Company/404` 22 tests OK (190 assertions); `Company/CompanyScanTest` 6 OK; `Company/368h` 15 OK; `Company/368i` 14 OK (after the fixture re-record).
- Full suite (`likha-prun.sh`, 409 units, 10834 tests) on `6374ec51`: 3 failures. New: `368i/OneCompanySqlTest` (the intended date ranges), fixed by the re-record in the last commit. Not new (files this branch does not touch): `ExampleTest` (GET / answers 302, the login redirect) and `Item/ItemTableFitScriptTest::test_every_catalog_column_id_...` (finds 0 of 45 ids when it regex-reads `OwnerColumnSettingsController.php`, which is unchanged since `1d777893`).

## Left open

- Real speed needs EXPLAIN ANALYZE on production (sqlite tests prove results, not plans). If MySQL still picks the PAGE index for part 2, forcing `macro_output_ts_date_index` on part 2 (as CppRead does) is the next step; not done because FORCE INDEX on part 1 would block the eq_ref plan from macro_output_pages.
- Same slow form, not in the list, untouched: BotcakeCustomerMatcher (~line 89, #31/#39), Checker1IdleSummaryController, NotesBuilder `delivered()` / `astraFixes()` / the build id chunk (`whereIn id`, already narrow), JntSupplyController's other order reads, SupplyFinanceController::macroItemNames, the other `DATE(day) BETWEEN` reads in OwnerPrivateController (other methods).
- Item 4 follow-up above.
- JntAccountController mapping page list (owned by 400).
