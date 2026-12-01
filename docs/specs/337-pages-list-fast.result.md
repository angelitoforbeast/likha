# Result: spec 337 chatbot pages list shows first

**Status:** done except S-337.5 (the saved prints), which stopped under the spec's own rule. **Amendment 1 fixes the findings of two reviews, and Amendment 2 (the last section) fixes the findings of the recheck. Where sections differ, the later one is right.** Pending the reviewer's full test run and decision; nothing released, and nothing checked on a server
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

**Short version (first round, 1da8ae58; see Amendment 1 for the current numbers and the fixes):** everything except the saved prints (S-337.5) is built. The first list takes about 1.1 s cold on this computer, where the base's full answer took 6.9 s. The reviews of this round found bugs that the tests hadn't caught (A1 to A4 and others). **The five-person numbers below came from a separate copy of the request loop, not from the page.** None of this shows what makes production slow.

Product code (no product file changed after 5ead26f8):
- **`ChatbotController`**: `?first=1` leaves out the four keys and the steps that make them, and adds `later: true`. Without it, the answer is the same as before. `extra()` is the new route's method: the access check, the part (422), then the page names (422), inside the part timer and one settings snapshot. `newAdsPages()` accepts 1 to 5 different listed pages by `pageKey()`. Text that isn't valid UTF-8 also gets 422.
- **`PagesNewAds`** (new) and **`NewAdsTooSlow`** (new): one lock per page (25 s, no waiting), no new page after 3 s (**Amendment 2: except the first one of a request**), 10 s for all reads of a page, and the 60 s timeout mark.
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
| S-337.3 (3.1 to 3.7) | pass in Node on the page's real code. **Not tested:** an open filter menu during a late part, or the Check filter in a browser. No client-side sort uses the four values | **Correction: 3.5 and 3.6 passed only against stubs. On the whole page of this round, A3 and A4 (Amendment 1) failed.**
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
- **3 s:** checked before each page (**Amendment 2: the first page of a request always starts, however slow `preload()` was**). A page that starts at 2.999 s can still use its whole 10 s. So with no lock wait, one request can take about 13 s plus its PHP time.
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

**Five people at once, cold** (4 runs; 20 loads for each code version, each person with their own PHP processes): **Correction: these numbers came from a separate copy of the request loop in the script, not from the page's `ListParts`. Amendment 1 replaces them, and also the "every value shown" and "new ads" numbers in the table above.**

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

- **New ads start after the first answers of stats and checks,** whether they succeed or fail. The retry after 5 s runs on its own. Waiting for it would let one failed part hold up another. Because of this, the new ads can start before a failed part is retried, and a retry can overlap a new ads request. A part that never answers would still hold them up, as the order in the spec requires. **Changed by Amendment 1 (A5): or after 15 s.**
- **A pending page is tried 6 times in all** (5 times again after the first). The spec has both "asked again … at most 6 times" and, in case 3.3, "tried at most 6 times", and 6 in all is within both. **Changed by Amendment 1 (A6): the waits are 1, 2, 4, 8 and 12 s, and an answer that finishes another page uses no try.**
- **A `failed` new ads page is also tried once more, on its own.** While a timeout is remembered (60 s), it gets `failed` straight away. So a Retry in that time doesn't start a new calculation.
- **After a 401, 403, 419 or 429, no more new ads requests are sent** for that load. The remaining pages become `Unavailable` until someone presses Retry. Requests of other parts that are already open still finish.
- **A page added or removed between the answers:** a page that's missing from `stats` is shown as `Unavailable`. A page that's missing from `checks` counts as having no saved Check. A batch with a page that's no longer listed gets 422 and nothing is calculated; each page in it is then tried alone.
- **A person's Check that isn't finished when a newer load starts** is dropped, because it may be from before a save. The page is checked again with a GET and shows `Checking…` in the meantime. A saved result never replaces it.
- **The Check filter:** while `checks` has no good answer, a page without a Check always stays in the list, every kind of Check can be picked, and the count says how many pages are shown because their Check isn't known. When the Checks arrive, the list is filtered again, but not while someone is typing or has the focus in the table. In that case, it happens after the focus leaves. Rows that no longer match are then hidden, so the list can move. No client-side sort uses the four values. **Changed by Amendment 1 (A4): the last known kind still filters during a reload, and Select all skips pages whose kind isn't known.**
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
- **Release steps:** corrected. **See "Release and revert" in Amendment 2, which is complete. Every queue worker, Horizon, the sequence senders and any long-running scheduler or other PHP process must be restarted, on release and on revert; the first version of this result wrongly said that this wasn't needed.** The route cache must still be rebuilt, but the page no longer needs the new route name (B14). There is no migration.
- **Old and new code together:** an old tab uses `/chatbot/data` without `first` and gets the full answer. A new tab on an old server gets an answer without `later`, uses it, and never calls the new route. During a partial release, a new tab can get the first answer and then reach an old server. The parts then show `Unavailable` (after one retry for a 404 or 500), and the list still works. An old tab that gets the full answer also waits for everything, as before.
- **Old processes writing settings:** this can't make a saved print wrong, because no print is saved. Old workers raise the generation and delete the page's settings cache as before. A snapshot can still show a value that is older than another process's write, until its request ends (seconds, or longer if the request is slow). At the base, the same could happen for up to 2 s. Only the list screen uses it. **But a process that mixes old and new classes fails with `Call to undefined method`: see Amendment 1.**
- **A cleared Redis:** the next loads are cold. Locks and timeout marks disappear, so two processes can calculate the same page at the same time. The number is still right, because it isn't cached. Settings are read from the database again. The present caches behave as before.
- **First load after the release:** no new cached values have to be built, so the first answer is like any other. If Redis was also cleared, it is cold (about 1.1 s in the local runs), and the parts then fill their present caches. Saved Checks keep working, because the prints are unchanged.
- **Most work one person can start:** for a load: one list request, one stats, one checks, and one new ads request at a time, with at most 5 pages each, plus the retries (which can overlap). Then come at most two Checks at a time, as today. Aborting a request in the browser doesn't stop PHP on the server, so fast reloads can overlap. The new route allows at most 240 requests a minute per user, counting every part. `data()` has no throttle, as before. Each checks request still runs the whole-site prints (about 1 s and 866,400 rows in the local runs), and no lock limits how many run together. At the base, every full load ran them too. One page's New ads runs in only one process at a time, unless a lock is lost or lasts longer than 25 s. **Amendment 1 has the new limits: a third request can run beside stats and checks after 15 s, and the browser stops waiting after 60 s or 120 s while PHP goes on.**
- **Five people:** the first round's numbers came from a copy of the request loop. Amendment 1 has the current numbers: at most 10 web requests and 10 database connections at once (5 at the base), and every value at 4.9 s on average cold (base 8.0 s). Before the release, check that PHP-FPM and MySQL have room. This wasn't checked on production.
- **Reverting:** see "Release and revert" in Amendment 2. The product commits to revert, newest first, are 1ba94df1, 37fd51d8, c8b17203, 5ead26f8 and 6e31254f, with the tests that depend on them.
- **Incepxion cherry-pick:** pick the commits in order from 4c044df2. `git diff 4bb74a00 b474d72a` (the local `release/incx-b7` branch, not the running site) shows that every product file that this branch changes, plus `ChatbotPageCheck`, `ResponseSpeed` and `PagesListTimerTest`, is the same there. Of the files compared, only `qa/stories.md` differs, so expect a conflict only there. The cherry-pick itself wasn't tried, and the tests weren't run there. The files are the nine product files in the list below, the four test files (one changed), the five files in `tests/perf`, the spec, this result, the screenshots and the stories. Check again before the pick if that branch moves. The same release and restart steps apply there. **Amendment 1 adds commits: pick to the end of the branch, and use the corrected restart steps there too.**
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

## Amendment 1

Two independent reviews of 1da8ae58 led to `337-amendment-1.md`. **Built and tested; nothing released.** Where this section and an earlier one differ, this one is right. S-337.5 is still stopped, and `ChatbotPageCheck` is unchanged. Product commits: **c8b17203** (section C, the server) and **37fd51d8** (sections A and B, the page). No product file changed after 37fd51d8.

### What was wrong, and is it real?

All four A findings are real. On the unchanged page of 1da8ae58, run as a whole, this happened:
- **A1:** after one failed Check, the page threw `Cannot read properties of undefined (reading 'map')` and the cell stayed on `Checking…`. **The next save sent 0 POSTs.** Search threw the same error and hid no row.
- **A2:** a person's failed Check blocked the saved result and the queue.
- **A3:** after Escape, Enter or leaving the box, the text box stayed. Typing in it crashed its own handler (`Cannot read properties of null (reading 'timer')`), so nothing was saved.
- **A4:** with a Check filter on, a reload showed all 6 pages instead of 2, so Select all and paste would have taken all 6.

The other findings that were to be tested first (A5, A6, B7, C15) failed on the old code too, and so did B8 to B14, C16 and C17. No finding turned out to be wrong.

### How the tests changed

**The first tests didn't run the page.** They ran parts of its script against stubs. That is why they passed while the page was broken, and **why 3.5 and 3.6 had only been shown against stubs.** `tests/js/pages-screen.cjs` is a small DOM for Node. It runs the **whole** script of the page (no function replaced), with the real `chatbot-paste.js` and `chatbot-adgroups.js`, on the server's own HTML and its own `?first=1` row. It has bubbling, focus, the `blur` that Chrome sends when a focused element is removed, and a fake clock. Every request waits for the test's answer. It has no layout: the test gives the sizes, and rows are built without `IntersectionObserver`. `PagesScreenTest` and `PagesScreenPartsTest` use it. The 19 block tests stay, for what they cover, and follow the new names and waits.

| Tests | Runs | Red on 1da8ae58 |
|---|---|---|
| `PagesScreenTest` (A1 to A4) | 12 | 11. The other is the check that the harness runs the page: it opens the list, loads the parts and saves an edit |
| `PagesScreenPartsTest` (A5 to B14, and the one-line changes) | 37 | 24 of the first 31. The other 7 check what must stay: a failure at 10 s or sooner is retried (2), a new load ends the old limits (there were none), and four one-line changes. The last 6 runs were added after the fixes, for gaps that the mutation runs found, and were not run on 1da8ae58 |
| `PagesListFastTest` (section C added: 5) | 25 | C15, C16 and C17. The two C18 tests there are the missing proof and were green |
| `PageSettingsSnapshotTest` (C18 added: 1) | 9 | none of the added ones: `once()` was already right |
| `PagesListFastScriptTest` | 19 | not applicable. Two values changed: its harness has the new names (the shuffle is fixed there), and the waits of S-337.3.3 are now 1, 2, 4, 8 and 12 s. The first answer in that test finishes another page, so it uses no try |

**A false red, corrected:** the first two versions of the "a pending answer uses no try" test did not show the fault. The first passed on the old page. The second failed on the old page and on the fixed page alike, because it asked for its page at most 6 times. I had already called it red. With 120 pages, it passes on the fixed page, and on the real old page it fails because the page is given up after 6 tries. The B12 test (focus) also had a mistake: it saved the row that it watched. Its final version is red on the old page.

**One-line changes (mutations).** I put 54 small changes into the product code, one at a time, and ran the tests (nearly all change one line). The reviews named ten that no test caught (R1 to R10). Every one of them is now caught (R6 was also tried with one guard removed at a time: each guard makes the other unnecessary, so one alone has no effect; with both removed, it is caught):

| Change | Caught by |
|---|---|
| R1: an older list's lost connection marks the newer load as failed | `B10`, and `M_an_older_lists_lost_connection` |
| R2: a replaced Check run is still used | `M_the_late_answer_of_a_replaced_check_run` (added) |
| R3: an old load's queue still starts Checks | `M_a_replaced_check_run_is_not_used_and_the_queue…` |
| R4: the queue includes a person's page | `A2`, and `M_a_persons_check…` |
| R5: the queue runs more than once for a load | `M_the_queue_runs_once…` (added) |
| R6: the delayed start of an old load | `M_only_one_new_ads_request…` |
| R7: two pumps in one run | `B9` |
| R8: a page called `constructor` | `M_names…` (added). Without the own-key check, `constructor` is still refused, because it is a function. A page called `__proto__` would show `undefined`, so the test uses both. In the accept rule, `constructor` alone was enough to accept a wrong answer |
| R9: a late answer for a page made Page-based | `B9` |
| R10: a page missing from stats keeps its old number | `M_a_page_missing…` (added) |

In the full run, 46 of the 54 changes were caught. Three of the other 8 have no effect: the two single guards of R6, and "a timeout is retried", because a timeout (120 s) is always past the 10 s in which a retry is allowed. The other 5 could be seen by staff: R8 (twice), R10, the queue starting during a person's New ads Retry (B8), and the line of a Retry without the focus (B11). Four tests were added, and the five changes were tried again: **all 5 are caught.** R2 and R5 had been missed in a first run and got their tests before the full run.

### What changed, for each item

| Item | What changed |
|---|---|
| A1 | `fillCheck()` treats a Check without a `status` as no result: it shows the error and `Check again`. A good HTTP answer without a status counts as failed. |
| A2 | When a Check fails in the current load, its page leaves `mine` and loses its old result, so a good saved Check or the queue can fill it. A Check that is running or succeeded keeps its priority. |
| A3 | `paintCheck()` never writes over a `null` signature. |
| A4 | `kinds` keeps each page's last known kind from before `checks.clear()`. It only filters while `checks` isn't `ok`, and is never shown. Select all and Ctrl+A take only pages whose kind is known and matches. The range, Copy, Paste and the header box use `listed`, the rows shown by the last render. A Ctrl+A that skips pages keeps its exact pages (`sel.only`). A late part or a reload clears a range if it would cover other pages; ticked pages stay. A filter that a person changes works as at base. |
| A5 | New ads start after both first answers or after 15 s, once. Stats and checks stop at 120 s (the request is aborted, `Unavailable`, Retry, no automatic retry). Only a failure within 10 s is retried by itself. A New ads request stops at 60 s and counts as a failed answer. The timers of an old load do nothing. |
| A6 | Waits of 1, 2, 4, 8 and 12 s (27 s in all). The numbers are beside `LOCK_SECONDS` and in `ListParts`, and a test reads the real page and compares them with the 25 s. Pages are shuffled inside each group (screen, filtered list, rest), fixed for the load; the most-asked pages still go first inside a batch. A `pending` page keeps its try if the same answer finished another page (`ok` or `not_ad`). **It always ends:** each answer either finishes a page (and that job is removed), or uses a try or the one retry of every page that was asked. There are finitely many of both, unless a person starts new jobs. The test tries 25 random mixes of answers, plus a server that finishes only one page in each answer. The retry of a failed page stays at 5 s. |
| B7 | `ListParts.good()`: if the list has rows, an answer must be an object with at least one listed page as its own key. A page missing from a good `stats` shows `Unavailable`, and the stats Retry line says "of some pages". |
| B8 | `state.hold`: 401, 403 and 419 hold the automatic Checks for the whole load (a good Retry doesn't release them). 429 holds them until a person's New ads Retry has finished. Held pages say `Unavailable` with `Check again`, not `Calculating...`. |
| B9 | An answer is used only if the page's job is the same object as when the request was sent. |
| B10 | A separate status line (`list-lost`) below the notice, so the caller's message stays. It goes away with the next good list. An older load's error shows nothing. An answer with an HTTP error keeps its present notice. |
| B11 | After Retry, its line says "Check: Calculating..." and keeps the focus. When the part is done and the focus is still there, the line says "loaded." until the focus leaves. While a list loads, the Retry buttons in the box and in the rows are disabled, with "The list is loading: Retry works again after that." |
| B12 | `Calculating...` until the page's own Check starts, then `Checking…`. A repaint keeps the list closed by Escape, and the focus returns to the same control (`data-chk`). While that control doesn't exist, the cell has the focus. |
| B13 | No re-filter while a pointer is pressed. After it is released, the re-filter runs after the click. This also covers a part that arrives during a press. |
| B14 | `data-extra-url` is `route('chatbot.data')` plus `/extra`. A test compares it with `route('chatbot.data.extra')`. **An old route cache no longer breaks the screen.** The new route would still give a 404, and the parts would show `Unavailable`. |
| C15 | The counting is inside `quiet()` and only for `new_ads`. A status that isn't text isn't counted. |
| C16 | `PagesNewAds::of()` runs `preload()` first. If it fails, every page is `failed`, no lock is taken and nothing is calculated. Only the class is reported. The 3 s now include `preload()`. **Changed by Amendment 2: the first page of a request always starts; only the others don't start after 3 s. The lock check in this test couldn't fail, and now it can.** |
| C17 | Both sides use `pageKey(Str::trim($name))`. Two listed pages that match the same name give 422. |
| C18 | Tests for `once()` in a rolled-back transaction, for a timeout without a limit, and for `{}` against `[]` (the raw JSON text). |

### Rulings

- **Filter and cells:** a range or Select all uses the rows on the screen, also while the new filter waits for the focus to leave. Select all also checks the current filter, so a row that no longer matches but is still shown isn't taken. Shift+click makes a normal range over the rows shown.
- **"Known kind":** once `checks` is `ok`, a page without a Check is `Not checked`, as at base, and that is remembered as its kind.
- **A stats answer with missing pages** is accepted, and its Retry asks for all of stats. Pages that have values keep them in the meantime. If that Retry fails, all the numbers become `Unavailable`, as in the spec.
- **Retry of stats or checks by a person** can have one automatic retry too, if it fails within 10 s.
- **After a 120 s timeout, PHP may still be working,** so a person's Retry can run a second copy of the same request. `checks` has no lock.
- **The 15 s start** doesn't wait for a retry. If stats and checks are both slow, New ads run beside them, so one person can have three requests open, and more with a retry or an automatic Check.
- **If a person switches a page to Ad-based before New ads start,** its job is asked for when they start.
- **A 401, 403 or 419 hold stays after a failed reload.** The next good list clears it.

### Measurements (section E)

**Made-up data on one computer. This does not show that the 50 s loads on production are fixed, or what causes them.** Same data and MySQL 8.0.42 as before (port 3336, own data folder, 1.2 GB; about 160 GB of free disk). Warm PHP processes called the controller directly, without middleware, a web server, network or browser. The cache and locks are files, not Redis. Base and new took turns, in changing order (the runs for new code only, with slow pages and leftover locks, did not). Nothing else of mine ran. The other suite run had ended at 06:37 (its last line says `exit=1`; it isn't mine, and I didn't read the rest). The runs started at 06:59. Other programs may have been active.

**The numbers of the first result for five people, and its "every value" numbers, came from a separate copy of the request loop in the script, not from the page.** The script now reads the page's own `list-parts` block from the Blade file and runs it, with its order, shuffle, waits, tries, limits and aborts. Only its surroundings are made: the first 6 pages of the list count as "on the screen" (2 of them are Ad-based), and the missing-Check queue starts but its Checks aren't run. **They aren't part of any number.** As in PHP, a request that the browser gave up on goes on in its process. Each person had 4 processes, and no request waited for a free one. The base has no separate parts, so its "every value" is its full answer. In the runs with a held part, only the new code's part was held. In the runs with slow pages, the new code waits (`usleep`) before a page that isn't in the cache of seen ads; this takes the time, but not the load, of a slow database, and doesn't reach the 10 s limit.

| Case | Code | What | Loads | Average ms | Maximum ms | Over 10 / 30 / 60 s |
|---|---|---|---|---|---|---|
| One person, cold | base | full answer | 20 | 6,952 | 7,364 | 0 / 0 / 0 |
| | new | first list | 20 | **1,140** | **1,351** | 0 / 0 / 0 |
| | new | every value | 20 | 6,882 | 7,763 | 0 / 0 / 0 |
| One person, expired | base | full answer | 20 | 6,297 | 6,638 | 0 / 0 / 0 |
| | new | first list | 20 | **715** | **820** | 0 / 0 / 0 |
| | new | every value | 20 | **6,813** | 7,146 | 0 / 0 / 0 |
| One person, repeat | base | full answer | 20 | 1,369 | 2,421 | 0 / 0 / 0 |
| | new | first list | 20 | **701** | **745** | 0 / 0 / 0 |
| | new | every value | 20 | **1,883** | 1,945 | 0 / 0 / 0 |
| **Five people, cold** | base | full answer | 20 | **8,022** | 8,439 | 0 / 0 / 0 |
| | new | first list | 20 | 1,326 | 1,614 | 0 / 0 / 0 |
| | new | **every value** | 20 | **4,870** | 5,703 | 0 / 0 / 0 |
| **Five people, expired** | base | full answer | 20 | **7,484** | 7,651 | 0 / 0 / 0 |
| | new | first list | 20 | 746 | 821 | 0 / 0 / 0 |
| | new | **every value** | 20 | **4,598** | 4,956 | 0 / 0 / 0 |
| Five people, cold, stats held 20 s | base (nothing held) | full answer | 20 | 8,159 | 8,527 | 0 / 0 / 0 |
| | new | first list | 20 | 1,441 | 1,518 | 0 / 0 / 0 |
| | new | every value | 20 | 21,728 | 21,775 | 20 / 0 / 0 |
| Five people, cold, checks held 20 s | base (nothing held) | full answer | 20 | 8,287 | 8,745 | 0 / 0 / 0 |
| | new | first list | 20 | 1,133 | 1,440 | 0 / 0 / 0 |
| | new | every value | 20 | 23,063 | 23,242 | 20 / 0 / 0 |
| One person, cold, 1.5 s per uncached page | new | first list | 3 | 1,166 | 1,232 | 0 / 0 / 0 |
| | new | every value | 3 | 98,105 | 98,230 | 3 / 3 / 3 |
| Five people, cold, 1.5 s per uncached page | new | first list | 15 | 1,226 | 1,345 | 0 / 0 / 0 |
| | new | every value | 15 | 22,727 | 23,150 | 15 / 0 / 0 |
| One person, cold, 4 s per uncached page | new | first list | 2 | 1,162 | 1,216 | 0 / 0 / 0 |
| | new | every value | 2 | 249,247 | 249,297 | 2 / 2 / 2 |
| Five people, cold, 4 s per uncached page | new | first list | 10 | 1,667 | 1,844 | 0 / 0 / 0 |
| | new | every value | 10 | 53,554 | 54,682 | 10 / 10 / 0 |
| One person, cold, two leftover 25 s locks | new | first list | 3 | 1,139 | 1,270 | 0 / 0 / 0 |
| | new | every value | 3 | 34,691 | 35,080 | 3 / 3 / 0 |
| One person, cold, a step of 0 s / 5 s | base | full answer | 3 + 3 | 6,760 / 11,822 | 7,004 / 11,949 | 0 / 0 / 0; 3 / 0 / 0 |
| | new | first list | 3 + 3 | 982 / 5,867 | 1,144 / 5,878 | 0 / 0 / 0 for both |

The first list takes 2 s or less on average and 5 s or less at most in every case except the 5 s step (5,867 ms on average, 5,878 ms at most: it includes the 5 s).

**Load, by case** (the extra requests are stats, checks and New ads; the list itself has no throttle):

| Case (new code) | Runs | Most web requests at once (base) | Most database connections at once (base) | `pending` answers / all answers | Pages `Unavailable` | Calculations / same page at the same time | Extra requests per person | Most extra requests in any 60 s: one person / everyone on one login |
|---|---|---|---|---|---|---|---|---|
| One person, cold / expired / repeat | 20 each | 2 (1) | 2 (1) | 0 / 1,200 each | 0 | 1,200 / 0 each | 14 | 14 / 14 |
| Five people, cold | 4 | 10 (5) | 10 (5) | 82 / 1,282 | 0 | 1,200 / 0 | 15 to 21 | 21 / 92 |
| Five people, expired | 4 | 10 (5) | 9 (5) | 90 / 1,290 | 0 | 1,200 / 0 | 15 to 20 | 20 / 92 |
| Five people, stats held 20 s | 4 | 10 (5) | 10 (5) | 75 / 1,275 | 0 | 1,200 / 0 | 14 to 20 | 20 / 87 |
| Five people, checks held 20 s | 4 | 10 (5) | 10 (5) | 88 / 1,288 | 0 | 1,200 / 0 | 14 to 20 | 20 / 89 |
| One person, 1.5 s a page | 3 | 2 | 2 | 249 / 429 | 0 | 180 / 0 | 33 | 21 / 21 |
| Five people, 1.5 s a page | 3 | 10 | 10 | 194 / 1,094 | 0 | 900 / 0 | 16 to 20 | 20 / 92 |
| One person, 4 s a page | 2 | 2 | 2 | 440 / 560 | 0 | 120 / 0 | 62 | 17 / 17 |
| Five people, 4 s a page | 2 | 10 | 10 | 399 / 999 | 0 | 600 / 0 | 22 to 24 | 24 / 119 |
| Two leftover locks, one person | 3 | 2 | 2 | 41 / 221 | 0 | 180 / 0 | 27 | 27 / 27 |

No part failed, and no page was missing from a stats answer. The step runs recorded only times, not these counts. Connections were counted with `Max_used_connections`, without the one that measured. Before each run, every process closed its connection.

- **Target met:** with five people on a cold list, every value took **4,870 ms** on average, and the base **8,022 ms** in the same runs (expired: 4,598 and 7,484 ms). Before this amendment, every value took 14,695 ms in the older measurement; that script wasn't the page's code, so the two don't compare exactly. It isn't a promise for production. The shuffle lets people work on different pages, and the short first waits pick up each other's results sooner. I didn't measure their shares.
- **Goals met:** no page `Unavailable` and no page calculated twice at the same time, in any run. The overlap check is based on when each calculation started and ended in each process.
- **The 240 limit:** the most was 119 in 60 s, for five people on one login. The count includes stats, checks and New ads, but **not the missing-Check queue** (another route), later reloads, or retries by people. Many people or fast reloads on one login could still reach it.
- **Slower than the base:** for one person, every value is slower when expired (6,813 against 6,297 ms) and on a repeat load (1,883 against 1,369 ms). Cold, it's about the same (6,882 against 6,952 ms). The likely cause is the many small New ads requests. I didn't measure that on its own.
- **A held part** takes about its 20 s plus the rest, and the total follows it: the page waits for it but shows all other values. New ads start at 15 s. The 120 s limit wasn't reached in these runs; the tests cover it.
- **Slow pages:** for one person, each page has to wait for the page before it: 60 × 1.5 s = 90 s (measured 98 s), and 60 × 4 s = 240 s (249 s). The other 8 to 9 s include the first list, stats, checks, and the real calculations, whose times weren't measured separately. The list is usable in the meantime (first list at about 1.2 s). I didn't time the base with slow pages; it also calculates them one after another, inside its one answer, before it shows the list. For five people, everyone shares the pages: 23 s and 54 s.
- **Leftover locks:** both pages recovered without Retry in 3 of 3 runs, 34.1 to 35.1 s after opening. That fits the last try, 27 s after the first one (the one before it, after 15 s, was too early). The lock lasts 25 s. **The margin is about 2 s.** A lock that starts later than the first try, or a clock that is off by more, could use it up. This is the sum that the amendment sets.
- Every case ran on the product code of 37fd51d8.

The other speed numbers in the earlier sections, the plans and the settings reads, are from 1da8ae58 and weren't repeated. Section E didn't ask for them. The changes that touch them are small (`preload()` in New ads runs inside `of()`), but the numbers are older than the code.

**The real MySQL limit** (`pages337.php limits`, run again on 37fd51d8): a page with 1 ms left → `failed` in 22 ms. The limits sent were 10,000, then 1, then DEFAULT. A separate query gave error 3024, and `isTimeout()` was true. Right after that, the failed page was still `failed` and the other page gave `ok`. When the mark was cleared, both gave `ok`. After a result, a timeout and an exception, the session limit was 0. After the exception, the lock was free.

**Browser** (`browser337.mjs`, Chrome installed here, no outside hosts): **18 of 18 passed**. The four new checks:
- an image-link editor open while the Checks arrive: it stays, Escape closes it, and a new edit is sent
- the text dialog open while the Checks arrive: the dialog, its text, the focus and the row stay
- a failed Check: its error and `Check again` are shown, the next save is sent, and search hides rows
- Select all during a reload with a Check filter on: only the 2 matching pages (`337-6-select-all-while-checks-load.png`)

Two notes:
- The first run stopped at an older check. The data has no saved Checks, and under B12 a cell says `Calculating...` until its own Check starts, so the check waited for text that never changes. It now gets a made-up good answer for `checks`, and so do the four new checks.
- The saved screenshots (337-1 to 337-6) show only made-up data and the same stand-in styles as before. I looked at all six.

### Release and revert (this corrects Merge danger)

**Amendment 2 has the complete steps, with approvals, checks before and after, and what must never be done. Use those.**

**The earlier result said that restarting workers wasn't needed. That was wrong.** New `ChatbotFields` calls `PageSettings::once()`, which old `PageSettings` doesn't have. A long-running process that has loaded one of these classes from before the release and loads the other after it gets `Call to undefined method`. In `RunChatbotContentCheck`, that error is caught for each page, so **every content check can be skipped while the job counts as successful**. A revert has the same problem the other way round.

**On release, and again on revert, after all files are in place:**
1. Rebuild the route cache if the site uses one, and run `php artisan view:clear`.
2. Reload PHP-FPM. **This needs the owner's approval, which hasn't been given.**
3. Restart every queue worker and Horizon, with that site's own release procedure.
4. Restart the sequence senders, and any scheduler or other PHP process that runs for a long time.

This document names no server commands that a site's procedure doesn't have. Use that site's own procedure for each step.

**Remaining risk:** while the files are being swapped, a process can load a mix of old and new files, including the two classes above. A request in that moment can fail, and a content check can be skipped with no error. Steps 2 to 4 end it, but they don't repair a check that was already skipped. It doesn't depend on the route cache: the page no longer needs the new route name (B14). But with an old route cache, `/chatbot/data/extra` doesn't exist yet, and the parts show `Unavailable`.

**Revert:** revert the product commits from newest to oldest (1ba94df1, 37fd51d8, c8b17203, 5ead26f8 and 6e31254f), together with the test commits that depend on them (from 09b34a46 on), and then do the steps above. New tabs then get the full answer. No cache needs to be cleared.

**Incepxion:** pick the commits in order from 4c044df2 to the end. Its local branch was the same as ours for every product file at 1da8ae58 (see above). I didn't compare it again or try the pick. The same steps apply there, with Incepxion's own procedure.

### Known limits

- **No 10 s limit** on the page list, `preload()` or the settings read in `adBased()`. Only the reads that the New ads calculation makes are limited.
- **A `seen:v3` entry can be built from an old `page_id`.** The calculation uses the request's snapshot, so the `page_id` can be as old as the request. The entry is kept for up to 120 s.
- **`checks` has no lock.** Several people, or one who reloads fast, can run the whole-site prints at the same time. When a browser aborts a request or stops waiting for it, **PHP goes on working.**
- **`withBudget()` resets the limit to `DEFAULT`,** not to the value before it. **Limits inside limits aren't restored:** after the inner one ends, the outer one is gone. Only the manual MySQL script checks this reset. No automatic test does.
- **The leftover lock has a margin of about 2 s** (above).
- **The whole-page tests have no layout, no `IntersectionObserver` and no real pointer.** The browser checks cover some of that, but not the click on a moving row (B13), the disabled Retry (B11) or the lost connection (B10). In Chrome, B13 depends on the click coming right after `pointerup`.

### Not verified (amendment 1)

- Production, Redis, real network timeouts, proxies (502 and 504 are made-up answers), PHP-FPM, Horizon and the restart steps. Other browsers, phones, and screen readers for the new lines.
- The full test suite. The other suite run isn't mine, and I didn't read it. Incepxion's tests, or a cherry-pick. The mutation runs used only the tests of this spec (and for the server changes only one file each).
- A real failing network in the browser. The missing-Check queue's load. Sessions and middleware under load.
- The last 6 runs added to `PagesScreenPartsTest` were not run on 1da8ae58. The mutation runs show that each catches a fault.
- A base run with slow pages or a leftover lock (the base has no lock for New ads).

### Mistakes, blocks and clean-up (amendment 1)

- **No permission check, classifier, hook or "no verdict" message blocked or denied anything.**
- **The mutation script was stopped by my own 150 s time limit, and left one change in the page file.** I found it in `git status` right away, restored the file with `git checkout` and checked that it was the same as 37fd51d8, before anything was run or committed. That run's R6 result wasn't used. The script then ran without a limit and restored every file itself.
- **Wrong claims that I corrected:** the "no try" test that I called red, but that also failed on the fixed page (above). And the "row" mistakes in the B12 test.
- **Other mistakes:** a test store had a property name that already exists (a fatal error in my test only). The first browser run stopped at an old check (above). I wrote an expected wait that ignored the new rule about finished pages. In each case I changed only tests or scripts.
- **Nothing else of mine ran during the timing.** The other suite run had ended. The mutation runs and the data setup came before it. During the measurements, I only waited and wrote text. While the mutation script ran and changed the page file, I also set up the data and the base worktree; neither uses that file.
- **Left alone:** `storage/logs/laravel.log`, the compiled views and `storage/framework/testing/disks`, which were there before (see point 1 of the task). They didn't get in the way.
- **Clean-up:** I checked the data folder of my MySQL before I shut it down ("Normal shutdown"). Its data, the test cache and the base worktree are deleted. Ports 3336, 8337 and 9377 are closed. The MySQL on 3306 was never used. Helper scripts, and copies of the results of the mutations and measurements, are in the session's scratchpad.

### Tests on the product commit

On the product code of **37fd51d8** (no product file changed after it), each file in its own process, one at a time. The full suite was not run.

| Tests | Files | Tests | Assertions | Skipped | Failed |
|---|---|---|---|---|---|
| `tests/Feature/PageSettings` | 21 | 218 | 4,019 | 0 | 0 |
| `tests/Feature/Chatblast` | 224 | 2,635 | 85,530 | 2 | 0 |

These include the new tests (`PagesScreenTest` 12, `PagesScreenPartsTest` 37, `PagesListFastTest` 25, `PagesListFastScriptTest` 19 and `PageSettingsSnapshotTest` 9 runs), `PagesListTimerTest` and `ChatbotDataSpeedTest`. Some files report PHPUnit deprecations. The base was not run to compare. The 18 related files in other folders from the first round weren't run again.

## Amendment 2

The recheck of a1f0679a led to `337-amendment-2.md`, a closed list. **Built and tested; nothing released.** Where this section and an earlier one differ, this one is right. S-337.5 is still stopped, and `ChatbotPageCheck` is unchanged. One product commit: **1ba94df1** (items 1 and 3 to 9; item 2 is only a test). No product file changed after it. **Nothing here shows that production's 50 s loads are fixed, or what causes them.**

### Each item: red on a1f0679a, green on 1ba94df1

Every finding is real. The page tests run the whole page script (`PagesScreenFixesTest`, new). The server tests run the real classes.

| Item | What was wrong on a1f0679a (the red test) | What changed |
|---|---|---|
| 1 (C6) | After a 3, 3.5 or 60 s `preload()`, both pages were `pending`. With a slow `preload()`, repeated requests finished nothing. | `of()` always starts the first page of a request, however slow `preload()` was. The clock is still read first. Two tests: the first page gets an answer and the second is `pending`; five pages finish in five requests. A locked first page makes that request finish nothing, and the next request with another first page finishes one. With 2.9 s, both pages start, as before. |
| 2 (C7) | The old lock check looked at a copy, so it could never fail. This isn't a product fault, so the corrected test passes on a1f0679a too. | The store now writes to an object that the test also holds, and its check comes first. The store fails only for `preload()`. If it kept failing, code that carried on would fail again before any lock, and the test would still pass. The test also shows that this store can take both locks. **With the `return` after the error removed, it fails at "no lock is taken".** |
| 3 (N1) | Paste → Save → pencil → a typed link → the list arrives: the nested `render()` throws `NotFoundError`, and `stats` and `checks` are never requested (0 requests). With the full answer of an old server, the missing Checks don't start. | The `requestAnimationFrame(…)` line now comes before `render()`, with the same check of the load number. `paintParts()` and `firstPages.clear()` run in a `finally`. The nested render isn't changed. |
| 4 (N2, N3) | An automatic Check was also sent for a page that a person had already checked or was checking. After a 401, 403, 419 or 429 on New ads, a running queue started more Checks, also before a person's Retry had finished. | Each queue has a number. Before each Check, `free()` requires the same load, the newest queue, no hold, and that the page is in neither `mine` nor `checking`. A new hold sets `run.queued = false`. Two additions, explained under Rulings: a new hold also ends the running queue, and `autoChecked` allows at most one automatic Check per page and load. |
| 5 (N4) | After the last failed page became Page-based, the Retry line stayed, and after a 429 the missing Checks never started. A page made Ad-based during a reload that failed stayed on `Calculating...`. | `drop()` clears the marker when no page is waiting or failed, releases a `retry` hold (not a `load` hold), calls the queue and repaints. `lost()` also marks Ad-based rows with no `ad_new` as failed, so their Retry works. |
| 6 (N5) | When the cell was repainted, `Check again` in a popup that only its own focus kept open lost the focus, and the popup closed. | `repaintCheck()` opens the popup just while it moves the focus back. After that, the focus keeps it open. If the control can't take the focus, the toggle gets it, and then the cell. |
| 7 (N6) | The list was filtered at `pointerup`, before the delayed touch click. **A touch meant for row A ticked row B.** A drag, or a button released outside the window, left the list waiting. | After a touch, the list is filtered right after the click, or after 350 ms if there is none. `dragend`, or a `pointermove` with no button pressed, also ends a press. A moving mouse doesn't end the wait for a touch's click. |
| 8 (N7, N8) | After each of the five wrong JSON answers, the page showed no message, and Retry stayed disabled. An answer that wasn't JSON said "no connection". (On a1f0679a, the test stops before its save, so it doesn't show what a save did there.) | `rows` and `columns` must be arrays, which is checked inside the `try` before any state changes. Any other answer takes the normal failure path. Only a failed request says ": no connection". |
| 9 (N9) | A range was cleared without a word. | "Selection cleared because the list changed." appears in the notice line, after any message already there, and only once. |

**Red on a1f0679a:** **26 of the 28 runs** of `PagesScreenFixesTest` on that page; this is the final version of the file. The 2 that pass check what must stay: after a 403, the hold stays when its last page is dropped, and a move with a button pressed releases nothing. Also red: the two C6 tests in `PagesListFastTest` (run on the server code of a1f0679a), and the corrected B12 test (below). The C16 test of item 2 is green there, as the table says.

**Green on 1ba94df1:** all of them (the test counts are at the end of this section).

**The stricter test setup** (`tests/js/pages-screen.cjs`): an element can't take the focus when it, or any parent, is `hidden`, `inert` or `display: none`. That includes the class `hidden` and a closed `.cb-chk-pop`. `S.tap()` models a touch whose click comes later.
- **The old B11 tests pass unchanged.**
- **One old B12 test had to be corrected in its setup.** The test ("…keep escape and focus") failed on both the old page and the fixed one. After Escape had closed the popup, it focused `Check again` inside it, which no browser allows. It now opens the popup with the toggle first. **No expected value changed.** Corrected, it passes on the fixed page. On a1f0679a, it still fails, because of item 6: its popup is kept open only by the focus.

### Removing each fix

Each change was made in the product file, one at a time. The script restored the file each time and had no time limit. It also refuses to start if a product file is already changed. At the end, `git status` showed no changed product file, after the first run and after the rerun.

**43 of 45 were caught. At least one was caught for every item.** The first run caught 40. For three of the five it missed, staff could have seen the fault, so I added a test or extended one. All three now fail on a1f0679a, and the rerun caught them:
- **Two in item 4** (the queue's number isn't raised by a hold; the newest queue isn't required). If two Checks run through the whole hold and end while the person's Retry is still running, the old queue could start more. The existing test couldn't show this, because its first Check ended during the hold and used up the old queue. The new test is `…a_check_that_ends_during_the_retry_after_a_429_starts_no_other`.
- **One in item 5** (the Retry marker stays). Later, another page that nobody retried could show the line "New ads of some pages: Calculating...". The test now goes on until that repaint.

**The two that aren't caught can't change anything on the page by themselves**, so no test can see them. The brief asks for both, so they stay:
- **Only the hold check in `free()` is removed.** A new hold already ends the running queue, and no new queue starts during a hold. With both guards removed, it is caught.
- **Only `!checking.has(p)` is removed.** In the current load, every running Check is in `mine` or `autoChecked`, and an old load's automatic Checks are dropped. With `mine` removed too, it is caught.

| Item | Changes caught |
|---|---|
| 1 | the first page can be `pending` |
| 2 | the code carries on after the `preload()` error (fails at "no lock is taken") |
| 3 | the start goes back after `render()`; the `finally` is removed |
| 4 | both hold guards; the queue number; the newest queue; `run.queued = false`; `mine`; `mine` and `checking`; `autoChecked`; checking only when the queue is made; not clearing `autoChecked` in a new load |
| 5 | the marker; the release; the queue call; releasing every hold; releasing while a page is left; the repaint; the rows without a count |
| 6 | opening the popup; closing it again; opening it for any control; the toggle; the cell |
| 7 | the wait for the click; the 350 ms end; a wait of 250 ms; the click; a move during that wait; a move with a button pressed; any move; `dragend`; a second press |
| 8 | the whole check; `rows`; `columns`; always "no connection"; never "no connection" |
| 9 | the notice; adding it after another; replacing the other; saying it twice |

**Not covered on its own:** `firstPages.clear()` in the `finally`. The test setup has no layout, so it can't see its effect. Removing the whole `finally` is caught, through `paintParts()`.

### Browser (real Chrome)

`browser337.mjs` in the Chrome installed here, headless, with made-up data and no outside hosts: **22 of 22 passed** on 1ba94df1 (18 old and 4 new). On the page of a1f0679a, **19 of 22 passed: exactly three of the new checks failed.** The fourth new check only allows the expected error, so it passes on both.

- **Item 3, what Chrome does:** it sends `blur` to the focused box after the box has left the page (`isConnected` is `false`). The save inside that `blur` renders again, and the outer render throws: `NotFoundError: Failed to execute 'remove' on 'Element': The node to be removed is no longer a child of this node. Perhaps it was moved in a 'blur' event handler?` This happens on both pages.
    - **On a1f0679a:** the edit's POST is sent, but then no `stats`, `checks`, `new_ads` or automatic Check request, and the values stay on `Calculating...`.
    - **On 1ba94df1:** the POST and all four kinds of request are sent. Nothing is left on `Calculating...` or `Unavailable`, and the automatic Check and the new ads finish.
    - The check allows only this one error, and only on this page. "No script errors" still covers the rest.
- **Item 6, what Chrome does:** Tab goes from the toggle to `Check again`. The popup is visible, without `cb-chk-open` and with no mouse over it. Then a 429 on New ads repaints the cell.
    - **On a1f0679a:** the focus goes to `BODY` and the popup closes. So the next step, pressing `Check again`, can't be done there.
    - **On 1ba94df1:** the new `Check again` has the focus, the popup stays visible, and `cb-chk-open` isn't left on. After a person's `Check again` gets a made-up new result, the same is true.
- **Not checked in Chrome:** item 7's touch click (only in the test setup), and items 4, 5, 8 and 9.
- **Screenshots:** `337-7-link-typed-when-the-list-arrives.png` and `337-8-popup-kept-by-its-focus.png` are new. I looked at both, and they show only made-up data with the stand-in styles. 337-1 to 337-6 are still the ones from Amendment 1.
- **One note:** in my first run, the typed link was added after the cell's made-up text, so the server refused it, though its POST was sent. The check now selects the old text first, and the link is saved. The a1f0679a run used the first version; the difference doesn't affect what failed.

**The real MySQL limit** (`pages337.php limits`, on 1ba94df1): a page with 1 ms left → `failed` in 20 ms, with limits of 10,000, then 1, then DEFAULT. A separate query gave error 3024, and `isTimeout()` was true. Right after that, the failed page was still `failed` and the other page gave `ok`. When the mark was cleared, both gave `ok`. After a result, a timeout and an exception, the session limit was 0, and after the exception the lock was free. The script counts clock calls, and item 1 keeps their order, so it still works.

### Measurements (amendment 2)

**Made-up data on one computer. This does not show that production's 50 s loads are fixed, or what causes them, and it doesn't show a faster total time on production** (see the known limits). The setup is the same as in Amendment 1: MySQL 8.0.42 on port 3336 with its own data folder, the same made-up data (898 MB, loaded again just before the runs), and the page's own `ListParts`. The app code under test was 1ba94df1 (the branch was at 3e01c2ba; no file in `app`, `resources` or `routes` differs). Base and new took turns in the first three cases. The slow-`preload()` runs used only the new code, and the base wasn't timed with it. **Before the runs, the last line of `suite-incx-337b.txt` was `exit=1 end 08:39`.** I didn't read the rest of that file. The runs lasted from 08:57 to 09:20, one at a time, and nothing else of mine ran. Other programs on this computer may have been active.

| Case | Code | What | Loads | Average ms | Maximum ms | Over 10 / 30 / 60 s |
|---|---|---|---|---|---|---|
| One person, cold | base | full answer | 20 | 7,077 | 7,757 | 0 / 0 / 0 |
| | new | first list | 20 | **1,125** | 1,343 | 0 / 0 / 0 |
| | new | every value | 20 | 6,850 | 7,456 | 0 / 0 / 0 |
| Five people, cold (4 runs) | base | full answer | 20 | 9,349 | 10,124 | 5 / 0 / 0 |
| | new | first list | 20 | **1,535** | 1,835 | 0 / 0 / 0 |
| | new | every value | 20 | **5,321** | 6,688 | 0 / 0 / 0 |
| Five people, expired (4 runs) | base | full answer | 20 | 8,665 | 8,895 | 0 / 0 / 0 |
| | new | first list | 20 | **900** | 1,125 | 0 / 0 / 0 |
| | new | every value | 20 | **5,336** | 6,451 | 0 / 0 / 0 |
| **One person, cold, slow `preload()`** | new | first list | 2 | 1,120 | 1,130 | 0 / 0 / 0 |
| | new | every value | 2 | 219,246 | 219,261 | 2 / 2 / 2 |
| **Five people, cold, slow `preload()` (2 runs)** | new | first list | 10 | 1,489 | 1,514 | 0 / 0 / 0 |
| | new | every value | 10 | 220,697 | 223,893 | 10 / 10 / 10 |

| Case (new code) | Runs | Most web requests at once (base) | Most database connections at once (base) | `pending` answers / all answers | New ads pages finished | Pages `Unavailable` | Calculations / same page at the same time | Extra requests per person | Most extra requests in any 60 s: one person / everyone on one login |
|---|---|---|---|---|---|---|---|---|---|
| One person, cold | 20 | 2 (1) | 2 (1) | 0 / 1,200 | 60 of 60 each | 0 | 1,200 / 0 | 14 | 14 / 14 |
| Five people, cold | 4 | 10 (5) | 10 (5) | 84 / 1,284 | 60 of 60 each | 0 | 1,200 / 0 | 14 to 19 | 19 / 90 |
| Five people, expired | 4 | 9 (5) | 8 (5) | 95 / 1,295 | 60 of 60 each | 0 | 1,200 / 0 | 16 to 21 | 21 / 91 |
| One person, slow `preload()` | 2 | 2 | 2 | 440 / 560 | 60 of 60, both | 0 | 120 / 0 | 62 | 19 / 19 |
| Five people, slow `preload()` | 2 | 10 | 10 | 2,255 / 2,855 | 60 of 60, all ten | 0 | 600 / 0 | 62 to 64 | 19 / 95 |

No part failed, no page was missing from a stats answer, and no request waited for a free process.

**The slow `preload()` run** (`pages337.mjs preload 3.5`): a New ads request sleeps 3.5 s in each `preload()` where the settings of at least one requested page aren't in the shared cache. `preload()` never writes to that cache, so this happened again and again: 60 times for one person, and 60 to 62 times for each of the five.
- **All three goals are met:** every page finishes (60 of 60 for every person, none `Unavailable`), no page is calculated twice at once, and the most extra requests in any 60 s was 19 for one person, or 95 if five people share one login. The limit is 240.
- **It's slow, as item 1 expects.** One request finishes one page, so 60 pages × 3.5 s = 210 s. Every value took **219 s** for one person (maximum 219 s), and **221 s** for five (maximum 224 s). Until then, the list shows and works; its first list took 1.1 s and 1.5 s. Before item 1, the tests showed that such requests finished no page. I didn't run a1f0679a this way.
- **Five people don't share this wait,** unlike the slow calculations in Amendment 1: each person needs a separate request, and so a separate slow `preload()`, for each page. In each run, the five made about 305 slow `preload()` calls together.
- **It only sleeps.** It doesn't load the database, and it doesn't show how long a real slow `preload()` takes or why.

**Against Amendment 1, the same computer was slower this time.** The base five-person cold average was 9,349 ms here and 8,022 ms there, so compare only base and new within the same runs. Within these runs, every value took 3% less time than the base's full answer for one person cold (6,850 against 7,077 ms), 43% less for five cold, and 38% less for five expired. **This leaves out the overhead in the limits below, so it doesn't promise anything for production.** The one-person cold difference is small. I didn't test whether any difference is more than normal variation. One person expired, and a repeat load, weren't measured again. In Amendment 1, every value was slower than the base in both of those cases.

### Rulings (amendment 2)

- **The first page is an exception to "starts no new page after 3 s" (item 1).** The first page in a request starts even if `preload()` took 3 s or more. The others still don't start after 3 s, counted from the start of the request and including `preload()`. So a slow `preload()` isn't limited, and the first page can use its 10 s after it. A request can finish nothing only when its first page is locked or fails, or when `preload()` fails.
- **A new hold also ends the running queue (item 4).** The four conditions in the brief aren't enough. A person's Retry clears a 429 hold before that Retry has finished. Without this, an old queue's Check that ends in between could start the next one. If the Retry then succeeds, a new queue starts.
- **At most one automatic Check per page and load (item 4),** even when it fails, so the new queue doesn't try a failed page again. A person can always press `Check again`. A new load starts over.
- **`drop()` releases only a `retry` hold (item 5).** 401, 403 and 419 hold the whole load, as before.
- **If the control can't take the focus (item 6),** the toggle gets it, and the toggle's focus shows the popup. That also happens for anyone who tabs there.
- **After a touch, the click ends the wait (item 7).** A mouse movement doesn't, because it can come from another pointer. Without a click, the wait ends after 350 ms.
- **The notice of a cleared range (item 9)** never replaces another one. It's added after it.

### Release and revert (complete; this replaces the steps in Amendment 1)

This document names no server commands. For every step, use that site's own procedure and names. **Nothing has been released, and none of these approvals has been given.**

**A. Approvals, before any file changes.** Have the owner's yes for:
1. the release and its PHP-FPM reload
2. the conditions for a revert, and the PHP-FPM reload of the revert

**B. Never, at any step:**
- **Clear Redis, or run `cache:clear` or `optimize:clear`.** `optimize:clear` can't replace `view:clear`.
- **Force-stop a sender, pool, worker or job.** Let its current work finish.
- **Start a second copy beside a process that is still stopping, or change the number of sequence senders.**

**C. Check first, read-only, on each site, with that site's own names:**
1. The exact live, release and rollback commits, and any release since then. **If there was one, use a reviewed revert.** Don't go back to the old files by themselves.
2. Every PHP process: its start time, how it restarts, its stop time and its number of copies. This includes the `default` worker, the reply, send and AI pools, the encode workers, Horizon, the sequence senders and the scheduler.
3. Running content checks, sends, waybill printing and encoding.
4. PHP-FPM: its time limit for current requests, its OPcache settings and its free processes.
5. Whether the file swap is atomic, whether routes are cached, and whether Composer's class map is authoritative. **If it is, the new classes (`PagesNewAds` and `NewAdsTooSlow`) need it rebuilt.**
6. The proxy timeout, free database connections, and any rule that could block `/chatbot/data/extra`.

**D. After all the files are in place, on release and again on revert, in this order (as in Amendment 1):**
1. Rebuild the route cache if the site uses one, and run `php artisan view:clear`. If the class map is authoritative, it must already be rebuilt.
2. Reload PHP-FPM (approved in step A).
3. Restart every queue worker and Horizon with that site's own procedure, following the rules in step B.
4. Restart the sequence senders, and any scheduler or other long-running PHP process, following the same rules.

**Why (unchanged):** a long-running process with a mix of old and new classes can get `Call to undefined method`. `RunChatbotContentCheck` catches it for each page, so content checks can be skipped while the job counts as successful. Steps 2 to 4 end the mix, but they don't repair checks that were already skipped. During the file swap, a request can also fail. With an old route cache, `/chatbot/data/extra` gives a 404, and the parts show `Unavailable`.

**E. Check afterwards:**
1. Every process listed in step C started after the swap, with the right number of copies.
2. List any long job that is still running, and check it again later. **Until it ends, its process may still have old classes.**
3. The sender heartbeats are live, and Horizon is running.
4. Since the swap, the log has no `Call to undefined method` and no class-not-found errors. **That includes the New ads report, which gives only the exception's class** (`Chatbot pages list: new ads failed (…)`). A 200 answer doesn't rule these errors out.
5. A person opens the list once, and all three parts finish. **After a revert, the full list opens.**

**F. Revert:** first check the exact commits (C1). Revert these product commits, newest first: **1ba94df1, 37fd51d8, c8b17203, 5ead26f8 and 6e31254f**, together with the tests that depend on them (from 09b34a46 on). Then do D and E. New tabs then get the full answer. No cache needs to be cleared. **If there has been another release, use a reviewed revert.**

**Incepxion:** pick the commits in order from 4c044df2 to the end, and use these steps there with its own procedure and names. I didn't compare the branches again or try the pick.

### Known limits (amendment 2, besides the ones in Amendment 1)

- **The list request has no time limit.** If it never answers, the page keeps waiting.
- **N1's nested `NotFoundError` is still there, as at base.** It no longer stops the parts.
- **On touch, the 350 ms wait could be too short** if the click comes later. A late click could then land on a row that has moved.
- **The speed numbers leave out Laravel startup, middleware, the web server and the network.** The new code needs more steps one after another than the base. By the recheck's estimate, about **160 to 225 ms of overhead for each extra step** could cancel the five-person cold result, and **150 to 205 ms** the expired one. I didn't measure this overhead. **A faster total time on production isn't shown.**
- **The 20 loads are 4 runs of 5 people.** Everyone starts at the same time, with 6 rows on screen, and the cache and locks are files.
- **The slow runs in Amendment 1 only sleep. They don't load the database or test a slow `preload()`.** The run below adds a slow `preload()`, but that also only sleeps.
- **The leftover-lock run doesn't test the 2 s margin,** because its lock was set before the page opened.

### Not verified (amendment 2)

- **Production:** the causes of its slow loads, and any effect on them. Also Redis, PHP-FPM, OPcache, Horizon, proxies and the release steps: nobody has run steps A to F.
- The full test suite, and the related tests in other folders. Incepxion's tests and the cherry-pick. The other suites that ran during this work aren't mine. I read only the last line of one, before the timing.
- **Touch on a real device or in Chrome.** Only the test setup models a delayed click. Items 4, 5, 8 and 9 were also tested only in that setup, not in Chrome.
- **What a save did on a1f0679a after a wrong list answer (item 8).** There, the test stops earlier: the page showed no message. With the message check left out, Retry was still disabled for 5 of the 6 answers, and the test stopped there. The sixth, the answer that isn't JSON, had a wrong message but passed the other checks.
- **`firstPages.clear()` when `render()` throws** has no test of its own (above).
- A real slow `preload()`, or one on Redis. A base run with a slow `preload()`. One person expired, the repeat load, the held parts, the leftover locks, the runs with slow pages, the 5 s step, the plans and the settings reads: their numbers are from Amendment 1 or the first round, not from this code.

### Mistakes, blocks and clean-up (amendment 2)

- **No permission check, classifier, hook or "no verdict" message blocked or denied anything.**
- **Corrections to my own work in this round:**
    - The first version of the item 2 test let the cache keep failing, so code that carried on would also have passed. It now fails only once.
    - Item 4 first stopped the queue only while a hold was on. A 429 Retry clears the hold before it finishes, so I added the two guards described under Rulings before the first product commit of this round.
    - My first version of the Chrome check for item 6 used a failed Check, but a failed Check has no popup. I saw that in the code before I ran it, and the check now uses a 429, as the unit test does.
    - In my first Chrome run for item 3, the server refused the typed link (see Browser). The check now selects the old text first.
    - A first draft of this section said more about items 4 and 8 on a1f0679a than the results showed. I corrected it before it was committed.
- **Old-page runs:** I put only the a1f0679a page file in place for a few test runs, one browser run, and the extra item 8 run. For the extra run, I also removed one line from the test. I restored the files each time, and `git status` then showed no product change. Nothing was committed while the old file was in place. The browser run had no time limit. The foreground runs had the tool's own limit, and each one finished and restored its files before it.
- **The mutation script** ran in the background without a time limit and restored every file itself. While it ran, I changed only scripts in `tests/perf`. I also set up the test MySQL, its data and the base worktree, but those don't use the files it changes.
- **Timing:** nothing else of mine ran during the timing runs. I loaded the data again first, because the browser checks had changed some made-up cells. Its `migrate` step skips any migration that MySQL rejects. My saved output shows only the last one it skipped, an ads-report migration. The active settings (13,260) and the data size (898 MB) match the first load in this round.
- **Left alone:** `storage/logs/laravel.log`, the compiled views and `storage/framework/testing/disks`. `likha-rel-b9`, `likha-incx-rel-b9` and the MySQL on 3306 were never touched.
- **Clean-up:** I checked that the MySQL on port 3336 used my data folder before I shut it down, and it ended with "Normal shutdown". Its data, the test cache and the base worktree are deleted. Nothing listens on ports 3336, 8337 or 9377, and no process of mine is running. Helper scripts and copies of the results are still in the session's scratchpad.

### Tests on the product commit

On the product code of **1ba94df1** (no product file changed after it; the tests ran at 3e01c2ba), each file in its own process, one at a time. The full suite was not run.

| Tests | Files | Tests | Assertions | Skipped | Failed |
|---|---|---|---|---|---|
| `tests/Feature/PageSettings` | 21 | 218 | 4,019 | 0 | 0 |
| `tests/Feature/Chatblast` | 225 | 2,665 | 85,724 | 2 | 0 |

Compared with 37fd51d8, Chatblast has one more file, `PagesScreenFixesTest` (28 runs), and two new tests in `PagesListFastTest`: 2,635 + 28 + 2 = 2,665. The base wasn't run to compare. These include `PagesScreenPartsTest` (37 runs, with B11 and the corrected B12), `PagesScreenTest` (12), `PagesListFastTest` (27) and `PagesListFastScriptTest` (19). Some files report PHPUnit deprecations.

### git diff 4bb74a00940624b846dbeb69b946d1cdb7a7f4b7 --stat

```
 app/Http/Controllers/ChatbotController.php              | 128 +++++++++-
 app/Services/Chatbot/AdGroups.php                       |  31 ++-
 app/Services/Chatbot/NewAdsTooSlow.php                  |   8 +
 app/Services/Chatbot/PagesListTimer.php                 |  62 ++++-
 app/Services/Chatbot/PagesNewAds.php                    | 119 +++++++++
 app/Services/ChatbotFields.php                          |   3 +-
 app/Services/PageSettings.php                           |  63 ++++-
 docs/specs/337-1-held-back.png                          | Bin 0 -> 62781 bytes
 docs/specs/337-2-typing-when-ads-arrive.png             | Bin 0 -> 55889 bytes
 docs/specs/337-3-failed.png                             | Bin 0 -> 61713 bytes
 docs/specs/337-4-phone-held-back.png                    | Bin 0 -> 21612 bytes
 docs/specs/337-5-phone-failed.png                       | Bin 0 -> 25239 bytes
 docs/specs/337-6-select-all-while-checks-load.png       | Bin 0 -> 53607 bytes
 docs/specs/337-7-link-typed-when-the-list-arrives.png   | Bin 0 -> 50249 bytes
 docs/specs/337-8-popup-kept-by-its-focus.png            | Bin 0 -> 68104 bytes
 docs/specs/337-amendment-1.md                           |  83 ++++++
 docs/specs/337-amendment-2.md                           |  57 +++++
 docs/specs/337-pages-list-fast.md                       | 101 ++++++++
 docs/specs/337-pages-list-fast.result.md                | 770 +++++++++++++++++++++++++++++++++++++++++++++++++++++++
 qa/stories.md                                           |  75 ++++++
 resources/views/chatbot/index.blade.php                 | 646 +++++++++++++++++++++++++++++++++++++++++-----
 routes/web.php                                          |   1 +
 tests/Feature/Chatblast/PagesListFastScriptTest.php     | 595 +++++++++++++++++++++++++++++++++++++++++++
 tests/Feature/Chatblast/PagesListFastTest.php           | 841 ++++++++++++++++++++++++++++++++++++++++++++++++++++++++++++
 tests/Feature/Chatblast/PagesListTimerTest.php          |   9 +-
 tests/Feature/Chatblast/PagesScreenFixesTest.php        | 621 ++++++++++++++++++++++++++++++++++++++++++++
 tests/Feature/Chatblast/PagesScreenPartsTest.php        | 919 ++++++++++++++++++++++++++++++++++++++++++++++++++++++++++++++++++
 tests/Feature/Chatblast/PagesScreenTest.php             | 375 +++++++++++++++++++++++++++
 tests/Feature/Chatblast/PagesScreenTestCase.php         |  83 ++++++
 tests/Feature/PageSettings/PageSettingsSnapshotTest.php | 302 ++++++++++++++++++++++
 tests/js/pages-screen.cjs                               | 415 ++++++++++++++++++++++++++++++
 tests/perf/browser337.mjs                               | 303 ++++++++++++++++++++++
 tests/perf/pages337.mjs                                 | 261 +++++++++++++++++++
 tests/perf/pages337.php                                 | 381 +++++++++++++++++++++++++++
 tests/perf/prints337.php                                |  66 +++++
 tests/perf/serve337.php                                 |  49 ++++
 36 files changed, 7275 insertions(+), 92 deletions(-)
```
