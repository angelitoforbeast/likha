# Result: spec 334 /owner/private shows its last saved numbers at once, then updates them

**Status:** amendment 334-2 in progress. Before it: done, with amendment 334-1 (nothing merged or deployed; MySQL, Redis and a real browser not checked)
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

### Plan for amendment 334-1

The plan above stays as it was written. Where the two differ, this one counts: points 3 to 5 and 7 of the first one now work as below.

1. **One time per day.** A saved `orders` day also holds its main items and the groups (aliases) of its item names. They are read in one REPEATABLE READ transaction, after the marks and the ticket. The answer reads nothing from `daily_page_primary_item` any more.
2. **The days before the range.** Only the streak needs them. A fifth, light part, `before`, is kept for each first day of a range. For each page, it has the last main item before that day, and the days it stayed the same. Its proof includes the marks of the orders of all 400 days before it, so a change to any of those main items makes it changed. It needs only one read of the small main-item table, so it is read at once when it is missing.
3. **Aliases.** Each saved day knows which group each of its names was in. If a change of the aliases moves one of those names, the day has changed. While all days still have the same old aliases, the answer also uses them for costs, settings and J&T. They are saved with the anchor day, for all names of its families. Once some days have other aliases, days with the old groups can't be added to them, so they count as missing. An alias that moves none of a day's names changes nothing for that day.
4. **Marks by the writers.** `DailyPrimaryItemService` is the only writer of the main items. It compares each day's rows before and after, under the lock of its own transaction, and marks only the days that changed. All marks wait for the commit.
5. **One update per open.** An update has an id: its ticket, and one bit for each part-day that is missing, changed, old, or will be too old within 5 minutes. The page sends it back. The warm reads each of those days once, and then the range leaves the list. Later changes wait for the next open, Refresh or save. The page stops at the first complete new answer. Nothing more has to be kept on the server.
6. **Old tabs.** Only a request with `saved=1` gets changed numbers, because only the new pages can say how old they are. Others work as they did before this spec.
7. **Final days** by when they were read, the **oldest time** after "Updated", **cache and file** compared when the entry isn't current, **snapshots** checked by the page and the server, **time limits** for the fill, and both **settings** read strictly.

## What shipped

**Commits in order** (the Incepxion cherry-pick takes them in this order, after specs 326 and 332):
1. 2414b270, c130e6c7: spec, template, plan (docs)
2. 4cac3acf, cfbdf711: red tests
3. a9d1bcaa, 5248b866, dff65081, 8dc83fe9, 06bf4217, 737052a1: the first version with its tests (06bf4217 also has the preview)
4. 70f2c9b6: the first result and stories (docs)
5. dbc53059: amendment 334-1 (docs)
6. 4ba8b57d: its red tests. SummaryDaysTest and WarmOnlyWhenAskedTest are again **exactly as at 548d702e**
7. b39feb1a: the server side of the amendment
8. 02bf30cd: tests for the update's own days, and changed test numbers
9. 5b785c95: the pages, with their tests
10. ca5a08b7: the pinned /item renders
11. 1ffab1b7: one more alias test, and the preview
12. 554381cc: the reasons next to Save Snapshot no longer use the name of the CEO's button, because an existing test checks that other roles' pages don't have it
13. 8012437d: the pinned /item renders again
14. this result and the stories (docs). **The last commit that changes code is 554381cc, and the last one that changes tests is 8012437d.** After 1ffab1b7, only those texts, their tests, the preview and the pinned renders changed.

Take all of them together. The first version alone has the wrong-number problem of the amendment.

**The final state:**
- **`SummaryDays`:** `load()` answers from saved numbers. Only a day that never had numbers (or can't be used with the others) is read for a request that waits. The warm reads each day of an update once. There are five parts: orders (with main items and aliases), ads, J&T, projection and, new, `before`. **VERSION stays v2, although the saved rows of v2 have changed since the first version. v2 was never released, so no v2 entry or file of the old shape exists on a site.** On a developer's computer that ran the first version, clear the cache and delete the files once.
- **item-summary:** one top-level field was added, `update` (`state`: fresh, updating, newer or failed; `as_of`, `updated_at`, `since`, `ready`, `total`). New parameters, used only by the new pages: `saved=1`, and with `async=1`, `since` (it has numbers and waits for the new ones) or `asked` (it says "Calculating..."). Both are the update's id.
- **/owner/private:** the status line between the header and the table. It asks every 5 s until it has one complete new answer, a failure, or 5 minutes without progress. A hidden tab or open window pauses it. Leaving the page stops it, and coming back loads again.
- **/item:** the same kind of line for every load. It doesn't ask by itself. The edit window follows the same rule. **/item/photo:** a note when its list may be old or not complete.
- **Save Snapshot** (both pages and the server): only fresh numbers of the selected dates.
- **`owner-private:fill`** (off), with `QuietCheck` and `QueryLimit`; **`DayFiles`**; config.

## Amendment 334-1, item by item

I checked each finding in the code of 70f2c9b6 first. **All of them were right**, so no item is "not needed". Their tests failed on 70f2c9b6 (see done-when 1).

| Item | Now | Tests |
|---|---|---|
| 1. Numbers from different times | Fixed (below) | S-334.7.1 to 7.4: `SameTimeTest` |
| 2. Old days "Updated" for good | Fixed. A day is final only if it had already left the last 60 days **when it was read**. Otherwise it has the 15-minute limit, so it is read once more and is then final | S-334.7.5 |
| 3. /item and /item/photo | Fixed. Two older problems had to be fixed too, or the line could be wrong: an error answer emptied the table without a word or left rows of other dates, and a late answer of an older load could replace a newer one | S-334.5.5: `ItemStatusLineTest` (both pages' own code in node) |
| 4. Snapshots | Fixed on both pages and on the server (below) | S-334.5.6: `InstantPageTest`, `ItemStatusLineTest`, `SnapshotUpToDateTest` |
| 5. Background reads | Fixed. 20 minutes of constant changes, before, during and after each run: **one run reads 4 part-days once each, and the next 19 runs read nothing**. The page gets one new answer. Three more asks (an open, a Refresh and a reload) start exactly one update each | S-334.1.8, S-334.5.1 |
| 6. Old tabs | Fixed. The new pages send `saved=1`. Without it, changed days and an old today count as missing, so an old tab's Refresh or load waits for a full read: "Calculating..." on /owner/private (at most 5 s per request, the rest in the background), and one request on /item. The spec 326 and 332 tests, unchanged again, also cover this. A reload is still needed (Merge danger) | S-334.1.9 |
| 7. `Updated <time>` | Fixed: the oldest read time among the days that still have a limit, today included. If all are final, the newest | S-334.1.1, 1.3, 1.6 |
| 8. File users | Text only, as asked (Merge danger) | |
| 9. An older cache entry | Fixed. It was worse than reported: if the cache threw an error on that write, the page failed too. Now: the warning is logged, and the older entry is removed. If that fails, the value in app_settings is replaced, so nothing saved counts as current. An entry that isn't current is always compared with its file, and the newer one is used. This also covers a process that ends between the two writes | S-334.2.4 (three tests) |
| 10. An order on two days | Not changed, as asked. The test shows it (below) | S-334.7.6 |
| 11. The fill's queries | Fixed: 60 s per SELECT, and no new query after 240 s. So the reading of a step takes about 5 minutes at most, plus PHP's own work and the save (its locks: 10 s of waiting, then up to 30 s of writing). The locks last 15 minutes. Reaching a limit ends the run cleanly (exit 0, no warning) and keeps nothing. If the limit can't be set, nothing is read. Other reads aren't changed. The advice to run the fill by hand is back only because it now has these limits | S-334.4.4 |
| 12. Settings | Fixed with FILTER_VALIDATE_BOOL. An unknown value turns the fill off and leaves the files on. An **empty** value counts as "no" in PHP's filter, so `OWNER_PRIVATE_FILES=` turns the files off | S-334.4.5 |

### Item 1: where each number comes from

**One time per day.** A saved `orders` day has:
- its order counts by page and item (`o`);
- its main items (`p`: page, label, item, item key, orders, price, tie);
- the fingerprint of the aliases, and each name's group (`a`, `m`);
- the aliases of its main items' families (`f`).

They are read in **one REPEATABLE READ transaction** after the day's marks and ticket. It is asked for explicitly on MySQL and Postgres, in case the default was changed. A recompute that ends during the read can't get between the orders and the main items. The file is checked for exactly this shape, and each item name must have its group. The anchors, the dates, the prices, the streak and the `primary_orders` fallback all come from these rows.

**Days outside the range.**
- **Anchors** are never outside the loaded range: the anchor is the last day, or the 1D date when that is later. Both are in `orders`.
- **The streak** can go back up to 400 days. Inside the range it uses the saved days. Before it, it uses `before`: for each page, the item of its last row before the range, and the runs of days with that item and price. This is everything the walk can still need, because it ends at the first other item. All its marks are in one proof, so a change on any of those 400 days makes `before` changed. It then shows its old rows as "Updating..." and is read again in the background. In the test, 9 histories in up to 5 ranges each give the same first date as the old check.
- **A first day that was never used as a range start** has no `before` yet. The request reads it at once (one read of the small table, no heavy query). If days before the range changed since its saved days were read, this first date is newer than they are. It only decides "Days running" and the first date shown, never the totals, whose dates are all inside the range.

**Aliases** decide which names count as one item. So they also decide the order counts of a main item, the projection's keys, the costs and settings of that item, and its J&T numbers. See point 3 of the plan for the amendment. Its three possible states:

| Saved days | The answer |
|---|---|
| Present aliases group every name in them as saved | They are used with the present aliases. This equals a full calculation |
| They group a name differently, and all days have the same old aliases | The earlier complete answer, with the anchor day's old aliases, "Updating...". The affected days are read again, also when the recompute has not run yet or never comes (it covers only 90 days) |
| They group a name differently, and the days have different aliases (during such an update, or with a new day) | Days with the old groups count as missing: "Calculating...". Adding them up would give partial totals |

**Writers of `daily_page_primary_item`.** There is only one place that writes it: `DailyPrimaryItemService::recomputeWhere`. A search of the app confirms this. The callers are the macro import, the Likha import, the macro_output edit, `LiveOrder`, `SupplyRefreshPrimaryItems` (also nightly), `RecomputePrimaryItemsForAliases` and the Primary Items button (the old line 3522). The service now marks the days itself, after its commit. It marks only days whose rows really changed, or the nightly refresh would make 14 days "changed" every night. It compares them with locking reads, so it can't miss a change of another recompute that has just ended. `LiveOrder` had one more problem: **when its recompute failed, its orders' day wasn't marked at all.** It is now marked in every case.

**What is still read live, and why it can't mix times.** Everything here is either a setting or a text that a person or a program set, or a value with its own date and column. None is counted from the days of the range.

| Live data | Used for | Why it can't mix times |
|---|---|---|
| `fee_settings`, `cogs`, `cogs_ceo`, `page_item_settings` (RTS, promo) | Profit and their own columns | Settings by date. The spec wants them live: after a save, the page shows them with the saved days. They include costs that the sync sets and prices that a recompute fills in on old RTS rows without one (see below) |
| `page_item_settings_log`, `users`, `employee_profiles` | Who set a value, and when (hover) | Each name is for the shown setting and appears only if its value is the same |
| `supply_excluded_pages` | Whether a page is shown | It leaves out a whole page or none of it |
| `page_settings` (analyst RTS, its day rows) | The analyst's RTS, its accuracy, and the gap to the Set RTS | A value with its own time. The gap is between two live values. It isn't in any profit (that uses the saved projection) |
| `page_day_actions`, Claude and CEO notes | Texts for the last day | No numbers |
| `item_hold_snapshots` | HOLD, with its date | A finished daily count in its own column. No formula on the server uses it |
| `item_type_mappings` | The present aliases | Used only when they group the saved days' names as saved (above) |
| Today's date | "Days running" of a range that reaches today, and which days have which limit | The clock. The first date comes from the saved days |
| `page_sender_mappings`, `app_settings` (the trust value) | Only to check whether the saved days are current | No number comes from them |

- **The price on old RTS rows:** a recompute also fills `mode_cod_int` where it is empty (`backfillSettingsPrices`, unchanged). Rows saved now always have a price, so this happens at most once per old row. After that, a page can use that row's RTS for its price. This is a change of a setting, like a save, and it doesn't change any count, date or main item.
- **`RtsProjection::finish()`** also reads the Set RTS and who set it, but the answer doesn't use them.

**What can still have different times.** The spec allows this and shows the oldest time, but it is worth knowing:
- **Different days, and different parts of one day** (orders with main items, ads, J&T and projection) are saved and read on their own. A normal update ends with all of them new. If one fails, or a page is opened during an update, some can be newer than others. It then says "Updating..." with the oldest time, never "Updated". The polling page itself changes only once, at the end. To rule this out as well, the results of an update would have to be held back until all are ready. They would take up to twice the space during that time, and overlapping ranges could still differ. **I didn't add this. It's a possible next decision.**
- **Between the writers' steps:** the orders are written first, then the main items, then the marks. A day that is read between the first two has new orders and old main items. A full calculation at that moment gives the same, and the mark that follows makes the day be read again after the next open.

### Item 4: snapshots
- **The pages:** Save Snapshot is off, with the reason next to it, while the numbers are loading or calculating, when there are none, when the rows aren't of the selected dates and view, or unless the line says "Updated". A click checks this again.
- **The server** uses the same request, with one more field, `update: {state, since}`. The payload also keeps `update: {state, updated_at}`, so each snapshot says how new its numbers were. It answers 422 and saves nothing in these cases:
  - the state isn't `fresh`, or `update` is missing (a tab from before the release: "Reload this page first") or wrong;
  - some saved day of the range is missing, changed or too old **now**, or was read again after the page's answer.
- **It can prove** that the range's saved days are the current ones at the time of the save, and that none was read again after the page's answer. It uses the same light look as an open and asks for no reads.
- **It can't prove** that the rows sent are the ones the page received. The CEO's browser sends them, as before. It also can't see a change of live values (RTS, costs, fees, notes) since the page's last load, or a change that no writer marked and that is inside the limits.

### Item 10: known problem, from before this spec
A projection day knows only the other days that its waybills had **when it was read**. When an order later gets a second day, only the second day is marked. Both days then count the order, until the first day is read again: after 15 minutes for a recent day (at the next open), and for a final day, when it changes or on Refresh. Orders that had both days at the time of the reads are counted once, as they should be. `S-334.7.6` shows one order too many, and that it is right after 15 minutes. When this is fixed, the test must be changed.

How many orders this could affect: for a week at a time, replace D with its last day and D1 with the day after (read-only, uses the ts_date index, at most 15 s):
```sql
SELECT /*+ MAX_EXECUTION_TIME(15000) */ COUNT(*) AS waybills_on_two_days FROM (
  SELECT mo.waybill FROM macro_output mo
  WHERE mo.ts_date >= DATE_SUB('D', INTERVAL 6 DAY) AND mo.ts_date < 'D1' AND mo.waybill IS NOT NULL AND mo.waybill <> ''
  GROUP BY mo.waybill HAVING COUNT(DISTINCT mo.ts_date) > 1
) t;
```
This counts all orders with two days inside that week. It's the most that could be counted twice there, because those that had both days at the time of the reads are counted once. Pairs further apart than a week aren't in it. If it reaches its limit, don't repeat it at a busy time, and use fewer days.

## Evidence per done-when item

### 1. Every case has a passing test; which were red first

**Amendment 334-1, red on 70f2c9b6's app code** (4ba8b57d's tests): 197 tests in the two folders, 57 failing. They cover every item:

| Item | First failure on 70f2c9b6 |
|---|---|
| 1 | After the recompute and before any mark, the first answer already had the new page, main item, price, dates and first date (for an alias: after the alias save). Days with different aliases were added up. A recompute marked nothing, marks were set before the commit, and LiveOrder marked nothing after a failed recompute |
| 2 | 2026-09-30 wasn't read again |
| 3 | no status line, note or `saved=1` |
| 4 | the server saved all eight wrong declarations (200), and the pages had no reason |
| 5 | more than one run read days, and the page went on asking (`newer` didn't exist) |
| 6 | an old tab's Refresh got 200 with old numbers |
| 7 | 10:02, 10:03 and 10:04 instead of the oldest, 10:00 |
| 9 | the cache error stopped the read ("too big", "read only"), and the older entry was used (5054 instead of 10054) |
| 11, 12 | no limits; `off` turned the fill on |

- **Passed on 70f2c9b6, as expected:** the old streak check on 9 histories (a guard), the light new start, aliases that change none of the names, the known problem (item 10), a fresh snapshot and a non-CEO's one, and the new broken-file cases that aren't in the failing list (the first version's shape check already refused them).
- **Added after the code:**
  - While running the constant-changes test, I found that **days that changed only after the update began were also read**, so a site with constant changes could keep one update going. The update now carries its own days. Tests: a day that changes later, days that get too old during an update, two tabs (which then found that two updates with the same ticket overwrote each other), and wrong numbers.
  - `..._an_alias_change_is_an_update_before_its_recompute_...` passed at once. One rule break below had shown that it was missing.
- **Changes to amendment tests after their red commit** (no case changed): the counts of 4 part-days (first 3) and 151; the alias check also sees a later lookup; "5 minutes" instead of "20 minutes back" for the clock; a mark for orders only, where the test is about orders; the form of the limits' statements; /item's text after a failed load (rows of other dates are now removed instead of only named), with more cases; and the shorter reasons next to Save Snapshot (554381cc).

**Rules broken one at a time, amendment 334-1.** Each ran with only the tests that should catch it. **All 26 are caught:**

| Rule broken | Case |
|---|---|
| the answer always uses the present aliases; days with different aliases are added up; an alias change doesn't make its days changed (not caught at first, so I added the test above) | 7.2 |
| the days before the range have no marks; the streak ignores them | 7.3 |
| a recompute marks nothing; it marks all its days; marks don't wait for the commit | 7.4 |
| orders and main items aren't one read | 7.1 |
| the age limit ends by the present clock | 7.5 |
| an update reads every stale day; a finished update stays on the list; a question about a finished one asks again; days that soon get too old are left out; updates with the same ticket aren't joined | 1.8 |
| old tabs get saved numbers | 1.9 |
| the newest time is shown | 1.3, 1.6 |
| older entries stay after a failed write; nothing happens when they can't be removed; newer files aren't looked for | 2.4 |
| the old limit isn't put back; the step has no limit; the fill reads outside the limit | 4.4 |
| a snapshot is saved whatever its state; its saved days aren't checked; days read again aren't noticed | 5.6 |

**The first version, red on 548d702e's app code** (4cac3acf's tests): 85 tests, 84 failing (18 errors, 66 failures). Examples of the first failures:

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

**The first version's rules.** On 8dc83fe9, I broke one rule at a time, ran SavedDays, DayFiles and Fill, and undid it. All 19 were caught:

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

The full suite was not run. Targeted runs, one after another, with Herd PHP 8.4 on SQLite. The two folders with changes after 1ffab1b7 (OwnerPrivate and Item) ran on 8012437d, and the others on 1ffab1b7:

| Run | Tests | Assertions | Result |
|---|---|---|---|
| tests/Feature/OwnerPrivate | 474 | 6,428 | 1 failure, also on 548d702e |
| of which SameTimeTest (new in the amendment) | 26 | 320 | pass |
| SnapshotUpToDateTest (new in the amendment) | 11 | 80 | pass |
| SavedDaysTest | 24 | 418 | pass |
| SavedDaysOrderTest | 17 | 148 | pass |
| DayFilesTest | 39 | 1,880 | pass |
| OwnerPrivateFillTest | 14 | 452 | pass |
| InstantPageTest (node) | 19 | 286 | pass |
| InstantSpeedTest | 2 | 203 | pass |
| SummaryDaysTest and WarmOnlyWhenAskedTest, **as at 548d702e** | 8 and 11 | 83 and 169 | pass |
| SummaryDaysFixtureTest, SummaryLoadingTest, JntDateFirstTest, JntSenderIndexTest, files unchanged | 10, 7, 19, 2 | 10, 98, 117, 13 | pass |
| tests/Feature/Item (item and item photo) | 378 | 5,800 | 1 failure, also on 548d702e; 1 skipped |
| of which ItemStatusLineTest (new in the amendment, node) | 3 | 112 | pass |
| SuppliersGroupTest (the pinned renders) | 58 | 2,698 | pass |
| tests/Feature/RtsProjection | 57 | 357 | pass |
| tests/Feature/SummaryOverall | 18 | 840 | pass |
| tests/Feature/AdsDailyOutput | 21 | 576 | pass |
| tests/Feature/ItemTypes | 9 | 34 | pass |
| tests/Feature/OrderEncode (LiveOrder) | 1,456 | 5,076 | pass |
| 14 other files that name a changed class or read the schedule (Botcake 2, Chatblast 5, Jnt 1, MetaAds 2, NightRun 3, StaffActivity 1) | 195 | 2,086 | pass |

In all, 155 of these tests are for slice 334. The first full run, on 1ffab1b7, found a mistake: my reasons next to Save Snapshot put that name on other roles' pages (`MoicSupplierAccessTest`). 554381cc fixes it.

The two failures are `SharedPagesBasePinTest::test_S_42_4_...` with "/owner/private" and `ItemTableFitScriptTest::test_every_catalog_column_id_...`. Both also fail on 548d702e (I switched this worktree to it, with nothing uncommitted, during the first version). The first compares a hash of the whole page, so while it already fails, it can't show what this branch changed on /owner/private.

### 3. The spec 326 fixtures

- `JntDateFirstTest` S-332.2.4 (byte for byte against the ten files) and all spec 326 tests pass. No fixture file changed. `normal()` in `SummaryDaysTestCase` leaves out `update`.
- A stricter one-time check, outside the repository: the raw item-summary answers of the ten scenarios on 548d702e, compared with **1ffab1b7**. Only `cached_at`, `_cache` and `update` were cut out, so full precision, key order and row order were kept. They are **byte for byte identical, 10 of 10, in each of three ways**:
  - a first calculation;
  - saved before the change, then Refresh, the warm and a fresh open (with `saved=1`);
  - the same, with all rows from the files (the main items before the range too).

### 4. Speed, calls, files and states

**Speed** (S-334.6.1 with `OWNER_PRIVATE_334_SPEED=full`, on 1ffab1b7). The data: 60 pages, 491,040 macro_output rows, 368,280 from_jnts and 3,960 ads (spec 326 used 60 pages, 473,360, 365,696 and 3,960). A 30-day range on SQLite, with a cache in memory that packs and unpacks every value. The full first calculation took 8.94 s.

| Open, every day saved | Average | Maximum | Runs | Over 10 s | Over 30 s | Over 60 s | Heavy queries |
|---|---|---|---|---|---|---|---|
| fresh, from the cache | 0.270 s | 0.358 s | 20 | 0 | 0 | 0 | 0 |
| changed ("Updating..."), from the cache | 0.322 s | 0.348 s | 20 | 0 | 0 | 0 | 0 |
| cache emptied before each run, from the files | 0.622 s | 0.727 s | 20 | 0 | 0 | 0 | 0 |

In the first version, the averages were 0.276, 0.289 and 0.536 s. A changed open now also looks at the first line of each changed day's file. The time to a real Redis or database cache isn't included.

**The light read of `before`** (the first open with a new first day, or when it changed): 0.203 s on average, at most 0.224 s, 10 runs, none over 10, 30 or 60 s, with an empty cache. The scratch data was 68,100 main-item rows (150 pages, 454 days). Their prices changed almost every day, which is the worst case, so the saved part was 1.2 MB.

**Calls for the saved days in one 30-day open** (S-334.6.2, the same for 3 and 40 pages). The page's other reads are as before and not in this table.

| Open | Cache reads | Cache writes | Locks | File reads |
|---|---|---|---|---|
| fresh, from the cache | 2 (all the marks, failures and the counter in one, about 700 short keys; all 151 entries in the other) | 0 | 0 | 0 |
| changed or old (every day, the most there can be) | 2, and 1 for the list of ranges | 1 (the list) | 1 (the list) | 151, the first line only |
| from the files | 3 | 1 | 1 | 151 |

- A page's later question while it waits makes the same calls as a changed open. Once its update is over, it asks for nothing more.
- The first open with a new first day also reads and saves `before`.
- Each open also makes three light queries for the check: one app_settings key and the aliases (the old answer read them too), and the mapping fingerprint, as before. On the other hand, the streak's query for each page (60 in this data) is gone, as are two other main-item queries.
- The other locks, tickets and saves only happen when a day is read. Refresh also writes its marks, in one call for each of the five parts. A save of a snapshot makes the same reads as an open and asks for nothing.

**Where the files are:** `storage/app/private/owner-private-days/v2-<part>-<day>.json` (the `local` disk). For the seeded data, the 151 files of one 30-day range take 10.5 MB (10.3 MB before):
- orders, with main items and aliases: 701 KB (30 files; 574 KB before)
- ads: 36 KB (30)
- J&T: 2.7 MB (60)
- projection: 7.3 MB (30)
- before: 4 KB (1). This data has steady prices. For the worst case above, it is 1.2 MB for each first day

Estimate for 150 pages with similar items and prices (2.5 times): about 26 MB for that range, and about 0.8 MB for each extra day in all four other parts. Each first day that is used adds one `before` file. With the default range, that is one a day. Over 400 days, this gives at most about 300 MB if every day was opened in all parts. If prices changed every day for all pages, the `before` files could add up to about 500 MB more (1.2 MB × 400). With steady prices they add only a few MB. Check the real size after the release (below), and lower `file_days` if needed. Real item names and waybills that appear on several days can also change this.

**Files that are removed**, at most once a day, after a warm that had work or after a fill:
- **another VERSION:** it is never read again;
- **days more than `file_days` (400) ago:** their files are neither read nor written, so no range can use them. Those days stay in the cache, as before;
- **a name that isn't a day file:** nothing reads it;
- **temporary files older than an hour:** their writer died. A newer one may still be in use, so it stays.

**Every state:**

| State of the range | What /owner/private shows | What is read |
|---|---|---|
| Fresh: every part-day is saved, its proof is the current one and it isn't too old | The numbers, `Updated <oldest time of the days with a limit, or the newest if all are final>` | Nothing heavy, nothing asked for |
| Old: today or later over 120 s; a past day over 15 min, unless it had already left the last 60 days when it was read | The saved numbers at once, `Updating... numbers as of <oldest time of these days>` | The update's days, once each, by the warm (it starts within about a minute) |
| Changed: a writer's mark, touchAll, a mapping change (J&T), an alias that groups a saved name differently, Refresh, a lost mark, or a refused mark (every saved day) | The same | The same |
| A main item changed before the range | The same, if the first date could change | Only `before` (light), once, by the warm |
| The cache lost, the files there | The files' numbers, as above. A file whose marks are still current counts as fresh | Every day whose marks were lost, and any that are old |
| Changed (again) after the update began | One complete new answer: `Numbers as of <oldest time>. Newer changes: press Refresh.` The page stops asking | **Nothing more**, until the next open, Refresh or save |
| Never computed (a day without a cache entry or file), also today; or days with old and new alias groups | `Calculating… (N% ready)`, no rows, no status line | Those days for up to 5 s if no one else is reading the range, and then the warm. After that, its update goes on as the same one |
| `before` not saved yet (a new first day) | As above for the other days | One light read, on the request |
| The update failed (a read failed, a request failed, or no progress for 5 minutes) | The numbers stay, `Could not update. Numbers as of <time>.` with "Try again" | The warm tries the same update again each minute, up to 10 minutes after the last ask. "Try again" is a normal open |
| J&T or projection failed, and one of its days never had numbers | All its columns are empty, and the same failed text. If complete numbers are already on the screen and updating, they stay | The warm, as above |
| Orders, ads or `before` failed, and there is nothing saved | The first load: the error row with "Try again", as before. If the same range's numbers are on the screen, they stay with the failed text | The next open, as before |
| A range with no orders | "No data for selected date.", as before, and the status line | As above |
| A tab from before the release | As it was before this spec: a changed day, or an old today, is calculated first | As before this spec |

**/item** shows the same numbers and times, but doesn't ask by itself: `Updating... numbers as of <time>. Load again in a minute for the new ones.` Days that never had numbers are calculated on its one request, as before. If a load fails, rows of the same dates stay, with the failed text. Rows of other dates are removed: `Could not load the numbers.` Both have "Try again". **/item/photo** shows its note unless the state is fresh.

### 5. Order of results, and the marks when the cache is lost

The plan explains the design. In short:
- **The amendment:** a day's orders, main items and aliases are read in one transaction after its marks and ticket, and saved as one entry. After a failed cache write, the older entry is removed or is no longer trusted, and an entry that isn't current is always compared with its file.
- **An older result can't replace a newer one.** Each read takes a higher ticket than every read that started before it. Under the save lock, it is only saved if its ticket is higher than those of both the cache entry and the file. The file is also checked when the cache was lost. A result with replaced marks never replaces a current one, even if a pause gave it a higher ticket. The file is written before the cache, and deleted if it can't be written. Days that aren't in the cache after that stay in their newer file.
- **A lost cache can't make an old result current.** A proof needs the actual marks: a missing one proves nothing, and a new random one never equals the old one. If the cache refuses a mark, every saved day stops being current through a value in app_settings. The mapping fingerprint is read again before every read and isn't kept between them.
- **Limits** (each needs an unusual failure):
  - The save lock lasts 60 s and no write to the cache begins after 30 s. A process that pauses for about 30 s at exactly that point, or a lock store that loses its locks during a save, could let an older result win.
  - The ticket counter would have to be lost and the clock moved back past its old value, while a slower read is still going on. The saved tickets of the same days are still checked.
  - Entries that are current by their marks and age aren't compared with their file. If a process ends exactly between the file and the cache, after a read that was only due to age, the older entry can show until its own 15 minutes (today: 2) are over. It is current by the spec's rules until then.
  - If both the cache and app_settings refuse a change, the old mark may stay. The log then has an error with the marks' names. Recent days are read again after 15 minutes. Older ones stay until the next change or a Refresh.
  - If a file can't be replaced or deleted (file permissions), a lost cache can show that older file. It never counts as current without its marks. With several app servers, see Merge danger.
  - If an import dies before it sets its marks, its days are only found by their age, as before.

### 6. Stories and diff

qa/stories.md has `## Slice 334 – Owner private instant` (35 cases). `git diff 548d702e --stat`:

```
 app/Console/Commands/OwnerPrivateFill.php          |   92 ++
 app/Console/Commands/OwnerPrivateWarm.php          |    4 +-
 app/Http/Controllers/OwnerPrivateController.php    |  164 +--
 .../OwnerPrivateSnapshotsController.php            |   29 +
 app/Services/DailyPrimaryItemService.php           |   31 +-
 app/Services/ItemAliasResolver.php                 |   48 +-
 app/Services/OrderEncode/LiveOrder.php             |   10 +-
 app/Services/OwnerPrivate/DayFiles.php             |  248 +++++
 app/Services/OwnerPrivate/QueryLimit.php           |  109 ++
 app/Services/OwnerPrivate/QuietCheck.php           |   49 +
 app/Services/OwnerPrivate/SummaryDays.php          | 1080 +++++++++++++++++---
 app/Services/RtsProjection.php                     |   10 +-
 config/owner_private.php                           |   39 +-
 docs/specs/334-owner-private-instant.md            |   82 ++
 docs/specs/334-owner-private-instant.result.md     |  626 ++++++++++++
 docs/specs/334-preview.html                        |  131 +++
 phpunit.xml                                        |    3 +
 qa/stories.md                                      |   71 +-
 resources/views/item/index.blade.php               |   86 +-
 resources/views/item/photo.blade.php               |   13 +-
 resources/views/owner/private.blade.php            |  167 ++-
 routes/console.php                                 |   12 +
 tests/Feature/Item/ItemStatusLineTest.php          |  159 +++
 tests/Feature/Item/SuppliersGroupTest.php          |   18 +-
 tests/Feature/OwnerPrivate/DayFilesTest.php        |  332 ++++++
 tests/Feature/OwnerPrivate/InstantPageTest.php     |  418 ++++++++
 tests/Feature/OwnerPrivate/InstantSpeedTest.php    |  195 ++++
 .../Feature/OwnerPrivate/OwnerPrivateFillTest.php  |  428 ++++++++
 tests/Feature/OwnerPrivate/SameTimeTest.php        |  427 ++++++++
 tests/Feature/OwnerPrivate/SavedDaysOrderTest.php  |  402 ++++++++
 tests/Feature/OwnerPrivate/SavedDaysTest.php       |  552 ++++++++++
 tests/Feature/OwnerPrivate/SavedDaysTestCase.php   |  150 +++
 .../Feature/OwnerPrivate/SnapshotUpToDateTest.php  |  115 +++
 tests/Feature/OwnerPrivate/SummaryDaysTestCase.php |    4 +-
 tests/js/private-load.cjs                          |  104 +-
 35 files changed, 6120 insertions(+), 288 deletions(-)
```

No migration, table, package, route or permission. The only changes outside the app code, tests and docs are in phpunit.xml (files and fill are off in tests).

### 7. Preview

docs/specs/334-preview.html shows the six states of /owner/private (with Save Snapshot and its reason), the lines of /item and the notes of /item/photo, with made-up numbers. It has no script, link or address to load anything from. **I haven't checked it by eye:** the browser pane's tools can't look at local files.

### 8. Pushed

To origin/feat/334-owner-private-instant. The final commit is the one that adds this result; its hash is in the report.

### The final SQL

The four heavy queries (orders, ads, J&T and projection) are **unchanged**, including their values and how many days each one reads for the page, /item and the warm. The fill uses the same queries for at most 3 days (projection: 1 day). The orders query now runs in a transaction, and the fill's queries do too. These are the new or changed queries, with MySQL's quotes:

```sql
-- New. The start of the transactions for orders (with main items and aliases) and for "before"; in the fill, for every part. Read only.
SET TRANSACTION ISOLATION LEVEL REPEATABLE READ
-- Postgres: the same statement, as the first one inside the transaction.

-- New: the main items of a run of orders days (1 to 31 days), right after the orders query. Replaces two reads per open (the anchor day and the range).
select `ts_date`, `page_key`, `page_label`, `primary_item`, `primary_item_key`, `primary_orders`, `primary_mode_cod`, `is_tie`
from `daily_page_primary_item` where `ts_date` between ? and ?

-- New: "before", once per first day of a range and again when it changed. 400 days, one pass. Replaces one query per page on every open.
select `ts_date`, `page_key`, `primary_item`, `primary_item_key`, `primary_mode_cod`
from `daily_page_primary_item` where `ts_date` between ? and ? order by `ts_date` desc

-- New, in the recompute's own transaction, before its delete and after its inserts: the rows of its days, locked. A range uses "between", a list of days uses "in".
select `ts_date`, `page_key`, `page_label`, `primary_item`, `primary_item_key`, `primary_orders`, `primary_mode_cod`, `is_tie`
from `daily_page_primary_item` where `ts_date` between ? and ? order by `ts_date` asc, `page_key` asc for update
select (the same columns) from `daily_page_primary_item` where `ts_date` in (?, ...) order by `ts_date` asc, `page_key` asc for update

-- Same SQL as before in the answer. Now with every check of the marks (1 per load()), and for each run that is read: with its data if its names are grouped, and 2 for its marks.
select `item_name`, `item_type` from `item_type_mappings`

-- New, with every check of the marks: 1 per open, and more only when days are read. Unique key on `key`.
select `value` from `app_settings` where `key` = ? limit 1

-- Same SQL as before: 1 per check of the marks that includes J&T (before: once per request).
select `id`, `PAGE`, `SENDER_NAME` from `page_sender_mappings` order by `id` asc

-- Only when the cache refuses a mark, or an older entry can't be removed (AppSetting::set): the first, then one of the other two.
select * from `app_settings` where (`key` = ?) limit 1
insert into `app_settings` (`key`, `value`, `updated_at`, `created_at`) values (?, ?, ?, ?)
update `app_settings` set `value` = ?, `app_settings`.`updated_at` = ? where `id` = ?

-- Fill only, inside its transaction: the limit of each SELECT, and the old value back at the end (if that fails, the connection is closed).
SELECT @@SESSION.max_execution_time AS v
SET SESSION max_execution_time = 60000
SET SESSION max_execution_time = <the old value>
-- MariaDB: @@SESSION.max_statement_time, in seconds. Postgres: SET LOCAL statement_timeout = 60000 (it ends with the transaction).

-- Fill, before each step. Reads no table. (Postgres: SELECT COUNT(*) AS n FROM pg_stat_activity WHERE state = 'active'.)
SHOW GLOBAL STATUS LIKE 'Threads_running'

-- Fill, before each step, for chatbot-high and chatbot. Only with the database queue; with Redis it is one LLEN per queue.
select count(*) as aggregate from `jobs` where `queue` = ? and `reserved_at` is null and `available_at` <= ?
```

- **Indexes:** `dppi_date_idx (ts_date)` or `dppi_date_page_unique (ts_date, page_key)` for the three `daily_page_primary_item` reads. If MySQL scans the whole table for the 400 days, that is one pass of a small table. The locks of `for update` are on the same days the recompute deletes right after, so it locks the same rows slightly earlier.
- Before the `is_tie` column exists, the queries leave it out.
- This SQL comes from the builders' code and the framework, not from a MySQL log. With a database cache store, the cache calls are also queries on its table (one `key in (...)` query for each of the two reads, the first with about 700 keys).

## Story changes

- **New:** slice 334, S-334.1.1 to S-334.7.6.
- **S-326.1.2, S-326.1.4 and S-332.1.3:** the first version had changed their tests. The amendment brings back the present behaviour for requests without `saved=1`, so **SummaryDaysTest and WarmOnlyWhenAskedTest are again exactly as at 548d702e** and pass. Their rows have their old text, with a note.
- **Changed slice 334 rows:** 1.2, 1.3, 1.6, 2.2, 2.3, 3.1, 3.2, 5.1, 5.4 and 6.2 (times, "newer", 151 part-days, main items and aliases in the files, and the first lines of the files). **New:** 1.8, 1.9, 2.4, 4.4, 4.5, 5.5, 5.6 and 7.1 to 7.6.
- **`SummaryDaysTestCase::normal()`** also leaves out the new `update` field.
- **`SuppliersGroupTest`:** all eight pinned /item renders are updated, with the reason in its comment. With 548d702e's /item view in place, all eight old hashes still matched, so this view's diff is the only cause.
- **`tests/js/private-load.cjs`:** more steps and recorded values, and it can also run /item and /item/photo. Its earlier ones are unchanged.
- **Amendment 334-1 changed these tests of the first version:** `updated_at` is now the oldest time; after one new answer, the state is `newer` and the next read needs a new open; tickets are part of an id; the requests of the new pages have `saved=1`; a snapshot button and "newer" text. The test that the page goes on asking (every 15 s) is now the one that it stops.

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

### Plan for amendment 334-2 (written before its code)

All seven findings are right: each one has a test that failed on 03051eb1. One more problem came up: the small 202 "calculating" answer said `update.state: "fresh"`. No page reads it there, but it was wrong.

1. **N1, N4:** `load()` judges again after its reads, and reads the days that have become missing while there is time. When any day is still missing, the controller answers before it builds a row: 202 with `async=1`, else 503. Both kinds of request use the range lock and `inline_seconds`. The 503 is plain text, not JSON: an /item tab from before this branch takes any JSON as an answer and would show its items with zeros.
2. **N3:** without `saved=1`, `judge()` is told which days this call has read. They count as present, and stay old and due. Past days are read first, and today last. Today's reads aren't cut once they start, so an old tab always gets its numbers.
3. **N2:** a fresh answer has its own id.
4. **N5:** `SnapshotRecords` keeps the records. The page keeps the rows as they were sent, in text, and sends exactly those. A note that was saved on the page since then would be missing from them, so the page first loads the numbers again (a normal load). So the stored rows are always the hashed ones, and no note is left out. The server reads the rows from the raw request, because the request middleware changes spaces and empty texts.
5. **N6:** right before the commit, the changed days get an "open" mark, which proves nothing. The normal mark replaces it after the commit. If the process ends in between, the open mark ends after 5 minutes, and the next read makes a new one. It is never set for a day whose rows stay the same. When the commit's result is unknown, the whole range is marked.
6. **N7:** after a limit the part is read one day at a time, and a day that reaches it alone is skipped.
7. **Pages:** /owner/private and /item use one shared script for loading, asking, the status line and snapshots. /item has to follow its update too. Otherwise its Refresh marks everything again each time, and never leads to numbers that can be saved.

### Amendment 334-2 (word for word)

Amendment 334-2. The independent re-review of 03051eb12db02f9eb339ef588ffef8760eed7eab found one blocker, so it won't be released. Save this message word for word as an amendment beside the 334 spec, as you did for 334-1, then build it in C:\mira\mira\projects\likha-wt334. All earlier rules still apply: no servers, no .env, push only your own branch, never main, and no attribution lines. If a permission check denies a command, stop that part and report its exact text; never get the same result another way. (SD = SummaryDays.php, OPC = OwnerPrivateController.php; line numbers are at 03051eb1.) Check each finding in the code yourself, and tell me if one is wrong. Write the failing tests first.

| # | Finding | Decision |
|---|---|---|
| N1 blocker | After an alias change, a load without `async` (/item, /item/photo) picks the days to read before it reads them. It then drops saved days that use the older alias version, and builds totals without them (SD:247, 269-282, 458; OPC:1829-1832, 1852, 1858). The streak also counts across the missing days, and the page can say "Updated". | **Never build or send rows while any needed day is missing, for any caller.** /item and /item/photo send `async=1` and handle 202: the page shows "Calculating..." and asks again by itself, with the same limits as /owner/private; a photo is never made from missing days. Any other request without `async` gets 503 with a short message and no rows. Never change old results into zeros. |
| N2 | After a completed update, `status()` returns the old update id (SD:322). The page keeps it and sends it with the snapshot, so the server refuses valid numbers, and Refresh repeats the problem. | When the result is fresh, return the id or ticket of the rows shown. `updating` and `newer` keep the old id. Test changed open → update → final answer → snapshot saved, and the same after "Calculating..." and Refresh. |
| N3 | Without `saved=1`, a day that this request has just read is dropped if its mark changes during the read, or if its save fails (SD:269-270, 477-479; OPC:1831, 1858). Its ad spend can become 0, or a needed day can be missing. | Without `saved=1`, a day this request read counts as present, as at 548d702e. Never label it newer than its read, and leave it due for the next update. N1's rule still covers days that weren't read. An old tab must not stay on "Calculating..." because today keeps changing. |
| N4 | /item can make a person wait for a heavy read with no time budget. | N1's 202 also solves this: web requests use the same time budget and range lock as /owner/private, and the background update does the rest. Show that two /item requests for the same range don't both start the heavy read. Say how long the first open after a release could take and what the page shows meanwhile. No step may tell staff to open another page first. |
| N5 | The new snapshot rule can be almost impossible to use for ranges with today. Numbers that were saved or changed long ago must not look current, but saving has to work normally after an update. | Allow saving a **complete, fresh answer** for 10 minutes after the server sent it, even if newer orders arrive in the meantime. Save its oldest time with the snapshot and show it there, as now. The browser's word is not proof. With a fresh answer, the server issues a random id and keeps a short record (cache, 10 minutes, at most 5 per user): the user, exact range and filters, each day's ticket and oldest time, and a hash of the rows sent. On save, the user, range, filters and rows must match. The rows the snapshot stores must be the ones hashed. If browser-side edits make that impossible, stop and explain before building something weaker. Old, updating, newer, failed or incomplete answers get no id. A missing or expired record refuses the save with a clear message, and Refresh must lead to one that can be saved. The button shows when saving expires. Changes after the answer (fees, costs, notes) keep today's rules; list them. |
| N6 | A main-item change can be committed without its mark if the commit's result is unknown or the process dies. | If the commit's result is unknown, mark the whole affected range and then rethrow. For a killed process, choose the smallest durable solution that doesn't make every saved day old after each normal recompute. If there isn't one, don't build it; write down what can happen and which existing limit corrects it. |
| N7 | A fill step that times out can block every later step. | After a timeout, try one day. If that also times out, skip it for the rest of this run and the next 24 hours, count and log it without row data, and continue with the other days. Keep all total limits. The fill stays off. |

**Also:**
- Correct the result where the reviewer found it too strong: finding 9's crash claim, the snapshot limits, and /item's first open. Explain how parts of a day can differ in time during or after a failed update. The page must never say "Updated" then, and no snapshot can be saved. I accept that limit for the release only with that label. Add a clear sentence beside the status line, saying that profit can be too high or low until the update is complete.
- Both pages must stop saying "Updated" when the server's own freshness limit passes, without starting reads by themselves. Use a small page timer, with no request.
- Never call the summary read inside an open transaction: its snapshot could be older than its marks. Refuse or delay it safely if one is open, and test this. Explain how RefreshDatabase tests work with this rule.
- The result has one list of read-only checks before release (version, plans by plain EXPLAIN, MySQL isolation, lock and cache stores, alias names that become the same with different types, finding 10's count, file users and umask). Each has a 15 s limit and prints counts only. No EXPLAIN ANALYZE, no real `FOR UPDATE`, and no heavy query as a check.

**The required new test** uses /item's real request **without** `async`, and the new one **with** it: save a range with a fixed start, change an alias used on several saved days, add a new last day, and open the longer range. It gives a full calculation or no rows, never part of the totals. Repeat without `saved=1` while an ads day, a middle orders day and the anchor day change **during** the read. Compare every returned total with a full calculation on the same data. Run the 10-of-10 byte-for-byte comparison again. If the throwaway local MySQL from before is allowed under your existing rules, test the isolation, two connections and the new waits there, and measure fresh, changed, file, first /item and after-alias opens. Give the average, maximum, and how many took over 10, 30 and 60 s, **never a median**. If it's blocked, say so.

Run the same related tests as before and compare failures with 548d702e. Don't run the full suite; I'll run it on the new combined versions. Heavy tests from other work are running, so run one test job at a time. No new setting, package or migration; stop if one is needed.

**Report:** the pushed commit; each item as fixed, left out or wrong, with its test; every caller of these answers that you found, and what each now does with 202 and 503; old-tab behaviour; both pages' messages; measurements; anything unverified; and blocks or mistakes. The same reviewer will check it again.

### My rulings

- Ruling: a saved day's time is when its read starts, not when it ends. Its numbers are from that moment at the latest. Cost: a slow read uses up some of its 120 s or 15 minutes.
- Ruling: VERSION is v2, because an entry now has a ticket, a different proof, its main items and its aliases. Old code that is still running can't then overwrite a newer result. **It stays v2 with the amendment's new shape, because v2 was never released.** Cost: the first open after the release calculates its range once. The fill, run by hand, avoids this for the default range. Its queries now have time limits.
- Ruling: today without saved numbers is calculated under the range lock and within the 5 s limit, before the other missing days. This keeps reads of a range one at a time. Cost: when someone else is reading the range, the page shows "Calculating..." instead of reading today itself.
- Ruling, **a change from today's behaviour:** when a J&T or projection read fails and one of its days never had numbers, all columns of that part are empty, and that part isn't tried again on that request. The spec says that the failure leaves those columns empty today. In fact, 548d702e only left out the failed days, so it showed a sum with days missing (218 in the test). The spec never allows this. Cost: columns that used to show a partial number are now empty until the next run.
- Ruling: while updating, asking with `since` gives a small 202 without rows, with no new route. Cost: each time, the server still reads the marks and the saved days. That is why it asks every 5 s, not every 3, and stops after one answer.
- Ruling: after 5 minutes without progress, the page says that the update failed. The time in a hidden tab or with an open window doesn't count. Cost: if the warm works longer than that on other ranges, "Try again" is needed once.
- Ruling: one failed request while updating counts as failed, and "Try again" starts again. The spec doesn't ask for automatic retries.
- Ruling: new rows don't replace the old ones while a window or a row edit is open, because the note windows keep their row. The page asks again after it is closed. An ad preview also counts. Cost: the update waits while one of them is open.
- Ruling: if complete numbers are on the screen and a day's saved numbers are lost during the update, the old ones stay until the new ones are complete. A new load of that range shows "Calculating...", as the spec says.
- Ruling: an edit window closed by a click outside it now acts like its Close button (before, it never reloaded). An unclear answer to a save (no answer, 5xx or unreadable) counts as a save, so it costs one light request at most. A 4xx answer, or a 200 that says it wasn't saved, doesn't.
- Ruling: /item's edit window follows the same rule. Without this, each close would mark 151 saved part-days as changed for both pages. /item's Refresh returns the saved numbers at once, as decided for every request, and its status line says so. It asks for the update but doesn't load it by itself. Cost: one more load on /item after Refresh.
- Ruling: the files are on the `local` disk, as the spec says. That disk has `serve` on, so Laravel has its own `/storage/{path}` route for the whole disk. It was there before, and it only answers an address signed with the app's key. Nothing signs one for these files. A test checks for a 403 or 404 without a signature, and that no other file in `app`, `routes` or `resources` names the folder. I didn't turn `serve` off, as that would affect other files. Cost if wrong: someone with the app's key could read them, but that key already opens more than this.
- Ruling: `file_days` is 400. The date fields accept any day, so without a limit, every day could still be used. 400 days is over a year, and the disk use stays limited. Cost: after a lost cache, older days must be calculated again.
- Ruling: a file has a checksum and its row shapes are checked, so a changed or cut file can't show wrong numbers. Cost: part of the 0.5 s of an open from the files.
- Ruling: a refused mark, or an older entry that can't be removed, makes every saved day be read again, not just its own days. It's simple, works with several servers and needs no new table. It should be very rare. Cost: one full read of each range that is opened afterwards.
- Ruling: the fill counts as busy with more than 6 running queries (its own look is one) or more than 5 chatbot jobs that are due and not started (both queues together). Both looks are light and change nothing. MySQL's count is for the whole server, so it includes other apps and slow queries. Jobs waiting for a later time don't count. **I haven't measured these limits on production.** Check them before turning the fill on (below).
- Ruling: the fill holds the warm's lock and the range's lock only during a step. Other heavy reads sign in to a short list, because /item takes no lock and other ranges have their own. Only the fill keeps away because of that list. Pages and the warm don't, as before. Cost: a read that takes over 15 minutes is no longer on the list. A page of another range can also start its own read during a step.
- Ruling: the warm and the requests check their time only between runs of days, as before, so a query that has started goes on to its end. Only the fill's queries have a limit (the amendment asks not to change the others).
- Ruling (amendment): ads, J&T and the projection stay parts of their own. The amendment asks for the main items to be saved with the orders, and the spec's "as of" counts day parts with different times. Reading all parts of a day together would read all its orders and parcels again after every ads sync. Cost: the first point of "What can still have different times".
- Ruling (amendment): days with old and new alias groups are never combined, and the range shows "Calculating..." until all its days have the new groups. It happens only when an alias change moves a name of the saved days and some days already have the new groups, such as a new day in the morning or a page opened during that update. Any total would be partial. A page that is already open keeps its numbers until the new ones are complete. Cost: such an open isn't instant.
- Ruling (amendment): a change of aliases that moves none of the saved names isn't a change. The answer uses the present aliases at once, as a full calculation does (for example, for a cost saved under another name of the item). Without this, almost every Item Type save would read whole ranges again.
- Ruling (amendment): `before` depends on the marks of all 400 days' orders, so a new order on one of those days also makes it changed, even if the main item stays the same. This can't miss a change, and it's a light read. Cost: a range can show "Updating..." because of a day before its start.
- Ruling (amendment): missing marks are now made in one cache write instead of one by one, because `before` can need over 400. This could replace a mark that a writer has just set. That is safe: the new mark is random too, only reads that start later get it, and the writer's data was saved before its mark. Cost: at most one more read.
- Ruling (amendment): an update also includes days that will be too old within the next 5 minutes (the time the page waits for progress). Otherwise, it could end with "Newer changes" only because some days got old meanwhile. Today is always in this group when its range has an update. Cost: a few more days are read in that one update.
- Ruling (amendment): the last message covers both changed days and days that only got too old (for example, in a tab that was hidden for a long time). Neither may be called up to date, and Refresh is right for both.
- Ruling (amendment): after a failure, the warm goes on trying the same update until 10 minutes after the last ask, as before. The page stops asking, and a day that was read isn't read again. This is still the work of that one open.
- Ruling (amendment): without `saved=1`, the old rules apply to every caller, not only to Refresh. An old tab's normal load after a change would also show old numbers without saying so. The one difference: an old today is now read under the range lock and within the 5 s, or after "Calculating...". Cost: other callers of this address, if there are any, get the slower answers they got before.
- Ruling (amendment): the server checks a snapshot against the saved days at the time of the save, not only against what the page says. "Up to date" means the same as everywhere in this spec. So a snapshot must be saved **within about 15 minutes after its numbers were read, or 2 minutes if the range includes today**. After that, the server refuses it and asks for Refresh, even though the line still shows "Updated" from the page's last load. To check only what the page says, remove the part of `notUpToDate()` that looks at the saved days. Old numbers in a tab that was left open could then be saved for good.
- Ruling (amendment): an old tab's snapshot (without `update`) is refused, because the server can't tell how old its rows are. Reloading the page fixes it.
- Ruling (amendment): the fill's limit is one of the session, set inside the read's transaction. Adding a hint to each query would change the four shared queries. Laravel never repeats a query of a transaction after a lost connection, so none can run on a new session without the limit. If the old value can't be put back, the connection is closed.
- Ruling (amendment): a recompute's comparison reads with `for update`. A plain read in MySQL can be older than another recompute that has just ended, so a change back to the old rows could be missed. Cost: it locks the same rows as its delete, slightly earlier.

## Merge danger

### The first open after the release
- **Take the whole branch.** The first version alone (up to 70f2c9b6) has the wrong-number problem.
- Nothing is saved under v2 yet. The first open of each range shows "Calculating… (N% ready)" until every day is read. With specs 326 and 332, this works in the same way and takes about as long as their first calculation. /item and /item/photo read all of a range on one request, so on the larger site, **open /owner/private with the same range first** (a 504 there leaves the finished runs saved).
- To avoid this for the default range, run `php artisan owner-private:fill` by hand at a quiet time **after the release, when the old processes have ended, and before the owner opens the page**, and again if it stopped early. It needs this version: each SELECT has a limit of 60 s, and a step starts no query after 240 s. First do check 3 below. If it says `a read reached its time limit`, one step of at most 3 days was too slow at that time, so don't repeat it at a busy time. Its line shows how many part-days are left. It works with the nightly run off.
- After that, the numbers show at once. The marks that are already in the cache stay valid. The first read of `before` also makes the missing marks of up to 400 days, in one cache write.
- There is no migration and no queued job changes. Rebuild the config cache with the deploy. If that doesn't happen, the code's own defaults are the same, and the fill stays off.
- **Cache:** up to about the size of the present saved days is added. The old v1 entries stay and are no longer used. Redis drops them when it needs the space. With a database cache, they stay in its table until it is cleaned. Nothing else needs to be cleared, and don't clear the whole cache for this.

### Old and new code at the same time
- They use different entries (v1 and v2), so neither can overwrite or show the other's. They use the same marks, so workers that still run the old code mark days for the new code too. Restart them as in a normal deploy. Until then, if the cache refuses one of their marks, they don't record it in app_settings.
- A warm that began with the old code finishes with v1, and the new one starts a minute later. The warm lock, range locks and list of ranges work with both. If both run at once, the old code reads today without the range lock, and its reads aren't on the new list. Don't run the fill until the old processes have ended.
- **Tabs that were opened before the release:** they can't show how old numbers are, so they never get changed ones. Their loads and Refresh wait for a full read, as before (/item: in one request, so it can still get a 504). **Reload every open /owner/private, /item and /item/photo tab once after the release.** Until then, their edit windows still send refresh=1 when closed, which marks all 151 part-days as changed and makes each one be read again. Their Save Snapshot answers "Reload this page first".
- **Main items:** workers that still run the old code don't mark the days whose main items changed. Their imports and edits still mark the days of their orders, so those days are read again. But **an alias recompute, a Primary Items click or the nightly refresh in an old process wouldn't mark its days.** The age limits cover recent days. Restart the workers (also the `default` queue) and the web processes with the release, and don't release at 03:50, when the nightly refresh runs. If one did run in old code, press Refresh on the ranges you need.

### Revert
- Revert all code and test commits in reverse order (8012437d to 4cac3acf), or set app, config, routes, resources and phpunit.xml back to 548d702e. The reverse patch of these applies cleanly to 8012437d (`git apply -R --check`; no revert was run). Then rebuild the config cache. Reverting only some of them isn't supported: the pages need the new answers, the snapshots need the new pages, and the first version alone has wrong numbers.
- The old code uses its v1 entries again if they are still there. Days that now have a mark for the first time are read again, so the first open can show "Calculating...".
- **If the nightly fill was on, turn it off first** (below) and check that no fill is running, so none runs or starts during the revert.
- **Before any second release, the v2 files alone aren't enough.** The old code never reads v2 files or v2 cache entries. But while it runs, it doesn't mark days whose main items changed and doesn't record refused marks, so a v2 entry **in the cache** could look current later. Do **one** of these before a second release:
  1. **Raise VERSION (to v3) in the new release.** This is the safest way: nothing saved as v2 is ever used, and the first clean-up deletes the v2 files. VERSION is also in the entry keys that some tests use.
  2. Or remove **both**, after the old code has ended and before the new code starts: the folder `storage/app/private/owner-private-days` on every server, and all v2 cache entries (keys that contain `owner_private:day:v2:`, after the cache prefix). Delete only these. Don't clear the whole cache, because other parts of the app use it too. Deleting only one of the two isn't enough, because each is used when the other is missing.
- Either way, the cost is one calculation of each range. Without a second release, the leftovers do nothing and can stay: the files, the v2 cache entries, and the `owner_private_days_epoch` row, if there is one. After a revert, you can delete the folder at any time.
- Snapshots that were saved meanwhile have one more field, `update`, in their data. The old page ignores it.

### Disk use and file permissions
- See done-when 4: about 26 MB for the default range with 150 pages, and at most about 300 MB (an estimate, not measured). A full disk doesn't break the page. The newer numbers stay in the cache, with one warning per request or run. The older file is deleted.
- **Who writes:** the web user (PHP-FPM) when a request calculates days, and the user of the scheduler (the warm and the fill). A command started by hand runs as its own user. Queue workers only set marks in the cache, not files. The recommended setup is **one user for all of them**, and a folder that this user owns.
- **If they differ:** a new folder gets mode 0775 and new files 0666, both reduced by the umask of the user who creates them. With the usual umask 0022 (folder 0755, files 0644), others can read the files but can't replace or delete them. With 0077 (0700 and 0600), they can't read them either. Then:
  - the page works from the cache as usual, with one warning per request or run (`owner_private day file ...`);
  - **the files of the other user stay old.** The cache has the newer numbers. If the cache is lost, the older file shows as "Updating..." with its own time, until the day is read again. It never counts as up to date without its marks;
  - files that can't be read count as missing, so after a lost cache, those days show "Calculating...";
  - old files can't be cleaned up either.
- **Check this before the release** (check 2 below). If they differ, let the server's owner decide: run the scheduler as the web user, or create the folder before the release with a shared group and the setgid bit, and a umask of 0002 for both. Nothing in the code changes this.
- Numbers from a file are never loaded back into the cache. The file is used until the day is read again.

### More than one app server
- The marks, tickets and locks need one cache store that all servers share, as the present marks and locks do. A server with its own cache can't hear another one's marks (also true before).
- Each server has files only for the days that it saved. If the shared cache is lost, two servers can show numbers from different times until the update is done. Each shows its own time, and neither counts as current without its marks.
- A save looks at the shared entry and at its own server's file. If the cache is lost **between** a newer save on server A and an older, slow one on server B, B can put its older result in the empty cache. It isn't current, because its marks were lost, so it shows as "Updating..." and is read again. With one app server, the file prevents this, and it is tested. Guaranteeing this for several servers needs a shared place that outlives the cache.
- The fill and the warm run on one server (`onOneServer`), so the other servers' files can be older or missing.

### Read-only checks
**Before the release, and before turning the fill on:**
1. Nothing saved must be left from a test of the first version: `ls storage/app/private/owner-private-days` says that there is no such folder. `grep -n "CACHE_STORE\|'serve'" config/cache.php config/filesystems.php` shows the code's values. `php artisan tinker --execute="echo config('cache.default').' '.config('filesystems.disks.local.root');"` shows the real store and folder.
2. **Users, umask and folder:** no command here changes anything. Run them from the site's folder.
   - Web and workers: `ps -eo user:20,cmd | grep -E "php-fpm: pool|horizon|queue:work|botcake:|chatbot:ai-pool" | grep -v grep | sort | uniq -c`
   - The scheduler: `sudo crontab -l -u www-data | grep schedule:run; sudo crontab -l | grep schedule:run; crontab -l | grep schedule:run; grep -rn "schedule:run\|schedule:work" /etc/cron* /etc/supervisor /etc/systemd/system 2>/dev/null` (the list it is in tells its user)
   - Their umask: `grep Umask /proc/<pid>/status` for one PHP-FPM worker and one worker process. For the scheduler: the umask in its crontab line or service, or the system's default (`grep -n "^UMASK" /etc/login.defs`)
   - The folder it will be made in: `stat -c '%U:%G %a %n' storage/app storage/app/private` and `df -h storage/app/private`. The web and scheduler users must both be able to write there
   - **Expected:** the same user for the web and the scheduler, who owns `storage/app/private` or can write to it. If not, read "If they differ" above and ask before the release
3. `SHOW GLOBAL STATUS LIKE 'Threads_running';` 10 times, some seconds apart, at a normal time and at about 03:15 Manila. `fill_max_queries` (6) should be above a quiet night's numbers and below a busy time's.
4. Plain `EXPLAIN` (no `ANALYZE`) of the two main-item reads with real dates, for 1, 7 and 31 days and for the 400 days of `before`. Expected: a `range` on `dppi_date_idx` or `dppi_date_page_unique`, or for the 400 days one full scan of this small table. `SELECT COUNT(*) FROM daily_page_primary_item;` shows how small.
5. `SELECT @@SESSION.transaction_isolation, @@SESSION.max_execution_time, VERSION();` shows the present settings. The expected version is MySQL 8.x. If it is MariaDB, the fill uses its own limit.
6. The count for the known problem (item 10, above).
7. `EXPLAIN SELECT value FROM app_settings WHERE \`key\` = 'owner_private_days_epoch' LIMIT 1;` expected: the unique key on `key`, `const`, or "no matching row in const table".

**After the release:**
1. `php artisan schedule:list | grep owner-private` shows only `owner-private:warm`.
2. Open /owner/private, wait until it is ready, then reload it. In the browser's Network tab, `item-summary` answers 200 in under 2 s, with `_cache: "hit"` and an `update` field, and the address has `saved=1`. If it says "Updating...", there are small 202 answers every 5 s, then one full answer, **and then no more requests**, also if the line says "Newer changes: press Refresh."
3. `ls storage/app/private/owner-private-days | wc -l` (about 151 for the default range), `du -sh storage/app/private/owner-private-days`, `ls -l storage/app/private/owner-private-days | awk '{print $3}' | sort | uniq -c` (one user), and `find storage/app/private/owner-private-days -name '*.tmp-*' -mmin +60` (nothing).
4. `grep -h "owner_private\|owner-private" storage/logs/laravel-*.log | grep -v "nothing to do" | tail -20` has no new warnings about files, marks or saves.
5. `SELECT \`key\`, updated_at FROM app_settings WHERE \`key\` = 'owner_private_days_epoch';` gives no row. A row means that the cache refused a mark at that time.
6. `curl -s -o /dev/null -w '%{http_code}\n' https://<site>/storage/owner-private-days/v2-ads-<yesterday>.json` (use a day that has a file) gives 403 or 404, never 200.
7. After the page's update has ended, **also while the page stays open**, the warm's lines say "nothing to do" and the process list shows no from_jnts read from it. (After a failed update, this can take up to 10 minutes.)
8. /item: the line under the header says how new the numbers are. /item/photo has a note unless they are fresh. Save Snapshot (CEO) is off with a reason, unless the line says "Updated".
9. The morning after: the nightly refresh at 03:50 shouldn't make 14 days "changed" if nothing really changed. The first open then reads old days, as usual. The warm's line shows how many.

### Turning the nightly fill on and off (out of scope here; not turned on)
- **On:** do checks 2, 3 and 5 above and run `php artisan owner-private:fill` once by hand at a quiet time, as the scheduler's user (this version only: it has the time limits). Then set `OWNER_PRIVATE_FILL=true` in the site's env file (1, on and yes also work; any other value leaves it off) and run `php artisan config:cache`. `php artisan schedule:list | grep owner-private:fill` should show `15 3 * * *` with Asia/Manila. The next day, `grep "owner-private:fill" storage/logs/laravel-*.log | tail` has one line for the night, with how many were read, how many are left, and why it stopped. If it often says that the database is busy at that time, compare with check 3 before changing the limit.
- **Off:** set it to `false` or remove it, then run `php artisan config:cache`. A run that has already started ends by itself, at the latest after 20 minutes and its last step (about 6 minutes at most), or when a page asks for a range.

### Files the Incepxion cherry-pick touches
- **New:** app/Services/OwnerPrivate/{DayFiles, QuietCheck, QueryLimit}.php, app/Console/Commands/OwnerPrivateFill.php, tests/Feature/OwnerPrivate/{SavedDaysTestCase, SavedDaysTest, SavedDaysOrderTest, SameTimeTest, DayFilesTest, OwnerPrivateFillTest, InstantPageTest, InstantSpeedTest, SnapshotUpToDateTest}.php, tests/Feature/Item/ItemStatusLineTest.php, docs/specs/334-*
- **Changed:** app/Services/OwnerPrivate/SummaryDays.php, app/Services/{DailyPrimaryItemService, ItemAliasResolver, RtsProjection}.php, app/Services/OrderEncode/LiveOrder.php, app/Http/Controllers/{OwnerPrivateController, OwnerPrivateSnapshotsController}.php, app/Console/Commands/OwnerPrivateWarm.php (a comment), config/owner_private.php, routes/console.php, resources/views/owner/private.blade.php, resources/views/item/{index, photo}.blade.php, phpunit.xml, tests/Feature/OwnerPrivate/SummaryDaysTestCase.php, tests/js/private-load.cjs, tests/Feature/Item/SuppliersGroupTest.php, qa/stories.md
- SummaryDaysTest and WarmOnlyWhenAskedTest change in the middle of the branch (a9d1bcaa) and go back in 4ba8b57d, so the end result is no change.
- Specs 326 and 332 must be there first. Nothing in this change is for one site only.
- **Likely conflicts:** qa/stories.md (the end of the file), phpunit.xml, and the eight hashes in SuppliersGroupTest if that site's /item page is different. In that case, check first that the old hashes match with the old view, then update them there. Don't copy Likha's hashes. **phpunit.xml must get both lines**, or tests could read each other's day files.

## Not verified

- **The amendment on MySQL:** the isolation level and one common view of the data in a transaction (the tests only check that both reads are in the same transaction), the locking reads of two recomputes at the same time, setting and putting back the query limit, a lost connection, and a query that MySQL really stops (the tests use its error texts and codes).
- **MySQL, Postgres and Redis:** tests run on SQLite with a cache in memory. I haven't run MySQL plans or times, real Redis or database-cache calls, evictions, locks or counters, or the two busy looks on a real server.
- **Processes:** two real processes or two app servers at once. The order tests run one read inside the other in one process.
- **Files:** Linux permissions with two users, a full disk and a server crash while a file is being written. The tests use a folder that can't be created, a short write, and broken files. Nothing forces a finished file from memory to the disk before the rename. After a power loss, an incomplete file fails its checksum and is ignored.
- **The pages:** a real browser (layout, scrolling, hidden tabs, back and forward) and a real screen reader. The code of /owner/private, /item and /item/photo ran in node, and the preview wasn't checked by eye. This includes where the reason next to Save Snapshot goes in the header on narrow screens.
- **The full suite:** it wasn't run. The sizes with 150 pages are estimates. How often an alias change really leads to "Calculating..." on the larger site isn't known.
