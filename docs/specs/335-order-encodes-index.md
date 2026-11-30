# 335 - order_encodes reads use an index instead of walking the whole table

**Project:** Likha (Laravel), order encoding and the chatbot flow. The same code will also run on Incepxion.
**Shape:** bug (performance) · **Weight:** bounded · **Risk tier:** medium (an online index build on a live table, and reads that chatbot replies wait for)

## Why
order_encodes has no index on macro_output_id or psid. This was checked on both live databases, and it matches the migrations. The table is small in rows but large in size, because of its JSON columns: about 2 GB on one site and 0.9 GB on the other. Reads that filter by macro_output_id, sort by id descending and take one row or a few walk the primary key backwards ("Backward index scan" in the plans). When there is no match, they read the whole table.

The slow query log on the larger site shows this kind of read: 166 of them in 7 busy minutes, 2.8 s on average and 4.1 s at most, about 241,000 rows examined each. The match to the code is likely, not certain. A chatbot reply waits for some of these reads:
- `OrderVars::read()` and `holdReason()`, when the flow uses an order variable
- flow steps: `FlowEncode` (`orderFor()` and `busy()`), `FlowHook::hasNode()`, and `Upload::ofRun()`

`FlowHook::hasNode()` (by psid, run_id and flow_id) has no usable index: its plan reads the whole table.

## Decisions already made (do not reopen)
| Topic | Decision |
|---|---|
| Indexes | Add two: `(macro_output_id)` and `(psid, run_id)`. A secondary index in InnoDB also ends with the primary key, so an exact match on macro_output_id gives its rows in id order. Change these only if a test or the code shows they are wrong, and report it first. |
| Building them | On MySQL: `ALGORITHM=INPLACE, LOCK=NONE`, each in its own statement, with a short lock_wait_timeout that is put back afterwards, as in the spec 326 migration (2026_11_29_120000). Check for each index by its columns, not only its name, so an existing equal index is not added again. A run that stopped halfway can be run again safely. Other databases get the same indexes in their normal way. `down()` removes only the indexes this migration named. |
| Queries | Keep every result exactly the same. Change a query only when the new indexes can't serve it, and only for reads that a chatbot reply waits for. No forced index hints. |
| Not now | The shadow compare update, the duplicate check, the reports and the Astra-only reads. If the new indexes help them, say so, but don't change them. |

## Threat model
Nothing new comes from outside. Values from chats are passed as bindings, as today. No new route or permission. The migration reads no row values into PHP.

## Stories
**S-335.1 Migration**
- 1.1 happy: `up()` on a database without the indexes adds both. Running it again changes nothing.
- 1.2 edge: an equal index with another name already exists, one of the two exists (a run that stopped halfway), or the table doesn't exist. Each gives the right result, with no duplicate and no error.
- 1.3 `down()` removes only the two indexes this migration named, and running it twice is safe.
- 1.4 the MySQL statements (tested as strings or with a fake connection, since the tests run on SQLite) have INPLACE, LOCK=NONE and the short lock wait, and the lock wait is put back after both success and failure.

**S-335.2 Reads**
- 2.1 for each read that a chatbot reply waits for, the result is the same as before over a seeded set: no match, one match, several matches (the newest wins where it does today), other modes and statuses, a null macro_output_id or psid, the same run_id for two customers, and missing JSON fields.
- 2.2 on SQLite, EXPLAIN QUERY PLAN shows that each of those reads searches through one of the new indexes, or the result says why SQLite can't show it and what MySQL should do.
- 2.3 the list of every order_encodes read and write that filters by macro_output_id, psid or run_id (file and line) is in the result, with which index serves it and whether a chatbot reply waits for it. Include the Likha-only code (spec 315: the encode wait, timeout and order_missing).

## Constraints
- Two indexes in one migration, tests, and only the query changes that 2.2 shows are needed. No other schema change, package, setting or route.
- Say in the result how long the build may hold each lock, what happens to writes during it, and what happens when it can't get its lock in time (the site must keep working without the index).

## Done when
1. Every case has a passing test. The result says which were red first.
2. All order-encode, FlowEncode, FlowHook, Upload, OrderVars and Astra tests pass. State the counts.
3. The result has the exact MySQL statements, the list for 2.3, the estimated size of each index, and how to check them after the release: SHOW INDEX, and plain EXPLAIN of the reads that replies wait for, using a real id that is never printed.
4. qa/stories.md has the S-335 stories. `git diff 30efeeca --stat` is in the result and shows one migration and no unrelated file.
5. The branch is pushed, and the result gives the final commit. Merge danger says that one site's deploy runs migrations automatically, so its release builds the indexes at once. It covers running them by hand on the other site, what to check first (free disk, long transactions, a quiet hour), a failed or stopped build, and reverting the code and the migration separately.

## Out of scope
Deleting old encodes, moving the JSON columns, changing encode or Astra workers, autoscaling (spec 329), caching order variables across runs, and other tables.
