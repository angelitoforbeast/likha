# 335 - result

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

## Evidence per done-when item

## Story changes

## Rulings

## Merge danger
