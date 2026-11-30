# Result: spec 334 /owner/private shows its last saved numbers at once, then updates them

**Status:** amendment 334-1 in progress
**Date:** 2026-11-30
**Branch:** `feat/334-owner-private-instant` (cut from 548d702e)

## Plan

What the code says first (548d702e):
- A saved day carries the token it was read under. When the token is no longer the current one, the day counts as missing. A day mark that is absent counts as `0`. The cache can drop single keys (the Redis cache instance evicts the least recently used ones and keeps nothing over a restart), so a lost mark goes back to `0` and can make an older `0` entry valid again. Nothing compares two results of the same day: the last one to finish wins, whichever started first. One set of marks, read when `load()` begins, is used for all its reads, up to 240 s later.
- Today is read on the request itself when it is older than 120 s, without the range lock.
- /item and /item/photo read missing days on the request without any lock. The edit windows of /owner/private and /item send refresh=1 when closed with their button, and nothing when closed by a click outside them, even after a save.

### The order of results and the changed-day marks

1. **Marks.** Each part has a mark for "all days" and each part-day has its own mark, under the present keys (so a worker still running the old code is heard). Both are random and never used twice. A writer replaces them after its data is written. A **proof** is made of both marks, the fingerprint of the sender mappings for J&T, and a small value in app_settings (point 3).
   - **A missing mark proves nothing.** There is no default value any more. A day whose mark is missing is treated as changed: its numbers may be shown, but only as "Updating...". The next read creates the missing marks (`Cache::add`, so it never replaces a writer's mark) and reads all of them again before it reads any data. The same holds if the fingerprint can't be read.
   - So losing the cache, or only some marks, can only cause another read. No old entry or file can become current again, because a new random mark never equals its old one.
2. **A mark set during a read.** Each run of days reads its marks immediately before its data, and the result is stored with those marks. If a writer replaces one during the read, the stored proof is already out of date, so the day stays marked and is read again. After its reads, `load()` reads the marks again before it says how fresh the numbers are.
3. **A mark that couldn't be written.** If the cache refuses a writer's mark, the old mark could survive. `touch()` then puts a new random value in app_settings (`owner_private_days_epoch`). It's part of every proof, so every saved day must be read again. It's an existing table and one light lookup per open. It also works with several servers.
4. **Tickets.** After the marks and immediately before the data, each run takes a ticket from one atomic counter. The ticket is stored with the result, so a higher ticket means a read that started later. If the counter is lost, it starts again from the clock in microseconds, which is above every ticket given before. A ticket is also always above the tickets already saved for its days, even if the clock was wrong.
5. **Saving is compare-then-write**, under a short lock per part. Inside the lock it reads the saved cache entry and the file of each day again, and takes the newer one. The new result is written only if its ticket is higher, and it never replaces a result whose proof is current with one whose proof isn't. The file is written first, then the cache, so a lost cache never goes back behind what was already shown. If the file can't be written, the older file is deleted. If the lock can't be had, or is held for too long, nothing is saved and the day is read again later. The read whose result is refused uses the newer saved one for its own answer.
6. **What an answer may say.** A part-day is current only if its proof is the current one and its age is within the present limits (today_seconds for today and later, fresh_minutes within recheck_days, none before that). The time is taken when its read starts. Otherwise the answer is "updating".
7. **When an update is done.** The answer gives the highest ticket known at that time (`since`). The page asks again with it. Until every day that needed it has either become current or been read with a higher ticket, the answer is a small 202 without rows. Then it is the complete new numbers. If a day was marked again in the meantime, these numbers are shown as "Updating..." from their newer time, and the page keeps asking. So constant changes can't hide the new numbers, and they never look up to date.
8. **A failed read** saves nothing and leaves its ticket on its days. If it is above `since`, the page says that the update failed. A later success has a higher ticket, so the failure no longer counts. If J&T or projection numbers fail and any of their days never had numbers, all columns of that part are empty for that answer, and it is marked as failed. A sum with days missing is never shown.

### Build

1. Red tests first, one or more per case: `SavedDaysTest` (S-334.1), `SavedDaysOrderTest` (S-334.2), `DayFilesTest` (S-334.3), `OwnerPrivateFillTest` (S-334.4), `InstantPageTest` (S-334.5, node) and `InstantSpeedTest` (S-334.6).
2. `SummaryDays`: VERSION v2 (an entry now also has a ticket), the proof, tickets, saving, and `load()`. It first answers from saved numbers. It reads missing days only with a budget, and changed or old days only for the warm. The range lock is taken only when a day is missing, also for today.
3. `DayFiles` (new): one file per part-day on the local disk, with plain JSON in two lines (what it is, then the rows) and a checksum, written to a temporary file and renamed. The content and the shape of the rows are checked before use. Files are off in phpunit.xml, so a test never finds another test's numbers; the file tests turn them on with a fake disk.
4. itemSummary: one new field, `update`, outside the rows. Saved numbers come first for every caller, and `since` is for the page's own asking.
5. `owner-private:fill` and `QuietCheck` (new): only days with no saved numbers, one small run at a time, with a pause. Before each step it checks the time, the pages' requests, the locks, other heavy reads (which now sign in to a small list), the database's running queries, and the waiting jobs of the chatbot queues. A check that can't be read counts as busy. The schedule entry exists only with `fill_enabled`.
6. Page: one status line with aria-live, one timer, no change to the rows until the complete new ones arrive, nothing replaced while an edit window is open, no asking in a hidden tab, and it stops when the page is left. The edit windows on /owner/private and /item reload once, without refresh=1, and only after a save. On /item, the message after Refresh says that the numbers are still updating.
7. Update the spec 326 and 332 tests that pin the old behaviour, and list them with reasons. Then the stories, preview, speed numbers, targeted runs, result and push.

## What shipped

**Commits in order** (the Incepxion cherry-pick takes them in this order, after specs 326 and 332):
1. 2414b270, c130e6c7: spec, template, plan (docs)
2. 4cac3acf, cfbdf711: red tests (the second one adds a missing import, so that the failed-read cases get their data)
3. a9d1bcaa: the saved days (SummaryDays, DayFiles, item-summary, config, phpunit.xml) and the updated spec 326 and 332 tests
4. 5248b866: `owner-private:fill`, `QuietCheck` and the schedule entry
5. dff65081: the pages
6. 8dc83fe9: the open-window check no longer uses the names of the CEO-only windows (an existing test caught this), and the pinned /item renders
7. 06bf4217: the fill ends when its days can't be saved, with its test; a test for numbers read without a mark; the preview
8. 737052a1: the speed test packs and unpacks its cached values. **This is the last commit that changes code or tests.**
9. this result and the stories (docs)

**What changed:** the plan above was built as written. The main pieces:
- **`SummaryDays`:** `load()` answers from saved numbers. Only a day that never had numbers is read for a request that waits. Changed and old days are read by the warm. VERSION is now v2, because an entry also has a ticket. The four heavy queries are unchanged.
- **item-summary:** one new top-level field, `update` (`state`, `as_of`, `updated_at`, `since`, `ready`, `total`), in every answer. `since=<update.since>` with `async=1` gives a small 202 (`updating` or `failed`) until the new numbers are complete. The range lock is only taken when a day has no numbers, and this now includes today.
- **Page:** a status line between the header and the table. It asks every 5 s. If the new numbers have already changed again, it asks every 15 s. It stops when the update is done, fails, or has had no progress for 5 minutes. A hidden tab or an open window pauses it. Leaving the page stops it, and coming back loads again.
- **/item:** its edit window follows the same rule, and the message after Refresh now says when its numbers are still updating. Nothing else on /item or /item/photo changed.

## Evidence per done-when item

### 1. Every case has a passing test; which were red first

**Red on 548d702e's app code** (4cac3acf's tests): 85 tests, 84 failing (18 errors, 66 failures). Examples of the first failures:

| Cases | Failure on 548d702e |
|---|---|
| 1.1, 1.3, 1.5, 5.4 | heavy queries ran on the request, or there was no `update` |
| 1.3 (today without numbers) | 200 instead of 202: today was read without the range lock |
| 1.4 | 148 parts ready instead of 149: a changed day counted as a missing one |
| 1.7 | 500 when today's read failed; **`jnt_total` was 218, not empty, when one J&T day failed: a sum with a day missing** |
| 2.1 | the saved entry had no ticket, and nothing compared two results |
| 2.2, 2.3 | nothing was updated in the background, or there was no `update` |
| 3.x, 4.x, 6.x | no files, command, quiet check, schedule or config |
| 5.1 to 5.3 | no status line or background asking; a refresh=1 each time the edit window closed |

- **Passed on the base:** only `test_S_334_2_2_marks_are_read_again_before_every_run_of_days`, because `stale` only meant "old" there. Two of the rule breaks below cover what it checks; the second one makes this test itself fail.
- **Added after the code:**
  - `..._a_step_that_cannot_be_saved_ends_the_run_...` failed first. The fill read the same three days for its full 20 s and reported success. 06bf4217 fixes this.
  - `..._numbers_read_without_a_mark_are_never_current` passed at once. It fails when a missing mark counts as 0.
- **Changes to new tests after the red commit** (no case changed): the import above; the two range ends that one fill check expects; separate on/off switches for two failing tables; per-queue numbers in the busy check (which now uses a plain stand-in, because the mock couldn't be created twice); more data and value packing in the speed test.

**The tests catch wrong designs.** I broke one rule at a time, ran SavedDays, DayFiles and Fill, and undid it. All 19 were caught:

| Rule broken | Tests failing |
|---|---|
| save: the ticket is ignored | 2 (2.1) |
| save: an unproven result may replace a current one | 1 (2.1) |
| save: the file isn't looked at (the cache was lost) | 1 (2.1) |
| a missing mark counts as 0 | 1 (1.5), and since 06bf4217 also 2.3 |
| the marks are taken after the data | 2 (2.2) |
| the marks aren't read again after the reads | 2 (2.2) |
| a refused mark doesn't change the value in app_settings | 1 (2.3) |
| the age isn't checked | 6 |
| an update is only done when every day is current | 2 (1.6, 2.2) |
| a failure counts forever | 1 (1.7, both data sets) |
| the other days of a failed part stay | 1 (1.7) |
| tickets ignore the saved ones | 1 (2.1) |
| tickets may start again at 1 | 1 (2.1) |
| a save without its lock | 1 (2.1) |
| the fill reads beside another read | 2 (4.2) |
| the checksum isn't checked | 1 (3.2) |
| the shape isn't checked | 1 (3.2, 5 data sets) |
| the older file stays when the new one fails | 1 (3.2) |
| the request reads changed days itself | 27 |

### 2. Related tests

The full suite was not run. Targeted runs with Herd PHP 8.4 on SQLite, all on 737052a1:

| Run | Tests | Assertions | Result |
|---|---|---|---|
| tests/Feature/OwnerPrivate | 410 | 5,454 | 1 failure, also on the base |
| of which SavedDaysTest (new) | 16 | 261 | pass |
| SavedDaysOrderTest (new) | 14 | 121 | pass |
| DayFilesTest (new) | 30 | 1,742 | pass |
| OwnerPrivateFillTest (new) | 10 | 106 | pass |
| InstantPageTest (new, node) | 16 | 222 | pass |
| InstantSpeedTest (new) | 2 | 203 | pass |
| SummaryDaysTest | 8 | 89 | pass |
| SummaryDaysFixtureTest | 10 | 10 | pass |
| SummaryLoadingTest | 7 | 98 | pass, file unchanged (its node runner has more steps) |
| WarmOnlyWhenAskedTest | 11 | 321 | pass |
| JntDateFirstTest, JntSenderIndexTest | 21 | 130 | pass, files unchanged |
| tests/Feature/Item (item and item photo) | 375 | 5,688 | 1 failure, also on the base; 1 skipped |
| tests/Feature/RtsProjection | 57 | 357 | pass |
| tests/Feature/SummaryOverall | 18 | 840 | pass |
| 14 other files that name a changed file or read the schedule (Botcake 2, Chatblast 5, ItemTypes 1, Jnt 1, MetaAds 2, NightRun 2, StaffActivity 1) | 173 | 1,868 | pass |

The two failures are `SharedPagesBasePinTest::test_S_42_4_...` with "/owner/private" and `ItemTableFitScriptTest::test_every_catalog_column_id_...`. For the comparison, I switched this worktree, with nothing uncommitted, to 548d702e. Both fail there too, as the 326 and 332 results also say.

`SharedPagesBasePinTest` compares a hash of the whole page, so while it already fails, it can't show what this branch changed on /owner/private.

### 3. The spec 326 fixtures

- `JntDateFirstTest` S-332.2.4 (byte for byte against the ten files) and the spec 326 tests pass. No fixture file changed. `normal()` in `SummaryDaysTestCase` now also leaves out `update`.
- A stricter one-time check, outside the repository: the raw item-summary answers of the ten scenarios on 548d702e, compared with this branch. Only `cached_at`, `_cache` and `update` were cut out, so full precision, key order and row order were kept. They were **byte for byte identical, 10 of 10, in each of three ways**:
  - a first calculation;
  - saved before the change, then Refresh, the warm and a fresh open;
  - the same, but with the rows from the files.
- This check ran on 8dc83fe9. Since then, only the fill's unsaved-days check and tests have changed.

### 4. Speed, calls, files and states

**Speed** (S-334.6.1 with `OWNER_PRIVATE_334_SPEED=full`, on 737052a1). The data: 60 pages, 491,040 macro_output rows, 368,280 from_jnts and 3,960 ads (spec 326 used 60 pages, 473,360, 365,696 and 3,960). A 30-day range on SQLite, with a cache in memory that packs and unpacks every value. Other work was running on the computer. The full first calculation took 8.83 s.

| Open, every day saved | Average | Maximum | Runs | Heavy queries |
|---|---|---|---|---|
| fresh, from the cache | 0.276 s | 0.325 s | 20 | 0 |
| changed ("Updating..."), from the cache | 0.289 s | 0.321 s | 20 | 0 |
| cache emptied before each run, from the files | 0.536 s | 0.585 s | 20 | 0 |

The time to a real Redis or database cache isn't included.

**Calls for the saved days in one 30-day open** (S-334.6.2, the same for 3 and 40 pages). The page's other reads are as before and not in this table.

| Open | Cache reads | Cache writes | Locks | File reads |
|---|---|---|---|---|
| fresh, from the cache | 2 (all the marks, failures and the counter in one; all 150 entries in the other) | 0 | 0 | 0 |
| changed or old | 2, and 1 for the list of ranges | 1 (the list) | 0 | 0 |
| from the files | 3 | 1 | 0 | 150 (one per part-day that isn't in the cache, also when its file is missing) |

Each open also makes two light queries. One looks up one app_settings key and is new. The other is the mapping fingerprint, as before. The locks, tickets and saves only happen when a day is read. Refresh also writes its marks, in one call for each of the four parts.

**Where the files are:** `storage/app/private/owner-private-days/v2-<part>-<day>.json` (the `local` disk). For the seeded data, the 150 files of one 30-day range take 10.3 MB:
- orders: 574 KB (30 files)
- ads: 36 KB (30)
- J&T: 2.7 MB (60)
- projection: 7.3 MB (30)

Estimate for 150 pages with similar items and prices (2.5 times): about 26 MB for that range, and about 0.8 MB for each extra day in all four parts. The limit is 400 days, so the most is about 300 MB, if every one of those days had been opened in all four parts. Real item names and waybills that appear on several days can change this, so check it after the release (below).

**Files that are removed**, at most once a day, after a warm that had work or after a fill:
- **another VERSION:** it is never read again;
- **days more than `file_days` (400) ago:** their files are neither read nor written, so no range can use them. Those days stay in the cache, as before;
- **a name that isn't a day file:** nothing reads it;
- **temporary files older than an hour:** their writer died. A newer one may still be in use, so it stays.

**Every state:**

| State of the range | What the page shows | What is read |
|---|---|---|
| Fresh: every part-day is saved, its proof is the current one and it isn't too old | The numbers, `Updated <newest time>` | Nothing heavy, nothing asked for |
| Old: today or later over 120 s, or a day in the last 60 days over 15 min | The saved numbers at once, `Updating... numbers as of <oldest time of these days>` | Only these part-days, by the warm (within about a minute) |
| Changed: a writer's mark, touchAll, a mapping change (J&T), Refresh, a lost mark, or a refused mark (every saved day) | The same | The same |
| The cache lost, the files there | The files' numbers, as above. A file whose marks are still current counts as fresh | Every day whose marks were lost, and any that are old |
| Changed again during the update | The complete new numbers, as "Updating..." with their newer time | The day again, in the next run |
| Never computed (a day without a cache entry or file), also today | `Calculating… (N% ready)`, no rows, no status line. On /item and /item/photo, as before: one answer after the reads | /owner/private: those days for up to 5 s if no one else is reading the range, and then the warm reads them. /item: all of them on the request |
| The update failed (a read failed, a request failed, or no progress for 5 minutes) | The numbers stay, `Could not update. Numbers as of <time>.` with "Try again" | The warm tries again each minute, up to 10 minutes after the last ask. "Try again" is a normal open |
| J&T or projection failed, and one of its days never had numbers | All its columns are empty, and the same failed text. If complete numbers are already on the screen and updating, they stay | The warm, as above |
| Orders or ads failed on a day that never had numbers | The first load: the error row with "Try again", as before. If the same range's numbers are on the screen, they stay with the failed text | The next open, as before |
| A range with no orders | "No data for selected date.", as before, and the status line | As above |

### 5. Order of results, and the marks when the cache is lost

The plan explains the design. In short:
- **An older result can't replace a newer one.** Each read takes a higher ticket than every read that started before it. Under the save lock, it is only saved if its ticket is higher than those of both the cache entry and the file. The file is also checked when the cache was lost. A result with replaced marks never replaces a current one, even if a pause gave it a higher ticket. The file is written before the cache, and deleted if it can't be written.
- **A lost cache can't make an old result current.** A proof needs the actual marks: a missing one proves nothing, and a new random one never equals the old one. If the cache refuses a mark, every saved day stops being current through a value in app_settings. The mapping fingerprint is read again before every read and isn't kept between them.
- **Limits** (each needs an unusual failure):
  - The save lock lasts 60 s and no write to the cache begins after 30 s. A process that pauses for about 30 s at exactly that point, or a lock store that loses its locks during a save, could let an older result win.
  - The ticket counter would have to be lost and the clock moved back past its old value, while a slower read is still going on. The saved tickets of the same days are still checked.
  - If both the cache and app_settings refuse a change, the old mark may stay. The log then has an error with the marks' names. Recent days are read again after 15 minutes. Older ones stay until the next change or a Refresh.
  - If a file can't be replaced or deleted (file permissions), a lost cache can show that older file. It never counts as current without its marks. With several app servers, see Merge danger.
  - If an import dies before it sets its marks, its days are only found by their age, as before.

### 6. Stories and diff

qa/stories.md has `## Slice 334 – Owner private instant` (22 cases). `git diff 548d702e --stat`:

```
 app/Console/Commands/OwnerPrivateFill.php          |  92 ++++
 app/Console/Commands/OwnerPrivateWarm.php          |   4 +-
 app/Http/Controllers/OwnerPrivateController.php    |  70 ++-
 app/Services/OwnerPrivate/DayFiles.php             | 197 +++++++
 app/Services/OwnerPrivate/QuietCheck.php           |  49 ++
 app/Services/OwnerPrivate/SummaryDays.php          | 603 +++++++++++++++++----
 config/owner_private.php                           |  33 +-
 docs/specs/334-owner-private-instant.md            |  82 +++
 docs/specs/334-owner-private-instant.result.md     | 371 +++++++++++++
 docs/specs/334-preview.html                        |  98 ++++
 phpunit.xml                                        |   3 +
 qa/stories.md                                      |  54 +-
 resources/views/item/index.blade.php               |  24 +-
 resources/views/owner/private.blade.php            | 128 ++++-
 routes/console.php                                 |  12 +
 tests/Feature/Item/SuppliersGroupTest.php          |  18 +-
 tests/Feature/OwnerPrivate/DayFilesTest.php        | 311 +++++++++++
 tests/Feature/OwnerPrivate/InstantPageTest.php     | 357 ++++++++++++
 tests/Feature/OwnerPrivate/InstantSpeedTest.php    | 192 +++++++
 .../Feature/OwnerPrivate/OwnerPrivateFillTest.php  | 293 ++++++++++
 tests/Feature/OwnerPrivate/SavedDaysOrderTest.php  | 333 ++++++++++++
 tests/Feature/OwnerPrivate/SavedDaysTest.php       | 351 ++++++++++++
 tests/Feature/OwnerPrivate/SavedDaysTestCase.php   | 149 +++++
 tests/Feature/OwnerPrivate/SummaryDaysTest.php     |  18 +-
 tests/Feature/OwnerPrivate/SummaryDaysTestCase.php |   4 +-
 .../Feature/OwnerPrivate/WarmOnlyWhenAskedTest.php |  21 +-
 tests/js/private-load.cjs                          |  82 ++-
 27 files changed, 3731 insertions(+), 218 deletions(-)
```

No migration, table, package, route or permission. The only changes outside the app code, tests and docs are in phpunit.xml (files and fill are off in tests).

### 7. Preview

docs/specs/334-preview.html shows the five states with made-up numbers. It has no script, link or address to load anything from. **I haven't checked it by eye:** the browser pane opened the local file, but its tools can't look at local files.

### 8. Pushed

To origin/feat/334-owner-private-instant. The final commit is the one that adds this result; its hash is in the report.

### The final SQL

The four heavy queries (orders, ads, J&T and projection) are **unchanged**, including their values and how many days each one reads for the page, /item and the warm. The fill uses the same queries for at most 3 days (projection: 1 day). These are the new or changed queries, with MySQL's quotes:

```sql
-- New: 1 per open. When days are read: 1 more per load() (an open with a missing day calls it twice) and 2 per run of days. Unique key on `key`.
select `value` from `app_settings` where `key` = ? limit 1

-- Unchanged SQL. Before, once per open. Now also for each J&T run, before its data and during its save, and once after the reads.
select `id`, `PAGE`, `SENDER_NAME` from `page_sender_mappings` order by `id` asc

-- Only when the cache refuses a mark (AppSetting::set): the first, then one of the other two.
select * from `app_settings` where (`key` = ?) limit 1
insert into `app_settings` (`key`, `value`, `updated_at`, `created_at`) values (?, ?, ?, ?)
update `app_settings` set `value` = ?, `app_settings`.`updated_at` = ? where `id` = ?

-- The fill, before each step. Reads no table. (Postgres: SELECT COUNT(*) AS n FROM pg_stat_activity WHERE state = 'active'.)
SHOW GLOBAL STATUS LIKE 'Threads_running'

-- The fill, before each step, for chatbot-high and chatbot. Only with the database queue; with Redis it is one LLEN per queue.
select count(*) as aggregate from `jobs` where `queue` = ? and `reserved_at` is null and `available_at` <= ?
```

The fingerprint and the light lookup came from a query log of an open. The others come from the code and the framework, not from a MySQL log. With a database cache store, the cache calls are also queries on its table (one `key in (...)` query for each of the two reads, the first with up to 305 keys).

## Story changes

- **New:** slice 334, S-334.1.1 to S-334.6.2.
- **S-326.1.2** (`SummaryDaysTest::test_S_326_1_2_an_import_that_touches_nov_28_...`): the changed day was read on the request. The open now makes no heavy query, and the same checks run on the warm's read.
- **S-326.1.4** (`..._1_4_today_is_recomputed_...`): the same for today.
- **S-332.1.3**, three tests in `WarmOnlyWhenAskedTest`:
  - `..._an_open_with_one_missing_day_...`: a changed day is no longer missing, so the test now deletes the saved day.
  - `..._one_day_older_than_fresh_minutes_...`: it made the other days new again by marking them, which no longer makes them missing. It now deletes them before they are read again.
  - `..._today_and_the_days_before_recheck_days_do_not_ask_by_age` is now `..._today_asks_by_age_since_spec_334_and_the_days_before_recheck_days_do_not`: the request no longer reads today, so it must ask.
- **`SummaryDaysTestCase::normal()`** also leaves out the new `update` field.
- **`SuppliersGroupTest`:** all eight pinned /item renders are updated, with the reason in its comment. With 548d702e's /item view in place, all eight old hashes still matched, so this view's diff is the only cause.
- **`tests/js/private-load.cjs`:** more steps and recorded values. Its earlier ones are unchanged.

## Rulings

### Amendment 334-1 (word for word)

Amendment 334-1: an independent review of 334 (70f2c9b6) found a wrong-number bug and other problems to fix. Continue in C:\mira\mira\projects\likha-wt334, on the same branch, with the same working rules. Don't touch likha-rel-b3 or likha-incx-rel-b3: tests are running there. Save this amendment word for word under Rulings in the result, without naming anyone. For each item, check the code yourself and write the failing test first. If a finding is wrong, say why and give your evidence instead of changing the code.

**Must be fixed**
1. **Numbers from different times are combined (blocker).** The summary combines saved orders and ads with the live `daily_page_primary_item` rows (OwnerPrivateController around 1807-1851, the streak check at 423-437 and 1994, and the `$slice['orders']` fallback at 2020). An old day can then show today's main item, price, included dates or order count with old ads and proceed. Each saved day must hold everything that day's answer needs, from one time. Save its main-item rows with its orders, in the same read and after its marks, and check their shape. Use these saved rows for the anchors, range rows and streak check of every saved day. If the streak check or an anchor needs days outside the range, find a consistent source for them too, and explain it. Any other data the answer still reads live must be listed in the result, with the reason it can't mix times. If one can, fix it the same way. Every writer of that table must mark the affected days: check LiveOrder, `SupplyRefreshPrimaryItems`, `RecomputePrimaryItemsForAliases`, OwnerPrivateController:3522 and any other. Once updated, every number must still equal a full calculation, and the spec 326 scenarios must give the same bytes. Test with the real recompute-then-mark steps: a page with new orders but no saved ones, a changed main item, a changed COD, a changed alias, and a streak that crosses the range's start. For each, the first answer must equal the earlier complete answer, and the updated one a full calculation.
2. **Old days become "Updated" for good (SummaryDays 284-287).** A day may skip the age limit only if it was read after it had left the recheck window. Otherwise it uses fresh_minutes, so it's read once more. Test a day first read inside the window and opened after it leaves, with newer days in the range.
3. **/item and /item/photo show old numbers without saying so.** /item needs a lasting status line from `update` on every load, including when a part failed. /item/photo needs a short note when its list may be old. Neither has to ask for updates by itself. Keep the existing fields.
4. **Save snapshot can permanently save old or mixed numbers (private.blade.php 2617-2665 and 542; item/index.blade.php 1985 and 768).** Allow saving only when the shown rows are fully up to date, belong to the selected range and aren't loading. Otherwise the button is disabled and says why. If the server accepts a snapshot, it must also refuse one that says its numbers aren't up to date. Use only the existing save request and no migration, and explain what the server can and can't prove.
5. **An open page must not keep re-reading in the background.** The owner wants background work only because he opened the page. After an open, Refresh or save, the page asks until it has **one** complete new answer. Then it stops, even if a day has changed again. If newer changes exist, it says `Numbers as of <time>. Newer changes: press Refresh.`, using the oldest time as the spec says. The next open, Refresh or save starts one new update. If no complete answer arrives within 5 minutes without progress, show the failed state as now. Test constant changes for over 15 minutes and count every background read.
6. **An open tab from before the release** shows "Refreshed from database" over saved old numbers after Refresh. If the server can tell an old tab's Refresh from a new one (for example, a parameter that only the new page sends), an old tab's Refresh must still wait for a full new read, as it does today, within the present limits. If not, say why. Keep the reload step in Merge danger either way.
7. **`Updated <time>`** must not claim that all the numbers are newer than they are. Show the oldest read time among the days that still have an age limit. If every day is final, show the newest time.
9. **An older cache entry can return after a newer file was saved** (SummaryDays 393-398 and 311-318). After a skipped or refused cache write, remove the older entry. If that fails too, the next read must compare the cache and file before it uses either. Test both.
11. **The fill has no limit on one query.** Give each of its SELECTs a time limit (on MySQL, a per-query hint or a session limit that's put back afterwards), well below the 900 s lock. A step's total must also stay below it. Stop cleanly when a limit is reached. Don't change the other reads' limits. Remove the advice to run the fill by hand before this is fixed.
12. **`OWNER_PRIVATE_FILL=off` and `no` turn it on.** Read both settings with FILTER_VALIDATE_BOOL. Any value it doesn't know means off for the fill, and for the files it means the default.

**Also**
- 8 (file users): no code change. Make the pre-release check clear: the web, worker and scheduler users, the umask, and the folder's owner. Say what happens if they differ.
- 10 (an order on two days counted twice in the projection, from before this spec): don't change it here. Put it in the result as a known problem, with a small test that shows it happens, if that's cheap. Include a bounded, read-only count to run before release.
- Revert: deleting only the files isn't enough before a second release. Raise VERSION or remove both the v2 cache entries and the files. Update Merge danger.
- If v2's saved shape changes, VERSION can stay v2, because v2 was never released. Say so.

**Rules:** no migration, table, package, route or permission. Run your own tests, all the related folders and the spec 326 byte-for-byte comparison, but not the full suite. Run nothing in parallel, because other work is using this computer. Measure the speed again (S-334.6), since saved days now hold more data: give the average, the maximum, and how many took over 10, 30 and 60 s, with no medians, plus the size of the files. Update the stories, the preview and the result. Commit and push only feat/334-owner-private-instant. Leave nothing running.

**Report:** each item (fixed, with its test, or not needed, with evidence), the final commit, the test counts, the speed and sizes, any change in what the owner or staff see, and anything not verified. If one of these needs an owner decision, stop and report it instead of choosing for them.

### My rulings

- Ruling: `Updated <time>` is the newest time of the day parts used. The spec doesn't say which time this is, and the newest one moves forward after an update. Cost if wrong: other fresh days can be up to 15 minutes older than the line says. Days over 60 days old can be older still. To use the oldest one, change `newest` in `judge()`.
- Ruling: a saved day's time is when its read starts, not when it ends. Its numbers are from that moment at the latest. Cost: a slow read uses up some of its 120 s or 15 minutes.
- Ruling: VERSION is v2, because an entry now has a ticket and a different proof. Old code that is still running can't then overwrite a newer result. Cost: **the first open after the release calculates its range once.** Running the fill by hand first avoids this for the default range.
- Ruling: today without saved numbers is calculated under the range lock and within the 5 s limit, before the other missing days. This keeps reads of a range one at a time. Cost: when someone else is reading the range, the page shows "Calculating..." instead of reading today itself.
- Ruling, **a change from today's behaviour:** when a J&T or projection read fails and one of its days never had numbers, all columns of that part are empty, and that part isn't tried again on that request. The spec says that the failure leaves those columns empty today. In fact, 548d702e only left out the failed days, so it showed a sum with days missing (218 in the test). The spec never allows this. Cost: columns that used to show a partial number are now empty until the next run.
- Ruling: if the new numbers have already changed again, they still show, as "Updating..." with their newer time. If the page waited until every day was current, a busy day could hide the new numbers forever. Cost: a page that shows a busy today asks every 15 s and the warm reads today again each minute, as long as that tab is visible. A hidden tab stops this: the last ask ends after 10 minutes.
- Ruling: while updating, asking with `since` gives a small 202 without rows, with no new route. Cost: each time, the server still reads the marks and the saved days. That is why it asks every 5 s, not every 3.
- Ruling: after 5 minutes without progress, the page says that the update failed. The time in a hidden tab or with an open window doesn't count. Cost: if the warm works longer than that on other ranges, "Try again" is needed once.
- Ruling: one failed request while updating counts as failed, and "Try again" starts again. The spec doesn't ask for automatic retries.
- Ruling: new rows don't replace the old ones while a window or a row edit is open, because the note windows keep their row. The page asks again after it is closed. An ad preview also counts. Cost: the update waits while one of them is open.
- Ruling: if complete numbers are on the screen and a day's saved numbers are lost during the update, the old ones stay until the new ones are complete. A new load of that range shows "Calculating...", as the spec says.
- Ruling: an edit window closed by a click outside it now acts like its Close button (before, it never reloaded). An unclear answer to a save (no answer, 5xx or unreadable) counts as a save, so it costs one light request at most. A 4xx answer, or a 200 that says it wasn't saved, doesn't.
- Ruling: /item's edit window follows the same rule. Without this, each close would mark 150 saved part-days as changed for both pages. /item's Refresh returns the saved numbers at once, as decided for every request. Its message now says "Updating... numbers as of ... Load again in a minute for the new ones." Before, it would have said "Refreshed from database" over old numbers. /item doesn't ask by itself. Cost: one more load on /item after Refresh.
- Ruling: the files are on the `local` disk, as the spec says. That disk has `serve` on, so Laravel has its own `/storage/{path}` route for the whole disk. It was there before, and it only answers an address signed with the app's key. Nothing signs one for these files. A test checks for a 403 or 404 without a signature, and that no other file in `app`, `routes` or `resources` names the folder. I didn't turn `serve` off, as that would affect other files. Cost if wrong: someone with the app's key could read them, but that key already opens more than this.
- Ruling: `file_days` is 400. The date fields accept any day, so without a limit, every day could still be used. 400 days is over a year, and the disk use stays limited. Cost: after a lost cache, older days must be calculated again.
- Ruling: a file has a checksum and its row shapes are checked, so a changed or cut file can't show wrong numbers. Cost: part of the 0.5 s of an open from the files.
- Ruling: a refused mark makes every saved day be read again, not just its own days. It's simple, works with several servers and needs no new table. It should be very rare. Cost: one full read of each range that is opened afterwards.
- Ruling: the fill counts as busy with more than 6 running queries (its own look is one) or more than 5 chatbot jobs that are due and not started (both queues together). Both looks are light and change nothing. MySQL's count is for the whole server, so it includes other apps and slow queries. Jobs waiting for a later time don't count. **I haven't measured these limits on production.** Check them before turning the fill on (below).
- Ruling: the fill holds the warm's lock and the range's lock only during a step. Other heavy reads sign in to a short list, because /item takes no lock and other ranges have their own. Only the fill keeps away because of that list. Pages and the warm don't, as before. Cost: a read that takes over 15 minutes is no longer on the list. A page of another range can also start its own read during a step.
- Ruling: nothing can stop a query that has already started. The fill only checks between its small steps, as the warm does.

## Merge danger

### The first open after the release
- Nothing is saved under v2 yet. The first open of each range shows "Calculating… (N% ready)" until every day is read. With specs 326 and 332, this works in the same way and takes about as long as their first calculation. /item and /item/photo read all of a range on one request, so on the larger site, **open /owner/private with the same range first** (a 504 there leaves the finished runs saved).
- To avoid this for the default range, run `php artisan owner-private:fill` by hand at a quiet time **after the release and before the owner opens the page**, and again if it stopped early. Its line shows how many part-days are left. It works with the nightly run off.
- After that, the numbers show at once. The marks that are already in the cache stay valid.
- There is no migration and no queued job changes. Rebuild the config cache with the deploy. If that doesn't happen, the code's own defaults are the same, and the fill stays off.
- **Cache:** up to about the size of the present saved days is added. The old v1 entries stay and are no longer used. Redis drops them when it needs the space. With a database cache, they stay in its table until it is cleaned. Nothing else needs to be cleared, and don't clear the whole cache for this.

### Old and new code at the same time
- They use different entries (v1 and v2), so neither can overwrite or show the other's. They use the same marks, so workers that still run the old code mark days for the new code too. Restart them as in a normal deploy. Until then, if the cache refuses one of their marks, they don't record it in app_settings.
- A warm that began with the old code finishes with v1, and the new one starts a minute later. The warm lock, range locks and list of ranges work with both. If both run at once, the old code reads today without the range lock, and its reads aren't on the new list. Don't run the fill until the old processes have ended.
- A tab that was opened before the release gets the saved numbers, but has no status line and doesn't ask for the new ones. Its edit window still sends refresh=1. Reload it once.

### Revert
- Revert the code and test commits in reverse order (737052a1 to 4cac3acf), or set app, config, routes, resources and phpunit.xml back to 548d702e. The reverse patch of these applies cleanly to 737052a1 (`git apply -R --check`; no revert was run). Then rebuild the config cache. Reverting only some of them isn't supported: the page needs the new answer, and the fill needs the new SummaryDays.
- The old code uses its v1 entries again if they are still there. Days that now have a mark for the first time are read again, so the first open can show "Calculating...".
- **If the nightly fill was on, turn it off first** (below) and check that no fill is running, so none runs or starts during the revert.
- **Leftover files:** the old code never reads them. Delete only the folder `storage/app/private/owner-private-days`. Do this **after a revert and before any second release**, because the old code can't record a refused mark in app_settings. At most, it costs one calculation. The v2 entries in the cache can stay after the revert. Before a second release, their marks are checked in the same way, or VERSION can be raised to be completely safe. Leftover v2 cache keys and the `owner_private_days_epoch` row (if there is one) do nothing.

### Disk use and file permissions
- See done-when 4: about 26 MB for the default range with 150 pages, and at most about 300 MB (an estimate, not measured). A full disk doesn't break the page. The newer numbers stay in the cache, with one warning per request or run. The older file is deleted.
- The web user (for calculations on a request) and the users of the scheduler and manual commands all write these files. The folder gets mode 0775 and the files 0666, both reduced by the user's umask (usually 0755 and 0644). If these users are different, one may read the other's files but not replace or delete them. The page still works from the cache, with one warning per request or run. But **after a lost cache, an older file could show as "Updating..."**. It's best to run the scheduler, workers and manual fill as the web user. The supervisor files in `deploy/` use www-data; I couldn't check the scheduler's user. Check this before the release, and create the folder or correct its owner then if needed.
- Numbers from a file are never loaded back into the cache. The file is used until the day is read again.

### More than one app server
- The marks, tickets and locks need one cache store that all servers share, as the present marks and locks do. A server with its own cache can't hear another one's marks (also true before).
- Each server has files only for the days that it saved. If the shared cache is lost, two servers can show numbers from different times until the update is done. Each shows its own time, and neither counts as current without its marks.
- A save looks at the shared entry and at its own server's file. If the cache is lost **between** a newer save on server A and an older, slow one on server B, B can put its older result in the empty cache. It isn't current, because its marks were lost, so it shows as "Updating..." and is read again. With one app server, the file prevents this, and it is tested. Guaranteeing this for several servers needs a shared place that outlives the cache.
- The fill and the warm run on one server (`onOneServer`), so the other servers' files can be older or missing.

### Read-only checks
**Before the release, and before turning the fill on:**
1. `grep -n "CACHE_STORE\|'serve'" config/cache.php config/filesystems.php` shows the code's values. `php artisan tinker --execute="echo config('cache.default').' '.config('filesystems.disks.local.root');"` shows the real store and folder.
2. `ls -ld storage/app/private`, `df -h storage`, and which users run the web server, the workers and the scheduler (`ps -eo user,cmd | grep -E "php-fpm|horizon|schedule" | head`).
3. `SHOW GLOBAL STATUS LIKE 'Threads_running';` 10 times, some seconds apart, at a normal time and at about 03:15 Manila. `fill_max_queries` (6) should be above a quiet night's numbers and below a busy time's.
4. `EXPLAIN SELECT value FROM app_settings WHERE \`key\` = 'owner_private_days_epoch' LIMIT 1;` expected: the unique key on `key`, `const`, or "no matching row in const table".

**After the release:**
1. `php artisan schedule:list | grep owner-private` shows only `owner-private:warm`.
2. Open /owner/private, wait until it is ready, then reload it. In the browser's Network tab, `item-summary` answers 200 in under 2 s, with `_cache: "hit"` and an `update` field. If it says "Updating...", there are small 202 answers every 5 s and then one full answer.
3. `ls storage/app/private/owner-private-days | wc -l` (about 150 for the default range), `du -sh storage/app/private/owner-private-days`, `ls -l storage/app/private/owner-private-days | awk '{print $3}' | sort | uniq -c` (one user), and `find storage/app/private/owner-private-days -name '*.tmp-*' -mmin +60` (nothing).
4. `grep -h "owner_private\|owner-private" storage/logs/laravel-*.log | grep -v "nothing to do" | tail -20` has no new warnings about files, marks or saves.
5. `SELECT \`key\`, updated_at FROM app_settings WHERE \`key\` = 'owner_private_days_epoch';` gives no row. A row means that the cache refused a mark at that time.
6. `curl -s -o /dev/null -w '%{http_code}\n' https://<site>/storage/owner-private-days/v2-ads-<yesterday>.json` (use a day that has a file) gives 403 or 404, never 200.
7. More than 10 minutes after the page is closed, the warm's lines say "nothing to do" and the process list shows no from_jnts read from it.

### Turning the nightly fill on and off (out of scope here; not turned on)
- **On:** do check 3 above and run `php artisan owner-private:fill` once by hand at a quiet time. Then set `OWNER_PRIVATE_FILL=true` in the site's env file and run `php artisan config:cache`. `php artisan schedule:list | grep owner-private:fill` should show `15 3 * * *` with Asia/Manila. The next day, `grep "owner-private:fill" storage/logs/laravel-*.log | tail` has one line for the night, with how many were read, how many are left, and why it stopped. If it often says that the database is busy at that time, compare with check 3 before changing the limit.
- **Off:** set it to `false` or remove it, then run `php artisan config:cache`. A run that has already started ends by itself, at the latest after 20 minutes and its last step, or when a page asks for a range.

### Files the Incepxion cherry-pick touches
- **New:** app/Services/OwnerPrivate/{DayFiles, QuietCheck}.php, app/Console/Commands/OwnerPrivateFill.php, tests/Feature/OwnerPrivate/{SavedDaysTestCase, SavedDaysTest, SavedDaysOrderTest, DayFilesTest, OwnerPrivateFillTest, InstantPageTest, InstantSpeedTest}.php, docs/specs/334-*
- **Changed:** app/Services/OwnerPrivate/SummaryDays.php, app/Http/Controllers/OwnerPrivateController.php, app/Console/Commands/OwnerPrivateWarm.php (a comment), config/owner_private.php, routes/console.php, resources/views/owner/private.blade.php, resources/views/item/index.blade.php, phpunit.xml, tests/Feature/OwnerPrivate/{SummaryDaysTestCase, SummaryDaysTest, WarmOnlyWhenAskedTest}.php, tests/js/private-load.cjs, tests/Feature/Item/SuppliersGroupTest.php, qa/stories.md
- Specs 326 and 332 must be there first. Nothing in this change is for one site only.
- **Likely conflicts:** qa/stories.md (the end of the file), phpunit.xml, and the eight hashes in SuppliersGroupTest if that site's /item page is different. In that case, check first that the old hashes match with the old view, then update them there. Don't copy Likha's hashes. **phpunit.xml must get both lines**, or tests could read each other's day files.

## Not verified

- **MySQL, Postgres and Redis:** tests run on SQLite with a cache in memory. I haven't run MySQL plans or times, real Redis or database-cache calls, evictions, locks or counters, or the two busy looks on a real server.
- **Processes:** two real processes or two app servers at once. The order tests run one read inside the other in one process.
- **Files:** Linux permissions with two users, a full disk and a server crash while a file is being written. The tests use a folder that can't be created, a short write, and broken files. Nothing forces a finished file from memory to the disk before the rename. After a power loss, an incomplete file fails its checksum and is ignored.
- **The pages:** a real browser (layout, scrolling, hidden tabs, back and forward) and a real screen reader. The page's code ran in node, and the preview wasn't checked by eye.
- **The full suite:** it wasn't run. The size with 150 pages is an estimate.
