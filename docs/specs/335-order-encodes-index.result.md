# 335 - result

**Status: do not release as it is.** It is built, and its tests pass on SQLite. But on a throwaway MySQL 8.0.42, Q7, Q8 and LiveFeed fail with error 1038 with the new indexes when a matching row does not fit the 256 KB sort buffer (Evidence 7). Changing the second index to `(psid)` (amendment 335-1) does not fix that. Ruling 9 needs a decision. Nothing has been deployed or checked on MySQL 8.4, and the production EXPLAINs are still to be done.
**Date:** 2026-11-30
**Branch:** `fix/335-order-encodes-index` (cut from 30efeeca)

## Plan

This is the first plan, as written before the build. Amendment 335-1 later changed the second index from `(psid, run_id)` to `(psid)` (Rulings 8 and 9).

What the code says first:
- Nine order_encodes reads run while a chatbot reply waits. Five are exact on `macro_output_id`: `OrderVars::read()` (latest encode), `OrderVars::basis()` (the basis of the hold reason and order_missing; `FlowEncode::holdReason()` itself reads no table), `FlowEncode::orderFor()`, `FlowEncode::inFlight()` (`busy()` and `start()`) and `Conversation::base()` (Upload to macro, Update, a linked row). Two are exact on `(psid, run_id)`: `FlowHook::hasNode()` and `Upload::ofRun()`. Two filter by `psid` alone, with the page: `FlowHook::sheetDone()` (which can already use `order_encodes_page_created`) and the previous order in `Conversation::build()` (Upload to macro).
- The last two are not named in the spec. They can search through the psid prefix of the second index and then sort the few rows of one customer. Nothing in that needs another index or a changed query, so the two decided indexes stay as they are.
- No code depends on the indexes, so the code works the same before, during and after the build.

Build:
1. Red tests, in `tests/Feature/OrderEncode/`:
   - `OrderEncodesIndexMigrationTest` (S-335.1.1 to 1.4): the real migration on SQLite (both missing, run twice, an equal index with another name, one of the two there, an index that only starts with the same columns, no table, `down()` twice), and on a fake MySQL connection that records the statements and answers SHOW INDEX from its own list. This covers success, a lock wait timeout on the first or the second index, a second run after it, and `down()`.
   - `OrderEncodesReadsTest` (S-335.2.1, 2.2): a seeded set; each read is called through its real method and compared with the expected row and with the same call without the indexes. The SQL is the one the method really ran (query log), so a changed query cannot hide. EXPLAIN QUERY PLAN must name one of the new indexes, and no sort step may appear where the index already gives the id order.
2. Migration `2026_11_30_335000_add_lookup_indexes_to_order_encodes_table.php`, in the style of the spec 326 one. On MySQL it reads SHOW INDEX (metadata only), which works on MySQL 8.4 and MariaDB and also shows prefix and invisible indexes, which do not count as equal. `down()` drops by name only.
3. No query change unless an EXPLAIN in 2.2 shows that an index cannot serve a read.
4. The list for 2.3, the stories, the related tests, the result, push.

## What shipped

Commits: 9b500214 (spec and empty result), 3d806d81 (plan), 121c86c0 (red tests), 000f095b (the migration, one line in the test base, and the test fixes below), then this result and the stories. Later: ac074451 (read tests without spec 315, Evidence 6) and 7646b344 (amendment 335-1: the second index is `(psid)`).

- **The migration**, `database/migrations/2026_11_30_335000_add_lookup_indexes_to_order_encodes_table.php`, adds `order_encodes_macro_output_id (macro_output_id)` and `order_encodes_psid (psid)`. It looks for each index by its whole column list. On MySQL and MariaDB, an index on a column prefix, an invisible (or ignored) one and one that is not BTREE do not count as equal. SQLite and Postgres use the schema builder.
- **No application code changed.** No query, hint, setting or route.
- **Tests:** two new files. `OrderEncodeTestCase` now also runs the migration, so the order-encode feature tests built on it run with the indexes.

### The exact MySQL statements
`up()`, when both are missing (an index that is already there is skipped). Schema::hasTable() runs first:
```sql
SELECT @@SESSION.lock_wait_timeout AS v;
SET SESSION lock_wait_timeout = 10;
SHOW INDEX FROM order_encodes;
CREATE INDEX order_encodes_macro_output_id ON order_encodes (macro_output_id) ALGORITHM=INPLACE LOCK=NONE;
SHOW INDEX FROM order_encodes;
CREATE INDEX order_encodes_psid ON order_encodes (psid) ALGORITHM=INPLACE LOCK=NONE;
SET SESSION lock_wait_timeout = <the old value>;   -- in a finally: after success and after failure
```
`down()` has the same wrapper. Each drop runs only when an index with that name exists:
```sql
ALTER TABLE order_encodes DROP INDEX order_encodes_macro_output_id, ALGORITHM=INPLACE, LOCK=NONE;
ALTER TABLE order_encodes DROP INDEX order_encodes_psid, ALGORITHM=INPLACE, LOCK=NONE;
```

### The final SQL of each read a reply waits for
No query changed. This is what Laravel's MySQL grammar makes of them today. It was captured from the real methods on a fake connection (a temporary test, not committed):
```sql
-- Q1 OrderVars::read(), latest encode
select * from `order_encodes` where `macro_output_id` = ? and `mode` = ? order by `id` desc limit 1;
-- Q2 OrderVars::basis(), hold reason and order_missing
select * from `order_encodes` where `macro_output_id` = ? and `mode` = ? and `status` = ? and `outputs` is not null order by `id` desc limit 1;
-- Q3 FlowEncode::orderFor()
select * from `order_encodes` where `macro_output_id` = ? and `mode` = ? and (json_extract(`input`, '$."fields"') is not null AND json_type(json_extract(`input`, '$."fields"')) != 'NULL') order by `id` desc limit 1;
-- Q4 FlowEncode::inFlight(), busy()
select * from `order_encodes` where `macro_output_id` = ? and `mode` = ? and `status` in (?, ?) order by `id` desc limit 5;
-- Q5 FlowHook::hasNode()
select exists(select * from `order_encodes` where `mode` = ? and `psid` = ? and `run_id` = ? and `flow_id` = ? and json_unquote(json_extract(`input`, '$."node"')) = ?) as `exists`;
-- Q6 Upload::ofRun(); with a step it also has: and json_unquote(json_extract(`input`, '$."node"')) = ? (before the order by)
select * from `order_encodes` where `mode` = ? and `psid` = ? and `run_id` = ? and `flow_id` = ? and (json_extract(`input`, '$."upload"') is not null AND json_type(json_extract(`input`, '$."upload"')) != 'NULL') and `macro_output_id` is not null order by `id` desc limit 1;
-- Q7 Conversation::base()
select * from `order_encodes` where `macro_output_id` = ? and `id` < ? order by `id` desc limit 20;
-- Q8 Conversation::build(), the customer's previous order
select * from `order_encodes` where `mode` = ? and `page` = ? and `psid` = ? and `id` < ? order by `id` desc limit 1;
-- Q9 FlowHook::sheetDone()
select `id`, `status`, `macro_output_id`, `input`, `created_at` from `order_encodes` where `mode` = ? and `page` = ? and `psid` = ? and `created_at` >= ? order by `id` desc limit 20;
```

### S-335.2.3: every read and write that filters by macro_output_id, psid or run_id
"MACRO" is `order_encodes_macro_output_id` and "PSID" is `order_encodes_psid`. The index is the one the query can use. SQLite plans were checked for the rows marked "yes" and for LiveFeed. MySQL 8.0.42 plans were checked for Q1 to Q9, the duplicate check, Astra's `lineInput()`, LiveFeed and the final compare (Evidence 7), and MySQL 8.4 plans for none. Paths are under `app/`.

| File:line | What | Filter | Index | Does a reply wait? |
|---|---|---|---|---|
| `Services/OrderEncode/OrderVars.php:36` | `read()`, latest encode (Q1) | macro_output_id, mode; newest id | MACRO, id order | yes, when the flow uses an order variable. After the spec 315 wait, `EncodeWait::resumed()` clears the variables, so they are read again |
| `Services/OrderEncode/OrderVars.php:86` | `basis()`: hold reason and spec 315 order_missing (Q2) | macro_output_id, mode, status, outputs | MACRO, id order | yes, unless the row is final |
| `Services/OrderEncode/FlowEncode.php:85` | `orderFor()` (Q3) | macro_output_id, mode, input->fields | MACRO, id order | yes: Encode order without an upload in the run, with or without the spec 315 wait |
| `Services/OrderEncode/FlowEncode.php:109` | `inFlight()`, `busy()` (Q4). It also picks the encode that the spec 315 wait waits for | macro_output_id, mode, status | MACRO, id order | yes |
| `Services/OrderEncode/FlowHook.php:73` | `hasNode()` (Q5) | psid, run_id, mode, flow_id, input->node | PSID, then a filter | yes: the Encode order step that queues a new order (`FlowEngine`, `encode_order`) |
| `Services/OrderEncode/Upload.php:83` | `ofRun()` (Q6): Upload to macro, Encode order, and the webhook step (`FlowWebhook.php:71`) | psid, run_id, mode, flow_id, input, macro_output_id not null | PSID, id order, then a filter | yes |
| `Services/OrderEncode/Conversation.php:43` | `base()` (Q7) | macro_output_id, id < ? | MACRO, id order on SQLite. **On MySQL 8.0.42 it can be combined with PRIMARY and full rows sorted: error 1038** | yes: Upload to macro, Update, on an open row. Also the encode job of Encode order |
| `Services/OrderEncode/Conversation.php:22` | `build()`, previous order (Q8) | psid, page, mode, id < ? | PSID, id order on SQLite. **On MySQL 8.0.42 it can be combined with PRIMARY and full rows sorted: error 1038** | yes: Upload to macro. Also the encode job of Encode order |
| `Services/OrderEncode/FlowHook.php:91` | `sheetDone()` (Q9) | psid, page, mode, created_at | PSID in id order with no sort on MySQL 8.0.42; on SQLite the existing `order_encodes_page_created`, then a sort. It selects the JSON column `input` | yes: the Encode order step that also writes to the sheet |
| `Services/OrderEncode/Duplicates.php:79` | `encodeRows()`, R5 duplicate check | macro_output_id IS NULL, id, status, outputs, psid/page in an OR, created_at | MACRO could serve the IS NULL; the psid OR cannot use PSID. MySQL 8.0.42 kept PRIMARY in the test, but **the plan can change** (see Rulings) | not directly: it is in the encode job, but a flow with the spec 315 wait waits for that job. Not changed (out of scope) |
| `Services/AstraEncoder.php:432` | `lineInput()` (spec 322 live only) | macro_output_id, status, outputs; newest id | MACRO, id order | not directly: Astra's jobs, but the spec 315 wait can include Astra. Not changed |
| `Services/OrderEncode/AddressQuestion.php:62` | was the question already asked for this row? | macro_output_id, id <> ? | MACRO | no: a job after the encode or Astra |
| `Services/OrderEncode/ForbeastOrders.php:367` | `supersede()`, **the only write that filters by one of these columns** | forbeast_state IN, macro_output_id, forbeast_version | MACRO or the existing `order_encodes_forbeast_state` | no: the send job |
| `Services/OrderEncode/ForbeastOrders.php:376` | `newer()` | forbeast_state IN, macro_output_id, id <> ?, version | MACRO or the existing `order_encodes_forbeast_state` | no: "Send again" |
| `Services/OrderEncode/NotesBuilder.php:146` | the parsed parts of an order, `first()` with no ORDER BY | macro_output_id | MACRO. MACRO and a primary key walk both give the lowest id first, but SQL does not promise an order here | no: the notes command |
| `Services/Chatbot/LiveFeed.php:639` | `amounts()` on the live screen | psid IN, page IN, mode, created_at; joins macro_output by that table's own id | MySQL 8.0.42 changed from `order_encodes_page_created` to PSID, and **its sort then failed with error 1038**. SQLite keeps `order_encodes_page_created`. The result is sorted by created_at and id either way, and it reads one value from the JSON column `input` | no: a screen |
| `Console/Commands/OrderEncodeCompareFinal.php:32` | final compare, in chunks by id | macro_output_id IS NOT NULL, mode, status, final_compare | most likely none: PRIMARY in id order | no: a command |
| `Http/Controllers/OrderEncodeFinalController.php:55` | `/order-encode/final` | macro_output_id IS NOT NULL, mode, created_at, sometimes page; by id | most likely as today | no: a report |

Not in the table:
- **Reads and writes by id:** `EncodeWait::settleRows()` (the spec 315 wait, timeout and late checks: `OrderEncode::find()`), the jobs, `ForbeastOrders::send()`, and every `$o->update()`, `save()` and `refresh()`. `row_id` in the spec 315 wait is compared in PHP with the ticket's context, never in order_encodes. `OrderEncodeBacktest.php:72` only plucks macro_output_id for rows it finds by id. `OrderMissing` reads no order_encodes rows; its data comes from Q2.
- **Inserts, and writes that set these columns:** inserts add one entry to each index. Setting macro_output_id (`LiveOrder.php:58` and `:289`, `Upload.php:56` and `:113`, `Runner.php:65`, `ImportShadow.php:90`) changes MACRO only when the saved value changes. No code changes psid or run_id on an existing row.
- **Other tables with a macro_output_id column:** `TelesmsOrders` (its own table), `OrderEncodeTelesmsController`, and `NotesBuilder.php:118` (ai_checker_logs).

## Evidence per done-when item

1. **Every case has a passing test, except 2.3, which is the list above.** The red runs:
   - With no migration file, all 17 new tests failed, but only because the file was missing. That says little, so I ran them again with a migration that does nothing.
   - **Migration tests, with the empty migration:** 10 of 13 failed. That is all of 1.1, 1.3 and 1.4, and three 1.2 tests (halfway, shared columns, and the MySQL column check). The other three 1.2 tests passed because there the right result is to add nothing: an equal index with another name, and no table (SQLite and MySQL).
   - **Read tests, with the empty migration:** the plan test (2.2) failed on its first read: `SCAN order_encodes`. The 2.1 tests and the sheetDone plan test were **never red for a behaviour reason**. No query changed, so 2.1 records today's results, and SQLite already searched for sheetDone through `order_encodes_page_created`.
   - **One wrong expected value of mine:** for `Conversation::base()` I expected the shadow encode. The code has no mode filter there, so the newer import encode wins. The run with the empty migration showed this, so I corrected the test to match today's behaviour. No application code changed.
   - **After the first passing run,** I made the plan check stricter: it now checks the exact columns (with the first version of the second index, `hasNode` had to search both of its columns). All 4 read tests passed again (1,467 assertions).
   - **2.2 on SQLite 3.49.2, with the final indexes:** Q1 to Q4 search MACRO (`macro_output_id=?`). Q5 and Q6 search PSID (`psid=?`), and Q8 searches PSID (`psid=? AND rowid<?`). Q7 searches MACRO (`macro_output_id=? AND rowid<?`). None of these has a sort step. For Q9, SQLite picks `order_encodes_page_created` (`page=? AND created_at>?`) and sorts. **MySQL 8.0.42 picks other plans for some of them** (Evidence 7).
   - **What the 2.1 comparison covers:** the same method results, and the same rows in the same order when the captured SQL runs again without the indexes. For sheetDone it compares the true/false answers for five customers. The data has no encode created before the 2-day limit for those customers, so that limit isn't tested here.
2. **Test runs**, all at 000f095b, with no failures. Since nothing failed, I didn't run any test on the base commit. I didn't run the full suite.

   | Run | Result |
   |---|---|
   | `tests/Feature/OrderEncode`, the whole folder, with the 17 new tests | 1,473 tests, 6,587 assertions, OK (46 PHPUnit deprecation notices) |
   | `tests/Feature/NightRun`, the whole folder, with the night run and Astra tests | 386 tests, 6,469 assertions, OK (3 PHPUnit deprecation notices) |
   | `tests/Feature/PancakePsid`, the whole folder, with its Astra tests | 42 tests, 251 assertions, OK |
   | `tests/Feature/Orders/PlaceholderMixupsCommandTest` (mentions Astra) | 4 tests, 23 assertions, OK |
   | `tests/Feature/Chatblast`: ChatbotLiveJarvis, ChatbotLiveNetwork, ChatbotLiveSound, ChatbotLive, ChatbotPasteMap, ConditionSetRun, SweepFast and ResponseSpeed | 18 + 7 + 4 + 6 + 30 + 20 + 13 + 33 = 131 tests, OK |
   | `tests/Feature/OwnerPrivate/SummaryDaysTest` (names LiveOrder.php in a source check) | 8 tests, 83 assertions, OK |

   There is no separate test file for each of FlowEncode, FlowHook, Upload and OrderVars. Their tests are in the OrderEncode folder. Eleven of its files (EncodeMacro, EncodeOrderNode, EncodeWait, OrderEncodeFlow, UploadMacro, AdIdOnUpload, OrderMissing, FlowWebhook, Conversation, AddressLineAstra and SpotAstra) also ran together in a separate run: 231 tests, 1,096 assertions, OK. The 1,473 above already includes them. I found the Chatblast files by searching the tests for the class and table names. That search also found `Support/BaseResponseSpeed`, which is a helper and not a test. I didn't run the rest of the Chatblast folder.
3. **Statements, list, sizes and checks.** The statements and the list are above.
   - **Estimated size (calculated, not measured).** I used about 241,000 rows for the larger site: the rows the slow reads examined, not a row count. A MACRO entry is about 22 bytes (5-byte header, 1 null byte, two 8-byte numbers), and so is a PSID entry. Just after the build, that is **about 6 MB for each**. Inserts in random psid order can make PSID grow to about 8 MB. I don't have the smaller site's row count. If its rows are about the same size, its 0.9 GB means roughly 110,000 rows, so about 3 MB for each.
   - **Check after the release (read-only).** Use one MySQL session with a 15 s cap on SELECTs. The sample row comes from the newest 5,000 ids, and its values go into variables, so nothing prints them. Don't run `SHOW WARNINGS` after an EXPLAIN, because it can print the real values. Use plain EXPLAIN, not EXPLAIN ANALYZE, which runs the query.
     ```sql
     SET SESSION max_execution_time = 15000;
     SHOW INDEX FROM order_encodes;   -- both new names, Visible = YES, Sub_part = NULL; or an equal index with another name
     SELECT macro_output_id, psid, run_id, flow_id, page, id INTO @m, @p, @r, @f, @page, @id FROM order_encodes
       WHERE id > (SELECT MAX(id) FROM order_encodes) - 5000 AND mode = 'live' AND macro_output_id IS NOT NULL AND psid IS NOT NULL AND run_id IS NOT NULL
       ORDER BY id DESC LIMIT 1;
     SELECT @m IS NOT NULL AND @p IS NOT NULL AND @r IS NOT NULL AS sample_found;   -- must be 1
     SET @live = 'live', @done = 'done', @queued = 'queued', @node = 'n2', @since = NOW() - INTERVAL 2 DAY;
     -- Q1; run Q2 to Q9 the same way: PREPARE q FROM 'EXPLAIN <the SQL above>' (double each single quote inside it),
     -- then EXECUTE q USING the variables in the order of its ? marks.
     PREPARE q FROM 'EXPLAIN select * from `order_encodes` where `macro_output_id` = ? and `mode` = ? order by `id` desc limit 1';
     EXECUTE q USING @m, @live;
     DEALLOCATE PREPARE q;
     ```
     The variables are: Q2 `@m, @live, @done`; Q3 `@m, @live`; Q4 `@m, @live, @queued, @done`; Q5 `@live, @p, @r, @f, @node`; Q6 `@live, @p, @r, @f` (and `@node` for one step); Q7 `@m, @id`; Q8 `@live, @page, @p, @id`; Q9 `@live, @page, @p, @since`.
   - **What MySQL must show:**
     - **These checks must pass, but passing them is not enough:** Q7 and Q8 fail them on MySQL 8.0.42 with the present queries, so don't release before Ruling 9 is decided. Plans also depend on the data and the values, so one good plan doesn't prove there is no 1038.
     - Q1 to Q4: MACRO, type `ref`, few rows, usually "Backward index scan", and no "Using filesort".
     - Q5 and Q6: PSID, type `ref`. **Q6 must not show "Using filesort".** Q5 also has a first EXPLAIN row, "No tables used".
     - Q7: MACRO, type `ref` or `range`. **It must not show "Using filesort" or `index_merge`.**
     - Q8: PSID, type `ref` or `range`. **It must not show "Using filesort" or `index_merge`.** Q9: PSID in id order with no filesort, as on 8.0.42, or `order_encodes_page_created` with a filesort. Report a filesort, because Q9 selects `input`. Also run EXPLAIN for LiveFeed: it sorts, so use its fixed query once there is one.
     - **Not expected:** `key = PRIMARY` or `type = ALL` on any of them.
     - Using the newest row favours a backward primary key walk, which would find it at once. The plan is still picked from the estimated row counts, so this check is useful. Also run Q1 to Q4 with a real macro_output row id that has no encode, without printing it: that was the slow case.
4. **Stories and files.** qa/stories.md has the S-335 slice. At the commit that adds this result, `git diff 30efeeca --stat` shows one migration, no application file and no unrelated file:
   ```
    .../2026_11_30_335000_add_lookup_indexes_to_order_encodes_table.php   |  98 ++++++++++
    docs/specs/335-order-encodes-index.md                                 |  50 +++++
    docs/specs/335-order-encodes-index.result.md                          | 208 ++++++++++++++++++++
    qa/stories.md                                                         |  17 ++
    tests/Feature/OrderEncode/OrderEncodeTestCase.php                     |   1 +
    tests/Feature/OrderEncode/OrderEncodesIndexMigrationTest.php          | 324 ++++++++++++++++++++++++++++++++
    tests/Feature/OrderEncode/OrderEncodesReadsTest.php                   | 273 +++++++++++++++++++++++++++
    7 files changed, 971 insertions(+)
   ```
5. **The branch** is pushed to origin. The final commit is the one that adds this result, so its hash can't be written in this file. The hash is in the handover. The code and tests are final at 000f095b; that commit adds only this file and the stories. **Added later:** ac074451 changes only `OrderEncodesReadsTest.php`, and the commit after it changes only this file (see item 6). Amendment 335-1 is 7646b344 (code and tests) plus the docs commit after it (item 7). The stat in item 4 is from before all of these. Runs and counts in items 1, 2 and 6 are from the first version of the second index.
6. **What the tests check on each site (added later, ac074451).** Incepxion doesn't have spec 315, so on its release branch (16106bd7) two tests in `OrderEncodesReadsTest` didn't pass. One called `FlowEncode::inFlight()`, which isn't there (an error), and the other expected order_missing (a failure). I got the same two results on that commit before changing anything. `FlowHook`, `Upload` and `Conversation` are the same on both sites. Only `OrderVars` and `FlowEncode` differ.

   | | Likha (with spec 315) | Incepxion (16106bd7, without it) |
   |---|---|---|
   | Order variables (Q1, Q2), 4 cases | order_hold_reason, order_missing and order_encode_state, with the same values as before | order_hold_reason and order_encode_state, with the same values as on Likha. The code gives no order_missing. Q2 runs in `OrderVars::holdReason()` instead of `basis()`. |
   | Encode queued or running (Q4) | `inFlight()`, 2 cases (the exact encode, or none), and `busy()`, 3 cases | `busy()`, 3 cases. Replies wait for it there: `FlowEncode::start()` calls it directly, and it runs Q4 itself. It returns only true or false, so there is no encode to compare. |
   | `orderFor()` 4 cases, `hasNode()` 7, `ofRun()` 6, `Conversation::build()` 4 | all | all, with the same expected values |
   | Total in the list | 30 cases (29 before) | 28 cases |
   | `sheetDone()` (its own two tests) and the 13 migration tests | all | all |

   - **Every case in the list** gets the same checks on both sites: the expected result, the same rows with and without the indexes, the number of reads, the index and columns searched, and no sort step where the index gives the id order. No test is skipped.
   - **Nothing on Likha was removed or loosened.** The new case is `busy()` on a row with finished encodes and encodes in other modes, where the answer must be false. Both sites run it. On Incepxion it covers the row that Likha also checks with `inFlight()`.
   - **How the test chooses:** it looks for order_missing in `OrderVars::NAMES`, and for `inFlight()` with `method_exists`. It also requires order_missing exactly when the `OrderMissing` class exists, and `inFlight()` exactly when `EncodeWait` exists. So on Likha, if one is removed while its class stays, the tests fail. They can't notice if both are removed together. I didn't test this by removing code.
   - **Runs at ac074451's version of the test,** with no failures:

     | Run | Likha | Incepxion |
     |---|---|---|
     | `OrderEncodesReadsTest` | 4 tests, 1,481 assertions, OK | 4 tests, 1,469 assertions, OK (before the change: 1 error and 1 failure) |
     | `OrderEncodesIndexMigrationTest` | 13 tests, 44 assertions, OK | 13 tests, 44 assertions, OK |
     | `tests/Feature/OrderEncode`, the whole folder | 1,473 tests, 6,601 assertions, OK (46 PHPUnit deprecation notices) | not run with this change |

     Likha's read tests have 14 more assertions than before (1,467): 8 for the two new presence checks and 6 for the new case. Incepxion has 12 fewer than Likha, for the two `inFlight()` cases. For the Incepxion runs, I copied only this test file over its copy on 16106bd7, then restored it. I didn't run the full suite on either site, or repeat the other runs in item 2, because only this test file changed.
7. **Amendment 335-1 (7646b344): the second index is now `(psid)`, and it does not fix Q8 on MySQL 8.0.42.**
   - **Red first:** with the tests changed and the migration not yet changed, 10 of the 13 migration tests did not pass (9 failures, 1 error). One of the 4 read tests (2.2) failed at its first psid read, Q5, which still used `(psid, run_id)`. The test stops there, so its Q6 and Q8 checks were not shown red.
   - **SQLite 3.49.2, with the new index:** Q5 and Q6 search `order_encodes_psid (psid=?)`, and Q8 searches `order_encodes_psid (psid=? AND rowid<?)`. None of them sorts. Q9 and LiveFeed use `order_encodes_page_created (page=? AND created_at>?)` with a temp B-tree sort. Q9 selects the JSON column `input`. LiveFeed selects one value extracted from `input`. The last two plans come from a separate script on an empty table with the real migrations. **SQLite does not show the MySQL problem below.**
   - **Tests at 7646b344, with no failures:**

     | Run | Likha | Incepxion (16106bd7 with the changed migration and both 335 test files) |
     |---|---|---|
     | `OrderEncodesReadsTest` | 4 tests, 1,485 assertions | 4 tests, 1,473 assertions |
     | `OrderEncodesIndexMigrationTest` | 13 tests, 44 assertions | 13 tests, 44 assertions |
     | `tests/Feature/OrderEncode`, the whole folder | 1,473 tests, 6,605 assertions (46 PHPUnit deprecation notices) | not run |

     The folder ran before two comments were corrected (one in the migration, one in the read test). The 335 tests ran again on both sites after that. The four more assertions on each site are the no-sort checks for Q8's four cases. The Incepxion files were restored after each run.

   **The MySQL check.** A throwaway MySQL 8.0.42 on 127.0.0.1 only, with `sort_buffer_size` = 262144, a 128 MB buffer pool and otherwise almost all default settings (binary log and doublewrite off). **Production runs 8.4, which was not tested.** There were 20,000 made-up rows with about 10 KB of JSON each (4,000 customers, 10 pages), plus one customer with 30 rows whose `input` is 107 to 300 KB. 15 of those 30 rows share one macro_output_id. The table was about 412 MB. The order_encodes table came from the real migrations, and ANALYZE TABLE ran after each change of indexes. The SQL is the list above, run with bindings through Laravel's MySQL connection, not through the app's own methods. Each query ran 3 times, and the times are averages from one computer. They don't predict production times. Every query that worked gave the same rows as without the new indexes.

   | Query | A: no new index | B: `(macro_output_id)` + `(psid, run_id)` | C: `(macro_output_id)` + `(psid)` |
   |---|---|---|---|
   | Q8, heavy customer | PRIMARY backwards, no sort, 1.9 ms | `ref` on (psid, run_id), filesort, **error 1038** | **`index_merge`: intersect(`order_encodes_psid`, PRIMARY), filesort, error 1038** |
   | Q8, usual customer | PRIMARY backwards, 6.8 ms | filesort, 0.8 ms | the same intersect and filesort, 0.7 ms |
   | Q8, customer with no order | PRIMARY backwards, 4,459 ms | filesort, 0.4 ms | `range` on (psid), no sort, 0.5 ms |
   | Q8, heavy customer on another page | PRIMARY backwards, 4,532 ms | filesort, 1.2 ms | intersect and filesort, 4.3 ms (no row matches, so nothing is sorted) |
   | Q6, heavy customer: any step / one step / another run | PRIMARY backwards, 37 / 11 / 3,762 ms | `ref` on both columns, no sort, 0.7 / 0.6 / 0.4 ms | `ref` on (psid), no sort, 0.8 / 0.7 / 1.2 ms |
   | Q6, customer with no order | PRIMARY backwards, 3,368 ms | no sort, 0.4 ms | no sort, 0.5 ms |
   | Q9, heavy customer | PRIMARY backwards, 52 ms | filesort, **error 1038** | `ref` on (psid), no sort, 6.1 ms |
   | Q9, usual customer / no order | PRIMARY backwards, 798 / 774 ms | filesort, 0.4 / 0.5 ms | no sort, 0.5 / 0.3 ms |
   | Q7, macro row with 15 heavy encodes | PRIMARY backwards, no sort, 3,348 ms | **`index_merge`: intersect(`order_encodes_macro_output_id`, PRIMARY), filesort, error 1038** | **the same: error 1038** |
   | Q7, macro row with no encode | PRIMARY backwards, 3,456 ms | `range` on (macro_output_id), no sort, 0.4 ms | the same, 0.3 ms |
   | LiveFeed, heavy and usual customer | `order_encodes_page_created`, temporary table and filesort, 6.8 ms | (psid, run_id), filesort, **error 1038** | (psid), filesort, **error 1038** |

   - **The other queries with the final indexes (C):** Q1 to Q4 use `ref` on `order_encodes_macro_output_id` with no sort, in at most 1.7 ms. Without an encode, they took 3,286 to 3,488 ms with no new index. Q5 uses `ref` on `order_encodes_psid`, in at most 0.9 ms (540 to 749 ms with no new index). The duplicate check keeps its PRIMARY range plan in all three setups, with no sort (2,829 to 3,001 ms). Astra's `lineInput()` uses `ref` on `order_encodes_macro_output_id` with no sort (0.7 ms). The final compare chunk keeps PRIMARY, with no sort.
   - **Why Q7 and Q8 still sort:** both also have `id < ?`. MySQL reads that as a range on PRIMARY, intersects it with the new index and then sorts whole rows. Ending the index with the id does not stop that.
   - **When Q8 fails:** when a matching row does not fit the 256 KB sort buffer. With lower id limits, so that only smaller rows matched, Q8 still worked when the largest matching `input` was 260,145 bytes. From 266,811 bytes up it failed every time. The limit is on the whole selected row, not just `input`, and it can be different on production. It isn't about the average row (about 13 KB): **one row of about that size is enough**. The same limits were not tested for Q7, Q9 or LiveFeed.
   - **With no new index, forcing `order_encodes_page_created` on Q8 also gave 1038.** MySQL did not choose that plan by itself.
   - **What was tried against it, on C with the heavy rows (SQL on the throwaway server only; no product code changed):**

     | Try | Q8 | Q7 |
     |---|---|---|
     | Read only the id, with the same conditions and order | intersect and filesort of ids only, works, 0.9 ms | `range` on (macro_output_id), no sort, works, 0.2 ms |
     | `FORCE INDEX` with the query's own index | `range` on (psid), no sort, works | `range` on (macro_output_id), no sort, works |
     | `index_merge_intersection=off` for the session | `range` on (psid), no sort, works | `range` on (macro_output_id), no sort, works |
     | `NO_INDEX_MERGE` hint | back to PRIMARY, 1.2 ms | back to PRIMARY, **3,824 ms**: not a fix |

     These ran once each. Loading the full rows afterwards by id was not run. LiveFeed and a larger `sort_buffer_size` were not tried.
   - **The real migration on MySQL 8.0.42:** `up()` took 0.56 s in all. The statement times were 295 ms for `(macro_output_id)` and 263 ms for `(psid)`. These don't predict production's build time or lock waits: nothing else was using the table. `lock_wait_timeout` was back at 31536000 afterwards. A second `up()` built nothing. `down()` removed only our two names and left an extra `order_encodes_psid_run_id (psid, run_id)`. With that index still there, `up()` built `order_encodes_psid` too. For these 20,030 rows, MySQL's statistics gave 0.4 MB for `(macro_output_id)`, 0.5 MB for `(psid)` and 1.5 MB for `(psid, run_id)`.
   - **Cleanup:** the server's data was in this worktree's ignored `storage/framework/testing` (624 MB). The server was shut down normally, its process ended, port 33935 is closed and only its folder was deleted. No other MySQL was used.

## Story changes

Added to qa/stories.md: slice 335, with S-335.1.1 to 1.4 and S-335.2.1 to 2.3. Case 2.3 is not automated; it points to the list above. No older story changed. Amendment 335-1 updated the S-335 cases to `(psid)`, and they say that the MySQL sort problem is open.

## Rulings

1. **There are two more reply-path reads than the spec names.** `Conversation` (Q7 and Q8) runs during Upload to macro, and `FlowHook::sheetDone()` (Q9) runs during Encode order. Both are in the tests. The indexes can serve Q7 and Q8, and Q9 already had one. I took that to mean that the design didn't need to change, but on MySQL 8.0.42 Q7 and Q8 sort full rows (Ruling 9). The spec's `OrderVars::holdReason()` is really `OrderVars::basis()`. `FlowEncode::holdReason()` reads no table.
2. **Q8 and its sort: the risk was real.** With the first version of the second index, MySQL 8.0.42 sorted full rows and failed with error 1038 on large rows. With `(psid)` it still does, in another way, and so does Q7 with the first index (Evidence 7, Rulings 8 and 9). `Conversation::build()` and `base()` have no try/catch, so in an upload the error would send the flow to the step's `failed` port. What the encode job does with it wasn't checked. The largest rows on the live sites are still not measured.
3. **The plans of some queries outside the reply path can change.** The duplicate check can now use MACRO for `macro_output_id IS NULL`. If many rows have no macro_output_id, that could be slower than its present plan. It also has a limit of 500 and no ORDER BY, so a different plan could return a different 500 when more than 500 rows match. With MACRO the rows come in id order, like a primary key walk, so I don't expect that. In the MySQL 8.0.42 test, the duplicate check kept its plan, but LiveFeed switched to PSID and failed with error 1038 (Ruling 9). `supersede()` could use MACRO, and its locks would then be on that index. I changed none of these, as the spec says. Run EXPLAIN on them before the release, the duplicate check first.
4. **If a build fails, the migration fails.** It isn't recorded as done, so running it again builds what is missing. If it caught the error, the index would never be built. The site doesn't need the indexes to work.
5. **A different index that already has one of our names is not handled.** MySQL would refuse to create ours ("Duplicate key name"), and the migration would fail with that error. `down()` goes by name, so it would drop that index. I found no such index in the migrations. The SHOW INDEX check before the release would show one.
6. **The comparison is by column list only.** It doesn't look at descending order on MySQL, or at partial indexes on SQLite and Postgres. No migration creates one of those on order_encodes.
7. **The test base now runs the migration** (one line in `OrderEncodeTestCase`), so those tests have the same indexes production will have.
8. **Amendment 335-1**, word for word. Its claim that `(psid)` avoids the sort in Q8 did not hold on MySQL 8.0.42 (Evidence 7 and Ruling 9).

   > Amendment 335-1 (urgent: the release is waiting for this). In C:\mira\mira\projects\likha-wt335 (at 2991807a), change the second index from `(psid, run_id)` to `(psid)`, and name it `order_encodes_psid`. Save this amendment word for word under Rulings in the result, without naming anyone.
   >
   > **Why:** the live databases have `sort_buffer_size` = 256 KB, and order_encodes rows average about 13 KB, with large JSON columns. `Conversation::build()` (Q8), which runs in every live encode with a customer and in Upload to macro, selects every column with `psid = ? AND page = ? AND mode = 'live' AND id < ? ORDER BY id DESC LIMIT 1`. Both live sites read it today through PRIMARY backwards, with no sort. With `(psid, run_id)`, run_id comes between psid and id, so MySQL may choose that index and sort whole rows with their JSON. That could fail with error 1038. In InnoDB, `(psid)` also ends with the primary key, so rows for an equal psid are already in id order. A customer has few rows, so Q5, Q6 and Q9 can find theirs by psid and then filter the rest. The two indexes were never released, so no production migration needs changing.
   >
   > **Do:**
   > 1. Change the migration (same file name) so its second index is `(psid)` / `order_encodes_psid`, and `down()` removes only the two names it creates. Keep everything else: the column-based check, INPLACE, LOCK=NONE, the 10 s lock wait and restoring it. An existing `(psid, run_id)` index doesn't count as equal to `(psid)`.
   > 2. Change the tests first and show them red. On SQLite, Q5, Q6 and Q8 must search by `psid` through `order_encodes_psid`, and **Q6 and Q8 must have no sort step**. For Q9 and LiveFeed, report the index and any sort, and whether they select JSON columns. If a read that a reply or an encode waits for could now sort full rows through one of our indexes when it doesn't today, report it at once. Don't change product code. The results must still be the same with and without the indexes.
   > 3. **Check it on MySQL if that takes 10 minutes or less:** use a throwaway server from an installed version (no downloads), on 127.0.0.1 only and its own free port, with its data in this worktree's ignored storage/framework/testing (under 1 GB) and made-up rows only. Set `sort_buffer_size` to 262144. Use at least 20,000 rows with JSON columns of about 10 KB, plus one customer with 30 rows whose JSON is 100-300 KB each. Update the statistics with ANALYZE TABLE. Compare no new indexes, `(macro_output_id)` with `(psid, run_id)`, and `(macro_output_id)` with `(psid)`. For Q8, Q6 and Q9, give the plan, whether it ran, any error 1038, and the time. Also check Q1-Q5, Q7 and the duplicate check with the final indexes. Build the final ones with the real migration if you can, and report the build time, which doesn't predict production's. Never touch any other MySQL. Shut down only your own server, delete only its data folder, and confirm that the port is closed. If there's no MySQL, or a check blocks it, skip this step and report it.
   > 4. Update the result (SQL, plans, rulings, merge danger, "Not verified") and the S-335 stories, so that nothing still describes `(psid, run_id)` as the final index. Make the read-only checks after release expect no "Using filesort" for Q6 and Q8.
   > 5. Run the 335 tests and tests/Feature/OrderEncode on Likha. On Incepxion, use C:\mira\mira\projects\likha-incx-rel-b3 (16106bd7) again: copy over only the changed migration and 335 test files, run the 335 tests, then restore those files with `git checkout --` and confirm a clean status at 16106bd7. **Don't use likha-rel-b4 or likha-incx-rel-b4:** tests are running there.
   >
   > Commit (plain messages, no attribution lines) and push only fix/335-order-encodes-index. Use one commit for the code and tests, and one for the docs. Run one thing at a time. If a permission check denies a command, stop that part and report its exact text. Never get the same result another way.
   >
   > **Report:** the commits, `git diff 2991807a --stat`, the plans and results (with or without 1038), the test counts on both sites, confirmation that the Incepxion folder is clean, and anything not verified. Leave nothing running.

9. **Open: do not release these two indexes with the present queries.** On MySQL 8.0.42, with rows too large for the sort buffer:
   - **Q8** (`Conversation::build()`) fails with 1038 with either version of the second index. Replies wait for it in Upload to macro, and encodes wait for it too.
   - **Q7** (`Conversation::base()`) fails with 1038 because of `(macro_output_id)`, the first index, so changing the second one can't fix it. Replies wait for it in Upload to macro's Update on an open row, and so do encodes of linked orders.
   - **LiveFeed** fails with 1038 with either version. Today it sorts too, but through `order_encodes_page_created`, and that worked. It's a screen, so no reply or encode waits for it. `LiveFeed.php` has no try/catch, and its callers weren't checked.

   None of the three failed on the test data with no new index. They may still work on the live data if no matching row is large enough. That depends on the largest rows, which haven't been measured, and they can grow. **Nothing was changed in the app, as the amendment says.** It needs a decision:
   - **Suggested: change Q7 and Q8 to read only the ids in order, then load the rows by id** (in PHP order for Q7, so no new sort of full rows is needed). The id reads worked in the test. It needs no server setting and no index name in the code. LiveFeed needs its own fix and test, because it wasn't part of these tries.
   - `FORCE INDEX` on Q7 and Q8 worked too. But MySQL refuses such a query when the index is missing or has another name, so the code would depend on the migration.
   - `index_merge_intersection=off` worked for Q7 and Q8, but it changes the plans of other queries in the same session (or on the whole server). It wouldn't help LiveFeed, whose plan has no intersection.

   Whichever is chosen, run it on MySQL 8.4 with rows larger than the sort buffer before any release.

10. **Amendment 335-2**, word for word. It answers Ruling 9.

    > Amendment 335-2. Good catch: 335 is on hold and won't be released as it is. Continue in C:\mira\mira\projects\likha-wt335 (at 65a951d1). Save this amendment word for word under Rulings, without naming anyone. This changes the spec's "no query change" rule **only for the reads listed below**. Keep every other rule.
    >
    > **Fix:** use your suggestion. Make each affected read in two steps: first get only the ids (so any sort works on small values), then load those rows by primary key without any ORDER BY or sort in SQL, and put them in id order in PHP. Don't use FORCE INDEX, a session setting, or a larger sort buffer.
    >
    > 1. **Q8, `Conversation::build()`:** get the newest earlier id with the same conditions, then load that row with find(). Return the same row and fields as today. If the row is deleted between the two steps, act as if there were no earlier order. Say whether the old code had a similar gap.
    > 2. **Q7, `Conversation::base()`:** get up to 20 ids in the same order, then load the rows by id and put them in that order before the same `input.fields` check. Keep memory use about the same or lower. If you can stop at the first matching row without loading all 20, do that only if it keeps the result and the code stays simple (for example, small chunks).
    > 3. **LiveFeed `amounts()`:** the same kind of fix, with the same results, output order and ties. Don't add one query per row. Use bounded chunks for `IN` lists. Keep the JSON value that it selects out of the sort.
    > 4. **Look for every other order_encodes read that could now use one of the new indexes and sort rows that include JSON or other large columns** (including AddressQuestion, supersede(), newer(), NotesBuilder, the final report, Q9, and Incepxion's code). For each, give file:line, whether a reply, an encode or only a screen uses it, its MySQL plan with and without the new indexes, and whether it can give error 1038. Fix only those that can newly fail because of these indexes, in the same way. If you would have to change more than 4 product files, stop and report the list before building.
    > 5. **Don't change the two indexes:** `(macro_output_id)` and `(psid)`.
    >
    > **Tests**
    > - Red first. For each changed read, compare it with a tests-only copy of the old read on seeded data: no match, one match, several, ties where they can happen, deleted rows, other modes, pages and psids, null fields, and missing JSON. The results must be identical. Check the SQL: the step that sorts must select only small columns (ids and sort columns), and the step that loads rows has no ORDER BY. Check the number of queries, too: a fixed number, not one per row (apart from bounded chunks).
    > - Run the tests on Likha. On Incepxion, use the same copy-and-restore method in likha-incx-rel-b3 (16106bd7). Every product file you copy must apply to its code: **check each file's differences between the two sites first. If Likha's version can't simply be copied over, use the cherry-pick in a new throwaway worktree of your own at 6ae5949b instead, and remove that worktree at the end.** Don't use the b4 folders. Say exactly what each site was tested with.
    > - **On MySQL** (your same throwaway setup, 256 KB sort buffer): run the real app methods, not only the SQL, for Q7, Q8, LiveFeed and anything else you fix. Use rows of 300 KB and 1 MB, and compare with no new indexes, then with both final indexes. They must return the same results without 1038. Report the plans and times: average, maximum, and how many took over 10, 30 and 60 s, never a median. Include the size boundary and an everyday customer. Use a MySQL 8.4 only if it's already installed here (no downloads). Otherwise, write "not verified on 8.4". Only touch your own server and delete only its own folder.
    >
    > **Update** the result, stories, merge danger and release notes:
    > - **The code must be live on every process before the indexes are built.** Old code with the new indexes can fail with 1038.
    > - **Likha:** deploy the code first, check that every worker was restarted, then run only this migration by hand.
    > - **Incepxion's hook would run the migration during the deploy:** after the checkout, while the workers it stops are stopped, and while others may still run old code. Read it as data only (what we know: lines 51-58 pause Horizon and stop chatbot-ai, botcake-send and botcake-reply; line 62 checks out the code; line 71 migrates; lines 77-78 resume the workers). List which processes could still run old code at that point (php-fpm, encode, Astra, sequence-send, default workers). Propose the safest two-release order: release 1 has only the query changes, and release 2, after a restart check, adds only the migration. Set up your commits so that they can be released separately that way: one commit with the query changes and their tests (it must work without the indexes), and the migration in its own commits. If the migration commits come first in history, say exactly which commits to pick for each release, and test release 1 without the migration.
    > - **Reverting:** drop the indexes **before** reverting the code.
    >
    > Commit and push only fix/335-order-encodes-index. Plain messages, no attribution lines. If a permission check denies a command, stop that part and report its exact text. Never get the same result another way.
    >
    > **Report:** the commits and their release order, `git diff 65a951d1 --stat`, the full list from item 4, the results on both sites and on MySQL (including whether any 1038 is left), what isn't verified, and confirmation of the clean-up. Leave nothing running.

## Merge danger

**Do not release this before Ruling 9 is decided.** With the indexes in place, uploads, encodes and the live screen can fail with error 1038 on large rows. Creating the indexes is enough for that: no app code needs to change. The steps below are for after the queries are fixed and checked on MySQL 8.4. If the indexes are already there and 1038 appears, dropping them (see "Indexes only") takes those plans away, but the slow reads come back.

**What the build does to the live table.** Each CREATE INDEX needs an exclusive metadata lock twice, briefly: once at the start and once at the end. Between them it reads the whole table, and normal reads, inserts, updates and deletes go on. MySQL keeps those writes in a log and applies them to the new index before it finishes.
- **Lock times.** The migration waits at most 10 s for each metadata lock. With two indexes, that is up to four separate waits. While it waits, new order_encodes queries line up behind it, including those that replies wait for, so each wait can stall them for up to 10 s. **The 10 s limits the wait, not how long the lock is held once granted.** The start should be very short. The end also applies the last logged writes, which should be short at normal write rates, but there is no fixed limit. Writes are allowed during the main part of the build.
- **How long the build takes: not measured.** It depends on the disk, the cache and the load. Each index needs its own read of the table. The 2.8 to 4.1 s reads in the slow log are only a rough guide, because a build can need more disk reads than they did and also sorts and writes the index. Expect extra disk and CPU use, and slower queries, while it runs.
- **If it can't get a lock in time** (error 1205), the migration stops. If that happens at the start, nothing is built. If it happens at the end, MySQL removes that unfinished index. If the first index was already finished, it stays. The old lock wait is put back, and the site goes on without the missing index, with the same slow reads as today.
- **If there are too many writes during the build** for `innodb_online_alter_log_max_size` (128 MB by default), or the disk or temp space runs out, the build fails and MySQL removes the unfinished index.
- **If the build is killed or the server stops,** MySQL undoes the unfinished build, but undoing it or recovering after a crash can take time. If only the PHP process dies, MySQL may keep building: **check the process list for a running CREATE INDEX before you run the migration again.** When nothing is running, check SHOW INDEX, then run it again. It adds only what is missing.

**Before either release.**
- Pick a quiet hour: no imports, and no backup or other ALTER on this table.
- Check the free space on both the data disk and the MySQL temp disk (`innodb_tmpdir`, or `tmpdir` when that is empty). The indexes should be only a few MB each, but leave plenty of room for sort files, the write log and redo. 1 GB free on each disk is a careful minimum, not a measured need.
- Look for long transactions and for metadata locks on order_encodes, without printing query text: in `information_schema.INNODB_TRX`, select only `trx_started` and `trx_mysql_thread_id`; in `performance_schema.metadata_locks`, filter by OBJECT_SCHEMA and OBJECT_NAME. A transaction that has only read the table can also block the build. A `mysqldump --single-transaction` can do that too. If there is one, wait; don't kill it just for this.
- Run SHOW INDEX, to look for equal indexes, or different ones with our names. Then EXPLAIN Q1 to Q9, the duplicate check and the LiveFeed query on production-size data, as the working rules require. Q6, Q7 and Q8 must not show "Using filesort", and Q7 and Q8 must not show `index_merge`. Find the largest rows too, in small id ranges with the 15 s cap, and compare them with `sort_buffer_size`. An EXPLAIN shows the plan but never the 1038 error itself.

**The site whose deploy runs migrations.** Releasing this branch there **starts building both indexes at once**, so do all the checks above before pushing to its main branch. If the migration fails, the `migrate` command stops with an error, and any later migration waiting in the same run doesn't run either. The repository doesn't contain that site's deploy script, so I couldn't check whether a failed migration also skips later deploy steps such as the cache refresh and worker restart. **Read that script before the release.** If it fails, check that the new code, the caches and the workers are in a good state before anything else. Then check SHOW INDEX and the process list, fix the cause, and run the migration again in a quiet hour.

**The other site (by hand).** Release the code first; it works without the indexes. Do the checks above in a quiet hour, then run only this migration: `php artisan migrate --path=database/migrations/2026_11_30_335000_add_lookup_indexes_to_order_encodes_table.php --force`. Don't kill it halfway. Afterwards, check that `php artisan migrate:status` shows it as Ran, then do the SHOW INDEX and EXPLAIN checks. A later full `migrate` won't run it again.

**Reverting the code and the migration separately.**
- **Code only:** revert 7646b344 first, then ac074451, then 000f095b (reverting 7646b344 alone brings back `(psid, run_id)`, so never release that state). No application code changes back, because none changed. The migration file and its tests go, but the indexes and the row in `migrations` stay, and both are harmless. To keep the new tests consistent, revert 121c86c0 as well: its tests need that migration file. If the migration hasn't run on a site yet, the revert also stops it from running there later.
- **Indexes only:** while the file is still there, find its batch number in `php artisan migrate:status`. In a quiet hour, after the same lock checks, run `php artisan migrate:rollback --path=database/migrations/2026_11_30_335000_add_lookup_indexes_to_order_encodes_table.php --batch=<that number> --force`. Keep `--path`: other migrations may be in the same batch. With it, they show "Migration not found" and are left alone. Don't use a plain `migrate:rollback`. It drops only indexes with our names, so an equal index made earlier by hand stays. Each drop can wait up to 10 s for its lock, and new queries line up behind it as they do for a build. The slow reads come back afterwards. **The next `migrate` builds the indexes again as long as the file is there**, so on the site whose deploy runs migrations, the next deploy would rebuild them.
- **Both:** roll back the indexes first, then revert the code before that site's next deploy. If the file is already gone, put it back to run its rollback. Otherwise, the owner must approve dropping the indexes by hand and removing only this migration's row from `migrations`.

**Caches, queued jobs and data.** Neither a release nor a revert changes any cached value, job payload or row in order_encodes. Jobs queued before or after use the same code and work with or without the indexes. The migration itself doesn't clear a cache or restart a worker, though a deploy script might. Each insert, and each change to an indexed value, has a little more index work to do.

**Incepxion cherry-pick.** Pick 121c86c0, 000f095b, ac074451 and then 7646b344, in that order, but don't release them before Ruling 9 is decided. ac074451 changes only `OrderEncodesReadsTest.php`. 7646b344 changes the migration and both 335 test files. I copied those three files to Incepxion to test them but didn't try the cherry-pick itself. Together they touch four files: the migration, `OrderEncodesIndexMigrationTest.php`, `OrderEncodesReadsTest.php`, and one line of `OrderEncodeTestCase.php`, which can conflict if its migration list is different there. The docs commits and the stories are optional; `qa/stories.md` conflicts if other slices were added at its end. With ac074451, the read tests pass with or without spec 315 (Evidence 6). If Incepxion gets spec 315 later, the tests start checking order_missing and `inFlight()` there without another change. Nothing in the files depends on the site's name or settings. The file and line list for S-335.2.3 is Likha's. For Incepxion, I only compared the five classes behind the tested reads, not the rest of that list.

**Check after the release (read-only):** the SHOW INDEX and EXPLAIN steps in Evidence 3. Then compare the slow query log with a similar busy time before the release, matching these query shapes without printing their values. They should no longer show about 241,000 rows examined.

**Not verified:**
- **MySQL 8.4** (what production runs), MariaDB and Postgres: nothing ran on them. The MySQL 8.0.42 check used made-up data, no other load, SQL from the list instead of the app's methods, and only the cases in Evidence 7. Production lock waits and build times were not measured. The migration tests use a fake MySQL connection.
- The largest order_encodes rows on both live sites, and whether Q7, Q8 or LiveFeed would fail there. On MySQL, the list's other queries (`AddressQuestion`, `supersede()`, `newer()`, `NotesBuilder` and the `/order-encode/final` report) were not run.
- Any fix for Q7, Q8 or LiveFeed, apart from the one-off SQL tries in Evidence 7. How the encode job and the live screen handle error 1038.
- The duplicate check's plan on production data.
- The smaller site's row count, both sites' disk space and MySQL settings, and the deploy script's behaviour when a migration fails.
- Incepxion's code outside `OrderVars`, `FlowEncode`, `FlowHook`, `Upload` and `Conversation`.
- The full suite, and whether the slow log's reads are really these queries.
