# Result: spec 360 Signed site read takes a Page list, and a page-scoped mode

**Status:** done. Nothing was pushed, merged, deployed or turned on. No live server or live database was touched.
**Date:** 2026-12-07
**Branch:** Likha `feat/360-site-read-page-scope`, base `c0ea78b0`. Commits:
- `67d13645` spec;
- `21cd6947` plan;
- `29bade78` Replies, format and mode;
- `dbb0120b` Results;
- `949e83a6` index fix for long lists, found in the MySQL check below.

**Incepxion check:** a local branch `test/incx-360` from `6a1141a0` (`origin/release/incx-b28`) with the three code
commits cherry-picked (`bc5f243c`, `fba98305`, `999e7629`). Not pushed. No PR.

## Summary

- **Format:** `pages` is 1 to 200 ids joined by `,`, each `^[1-9][0-9]{0,19}$`, strictly ascending by numeric value.
  Anything else gets 422 `filters` before any read. The same parser (`PageList`) serves Replies and Results.
- **Mode:** a `site_read.actors` part `<gateway>:*` lets any signed actor of that gateway read Replies and Results, but
  only with `pages` (422 `filters` without it). Exact pairs behave as in 357 and may send `pages` or not. A malformed
  part still refuses everything; no row is still off (404). Nav takes no `pages` (422); nav without `pages` works for
  any allowed actor, `*` included (Q1).
- **Replies:** `page_id IN (…)` in both statements of the 357 shape, ids bound as PHP ints. The cursor carries the
  list's SHA-256 only when a list is present, so a 357 whole-site cursor is byte-identical and still works without a
  list. Any list/cursor mismatch gets 422.
- **Results:** option A of the plan. The filter set gains `page_ids` (only when present, so every existing key is
  unchanged), and every piece, the orders query and the unsubscribe query read only the listed Pages. Scoped sets have
  their own queue limits. A set whose list got lost is refused (503), never answered from the whole-site copy.
- **Staff screen:** `/chatbot/results` strips `page_ids` (Q5), so staff see exactly what they saw before.
- **Logs:** refusals carry `"pages":N` (a count, at most 201), never the list. The accepted line carries the count too.
- **Signing:** unchanged. `,`, `%2C` and `%2c` canonicalise to `%2C`; the 077 vector matches (below).

## Changed files

| File | Change |
|---|---|
| `app/Services/SiteRead/PageList.php` | new: `MAX = 200`, `parse`, `ints` (ids ≤ PHP_INT_MAX), `hash`, `count` (for logs) |
| `app/Services/SiteRead/SiteReadActors.php` | the `<gateway>:*` part |
| `app/Http/Middleware/SiteReadGuard.php` | scope `site` (exact pair) or `pages` (`*` part); page count in logs |
| `app/Http/Controllers/SiteReadController.php` | `pages` on Replies and Results; `*` actors need it; nav unchanged |
| `app/Services/SiteRead/ReplyCursor.php` | `p` = list hash, only with a list; cap 512 |
| `app/Services/SiteRead/ReplyRows.php` | `whereIn` in both statements; the bounds statement names the (page_id, sent_at) index for a list |
| `app/Services/SiteRead/ResultsRead.php` | `readScoped`, fail-closed checks, scoped caps |
| `app/Services/Chatbot/ChatbotResults.php` | `page_ids` in `filters()`, builder checks, list filter on orders and unsubscribes, warm order, `wantIfRoom` room |
| `app/Services/Chatbot/ResultsPieces.php` | `page_ids` in the piece scopes and reads |
| `app/Http/Controllers/ChatbotResultsController.php` | strips `page_ids` (one line each in `index` and `json`) |
| `docs/plans/360-site-read-page-scope.md` | the plan; a note that amendment 360-1 set MAX to 200 |

No migration, no setting row, no nav or role change, no route change.

## Tests

New, all passing on both lines (each `sites` data set runs for Likha and Incepxion):

- `tests/Feature/SiteRead/SiteReadPagesTest.php`: well-formed lists pass (1, 200 ids, 20 digits); malformed lists get
  422 before any read (empty, `pages=`, leading/trailing/double comma, space, leading zero, `0`, non-digit, 21 digits,
  duplicate, unsorted, `100,99`, 201 ids); the parser alone; `*` mode needs `pages`; exact pairs as today; malformed
  part and no row; nav; logs carry the count, never the list; the vector (signer values, and the full request).
- `tests/Feature/SiteRead/SiteReadRepliesScopedTest.php`: only the listed Pages' rows on every page of a walk, with
  and without `status`; unknown and unstorable ids are ignored and the answer equals the one without them; ids bound as
  ints, and two 17-digit ids above 2^53 that differ in the last digit stay apart; the bounds statement names the index
  only with a list; the named index is the migrations' (page_id, sent_at) index; without that index the read gives the
  same rows; the cursor works only with the same list; a 357-era cursor works only without a list; the longest
  request (200 ids of 20 digits, longest cursor) is under 5,800 bytes and pages correctly.
- `tests/Feature/SiteRead/SiteReadResultsScopedTest.php`: a list reads its own copy, never the whole-site one;
  2 new sets per actor per hour; 200 days per hour per site; an old copy is refreshed without a slot; scoped sets stop
  at 40 wanted entries; one want per list per minute; the constants are the approved numbers.
- `tests/Feature/Chatblast/ChatbotResultsPageListTest.php`: a list of one Page equals the staff one-Page filter
  (every section); a list of every Page equals the whole site; **two Pages with known data, asking for one, shows none
  of the other's numbers** (marker values checked in totals, funnel, via, page, message, step, ad); staff keys pinned
  to the values at `c0ea78b0` (`requestId` of the default week `aaef34ba9dc02d0b2eb245500027ff29`, with `page_id`
  1001 `0fd846bd61f42ea05ae728e90803a39c`, with flow and compare `6a651ff5d95485e247b3fdabda9dd6d3`, and the piece
  hashes); API queues, warm builds, API reads only that list (202 `building`/`try_later` per set); a set that lost its
  list is refused; `read()` refuses a list; the builder refuses pieces without the set's list; the warm takes sets
  without a list first; `wantIfRoom` keeps room for staff; the staff screen ignores `page_ids`.

Commands (PHP 8.4.16, PHPUnit 11.5.24, sqlite in memory):

| Run | Likha | Incepxion (`test/incx-360`) |
|---|---|---|
| `phpunit tests/Feature/SiteRead` (after `949e83a6`) | OK, 168 tests, 8,587 assertions | OK, 168 tests, 8,587 assertions |
| `phpunit tests/Feature/Chatblast --filter 'ChatbotResults\|ResultsPieces\|PageList'` | OK, 47 tests, 819 assertions | OK, 47 tests, 819 assertions |

The Chatblast run prints 60 PHPUnit deprecations; they come from doc-comment metadata in existing files and are the
same at the base.

**Full suite**, per test folder with JUnit, summed:

| | Tests | Failures | Errors | Skipped |
|---|---|---|---|---|
| Base `c0ea78b0` | 8,672 | 3 | 0 | 23 |
| Branch `dbb0120b` | 8,726 | 3 | 0 | 23 |

The same three fail on both, none in a touched area:
- `ExampleTest::test_the_application_returns_a_successful_response`;
- `Item\ItemTableFitScriptTest::test_every_catalog_column_id_…`;
- `OwnerPrivate\SharedPagesBasePinTest::test_S_42_4_…` with data set `/owner/private`.

`949e83a6` came after the full run. It changes only `ReplyRows`, which only `SiteReadController` uses, so SiteRead
was run again (table above).

## Replies index evidence (local MySQL 8.0.42, made-up data)

**Setup:**
- A throwaway `mysqld --initialize-insecure` in a scratch folder, 127.0.0.1:3360, 1 GB buffer pool, no binlog.
  Nothing was downloaded.
- `chatbot_replies` created by the repo's own migrations (the nine that build it), with every index.
- 4,000,010 rows, inserted in time order so ids rise with `sent_at`: 1M spread over 2026-11-01 to 11-29, then 1M on
  each of 11-30, 12-01 and 12-02.
- 202 Pages:
  - one big Page (30% of rows);
  - 199 tail Pages (about 3,500 rows a day each); tail Page "SPARSE" has only `sent` rows, spread over the whole day;
  - two 17-digit ids above 2^53 that differ in the last digit, 5 rows each.
- Statuses otherwise 92% sent, 5% failed, 3% skipped.
- Later a 2M-row day (12-03) was added for the margin check.
- The server was stopped and its data folder deleted afterwards.

**Found and fixed (`949e83a6`):** with 200 listed Pages, the bounds statement (`MIN(id), MAX(id)` of the day) switched
to the `(page_id, psid, sent_at)` index and read every day of those Pages: 4M rows, about 1.2 s here, growing with the
table. The cause is MySQL's `eq_range_index_dive_limit` (200 here, the default): from 200 IN values it estimates ranges
from index statistics instead of index dives. 199 Pages planned correctly. The bounds statement now says
`FORCE INDEX (chatbot_replies_page_id_sent_at_index)` when a list is present. If that index is ever missing (MySQL
error 1176), it reads the bounds again without the name: same rows, the planner's choice of index. That path was also
checked on this MySQL, after dropping the index: correct answers, slower (1.5 s for 200 Pages without status).
Without a list nothing changes: no hint, the 357 statement.

**Timings after the fix** on the 1M-row day 12-01, ms, three runs each in two separate rounds:

| Case | Round 1 | Round 2 |
|---|---|---|
| whole site, first page, no status (357 shape) | 356 / 306 / 246 | 373 / 313 / 343 |
| **whole site, worst: a status no row has** (357 shape) | 1,057 / 906 / 1,053 | 883 / 1,014 / 1,086 |
| big Page (300k rows that day), first page | 101 / 71 / 86 | 101 / 85 / 102 |
| big Page, `skipped` | 88 / 98 / 110 | 107 / 118 / 92 |
| sparse Page, first page | 16 / 15 / 14 | 17 / 15 / 12 |
| sparse Page, `failed` (it has none) | 8 / 7 / 6 | 13 / 11 / 9 |
| sparse Page, two days back (11-30), `failed` | 11 / 12 / 7 | 14 / 17 / 20 |
| 199 tail Pages, `failed` | 263 / 199 / 257 | 264 / 207 / 229 |
| 200 Pages (every seeded Page but the two large ids), no status | 329 / 269 / 330 | 334 / 286 / 384 |
| **200 Pages, a status no row has (scoped worst)** | 1,166 / 1,123 / 1,204 | 1,136 / 1,126 / 1,070 |
| sparse Page + 199 unknown ids, `failed` | 17 / 15 / 11 | 15 / 20 / 15 |
| 200 unknown ids only | 3 / 2 / 1 | 3 / 2 / 2 |
| one 17-digit id above 2^53 | 0.9 / 0.9 / 1.3, 5 rows, only its own Page | 0.9 / 0.6 / 1.0 |
| deep paging, sparse Page, the whole day (36 pages, 3,518 rows) | per page 2.3 to 21.7, median 6.5 | 3.0 to 18.0, median 6.3 |

Before the fix, round 0 had 200 Pages, no status, at 2,947 / 963 / 953 ms, and the scoped worst case at 1,791 / 1,828 /
1,641 ms.

**Plans** (`EXPLAIN ANALYZE`, after the fix):
- 200 Pages, bounds: `Covering index range scan on chatbot_replies using chatbot_replies_page_id_sent_at_index over
  (page_id = 111111111111111 AND '2026-12-01 00:00:00' <= sent_at < '2026-12-02 00:00:00') OR …` (377 ms, 1M rows).
- 200 Pages, a status no row has, page statement: `Index range scan on chatbot_replies using PRIMARY over (2097121 <=
  id <= 3097120) (reverse)` (rows=1e+6, 554 ms).
- The whole-site worst case for comparison: bounds by `Covering index skip scan … chatbot_replies_page_id_sent_at_index`
  (1M rows, 372 ms), then `Index range scan … PRIMARY … (reverse)` (1M rows, 516 ms).
- Sparse Page: bounds read its 3,518 index entries (2 ms); the page statement uses `chatbot_replies_page_id_sent_at_index`
  with a sort of at most 3,518 rows (6 to 8 ms), so a missing status costs nothing like the whole day.
- The 17-digit id: `Covering index lookup … (page_id=72057594037927936)`, 5 rows; the neighbour id never appears.

**What a scoped read costs, in short:**
- A scoped read reads no more rows than the whole-site read of the same day. The bounds are the listed Pages' entries
  of the day; the page statement's id range is the same as or narrower than the whole day's.
- At 200 Pages that cover the whole day, the worst case reads the same 1M + 1M rows as the whole-site worst case. It
  takes about 10 to 20% longer (1.07 to 1.20 s against 0.88 to 1.09 s), the IN check on every row. A few Pages are far
  cheaper than the whole site.

**`too_slow`:** unchanged. Both statements still go through the 357 runner: one 3 s budget, the
`MAX_EXECUTION_TIME` hint per statement, errors 3024/1317/1969 become 503 `too_slow`. The new fallback catches only
error 1176, so a timeout is never retried. On the 2M-row day (12-03, ids of two passes interleaved, so the day's id
range is 2M):

| Case | Warm runs, ms |
|---|---|
| whole site, a status no row has | 2,015 / 1,903 / 2,158 / 1,937 / 2,008 / 2,296 |
| 200 Pages, a status no row has | 2,171 / 2,273 / 2,316 / 2,222 / 2,207 / 2,058 |
| 200 Pages, no status | 705 / 623 / 621 / 641 / 604 / 672 |
| sparse Page, `failed` | 43 / 24 / 44 / 228 / 33 / 20 |

The very first runs right after seeding 2M rows (cold pages) stopped at 3,0xx ms with `too_slow`, on both the
whole-site and the 200-Page worst case. So on a 2M-row day both shapes are near the limit together, and both answer
`too_slow` rather than run on.

## Results approach and caps

**Approach (plan option A):**
- `ChatbotResults::filters()` adds `page_ids` (the canonical list) only when present. Every existing `requestId` and
  piece key is unchanged; a test pins them to the base values.
- The pieces (`main`, `base`, `flowVersion`, `botfield`) carry the list and read with `whereIn`: ints on the integer
  columns, strings on `botcake_chats.page_id` (varchar). The orders query and the unsubscribe read take the list too.
- Every section comes only from the listed Pages: funnel, via, page, message, step, ad. `versions` stays `[]` (no flow
  filter), as in 357.
- **Fail closed:** `ResultsRead::readScoped` answers 503 `unavailable` unless `filters($in)['page_ids']` equals the
  validated list; `read()` (whole site) refuses any input with `page_ids`. The builder throws if a set has a list but
  its pieces would be built without it, or with another one. So a whole-site number can't be served or stored under a
  scoped key.

**Caps (approved with the go, Q2):**
- Per filter set: one want per 60 s, as in 357.
- New scoped sets: 2 per rolling hour per gateway and actor (two hour-long `Cache::add` slots).
- Scoped work per site: 200 days of data per hour (`RateLimiter::increment` by the set's number of days; given back if
  refused).
- A set with a stored copy, even an old one, is re-wanted without a slot.
- Scoped sets are queued only while the wanted list has fewer than 40 of its 50 entries.
- A capped attempt gives back the set's 60 s slot, so it doesn't block other viewers or the refresh.
- The warm builds sets without a list first, oldest first within each group (Q4).
- The 357 limit of 5 new whole-site sets per hour is unchanged.

**Worst-case builder load:**
- The API never builds. The only builder is the existing warm: one process per site, a 240 s budget per run, every
  minute. That ceiling is the same as today; staff can already reach it with 50 wanted sets.
- The caps bound what is admitted per hour: at most 200 scoped days of data of the listed Pages, plus refreshes, plus
  357's 5 whole-site sets.
- A scoped day of data costs at most a whole-site day (same queries, restricted to the listed Pages' index ranges).
- Not measured: the live cost of a piece-day. The warm's timing lines were being read by the coordinator (Q3). Only
  the `chatbot_replies` part was rebuilt locally, so I didn't time a full piece build on MySQL.

## MAX ids: 200, and its basis (amendment 360-1)

**MAX = 200.** 201 ids get 422 `filters` (tested).

**Basis, per the amendment:**
- nginx on both servers is at its defaults: about an 8 KB request line, then 414.
- Each site has a proxy in front (72.62.79.215 for Likha, 72.62.79.8 for Incepxion) whose limits are unknown.
- 300 ids came to about 7.5 KB, too close to 8 KB with an unknown proxy in front; 200 ids come to about 5 KB.
- The largest Page count seen on one site is 163 (Incepxion), under 200.

**The longest request at 200** (a Replies page with every parameter at its longest):

| Part | Bytes |
|---|---|
| `GET ` + path + `?` + ` HTTP/1.1` | 45 |
| `date=2026-12-01` | 15 |
| `&status=skipped` | 15 |
| `&cursor=` + cursor at its cap of 512 | 520 |
| `&pages=` | 7 |
| 200 ids of 20 digits joined by `%2C` (200 × 20 + 199 × 3) | 4,597 |
| **Total** | **5,199** |

- With real Page ids (15 to 16 digits), the line is about 4.4 KB.
- A test builds that line (under 5,800 bytes) and pages through it.
- The plan's section 3.2 still shows the 300 basis; it now carries a note that the amendment set 200.

## Signing test vector (unchanged signer)

Root secret `test-root-secret`, `GET`, `/api/gateway/site/reads/replies`, raw query `pages=111%2C222&date=2026-12-01`,
timestamp `1764547200`, nonce `00112233445566778899aabbccddeeff`, actor `42`, empty body:

| Value | Hex / text |
|---|---|
| Canonical query | `date=2026-12-01&pages=111%2C222` |
| K | `3795fc397f3ed97d7d3d4f004346781bfb389a4fa25c980cdf9008445b4d4946` |
| SHA-256 of the signed text | `f4a10c0e973d8970adafa6e9e6da888a9dcb039d67ce680a10cab893c16f3a4e` |
| Signature | `b5c42ac4e1fb017fef82bfbd3ee3a5d3a4fa6da5f3a8b9e73f9c0f323d2adf08` |

These match the 077 worker (per the go message). `pages=111,222` and `pages=111%2c222` give the same canonical query
and signature (tested).

## Incepxion differences

- `git diff c0ea78b0 6a1141a0` over every file this patch touches or reads (`app/Services/SiteRead`, `SiteReadGuard`,
  `SiteReadController`, `ChatbotResults`, `ResultsPieces`, `ChatbotResultsController`, `tests/Feature/SiteRead`,
  routes, config): **no difference**. The two lines differ in 53 other files (encode-wait, order-missing, layout nav,
  J&T queues), none read by this patch.
- The three code commits cherry-pick onto `6a1141a0` cleanly. Only the docs-only plan note in `949e83a6` didn't apply,
  because the plan file isn't on that line; it was left out. The touched tests pass there (table above).
- Nav and roles differ between the sites; nothing here touches them.
- Release is separate and later.

## What wasn't tested

- The live nginx and proxy limits (the amendment's basis; no SSH).
- That `chatbot_replies_page_id_sent_at_index` exists under that name on the live tables. The migrations create it, a
  test checks the name against them, and the code falls back if it's missing. A read-only `SHOW INDEX FROM
  chatbot_replies` on each server would confirm it.
- MariaDB: the hint is the same syntax, and its error 1176 is the same, but no MariaDB was run.
- A full Results piece build on MySQL at volume (only `chatbot_replies` was rebuilt locally).
- Real Forbeast 077 requests against this build.

## Open questions

None blocking.
