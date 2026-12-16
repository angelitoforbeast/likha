# 402 result: Chatblast checks on botcake_messages use an index

Branch `fix/402-botcake-index`, built on `1d777893` (live). Not pushed, merged or deployed.

Commits, oldest first:
- `0a7aa346` docs(specs): the spec;
- `2cf17b79` perf(chatblast): the index migration, the reads through it, the tests;
- this result file and slice 402 in `qa/stories.md`.

## The queries

All three slow-log shapes come from two places in `app/Services/Chatblast.php`, both run by every build (the hourly
`chatblast:auto` refresh per company and the /chatblast refresh):

| Slow log | Caller |
|---|---|
| #5 `select id, waybill … where kind in (…) and LOWER(TRIM(COALESCE(page_name,''))) in (…) and is_test = 0 and status in (5) … order by id limit 500` (avg 265 s, max 578 s) | `buildLocked()`, the "requires On Delivery" check (was line 583) |
| #4 `select id, waybill, page_name, status, macro_output_id, created_at … where kind = ? and LOWER(TRIM(…)) in (…) and is_test = 0 and status in (5) … order by id limit 500` (avg 224 s, max 612 s) | `skipStale()` (was line 744), once per active sequence |
| The "delivering follow-up" query of the spec (`kind = 'delivering'`, the same six columns) | the same `skipStale()`, for the `delivering` sequence: the six columns are its `select`. No other code selects them (searched `app/`) |

### Before

```sql
SELECT id, waybill[, page_name, status, macro_output_id, created_at] FROM botcake_messages
WHERE kind IN (…) | kind = ?
  AND LOWER(TRIM(COALESCE(page_name,''))) IN (<every spelling of the company's pages>)   -- or NOT IN, one active company
  AND is_test = 0
  AND status IN ('ready','no_psid','no_config','failed','field_mismatch')
  AND id > ?            -- after the first chunk
ORDER BY id LIMIT 500
```

No index starts with `kind`. The function on `page_name` rules out the `(page_name, …)` indexes. `(status, created_at)`
could take the five-status IN, but with `ORDER BY id LIMIT 500` MySQL took the primary key in id order and filtered
every row looking for 500 matches: ~2.2M rows examined per call (avgRE in the slow log), 5 GB.

### After

One query per (kind, status) pair, with the same chunks of 500 by id (`Chatblast::eachUnsent()` → `unsentOf()`):

```sql
SELECT id, waybill[, …] FROM botcake_messages FORCE INDEX (botcake_messages_kind_status_test_index)
WHERE kind = ? AND status = ? AND is_test = 0
  AND LOWER(TRIM(COALESCE(page_name,''))) IN (…)       -- the company filter, unchanged (Company::scope), on those rows only
  AND id > ?
ORDER BY id LIMIT 500
```

Why the index is used: every condition on the index is an equality on its three columns, with no function on them, so
the read is one range of the index. InnoDB stores the primary key at the end of every secondary entry, so inside that
range the entries are already in id order: `id > ?` narrows the same range and `ORDER BY id LIMIT 500` stops after 500
entries, with no sort. Each chunk reads its own rows and the matching rows only; the company filter is checked on those
rows (a row lookup each), never on the rest of the table.

Why one pair at a time, not `status IN (5)`: with five statuses in one query the index gives five ranges, not one id
order, so every chunk would re-read and sort all remaining matching rows (quadratic in the number of unsent rows of a
sequence). One pair per query reads each matching row once.

`FORCE INDEX` (MySQL / MariaDB only, and only when the index exists; looked up once per Chatblast object): with
`ORDER BY id LIMIT 500` the optimizer may still prefer the primary key in id order (that is what it did today, even
with `(status, created_at)` available). Without the index (migration not run yet) the SQL is the pair shape without the
hint. SQLite (tests) never gets a hint.

Same rows: the pairs together are exactly the rows of the old single query (kind IN × status IN, is_test = 0, the same
`Company::scope` on page_name). Each row is handed over once: both callers only move a row to `skipped`, which is not
among the statuses read. The order changes (status by status, by id within each), which neither caller depends on (each
row is judged and updated on its own by id, with the old status guard). A row that another process moves between two
read statuses during the run (e.g. the sender, ready → failed) could be judged twice; both checks are idempotent.

### Not changed (left open)

- `recheck()` (kind = ?, is_test = 0, status IN ('no_psid','no_config') and status = 'ready') has the same shape but is
  not in the slow log; it can use the same helper later. `rerender()` (only on a sequence edit) reads status IN UNSENT
  including `skipped`, the largest set, so it should stay on its own plan until measured.
- Slow-log #44 (counts by page_name/hour/kind with `status = ? AND sent_at` range, avg 6.5 s) is another query, not in
  this spec.
- The plans above are reasoned from the slow log, the schema and SQLite's plan; no production EXPLAIN was run (no
  production access in this task). After the index is built, an `EXPLAIN` of one pair on the server should show
  `key: botcake_messages_kind_status_test_index`, `type: range` or `ref`, no `Using filesort`.

## The index

`database/migrations/later/2026_12_16_402000_add_kind_status_index_to_botcake_messages.php`:
`botcake_messages_kind_status_test_index (kind, status, is_test)`.

Why these columns: the WHERE clauses of both queries are `kind`, `status`, `is_test` equalities (plus id order and the
page_name function). `created_at` is in no condition (the sequence window is checked in PHP from macro_output.ts_date),
so `(kind, status, created_at)` would not narrow more and would break the id order. `page_name` is left out: the
company filter is a function on it, and the rows left after kind + status are the unsent rows of one sequence, few next
to the table. Order `kind, status, is_test`: the leading `(kind, status)` also serves any later `kind = ? AND status = ?`
read without `is_test`. Key size: kind varchar(30) + status varchar(20) + is_test tinyint = about 205 bytes at most.

- Online: `CREATE INDEX … ALGORITHM=INPLACE LOCK=NONE`: inserts and updates go on while it builds; if MySQL cannot do
  it online the statement fails instead of locking. `lock_wait_timeout` = 5 s on the session: if a long
  botcake_messages query holds the metadata lock, it gives up (run it again) instead of queueing every query behind it.
- Idempotent: skipped when an index of this name, or of any name with exactly `(kind, status, is_test)`, exists.
  `down()` drops only its own name.
- Run time: one read of the table (~2M rows, ~5 GB) plus a sort of ~2M small entries; expect about 1 to 3 minutes,
  more if the table is cold on disk. The index is about 100 MB.
- Release: it lives in `database/migrations/later/`, which a plain `php artisan migrate` does not scan. Run it on its own,
  on both servers (Likha and Incepxion), away from the :15 refresh (for example at :40):
  `php artisan migrate --path=database/migrations/later/2026_12_16_402000_add_kind_status_index_to_botcake_messages.php`.
  Order with the code: either is safe. Code first: pair queries without the hint until the index exists (the hint is
  looked up per Chatblast object, so the next build after the index uses it). Index first is better: the first build on
  the new code is then fast.
- Way back: revert the code; the index can stay (`down()` drops it if wanted).

## Tests

New: `tests/Feature/Chatblast/BotcakeKindStatusIndexTest.php`, 8 tests, 68 assertions, OK.
- S-402.1 (3 tests): rows of three kinds × eight statuses × test flag × six page spellings (both companies, other case
  and spaces, an empty page, a page of no company), plus 1,100 rows of one pair interleaved between the companies (the
  chunks go past 500). For each company and kind set, `eachUnsent()` hands over exactly the ids of the old single query
  (copied into the test), each once: two companies, one active company, one company. A build as likha skips its own
  stale row only, not incepxion's, and never a test row.
- S-402.2 (3 tests): the pair SQL starts `kind = ? and status = ? and is_test = ?`, then the company filter, with no
  function on kind/status/is_test; a whole build logs exactly one pair read per status for skipStale and for the On
  Delivery check, and no old `kind in … status in` read. On a MySQL connection the SQL has
  `force index (botcake_messages_kind_status_test_index)` when the index exists and none when it does not; SQLite never.
  SQLite's `EXPLAIN QUERY PLAN` of a chunk read uses the index on `kind=? AND status=? AND is_test=?` with no temp
  B-tree (no sort).
- S-402.3 (2 tests): the exact MySQL statement (`ALGORITHM=INPLACE LOCK=NONE`), the 5 s lock wait, `up()` twice, `down()`,
  skipped when the same columns exist under another name (and `down()` leaves that one), not in the plain migrate folder.

Changed: `tests/Feature/Company/368c/S2/ChatblastKindCompanyTest.php`, the one-company SQL assertion for skipStale now
expects the pair shape (`"kind" = ? and "status" = ? and "is_test" = ?`); it still asserts no company filter is added
with one company.

Runs (2026-12-16, this branch):
- `tests/Feature/Chatblast` (whole folder): 3275 tests, 10 errors, 27 failures, 6 skipped, 68 deprecations (21 min).
  Every failing test is in ResponseSpeedTest, SequenceVisibilityTest, SpeedMemoryTest, SpeedPrewarmTest,
  SpeedPrecomputedTest, SpeedSequencesSameTest, ChatbotAiProviderPoolTest and GatewaySendStallsTest (speed screens,
  memory and timing; none reads the changed code). Each of those eight files run alone right after: all OK (43, 3, 4,
  20, 9, 5, 7, 14 tests). So they fail only in the long folder run (memory or timing under load: other worktrees were
  testing at the same time), not from this change. Not compared with a folder run on 1d777893.
- `tests/Feature/Botcake`: 150 tests, 612 assertions, no failure (6 deprecations).
- `tests/Feature/Company/CompanyScanTest.php`: 6 tests OK.
- `tests/Feature/Company/368c/S2`: 42 tests OK. `tests/Feature/Company/368b/A/ChatblastCompanyTest.php`: 11 tests OK.
- Full suite not run (per the brief).
