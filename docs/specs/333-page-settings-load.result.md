# Result: spec 333 page settings load

**Status:** done (pending the reviewer's check and the read-only checks in Merge danger; not checked in a browser; nothing deployed)
**Date:** 2026-11-30
**Branch:** `fix/333-page-settings-load` (cut from 30efeeca, pushed)

## Plan

What the code says first:
- **One query on a miss is pinned.** `SupplyCornerReadBackTest` (spec 316) and S-098.1 count every query that names `page_settings`, and allow exactly one when a page (or a `preload()`) is read with an empty cache. A separate spelling lookup would make two. So the lookup and the page's own read go in **one statement** (`UNION ALL`). A second query runs only when the lookup finds a matching spelling that the first part didn't ask for.
- **The spec 316 non-breaking space case is pinned too.** It replaces SQLite's `LOWER` to act like MySQL. The new reads never call `LOWER`, so on SQLite the PHP comparison itself must treat a non-breaking space like MySQL does.
- **MySQL does the comparison itself.** On the column's collation, `page_name = key` already ignores case, accents and trailing spaces. The only thing `TRIM` adds is leading spaces. So on MySQL the values are the page key, plus the key behind n spaces for each number of leading spaces found in stored names. Only names that start with a space need to be read. On SQLite and Postgres the values are the stored names that match in PHP (`LOWER` on SQLite changes ASCII letters only, so PHP does the same).
- **The spelling list is never kept**, so a new or renamed page is found by the next read.
- **Today's write locks.** `set()` reads its current row `FOR UPDATE` with equality on provider, key and active, so MySQL can use the index (provider, key, active), or scan the whole table. Either way it locks rows of other pages. With the page index it locks only the entries of this page and key, plus the gap where a new one would go.
- **`set()` opens its read view at its first plain read.** A spelling lookup inside the transaction, before the locking read, would open the view before the lock wait, so a spelling saved by the writer it waited for would not be seen. The lookup therefore runs before the transaction.
- **`ImageFlow` must compare against the database, not the memo.** `get()` can be 2 s old. If another process called `markFailed()` in that time, a good check would look "unchanged" and the recovery would not be saved.
- **`ShouldBeUnique` can't give the 15 minutes.** The lock is released when the job ends, and it stays after a worker dies. Kept beside a second marker with the same time, it could also drop the first dispatch after the marker ends, and cost another 15 minutes.

Build:
1. Red tests first, one per case, with a copy of the old reads kept in the tests as the standard.
2. `PageSettings`: `spellings(keys)` (the stored values of page keys), `pageQuery()` with `whereIn`, one `activeRows()` for `map()` and `preload()`, the fill lock, the write lock.
3. **Fill:** outside a transaction, on a miss: take the page's fill lock, look at the cache once more, read, check the generation again, put, release. If another process holds the lock, look at the cache every 50 ms for up to 2 s, try the lock each time, then read without it. Inside a transaction: read only. A lock store that fails counts as no lock.
4. **Write locks:** a short cache lock per page, provider and key, from before the spelling lookup until after the commit. It is skipped inside an open transaction: nobody waits there while holding row locks, and a database cache store would be part of that same transaction. MySQL's row and gap locks stay underneath in every case.
5. `ImageFlow`: compare with the active row without the times; save only a real difference. The last check time goes in the cache (30 days), and the Chatbot pages list and the page settings grid show the newer time.
6. `CheckImageFlow`: one cache marker per page instead of the unique lock. `soon()` adds it for 900 s (`queued`), and every check that starts sets it to `checked` for 900 - 120 s, because an automatic check starts 120 s after its failure. A queued job that finds `checked` skips, because a newer check already ran. The marker always ends by itself.
7. The other filters by page: `PsidCoverageController::apiPageName()` and `AdsDailyOutputController::pictures()`. `ChatbotPageCheck::prints()` uses `pageQuery()` and now builds it once.
8. If possible, check the plans, the collation and the locks on a throwaway local MySQL with made-up rows, stopped afterwards.

## What shipped

Commits: 107ff16f (spec, template), fe6ccaad (plan), 31cb9f0d (red tests), 1804b380 (reads, cache filling, write lock), 3b076821 (image check, re-check), bd115266 (the re-check rule and the pages list, after the first full Chatblast run), then the stories and this result.

- **`PageSettings` reads.** `spellings(keys)` (new, public) gives the stored page_name values for page keys, and `pageQuery()` is `whereIn('page_name', spellings)`. `map()` and `preload()` share `activeRows()`: one statement with the page's rows and, after a `UNION ALL`, the spellings. A second query runs only when another spelling matches. Nothing about the spellings is kept.
- **`PageSettings` cache filling.** `fill()` takes the page's lock, looks at the cache again, reads, checks the generation again, and puts. If another process has the lock, it looks at the cache and tries the lock every 50 ms, for at most 2 s, and then reads without the lock. The lock lasts 5 s. If the generation changed during the read, the result goes neither into the cache nor the memo. Inside a transaction: a plain read, no lock, no put.
- **`PageSettings::set()`.** `oneWriter()` holds a lock per page, provider and key (10 s, waits at most 5 s) around the spelling lookup and the whole transaction. The body of `set()` stays in place. The first spelling is now `MIN(id)` and then that row, instead of `ORDER BY id LIMIT 1`.
- **`ImageFlow`.** `write()` compares with the active row in the database, without `at` and `error_at` and whatever the key order. If it is the same, only the time goes in the cache (`image-flow:checked:<sha1>`, 30 days). `error()` and `markFailed()` also start from the database row. `lastChecks()` reads the times of many pages in one cache call, and `checkedAt()` picks the newer time.
- **`CheckImageFlow`.** No longer `ShouldBeUnique`. It uses two cache marks per page, described in the class. `image-flow:recheck:<sha1>` is the 15-minute window: a queued re-check sets it for 900 s, and a re-check that starts sets it again for 780 s. `image-flow:since:<sha1>` means that a check of any kind began after the last re-check was queued (only when the page has a page ID and token), so a waiting re-check skips. Plan step 6 had one marker for both; see Rulings.
- **Screens.** `/chatbot/data` uses `badge($json, $time)`, and reads the times only for pages that have a stored check (one cache call, or none if no page has one). The page settings grid, its poll and Check again add `checked` to the image-check cell, and the page shows it.
- **Other filters by page.** `PsidCoverageController::apiPageName()` and `AdsDailyOutputController::pictures()` use `spellings()`. `ChatbotPageCheck::prints()` builds `pageQuery()` once, so it makes one spelling lookup instead of two.

### How a page is found, on each database

| Name | MySQL (`utf8mb4_unicode_ci`) | SQLite (tests) |
|------|------------------------------|----------------|
| Case, spaces at the start and end | ignored | ignored (ASCII letters) |
| Repeated spaces inside a name | collapsed in the name that is asked for, not in the stored one. A stored name with two spaces inside is never found, as before | the same |
| Accents | ignored: `Cafe Luna` and `Café Luna` find each other | they count. `LOWER` changes ASCII letters only, so `ÑANDU` finds `ñandu` but not a stored `ÑANDU`, as before |
| Values that are sent | the key, plus the key behind n spaces for each number of leading spaces that stored names have | the stored names that match in PHP |

Postgres works like SQLite, but with full lower case (`mb_strtolower`). It wasn't run.

## Evidence per done-when item

### 1. Every case has a passing test; red first

On 30efeeca (the app code unchanged), the new tests gave **44 runs, 30 failures**. One 5.3 test was then replaced by two (see below), so there are now 45 runs, and with the final code all 45 pass.

Red first:
- **S-333.1:** 1.2 (MySQL SQL), 1.4 (no function). The `preload()` test of 1.1 was red only for a page whose name is all digits (see Rulings). With that one difference put back in the copy, it passed on the old code.
- **S-333.2:** all four "second writer waits" runs (existing key, new key, new page, same value), the lock held until after the commit, and the stuck lock.
- **S-333.3:** both 3.1 tests; 3.2 never finishes, frozen clock, and both lock failures (the old code takes no lock, so nothing was reported); both 3.3 tests; the lock names.
- **S-333.4:** both 4.1 tests, 4.2 each change and key order, both 4.4 tests.
- **S-333.5:** 5.1, 5.3, and in 5.2: no unique lock, the late job, the failing cache. The two current 5.3 tests were red on 3b076821 before bd115266 was written.
- **S-333.6:** 6.1 (the SQL form; the prints were already equal).

These passed before the change too, because they pin what must stay the same: the first 1.1 test (the old copy really matches the old code), 1.2 in SQLite, 1.3, the hit and miss counts of 1.4, 2.1, 2.2 and 3.4 inside a transaction, 3.2 handed over at once, 4.2 broken or doubled value, both 4.3 tests, and in 5.2: the job that never starts, the failed check, and the old queued job.

`SupplyCornerReadBackTest` (spec 316) and `PageSettingsCacheTest` (S-098) have no changes (`git diff 30efeeca` on both is empty), and pass.

### 2. Related tests

Only the related folders were run, in full, on 30efeeca and on the final code (bd115266). The full suite was not run, as the working rules say. No test failed in either of these two runs.

**The first run on 3b076821 had 5 failures in Chatblast** (none on 30efeeca), all caused by this change, and bd115266 fixed them without changing those tests:
- `ImageViaFlowTest::test_s_274_4_*` (4): after a good check, a failed image flow queued no re-check. Every check had closed the 15-minute window, which was too strict (see Rulings).
- `ChatbotDataSpeedTest::test_S_207_9_*` (1): `/chatbot/data` made 61 queries with a limit of 60. The base makes exactly 60. The test keeps its cache in the database, so the new read of the check times counted as one. It now runs only for pages that have a check. A page list with at least one such page makes one more cache call than before.

| Folder (tests/Feature/) | 30efeeca | bd115266 |
|-------------------------|----------|----------|
| PageSettings | 164 (1294 assertions) | 209 (3971): the 164, plus the 45 new runs |
| AdsDailyOutput | 21 (576) | 21 (583) |
| Botcake | 150 (612) | 150 (612) |
| Chatblast (ImageFlow, page check, Connections, failover, ready check, page screens) | 2470 (81482), 2 skipped | 2470 (81482), 2 skipped |
| OrderEncode | 1456 (5076) | 1456 (5076) |
| RtsProjection | 57 (357) | 57 (357) |
| MetaAds | 305 (1579) | 305 (1579) |

One existing test was changed: `AdsDailyOutputPerformanceTest::test_S3_1_*` pinned 7 queries and the lower-case page as a binding. It now expects 8 (the spelling lookup), the stored name, `page_name in (?)` and no `LOWER(`. Its check that SQLite searches page_settings by an index still passes.

### 3. Final SQL, indexes, the 1.5 list, and the counts

`N` is the index (page_name, provider, key, active). The SQL is MySQL's, as sent. An `IN` list has one value per page, and more only when names with leading spaces exist.

| Read | Final SQL | Index |
|------|-----------|-------|
| One page (`get`, `all`, `allWithIds`) or `preload()` (up to 500 pages a statement) | ``(select `id`, `provider`, `key`, `value`, `is_secret`, `page_name` from `page_settings` where `page_name` in (?) and `active` = ?) union all (select null as `id`, null as `provider`, null as `key`, null as `value`, null as `is_secret`, `page_name` from `page_settings` where `page_name` like ? group by `page_name`)`` with `like` bound to `' %'` | N for both parts |
| The same, only when leading-space names exist | ``select `id`, `provider`, `key`, `value`, `is_secret`, `page_name` from `page_settings` where `page_name` in (?) and `active` = ?`` | N |
| Spelling lookup (`pageQuery()`, `set()`, `apiPageName()`, `pictures()`) | ``select `page_name` from `page_settings` where `page_name` like ? group by `page_name` `` (`' %'`) | N |
| `pageQuery()` | ``select ... from `page_settings` where `page_name` in (?) and <the caller's conditions>`` | N |
| `set()`: current row | ``select * from `page_settings` where `page_name` in (?) and `provider` = ? and `key` = ? and `active` = ? order by `id` desc for update`` | N |
| `set()`: first spelling | ``select min(`id`) as aggregate from `page_settings` where `page_name` in (?)``, then ``select `page_name` from `page_settings` where `page_settings`.`id` = ? limit 1`` | N, then PRIMARY |
| `prints($page)`, first query | ``select page_name, MAX(id) AS max_id, MAX(replaced_at) AS max_replaced from `page_settings` where `page_name` in (?) and `provider` in (?, ?, ?) group by `page_name` `` | N |
| `prints($page)`, flow | ``select * from `page_settings` where `page_name` in (?) and `provider` = ? and `key` = ? and `active` = ? order by `id` asc`` | N |
| `apiPageName()` | ``select `page_name` from `page_settings` where `page_name` in (?) and `provider` = ? and `active` = ? order by `id` asc limit 1`` | N |
| `pictures()` | ``select `page_name`, `value`, `created_at`, `replaced_at` from `page_settings` where `provider` = ? and `key` = ? and `is_secret` = ? and `page_name` in (?) and `created_at` <= ? and (`replaced_at` is null or `replaced_at` > ?) order by `created_at` asc, `id` asc`` | N, or (provider, key, active): MySQL's choice |
| Image check: stored row | ``select * from `page_settings` where `page_name` in (?) and `provider` = ? and `key` = ? and `active` = ? order by `id` desc`` | N |

SQLite and Postgres read every page_name in the lookup (no `like`).

**Checked on a local throwaway MySQL 8.0.42** (default REPEATABLE READ, `utf8mb4_unicode_ci`, 127.0.0.1 only, made-up rows, stopped and deleted afterwards): 388,000 rows, 16,400 active, 400 pages. The time is the middle of 5 runs.

| Query | Old: plan, time | New: plan, time |
|-------|-----------------|-----------------|
| One page's active rows | index scan of PRIMARY, 382,846 rows, 157 ms | `ref` on N, 1,026 rows, 0.5 ms (the whole `UNION ALL`) |
| `prints()` first query | index scan of N, 382,846 rows, 510 ms | `range` on N, 934 rows, 1.7 ms |
| `set()` locking read | `ref` on (provider, key, active), 400 rows, 1.1 ms | `ref` on N, 1 row, 0.25 ms |
| Spelling lookup | none | `range` on N, 1 row, 0.26 ms |
| First spelling | not measured | `MIN(id)`: `ref` on N, covering, 0.2 to 0.4 ms |
| `preload()` of all 400 pages, empty cache | 231 ms | table scan, 182 ms: **not really improved** (it asks for nearly every row). For 3 pages: `range` on N, 1.1 ms |

On this data, MySQL also used N for `ORDER BY id LIMIT 1` (0.2 to 0.5 ms), so the `MIN(id)` form only guards against another plan. It fixed no slow query seen here.

The queries in the table above come from this run, except that `apiPageName()`, `pictures()`, the prints flow read, the stored image check row and the read by id were not explained on MySQL.

**Same rows on MySQL:** the old and new filters (`pageQuery()`, and `allWithIds()` compared by key and id) were compared on the same MySQL. For 97 requested names over 24 stored spellings (case, accents, ß and SS, leading, trailing and repeated spaces, tabs, empty names, digits, `_all`, a trailing non-breaking space), there were **0 differences**. With a 25th name that starts with a non-breaking space, 36 of 102 requests differed. See Rulings and the first read-only check.

**Counts per page read** (cache calls are round trips; before that, the 2 s memo answers with none):

| Case | Before: cache / database | After: cache / database |
|------|--------------------------|-------------------------|
| Hit | 1 / 0 | 1 / 0 |
| Miss, nobody else filling | 2 (read, put) / 1 | 6 (read, lock, read again, generation, put, unlock) / 1 |
| Miss, another process filling | 2 / 1 | 1, plus 2 per try (lock, read), tries 50 ms apart / 0 |
| Miss, the filler never finishes | 2 / 1 | the same for up to 2 s, then generation and put / 1 |
| Miss inside a transaction | 1 / 1 | 1 / 1 |
| Another spelling matches (leading spaces on MySQL) | no extra | 1 more query |
| One `pageQuery()` read | 0 / 1 | 0 / 2 (the lookup and the read) |
| `set()` that replaces a row, page_settings queries | 4 | 6 (the lookup, and `MIN(id)` plus a read by id). Plus 2 cache calls for the lock when it is free, outside a transaction. The generation calls are as before |
| Image check with the same result, for the save | one `set()` that replaces a row | 2 queries (lookup, row) and 1 cache write for the time. Every check also sets the `since` mark once |
| `/chatbot/data` | - | 1 more cache call when a page has a stored check |

Laravel stores may use more than one command per call (the Redis lock is 1 to take and 1 script to release).

**Stampede:** 8 real PHP processes read one page at the same moment with an empty file cache, for 5 rounds. The old code made 40 page_settings queries (8 a round), and the new code made 5 (1 a round). All answers were right. The slowest read went from 226 ms to 82 ms.

**1.5: every place that filters page_settings by page**

Changed (a function around page_name before):
- `PageSettings::pageQuery()`, and `map()`, `set()` (two reads) and `preload()` in the same class.
- `PsidCoverageController::apiPageName()`, `AdsDailyOutputController::pictures()`.
- `ChatbotPageCheck::prints()`: uses `pageQuery()` as before, now builds it once.

No change needed, because they filter through `pageQuery()`:
- `AdGroups`: setMode(), restore(), times() x2, rows(), nextId()
- `AnalystRtsDaily`: run()
- `BotcakeAccounts`: remove() x2
- `BotcakeChatController`: page()
- `BotcakeCustomersController`: index()
- `BotcakeFlowNames`: refreshFlows(), writeFlowNames()
- `BotcakePageSetup`: check()
- `BotcakeSetupCheck`: systemWouldSet()
- `BotcakeStressPage`: handle() x2, flowFrom(), cleanup()
- `ChatblastReady`: fresh() (file not changed)
- `ChatblastSetupCheck`: names(), checkRow()
- `ChatbotAdGroupController`: page()
- `ChatbotAiKeys`: delete() x2, freshHealth(), events()
- `ChatbotAiSettings`: savePages()
- `ChatbotAiUsage`: resume()
- `ChatbotConnections`: keywordsOn(), saveBotcake(), clearBotcake(), testedAt()
- `ChatbotController`: cell(), cells(), addPage(), undoAdd() x2, history(), changes()
- `ChatbotOwnersController`: hold()
- `ChatbotPage`: link()
- `ChatbotPageCheck`: runFlow()
- `FacebookName`: lookup()
- `FlowFields`: rows()
- `ForbeastPageSetup`: disconnect(), keepScopes()
- `ForbeastWatch`: inbound(), noticeMove(), activeNow(), target(), rerunAfterSwitch(), lastSwitch(), mayGoBack()
- `GatewayFailover`: lastSendSwitch()
- `ImageFlow`: rows() (new read)
- `Inbox`: panel()
- `PageRestriction`: clear()
- `PageSettingController`: saveCell() x3
- `PageSettingsGrid`: history()
- `PageTransfers`: switchedAt(), deactivate()
- `PageValues`: save()
- `ProblemAcks`: set()
- `WebhookDestinations`: delete()

No change needed, for another reason:
- `ChatbotController::changes()`: the "before" row, the `newer` rows in `whereNotExists`, and `who()` compare page_name with a stored page_name, with no function. Its page filter is `pageQuery()`. Its `DATE_ADD` is on `replaced_at`.
- `page_name != '_all'` in `PageSettings::pagesWith()`, `PageSettingsGrid::changes()`, `ChatbotController` (`index()` and `changes()`), `ChatblastReady`, `ChatblastSetupCheck`, `BotcakeAccounts`, `ChatbotAiLoad`, `FacebookName` and `BotcakeSetupDelivered`: no function. They read many pages by provider and key.
- `ChatbotConnections::keywordsOnAll()` groups by page_name with no function and reads all pages.
- `AnalystRts`, `AnalystRtsDaily`, `BotHealth`, `BotcakeMock`, `BotcakeChat`, `ChatbotTabsController` and other whole-site readers filter by provider and key, and group pages in PHP.
- Raw SQL: `app/`, `database/`, `resources/`, `routes/` and `scripts/` were searched for page_settings. No raw SQL or join reads it by page.
- Other tables with `LOWER(TRIM(page_name))` are out of scope: botcake_messages, page_item_settings, botcake_psid_import_runs, ads_manager_reports and others.

### 4. How two writers are kept apart (2.2)

**Before.** On MySQL 8.0.42 the old locking read used (provider, key, active). It locked the active rows of that key for **every page** (400 rows here), not the whole table. That did keep one active row, but not by waiting: the gap locks of both writers blocked each other's insert, and MySQL stopped one of them with a deadlock (error 1213). A different plan, such as a table scan on production, would lock more.

**Now, two layers:**
1. **A cache lock per page, provider and key**, held from before the spelling lookup until after the commit. The second writer starts only after the first has committed, so it sees the first writer's row, even for a new key or page. It also sees the spelling that writer saved.
2. **MySQL's own locks**, when there is no cache lock: it is busy for 5 s, the lock store fails, or a transaction is already open. The locking read takes the active entry of this page and key, or the gap where a new one would go. Gap locks don't block each other, but they do block inserts. So if two writers both find nothing, neither can insert until the other gives up, and MySQL stops one of them. The page key is always in the list, and every name `set()` can save is in the list by collation, so every insert goes into a gap the other writer holds. If MySQL picks the other index instead, the same is true there. After one writer inserts, the other's locking read waits for that row.

So the cache lock turns a deadlock error into a short wait. It is not what keeps a second active row out on MySQL. Inside an open transaction nobody waits for the cache lock, so a writer there can still get the deadlock error, as today.

`deactivate()` is unchanged: it updates one row by id, and the locking read of `set()` still waits for that row.

**Measured** with 8 real PHP processes writing at the same moment:

| Code and setup | Rounds each: new key, existing key, new page | Rounds without exactly one active row | Results |
|----------------|----------------------------------------------|----------------------------------------|---------|
| New, shared file cache lock | 4, 4, 4 | **0** | all 96 writes saved, no error |
| New, no shared lock (array cache: MySQL only) | 4, 4, 4 | **0** | 13 saved, 83 stopped by error 1213 |
| New, inside an outer transaction | 4, 4, 4 | **0** | 13 saved, 83 stopped with an error code of 0 |
| Old | 4, 4, 4 | **0** | 12 saved, 84 stopped by error 1213 |
| Old, inside an outer transaction | 3, 3, 0 | **0** | 7 saved, 41 stopped with an error code of 0 |

The script printed only the error code. In an outer transaction, code 0 fits Laravel turning a nested deadlock into its own `DeadlockException`, but the error class was not printed.

In PHPUnit, the second process is simulated. The test holds the lock, and on the first wait it saves the other writer's row and lets go. Other tests check that the lock is held at the lookup, read, insert and commit, and that it is let go after an error. SQLite can't show row locks, gap locks, deadlocks or old read views, so those were only seen on MySQL.

**Not proven:**
- MySQL 8.4 and production data. Only 8.0.42 with made-up rows was used.
- A Redis or database lock store with several processes (only the file store was).
- Isolation levels other than REPEATABLE READ. At READ COMMITTED there are no gap locks, so two writers of a new key inside open transactions are not kept apart. The old code had the same limit.
- Old and new code writing at the same time (reasoned below, not run).
- Postgres. It has no gap locks, so inside an open transaction, or without the cache lock, a new key is not protected, as before. Outside one, the cache lock now protects it.
- `set()` inside an outer transaction makes a plain read (the lookup) before its locking read. That can open MySQL's read view earlier than before. The locking read always sees the latest rows, and its own updated rows can be seen, so this can't leave two active rows. If another process adds the page's first rows under a different key at that moment, the new row may keep another spelling of the same name, and MySQL still treats those as the same page.

### 5. Stories and diff

qa/stories.md has slice 333. `git diff 30efeeca --stat` (with this result; the last numbers of this file move a little when the text changes):

```
 app/Http/Controllers/AdsDailyOutputController.php  |   5 +-
 app/Http/Controllers/ChatbotController.php         |   6 +-
 app/Http/Controllers/PsidCoverageController.php    |   6 +-
 app/Jobs/CheckImageFlow.php                        |  60 +-
 app/Services/Chatbot/ChatbotPageCheck.php          |   3 +-
 app/Services/Chatbot/ImageFlow.php                 | 106 +++-
 app/Services/PageSettings.php                      | 258 +++++++-
 app/Services/PageSettingsGrid.php                  |  24 +-
 docs/specs/333-page-settings-load.md               |  74 +++
 docs/specs/333-page-settings-load.result.md        | 315 ++++++++++
 qa/stories.md                                      |  46 ++
 resources/views/page_settings/index.blade.php      |   2 +-
 .../AdsDailyOutputPerformanceTest.php              |  13 +-
 tests/Feature/PageSettings/FakeMySqlConnection.php |  26 +
 tests/Feature/PageSettings/ImageFlowSavesTest.php  | 496 +++++++++++++++
 .../Feature/PageSettings/OldPageSettingsReads.php  |  80 +++
 .../Feature/PageSettings/PageSettingsLoadTest.php  | 690 +++++++++++++++++++++
 17 files changed, 2147 insertions(+), 63 deletions(-)
```

There is no migration and no unrelated file. `OldPageSettingsReads` and `FakeMySqlConnection` are test helpers.

### 6. Branch

Pushed as `fix/333-page-settings-load`. The code is at bd115266. This result and the stories are in the commit after it, the last on the branch (its id is in the report, because a file can't hold its own commit id).

## Story changes

Added slice 333 (S-333.1 to S-333.6) to qa/stories.md. No existing story changed. `AdsDailyOutputPerformanceTest` (spec 268, S3) keeps its meaning: it has one more small query, and pictures are read by stored name.

## Rulings

- **The lookup and the page's read are one statement.** The unchanged spec 316 tests allow one page_settings query on a miss. Cost: the SQL is longer, and a page with an unusual spelling needs a second query.
- **A name that starts with a non-breaking space (or another Unicode space) can match more on MySQL.** The collation treats that space like an ordinary one, but `TRIM` removes only ordinary spaces. If stored names start with ordinary spaces, the new filter can also find a name that starts with a non-breaking space. The reverse can happen when the requested name starts with one. An exact answer would need a function or a binary comparison on the column. If the first read-only check below returns no row, no stored name can be affected, and the two filters return the same rows. If it returns a row, look at it before release.
- **On SQLite, a trailing non-breaking space now counts as a space**, as on MySQL. The spec 316 test replaces SQLite's `LOWER` to act like that, and the new code never calls it. Only tests use SQLite.
- **`preload()` sends a page name of digits as text.** It was sent as a number before, because PHP turns such an array key into an int, so the bulk read found nothing and `get()` read that page itself. `get()` gives the same answer, and `preload()` now keeps that page in the memo. A number would also stop MySQL from using the index.
- **`preload()` takes no fill lock.** It never puts anything in the cache, so there is no result to wait for.
- **The cache is read again after the lock is taken**, so a process that missed just before the filler finished doesn't read the database again.
- **The generation is also checked just before the put.** A write between that check and the put can still leave an old map in the cache store, but under the old generation, so nobody accepts it (the spec 316 rule). The read that began before the write returns the old value once, as the spec 316 test expects. It is not kept in the memo.
- **No write lock inside an open transaction.** Waiting there would hold other rows. A database cache store on the same connection would also make the lock part of that transaction.
- **After 5 s without the lock, the write goes ahead** with MySQL's locks alone, so a stuck lock can't stop a setting from being saved.
- **A failed lock is reported on each try.** If only the lock store is down, each miss and each write reports an error, while reads and writes work. The lock names are hashes, and the code adds no value to the error.
- **`ShouldBeUnique` was removed.** A dead worker keeps that lock, and it can end just after the window. The next dispatch would then be dropped after setting a new window, so the page could wait almost 30 minutes.
- **5.3: what "no extra automatic check" means.** Check again and the nightly check never open, close or move the 15-minute window. A waiting re-check skips if one of them began after it was queued. A **new** failure after one of them still queues one re-check if the window is free, because the spec 274 tests pin that: a flow can break right after a good check. The first version (3b076821) also blocked that re-check, and 4 of those tests failed. So a failure soon after a manual check can cause one automatic check 2 minutes later, as today.
- **The window is 900 s from the failure, and 780 s from the start of a re-check.** A re-check runs 120 s after its failure, so two re-checks start at least 15 minutes apart, even if one started late. The exception is a lost mark. `markFailed()` still works at once.
- **A queued re-check skips if a newer check began after it was queued.** If that mark has ended (15 minutes) or can't be read, the re-check runs.
- **`markFailed()` with the same content saves nothing new**, only the time in the cache. Any difference is saved at once.
- **A check that changes nothing isn't sent to open page settings screens by the poll**, because no row changed. The new time shows after a reload or Check again.
- **`MIN(id)` and a read by id replace `ORDER BY id LIMIT 1` in `set()`.** MySQL can answer the old form by reading the table in id order. It didn't on the test data, so this is a precaution, for one more small query on a changed write.
- **The local MySQL check.** MySQL 8.0 was already installed, so nothing was downloaded. A new empty data folder in this worktree's ignored `storage/framework/testing` was used with no password, on 127.0.0.1 only, with made-up rows. The server was shut down with its own command and the folder was deleted. The check scripts are not in the repository. A file-cache entry left in this worktree's ignored cache folder was also deleted.

## Merge danger

**Blast radius:** `PageSettings` is read for almost every chatbot reply, and `set()` writes every page setting. The image check and its job affect only pages whose images go by the Botcake flow. No migration, setting, route or package.

**Mixed release (old and new code for a few minutes):**
- The page cache key and its content are the same (`page-settings:v3`, the generation), so both versions read and clear each other's entries. Old readers don't take the fill lock, so they can read the database at the same time. They follow the same generation rule.
- Old writers don't take the write lock. By reasoning only (not run): for an existing row, both lock the same row. For a new key, the old one locks a gap in (provider, key, active) and the new one a gap in N, but an insert needs both indexes. Two writers that both found nothing therefore block each other's insert, and MySQL stops one, as today.
- Old code still saves a row for each image check until it stops. New code compares without the times, so these rows don't count as changes.
- The old unique lock and the new window don't know each other, so a page can get extra re-checks while both versions run. Re-checks are limited to one per 15 minutes only once all processes run the new code.

**Queued CheckImageFlow jobs:** a job from the old code also carries `uniqueFor`, which is ignored (tested with a hand-written payload). It runs, unless a check began in the last 15 minutes and no re-check was queued by the new code after it. Its old lock stays until its 900 s end, and nothing new reads it. A job from the new code also works in the old code, which always runs the check.

**Restart:** restart the queue workers and chatbot pools so every process uses the new code.

**Revert:** revert bd115266, 3b076821 and 1804b380, and take out the four new test files of 31cb9f0d (they fail on the old code), then restart the same processes. No data needs changing. Old rows and the ones saved since are normal rows. The page cache stays valid. The fill and write locks end within 10 s, and the two re-check marks within 15 minutes. The `image-flow:checked` times expire within 30 days, and the old code doesn't read them. Until the next check, screens can show an older time. The old code then saves a row for every check again.

**Incepxion cherry-pick:** in order: 31cb9f0d (tests), 1804b380, 3b076821, bd115266. Don't release 3b076821 without bd115266. App files: `app/Services/PageSettings.php`, `app/Services/PageSettingsGrid.php`, `app/Services/Chatbot/ChatbotPageCheck.php`, `app/Services/Chatbot/ImageFlow.php`, `app/Jobs/CheckImageFlow.php`, `app/Http/Controllers/AdsDailyOutputController.php`, `app/Http/Controllers/ChatbotController.php`, `app/Http/Controllers/PsidCoverageController.php`, `resources/views/page_settings/index.blade.php`. Tests: `AdsDailyOutputPerformanceTest.php` and the four new files in `tests/Feature/PageSettings`. Each commit needs the ones before it. The commits hold nothing site-specific. The cherry-pick itself was not tried.

**Read-only checks before release** (on each site, at a quiet time, with a 15 s cap. These three were not run as written here, only their parts on the local MySQL):

1. Names that start with any kind of space. The expected result is **no rows**; then the old and new filters match the same stored names.
   ```sql
   SELECT /*+ MAX_EXECUTION_TIME(15000) */ page_name, HEX(page_name) FROM page_settings WHERE page_name LIKE ' %' GROUP BY page_name;
   ```
2. Plain `EXPLAIN` of the SQL in section 3, with a real page key and, for `preload()`, about 20 names. Expect N for the page reads, the lookup, `MIN(id)` and the prints query, and no scan of the table. Also check `SELECT @@global.transaction_isolation`: it must be `REPEATABLE-READ`. For the locking read, use `EXPLAIN` only and don't run it.
3. The active settings of every page, old filter against new, as counts and hashes only (no values). The expected result is **no rows**. It scans the table about twice, so run it once. If check 1 returned a row, this doesn't include its extra leading-space values, so compare that page by hand.
   ```sql
   SELECT /*+ MAX_EXECUTION_TIME(15000) */ o.n AS old_n, w.n AS new_n, o.h AS old_h, w.h AS new_h
   FROM (SELECT LOWER(TRIM(page_name)) AS pk, COUNT(*) AS n, BIT_XOR(CRC32(CONCAT_WS('|', id, provider, `key`))) AS h FROM page_settings WHERE active = 1 GROUP BY pk) o
   LEFT JOIN (SELECT page_name, COUNT(*) AS n, BIT_XOR(CRC32(CONCAT_WS('|', id, provider, `key`))) AS h FROM page_settings WHERE active = 1 GROUP BY page_name) w ON w.page_name = o.pk
   WHERE w.n IS NULL OR o.n <> w.n OR o.h <> w.h;
   ```

**After release (read-only):** new `botcake` / `image_flow.check` rows per hour should drop from about 2,000 to only real changes. Use an id limit and the 15 s cap:
```sql
SELECT /*+ MAX_EXECUTION_TIME(15000) */ COUNT(*) FROM page_settings WHERE id > ? AND provider = 'botcake' AND `key` = 'image_flow.check';
```
(`?` is the highest id noted an hour earlier.) The slow log should show no more page reads with `LOWER(TRIM(page_name))` on page_settings. Check that new error reports don't name the cache lock store, and that error 1213 on page_settings doesn't become more frequent.

## Not verified

- Production plans, production data, MySQL 8.4 and production timings.
- A Redis or database lock store with several processes, and old and new code running together.
- Postgres.
- The screens in a browser. The tests check the page's script text and the JSON, but the page's JavaScript wasn't run.
- The full test suite (left to the reviewer, per the working rules).
