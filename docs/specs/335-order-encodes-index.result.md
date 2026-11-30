# 335 - result

**Status:** built and tested on SQLite. Nothing has been deployed, and nothing has run on MySQL. The production EXPLAINs are still to be done (see Evidence 3).
**Date:** 2026-11-30
**Branch:** `fix/335-order-encodes-index` (cut from 30efeeca)

## Plan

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

Commits: 9b500214 (spec and empty result), 3d806d81 (plan), 121c86c0 (red tests), 000f095b (the migration, one line in the test base, and the test fixes below), then this result and the stories.

- **The migration**, `database/migrations/2026_11_30_335000_add_lookup_indexes_to_order_encodes_table.php`, adds `order_encodes_macro_output_id (macro_output_id)` and `order_encodes_psid_run_id (psid, run_id)`. It looks for each index by its whole column list. On MySQL and MariaDB, an index on a column prefix, an invisible (or ignored) one and one that is not BTREE do not count as equal. SQLite and Postgres use the schema builder.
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
CREATE INDEX order_encodes_psid_run_id ON order_encodes (psid, run_id) ALGORITHM=INPLACE LOCK=NONE;
SET SESSION lock_wait_timeout = <the old value>;   -- in a finally: after success and after failure
```
`down()` has the same wrapper. Each drop runs only when an index with that name exists:
```sql
ALTER TABLE order_encodes DROP INDEX order_encodes_macro_output_id, ALGORITHM=INPLACE, LOCK=NONE;
ALTER TABLE order_encodes DROP INDEX order_encodes_psid_run_id, ALGORITHM=INPLACE, LOCK=NONE;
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
"MACRO" is `order_encodes_macro_output_id` and "RUN" is `order_encodes_psid_run_id`. The index is the one the query can use. SQLite plans were checked only for the rows marked "yes", and MySQL plans for none of them. Paths are under `app/`.

| File:line | What | Filter | Index | Does a reply wait? |
|---|---|---|---|---|
| `Services/OrderEncode/OrderVars.php:36` | `read()`, latest encode (Q1) | macro_output_id, mode; newest id | MACRO, id order | yes, when the flow uses an order variable. After the spec 315 wait, `EncodeWait::resumed()` clears the variables, so they are read again |
| `Services/OrderEncode/OrderVars.php:86` | `basis()`: hold reason and spec 315 order_missing (Q2) | macro_output_id, mode, status, outputs | MACRO, id order | yes, unless the row is final |
| `Services/OrderEncode/FlowEncode.php:85` | `orderFor()` (Q3) | macro_output_id, mode, input->fields | MACRO, id order | yes: Encode order without an upload in the run, with or without the spec 315 wait |
| `Services/OrderEncode/FlowEncode.php:109` | `inFlight()`, `busy()` (Q4). It also picks the encode that the spec 315 wait waits for | macro_output_id, mode, status | MACRO, id order | yes |
| `Services/OrderEncode/FlowHook.php:73` | `hasNode()` (Q5) | psid, run_id, mode, flow_id, input->node | RUN | yes: the Encode order step that queues a new order (`FlowEngine`, `encode_order`) |
| `Services/OrderEncode/Upload.php:83` | `ofRun()` (Q6): Upload to macro, Encode order, and the webhook step (`FlowWebhook.php:71`) | psid, run_id, mode, flow_id, input, macro_output_id not null | RUN, id order | yes |
| `Services/OrderEncode/Conversation.php:43` | `base()` (Q7) | macro_output_id, id < ? | MACRO (and the id) | yes: Upload to macro, Update, on an open row. Also the encode job of Encode order |
| `Services/OrderEncode/Conversation.php:22` | `build()`, previous order (Q8) | psid, page, mode, id < ? | RUN (psid prefix), then a sort | yes: Upload to macro. Also the encode job of Encode order |
| `Services/OrderEncode/FlowHook.php:91` | `sheetDone()` (Q9) | psid, page, mode, created_at | RUN (psid prefix) or the existing `order_encodes_page_created`, then a sort | yes: the Encode order step that also writes to the sheet |
| `Services/OrderEncode/Duplicates.php:79` | `encodeRows()`, R5 duplicate check | macro_output_id IS NULL, id, status, outputs, psid/page in an OR, created_at | MACRO could serve the IS NULL; the psid OR cannot use RUN. **The plan can change** (see Rulings) | not directly: it is in the encode job, but a flow with the spec 315 wait waits for that job. Not changed (out of scope) |
| `Services/AstraEncoder.php:432` | `lineInput()` (spec 322 live only) | macro_output_id, status, outputs; newest id | MACRO, id order | not directly: Astra's jobs, but the spec 315 wait can include Astra. Not changed |
| `Services/OrderEncode/AddressQuestion.php:62` | was the question already asked for this row? | macro_output_id, id <> ? | MACRO | no: a job after the encode or Astra |
| `Services/OrderEncode/ForbeastOrders.php:367` | `supersede()`, **the only write that filters by one of these columns** | forbeast_state IN, macro_output_id, forbeast_version | MACRO or the existing `order_encodes_forbeast_state` | no: the send job |
| `Services/OrderEncode/ForbeastOrders.php:376` | `newer()` | forbeast_state IN, macro_output_id, id <> ?, version | MACRO or the existing `order_encodes_forbeast_state` | no: "Send again" |
| `Services/OrderEncode/NotesBuilder.php:146` | the parsed parts of an order, `first()` with no ORDER BY | macro_output_id | MACRO. MACRO and a primary key walk both give the lowest id first, but SQL does not promise an order here | no: the notes command |
| `Services/Chatbot/LiveFeed.php:639` | `amounts()` on the live screen | psid IN, page IN, mode, created_at; joins macro_output by that table's own id | the existing `order_encodes_page_created`, or RUN by psid. **The plan can change.** The result is sorted by created_at and id either way | no: a screen |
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
   - **After the first passing run,** I made the plan check stricter: it now checks the exact columns, and `hasNode` must search `psid=? AND run_id=?`. All 4 read tests passed again (1,467 assertions).
   - **2.2 on SQLite 3.49.2:** Q1 to Q4 search MACRO (`macro_output_id=?`). Q5 and Q6 search RUN (`psid=? AND run_id=?`). Q7 searches MACRO (`macro_output_id=? AND rowid<?`). None of these has a sort step. Q8 searches RUN (`psid=?`) and sorts with a temp B-tree. For Q9, SQLite picks `order_encodes_page_created` (`page=? AND created_at>?`) and sorts, so it doesn't show a new index there. MySQL can pick that index or RUN by psid. Either one avoids walking the table, but `page_created` reads the page's last 2 days, and RUN reads one customer's rows.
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
   - **Estimated size (calculated, not measured).** I used about 241,000 rows for the larger site: the rows the slow reads examined, not a row count. A MACRO entry is about 22 bytes (5-byte header, 1 null byte, two 8-byte numbers), and a RUN entry with an 8-character run id is about 31 bytes. Just after the build, that is **about 6 MB for MACRO and 8 MB for RUN**. Inserts in random psid order can make RUN grow to about 12 MB. I don't have the smaller site's row count. If its rows are about the same size, its 0.9 GB means roughly 110,000 rows, so about 3 MB and 4 MB.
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
   - **What MySQL should show (expected, not seen):**
     - Q1 to Q4: MACRO, type `ref`, few rows, usually "Backward index scan", and no "Using filesort".
     - Q5 and Q6: RUN using both columns, type `ref`. Q6 has no filesort. Q5 also has a first EXPLAIN row, "No tables used".
     - Q7: MACRO, type `ref` or `range`, no filesort.
     - Q8: RUN by psid, then "Using filesort" over a few rows. Q9: RUN by psid or `order_encodes_page_created`, with a filesort.
     - **Not expected:** `key = PRIMARY` or `type = ALL` on any of them. Q8 needs the closest look (see Rulings).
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
5. **The branch** is pushed to origin. The final commit is the one that adds this result, so its hash can't be written in this file. The hash is in the handover. The code and tests are final at 000f095b; that commit adds only this file and the stories. **Added later:** ac074451 changes only `OrderEncodesReadsTest.php`, and the commit after it changes only this file (see item 6). The stat in item 4 is from before these two commits.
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

## Story changes

Added to qa/stories.md: slice 335, with S-335.1.1 to 1.4 and S-335.2.1 to 2.3. Case 2.3 is not automated; it points to the list above. No older story changed.

## Rulings

1. **There are two more reply-path reads than the spec names.** `Conversation` (Q7 and Q8) runs during Upload to macro, and `FlowHook::sheetDone()` (Q9) runs during Encode order. Both are in the tests. The two decided indexes serve Q7, can serve Q8 by psid, and Q9 already had an index, so the design didn't change. The spec's `OrderVars::holdReason()` is really `OrderVars::basis()`. `FlowEncode::holdReason()` reads no table.
2. **Q8 and its sort (please check before the release).** Finding a customer by psid doesn't give id order, because run_id comes between psid and id. MySQL can either sort that customer's rows or keep walking PRIMARY backwards. I expect the sort, because it covers only a few rows, but SQLite can't show which one MySQL picks. Also, Q8 selects every column. MySQL 8.4 can put JSON values in the sort buffer, and a row larger than `sort_buffer_size` could then fail with error 1038. `Conversation::build()` has no try/catch, so in an upload that error would send the flow to the step's `failed` port. I don't know the largest row or either site's `sort_buffer_size`. The query could already sort through `page_created` today, but the new index makes a sort more likely. I kept the query as it is, because the index can serve it. If the EXPLAIN or the row sizes show a problem, the small fix is to read only the id in sorted order, then load that row by its id. The result stays the same.
3. **The plans of some queries outside the reply path can change.** The duplicate check can now use MACRO for `macro_output_id IS NULL`. If many rows have no macro_output_id, that could be slower than its present plan. It also has a limit of 500 and no ORDER BY, so a different plan could return a different 500 when more than 500 rows match. With MACRO the rows come in id order, like a primary key walk, so I don't expect that. LiveFeed could switch to RUN by psid. `supersede()` could use MACRO, and its locks would then be on that index. I changed none of these, as the spec says. Run EXPLAIN on them before the release, the duplicate check first.
4. **If a build fails, the migration fails.** It isn't recorded as done, so running it again builds what is missing. If it caught the error, the index would never be built. The site doesn't need the indexes to work.
5. **A different index that already has one of our names is not handled.** MySQL would refuse to create ours ("Duplicate key name"), and the migration would fail with that error. `down()` goes by name, so it would drop that index. I found no such index in the migrations. The SHOW INDEX check before the release would show one.
6. **The comparison is by column list only.** It doesn't look at descending order on MySQL, or at partial indexes on SQLite and Postgres. No migration creates one of those on order_encodes.
7. **The test base now runs the migration** (one line in `OrderEncodeTestCase`), so those tests have the same indexes production will have.

## Merge danger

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
- Run SHOW INDEX, to look for equal indexes, or different ones with our names. Then EXPLAIN Q1 to Q9, the duplicate check and the LiveFeed query on production-size data, as the working rules require. Check Q8 and the duplicate check against the rulings above.

**The site whose deploy runs migrations.** Releasing this branch there **starts building both indexes at once**, so do all the checks above before pushing to its main branch. If the migration fails, the `migrate` command stops with an error, and any later migration waiting in the same run doesn't run either. The repository doesn't contain that site's deploy script, so I couldn't check whether a failed migration also skips later deploy steps such as the cache refresh and worker restart. **Read that script before the release.** If it fails, check that the new code, the caches and the workers are in a good state before anything else. Then check SHOW INDEX and the process list, fix the cause, and run the migration again in a quiet hour.

**The other site (by hand).** Release the code first; it works without the indexes. Do the checks above in a quiet hour, then run only this migration: `php artisan migrate --path=database/migrations/2026_11_30_335000_add_lookup_indexes_to_order_encodes_table.php --force`. Don't kill it halfway. Afterwards, check that `php artisan migrate:status` shows it as Ran, then do the SHOW INDEX and EXPLAIN checks. A later full `migrate` won't run it again.

**Reverting the code and the migration separately.**
- **Code only:** revert 000f095b. No application code changes back, because none changed. The migration file and its tests go, but the indexes and the row in `migrations` stay, and both are harmless. To keep the new tests consistent, revert 121c86c0 as well: its tests need that migration file. If the migration hasn't run on a site yet, the revert also stops it from running there later.
- **Indexes only:** while the file is still there, find its batch number in `php artisan migrate:status`. In a quiet hour, after the same lock checks, run `php artisan migrate:rollback --path=database/migrations/2026_11_30_335000_add_lookup_indexes_to_order_encodes_table.php --batch=<that number> --force`. Keep `--path`: other migrations may be in the same batch. With it, they show "Migration not found" and are left alone. Don't use a plain `migrate:rollback`. It drops only indexes with our names, so an equal index made earlier by hand stays. Each drop can wait up to 10 s for its lock, and new queries line up behind it as they do for a build. The slow reads come back afterwards. **The next `migrate` builds the indexes again as long as the file is there**, so on the site whose deploy runs migrations, the next deploy would rebuild them.
- **Both:** roll back the indexes first, then revert the code before that site's next deploy. If the file is already gone, put it back to run its rollback. Otherwise, the owner must approve dropping the indexes by hand and removing only this migration's row from `migrations`.

**Caches, queued jobs and data.** Neither a release nor a revert changes any cached value, job payload or row in order_encodes. Jobs queued before or after use the same code and work with or without the indexes. The migration itself doesn't clear a cache or restart a worker, though a deploy script might. Each insert, and each change to an indexed value, has a little more index work to do.

**Incepxion cherry-pick.** Pick 121c86c0, 000f095b and then ac074451, in that order (ac074451 changes only `OrderEncodesReadsTest.php`). Together they touch four files: the migration, `OrderEncodesIndexMigrationTest.php`, `OrderEncodesReadsTest.php`, and one line of `OrderEncodeTestCase.php`, which can conflict if its migration list is different there. The docs commits and the stories are optional; `qa/stories.md` conflicts if other slices were added at its end. With ac074451, the read tests pass with or without spec 315 (Evidence 6). If Incepxion gets spec 315 later, the tests start checking order_missing and `inFlight()` there without another change. Nothing in the files depends on the site's name or settings. The file and line list for S-335.2.3 is Likha's. For Incepxion, I only compared the five classes behind the tested reads, not the rest of that list.

**Check after the release (read-only):** the SHOW INDEX and EXPLAIN steps in Evidence 3. Then compare the slow query log with a similar busy time before the release, matching these query shapes without printing their values. They should no longer show about 241,000 rows examined.

**Not verified:**
- Anything on a real MySQL, MariaDB or Postgres server: the statements, the locks, the build times, the index sizes and the query plans. The MySQL tests use a fake connection.
- Q8's sort choice and row sizes, and the plan of the duplicate check.
- The smaller site's row count, both sites' disk space and MySQL settings, and the deploy script's behaviour when a migration fails.
- Incepxion's code outside `OrderVars`, `FlowEncode`, `FlowHook`, `Upload` and `Conversation`.
- The full suite, and whether the slow log's reads are really these queries.
