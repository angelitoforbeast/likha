# Result: spec 337 chatbot pages list shows first

**Status:** done except S-337.5 (the saved prints), which stopped under the spec's own rule (pending the reviewer's full test run and decision; nothing released, and nothing checked on a server)
**Date:** 2026-12-01
**Branch:** `fix/337-pages-list-fast` (cut from 4bb74a00, pushed)

## Plan

What the code says first:
- **Saved prints: the list of writers came before any change, and it points to a stop.** Every live writer except `csv:import` ends in `forget()`. But `forget()` clears one exact `pageKey`, while MySQL's `GROUP BY page_name` puts spellings with and without accents in one group, under one of their names. A write to the other spelling never touches the key of that name. Both points are proven on MySQL first. If they hold, `prints()` stays as it is (S-337.5 isn't built), and the result gives the options.
- **`newUnassigned()` only reads the database and cache.** The Meta lookup is in `match(..., true)`, which it never calls. A test proves that it makes no HTTP call.
- **A timeout must not be hidden.** `parentsMany()` treats every `QueryException` as a missing table, and would save a wrong answer for 300 s. While a time limit is set, a timeout is thrown on.
- **A snapshot must not keep what an open transaction wrote.** A map read in a transaction that started after the snapshot isn't kept in it, so a rollback leaves nothing wrong behind.
- **`data()` keeps its empty parameter list,** because the 336 tests and speed script call it directly.
- **The row cache builds a row again when `check` or `ad_new` changes.** Both must now change without that, so a later part changes only its own cells.

Build:
1. Prove or reject the prints problem on a throwaway MySQL. Write the list and the result.
2. Failing tests first, one per case.
3. `PageSettings::snapshot()`, used by the list and the extra parts. The `SELECT DISTINCT key` result is kept only in an open snapshot, and `forget()` clears it.
4. `?first=1`, then `GET /chatbot/data/extra`: `stats` and `checks`, and `new_ads` with one lock per page, the 3 s start limit, one 10 s budget per page and the 60 s timeout mark. Then the slow-part log line.
5. The page: a marked block that loads the parts, tested in Node as the real code, and painting that changes only the affected cells.
6. The related tests against the base, then the speed and load runs one at a time, the plans, and the browser checks.
7. Stories, result, clean-up.

## What shipped

**Short version:** everything except the saved prints (S-337.5) is built. The first list now takes about 1.1 s cold on this computer, where the base's full answer took 6.9 s. **Some things are slower:** with the New ads caches expired, or on a repeat load, the time until *every* value is shown is longer than at the base. When five people open a cold page together, it is about twice as long (see S-337.6). None of this shows what makes production slow.

Product code (no product file changed after 5ead26f8):
- **`ChatbotController`**: `?first=1` leaves out the four keys and the steps that make them, and adds `later: true`. Without it, the answer is the same as before. `extra()` is the new route's method: the access check, the part (422), then the page names (422), inside the part timer and one settings snapshot. `newAdsPages()` accepts 1 to 5 different listed pages by `pageKey()`. Text that isn't valid UTF-8 also gets 422.
- **`PagesNewAds`** (new) and **`NewAdsTooSlow`** (new): one lock per page (25 s, no waiting), no new page after 3 s, 10 s for all reads of a page, and the 60 s timeout mark.
- **`AdGroups`**: `newUnassignedWithin()` calls a function before each database read, which sets the remaining time. While a limit is set, a timeout in `parentsMany()` is thrown on, not treated as a missing table. Without a limit, nothing changes.
- **`PageSettings`**: `snapshot()` and `once()`. `forget()` also clears the page from the snapshot and everything in `once()`. The cache, generation, locks and `MEMO_TTL` are unchanged. A normal read outside a snapshot makes no extra cache call or query.
- **`ChatbotFields`** (not in the likely list): its `SELECT DISTINCT key` result now goes through `once()`. Both copies of the query are in this method, so it can't be fixed elsewhere.
- **`PagesListTimer`**: `part()`, with its own message and its own 60 s per part. The shared code that writes a line moved into `warnOnce()`.
- **`routes/web.php`**: `GET /chatbot/data/extra`, with the same middleware as `data`, plus its own throttle (240 a minute).
- **`index.blade.php`**: the blocks `late-cells` (states and painting), `list-parts` (the order, retries and stops) and `list-load` (load numbers, Check), and a line for each failed part with Retry. `RowCache` doesn't build a row again when only the four values change. When only the Check changed, `render()` repaints that cell only.

Not changed: `ChatbotPageCheck`, the database, settings, packages and permissions. There is no migration.

## Evidence per done-when item

### Prints (S-337.5): STOPPED, nothing built, `ChatbotPageCheck` is unchanged

The spec says to stop if a saved print could stay wrong for longer than today because of a writer. It can, so `prints()` was not changed. This was decided before any product code was written.

**Every place that can insert, change or delete page_settings rows** (read in the code at 4bb74a00; a search found no `saveQuietly`, `withoutEvents` or raw SQL that writes to this table):

| Writer | How it writes | `forget()` |
|---|---|---|
| `PageSettings::set()`. Nearly all writes go through it: cells, paste, undo, restore, connections, tests, ad groups, AI settings, gateways, transfers, the API, imports, commands | model `update` and `create` in a transaction | the model's `saved` event for each row's stored name, now and after commit, then `forget($page)` for the name that was asked for |
| `PageSettings::deactivate()`. All clears and deletes of a value go through it (a cell, page values, ad group delete and mode, transfers, page settings) | model `update` | the `saved` event, **only for that row's stored name**. Some callers also call `forget($page)`, but clearing a cell doesn't |
| `ChatbotController::undoAdd()` | `deactivate()`, and model `update` back to active | the event, and `forget($page)` |
| `BotcakeAccounts::remove()` | `deactivate()`, and a bulk `update` (value only) | `forget('_all')` after commit |
| `ChatbotAiKeys::delete()` and `WebhookDestinations::delete()` | bulk `update` (active, replaced_at, value); ChatbotAiKeys also `deactivate()`s its health row | `forget('_all')` after commit |
| `BotcakeStressPage::cleanup()` (a command for 99… test pages) | bulk `delete` of every spelling that MySQL matches | `forget($page)`, **one name only** |
| `page-settings:import-botcake` (one-time command) | `set()` | as `set()` |
| `csv:import` (old command, not scheduled, nothing calls it) | `DB::table($table)->insert()`, where the table is the file's name | **none**. With the default disk, it lists files in `storage/app/private/csv` but reads them from `storage/app/csv`, so it needs a file in both folders. It wasn't run |
| Migrations | only create the table or add columns. None changes a row, and no seeder writes to it | not needed |
| A database restore, or SQL typed by hand | outside the code | none |

Restore and undo write through `set()`, `deactivate()` or `undoAdd()`. No code renames a page's stored name.

**Why the saved print would be wrong.** `forget()` clears the key of one exact `pageKey()` (PHP lower case, accents kept). On MySQL, `GROUP BY page_name` treats names with and without accents as the same (`utf8mb4_unicode_ci`), so their rows are one group under one of the names. A write to the other spelling changes the group's print, but not the generation of the name that the print would be saved under. Today the next call sees the change. A saved value would stay wrong for up to an hour, and the old Check would still look current.

**Proof on the throwaway MySQL 8.0.42** (REPEATABLE READ, the default): `php tests/perf/prints337.php`
1. **Live code can make both spellings.** A transaction had already started its view when another connection saved `Cafe Nova`. `set('Café Nova', 'chatbot', 'price', …)` in that transaction then saved a row named `Café Nova`. `set()` looks for the first stored name with a plain read of the old view, and the write lock's name has the exact `pageKey()`. The other connection's write was a direct insert followed by `forget()`, as `set()` does after commit. Two first writes at the same moment should do the same, but that wasn't run. Old rows may also have two spellings. Production wasn't checked.
2. **Then one ordinary clear is missed.** `deactivate()` on the `Café Nova` row (what clearing a cell calls) changed the print under `cafe nova` from `000000472007|` to `000000472007|2026-12-01 04:35:53`. The generation of `cafe nova` stayed at **2**, and the one of `café nova` went from 4 to 6.
3. **A direct insert** (what `csv:import` does) changed the print from `000000472008|` to `000000472009|`, and the generation stayed at 4.

**Why I didn't find a fix within the rules.** Refusing to save groups that have two spellings doesn't catch a second spelling that appears after the save. `forget()` would need to reach every name that MySQL treats as equal, but it may not query, and PHP has no function that matches this collation exactly. A site-wide marker, deleted when a name has special characters, would make every page be read again, which breaks "only that page is read again". A second cache call isn't allowed either.

**Options for the owner** (none was built):
1. **Keep `prints()` as it is.** The first answer no longer waits for it. Its cost moves to the `checks` part. Nothing can become wrong. This is what the branch does.
2. **Make one spelling per page a rule first.** Find and fix pages with two spellings, make `set()` unable to create a second one (a locking read and a lock that both spellings share), make `csv:import` refuse this table, and then save per page as planned. This needs a read-only check on both sites and a data fix.
3. **Save per page, plus a site-wide marker** that `forget()` deletes when a name has characters outside plain ASCII. After such a write, every page is read again, so 5.2 changes. `csv:import` still has to be handled.
4. **A new index that covers the query.** It would be smaller to read than the table but would still hold the history, and the spec doesn't allow a new index. It wasn't tested.
5. **Accept a print that can be up to an hour old in these cases.** This breaks the rule, so it isn't recommended.

### 1. Cases and tests

| Story | Result |
|---|---|
| S-337.1 (1.1 to 1.5) | pass. **Not tested in a browser:** saving after the parts have failed |
| S-337.2 (2.1 to 2.6) and the part log | pass, with the real MySQL limit |
| S-337.3 (3.1 to 3.7) | pass in Node on the page's real code. **Not tested:** an open filter menu during a late part, or the Check filter in a browser. No client-side sort uses the four values |
| S-337.4 (4.1 to 4.5) | pass |
| S-337.5 (5.1 to 5.4) | **stopped: not built, not tested** (above) |
| S-337.6 (6.1 to 6.4) | measured (below) |

**New tests: 47 runs.** `PageSettingsSnapshotTest` has 8 (43 assertions), `PagesListFastTest` has 20 (242) and `PagesListFastScriptTest` has 19 (217).

**Red first:**
- **Settings (09b34a46):** all 8, because `snapshot()` did not exist.
- **Server (09b34a46):** 18 of the 19 at that commit. 1.2 was green because it checks that nothing changes. Five failed because the class was missing, and most of the others because the route or the first answer was missing. 4.1 failed on its counts (1 cache operation and 1 query with a still clock, 15 and 4 with a slow one). **Part of that difference may come from the test:** Laravel keeps a route's controller between requests in a test, with the old `PageSettings`. The corrected test was not run on the base. Instead, the base's extra reads are shown by the MySQL runs below.
- **Browser (4bf8f416):** all 19, because the blocks did not exist. The old-tab test only checks that nothing changes, so it was red only for that reason.
- **Never red:** the test that skipped steps show 0 was added after the code.
- **Tests corrected after the code was written, without loosening what they check:** in `PagesListFastTest`, values copied by arrow functions, the route's kept controller, the broken lock store (it now fails only for New ads locks, because `PageSettings` already reports its own), a cache key from middleware, a wrong expected time and key order, a cleared cache, and a capital `Ñ` that SQLite never matches (spec 333). 2.6 now calls the service to check the cache keys. In `PagesListFastScriptTest`, the harness waits for the page's own `setTimeout`, has the `paintChecks()` and `busy()` helpers that the page uses, doesn't delay the 3.3 answers, and renames a clashing variable.

**One existing test was changed:** `PagesListTimerTest::test_S_336_4_1_*` says that the queries are those of the old code, in the same order. The old code runs `SELECT DISTINCT key` twice, and spec 337 removes the second one. The test now removes only that query from the old list, after checking that it was there twice. Everything else still has to match. `ChatbotDataSpeedTest` and its spec 207 snapshot, `ChatbotCheckCacheTest` and `ChatbotNoHangTest` are unchanged and pass.

**Related tests on 5ead26f8, no failures:**

| Tests | Result |
|---|---|
| `tests/Feature/PageSettings` (spec 333 included) | 217 tests, 4,014 assertions: spec 333's 209 plus 8 new |
| `tests/Feature/Chatblast`, all 222 files, one file at a time (specs 207 and 336, Ad groups, Check, gateways and the page) | 2,580 tests, 85,152 assertions, 2 skipped (spec 333 also recorded 2) |
| The 18 other files that use the changed classes (Botcake, CPP, OrderEncode, OwnerPrivate, RtsProjection) | 245 tests, 1,307 assertions |

Some files report PHPUnit deprecations. Nothing failed, so the base was not run to compare. After 5ead26f8, one test was added, and only test files, scripts, documents and screenshots changed. The three new files, `PagesListTimerTest` (18 tests, 594 assertions) and `ChatbotDataSpeedTest` (1, 12) were run again. **The full suite was not run.**

### 2. Settings reads when the clock passes 2 s (S-337.4)

`pages337.php waits` ran the whole list with all caches cold, 180 pages, one load per line:

| Load | Step delay | Time | Settings cache calls | Settings queries | Fill lock tries |
|---|---|---|---|---|---|
| Base, full | 0 s | 8,539 ms | 1,175 | 181 | 180 |
| Base, full | 2.5 s | 9,017 ms | 1,192 | 181 | 180 |
| Base, full | 5 s | 11,688 ms | 1,192 | 181 | 180 |
| Base, full, with three page locks held by another process | 2.5 s | 15,264 ms | 1,384 | 181 | 276 |
| New, full | 0 / 2.5 / 5 s | 6,199 / 8,667 / 11,175 ms | 1 | 1 | 0 |
| New, first | 0 / 2.5 / 5 s | 1,229 / 3,300 / 5,819 ms | 1 | 1 | 0 |
| New, first, with the three locks held | 2.5 s | 3,302 ms | 1 | 1 | 0 |

With the held locks, the base took 6.2 s longer than in its 2.5 s load, which is close to 2 s for each of the three locks. The new first answer did not wait. Even without a delay, the base passes 2 s on a cold load. "Calls" are `get`, `many`, `put` and `add` calls on the cache store. Lock tries are the fill lock only. Waiting time was not measured on its own. A page that `preload()` doesn't find can still wait once, for up to 2 s (S-337.4.3).

**Helpers:** `Gateways`, `ChatbotProvider`, `ChatbotAiChain` and `ImageFlow` read `app(PageSettings::class)`. The classes that get it in their constructor, including `AdGroups`, `ForbeastPageSetup` and its `on()` copies, get the same one in a normal request. Reading the code found no helper of the list with its own instance. A controller kept between requests, as in the tests above, would have an old one. PHP-FPM starts a new app for every request.

### 3. What the New ads request can call

**It makes no outside call.** `newUnassigned()` uses `seenCached()` (chats and customers), `parentsMany()` (`ad_catalog` and `ads_manager_reports`), `statuses()` (`ads_manager_reports`, with a table check) and the page's settings. The Meta lookup is in `match(..., true)`, which none of these calls. The test saves a group with an ad set that isn't in those tables, makes the request, and checks that no HTTP call was made.

**How the limits work:**
- **3 s:** checked before each page. A page that starts at 2.999 s can still use its whole 10 s. So with no lock wait, one request can take about 13 s plus its PHP time.
- **10 s per page:** before each read, the time left becomes MySQL's `max_execution_time`, and if none is left, the page fails. MySQL applies the limit only to SELECTs. A few things aren't limited: PHP work, cache calls, waiting for a database connection, and writes. On SQLite and Postgres, the time is only checked between reads. A read that was lost and repeated after a reconnect could run without the limit.
- **The page list** of the request is read before the 3 s starts, without a limit.
- **The limit is reset** with `SET SESSION max_execution_time = DEFAULT`, the same pattern as `ResponseSpeed`. A different limit that was set before in the same session would not come back.
- **Lock:** 25 s. If a calculation took longer, another process could start the same page.

**The real MySQL limit** (`pages337.php limits`, 8.0.42): a page with 1 ms left → `failed` in 14 ms. The limits sent were 10,000, then 1, then DEFAULT, and the session limit was 0 again afterwards. A separate slow query with a 1 ms limit gave error **3024**, and `isTimeout()` was true. In the next request, the failed page was still `failed` and the other page gave `ok`. When the mark was cleared by hand, both gave `ok`. After an exception, the result was `failed`, the limit was 0, and the lock was free. The 60 s itself is tested with the fake clock, not on MySQL.

### 4. Speed (S-337.6)

**This is made-up data on one computer. It doesn't show that the 50 s loads on production are fixed, or what causes them.**

- **Data:** the data of `pages336.php`: 180 pages (60 Ad-based with 3 groups each), 420,000 chats, 120,000 customers, 390,240 ad report rows, 433,260 settings rows (420,000 inactive). It was 1.2 GB on disk, with at least 159 GB free. No page has a saved Check, so `checks` found none, and **the 180 Checks that the page would run next are not included in any time below**.
- **Setup:** MySQL 8.0.42 (already installed), 127.0.0.1:3336, its own folder, 512 MB buffer pool, no binary log. Each code version ran in its own warm PHP processes, which call the controller directly. There was no middleware, web server, network or browser. Cold clears the whole cache before each measurement. Expired clears only the saved New ads keys. Repeat clears nothing. Nothing else of mine was running during the timing tests, but other programs on this computer may have been. MySQL keeps data in memory, so cold means a cold cache, not cold data.
- **Cache:** a file store that counts its calls. It serializes values, as Redis does. `many()` reads one file per key, while Redis does it in one network call, so the cache times differ on production. **A lock here is a file that `add()` creates or takes over once it has expired, while Redis uses one atomic `SET NX`.** This shows that the code uses the lock, but not how Redis locks behave.
- **Rounds:** 20 for each case. The order of the kinds moved one place every round. The first cold round came from a short trial run of the same measurements. Each run started with loads that load the classes and fill the caches; those are not counted.

| Case | Code and request | Loads | Average ms | Maximum ms | Over 10 / 30 / 60 s | Queries | Query ms | Rows examined | Cache calls | Peak MB |
|---|---|---|---|---|---|---|---|---|---|---|
| cold | **base full** | 20 | 6,870 | 7,482 | 0 / 0 / 0 | 593 | 4,311 | 2,802,143 | 1,536 | 108 |
| cold | **new first** | 20 | **1,096** | **1,325** | 0 / 0 / 0 | 22 | 577 | 890,393 | 5 | 110 |
| cold | new full | 20 | 6,281 | 7,299 | 0 / 0 / 0 | 412 | 4,149 | 2,357,198 | 374 | 110 |
| cold | new stats | 20 | 209 | 335 | 0 / 0 / 0 | 11 | 185 | 72,693 | 4 | 104 |
| cold | new checks | 20 | 1,072 | 1,530 | 0 / 0 / 0 | 31 | 1,047 | 866,440 | 5 | 104 |
| cold | new ads, all 12 requests | 20 | 4,488 | 4,787 | 0 / 0 / 0 | 912 | 2,739 | 981,262 | 492 | 104 |
| cold | new ads, one request | 240 | 374 | 479 | 0 / 0 / 0 | 76 | 228 | 81,772 | 41 | 104 |
| cold | new, every value shown | 20 | 6,568 | 7,317 | 0 / 0 / 0 | 976 | 4,418 | 2,810,788 | 506 | 110 |
| expired | **base full** | 20 | 6,375 | 7,047 | 0 / 0 / 0 | 398 | 4,279 | 2,287,798 | 630 | 108 |
| expired | **new first** | 20 | **678** | **804** | 0 / 0 / 0 | 19 | 144 | 457,127 | 4 | 110 |
| expired | new full | 20 | 6,263 | 6,926 | 0 / 0 / 0 | 398 | 4,229 | 1,856,108 | 368 | 110 |
| expired | new stats | 20 | 52 | 216 | 0 / 0 / 0 | 8 | 41 | 15,611 | 1 | 104 |
| expired | new checks | 20 | 1,508 | 2,120 | 0 / 0 / 0 | 23 | 1,489 | 866,402 | 3 | 104 |
| expired | new ads, all 12 requests | 20 | 4,374 | 4,848 | 0 / 0 / 0 | 900 | 2,697 | 976,316 | 492 | 104 |
| expired | new ads, one request | 240 | 365 | 465 | 0 / 0 / 0 | 75 | 225 | 81,360 | 41 | 104 |
| expired | new, every value shown | 20 | **6,980** | **9,111** | 0 / 0 / 0 | 950 | 4,621 | 2,308,334 | 500 | 110 |
| repeat | **base full** | 20 | 1,359 | 2,387 | 0 / 0 / 0 | 98 | 745 | 1,326,252 | 197 | 108 |
| repeat | **new first** | 20 | **657** | **681** | 0 / 0 / 0 | 19 | 129 | 457,127 | 4 | 102 |
| repeat | new full | 20 | 1,221 | 1,281 | 0 / 0 / 0 | 97 | 600 | 890,995 | 188 | 102 |
| repeat | new stats | 20 | 20 | 160 | 0 / 0 / 0 | 7 | 11 | 4,942 | 1 | 96 |
| repeat | new checks | 20 | 555 | 1,156 | 0 / 0 / 0 | 23 | 536 | 866,402 | 3 | 96 |
| repeat | new ads, all 12 requests | 20 | 356 | 393 | 0 / 0 / 0 | 300 | 89 | 14,760 | 312 | 96 |
| repeat | new ads, one request | 240 | 30 | 42 | 0 / 0 / 0 | 25 | 7 | 1,230 | 26 | 96 |
| repeat | new, every value shown | 20 | **1,644** | **1,752** | 0 / 0 / 0 | 349 | 724 | 1,339,675 | 320 | 102 |

Except for the loads and maximums, the numbers are averages. When a kind makes several requests, its numbers (except peak memory) are sums. Its time is also the sum of its requests, except "every value shown", which is the time a person waits: the first answer, then stats and checks together, then the 12 new ads requests one after another. "Rows examined" is MySQL's own count for the connection, plus about 209 rows for the measuring query.

**Every value:** it was 0.3 s faster than the base cold, but **0.6 s slower expired and 0.3 s slower on a repeat load**, on average. The new code makes more queries (976, 950 and 349, where the base makes 593, 398 and 98). Most of these are in the new ads requests. They each read the page list and settings, and they set and reset the time limit. In the expired case, the new maximum was 9.1 s, and the base's was 7.0 s.

**Target (S-337.6.2), an average of at most 2 s and a maximum of 5 s: met** by the first answer in all three cases: 1,096 / 1,325 ms cold, 678 / 804 ms expired, 657 / 681 ms on a repeat load. With five people, it was also met (889 / 946 ms, below). With a 5 s step, it is above 5 s, as expected. These numbers hold only for this computer. The slowest query in the cold first answer is `preload()` (460 ms in the plan run).

**A step delayed by 5 s** (3 cold loads each): the base's full answer went from 6,913 ms to 11,956 ms on average (maximum 12,047 ms, 3 of 3 over 10 s, none over 30 s). **The new first answer went from 1,091 ms to 5,810 ms** (maximum 5,811 ms, none over 10 s), so it grew by 4.7 s, less than the delay. The two delays that were timed, 0 and 5 s, were measured in turn. The order of the base and the new code changed every round.

**Five people at once, cold** (4 runs; 20 loads for each code version, each person with their own PHP processes):

| | Average | Maximum | Over 10 / 30 / 60 s |
|---|---|---|---|
| Base full answer (the list and every value) | 7,882 ms | 8,045 ms | 0 / 0 / 0 |
| New, first list | **889 ms** | **946 ms** | 0 / 0 / 0 |
| New, every value (without the missing Checks) | **14,695 ms** | **18,284 ms** | **20** / 0 / 0 |

- **Calculations of the same page at the same time: none** in any of the 4 runs. In each, the new code ran the calculation 300 times for 60 pages: once for each person and page, many of them from the caches. At the base, every request calculates on its own. The base count isn't measured.
- **Why every value takes longer:** a person who gets `pending` waits 5 s before asking again, as the spec says. In the two runs that counted the answers, there were 253 and 266 pending answers and 300 `ok` ones. This is the cost of calculating each page once, on this data. A shorter wait is a decision for the owner. It wasn't tried.
- **Most at once:** 5 web requests and 5 database connections at the base, and **10 of each** with the new code (stats and checks run together). MySQL's connections were counted with `Max_used_connections`, without the one that measured.
- The first 5-person run was before its calculation log was fixed (it recorded 0). It isn't in these numbers.

### 5. Final SQL and plans of the first answer (S-337.6.4)

On MySQL 8.0.42 with the data above, with a cold settings cache (`pages337.php explain`, 1,155 ms in that run). The reviewer still has to check them on production-size data. "Rows" is MySQL's count for one run of the query, minus about 209 for the measuring query. `page_settings_provider_key_active_index` is P, and `page_settings_page_name_provider_key_active_index` is N.

| Runs | SQL (MySQL; `?…` is a list) | Plan | Rows |
|---|---|---|---|
| 1 | ``select * from `employee_profiles` where `employee_profiles`.`user_id` = ? and `employee_profiles`.`user_id` is not null limit 1`` | `ref`, user_id key | 1 |
| 2 + 2 | ``select exists (select 1 from information_schema.tables where table_schema = schema() and table_name = 'app_settings' and table_type in ('BASE TABLE', 'SYSTEM VERSIONED')) as `exists` ``, and the same for `'chatbot_flows'` | dictionary tables, `eq_ref` | 6 |
| 1 | ``select `value` from `app_settings` where `key` = ? limit 1`` | no matching row | 0 |
| **1** | **``select distinct `key` from `page_settings` where `provider` = ? and `active` = ?``** | **`ref` on P (provider only), estimate 211,013, Using where; Using index** | **about 431,700** |
| 1 | ``select `page_name`, `key` from `page_settings` where `provider` = ? and `key` in (?…) and `active` = ? and `page_name` != ? order by `id` asc`` | `range` on P, filesort | 720 |
| 3 | the same, with `` `key` in (?)`` | `ref` on P | 180 |
| 1 | ``select * from `page_settings` where `active` = ? and `provider` in (?…) and `key` in (?…) order by `id` asc`` | `range` on P, filesort | 23,760 |
| 1 | ``select `name`, `id` from `chatbot_flows` `` | `index` | 20 |
| 1 | ``select column_name as `name`, data_type as `type_name`, column_type as `type`, collation_name as `collation`, is_nullable as `nullable`, column_default as `default`, column_comment as `comment`, generation_expression as `expression`, extra as `extra` from information_schema.columns where table_schema = schema() and table_name = 'chatbot_flows' order by ordinal_position asc`` | dictionary tables, temporary, filesort | 49 |
| 1 | ``select `template_code`, `id` from `chatbot_flows` where `template_code` is not null`` | `range` | 0 |
| **1, cold only** | **``(select `id`, `provider`, `key`, `value`, `is_secret`, `page_name` from `page_settings` where `page_name` in (?…) and `active` = ?) union all (select null as `id`, null as `provider`, null as `key`, null as `value`, null as `is_secret`, `page_name` from `page_settings` where `page_name` like ? group by `page_name`)``** | **table scan (`ALL`, estimate 422,027); the second part `range` on N, estimate 1** | **433,260** |
| 1 | ``select MAX(id) AS id from `page_settings` where `provider` = ? and `key` = ? and `is_secret` = ? and `value` not like ? group by `page_name` `` | `ref` on P, temporary | 60 |
| 1 | ``select `page_name`, `value`, `is_secret` from `page_settings` where `provider` = ? and `key` = ? and `id` in (?…) order by `id` desc`` | `ref` on P, filesort | 120 |
| 1 | ``select `value`, `key` from `app_settings` where `key` like ?`` | `range` | 0 |
| 1 | ``select `page_name`, `value` from `page_settings` where `provider` = ? and `key` = ? and `active` = ? and `page_name` != ? order by `id` asc`` | `ref` on P | 180 |
| 1 | ``select `page_name`, `key`, `value` from `page_settings` where `provider` = ? and `key` in (?…) and `active` = ? order by `id` asc`` | `range` on P, filesort | 0 |
| 1 | ``select `name` from `chatbot_flows` order by `name` asc`` | `index` | 20 |

The two in bold read inactive history or a whole large table:
1. **`SELECT DISTINCT key`:** it reads all the chatbot entries of P, about 431,700 of them, including the inactive ones. It took 70 ms in this run. Likely smallest fix: a short cache (staff could see an old column until it ends), or an index on (provider, active, key). Neither was built or tested.
2. **`preload()` with a cold cache:** it reads the whole table (433,260 rows), including the history, in 460 ms. Spec 333 found the same. With the settings in the cache, this query doesn't run. Likely smallest fix: put fewer pages in each statement so MySQL uses N, or an index that starts with `active`. Neither was built or tested.

The other queries in the table read between 0 and 23,760 rows, and none of them reads inactive history beyond an index range. The `stats` and `checks` parts weren't included in the plans. `checks` still runs the whole-site `prints()` (about 866,400 rows for the whole part).

### 6. Browser checks

`node tests/perf/browser337.mjs` used the installed Chrome (headless) and `serve337.php`, a local web server with the made-up data. Every request is made as the made-up CEO, so no one signs in. No outside host could be reached. **14 of 14 passed on the final run:** the held-back values; the order of the requests; typing in the dialog while stats and checks arrive (the text, focus, dialog, row and tick stay); typing in an image cell with the Ad groups open while the new ads arrive (the text, focus, scroll, panel and row stay); the new ads badge; failed parts (four values `Unavailable`, no automatic Check, no details, and the search box still works); Retry for stats; a 390 px wide screen; no script errors.

- **In the first run, one check failed:** the row was a new element after typing in the dialog. The dialog saves by itself after 0.8 s, and a save always builds its page's row again. The test now waits for that save, and a control check shows that the row changed while both parts were still held back. After that, the same row stays in place when the parts arrive.
- **A script error that the base also has:** one run logged "The node to be removed is no longer a child of this node", because the screenshots briefly resized the page. A separate test opened an image cell for editing and then resized the window from 1400 px to 900 px. The error came up **3 of 3 times on the base and 3 of 3 times with this branch**. The redraw on resize removes the open input, and its `blur` event starts another redraw. It isn't fixed, because it's outside this spec. A late part never redraws the table during an edit. That test script was in the scratchpad and isn't committed.
- **Screenshots, with made-up data only:** `docs/specs/337-1-held-back.png`, `337-2-typing-when-ads-arrive.png`, `337-3-failed.png`, `337-4-phone-held-back.png` and `337-5-phone-failed.png`. Uncropped shots showed this computer's real disk use in the header. They were never committed and are deleted. The saved ones show only the chatbot panel.
- **What they don't prove:** the real look. Tailwind isn't installed here and nothing was downloaded, so a small stand-in stylesheet was used. In the 390 px shots, the fixed Page column covers the Check value, and the Chats today value is cut off; the page itself scrolls sideways. Because of the stand-in styles, I can't tell whether that happens on the real site. Screen readers, a real phone, other browsers, the Check filter, an open filter menu, saving after a failure, and real 401, 403, 419 or 429 answers weren't checked in a browser. Those four answers are tested in Node.

### 7. The rest

- **Stories:** S-337.1 to S-337.6 are in `qa/stories.md`.
- **Merge danger** is below. The branch is pushed. The final commit is in the report, because a file can't contain its own commit's hash.

## Story changes

S-337.1 to S-337.6 were added to `qa/stories.md` as slice 337. S-337.5 is marked as stopped. No other story changed. The expected value that changed for S-336.4.1 is explained above.

## Rulings

- **New ads start after the first answers of stats and checks,** whether they succeed or fail. The retry after 5 s runs on its own. Waiting for it would let one failed part hold up another. Because of this, the new ads can start before a failed part is retried, and a retry can overlap a new ads request. A part that never answers would still hold them up, as the order in the spec requires.
- **A pending page is tried 6 times in all** (5 times again after the first). The spec has both "asked again … at most 6 times" and, in case 3.3, "tried at most 6 times", and 6 in all is within both.
- **A `failed` new ads page is also tried once more, on its own.** While a timeout is remembered (60 s), it gets `failed` straight away. So a Retry in that time doesn't start a new calculation.
- **After a 401, 403, 419 or 429, no more new ads requests are sent** for that load. The remaining pages become `Unavailable` until someone presses Retry. Requests of other parts that are already open still finish.
- **A page added or removed between the answers:** a page that's missing from `stats` is shown as `Unavailable`. A page that's missing from `checks` counts as having no saved Check. A batch with a page that's no longer listed gets 422 and nothing is calculated; each page in it is then tried alone.
- **A person's Check that isn't finished when a newer load starts** is dropped, because it may be from before a save. The page is checked again with a GET and shows `Checking…` in the meantime. A saved result never replaces it.
- **The Check filter:** while `checks` has no good answer, a page without a Check always stays in the list, every kind of Check can be picked, and the count says how many pages are shown because their Check isn't known. When the Checks arrive, the list is filtered again, but not while someone is typing or has the focus in the table. In that case, it happens after the focus leaves. Rows that no longer match are then hidden, so the list can move. No client-side sort uses the four values.
- **If a reload fails,** waiting values become `Unavailable`, and Retry still works. Values that are already shown stay, with the present error message. If some Checks were still missing, the whole Check part counts as failed. A load that's replaced by a newer one ends with the newer one, so code that waits for it gets the newest list.
- **A person switches a page to Ad-based:** its count is requested, where at the base it stayed blank until a reload. `not_ad` shows no badge, as for a Page-based page. The select keeps its value until the next list.
- **Throttle:** 240 a minute per user for the whole new route. A load with 60 Ad-based pages makes 14 requests, plus retries.
- **Page names are matched by `pageKey()`,** as in the other routes, because middleware trims the query. The answer uses the listed spelling.
- **Duplicate query:** once per snapshot, until a write. Outside a snapshot, it runs every time, as today.
- **Snapshot:** at the start of the outermost snapshot, what was remembered before it is dropped, so it can't hold an older copy. Each extra request opens one. `new_ads` loads only the pages it was asked for, and `stats` and `checks` don't read settings page by page.
- **In the first answer, `ad_based_pages` in the timer line is 0,** because it counts the pages that had their new ads calculated (spec 336's rule). The line format is the same. The part line goes through a separate message and has no page names. Its time starts after the access and input checks.
- **Errors in New ads are reported with only the exception's class,** because the message can contain SQL and page names. Timeouts aren't reported. Errors in `stats` and `checks` go to Laravel's handler, as `data()` errors do. The handler may write exception details to the server log, but the screen never shows them.
- **Speed scripts are committed,** so the reviewer can repeat the runs. `prints337.php` is only the proof for the stopped part.

## Merge danger

- **Risk:** the chatbot pages screen, and `PageSettings`, which the live chatbot also uses. Its normal reads make no extra cache call or query. The snapshot is off unless the list opens it. This part is tested with a still and a slow clock, nested use, an exception, rollbacks and a second request.
- **Release steps, in this order:** put the new files in place together, build the route cache again (`php artisan route:cache`) if the site uses one, clear the compiled views (`php artisan view:clear`), then reload PHP-FPM. **The route cache matters:** the new page uses the name `chatbot.data.extra`. With an old route cache, `/chatbot/pages` fails with a 500 until it is built again. Keep that window short. There is no migration. The usual restart of queue workers and the scheduler isn't needed for this to work, because the saved settings format and locks didn't change, but it keeps all processes on the same code.
- **Old and new code together:** an old tab uses `/chatbot/data` without `first` and gets the full answer. A new tab on an old server gets an answer without `later`, uses it, and never calls the new route. During a partial release, a new tab can get the first answer and then reach an old server. The parts then show `Unavailable` (after one retry for a 404 or 500), and the list still works. An old tab that gets the full answer also waits for everything, as before.
- **Old processes writing settings:** this can't make a saved print wrong, because no print is saved. Old workers raise the generation and delete the page's settings cache as before. A snapshot can still show a value that is older than another process's write, until its request ends (seconds, or longer if the request is slow). At the base, the same could happen for up to 2 s. Only the list screen uses it.
- **A cleared Redis:** the next loads are cold. Locks and timeout marks disappear, so two processes can calculate the same page at the same time. The number is still right, because it isn't cached. Settings are read from the database again. The present caches behave as before.
- **First load after the release:** no new cached values have to be built, so the first answer is like any other. If Redis was also cleared, it is cold (about 1.1 s in the local runs), and the parts then fill their present caches. Saved Checks keep working, because the prints are unchanged.
- **Most work one person can start:** for a load: one list request, one stats, one checks, and one new ads request at a time, with at most 5 pages each, plus the retries (which can overlap). Then come at most two Checks at a time, as today. Aborting a request in the browser doesn't stop PHP on the server, so fast reloads can overlap. The new route allows at most 240 requests a minute per user, counting every part. `data()` has no throttle, as before. Each checks request still runs the whole-site prints (about 1 s and 866,400 rows in the local runs), and no lock limits how many run together. At the base, every full load ran them too. One page's New ads runs in only one process at a time, unless a lock is lost or lasts longer than 25 s.
- **Five people:** in the local runs, at most 10 web requests and 10 database connections ran at once (5 at the base). With retries or Checks, there can be more. **Every value took 14.7 s on average (base 7.9 s), and all 20 loads took over 10 s.** Before the release, check that PHP-FPM and MySQL have room for the extra requests. This wasn't checked on production.
- **Reverting:** revert 5ead26f8 and 6e31254f together, and the later test, script and document commits if they should go too. The tests in 09b34a46 and 4bf8f416 depend on them, so revert those as well, or the suite will fail. Then rebuild the route cache, clear the compiled views and reload PHP-FPM. Open new tabs then get the full answer on their next load, without `later`. Parts that are still open show `Unavailable` if their route is gone. Nothing in the cache needs to be deleted: the New ads lock ends within 25 s, and the timeout mark and the log marks within 60 s.
- **Incepxion cherry-pick:** pick the commits in order from 4c044df2. `git diff 4bb74a00 b474d72a` (the local `release/incx-b7` branch, not the running site) shows that every product file that this branch changes, plus `ChatbotPageCheck`, `ResponseSpeed` and `PagesListTimerTest`, is the same there. Of the files compared, only `qa/stories.md` differs, so expect a conflict only there. The cherry-pick itself wasn't tried, and the tests weren't run there. The files are the nine product files in the list below, the four test files (one changed), the five files in `tests/perf`, the spec, this result, the screenshots and the stories. Check again before the pick if that branch moves. The same release and restart steps apply there.
- **Check after release (read-only):** a person opens the Chatbot pages list once, as usual. If the list takes 10 s or more, the **spec 336 read command in its result works as it is**, because the line and its message are the same. It wasn't run again for this spec. In its output, `chat_stats`, `check_prints`, `cached_checks` and `new_ads` show 0 for a first answer, and so does `ad_based_pages`. A missing line can also mean a shorter load, another line in the last 60 s, or a log level above `warning`. A slow part has its own line. This command prints only its own small JSON, which holds the part's name, numbers, status counts and maybe an exception class. It wasn't run on a real log:

```bash
tail -qc 300000000 $(ls -tr storage/logs/laravel*.log | tail -2) | grep -aoE 'Chatbot pages list part slow \{.{0,400}\}' | tail -n 5
```

### Blocks, mistakes and clean-up

- **No permission check, classifier, hook or "no verdict" message blocked or denied any command.**
- **The spec's stop condition** stopped one part: the saved prints.
- **Failed tool commands (none changed the product):** Python isn't installed, so the first plan edit failed and nothing was written or pushed. Three long inline scripts failed: Bash could not parse two of them (exact text: ``/usr/bin/bash: -c: line 62: unexpected EOF while looking for matching `''``, and the same at line 84), and one edit script did not find its text (`Error: not found`). I then used files written with the Write tool, or the Edit tool. Two attempts to add a backslash to a test failed, so I imported the class instead.
- **Script mistakes found and fixed:** the cache store was used before it existed; the worker printed nothing, so a first speed run hung and was stopped with its task ID (it left no process and saved no numbers); the calculation log recorded 0, so that five-person run was left out; the local server set the user before the request existed. After each run, the two browser ports were checked and closed.
- **Long commands:** the test run of the first 164 files and the hung speed run went past the tool's 180 s limit, so the tool moved them to the background. The test run ended by itself (the exit code 1 came from `grep` finding no failures). The other timing runs were in the foreground, one at a time. The test MySQL ran as a background task until its shutdown.
- **Clean-up:** only the MySQL on port 3336 was shut down, after its data folder was checked. It ended with "Normal shutdown". Its data folder, the test cache, sessions and logs, and the temporary base worktree (`storage/framework/testing/base337`, with its copy of `vendor`) are deleted. That worktree was registered in the main repository while it existed and then removed, as the rules allow. Ports 3336, 8337 and 9377 are closed, and no process of mine is running. The MySQL on port 3306 was never used. Some result copies and helper scripts are still in the session's scratchpad.
- **Process note:** the browser check, and the resize test that compared the base with this branch, ran after the main tests. Between them, only test scripts changed.

### Not verified

- Production: what makes the loads slow, and any effect on them. Also the plans on production-size data, Redis (its locks and its many-key reads), the PHP-FPM and MySQL limits, the real look with Tailwind, and phones.
- The full test suite, the related folders on the base, the new tests on Incepxion, and the cherry-pick.
- Postgres and MariaDB. MySQL 8.4 (production) was not used: the local version is 8.0.42.
- A network timeout, or a request that never answers. Session locking and web server queueing with parallel requests. Throttling with many people behind one login.
- Saving after the parts have failed, an open filter menu, and the Check filter in a real browser. A real restart or Redis clear in the middle of a load.
- `csv:import`, and whether production has pages with two spellings.

### git diff 4bb74a00940624b846dbeb69b946d1cdb7a7f4b7 --stat

```
 app/Http/Controllers/ChatbotController.php              | 122 +++++++++--
 app/Services/Chatbot/AdGroups.php                       |  31 ++-
 app/Services/Chatbot/NewAdsTooSlow.php                  |   8 +
 app/Services/Chatbot/PagesListTimer.php                 |  55 ++++-
 app/Services/Chatbot/PagesNewAds.php                    | 106 ++++++++++
 app/Services/ChatbotFields.php                          |   3 +-
 app/Services/PageSettings.php                           |  63 +++++-
 docs/specs/337-1-held-back.png                          | Bin 0 -> 62781 bytes
 docs/specs/337-2-typing-when-ads-arrive.png             | Bin 0 -> 50009 bytes
 docs/specs/337-3-failed.png                             | Bin 0 -> 61713 bytes
 docs/specs/337-4-phone-held-back.png                    | Bin 0 -> 21612 bytes
 docs/specs/337-5-phone-failed.png                       | Bin 0 -> 25239 bytes
 docs/specs/337-pages-list-fast.md                       | 101 +++++++++
 docs/specs/337-pages-list-fast.result.md                | 335 +++++++++++++++++++++++++++++
 qa/stories.md                                           |  54 +++++
 resources/views/chatbot/index.blade.php                 | 413 +++++++++++++++++++++++++++++++-----
 routes/web.php                                          |   1 +
 tests/Feature/Chatblast/PagesListFastScriptTest.php     | 593 +++++++++++++++++++++++++++++++++++++++++++++++++++
 tests/Feature/Chatblast/PagesListFastTest.php           | 644 ++++++++++++++++++++++++++++++++++++++++++++++++++++++++
 tests/Feature/Chatblast/PagesListTimerTest.php          |   9 +-
 tests/Feature/PageSettings/PageSettingsSnapshotTest.php | 282 +++++++++++++++++++++++++
 tests/perf/browser337.mjs                               | 169 +++++++++++++++
 tests/perf/pages337.mjs                                 | 210 ++++++++++++++++++
 tests/perf/pages337.php                                 | 349 ++++++++++++++++++++++++++++++
 tests/perf/prints337.php                                |  66 ++++++
 tests/perf/serve337.php                                 |  49 +++++
 26 files changed, 3589 insertions(+), 74 deletions(-)
```
