# Result: spec 334 /owner/private shows its last saved numbers at once, then updates them

**Status:** done, with amendments 334-1 to 334-4 (nothing merged or deployed; checked on a local MySQL 8.0.42, but not on MySQL 8.4, Redis or in a real browser)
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

### Plan for amendment 334-2 (written before its code)

All seven findings are right: each one has a test that failed on 03051eb1. One more problem came up: the small 202 "calculating" answer said `update.state: "fresh"`. No page reads it there, but it was wrong.

1. **N1, N4:** `load()` judges again after its reads, and reads the days that have become missing while there is time. When any day is still missing, the controller answers before it builds a row: 202 with `async=1`, else 503. Both kinds of request use the range lock and `inline_seconds`. The 503 is plain text, not JSON: an /item tab from before this branch takes any JSON as an answer and would show its items with zeros.
2. **N3:** without `saved=1`, `judge()` is told which days this call has read. They count as present, and stay old and due. Past days are read first, and today last. Today's reads aren't cut once they start, so an old tab always gets its numbers.
3. **N2:** a fresh answer has its own id.
4. **N5:** `SnapshotRecords` keeps the records. The page keeps the rows as they were sent, in text, and sends exactly those. A note that was saved on the page since then would be missing from them, so the page first loads the numbers again (a normal load). So the stored rows are always the hashed ones, and no note is left out. The server reads the rows from the raw request, because the request middleware changes spaces and empty texts.
5. **N6:** right before the commit, the changed days get an "open" mark, which proves nothing. The normal mark replaces it after the commit. If the process ends in between, the open mark ends after 5 minutes, and the next read makes a new one. It is never set for a day whose rows stay the same. When the commit's result is unknown, the whole range is marked.
6. **N7:** after a limit the part is read one day at a time, and a day that reaches it alone is skipped.
7. **Pages:** /owner/private and /item use one shared script for loading, asking, the status line and snapshots. /item has to follow its update too. Otherwise its Refresh marks everything again each time, and never leads to numbers that can be saved.

### Plan for amendment 334-3 (written before its code)

All findings are right, and each code fix has a test that fails on fb215763. H is the exception: its Node tests pass on fb215763, with `serialize_precision` -1 and 17, so no rule has to come back. The new tests for alias changes and for /item's 29-to-62-day default range pass there too, and stay as guards.

1. **A2:** the page sends its update id, so it can't be proof: an old or made-up id could combine two updates. The server keeps its own list. When a range goes on the background's list, its entry gets a random key and the highest ticket of that moment (its start). Each run adds the tickets of its own reads. When a run's own last read finishes the update, the server writes down, once per key, the start and the reads, for 15 minutes. A `newer` answer can be saved only if **each part-day was read by one of these reads, or was read before the start and is still current**, and the other conditions of A2 are true.
2. **A5:** each J&T day keeps the fingerprint of the mappings its query saw. They are looked at before and after the query. If they differ, the day gets a fingerprint of its own and no proof.
3. **A7:** `update.empty` lists the empty parts, and the times are only those of the parts that are shown.
4. **Pages (A1, A3, A7, A8):** one `hasNumbers()` for the complete answer of the selected range. A load of another range clears everything of the old one, also HOLD, stock and skipped pages. A clock counts visible time in 1 s steps, also during requests. After a note save, a delete or an unclear answer, earlier answers are ignored, the snapshot id is dropped, and the page loads again when no window is open. The edit window follows the same rule.
5. **A9, A10:** as decided. A4 and A6 are only text.

### Plan for amendment 334-4 (written before its code)

I checked F1, F2, F5 and F6 in the code of d3c9eb2f first. **All four are right**, and each has tests that fail there.

1. **F1:** a load's 202 clears the numbers right after its time-limit check. The question of an update (`pollUpdate`) stays as it is.
2. **Found with F1, and caused by this work:** /item's stock and quote editors are inside a row and count as "editing", which pauses the waiting. After a date change (334-3) their row is gone, so nobody can close them and the page never asks again. F1 would do the same for the same dates. They count only while numbers are on the screen. What was typed comes back with the row.
3. **F2:** one shared reader for both pages (`item/_hold_js`): only an `ok: true` answer with HTTP 2xx, whose `items` is a list of real names and whole numbers from 0. /item has the states `loading`, `loaded` and `failed`. An unknown HOLD is `null`, never 0. **After a failure, the older HOLD of the same dates is removed too.** That's simpler and safer than a label on each number. While the same dates load again, the known HOLD stays, as the rows do. /item/photo makes no list without a valid HOLD, and stops "Calculating..." as soon as HOLD has failed.
4. **The other optional requests:** the only other one that this work affects is **stock**. 334-3 clears it on a date change, so a failure then makes "To order now" say "nothing urgent" and the category text say "Loading…" for ever. Both will name it. The rest are the same at 548d702e, and the result lists them.
5. **F5:** a counter for the saves of the edit window, from their request until their result. After a result that may have saved, only A8's reload loads again (no extra load beside it). The inline row save (`save()`) has no caller on either page.
6. **F6:** after it has the lock, the warm reads the range's entry again, and leaves the range out if it's gone.
7. **Release checks:** rewritten as blocks to paste. A script checks each one here. None is run on a server.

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
14. 03051eb1: the result with amendment 334-1 (docs)
15. 5b691cac: amendment 334-2 (docs)
16. f3850637: its red tests, and its plan
17. 4b79d3c6: **the code of the amendment** (server and pages), with the tests it changes
18. f5410d3e: the pinned /item renders
19. 9b234f9c, 166d8011: more tests (the opens that wait, the request's time, today's reads, large numbers)
20. 739b4e57: the hash needs no rule for whole numbers
21. e04c7545: a snapshot keeps its rows as exact text (found on MySQL)
22. 1450180f: five runs of each open that waits in the full speed test
23. a91998a6: the note message after a failed load
24. adf6ed5a: the old /item table file is again as at 548d702e (638d70a5 changes it on purpose, 334-3 A9)
25. fb215763: the result with amendment 334-2 (docs)
26. aa92bd3c: amendment 334-3 (docs)
27. 5f8d24bb: its red tests, and its plan
28. 638d70a5: **the code of the amendment** (server and pages), with the tests it changes
29. dffa4eaa: the pinned /item renders and the HOLD cell
30. 730d5a3e: reads after an update is over, and those for old tabs, never join it
31. 44d4bebc: more cases, and /item's 62 days in the full speed test. One condition of `hasNumbers()` that could never make a difference is gone
32. 0bece45d: the pinned /item renders again
33. fba25292: a read from before an update's start never joins it
34. d3c9eb2f: the result with amendment 334-3 (docs). **Likha's and Incepxion's combined branches have everything up to here. The commits below go on top of it, in this order**
35. df785a33: amendment 334-4 (docs)
36. ff1900e0: its red tests, and its plan
37. 72296e5f: **the code of the amendment** (the pages, HOLD and the warm), with the tests it changes and the pinned hashes. **The last commit that changes code**
38. 8a62fea4: more tests (an unknown HOLD is on the screen, the warm's second look, the size of a snapshot)
39. 4d91b5e3: one more test of /item/photo. **The last commit that changes tests**
40. this result, the stories and the preview (docs)

Take all of them together. The first version and 03051eb1 each have a wrong-number problem (334-1 item 1, and 334-2 N1). With fb215763, HOLD items can show zeros while /item loads (334-3 A1). With d3c9eb2f, a 202 on a load can leave old totals without a time, a HOLD error can look like 0, and a snapshot can be saved during a change (334-4 F1, F2 and F5).

**The final state:**
- **`SummaryDays`:** `load()` answers from saved numbers. Only a day that never had numbers (or can't be used with the others) is read for a request that waits, for at most 5 s and one request per range at a time. **While any day is missing, no rows are built.** The warm reads each day of an update once. There are five parts: orders (with main items and aliases), ads, J&T, projection and, new, `before`. **VERSION stays v2, although what v2 saves has changed since the first version (since 334-3, a J&T day also has the fingerprint of its mappings). v2 was never released, so no v2 entry or file of the old shape exists on a site.** On a developer's computer that ran an earlier version of this branch, clear the cache and delete the files once. In the cache, a J&T day without a fingerprint just counts as another one, and a J&T file without it isn't used.
- **item-summary:** one top-level field was added, `update` (`state`: fresh, updating, newer or failed; `as_of`, `updated_at`, `since`, `ready`, `total`, since 334-2 `fresh_for` and `snapshot`, and since 334-3 `empty` and `mixed_mappings`). `snapshot` is `{id, until, seconds}` for a CEO's fresh answer, or for a newer one whose numbers all belong to one update, else null. `empty` is a list that only has `jnt` and `projection`. Without `async=1`, missing days give a 503 in plain text. New parameters, used only by the new pages: `saved=1`, and with `async=1`, `since` (it has numbers and waits for the new ones) or `asked` (it says "Calculating..."). Both are the update's id.
- **/owner/private:** the status line between the header and the table. It asks every 5 s until it has one complete new answer, a failure, or 5 minutes without progress. A hidden tab or open window pauses it. Leaving the page stops it, and coming back loads again.
- **/item:** since 334-2, it uses the same script as /owner/private (`owner/_summary_load_js`): "Calculating…", one update, the age, and snapshots. The edit window follows the same rule. **/item/photo:** no list without complete rows. A note when the list may be old. **All three pages** share one clock for the 5 minutes (`owner/_waiting_clock_js`), and nothing shows before the complete answer of the selected range (334-3).
- **Save Snapshot** (both pages and the server): for 10 minutes, the rows of a complete answer that is fresh or all of one update, checked against the server's own record (`SnapshotRecords`).
- **Open marks** right before a recompute's commit (N6).
- **`owner-private:fill`** (off; it skips a day that reaches its limit alone for 23 hours, and ends after two of them), with `QuietCheck` and `QueryLimit`; **`DayFiles`**; config.

## Amendment 334-4, item by item

I checked F1, F2, F5 and F6 in the code of d3c9eb2f first. **All four were right.** Each has tests that failed there (done-when 1). No SQL, saved data, lock, setting, package, migration, table, route or permission changed, and neither did any code that builds rows.

| Item | Now | Tests |
|---|---|---|
| **F1** | **Fixed.** After its time-limit check, a load's 202 clears everything (`clearNumbers()`): rows, items, totals, counts, skipped pages, copies and the snapshot id. So nothing without a time is on the screen. While the load still waits for **any** answer, complete rows of the same dates stay. The 202 of an **update check** keeps its rows and its line. If the first 202 only comes after the limit, the load has failed, so its rows stay with "Could not update" and their time. The page table (334-3) is corrected | S-334.8.12: /owner/private and the four /item layouts. Rows → 202 → a complete answer; rows → 202 → four kinds of errors, and 5 minutes; the late first 202; an update check |
| **Found with F1** | **Fixed, and caused by this work.** /item's stock and quote editors are inside a row, and an open one pauses the waiting. Since 334-3, a change of dates removes their row, so nobody could close them, and **the page never asked again**. F1 would have done the same for the same dates. Now they count only while numbers are on the screen. What was typed is still there when the row comes back | S-334.8.14 |
| **F2** | **Fixed.** See "HOLD" below | S-334.8.13 (all four layouts and /item/photo) |
| **Other optional requests** | **Stock is fixed** (caused by this work), and the others are listed. See below | S-334.8.14 |
| **F5** | **Fixed.** Each save of the edit window (RTS, promo and cost) counts from its request until its result, also when the window is closed or opened for another row. There's no time limit. Meanwhile, Save Snapshot is off with `A change is being saved.` **Refused** (4xx, or a readable 200 that isn't `ok`): nothing changed, so the same numbers can be saved again. **Saved or unknown** (no answer, 5xx, or an unreadable 200): A8's rule. Answers to earlier questions don't count, the snapshot id is gone, and one normal load starts when no window is open, the tab is visible, and no note or change is still being saved. The extra load that started at once when the window was already closed is gone, and closing a window no longer loads while another save is going on. The inline row save (`save()`) has no caller on either page | S-334.9.11, 5.2 |
| **F6** | **Fixed.** See "The warm's list" below | S-334.9.12 |
| **F3, F4 and the other check points** | **Rewritten.** 44 blocks to paste, each with a mark, and none was run on a server. See "Read-only checks" and "How these checks were checked" | by scripts (not in the repository) and S-334.9.13 (the size) |

### HOLD (F2)

**What counts as an answer** (`item/_hold_js`, the same for /item and /item/photo): HTTP 2xx, JSON, `ok` is `true`, and `items` is a list in which **every** item has a text name that isn't empty and a whole number from 0. An empty list is valid. Everything else fails: HTTP 500 or 419 (also with JSON that has `items`), HTML, no answer, null, a missing, null or wrong `items`, and any wrong item. What `/item/data` really sends is also tested.

**/item has three states:** `loading`, `loaded` and `failed`. **An unknown HOLD is `null`, never 0**, so it's never counted, sorted or copied as a number.

| | While it loads | After it failed |
|---|---|---|
| The line at the top | nothing | `HOLD unavailable (HTTP 500). Items that only have HOLD are not shown.` and **Load HOLD again** (it asks only for HOLD) |
| HOLD of an item, in all layouts | `…` | `HOLD unavailable` (in the HOLD column: `unavailable`) |
| Sorting by HOLD, and the order without a chosen column | no HOLD order | no HOLD order |
| A sourcing list | waits ("Loading…"), as before | keeps its items (it isn't known that they have no HOLD) |
| "No items in this list / category" | `Loading…` | `HOLD unavailable` |
| Copy all, and copy one item | "The list is still loading." | `HOLD unavailable. Press "Load HOLD again" first.` |

- **The same dates again:** the known HOLD stays until the new answer. **After a failure, it's removed.** The decision allows keeping it with a label, but then every number, sort order and copy would need that label. Removing it is safer.
- **Other dates:** the old HOLD, and the old failure, are cleared at once. **Late answers**, good or bad, never count, for the same dates or others. "Load HOLD again" shows `…` until its answer comes.
- **/item/photo makes no list without a valid HOLD**: `The list could not be loaded (HOLD unavailable: HTTP 500). Load the page again.` It says this as soon as HOLD has failed, also during "Calculating...", and then asks for nothing more. If the summary fails too, the first of the two errors stays.
- **Not handled:** a request that never ends, without an answer or an error, still says `…`, as for every request of these pages.

### What each page shows when the summary, HOLD or both fail

"Error" means the ones above, and also a 503, a 504 or 5 minutes without progress for the summary. /owner/private doesn't use this HOLD.

| What fails | Dates | /owner/private | /item (all layouts) | /item/photo |
|---|---|---|---|---|
| Nothing | any | the rows, with their state and time | the items with HOLD, with their state and time | the list |
| **The summary** | the first load, or **other** dates | the error row and Try again. Nothing of the old dates | `Could not load the numbers.` and Try again. **No items or totals, also if HOLD is there.** No copies | `The list could not be loaded (<reason>). Load the page again.` No list |
| **The summary** | the **same** dates, and no 202 came in this load | the old rows stay: `Could not update. Numbers as of <time>.`, the sentence about profit, Try again. No snapshot | the same, with the items and the known HOLD | (it loads only when it opens, so every load is a first load) |
| **The summary** | the **same** dates, **after a 202** in this load (F1) | no rows: the error row and Try again | no items: `Could not load the numbers.` and Try again | as above |
| **HOLD** | the first load, or **other** dates | (not used) | the complete items, with their state and time, **can be used and saved as a snapshot**. `HOLD unavailable (<reason>)...` and Load HOLD again. HOLD-only items aren't shown, and neither copy button copies | `The list could not be loaded (HOLD unavailable: <reason>). Load the page again.` No list |
| **HOLD** | the **same** dates | (not used) | the same. The older HOLD is removed | as above |
| **Both** | the first load, **other** dates, or the same ones **after a 202** | the error row and Try again | no items. **Both lines:** `Could not load the numbers.` with Try again, and `HOLD unavailable...` with Load HOLD again. No copies | the first of the two errors. No list |
| **Both** | the **same** dates, without a 202 | `Could not update...`, with the old rows | the old items stay with their time and `Could not update...`. Their HOLD is unavailable, HOLD-only items are gone, and both lines and buttons show. No copies | the first of the two errors. No list |

Try again loads everything (with a new HOLD). Load HOLD again only loads HOLD.

### Other optional requests whose failure can look like a 0, a blank or endless loading

**Fixed, because this work caused it: stock (/item).** Since 334-3, a change of dates clears the old stock. When its request then failed:
- "To order now" said **"nothing urgent"**. Now it says `To order now: stock unavailable`, and `…` while it loads.
- The category's empty text said **"Loading…" for ever**. Now it's the error.
- The error was only in tooltips. Now it's also in the line at the top.
- An old error stayed while the stock of new dates loaded, so the cells showed "—" instead of "…". Now it's cleared.

**The same at 548d702e, so only listed (nothing changed):**

| Request | What its failure looks like |
|---|---|
| Stock, after a failure (/item) | The cells show "—", and Next step says "No stock data yet". The reason is now in the line at the top. With the same dates, the older stock stays, with the error |
| Sourcing lists (/item, `/item/worklist`) | Its error shows. On the first load, the counts stay `…`. **After that, the counts and lists of the last good answer stay, also after a change of dates,** next to the error |
| Photos (/item and /item/photo) | No photo, as if there were none. /item/photo counts **all items** as "walang photo" (without a photo), and sorts them that way |
| Suppliers and quotes: the new layout, its Sales & Profit tab, and the original old layout | No supplier or quote, as if there were none ("No supplier yet"). **Next step can then say "Find a supplier"**. The layout with suppliers says "hindi na-load" (not loaded) |
| Suppliers and quotes (/item/photo) | "walang supplier" (no supplier) |
| The edit history of a note (/owner/private and /item) | An empty history, as if there were no edits |
| Campaigns (both pages): an HTTP error shows. | But a 200 without `rows` looks like there are no campaigns, and so does a page that's missing from the "expand all" answer |
| Delivery numbers of ads (both pages) | "—", with the reason in the label. But a page that's missing from a good answer looks like it has none |
| Ad preview (both pages) | Its error shows |
| An item named like a built-in JavaScript property (`constructor` or `__proto__`) (/item, /item/photo) | Its HOLD and rows can be lost. It isn't a failed request, but it's the same kind of mistake. No such name is known |

These would each be a separate, small change.

### The warm's list (F6)

**The problem:** the warm copied the whole list, and only then worked on one range after the other. While it read the first one, a web request could add its reads to the second one's entry. The warm then used its old copy. So those reads were missing from the finished list, and a valid `newer` answer could be refused. A new update could also begin, and the warm then used the start of the old one. **Both only refused valid answers. They never saved wrong rows.**

**Now:** the copy only says which ranges to try, in which order. After the warm has a range's lock, it reads **that range's present entry** from the list, and uses its need, id, key, start and reads. **If the entry is gone (or older than `wanted_minutes`), it leaves the range out.** A range that's new in the list waits for the next run.

**Why no change between the copy and the lock can mix two updates:**
- **Reads of requests:** a request's reads join the entry only while it holds the range lock. So once the warm has the lock, no reads can be added by anyone else, and the entry it reads then has all earlier ones. Each of those is above the same start (fba25292).
- **A new update** has its own key and start, and an empty list of reads. The warm uses all three together, never the new key with the old start. What anyone read before the new start is only accepted if it's still current, and what anyone else read after it is refused (rule 6 in 334-3).
- **An update that has ended** is gone from the list, or its days are done. Then the warm reads nothing for it, adds nothing, and the finished list stays as it was. Its key can't be used again.
- **After the lock,** another page can still start a new update of this range, because that doesn't need the range lock. The warm then ends the old update with the old key. `answered()` doesn't remove the new one, because its ticket is higher. Its list gets none of these reads, so **at most, a valid answer of the new update is refused** until "Load again". I kept that as it was.

| What happens between the copy and the lock (S-334.9.12) | Result |
|---|---|
| **A web read:** a request of a "Calculating…" page reads a part of the second range | The finished list has its reads **and** the warm's. One that the request read and one that the warm read change again: the `newer` answer **can be saved**. On d3c9eb2f, both reads of the request were missing |
| ... and then something else reads one of its days | **Refused** |
| **A new update:** others read a changed day, then a new update begins | One run finishes the **new** one, from **its** start. The `newer` answer **can be saved** under its id, and under the older tab's id too, because all rows are the new update's. On d3c9eb2f, it used the old start |
| ... and a day changes after its start | **Refused**, under the new, the old and a made-up id |
| ... and others read a changed day after its start | **Refused** under all three too, also if that day is current |
| **An update that ended:** another run finished it and removed its entry, and then a day that it had read changes | The range is left out. Nothing is read for it, its finished list stays, and it isn't put back. Its `newer` answer **can still be saved** |
| **An update that's over, but still in the list:** a request read its last days, and then days change | Nothing is read for it, its finished list stays the same, and its `newer` answer **can be saved** |
| The order itself | The first look at the list is without the lock, and the second one is **while it holds the lock**. A test checks this through the cache's own events |

**Found while writing these tests, and not changed:** **every range also needs the J&T days of the 60 days before its end.** So the reads of one range also read J&T days of the other ranges. If that happens after the start of another range's update, that update's `newer` answer is refused, as it must be. The earlier text only said this about common days, but **most ranges that end at about the same time share J&T days**. So it can happen more often than that text suggested. "Load again" starts a new update. It isn't known how often this happens on a live site.

### Claims that were too strong (corrected)

- **Rare cache, clock and mapping changes:** the proof of a saved `newer` answer (334-3) has conditions. They're now written next to it.
- **The Node tests prove nothing if Node is missing:** then they're skipped, and PHPUnit still says OK. **The full run for the release must have 0 skipped Node tests,** on the live web's PHP version and `serialize_precision`. See "The full run and Node" in the checks.
- **What the local MySQL test proves** is now written next to it.
- **The page table** has F1's 202, the late 202, HOLD and "A change is being saved."
- **The size of a snapshot** was only estimated, and without notes. It's measured now (see "The size test"). **With long notes, 150 pages already need over 1 MB, nginx's default.**

**MySQL wasn't run for 334-4,** because no SQL, lock or saved data changed. F6 only changes **when** the warm reads an entry that it already read from the cache, under the same lock as before. The 10-of-10 comparison wasn't run either, because no code that builds rows changed. (`SummaryDays.php` only has F6's two lines and its comment.)

## Amendment 334-3, item by item

**Where 334-4 changes something, its section above counts.** The texts and the table of this section are corrected.

I checked each finding in the code of fb215763 first. **A1 to A10 were right.** H was right that no test went through Node. But its Node tests pass on fb215763 too, so the removed rule doesn't have to come back. The red results are in done-when 1.

| Item | Now | Tests |
|---|---|---|
| **A1** | **Fixed, and more than the named lines.** One rule, `hasNumbers()`: the complete answer of the selected range is on the screen. Before that, there are no items, HOLD items, totals, counts or copies. A load of another range clears everything of the old one at once. See "Everything that could show an empty or old range" below | S-334.8.8 (all four layouts; the first request, a retry and a date change; HOLD first and last) |
| **A2** | **Fixed**, with the server's own list of reads instead of the page's id. See "When a newer answer can be saved" below | S-334.9.7, 9.8, 9.5 |
| **A3** | **Fixed.** All three pages share one clock (`_waiting_clock_js`). It counts real visible time, also during requests, in steps of 1 s. It stops while the tab is hidden or an edit window is open, and a gap (the computer slept) counts as 5 s at most. A request on its way may end and show its numbers. After the limit, a 202 ends the waiting, also one with progress, and nothing new starts. The first answer isn't progress yet | S-334.8.9, 5.1 |
| **A4** | Text only. The lock stays 900 s. See "The range lock" below, and check 7 | |
| **A5** | **Fixed.** Each saved J&T day has the fingerprint of the mappings it was counted with (cache and file). The answer says `mixed_mappings` only if these fingerprints differ (see "What this proof assumes" for a change that it can miss). Such an answer is never fresh, never gets an id, and says the sentence from the amendment. **The reads and their SQL are unchanged.** After each J&T read there is one more light look at the mappings: if they changed around the query, it isn't known which ones it saw. Then these days have a fingerprint of their own and no proof, so they are read again | S-334.1.10, 5.9, 9.7, 3.2 |
| **A6** | Text only: the claim is corrected in N6 below, with the known limits | |
| **A7** | **Fixed.** `update.empty` lists the empty parts, only `jnt` and `projection`. The line says which numbers are unavailable, then "Other numbers as of <time>". **The times now come only from the parts that are shown.** Their cells and sums stay "—" (null), never 0 | S-334.1.11, 5.9 |
| **A8** | **Fixed** for all three kinds of notes, deletes and unclear answers, and in the same way for the edit window (RTS, promo, costs). See "After a note is saved" below | S-334.5.8 |
| **A9** | **Fixed.** The old layout no longer says "No data" after a failed load. /item/photo makes no list after **any** answer without complete rows (an HTTP error, no answer, an unreadable one, no `rows`, a 202 that got stuck). It says why and asks for a reload. A complete answer without rows still gives the HOLD items | S-334.8.6, 8.7 |
| **A10** | **Fixed.** A skip lasts 23 hours, so a day that failed at 03:16 is tried again at 03:15. After two days that reach the limit alone, the run ends and says how many days are left. The fill is still off | S-334.4.6 |
| **H** | **Tested, no rule needed.** See "The hash through Node" below | S-334.9.10 |
| Alias changes between reads, and after the last check | **They were already right.** New tests: after the orders, the main items, the ads or J&T (with enough time and with little, with and without async), the answer is a full calculation from before or after the change, or it has no rows. An alias that changes while the rows are built changes nothing in that answer. The next one knows it and can't be saved | S-334.8.10 |
| /item's real default range | **It was already right.** New tests for 29 days (March 1), 60 days with data, and 62 days (August 31): from nothing to "Calculating…", the background, a fresh answer that can be saved, a full calculation, and an update of all 247 part-days. The update id fits in the address | S-334.8.11, 6.1 |

**Found while checking my own A2 rule, and fixed (red first):** three kinds of reads could have joined an update's list. (1) The ones that an old tab (no `saved=1`) makes for itself. (2) Those of a run that found the update already over because others had finished it. (3) A read from **before its start**: "Calculating…" reads `before` first, without the lock, and another request could start the update between that and the request's look at the list. All three are now left out. Without the fix for (3), only a made-up or older page id could have used it, and only for the date since when a page's main item has run. But it would have broken the proof below.

**Follow-up, not built in this round, as decided:** the reviewer suggests a limit on how many different ranges can be read at the same time. Each open range has its own lock and 5 s per request. See "Two ranges at once" for what two cost.

### Everything that could show an empty or old range (A1)

| Place | Before the complete answer of the selected range |
|---|---|
| /item, the new layout: both tabs, their item rows and details, "To order now", "Total (shown)" and their colours | Nothing. All use `itemGroups()`, which is empty until `hasNumbers()` |
| /item, both old layouts: item and page rows, TOTAL | Nothing. `displayRows()` uses `itemGroups()`, and TOTAL needs rows. A load of another range clears the rows |
| /owner/private: rows, TOTAL, campaign panels, note windows | The same. Its rows are cleared as soon as another range starts to load (before, the old rows stayed under the new dates) |
| "No items in this list" and "No items in this category" (all four tables) | Not shown. They also appeared after a failed load |
| "No data" (all tables) | Not shown while loading or after an error, now also in the old layout |
| HOLD (badge, column) | `…` until HOLD comes, never `0`. On other dates, the old HOLD is cleared first. A new load of the same dates keeps it |
| Stock, order quantities and "next step" | The stock of other dates is cleared, as on the first load. They show in item rows only |
| The item filter (both pages): its count and "No items match." | `…` and "Loading…" |
| "page(s) skipped" below the table (both pages) | Cleared with the old range |
| Copy all and copy one item (/item) | "The list is still loading." until the items and HOLD are there |
| Save Snapshot (both pages) | Off with a reason (as before) |
| Chips with counts, stock source and category list (/item) | From their own answers, not from the rows |
| Charts and file exports | There are none on these pages |

A complete answer without rows shows the HOLD items. A load of the same range keeps its rows, totals and HOLD.

### When a newer answer can be saved (A2)

**The problem with the page's id.** The decision says "its ticket is above the update's ticket". But that ticket comes from the page. An old id, for example from a tab that was hidden, or a made-up one, makes the rule true for days that two different updates have read: the orders of the second update together with the ads of the first. So the ticket isn't enough. The server now keeps **its own list**.

**The server's list.** When a range goes on the background's list for a new update, its entry gets a random **key** and a **start**: the highest ticket that the server knew then. Each run that works on this update under the range lock (the warm, or the reads of a "Calculating…" request) adds the tickets of **its own** reads, but only those above the start. When a run's own reads finish an update that wasn't over before that run, the start and the list of reads are kept for 15 minutes. A key can do this **only once** (an atomic `Cache::add`), and an update that took over 15 minutes is never kept. Nothing in it comes from the browser.

**The exact rule.** A `newer` answer gets a record and an id only if **all** of this is true on the server:

1. the page asked about an update, and **that update is over**: none of its days waits, so the state is `newer`;
2. nothing is missing, no part failed, and no old or mixed alias groups and no different sender mappings are used (all A2 and A5 conditions);
3. no read of any of its part-days has **failed** since the start (also when a later run of the same update worked);
4. **no part-day is past its age limit**, also after the answer was built;
5. each **changed** part-day was read after the page's update began (its ticket is higher) and is in the list of the last finished update of exactly this range;
6. each **other** part-day is in this list, or it was read **before its start and is still current**;
7. the user is the CEO on a page with `saved=1`, as before.

Then it gets the same record as a fresh answer: the user, range, 1D date, view, tickets and hash, for 10 minutes. The snapshot keeps the **oldest** of the two times that the answer has, and the words "Newer changes came afterwards". Its page shows both. On the page, the state stays `newer`, with its sentence about profit, and "Load again" starts a normal load.

**Proof that its rows can't mix two updates.** Take any part-day of the answer.
- **It's in the list** (5, 6). Then one of this update's own runs read it, after its start and before its end. Only these runs add tickets, and only tickets above the start. A run that finds the update already over adds nothing, and neither do old tabs' reads. The list is written once, when the update's own last read ends it. Reads after that can't join it, because the key is used up.
- **It isn't in the list.** Then it isn't changed (5), it was read before the start, and it's still current (6). A mark changes whenever its day changes, also when it changes back, because each mark is random. So it was the same **the whole time** from the start until now, and it's also right for the time when this update read the others.
- **Nothing else is possible.** A read by another update, range or tab after the start has a ticket that is above the start and isn't in the list (6). An update that's still going on has no list yet. If an older list is still there, the new reads aren't in it. The days that the new update hasn't read yet are changed, and weren't read after it began (5). A replaced or lost entry, list or cache only means that no id is given.

**What this proof assumes.** Each case below is rare, but then the proof doesn't hold, so "can't mix" was too strong:
- **The cache keeps its order.** A lost mark, counter or list is safe by itself: it proves nothing, and no id is given. **But a cache that goes back to an older copy** (for example, a failover to a server that is behind, or a restored copy) can have an old mark again **together with** the older entry that it fits. That entry then counts as current. The same is true if the cache **and** app_settings both refuse a change.
- **The clock and the counter.** A ticket is above all earlier ones, because it is at least the last one plus one, and normally the present time. **If the counter is lost and the server's clock has moved back** past its last value, a later read can get a ticket that isn't above the start. Only the saved tickets of the same part-days are still checked. Several app servers with different clocks need the same shared counter.
- **The mappings.** They're looked at before and after each J&T query. **A change that is changed back between these two looks isn't seen** (A, then B for the query, then A again): the days keep fingerprint A with the rows of B, aren't called mixed, count as current, and can be saved. The age limit corrects recent days. A change after the second look is found the next time.
- **The marks of the writers,** with A6's two cases (N6). Changes that nothing marks (the J&T status tracker and the encoders) only have their age limit.
- **The locks.** If a lock store loses a lock early (an eviction, a restart without its data), two runs can work on the same update. Their reads are still that update's own ones. But a save can then happen in the wrong order (done-when 5).

Apart from these cases, all numbers are from one update, or they stayed the same during it. Within that update, its parts are read one after the other, and a day can change after it was read. That's what "Newer changes came afterwards", the oldest time and the sentence about profit say. It's the limit that the amendment accepts. The unmarked changes (the J&T status tracker, the encoders) have their age limit, as before.

**What each test shows (S-334.9.7, SQLite and MySQL):**

| Case | Can be saved? |
|---|---|
| A day that this update read changes after its read, also while the update goes on | **Yes** |
| A day that it didn't read changes, also together with one that it read | No. After "Load again": yes, and only the changed days are read (3 part-days) |
| A second update has read only a part, changed or current | No, also with the id of the first update. When the second one is over, yes for both tabs, because all rows are then the second update's |
| Another range or tab reads a day after the start or after the end | No |
| A made-up id, one a little too high, an old one, or one above every ticket | No. (The last one only gets a 202) |
| Today over its 120 s, a past day over its 15 minutes | No |
| A J&T part failed during the update, also when its second run worked | No. The next update: yes |
| All days have the same old alias groups, also when one update had read all of them | No. With mixed groups there are no rows |
| J&T days of one update with two different mappings | No |
| An update in several runs, and one in "Calculating…" requests | **Yes** |
| The same id again after that, an entry that comes back, a read from before the start, a long update, or a lost list | No |
| Others ended the update, also when old tabs read afterwards | No |
| **A busy day:** orders, ads and the projection of today change after every read, the whole time. Four times: "Load again", the update, then one answer | **Yes, after each of the four updates**, and all four snapshots are saved. **Heavy reads: 3 part-days for each update** (today's orders, ads and projection, once each). The open, the answer and the save read nothing, and nothing more is asked for |

**What it means in practice.** If several ranges are open, another range's update can read today again just before your page asks. Then the save isn't offered, and "Load again" starts a new update of your own. The warm does the newest range first. **Not measured:** how often this happens on a live site.

### After a note is saved (A8)

- **When:** after each save or delete of an action, Claude or CEO note, and after one with an unclear result (no answer, a 5xx, an unreadable answer). A clear refusal (4xx, or `ok: false`) changes nothing. The edit window (RTS, promo, costs) follows the same rule when it saves.
- **Then:** every question that was asked before the save was over **doesn't count any more**, also one that started during it and also the last answer of an update. The snapshot id is dropped. The note is on the screen at once. **The numbers load again** (a normal load, never Refresh) as soon as the tab is visible and no window is open or note is being saved (about 0.6 s later).
- **A snapshot** needs an answer to a question that was asked after that. Meanwhile, the button says "a note is being saved" or "the numbers are still loading". If anything else on the page has changed its rows, the page loads them again instead of saving them.
- **Tested on both pages:** the old answer before, during and after the save, for a normal load and for the last answer of an update, in every order; deletes; a 500, no answer and a 422; all three kinds of notes; windows, hidden tabs, another note and leaving. Each time, the snapshot has the note, with the new id.
- **Small limit:** a note window closes by itself 0.5 s after its save (as before). If someone opens the next note within that time, it closes too.

### The hash through Node (H)

The test encodes rows with the app's own `response()->json()`. **Node does what a browser does:** `JSON.parse` the answer, `JSON.stringify` the rows, parse them again and stringify the whole request. The test sends that exact text to the real save route. It runs with `serialize_precision` -1 (PHP's default) **and** 17:

| Rows | Result |
|---|---|
| `-0.0`, a rounded `-0.0`, `1.0e15`, `-1.0e15`, `9.0e15`, `1.0e20`, `1.0e22` | The same hash, saved. PHP writes `-0` and Node `0`, and PHP reads both as the same number. PHP writes `1.0e15` as `1000000000000000` |
| `1.0e-7`, `5.0e-324` (the smallest), `150.40251572327045`, `1/3`, `0.1 + 0.2`, the largest number | The same hash, saved |
| Whole decimals (`1500.0`), whole numbers, ±(2^53 - 1) | The same hash, saved |
| Emoji with joiners, quotes, backslashes, `</script>`, line breaks, tabs, control characters, U+2028, U+2029, U+FEFF, combined accents, spaces at both ends, empty texts | The same hash, saved |
| null, true, false, lists, empty lists and objects, number-like keys, another key order | The same hash, saved |
| `2^53 + 1` | **Refused (422).** JavaScript can't hold it. It's never saved as another number |
| **Real answers:** all five views of the test data, as CEO and as marketing view, with such a note | Each is saved, and the stored rows equal the sent ones exactly |

So **no normalisation comes back.** A value that could fail is a whole number above 2^53. The rows can't have one: their whole numbers are counts and days, and no field is an id. The test also checks that no real answer has one. Two different rows still never have the same hash (S-334.9.2, for the cases it tests; two different texts could only have the same one if SHA-256 does).

**If Node isn't there, these tests are skipped and prove nothing, and PHPUnit still says OK.** The full run for the release has to have **0 skipped Node tests**, on the live web's PHP version and `serialize_precision` (see "The full run and Node"). Node also isn't every browser.

### What each page shows

| State | /owner/private | /item (new, with suppliers, old) | /item/photo |
|---|---|---|---|
| The first load, a retry, or a load of other dates is waiting | "Loading…", no rows, totals or skipped pages. The line is empty | "Loading…". No items, HOLD, totals or counts, also if HOLD has already come. The line is empty | "Naglo-load ng items…" (as before), no list |
| A load of the same range is waiting **for any answer** | Its complete rows and line stay | Its items, totals, known HOLD and line stay | (It only loads when it opens) |
| **A load** gets a 202 (some day has no numbers), **also one of the same dates (334-4 F1)** | "Calculating… (N% ready)" in the table. No rows, totals, counts or skipped pages: the old ones are cleared. Refresh is off | The line says "Calculating… (N% ready)", the table "Loading…". No items, totals, counts or copies in any layout: the old ones are cleared. Refresh is off | "Calculating... (N% ready). The list shows when it is complete." |
| **An update check** gets a 202 | The rows stay, with "Updating... numbers as of <time>" | The same | (None) |
| The **first** 202 of a load only comes after the 5 minutes, and numbers of the same dates are there | The rows stay: "Could not update. Numbers as of <time>." + Try again | The same | No list, as in the next row |
| 5 minutes of visible time without progress (after a 202, or without numbers of these dates) | "Could not load the summary (no progress for 5 minutes)" + Try again | "Could not load the numbers." + Try again. No items or "No data" in any layout | "The list could not be loaded (no progress for 5 minutes). Load the page again." |
| The load failed, with no numbers of that range **(also when its own 202 has cleared them)** | "Could not load the summary (HTTP 504...)" + Try again | "Could not load the numbers." + Try again. **The old layout too** | "The list could not be loaded (HTTP 504). Load the page again." (any error) |
| The load **(without a 202)** or the update failed, and numbers of the same range are there | "Could not update. Numbers as of <time>." + the sentence about profit + Try again. The rows stay | The same | (None) |
| `failed` with empty parts | "Could not update. J&T numbers are unavailable. Other numbers as of <time>." and/or "Projected RTS and Mira profit are unavailable." Their cells show "—". + the sentence about profit + Try again | The same | The list, with "This list may be old (numbers as of <time>). Load the page again in a minute." |
| `updating` | "Updating... numbers as of <time>" + the sentence about profit, and the sentence about mappings if they differ | The same | As above |
| `newer` | "Numbers as of <time>. Newer changes came afterwards." + these sentences + **Load again** | The same | As above |
| `fresh` | "Updated <time>" | The same | The list, without a note |
| The limit of fresh numbers has passed | "Numbers as of <time>. They may have changed since." + Load again | The same | (It doesn't watch the time) |
| Fresh, and the 10 minutes to save are over (or the server couldn't keep the record) | "Updated <time>" + Load again (CEO) | The same | (None) |
| An old or complete answer without rows | "No data for selected date." and the line | "No data..." and the HOLD items, and the line | The HOLD items |

**The sentences:**
- about profit: "Profit can be too high or too low until the update is complete."
- about mappings: "J&T numbers may mix old and new page mappings until the update is complete."

**Save Snapshot (CEO):** "Save Snapshot (until 10:17)", or off with one of these reasons ("Snapshot: ..."):
- there are no numbers to save.
- a note is being saved.
- **`A change is being saved.`** (without "Snapshot: "; a save of the edit window, 334-4 F5)
- the numbers are still loading.
- the rows are not of the selected dates.
- these numbers can no longer be saved. Press Load again first.
- some of these numbers changed outside their update. Press Load again first. (`newer` without an id)
- only when the update is complete. (updating or failed)

**The server's reasons (422), after "Snapshot not saved. ":**
- "Reload this page first, then save again."
- "These numbers can no longer be saved: that works for 10 minutes after they came. Press "Load again", and save when the button is on."
- "These are not the numbers that were loaded. Press "Load again", and save when the button is on."

**HOLD** (334-4 F2) has its own states and texts. They, and what each page shows when the summary, HOLD or both fail, are in the 334-4 section.

No message sends anyone to the full Refresh any more. The Refresh button itself works as before.

**Old tabs** (before the release) do exactly what "Tabs from before the release" in the 334-2 section says: 334-3 doesn't change the server's answers to them. New in it: their own reads never join an update's list. **Reload every open /owner/private, /item and /item/photo tab once after the release.** Before that, old /item tabs also show HOLD items with zeros while they wait, as they do today. Only their new code can fix that.

### The range lock (A4)

**What can happen:** one request at a time reads a range's missing days, under a lock that ends after 900 s. Normally it is released at once, also after an error, because that's in a `finally`. But if PHP is **killed** during the read, nothing releases it. Killed means: `request_terminate_timeout` of PHP-FPM, an out-of-memory kill, a worker killed by hand, or a server that stops. PHP's own `max_execution_time` or memory error doesn't run a `finally` either. Then, for **up to 15 minutes**:
- that range's missing days aren't read by requests or by the warm (its log says `busy`). Other ranges are read as usual. Nothing wrong is shown;
- if all its days have numbers, the page shows them. An update doesn't go on, so after 5 minutes without progress it says "Could not update";
- if a day has none, the page says "Calculating…" and, after 5 minutes, "no progress for 5 minutes" with "Try again". An old /item tab gets its 503;
- after 900 s at the latest, everything goes on by itself. Nothing has to be cleared. **Don't clear the cache for this.**

**Why the time isn't shorter.** If the lock ends while its read is still alive, a second read of the same heavy days starts next to it. Saved results would still be right (the tickets decide), but the database would do the work twice, exactly when it's slow. A web request has no safe shorter limit in the code: the 5 s only ends it **between** queries, and one query can take long. On Linux, `max_execution_time` doesn't count the time that PHP waits for the database. nginx's `fastcgi_read_timeout` only ends the wait of the browser, and PHP keeps working. The warm also uses this lock, for 240 s plus its last query.

**The effective limits on the servers aren't known here.** Check 7 prints them. The safe choices, for the server's owner to decide after that (none is needed for this release, and none is in this branch):

| What check 7 shows | Safe choice |
|---|---|
| `request_terminate_timeout` is 0 or not set on any pool | **Keep 900 s.** Nothing proves how long a request can live |
| It's set on **every** pool that can serve these pages, on every app server | Keep 900 s, or later use a shorter lock **only for web requests**: clearly longer than the highest of these limits (for example 1.5 times). The warm keeps its own 900 s. That's a separate change with its own tests |
| It's shorter than the slowest single query (check 6) | **Don't shorten it, look at that query first.** Otherwise, the same request could be killed again and again, and each time it leaves the lock behind |
| It's shorter than about 60 s | Killed requests are more likely then, so this matters more. Keep 900 s until the killed requests are counted: the FPM log's "execution timed out" lines |

**The option to release the lock of a process that's proven dead (described, not built).** Today, the code can't prove it: the lock only has a random owner. It could work like this:
1. When a request or the warm takes the lock, it also saves this owner, the server's name and boot id (`/proc/sys/kernel/random/boot_id`), the process id, and its start time (`/proc/<pid>/stat`, field 22) next to it.
2. If someone else finds the lock taken, it looks at that record **only on the same server and boot id**. The process is proven dead if `/proc/<pid>` doesn't exist or has another start time. (A process id alone isn't proof, because it's used again.) Then it releases **exactly that owner's** lock with `Cache::restoreLock(name, owner)->release()`, never with `forceRelease()`. If the lock has been taken by someone else in the meantime, nothing happens.
3. On another server, after a restart, or if `/proc` can't be read (containers, `hidepid`), nothing is proven, and the 900 s stay.
4. After a **PHP error** (`max_execution_time`, memory), the process stays alive, so this proves nothing. For that, a `register_shutdown_function()` that releases its own lock is simpler. It also runs after these errors, but not after a kill.
5. A dead PHP process doesn't prove that its **query** has ended: MySQL can keep running it. The second read could still start next to it. So this needs a MySQL limit for web reads too.

Because of 5, this is a decision of its own. I wouldn't build it without the numbers of checks 6 and 7.

### On a throwaway local MySQL 8.0.42 (334-3)

It was allowed as before, in the same way: the installed program, its own data folder in the scratchpad, only 127.0.0.1:33935, never 3306, no password, made-up data, and each test checks the host, port, name and data folder first. It was stopped with its own `shutdown`, its data folder was deleted, and nothing listens on that port. Nothing was blocked. The files were never committed and are gone from the worktree.

All of this ran on 0bece45d. Later code (fba25292 and 334-4's 72296e5f) doesn't change any SQL, and it wasn't run on MySQL.

**What it proves:** with the made-up data of these tests, on one 8.0.42 server, the app's SQL works, gives the same numbers as on SQLite and as a full calculation, and `rows_json` keeps its exact text. The two-range test has two real processes. **What it doesn't prove:**
- that live is fast or safe, or that a request ends within 60 s;
- 8.4, MariaDB, the live indexes, data, settings and load, or a database cache;
- locks, deadlocks or evictions under real load, or two processes that read the **same** range at once;
- anything about a real Redis: these tests used a cache in memory or in files.

| This branch's classes on real MySQL (with the 548d702e fixtures) | Tests | Assertions | Result |
|---|---|---|---|
| WholeAnswer | 27 | 562 | pass |
| SnapshotUpToDate (also the A2 rules and the hash through Node) | 25 | 729 | pass |
| SameTime | 29 | 342 | pass |
| SavedDays | 27 | 564 | pass |
| SavedDaysOrder | 17 | 148 | pass |
| OwnerPrivateFill | 17 | 485 | pass |
| **In all** | **142** | **2,830** | **pass** |

**The first open, with nothing saved.** The data is that of the full speed test (done-when 4): 60 pages, 491,040 macro_output, 368,280 from_jnts and 3,960 ads rows. The page works on its own, without the warm, and asks as the pages do. "Until the numbers show" includes the 3 s pauses. After each open, every number equalled a full calculation:

| First open | Until the numbers show: average | Maximum | Opens | Over 10 s | Over 30 s | Over 60 s |
|---|---|---|---|---|---|---|
| /owner/private, 30 days | 10.2 s | 10.3 s | 5 | 4 | 0 | 0 |
| **/item, 62 days** (Sep 29 to Nov 29) | **19.1 s** | **19.6 s** | 5 | 5 | 0 | 0 |

#### Two ranges at once

Two real PHP processes with one shared file cache and real 3 s pauses, one for each range, 5 times, with nothing saved. Every answer equalled a full calculation:

| At the same time | Until the numbers show: average | Maximum | Opens | Over 10 s | Over 30 s | Over 60 s |
|---|---|---|---|---|---|---|
| /item, 62 days | 17.8 s | 28.5 s | 5 | 5 | 0 | 0 |
| /owner/private, 30 days | 13.8 s | 23.1 s | 5 | 5 | 0 | 0 |

**The longest single request, separately:**

| Requests of | Average | **Longest** | Requests | Over 10 s | Over 30 s | Over 60 s |
|---|---|---|---|---|---|---|
| the 30 days alone | 3.6 s | **5.2 s** | 10 | 0 | 0 | 0 |
| the 62 days alone | 4.4 s | **5.3 s** | 15 | 0 | 0 | 0 |
| both at once: /item, 62 days | 5.0 s | **6.1 s** | 13 | 0 | 0 | 0 |
| both at once: /owner/private, 30 days | 4.6 s | **6.2 s** | 11 | 0 | 0 | 0 |

- The two ranges have days in common, so each one can also use days that the other has already saved. Some days can be read twice, because each range has its own lock. That could be why /item's average at once isn't higher than alone, while the longest opens are, but I didn't check it. **Two ranges without common days, and three or more at once, weren't measured.**
- These times are from this computer, which also had other work to do. **They say nothing about a live site's load or data.** A request ends 5 s after it began, plus the read that is going on, so one slow query makes its request that much longer.

**Not repeated from 334-2:** the two-connection tests (the isolation levels, a real `KILL` at the commit, and the lock waits). 334-3 doesn't change the code that they test.

### Known limits that stay (A6 and others)

See N6 below for A6. Others from this round:
- the age limits (15 minutes; 2 for today) for changes that nothing marks;
- two parts of a day can be from different moments of the same update;
- a killed request can hold its range for up to 15 minutes (A4);
- the unmeasured times on live sites, and how often a newer answer can't be saved there.

## Amendment 334-2, item by item

**Where 334-3 changes something, its section above counts.** The parts of this section that were too strong, or are no longer true, are corrected.

I checked each finding in the code of 03051eb1 first. **All seven were right**, and so was each of the "Also" points. Their tests failed on 03051eb1 (see done-when 1).

| Item | Now | Tests |
|---|---|---|
| **N1** (blocker) | **Fixed.** No rows are built while any needed day is missing, for any caller: 202 with `async=1`, else 503. `load()` judges again after its reads. It also reads the days that have become missing, while there is time. /item and /item/photo send `async=1`, say "Calculating...", and ask again by themselves. When the J&T or projection read fails, days that only have old groups stay missing and never become empty columns | S-334.8.1, 8.6, 8.7. Red on 03051eb1: ad spend 1,859.50 instead of 24,109, 12 orders instead of 148, and the streak from Nov 28 instead of Sep 25 |
| **N2** | **Fixed.** A fresh answer has its own id. `updating` and `newer` keep the asked one | S-334.8.4, 9.5 |
| **N3** | **Fixed.** Without `saved=1`, the days that this request read count as present, also if they changed during it or their save failed. They stay due, and the answer says "updating". Past days are read first and today last, and today's reads aren't cut once they have begun. So an old tab gets its numbers also when today changes during every read and takes longer than the time there is | S-334.8.2 |
| **N4** | **Fixed.** Every request has the same time limit (5 s, plus the run of days it has begun) and the range lock, and the warm does the rest. A second request for the same range starts no heavy read. /item can still load twice when it opens (its `x-init`, from before this spec). The second load gets a 202 and asks on | S-334.8.3, 6.1 |
| **N5** | **Fixed** (below), with the hash and no weaker rule | S-334.9.1 to 9.6, 5.6 |
| **N6** | **Fixed, also for a killed process** (below) | S-334.7.7 |
| **N7** | **Fixed.** After a limit, the part is read one day at a time. A day that reaches it alone is skipped for the rest of the run and for 23 hours (since 334-3, before 24; in the cache; in this run also without it). Since 334-3, the second such day ends the run. There is one log line per skipped day with only the part and the day, and the last line counts them. A one-day read (always for the projection) already is the single try. All limits stay, and the fill is still off | S-334.4.6 |
| **Freshness limit** | **Fixed.** The answer has `update.fresh_for` (seconds until the first limit; null when all days are final). Both pages end "Updated" by themselves and ask for nothing. The time counts from when the page asked, so a slow answer is never called new for too long. The timer looks at the clock at least every 5 s, so it also sees that the computer slept | S-334.5.7 |
| **The sentence about profit** | **Added** next to the line for updating, newer changes and failed: "Profit can be too high or too low until the update is complete." | S-334.5.7 |
| **Open transaction** | **Fixed** (below) | S-334.8.5 |
| **Result and checks** | Corrected, and there is one list of read-only checks (below) | |

**Also found and fixed:** the small 202 "calculating" answer said `update.state: "fresh"`. No page reads that field there, but it's now "updating" (S-334.9.4).

**One exception to "no rows while a day is missing", which the spec asks for:** when a **J&T or projection read fails** and one of its days never had numbers, the rows are still sent, with all columns of that part empty (null, never 0 and never a partial sum), and the state is `failed`. The page says "Could not update" and, since 334-3, which numbers are unavailable. The time is only that of the others, and no snapshot can be saved. The Set RTS profits don't use those parts. Only Mira's projected profits use the projection, and they are empty too. Spec 326's own rule and tests ask for this. If it should be a 202 instead, that's a small change in `load()` (`$empty`).

### Who uses these answers, and what each one does

I searched views, scripts, routes, controllers, jobs and commands for `item-summary`, its route name and `itemSummary`. A test checks that no other view asks for it (S-334.5.4).

| Caller | Request | 202 | 503 (text; for these pages only when a transaction is open) |
|---|---|---|---|
| /owner/private: load, Refresh, "Calculating…" | async, saved (and `asked`) | "Calculating… (N% ready)" in the table, and it asks again after 3 s | Rows of the same range stay: "Could not update...", "Try again". Else the error row (HTTP 503) with "Try again" |
| /owner/private while updating | async, saved, `since` | The rows stay, and it asks again after 5 s. `failed`: "Could not update..." | "Could not update...", "Try again" |
| /owner/private?item= (inside /item) | The same page | The same | The same |
| /item: load, Refresh, "Calculating…", updating | **The same script** (`owner/_summary_load_js`) | The line says "Calculating… (N% ready)". The table says "Loading…" and has no items, so HOLD items don't look like they have zero orders. It asks again after 3 s | As /owner/private. Without rows, the line says "Could not load the numbers." There are no items, and no layout says "No data" (the old one since 334-3) |
| /item/photo | async, saved (and `asked`) | No list. "Calculating... (N% ready). The list shows when it is complete." It asks again after 3 s | No list. Since 334-3: "The list could not be loaded (HTTP 503). Load the page again." |
| Saving a snapshot | Doesn't read these answers or the days any more. It only uses its record | - | - |
| The warm and the fill | Use `SummaryDays` directly, not these answers | - | - |

**The same limits for all three pages' "Calculating...":** one timer, only the newest load, no asking in a hidden tab or after leaving the page. After **5 minutes of visible time without progress** (since 334-3, including the requests) it stops: "no progress for 5 minutes" with "Try again" on /owner/private, "Could not load the numbers." with "Try again" on /item, and "The list could not be loaded (no progress for 5 minutes). Load the page again." on /item/photo. /owner/private had no such end before, and never stopped. Refresh is off while it's calculating, because it would mark every day again.

**Other errors on /item/photo** (500, network, unreadable): since 334-3, there is no list after any of them. Until fb215763, the first request's error still made a list from the HOLD items (334-3 A9).

**Tabs from before the release** (no `saved=1`):

| Old tab | What it does now |
|---|---|
| /owner/private (spec 326 or later, it sends async) | "Calculating…" until every changed day is read, then the numbers, also while today keeps changing. It still never says how old they are |
| /item | It gets the numbers in one answer if there is time for all days, else a 503. It can't read that (it's text, not JSON), so **its rows stay as they are, without a message, exactly as after a timeout today**. If the dates were changed in the meantime, the rows of the old dates stay under the new ones, also as after a timeout today. With a JSON 503, its rows would become `[]`, and every HOLD item would show zero orders: the amendment rules that out |
| /item/photo | It asks only once, while it opens. If that happens during the release and it gets a 503, its list is made from the HOLD items without a message, as after a timeout today. Its old code can't be told otherwise |
| Save Snapshot in any of them | "Snapshot not saved. Reload this page first, then save again." |

**So reload every open /owner/private, /item and /item/photo tab once after the release** (as before).

### Both pages' messages

334-3 changes these texts. All states, with all texts, the reasons next to Save Snapshot and the server's reasons, are in its section ("What each page shows").

### N4: the first open after the release

- **What the page shows:** /owner/private, /item and /item/photo all say "Calculating… (N% ready)" and fill in by themselves. Nobody has to open another page first.
- **How long:** one request reads for 5 s at most, plus the run of days that it has begun (up to 7 days of one part, or 1 day of the projection). It asks again after 3 s. So if reading everything takes T seconds on that site, the page needs about 1.6 × T on its own. The warm helps from the next full minute on. On this computer, with nothing saved and without the warm, on MySQL 8.0.42 (5 opens each): **the 30 days of /owner/private take 10.2 s on average and 10.3 s at most, and 62 days take 19.1 s and 19.6 s.** 62 days is the most that /item's default range can have. (It starts on the first day of the month before the last one, so it has 29 to 62 days.) The times in the earlier versions of this result were only for 30 days, also where they said "also /item". On MySQL, no request took more than 5.4 s. With both ranges at once, the longest one took 6.2 s. On SQLite it took 11.7 s (12.1 s at most) and 26.7 s (27.4 s). See done-when 4, and "Two ranges at once" in the 334-3 section.
- **On the live sites this isn't measured.** There it depends on their data and load. If one query alone takes longer than the web server's timeout, that page shows the error with "Try again". The finished runs stay saved, and the warm goes on.
- `owner-private:fill`, run by hand after the release at a quiet time, avoids this wait for the default range. That's an option for whoever releases, not a step for staff.

### N5: snapshots (334-3 adds the newer answers of one update)

- **With every complete, fresh answer to a CEO's page** (`saved=1`), the server makes a random id (40 characters) and keeps a record (`SnapshotRecords`): the user (in its key), the exact start, end, 1D date and view, each day's ticket and read time, the "Updated" time, the time it was sent, and a hash of the rows. It lasts exactly 10 minutes from then (a fixed time in the code), and a newer record doesn't make it last longer. A user has the five newest ones. Updating, failed and calculating answers get no id, nor does an answer whose limit passed while it was being built. A newer one only gets an id under the rule of 334-3. If the record can't be kept, the numbers still show and there is one warning in the log.
- **On save**, the id, user, range, 1D date and view must match, and the hash of the rows in the request must be the record's. **The rows are read from the raw request**, because Laravel's middleware would cut spaces and turn empty texts into null. The snapshot's dates, view, time and number of rows are the server's. Newer orders, marks, ages or reads in the meantime change nothing. No day is read or asked for.
- **The stored rows are exactly the hashed ones.** A real MySQL `json` column doesn't keep that: it changed the last digit of some numbers (`150.40251572327045` became `...43`) and the order of the keys. SQLite doesn't show this. It's been like this for every snapshot so far. So the rows are also kept as JSON **text** (`rows_json`), which the column doesn't change, and the snapshot page uses it. `rows` stays too, so after a revert the old code can still show them. This costs about twice the size per snapshot and no migration. The test compares every digit and the hash after reading it back, on both databases.
- **Edits in the browser don't make this impossible.** Only saved notes (action, Claude and CEO notes) change the rows on the page. (The `_…Open` fields only open a text.) The page keeps the rows as they were sent, as text, and sends exactly those. Since 334-3, the page loads its numbers again after each note that was saved (A8). The note is then in the rows that the server sends and hashes, so it isn't lost. If anything else has changed the rows on the page, Save Snapshot loads them again instead of saving.
- **The snapshot page shows** "Numbers as of <time>": the oldest time of the days that could still change, the same time as after "Updated". For a newer answer, it's the older one of its two times, and the page also says "Newer changes came afterwards".
- **Changes after the answer keep today's rules:**

| What changes after the answer | In the snapshot |
|---|---|
| Orders, ads, J&T, the projection and main items | As in the answer, with its time |
| Fees, RTS, costs, promo, analyst values, hold counts, excluded pages and aliases | As in the answer. A change by someone else isn't seen, as before. After a save in this page's own edit window, the page loads again and gets a new id |
| A note saved on this page | In it (the page loads first) |
| A note saved by someone else or on another page | As in the answer, as before |
| The columns and their order, the sorting, the list of skipped pages, the number of days and the fee values shown in its header | Still the browser's, as before. They aren't in the rows |

- **Refresh leads to numbers that can be saved** (S-334.9.5). On /item this needed one more change: it now follows its update as /owner/private does. Before, every Refresh there marked all days again, so it never became "Updated". In a range with today, the update can end with newer changes if an order comes between today's read and the page's next question (up to 5 s later). **Since 334-3, that answer can be saved too**, if the server can prove that all its numbers belong to that update. If not, "Load again" reads only the days that need it.

### N6: main items, when the commit isn't certain

- **Just before its commit**, the recompute gives the days that change an **open mark** (`open:<time>:<random>`) in the cache. An open mark proves nothing: neither what was saved before, nor what a read saves in the meantime. After the commit, the normal mark replaces it. Days whose rows stay the same get neither, so a normal recompute doesn't make other days old. Tests check this.
- **The process is killed between the two:** the open marks stay. 5 minutes later, the next read makes a normal mark and reads the committed rows. Until then, those days say "Updating..." or "Newer changes came afterwards". **What was read before the commit can't look current later, as long as the commit ends within these 5 minutes and no other recompute of that day runs at the same time.** My earlier claim without these two conditions was too strong (334-3 A6). See the known limits below.
- **The commit's result is unknown** (it failed, or its answer was lost): every day of the recompute gets an open mark, not a normal one, and the error goes on to the caller. A normal mark would be too early if the database were still busy with that commit. I tested a real `KILL` right before the commit on MySQL.
- **What's left:** the open mark is in the cache, like every mark. If the cache loses it, the mark is missing, and a missing mark also proves nothing. If the cache refuses it, the value in app_settings is replaced, as before. If a recompute runs inside a caller's transaction that stays open for over 5 minutes after it, a read in that time can make a normal mark too early. That only matters if the process is then also killed between the commit and the normal marks. Recent days would then correct themselves after 15 minutes (today: 2), and older ones at their next change or Refresh. A missed `ordersChanged` or `adsChanged` of another writer isn't part of this.
- Old code that still runs during the release uses an open mark like any other mark.
- **Known limits (334-3 A6). Both need a process that is killed at one exact moment, between its commit and its normal marks:**
  1. **Two recomputes of the same day overlap.** Both have set their open marks. R1 commits, and its normal mark replaces the open one (there is one mark for each day, not one for each writer). A read takes this mark, and sees the rows from before R2's commit. Then R2 commits, and **is killed before its own normal mark**. The saved day has R1's mark, so it counts as current, with the main item from before R2.
  2. **A commit takes over 5 minutes** (for example, a database that hangs). The open mark ends, and a read makes a normal mark and reads the old rows. Then the commit succeeds, and **the process is killed before its normal mark**.
  - **What can be wrong:** only the main item of the pages of that day, and what follows from it (its COD, its groups, and the date since when it has run). Orders and ad spend have their own data. The state can say "Updated", and a snapshot can be saved.
  - **What corrects it:** the age limit at the next open (today after 2 minutes, the last 60 days after 15 minutes). **Days that are final have no age limit:** they are corrected by the next change that marks that day, by a recompute that changes its rows, or by Refresh. (A recompute that finds the same rows marks nothing.) Before this spec, a killed process could leave a day wrong without needing two recomputes or a slow commit: nothing marked the saved days between the commit and its mark.
  - As decided, there are no marks for each writer.

### Parts of a day with different times

The parts of a day (orders with main items, ads, J&T, projection) are read one after the other, and each has its own time. When an update fails halfway, or a page opens during one, some parts are new and others old. The profit can then use new ads with old orders, for example, so it's too high or too low. **In all these cases:**
- at least one part-day is stale, so the state is updating, newer or failed. It's never fresh. The line shows the **oldest** time of the stale days, plus the sentence about profit, and since 334-3, the sentence about mappings if the J&T days really have different ones;
- updating and failed numbers get no id, so **no snapshot can be saved**. Newer ones get one only if all of them belong to one finished update (334-3). A failed load ends an older id on the page too;
- a page that is waiting for its update keeps its old numbers until one complete new answer comes.

"Updated" needs every part-day to have the current proof and to be inside its limit. Even then, ads and orders can be up to their limits apart (15 minutes, or 2 for today), as at 548d702e. Mixed **alias** groups are never added up, also not with this sentence.

### Open transactions, and tests with RefreshDatabase

- **The rule:** `load()` and the fill's steps throw a `LogicException` if a transaction is already open. Nothing is read, marked, saved or asked for, and the caller's transaction stays as it was. item-summary answers 503 (text) before it marks anything, also on Refresh. In MySQL's REPEATABLE READ, such a transaction sees the data as it was at its first read, so old numbers could be saved with new marks. The two-connection test shows this on real MySQL. No code in the app opens one around these reads. The reads' own short transactions aren't affected, because the check comes before them.
- **RefreshDatabase and DatabaseTransactions** keep a transaction open during the whole test. A test that uses them gets a 503 or the exception here, not wrong numbers. **No test in the repository uses either of them** (only a comment in `ExampleTest` names RefreshDatabase). The tests that read these numbers make their tables in a new in-memory database for each test, and new ones must do the same. I didn't add an exception for tests, because then the tests wouldn't run the real rule.

### On a throwaway local MySQL 8.0.42

**Allowed by the rules:** they ban servers, `.env`, downloads and new packages, and this used none of them. As in specs 302, 305 and 306, it was the program that is already installed on this computer. It had its own data folder in the scratchpad and ran on 127.0.0.1:33934 only (never 3306), without a password and with made-up data. Every test file first checked the host, port, database name and data folder. It was stopped with its own `shutdown` command, its data folder was deleted, and nothing listens on that port any more. No command was blocked. Production has 8.4, so this doesn't replace the checks below.

| Test (real MySQL) | Result |
|---|---|
| This branch's classes: WholeAnswer, SameTime, SavedDays, SavedDaysOrder, Fill and SnapshotUpToDate (with the 548d702e fixtures) | 18 + 29 + 24 + 17 + 17 + 9 = **114 tests pass**. SnapshotUpToDate had three failures at first: two showed the json column's changes, and one compared the order of keys. The first two led to `rows_json` |
| Another connection changes orders and main items in the middle of a read, with READ COMMITTED and with REPEATABLE READ as the session's default | Both come from before the change, and the next read has both new ones. The session keeps its own level |
| An open transaction, and another connection adds orders | The open one doesn't see them (the problem), and the read is refused |
| `KILL` of the connection right before its commit ("server has gone away") | The error goes on, both days of the recompute aren't current for 5 minutes, and one read then makes them right |
| A second real process recomputes a day whose rows another connection holds with an uncommitted change (5 times, held for about 2 s) | It waits until that commit, compares with the **committed** rows and marks the day. Its waits: average 1.69 s, maximum 1.70 s, none over 10, 30 or 60 s |
| Another process holds the save lock (`save_wait` 1 s in this test, 10 s by default), 5 times | Average 1.07 s, maximum 1.07 s, none over 10, 30 or 60 s. The result isn't saved or called current |
| Another answer holds the record lock, 5 opens | Average 0.24 s, maximum 0.24 s for the whole open, none over 10, 30 or 60 s. The numbers show without an id |
| Plain `EXPLAIN` of the main-item reads on 3,960 rows | 1 day: `ref` on `dppi_date_page_unique` (60 rows). 7 days: `range` on it (420 rows). 400 days: one pass over the table. app_settings: the unique key |

The times of the opens are in done-when 4. The two-connection tests ran before `rows_json` and the last page changes, which don't touch these reads. The last SnapshotUpToDate run had `rows_json`. These scratch files were never committed. They're gone from the worktree.

## Amendment 334-1, item by item

**Where 334-2 changes something, its section above counts.** The parts of this section that were too strong, or are no longer true, are corrected.

I checked each finding in the code of 70f2c9b6 first. **All of them were right**, so no item is "not needed". Their tests failed on 70f2c9b6 (see done-when 1).

| Item | Now | Tests |
|---|---|---|
| 1. Numbers from different times | Fixed (below) | S-334.7.1 to 7.4: `SameTimeTest` |
| 2. Old days "Updated" for good | Fixed. A day is final only if it had already left the last 60 days **when it was read**. Otherwise it has the 15-minute limit, so it is read once more and is then final | S-334.7.5 |
| 3. /item and /item/photo | Fixed. Two older problems had to be fixed too, or the line could be wrong: an error answer emptied the table without a word or left rows of other dates, and a late answer of an older load could replace a newer one. **03051eb1 still had N1 here** (334-2) | S-334.5.5: `ItemStatusLineTest` (both pages' own code in node) |
| 4. Snapshots | Fixed on both pages and on the server, and replaced by 334-2 (N5) | S-334.5.6: `InstantPageTest`, `ItemStatusLineTest`, `SnapshotUpToDateTest` |
| 5. Background reads | Fixed. 20 minutes of constant changes, before, during and after each run: **one run reads 4 part-days once each, and the next 19 runs read nothing**. The page gets one new answer. Three more asks (an open, a Refresh and a reload) start exactly one update each | S-334.1.8, S-334.5.1 |
| 6. Old tabs | Fixed. The new pages send `saved=1`. Without it, changed days and an old today count as missing, so an old tab's Refresh or load waits for a full read: "Calculating..." on /owner/private (at most 5 s per request, the rest in the background). Since 334-2, an old /item tab gets a 503 without rows until all its days are read (N3, N4). The spec 326 and 332 tests, unchanged except for one part of `SummaryLoadingTest`, also cover this. A reload is still needed (Merge danger) | S-334.1.9 |
| 7. `Updated <time>` | Fixed: the oldest read time among the days that still have a limit, today included. If all are final, the newest | S-334.1.1, 1.3, 1.6 |
| 8. File users | Text only, as asked (Merge danger) | |
| 9. An older cache entry | Fixed. It was worse than reported: if the cache threw an error on that write, the page failed too. Now: the warning is logged, and the older entry is removed. If that fails, the value in app_settings is replaced, so nothing saved counts as current. An entry that **isn't current** is always compared with its file, and the newer one is used. **A process that ends between the two writes is only covered in that case.** If the older entry is still current (the read was only due to age), it isn't compared with its file. It can then show as "Updated" until its own 15 minutes (today: 2) are over, although the newer file is there | S-334.2.4 (three tests) |
| 10. An order on two days | Not changed, as asked. The test shows it (below) | S-334.7.6 |
| 11. The fill's queries | Fixed: 60 s per SELECT, and no new query after 240 s. So the reading of a step takes about 5 minutes at most, plus PHP's own work and the save (its locks: 10 s of waiting, then up to 30 s of writing). The locks last 15 minutes. Reaching a limit keeps nothing and isn't an error. Since 334-2, it no longer ends the run (N7). If the limit can't be set, nothing is read. Other reads aren't changed. The advice to run the fill by hand is back only because it now has these limits | S-334.4.4 |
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
- **Different days, and different parts of one day** (orders with main items, ads, J&T and projection): see "Parts of a day with different times" in the 334-2 section. The page then never says "Updated", it says that profit can be too high or too low, and no snapshot can be saved. To rule this out as well, the results of an update would have to be held back until all are ready. They would take up to twice the space during that time, and overlapping ranges could still differ. **I didn't add this. The amendment accepts this limit with that label.**
- **Between the writers' steps:** the orders are written first, then the main items, then the marks. A day that is read between the first two has new orders and old main items. A full calculation at that moment gives the same, and the mark that follows makes the day be read again after the next open.

### Item 4: snapshots

Replaced by 334-2 (N5, above). In 334-1, the server looked at the range's saved days again when a snapshot was saved. It trusted the page for the rows, it refused valid numbers after a finished update (N2), and with today in the range there were 2 minutes at most to save. **That text was too strong:** it called this check a proof that the saved days are the current ones, but nothing connected the days to the rows that the page sent.

### Item 10: known problem, from before this spec
A projection day knows only the other days that its waybills had **when it was read**. When an order later gets a second day, only the second day is marked. Both days then count the order, until the first day is read again: after 15 minutes for a recent day (at the next open), and for a final day, when it changes or on Refresh. Orders that had both days at the time of the reads are counted once, as they should be. `S-334.7.6` shows one order too many, and that it is right after 15 minutes. When this is fixed, the test must be changed.

How many orders this could affect: read-only check 14 below.

## Evidence per done-when item

### 1. Every case has a passing test; which were red first

**Amendment 334-4, red on d3c9eb2f's app code** (ff1900e0's tests: 35 tests, and all 35 failed there; the first failures):

| Tests | First failure on d3c9eb2f |
|---|---|
| F1: `PageAnswersTest` S-334.8.12, five pages and layouts | After the 202, the old row, its 3 skipped pages and the snapshot id were still there |
| Editors in a row, four layouts (8.14) | With the row gone, the editor still paused the waiting |
| Stock, four layouts (8.14) | The category's text was "Loading…" after the error |
| F2: `HoldAnswerTest` S-334.8.13, four layouts and /item/photo | An unknown HOLD was `0` (the sort test), a sourcing list lost its item, and there were no states or texts. /item/photo made a list from a HTTP 500. **The test of a valid empty list and the real answer only failed because the new state's name wasn't there.** Its HOLD numbers are a guard |
| F5: `PageAnswersTest` S-334.9.11, both pages | Save Snapshot stayed on during the save |
| F6: `SnapshotUpToDateTest` S-334.9.12, three tests | **The two reads of the web request were missing from the list.** The start was the old update's. The range that had ended was still worked on |

- **Changes to these tests after their red commit** (no case was weakened):
  - In the first run on d3c9eb2f, two F6 tests failed in their own setup (a request had already read the first range), and some page tests failed at a name that didn't exist yet. Both were corrected **before** the red commit, so that its failures are the ones above.
  - F6: "no common days" was wrong, because **all ranges have J&T days in common**. Their reads were rightly refused. Now those days are saved first. In the ended update, the test also changed a day that this update hadn't read, and that was rightly refused too. Now only a day that it had read changes.
  - HOLD: the names of the real answer (an empty name and "0" both become "—", so there are 5 items and not 6). The name `__proto__` showed **a mistake in my first code** (`Object.fromEntries`), and it's fixed. The list of items itself also can't hold such names, and couldn't before. So they're now in the list of old problems above, and no longer in the test.
  - /item/photo: it now stops as soon as HOLD fails, not at its next question. The tests of "Calculating…" and of both failing are stricter. The runner also waits for answers after the `pass` step, and gives no cell without an item.
  - Added later, and passing at once: a new-layout line with an unknown HOLD, the warm's second look **under** the lock, the snapshot size, and an older HOLD failure during a newer load of /item/photo.
- **Old tests that 334-4 changes, and why:**
  - `InstantPageTest` S-334.5.2: after a save in a closed window, the load comes by A8's rule (about 0.6 s later).
  - `PageAnswersTest` S-334.8.8 and 8.9, and `ItemStatusLineTest` S-334.5.5: a HOLD answer now needs `ok: true`, and `holdState` replaces `holdLoaded`. The other cases are the same.
  - `ItemPageTest` and `SuppliersGroupTest`: the pinned hashes and the HOLD cell (below).

**Pinned hashes (334-4), and why:**
- **`_table_old.blade.php` in `ItemPageTest`:** `9b91470285d6a322c5b2b1ac29fb9829912071fe` is now `5fe179fe5da72d92cf1e1504caf054edd09c01cf`. HOLD's cell uses `holdText()`, and the two empty texts use `holdEmptyText()` and the stock error. **The test undoes exactly the changes of 334-3 and 334-4, and still gets the hash from before this spec** (`b49b85147ff9ceabe62515237e48072e8fbc1c90`).
- **The eight /item renders in `SuppliersGroupTest`:** all eight changed because of the same texts, the new line for HOLD and stock, and the scripts. With 548d702e's version of **every** changed view in place, **all eight hashes of 548d702e still match**. The HOLD cell that S_19_4 looks for is the new one.
- `SharedPagesBasePinTest` for "/owner/private" already fails on 548d702e (done-when 2).

**Rules broken one at a time, amendment 334-4.** Each ran with only the tests that should catch it. **All 64 are caught.** The first run (on 8a62fea4) caught 63. The other one was an **older** HOLD failure that stops a **newer** load of /item/photo. Its test let it come too late. 4d91b5e3 adds the case, and then I ran that rule and the three other ones of that stop again. The code is the same in both. After each run, I compared every changed file with the one before by its hash: **0 weren't restored.**

| Rules broken | How many | Cases |
|---|---|---|
| F1: the numbers stay; they're cleared before the time limit, or before any answer; an update check clears them too | 4 | 8.12 |
| Editors in a row: they count without their row, or never | 2 | 8.14 |
| F2, what counts: the HTTP status, `ok`, the list, the items, the name's type, an empty name, the number's type, half a piece, below 0; an unreadable answer or a network error is empty; a valid empty list is refused | 12 | 8.13 |
| F2 on /item: late answers; a failure is loaded, or stays loading; the old HOLD stays after it, or on other dates; it's lost while the same dates load; a retry stays failed; unknown is 0; the sourcing list (both ways); cells with 0 (failed and loading); an endless list; no line or button; the copies (three ways); both new layouts hide it; the column and both badges show 0 | 23 | 8.13, 8.8 |
| F2 on /item/photo: HOLD's failure is ignored; it asks on; it replaces the first error; an older one stops a newer load | 4 | 8.13 |
| Stock: the old error stays; nothing urgent; the category loads for ever (two layouts); only in a tooltip | 5 | 8.14 |
| F5: not counted, or never ended, on each page; Save stays on; the reload doesn't wait for a change, or for a note; closing loads during another save (each page); no reload after a change | 10 | 9.11, 5.8 |
| F6: the copy is used; it's read before the lock; a range that's gone is used; only the reads are new, with the old key and start | 4 | 9.12 |

**Amendment 334-3, red on fb215763's app code** (5f8d24bb's tests; the first failure of each):

| Tests | First failure on fb215763 |
|---|---|
| `PageAnswersTest`, all 28 (A1, A3, A7, A8, A9) | HOLD items with zeros, totals, counts and skipped pages of other dates, the copy buttons, and HOLD 0 before HOLD had come. Slow requests didn't count for the 5 minutes. An answer from before a note replaced it, and the id stayed. The empty parts and mappings weren't named. "No data" in the old layout, and photo lists after errors |
| `SnapshotUpToDateTest` S-334.9.7 and 9.4 (A2) | newer answers had no id, and their snapshots had no words |
| `SavedDaysTest` S-334.1.10 and 1.11 (A5, A7) | there was no `mixed_mappings` or `empty`, and the time covered the empty part |
| `OwnerPrivateFillTest` S-334.4.6 (A10) | 24 hours, and the run went on after two days |

- **Passed on fb215763, as guards:** the Node hash tests (S-334.9.10, both precisions), the alias changes between reads and after the last check (8.10), /item's 29, 60 and 62 days (8.11), and the A2 tests that only refuse (no newer answer had an id there).
- **Red after the first code, then fixed:** reads after an update is over, and those for old tabs (730d5a3e); a read from before the start (fba25292). See the 334-3 section.
- **Changes to these tests after their red commit** (no case was weakened): the A2 tests expect other counts (the `before` part, and one fill of the test data for each test); the node runner keeps the page's 1 s clock and its other timers apart, and can clear one that is already over; the broken J&T file has the new field. 44d4bebc adds five cases that the rule breaks below asked for, and the 15-minute limit of an update.
- **Old tests that 334-3 changes, and why:**
  - `InstantPageTest` S-334.5.1 and 5.6, and `ItemStatusLineTest` S-334.5.5, 5.6, 5.7, 8.6 and 8.7: the new texts. The 5 minutes now include the time of the requests, so nothing new starts at 5 minutes.
  - `ItemStatusLineTest` S-334.9.6: its test of the old way (a save loads first) is replaced by S-334.5.8. Its shared helpers are now in `ItemPagesTestCase`.
  - `SnapshotUpToDateTest` S-334.9.4 and 9.5: a newer answer of one update has an id. A range where something else changed has none. The reasons have new texts.
  - `OwnerPrivateFillTest` S-334.4.6: 23 hours, and a run ends after two such days.
  - `DayFilesTest`: a J&T file has `mp`, and one without it is broken.
  - `ItemPageTest` (the old table's pinned hash) and `SuppliersGroupTest` (the eight renders, and the HOLD cell of S_19_4, which now shows "…" until HOLD has come): see below.

**Pinned hashes (334-3), and why:**
- **`_table_old.blade.php` in `ItemPageTest`:** `b49b85147ff9ceabe62515237e48072e8fbc1c90` is now `9b91470285d6a322c5b2b1ac29fb9829912071fe`. The only differences are: "No data" doesn't show after a load error (A9), it and the other empty text need `hasNumbers()`, and HOLD shows "…" until it has come (A1). **The test undoes exactly these and then gets the old hash**, so anything else that changes still fails it.
- **The eight /item renders in `SuppliersGroupTest`:** the same changes in the four tables, and the new script. With 548d702e's version of **every** view that this branch changes (index, the four tables, `_agg_cells` and `owner/_claude_action_modal_js`), **all eight hashes of 548d702e still matched**, so nothing else has changed them.
- `SharedPagesBasePinTest` for "/owner/private" already fails on 548d702e, so it can't show anything here (below).

**Rules broken one at a time, amendment 334-3.** Each ran with only the tests that should catch it. **73 of 74 are caught.** The other one makes no difference: without the check that a J&T file has `mp`, PHP's error for the missing field makes the file count as broken anyway. The first run (on 730d5a3e) caught 65 of 73. After that, five tests were added or made stricter, one condition that could never make a difference was removed, and I ran the affected ones again. **All 23 for A2 ran again on fba25292**, also the new one for the start. After each run, I compared the hash of every changed file with the one before: **0 weren't restored.**

| Rules broken | Cases |
|---|---|
| A1: items before the complete answer; the range isn't compared; the rows, skipped pages or HOLD of other dates stay; the same dates lose their HOLD; either copy before everything is there; "No items" before the answer; HOLD 0 before it comes | 8.8 |
| A2: every newer answer, or none, gets an id; a changed day from before the start; a current day of another read; old groups; different mappings; a failed part; the age limit; the reads of others; an update that was already over; the page's id as the start; the start is always now; a key used twice; the first run's reads are lost; **a read from before the start**; old tabs join; a calculation isn't kept; a long update; the oldest time; the words, also on the snapshot page; "Load again" | 9.7, 9.8 |
| A3: requests don't count; hidden time, open windows or a whole sleep count; a late 202 goes on (both kinds of waiting); a new question after the limit; progress doesn't start the time again; the clock goes on after leaving; /item/photo counts nothing, or hidden time | 8.9, 5.1 |
| A5, A7: always or never named; only looked at before the query; the file loses it; the empty parts aren't named; the time covers them; the page doesn't say one of them | 1.10, 1.11, 3.2, 5.9 |
| A8: an earlier answer counts; the id stays; no new load; an unclear save changes nothing; a refused one loads again; a snapshot during a save or before the new load; rows replaced under a window; a load during another save; the Claude and CEO notes or an edit window (both pages) don't do it; changed rows are sent | 5.8 |
| A9, A10, H: "No data" in the old layout; a photo list after an error or without rows; a skip of a whole day; the run goes on after two; keys not sorted; the hash without PHP's JSON | 8.6, 8.7, 4.6, 9.2, 9.10 |

**Amendment 334-2, red on 03051eb1's app code** (f3850637's tests; the first failure of each):

| Tests | First failure on 03051eb1 |
|---|---|
| `WholeAnswerTest`: 16 of 16 fail | **N1:** without async, the longer range gave 200 with part of the totals (ad spend 1,859.50 instead of 24,109). With async, the 202 said `fresh`. Old groups became empty columns when the projection couldn't be read. **N3:** the three changed days were missing, and an unsaved day had no ad spend. **N4:** the second request read too, and requests without async had no time limit. **N2:** the old id. **Open transaction:** 200 |
| `SnapshotUpToDateTest`: 8 of 8 | no id or record, and no such messages. Valid numbers were refused (422) after newer orders and after an update |
| `SameTimeTest` S-334.7.7 and 7.4: 3 of 4 | nothing was marked after the lost commit, and there were no open marks. A rolled-back recompute passed at once (a guard) |
| `OwnerPrivateFillTest` S-334.4.6: 3 of 3 | the run ended at the first limit (39 read, 112 left). "Without a limit there is no read" was already there |
| `ItemStatusLineTest`: 16 of 16 | no async on /item and /item/photo, no "Calculating", limit, sentence, id or follow-up, HOLD items with zeros, and a photo list from missing days |

- **Changes to these tests after their red commit** (no case was weakened): the comparison where today keeps changing is calculated before the changes begin, and today's reads now take longer than all the time there is (one rule break below wasn't seen before this); the number of part-days (151 for a fill from nothing, 153 with today as an extra day); a hook of one fill test now runs before the read's transaction, because the real second process has its own connection; after an unknown commit, the days also stay not current for 5 minutes; a 503 or 504 on /item/photo; a record that another one doesn't extend; the exact stored rows; a request that starts no read after its time; large whole numbers; the note message after a failed load (red first, then fixed). One case no longer includes /item's old layout: its table file is pinned byte for byte, so I put it back (adf6ed5a).
- **Old tests that 334-2 changes, and why:**
  - `SummaryLoadingTest` S-326.3.1 (last part) and `SavedDaysTest` S-334.5.4 and 1.9: requests without async now have the same time limit. They give a 503 without rows while a day is missing.
  - `SnapshotUpToDateTest`, and S-334.5.6 of both page tests: the id and record replace the page's `state` and `since` (N5).
  - `InstantPageTest` S-334.5.4 and `ItemStatusLineTest` S-334.5.5: /item and /item/photo now send async, and /item follows its update itself.
  - `OwnerPrivateFillTest` S-334.4.4: a limit no longer ends the run (N7). S-334.4.2: see the hook above.
  - `SameTimeTest` S-334.7.4: during the transaction, the mark is an open one instead of the old one (N6). S-334.7.2: the time is set to 0 only after the first answer.
  - `InstantSpeedTest`: the first calculation in one request needs a longer time limit, because the normal one is 5 s.
  - `SavedDaysTestCase::fullCompute()` gets 600 s for its one request.
  - `SuppliersGroupTest`: the eight pinned /item renders. With all four /item views of 548d702e that this branch changes, all eight old hashes still matched. For adf6ed5a, only the four `old.*` ones changed.

**Rules broken one at a time, amendment 334-2.** Each ran with only the tests that should catch it. **All 59 are caught.** Four weren't at first. Three got better tests. For the other one, whole numbers in the hash, PHP's JSON already makes them the same, so I removed that rule and tested the one next to it (sorting keys) instead.

| Rules broken | Cases |
|---|---|
| N1: rows without async while a day is missing; days that become missing aren't read; old groups become empty columns; the 503 is JSON; a 202 says fresh | 8.1, 8.3, 9.4 |
| N2: a fresh answer has the asked id; "newer" has a new one | 8.4 |
| N3: days read here can be missing; today is cut by the time; today is read first | 8.2 |
| N4: no range lock; no time limit | 8.3 |
| An open transaction: allowed; the request still marks and asks | 8.5 |
| N5: rows, or range and filters, not compared; the record isn't the user's; it doesn't end; no limit of five; rows from the middleware; the browser's time is kept; keys not sorted; updating answers, other roles and old tabs get an id; the snapshot page doesn't show the time | 9.1 to 9.4 |
| N6: no mark, a normal mark, or only the changed days after an unknown commit; no open mark, or one for every day, before the commit; an open mark proves something, never ends, or ends at once | 7.7, 7.4 |
| N7: not one day at a time, and no skip in the run (in both, the broken rule ran forever until my 60 s limit ended it); no skip in the cache; a skip of 10 days; the last line says that every day has numbers | 4.6 |
| Pages: the limit counts from the answer; "Updated" or the snapshot never ends; a kept page shows the old "Updated"; the timer goes on after leaving; the sentence only while updating; the rows on the screen are sent (both pages); a saved note is left out; an id stays after a failed load; "Calculating…" never stops, or asks in a hidden tab; Refresh works meanwhile; the update isn't followed; rows are replaced under /item's editor; HOLD items with zeros; /item/photo makes a list after a 503 or an error while days are missing, asks in a hidden tab, or never stops | 5.7, 8.6, 8.7, 9.6 |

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

The full suite was not run (as asked). Targeted runs, one job at a time, with Herd PHP 8.4.16 (`serialize_precision` -1), Node 24.13.1 and SQLite, all on **4d91b5e3** (334-4), the last commit that changes code or tests:

| Run | Tests | Assertions | Result |
|---|---|---|---|
| tests/Feature/OwnerPrivate | 530 | 7,987 | 1 failure, also on 548d702e |
| tests/Feature/Item | 449 | 10,735 | 1 failure, also on 548d702e; 1 skipped (below) |
| tests/Feature/RtsProjection | 57 | 357 | pass |
| tests/Feature/SummaryOverall | 18 | 840 | pass |
| tests/Feature/AdsDailyOutput | 21 | 576 | pass |
| tests/Feature/ItemTypes | 9 | 34 | pass |
| tests/Feature/OrderEncode (LiveOrder) | 1,456 | 5,076 | pass |
| the same 14 other files (Botcake 2, Chatblast 5, Jnt 1, MetaAds 2, NightRun 3, StaffActivity 1) | 195 | 2,086 | pass |

- **0 skipped Node tests.** PHPUnit listed every skipped test with its reason (`--display-skipped`). The only one is `ReturnedQueryPerfTest` in the Item folder: "perf only: set PERF_220=1 and every PERF_DB_*". It's also skipped on 548d702e. No reason names Node. **This counts for these runs only.** The full run for the release needs the same on the live web's PHP version and precision (see "The full run and Node").
- **New in 334-4:** `HoldAnswerTest` (17), and more in `PageAnswersTest` (now 43) and `SnapshotUpToDateTest` (now 30).
- **Not run again in 334-4:** the full speed test (S-334.6.1 runs here with its normal small data), the 10-of-10 comparison and MySQL (why: the 334-4 section). Their last results are from 334-3: the speed test on fba25292 (SQLite) and 0bece45d (MySQL), the comparison on 730d5a3e, and the six classes on 0bece45d (MySQL). **They are about those commits, not 4d91b5e3.**
- `SummaryDaysTest`, `WarmOnlyWhenAskedTest`, `JntDateFirstTest` and `JntSenderIndexTest` are exactly as at 548d702e. `SummaryLoadingTest` is too, apart from the part named above.

**The two failures, compared with 548d702e again for 334-4.** I used a temporary worktree in this folder's ignored `storage/framework/testing`, with its own copy of `vendor`, so it ran 548d702e's code. It's removed. Both fail there in the same way:
- `ItemTableFitScriptTest::test_every_catalog_column_id_...`: "actual size 0 matches expected size 45" on both.
- `SharedPagesBasePinTest::test_S_42_4_...` with "/owner/private": the expected hash is `cb5ad1ee...` on both. The actual one is `0e827bb9...` on 548d702e and `7f6ae70d...` here (it was `a3a83b88...` in 334-3). **It compares a hash of the whole page, so while it already fails on 548d702e, it can't show what this branch changed on /owner/private.**

### 3. The spec 326 fixtures

- `JntDateFirstTest` S-332.2.4 (byte for byte against the ten files) and all spec 326 tests pass. No fixture file changed. `normal()` in `SummaryDaysTestCase` leaves out `update`.
- A stricter one-time check, outside the repository: the raw item-summary answers of the ten scenarios on 548d702e, compared with **730d5a3e** (334-3), and with f5410d3e and 1ffab1b7 earlier. Only `cached_at`, `_cache` and `update` were cut out, so full precision, key order and row order were kept. The old results of the branch were deleted first. They are again **byte for byte identical, 10 of 10, in each of three ways** (334-4 doesn't change any code that builds rows, so it wasn't run again; after 730d5a3e, only tests, a condition in the page's script, two comments and the list of an update's reads changed, and none of them builds rows):
  - a first calculation;
  - saved before the change, then Refresh, the warm and a fresh open (with `saved=1`);
  - the same, with all rows from the files (the main items before the range too).

### 4. Speed, calls, files and states

**Speed** (S-334.6.1 with `OWNER_PRIVATE_334_SPEED=full`), measured again for 334-3. The data: 60 pages, 491,040 macro_output rows, 368,280 from_jnts and 3,960 ads (spec 326 used 60 pages, 473,360, 365,696 and 3,960). A cache in memory that packs and unpacks every value. The full first calculation of 30 days in one request, only for the test, with a longer time limit, took 7.42 s on MySQL and 8.38 s on SQLite. This computer also had other work to do, so the times can vary. **MySQL 8.0.42** (local, throwaway, 1 GB buffer pool) ran on 0bece45d, and **SQLite** on fba25292. These three are opens of 30 days:

| Open | Database | Average | Maximum | How many | Over 10 s | Over 30 s | Over 60 s | Heavy queries |
|---|---|---|---|---|---|---|---|---|
| fresh, from the cache | MySQL | 0.301 s | 0.372 s | 20 | 0 | 0 | 0 | 0 |
| | SQLite | 0.276 s | 0.367 s | 20 | 0 | 0 | 0 | 0 |
| changed ("Updating..."), from the cache | MySQL | 0.346 s | 0.362 s | 20 | 0 | 0 | 0 | 0 |
| | SQLite | 0.328 s | 0.384 s | 20 | 0 | 0 | 0 | 0 |
| cache emptied before each run, from the files | MySQL | 0.622 s | 0.663 s | 20 | 0 | 0 | 0 | 0 |
| | SQLite | 0.574 s | 0.636 s | 20 | 0 | 0 | 0 | 0 |

**Opens that wait.** All three pages ask with the same request: 5 s of reading, then again after 3 s. Here the page works on its own, without the warm. "Until the numbers show" includes the pauses. After each open, every number equalled a full calculation. **Each row is for exactly the range that it names.** /item's default range has 29 to 62 days, so only the 62-day row is its longest first open:

| Open | Database | Until the numbers show: average | Maximum | Opens | Over 10 s | Over 30 s | Over 60 s | One request: average | Maximum | Requests | Over 10 s | Over 30 s | Over 60 s |
|---|---|---|---|---|---|---|---|---|---|---|---|---|---|
| the first open of **30 days** (/owner/private), with nothing saved | MySQL | 10.2 s | 10.3 s | 5 | 4 | 0 | 0 | 3.6 s | 5.2 s | 10 | 0 | 0 | 0 |
| | SQLite | 11.7 s | 12.1 s | 5 | 5 | 0 | 0 | 4.4 s | 5.3 s | 10 | 0 | 0 | 0 |
| the first open of **62 days** (/item's longest default range), with nothing saved | MySQL | 19.1 s | 19.6 s | 5 | 5 | 0 | 0 | 4.4 s | 5.3 s | 15 | 0 | 0 | 0 |
| | SQLite | 26.7 s | 27.4 s | 5 | 5 | 0 | 0 | 4.4 s | 5.4 s | 20 | 0 | 0 | 0 |
| after an alias change of three main items, with a new last day (31 days) | MySQL | 9.4 s | 9.6 s | 5 | 0 | 0 | 0 | 3.2 s | 5.4 s | 10 | 0 | 0 | 0 |
| | SQLite | 11.4 s | 12.1 s | 5 | 5 | 0 | 0 | 4.2 s | 5.5 s | 10 | 0 | 0 | 0 |

**The longest single request** of these opens took 5.4 s on MySQL and 5.5 s on SQLite. With two ranges at once on MySQL, it took 6.2 s (see the 334-3 section).

The time to a real Redis or database cache isn't included. A changed open also looks at the first line of each changed day's file. With a fresh answer (or a newer one that can be saved, which also needs one cache read for its update's list), a CEO's page also costs one hash of its rows, one cache lock, one cache read and one write. They're in these times.

**The light read of `before`** (the first open with a new first day, or when it changed): 0.203 s on average, at most 0.224 s, 10 runs, none over 10, 30 or 60 s, with an empty cache. The scratch data was 68,100 main-item rows (150 pages, 454 days). Their prices changed almost every day, which is the worst case, so the saved part was 1.2 MB.

**Calls for the saved days in one 30-day open** (S-334.6.2, the same for 3 and 40 pages). The page's other reads are as before and not in this table.

| Open | Cache reads | Cache writes | Locks | File reads |
|---|---|---|---|---|
| fresh, from the cache (plus the snapshot record for a CEO: 1 read, 1 write and 1 lock) | 2 (all the marks, failures and the counter in one, about 700 short keys; all 151 entries in the other) | 0 | 0 | 0 |
| changed or old (every day, the most there can be) | 2, and 1 for the list of ranges | 1 (the list) | 1 (the list) | 151, the first line only |
| from the files | 3 | 1 | 1 | 151 |

- A page's later question while it waits makes the same calls as a changed open. Once its update is over, it asks for nothing more.
- The first open with a new first day also reads and saves `before`.
- Since 334-3, each run of J&T days that is read makes one more of these light looks at the mappings, right after its query. An open without reads doesn't.
- Each open also makes three light queries for the check: one app_settings key and the aliases (the old answer read them too), and the mapping fingerprint, as before. On the other hand, the streak's query for each page (60 in this data) is gone, as are two other main-item queries.
- The other locks, tickets and saves only happen when a day is read. Refresh also writes its marks, in one call for each of the five parts. Saving a snapshot reads only its record and asks for nothing.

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
| Fresh: every part-day is saved, its proof is the current one and it isn't too old | The numbers, `Updated <oldest time of the days with a limit, or the newest if all are final>`. After the first limit: `Numbers as of <time>. They may have changed since.` with "Load again", without a request. Snapshots for 10 minutes, and "Load again" after that | Nothing heavy, nothing asked for |
| A main-item commit is going on, its result is unknown, or its process was killed (an open mark) | As "changed" | As "changed". In the first 5 minutes after an unknown commit or a killed process, the days that are read don't become current |
| Old: today or later over 120 s; a past day over 15 min, unless it had already left the last 60 days when it was read | The saved numbers at once, `Updating... numbers as of <oldest time of these days>` | The update's days, once each, by the warm (it starts within about a minute) |
| Changed: a writer's mark, touchAll, a mapping change (J&T), an alias that groups a saved name differently, Refresh, a lost mark, or a refused mark (every saved day) | The same. If the J&T days really have different mappings, also the sentence about them | The same |
| A main item changed before the range | The same, if the first date could change | Only `before` (light), once, by the warm |
| The cache lost, the files there | The files' numbers, as above. A file whose marks are still current counts as fresh | Every day whose marks were lost, and any that are old |
| Changed (again) after the update began | One complete new answer: `Numbers as of <oldest time>. Newer changes came afterwards.` with "Load again". The page stops asking. It can be saved if all its numbers belong to that update | **Nothing more**, until the next open, "Load again", Refresh or save |
| A load finds a day that was never computed (without a cache entry or file), also today, **and also when this range's numbers were on the screen (they are cleared, 334-4 F1)**; or days with old and new alias groups, **also when a read of a new day causes it** | `Calculating… (N% ready)`, no rows, no status line. Without async: 503 in text, no rows | Those days for up to 5 s (plus the run it has begun) if no one else is reading the range, and then the warm. After that, its update goes on as the same one |
| `before` not saved yet (a new first day) | As above for the other days | One light read, on the request |
| The update failed (a read failed, a request failed, or no progress for 5 minutes of visible time) | The numbers stay, `Could not update. Numbers as of <time>.` with "Try again" | The warm tries the same update again each minute, up to 10 minutes after the last ask. "Try again" is a normal open |
| J&T or projection failed, and one of its days never had numbers | All its columns are empty ("—"). `Could not update. J&T numbers are unavailable.` and/or `Projected RTS and Mira profit are unavailable.`, then `Other numbers as of <time>.` with "Try again". If complete numbers are already on the screen and updating, they stay | The warm, as above |
| Orders, ads or `before` failed, and there is nothing saved | The first load: the error row with "Try again", as before. If the same range's numbers are on the screen, they stay with the failed text. Nothing of another range shows | The next open, as before |
| A range with no orders | "No data for selected date.", as before, and the status line | As above |
| A tab from before the release | As before this spec, but within the time limit: "Calculating…" on /owner/private, and a 503 that it can't read on /item, until every changed day and an old today are read. A day that its own request read counts, also if it changed meanwhile | These days: past ones first, today last. The warm helps |
| A transaction is open (no code does this) | 503 in text | Nothing |

**Updating, newer and failed** also show "Profit can be too high or too low until the update is complete." **/item** does all of the above with the same script. Its line also says `Calculating… (N% ready)` and `Could not load the numbers.` **/item/photo** has no list without complete rows, and it shows its note unless the state is fresh.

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
  - If an import dies before it sets its marks, its days are only found by their age, as before. A recompute of the main items has open marks since 334-2, with the two known limits in N6.
  - A read request that is killed can hold its range for up to 15 minutes (334-3, "The range lock"). A cache that evicts locks can end one early. Then two reads can run at the same time, which is slower, but the order of results above still decides.

### 6. Stories and diff

qa/stories.md has `## Slice 334 – Owner private instant` (68 cases). `git diff 548d702e..4d91b5e3 --stat` (after that, only this file, the stories and the preview changed):

```
 app/Console/Commands/OwnerPrivateFill.php          |   94 ++
 app/Console/Commands/OwnerPrivateWarm.php          |    4 +-
 app/Http/Controllers/OwnerPrivateController.php    |  189 ++-
 .../OwnerPrivateSnapshotsController.php            |   36 +-
 app/Services/DailyPrimaryItemService.php           |   45 +-
 app/Services/ItemAliasResolver.php                 |   48 +-
 app/Services/OrderEncode/LiveOrder.php             |   10 +-
 app/Services/OwnerPrivate/DayFiles.php             |  250 ++++
 app/Services/OwnerPrivate/QueryLimit.php           |  109 ++
 app/Services/OwnerPrivate/QuietCheck.php           |   49 +
 app/Services/OwnerPrivate/SnapshotRecords.php      |  101 ++
 app/Services/OwnerPrivate/SummaryDays.php          | 1351 +++++++++++++++++--
 app/Services/RtsProjection.php                     |   10 +-
 config/owner_private.php                           |   39 +-
 docs/specs/334-owner-private-instant.md            |   82 ++
 docs/specs/334-owner-private-instant.result.md     | 1384 ++++++++++++++++++++
 docs/specs/334-preview.html                        |  176 +++
 phpunit.xml                                        |    3 +
 qa/stories.md                                      |  108 +-
 resources/views/item/_agg_cells.blade.php          |    2 +-
 resources/views/item/_hold_js.blade.php            |   16 +
 resources/views/item/_table_old.blade.php          |   12 +-
 resources/views/item/_table_order.blade.php        |   16 +-
 resources/views/item/_table_sales.blade.php        |   14 +-
 resources/views/item/_table_suppliers.blade.php    |   12 +-
 resources/views/item/index.blade.php               |  152 ++-
 resources/views/item/photo.blade.php               |   87 +-
 .../views/owner/_claude_action_modal_js.blade.php  |   22 +-
 resources/views/owner/_summary_load_js.blade.php   |  324 +++++
 resources/views/owner/_waiting_clock_js.blade.php  |   25 +
 .../views/owner/private-snapshot-show.blade.php    |    4 +
 resources/views/owner/private.blade.php            |  148 +--
 routes/console.php                                 |   12 +
 tests/Feature/Item/HoldAnswerTest.php              |  288 ++++
 tests/Feature/Item/ItemPageTest.php                |   15 +-
 tests/Feature/Item/ItemPagesTestCase.php           |   93 ++
 tests/Feature/Item/ItemStatusLineTest.php          |  275 ++++
 tests/Feature/Item/PageAnswersTest.php             |  621 +++++++++
 tests/Feature/Item/SuppliersGroupTest.php          |   20 +-
 tests/Feature/OwnerPrivate/DayFilesTest.php        |  336 +++++
 tests/Feature/OwnerPrivate/InstantPageTest.php     |  429 ++++++
 tests/Feature/OwnerPrivate/InstantSpeedTest.php    |  243 ++++
 .../Feature/OwnerPrivate/OwnerPrivateFillTest.php  |  535 ++++++++
 tests/Feature/OwnerPrivate/SameTimeTest.php        |  576 ++++++++
 tests/Feature/OwnerPrivate/SavedDaysOrderTest.php  |  402 ++++++
 tests/Feature/OwnerPrivate/SavedDaysTest.php       |  659 ++++++++++
 tests/Feature/OwnerPrivate/SavedDaysTestCase.php   |  150 +++
 .../Feature/OwnerPrivate/SnapshotUpToDateTest.php  | 1010 ++++++++++++++
 tests/Feature/OwnerPrivate/SummaryDaysTestCase.php |    4 +-
 tests/Feature/OwnerPrivate/SummaryLoadingTest.php  |    6 +-
 tests/Feature/OwnerPrivate/WholeAnswerTest.php     |  442 +++++++
 tests/js/private-load.cjs                          |  223 +++-
 52 files changed, 10784 insertions(+), 477 deletions(-)
```

No migration, table, package, route or permission. The only changes outside the app code, tests and docs are in phpunit.xml (files and fill are off in tests).

### 7. Preview

docs/specs/334-preview.html shows the states of /owner/private (with "Newer changes came afterwards" with and without Save Snapshot, HOLD and stock that couldn't be loaded, a change that is being saved, the empty parts, the sentences about profit and mappings, and Save Snapshot with its time or reason), the lines of /item and the notes of /item/photo, with made-up numbers. It has no script, link or address to load anything from. **I haven't checked it by eye:** the browser pane's tools can't look at local files.

### 8. Pushed

To origin/feat/334-owner-private-instant. The final commit is the one that adds this result; its hash is in the report.

### The final SQL

**Amendment 334-4 adds and changes no SQL.** The warm reads its list once more from the cache for each range. "Load HOLD again" is the same request that each load already makes (`/item/data`, unchanged).

**Amendment 334-3 adds and changes no SQL.** One query runs once more: the look at `page_sender_mappings` (below), right after each run of J&T days that is read. The list of an update's reads is only in the cache: one `Cache::add` and one write when an update ends (and the list of ranges, when it takes several runs), and one cache read for each newer answer of a CEO. The A5 and A2 conditions add no reads of heavy tables.

**Amendment 334-2 adds and changes no query either.** A saved snapshot no longer reads the days. What changed is who reads how much at once: requests without async now use the page's runs (up to 7 days, the projection 1 day) instead of runs of up to 31 days. The fill can also read one day at a time.

The four heavy queries (orders, ads, J&T and projection) are **unchanged**, including their values and how many days each one reads for the page and the warm. The fill uses the same queries for at most 3 days (projection: 1 day). The orders query now runs in a transaction, and the fill's queries do too. These are the new or changed queries, with MySQL's quotes:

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

-- Same SQL as before: 1 per check of the marks that includes J&T (before: once per request), and since 334-3 also 1 right after each J&T read.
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

- **New:** slice 334, S-334.1.1 to S-334.9.13 (there is no S-334.9.9).
- **Amendment 334-4:** new are S-334.8.12 (F1), 8.13 (F2), 8.14 (editors in a row, and stock), 9.11 (F5), 9.12 (F6) and 9.13 (the size of a snapshot). Changed are 5.2, 5.8, 8.6, 8.7, 8.8 and 9.7. Which old tests changed, and why: done-when 1.
- **Amendment 334-3:** new are S-334.1.10, 1.11, 5.8, 5.9, 8.8 to 8.11, 9.7, 9.8 and 9.10. Changed are 3.2, 4.6, 5.1, 5.5 to 5.7, 6.1, 8.6, 8.7 and 9.4 to 9.6. Which old tests changed, and why: done-when 1.
- **Amendment 334-2:** new are S-334.4.6, 5.7, 7.7, 8.1 to 8.7 and 9.1 to 9.6. Changed are 1.9, 4.2, 4.4, 5.3 to 5.6, 6.1 and 7.4, and S-326.3.1 (a caller without async). Which old tests changed, and why: done-when 1.
- **S-326.1.2, S-326.1.4 and S-332.1.3:** the first version had changed their tests. The amendment brings back the present behaviour for requests without `saved=1`, so **SummaryDaysTest and WarmOnlyWhenAskedTest are again exactly as at 548d702e** and pass. Their rows have their old text, with a note.
- **Changed slice 334 rows:** 1.2, 1.3, 1.6, 2.2, 2.3, 3.1, 3.2, 5.1, 5.4 and 6.2 (times, "newer", 151 part-days, main items and aliases in the files, and the first lines of the files). **New:** 1.8, 1.9, 2.4, 4.4, 4.5, 5.5, 5.6 and 7.1 to 7.6.
- **`SummaryDaysTestCase::normal()`** also leaves out the new `update` field.
- **`SuppliersGroupTest`:** all eight pinned /item renders are updated, with the reason in its comment. With 548d702e's /item views in place (with 334-2: index, and the order, sales and suppliers tables), all eight old hashes still matched, so these views and the shared script are the only cause.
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

### Amendment 334-3 (word for word)

Amendment 334-3 to fb215763b3dc00e9f9dd0e1bde050c3b3d29dc90. The third independent review found no blocker, and no server path that sends partial totals. Fix the points below in C:\mira\mira\projects\likha-wt334. Save this message word for word beside the earlier amendments. All earlier rules apply: no servers, no .env, push only your own branch, and no attribution lines. If a permission check denies a command, stop that part and report its exact text; never get the same result another way. Check each finding in the code first, and tell me if one is wrong. Write the failing tests first. (JS = owner/_summary_load_js.blade.php.)

| # | Finding | Decision |
|---|---|---|
| A1 | While /item's first request, a retry or a date change is waiting, HOLD items can show 0 orders and 0 ad spend (index:3120, 3238; `_table_order`:54; `_table_sales`:66). JS clears `loadError` at the start, and `calculating` is set only when a 202 arrives. | Never show HOLD items, totals or zeros until a complete answer for **the shown range** has arrived. The reviewer suggests `this.shownQs !== this.rangeQs() \|\| this.calculating \|\| this.loadError` in `itemGroups()`. Check every other total, tile, tab, count, empty text, chart and export that can use empty rows, on both pages and both /item layouts. A complete answer with no rows still shows HOLD items. During a load for the same range, complete rows that are already on screen stay. Test while the first request, a retry and a date change are waiting, with HOLD loaded first and last. |
| A2 | `newer` gives no snapshot id, so saving can keep failing in busy hours. Changes to past days during Refresh also cause this. | A `newer` answer may be saved **only if all of these are true on the server**: it's the final answer of a completed update; nothing is missing or failed, and no old alias groups are used; **every changed part-day was read by this update** (its ticket is above the update's ticket); and no part-day is past its age limit. It then gets the same record, user/range/filter/row checks and 10-minute limit as a fresh answer. The snapshot stores and shows its oldest time and the words `Newer changes came afterwards`. On the page, the state stays `newer`, never "Updated", with its profit sentence. Every other `newer` answer still has no id. Add **Load again** (the light load) to the `newer` line, and don't send staff to the full Refresh first. Test a change to an unread day (refused), to a day this update read (allowed), in a second update, after the age limit, with mixed aliases, and after a failed part; also a busy day with constant orders, where Save must become available after each completed update. Count the heavy reads too. Find any other way in which rows from different updates or parts could be saved together, and refuse it. |
| A3 | The 5-minute no-progress stop counts only the waits, so slow requests can keep it going for much longer. | Count real visible time since the last progress, including requests. Pause it while the tab is hidden or an edit window is open. Apply it to all three pages. A request already in flight may finish normally, but no new one starts after the limit. Test slow replies. |
| A4 | A killed web request can leave its 900 s range lock, and that range then can't be read. | Don't shorten the lock without proof. Add the effective PHP-FPM and web server limits to the read-only checks, and explain the safe choices. If the code can release a lock left by a process that's proven dead, describe that option but don't build it. |
| A5 | While an update runs or after it fails, J&T days can use old and new sender mappings. | Keep the present reads. The labels must say it clearly: while this is possible, show `J&T numbers may mix old and new page mappings until the update is complete.` Show this only when the fingerprints actually differ. It never shows as "Updated" and can't be saved. |
| A6 | With two overlapping recomputes and a crash, or a commit slower than 5 minutes followed by a crash, a wrong main item can remain. | Correct the result's claim and list this as a known limit, with the limits that correct it. Don't add separate marks for each writer. |
| A7 | If a J&T or projection read fails, rows correctly go out with that whole part null, but the message doesn't say what's missing. | Keep the exception. The answer lists its empty parts from a fixed list. The page says `J&T numbers are unavailable` or `Projected RTS and Mira profit are unavailable` and shows "—", never 0. The time shown must not seem to cover that part. |
| A8 | A reply built before a note was saved can replace the new note, and a snapshot can then be saved without it. | After any note save or delete, ignore answers to requests that started before it finished, then load again. This also covers a save whose result is unknown. A snapshot needs an answer from a request that started afterwards. Test replies in every order, for a normal load and for the final answer of an update. |
| A9 | After a failed load, the old /item layout still says "No data". On /item/photo, an error on the first request can make a list from HOLD items alone. | Add the load-error check and update the pinned hash, with a test for the message. /item/photo makes no list after **any** answer without complete rows; it shows the error and asks for a reload. |
| A10 | A day skipped for 24 hours after it fails at 03:16 also misses the next 03:15 run. | Expire the skip after **23 hours**. Stop the run after two one-day timeouts, and report how many days are left. The fill stays off. |
| H | The exact-row hash was tested only with PHP's own JSON, and the rule that made `-0.0` and `1.0e15` match was removed in 739b4e57. | Add a test where **PHP encodes the rows with the same response options the app uses, and Node parses, stringifies and returns them to the real save route.** Include `-0.0`, `1.0e15`, very small and very long decimals, whole floats, large integers, notes with emoji, quotes, line breaks and Unicode separators, null, and key order. If a value the app can really produce doesn't match, put back a safe normalisation that can't make two different rows equal. If it can't be produced, show why. Add the PHP version, `serialize_precision` and body limits to the read-only checks. |

**Also:**
- Test alias changes between reads and after the final check, /item's real 29-to-62-day default range, and everything the review says could still break. For A6's crash case, only record the known limit.
- Remove claims from the result that the 10-12 s first-open time includes /item's full default range, unless you measured it. On the throwaway MySQL, if it's allowed as before, measure that first open with 62 days, and two different ranges at once. Give the average, maximum, and how many took over 10, 30 and 60 s, **never a median**. Report the longest request separately. If it's blocked, say so.
- Make the release checks complete, as follows. They must be read-only, with a 15 s limit on both the client and the MySQL server, counts and settings only, plain EXPLAIN, and no key listing without a bounded SCAN:
  - the live commit
  - leftover v2 cache keys **and** files
  - all processes
  - the four heavy query plans for 1, 7 and 31 days, and the 90-day recompute
  - recent slow and error logs in small parts
  - web, PHP, body, memory and packet limits
  - cache and lock stores, memory and evictions
  - isolation
  - file access and inodes
  - the effective fill switch
  - the warm's recent times
  - alias name conflicts, pending alias jobs and finding 10's count
  Checks after release also need time limits. Opening a page or saving a snapshot isn't a read-only check, so list those separately as approved release steps.
- No new setting, package, migration, table, route or permission. Stop if one is needed. Don't limit the number of different ranges in this round, but list the reviewer's suggestion as a follow-up.

Run the same related tests as before, one job at a time, and compare any failure with 548d702e. Rerun the 10-of-10 byte comparison if any code that makes rows changed. Run a mutation check for each new rule, and check that every file is restored. Don't run the full suite.

**Report:** the pushed commit; each item as fixed, wrong or left, with its test; the exact rule for when a `newer` answer can be saved and a proof that its rows can't mix updates; what each page shows in every loading, failed, updating, newer and aged state; old-tab behaviour; changed pinned hashes and why; the Node hash results; measurements; and anything unverified, or any blocks or mistakes. The same reviewer will check it again before the full suites.

Address this before completing your current task.

### Amendment 334-4 (word for word)

Amendment 334-4 to d3c9eb2f8e39f8e33324fd93677923eca5951724. The final review found no blocker and no normal way for a snapshot to mix two updates. Fix only the points below in C:\mira\mira\projects\likha-wt334. Save this message word for word beside the earlier amendments. All earlier rules apply: no server, no .env, push only your own branch, and no attribution lines. If a permission check denies a command, stop that part and report its exact text; never get the same result another way. Check each finding in the code first, and write the failing tests first. (JS = owner/_summary_load_js.blade.php.)

| # | Finding | Decision |
|---|---|---|
| F1 | After complete rows, a 202 on a **load** of the same range leaves the old rows or TOTAL without a time or old label (JS:56-69; private:689, 1444; `_table_old`:765; `_table_suppliers`:968). | Clear the numbers in the load's 202 branch, after its time-limit check. No rows, items, totals, counts or copies stay, on both pages and in every /item layout. While a load is still waiting for any answer, complete rows for the same range stay. An **update check** that gets a 202 keeps its rows and old-number label. Test rows → 202 → complete answer, and rows → 202 → error, on each page and layout. Correct the result's page table. |
| F2 | /item doesn't check whether the HOLD answer is valid (index:3230-3245). Errors can show HOLD as 0 or "still loading" forever. /item/photo also treats a failed HOLD answer as empty. | Accept only a successful answer whose `items` is a valid list; check each item's type. Use separate loading, loaded and failed states. When it fails, show `HOLD unavailable` with a way to load HOLD again, and never show, total, sort or copy unknown HOLD as 0. Older HOLD for the **same dates** can stay only with a clear failed label; a date change always clears it. A complete summary stays usable without HOLD. /item/photo makes no list when HOLD fails; it shows the error and asks for a reload. A valid empty list works normally. Test HTTP 500 and 419 with JSON, HTML, a network error, missing, null and wrongly typed `items`, late answers, a retry that works, and the same and different dates. Cover every layout and both copy buttons. Find any other optional request whose failure can become a 0, a blank or an endless loading text on these three pages. Fix it if this work caused it; otherwise list it. |
| F5 | A snapshot can be saved while an RTS, promo or cost save from the edit window is still in progress (private:2876-2905 and the same code on /item). | Count those saves too, from their start until their result is clear or unknown, including after the window closes. Save stays off with the text `A change is being saved.` After a result that may have saved, follow A8's reload rule. Test delayed, refused, unknown and several saves at once. |
| F6 | `warm()` copies the wanted list before it takes each range lock, so it can miss a web read added to a later range. A valid `newer` answer may then lose its Save button. | After taking the range lock, read that range's current entry again. Skip it if it's gone, and use its current key, start, days and reads. Check that no change between the read and lock can save rows from two updates. Test a web read, a new update, and an update that ended, each between the first copy and the lock. |

**Release checks (nobody has run these):**
- **F3: they aren't safe to paste.** Backticks inside `mysql -e "..."` run as shell commands, and placeholders such as `<database> -N` can read or overwrite files. Give every SQL check as a complete, quoted heredoc (`<<'SQL'`), with both the client limit and the MySQL or MariaDB statement limit. Replace every angle-bracket placeholder with an uppercase name, and say it must be replaced **before** pasting. Put one clear block for each check, with the right shell. No block may write or redirect to a file. Limit whole pipelines, not only their first command. Check every block with `bash -n` **after replacing the uppercase names with made-up values** (or PHP lint where it applies). Also run a text check for unquoted heredocs, backticks inside double-quoted SQL, `<...>` placeholders, and output redirects.
- **F4: they may read the wrong Redis.** Get each effective connection name for the cache and its locks, and print only its host, port and database. Never print a URL, username or password, and never open `.env`. If a URL sets the connection, get only those values safely from the app's config. If that can't be done, say to ask the server's owner. Use that exact host, port and database in each check, with the server's existing safe access. Check the cache and lock servers separately. A check passes only if the command succeeds, the cursor is 0 and the count is 0. An error, an unfinished bounded SCAN or an unexpected cursor is **unknown**, never 0.
- Also make these changes:
  - Use `git --no-optional-locks`, and compare each site with its **exact approved commit**.
  - Don't use `nginx -T`; use a bounded, read-only search of known config files, and print only limits. If config includes can't be covered, report it as unknown.
  - Process checks mustn't match their own shell. Check the actual scheduler and web users without creating a file. If that can't be proved, say unknown.
  - Count recent 1038, deadlock, lock-wait, connection and query-timeout errors in bounded log parts. A missing or unreadable log means unknown.
  - Just before the first open, check load, memory, `Threads_running`, connections and both chatbot queues. Use only safe commands for the queues, with names found from config.
  - Use plain EXPLAIN for **every** heavy query, including ads, for 1, 7 and 31 days, and for the 90-day recompute. A large scan in a 1- or 7-day plan stops the release for a decision.
  - If the account can't see other processes, the process list is unknown, not 0. A "nothing to do" warm line doesn't prove that an update works. Print the latest limited lines.
  - Find the real web PHP version, pool limits and `serialize_precision`, not only the CLI's. Check stored payload size with room for both copies of the rows, as one test outside production. Never create a production test snapshot.
  - If leftover v2 data can't be ruled out, the safe release step is to raise VERSION, which changes the commit and needs new tests. Never clear data. Say exactly when that applies.
- Mark each check as **must pass**, **useful only** or **unknown means stop**. Include the review's list of checks that must pass. Keep read-only checks separate from opens and saves, which need approval.
- Add the review's watch limits for the first open as suggestions that need the owner's approval, with what each one does and doesn't prove. Open one range at a time, on one site first. If a limit is reached, stop opening ranges and report it. Don't stop queries, clear the cache, start the fill or roll back without approval.

**Also:**
- Correct the result where the review found it too strong: the rare cache, clock and mapping changes; the Node checks when Node is missing; what the MySQL test proves; and F1's table.
- The result says to require **0 skipped Node tests** in the full run, on the live web PHP version and precision.
- Keep the 900 s lock, the number of ranges, and all other rules as they are. No new setting, package, migration, table, route or permission.
- The combined Likha and Incepxion branches with d3c9eb2f had **no cherry-pick conflicts**, including the pinned hashes. Their full tests are running in `likha-rel-b8` and `likha-incx-rel-b8`. **Don't touch either folder.** Keep your commits easy to add after d3c9eb2f.

Run the related tests again, one job at a time, and compare any failures with 548d702e. Run the 10-of-10 comparison if code that makes rows changes. Run a mutation check for each new rule, and check that every file is restored. Don't run the full suite. Run MySQL tests only if you change SQL, locks or data; say why you didn't if nothing like that changed.

**Report:** the pushed commit; each item with its test; what the three pages show when the summary, HOLD or both fail, for the same and different dates; every F6 case; exactly how each release check was checked for safety, without running it on a server; which checks must pass; any changed pinned hashes and why; tests and mutation results; and anything unverified, or any blocks or mistakes. The reviewer will check only this change. After that, we'll run the final full tests and ask the owner for a yes for each exact commit. Nothing will be released before that.

Address this before completing your current task.

#### The second message of 334-4: the review's two lists (word for word)

Here are the two lists from the review that 334-4 was missing. Add this message to the amendment as part of 334-4.

**Must pass before release (from the review):**
- **Code and app:** the exact approved commit for each site, with no unapproved changes. Full tests with no failures beyond the known baseline. The Node hash tests run and pass, with none skipped. Web, worker and scheduler processes can be restarted safely. Old processes end before any new update or fill. The fill is off, or its setting doesn't exist yet; after the release, check that it's **still off and not scheduled**.
- **Data and cache:** no usable v2 data remains, or VERSION is safely raised. The correct shared cache and lock stores work. The owner's plan covers evictions and deploy cache clearing. Alias conflicts are 0, and no alias recompute from the old code is waiting. Before treating the pending-job count as proof that no job is running, find out what its setting means.
- **Server and database:** the right users can use the files, with enough space and inodes. Important query plans are acceptable. Recent errors are known or checked. The page, PHP, MySQL and snapshot sizes have enough room. The server isn't under unusual load. MySQL or MariaDB and its default isolation are known.
- **Check 3 must also pass after the release**, when the old processes have ended.

**Useful, but doesn't block the release by itself:** the warm's past times and finding 10's waybill count. If the past times suggest a long wait, use stricter stop limits. If the waybill count is high, the owner decides, because the projection can already count an order twice.

**Watching the first open (from the review; the limits are suggestions that need the owner's approval before anyone opens a page):**
- Open **one range on one site** first. Don't open /item's different range until the first page has a complete answer and the server is normal. Other users can still open other ranges, so watch them too.
- Watch each request's time, its 202 progress and the total wait. Also watch queries on `macro_output`, `from_jnts` and ads; `Threads_running`, connections, CPU, free memory and disk load; PHP-FPM waits, locks, deadlocks and error 1038; the app and web errors; cache memory and evictions; and both chatbot queues.
- **Open no more ranges, and investigate,** if any of these happens: a request takes over **20 s**; a heavy query or wait lasts over **30 s**; any 502, 504, new 1038 error, deadlock or unexpected eviction; 202 progress doesn't move; CPU stays near full; database activity stays well above its normal busy level; or **either chatbot queue grows for 2 minutes**. A query that gets close to the web server's real limit is urgent.
- **Closing the tab doesn't immediately stop the work.** The current query can keep running, and the warm can continue for a while. If a limit is reached, don't open another page, retry again, start the fill, clear the cache or stop MySQL queries. Save the times and errors, then ask the owner. A code rollback may not stop an active query, so use only an approved rollback plan.
- After the complete answer, check that its time, range and totals are sensible, the warm has no more work, the queues are normal, and no new update requests start. Then do /item's other range separately, and reload all old tabs. **Don't save a test snapshot without separate approval.** Do the same on the second site, even if the first had no problems.

The limits are for safety and aren't proven server limits. The local first-open tests don't prove that live is safe, or that a request will finish within 60 s.

Address this before completing your current task.

### My rulings

- Ruling: a saved day's time is when its read starts, not when it ends. Its numbers are from that moment at the latest. Cost: a slow read uses up some of its 120 s or 15 minutes.
- Ruling: VERSION is v2, because an entry now has a ticket, a different proof, its main items and its aliases. Old code that is still running can't then overwrite a newer result. **It stays v2 with the amendment's new shape, because v2 was never released.** Cost: the first open after the release calculates its range once. The fill, run by hand, avoids this for the default range. Its queries now have time limits.
- Ruling: today without saved numbers is calculated under the range lock and within the 5 s limit, before the other missing days (since 334-2, last for tabs without `saved=1`, see below). This keeps reads of a range one at a time. Cost: when someone else is reading the range, the page shows "Calculating..." instead of reading today itself. /item too, since 334-2.
- Ruling, **a change from today's behaviour:** when a J&T or projection read fails and one of its days never had numbers, all columns of that part are empty, and that part isn't tried again on that request. The spec says that the failure leaves those columns empty today. In fact, 548d702e only left out the failed days, so it showed a sum with days missing (218 in the test). The spec never allows this. Cost: columns that used to show a partial number are now empty until the next run.
- Ruling: while updating, asking with `since` gives a small 202 without rows, with no new route. Cost: each time, the server still reads the marks and the saved days. That is why it asks every 5 s, not every 3, and stops after one answer.
- Ruling: after 5 minutes without progress, the page says that the update failed. The time in a hidden tab or with an open window doesn't count. Cost: if the warm works longer than that on other ranges, "Try again" is needed once.
- Ruling: one failed request while updating counts as failed, and "Try again" starts again. The spec doesn't ask for automatic retries.
- Ruling: new rows don't replace the old ones while a window or a row edit is open, because the note windows keep their row. The page asks again after it is closed. An ad preview also counts. Cost: the update waits while one of them is open.
- Ruling: if complete numbers are on the screen and a day's saved numbers are lost during the update, the old ones stay until the new ones are complete. A new load of that range shows "Calculating...", as the spec says.
- Ruling: an edit window closed by a click outside it now acts like its Close button (before, it never reloaded). An unclear answer to a save (no answer, 5xx or unreadable) counts as a save, so it costs one light request at most. A 4xx answer, or a 200 that says it wasn't saved, doesn't.
- Ruling: /item's edit window follows the same rule. Without this, each close would mark 151 saved part-days as changed for both pages. /item's Refresh returns the saved numbers at once, as decided for every request, and its status line says so. Since 334-2, it also follows its update.
- Ruling: the files are on the `local` disk, as the spec says. That disk has `serve` on, so Laravel has its own `/storage/{path}` route for the whole disk. It was there before, and it only answers an address signed with the app's key. Nothing signs one for these files. A test checks for a 403 or 404 without a signature, and that no other file in `app`, `routes` or `resources` names the folder. I didn't turn `serve` off, as that would affect other files. Cost if wrong: someone with the app's key could read them, but that key already opens more than this.
- Ruling: `file_days` is 400. The date fields accept any day, so without a limit, every day could still be used. 400 days is over a year, and the disk use stays limited. Cost: after a lost cache, older days must be calculated again.
- Ruling: a file has a checksum and its row shapes are checked, so a changed or cut file can't show wrong numbers. Cost: part of the 0.5 s of an open from the files.
- Ruling: a refused mark, or an older entry that can't be removed, makes every saved day be read again, not just its own days. It's simple, works with several servers and needs no new table. It should be very rare. Cost: one full read of each range that is opened afterwards.
- Ruling: the fill counts as busy with more than 6 running queries (its own look is one) or more than 5 chatbot jobs that are due and not started (both queues together). Both looks are light and change nothing. MySQL's count is for the whole server, so it includes other apps and slow queries. Jobs waiting for a later time don't count. **I haven't measured these limits on production.** Check them before turning the fill on (below).
- Ruling: the fill holds the warm's lock and the range's lock only during a step. Other heavy reads sign in to a short list, because other ranges have their own lock. Only the fill keeps away because of that list. Pages and the warm don't, as before. Cost: a read that takes over 15 minutes is no longer on the list. A page of another range can also start its own read during a step.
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
- Ruling (amendment 334-1, **replaced by N5**): the server checked a snapshot against the saved days at the time of the save, so a range with today could only be saved within about 2 minutes.
- Ruling (amendment): an old tab's snapshot (without `update`) is refused, because the server can't tell how old its rows are. Reloading the page fixes it.
- Ruling (amendment): the fill's limit is one of the session, set inside the read's transaction. Adding a hint to each query would change the four shared queries. Laravel never repeats a query of a transaction after a lost connection, so none can run on a new session without the limit. If the old value can't be put back, the connection is closed.
- Ruling (amendment): a recompute's comparison reads with `for update`. A plain read in MySQL can be older than another recompute that has just ended, so a change back to the old rows could be missed. Cost: it locks the same rows as its delete, slightly earlier. The wait behind another transaction was tested on MySQL (334-2).
- Ruling (334-2): **the 503 is plain text, not JSON.** An old /item tab reads any JSON as its answer and would show every HOLD item with zero orders. It can't read text, so its rows stay, as after a timeout. Cost: an old tab doesn't show the message, and after a change of its dates, the old rows stay under the new dates until it loads them or is reloaded. Both already happen after a timeout today.
- Ruling (334-2): /item follows its update by itself, with /owner/private's script. The earlier ruling was that it doesn't have to. But its Refresh marks all its days again each time, so it could never end in "Updated" and a snapshot. Its rows aren't replaced under its stock or quote editor, or under any window. Cost: one small question every 5 s while it's updating.
- Ruling (334-2): /owner/private's "Calculating…" now also stops in a hidden tab and after 5 minutes without progress. All three pages must have the same limits, and N1 makes it possible that a day stays missing for longer (for example, when the projection can't be read). Refresh is off while it's calculating. Cost: after 5 minutes without progress, "Try again" is needed.
- Ruling (334-2): without `saved=1`, today is read last, and once begun, its reads (orders, ads and projection of one day) aren't cut by the 5 s. 548d702e read today outside any limit too. Otherwise, an old tab could ask forever when today's reads take longer than 5 s. Past days are kept between its requests, so one request then has time for today. Cost: such a request can take longer by up to three reads of one day (more if the range has future days).
- Ruling (334-2): a one-day read that reaches its limit is skipped at once, because it already is the single try. Trying it again would cost the busy database another 60 s. Pages and the warm still read skipped days. Cost: one slow minute at night can leave one day out of the fill for 24 hours.
- Ruling (334-2): open marks, and not a row in app_settings. A row would need a write in every recompute, and someone to read and remove it. Open marks need neither, and only the days that change get one.
- Ruling (334-2): after an unknown commit, the days get open marks, not normal ones. The database can still be busy with that commit when the error arrives. Cost: these days can't be called "Updated" for 5 minutes.
- Ruling (334-2): the snapshot also keeps the rows as text. Comparing with the hash only at the time of the save wouldn't be enough, because MySQL changes the numbers when it stores them. Cost: about twice the size of each new snapshot.
- Ruling (334-2): only a CEO's page with `saved=1` gets ids, because only the CEO can save. An id can be used more than once in its 10 minutes, like the button before. Cost: none for others.
- Ruling (334-2): a save after a note loads the numbers with a normal load, not with Refresh. Refresh would read all days again. The load starts at most one update, like any open, and only after a click on Save Snapshot.
- Ruling (334-2): the line after the server's limit offers "Load again" (a normal load), not Refresh. Otherwise people would press Refresh every few minutes, and each time all 151 part-days would be read again.
- Ruling (334-2): the answer time and the snapshot time count from when the page asked. Cost: "Updated" can end a few seconds before the server's limit.
- Ruling (334-2): /item's old table file stays as it is, because a test keeps it byte for byte. Cost: in the old layout, a failed load still shows "No data for selected date." in the table. The line above says "Could not load the numbers.", as before 334-2.
- **Rulings of 334-2 that 334-3 replaces:** /item's old table file doesn't stay as it was (A9). A save after a note doesn't load first, because the page already loaded again (A8). A day is skipped for 23 hours, not 24 (A10).
- Ruling (334-3): **the page's update id can't prove that a newer answer is one update**, so the server keeps its own list of reads (see the 334-3 section). The amendment's "its ticket is above the update's ticket" is also checked, but it isn't enough. The list is in the cache, with keys of its own, so it's no new setting or table. Cost: if another range or tab reads a day of this range after the start, that answer can't be saved, and "Load again" is needed.
- Ruling (334-3): the list is kept for 15 minutes, and not at all for an update that took longer. That is at least as long as a past day's age limit, so a longer time wouldn't make more answers savable, except in ranges where all days are final. Cost: such an answer needs "Load again".
- Ruling (334-3): another tab of the same range can save the rows of a later, **finished** update with its older id, because they all belong to that one. A partly done update can't be saved under any id.
- Ruling (334-3): a failed part after the start stops the save, even if a later run of the same update could read it. The amendment says that nothing may have failed. Cost: one more "Load again".
- Ruling (334-3): a newer snapshot has the **older** one of its two times (the oldest changed day, and the oldest day that still has a limit). The amendment says "its oldest time".
- Ruling (334-3): if the mappings change around a J&T query, or can't be read, nobody knows which ones it saw. Those days get a fingerprint that equals no other and no proof, so they are read again. Cost: an update can say "mix" for a short time when the mappings were changed and changed back.
- Ruling (334-3): a J&T answer whose columns are all empty never has the sentence about mappings, because it shows no J&T numbers.
- Ruling (334-3): a load of other dates clears the old rows at once, also on /owner/private. Before, they stayed under the new dates until the answer came. The same range keeps its rows. HOLD and stock follow the same rule. Cost: the table is empty for a moment after a change of dates.
- Ruling (334-3): the 5 minutes are counted in steps of 1 s, and only when the page is visible and has no open window at both ends of a step. A gap of more than 5 s counts as 5 s (the computer slept, or the browser slowed down the timers). Cost: the stop can come a few seconds late, and later if the browser slows down its timers.
- Ruling (334-3): the first 202 is the starting point, not progress. Otherwise, each "Try again" would begin with progress that never happened.
- Ruling (334-3): an answer that comes after the limit still shows if it's complete. A 202 ends the waiting even if it has progress, because nothing new may start.
- Ruling (334-3): **a 4xx, or a readable 200 that isn't `ok`, means that a note wasn't saved.** Everything else counts as "perhaps saved", so the page loads again. Cost: at most one normal load too many. The edit window follows the same rule as before.
- Ruling (334-3): the new load after a note waits about 0.6 s, so that the note window can close, and for open windows, hidden tabs and other saves. Cost: the old numbers stay that much longer. Their snapshot id is gone at once.
- Ruling (334-3): the reasons next to Save Snapshot and the server's reasons now say "Load again" instead of "Refresh". "Load again" also shows after "Updated" when the time to save is over, because otherwise only Refresh would be left.
- Ruling (334-3): /item/photo names the reason in its error, like the other pages. The text is one form for all errors.
- Ruling (334-3): the fill ends at the **second** day that reaches its limit alone, also if the first one was in another part. Days from earlier nights that are still skipped don't count. Cost: on a slow night, less is filled.
- Ruling (334-4): after a failed HOLD, the older HOLD of the same dates is removed. It may only stay with a clear label, and then every badge, number, sort order and copy would need it. Cost: one failed HOLD request hides the HOLD that was known until someone presses Load HOLD again (or the next load).
- Ruling (334-4): HOLD-only items aren't in the list while HOLD is unknown, and the line says so. They can't be named without HOLD.
- Ruling (334-4): after a failed HOLD, a sourcing list keeps its items, because nobody knows that their HOLD is 0. While HOLD loads, the list waits, as before. Cost: it can also show an item whose HOLD is 0.
- Ruling (334-4): both copy buttons stop while HOLD is unknown. Their text has the HOLD, and "unavailable" in a copied list could be read as a number later. Cost: the copies wait for HOLD.
- Ruling (334-4): **"ok: true" is required**, not only a list. `/item/data` always sends it. The whole answer fails if one item is wrong: a part of it would miss HOLD without saying so.
- Ruling (334-4): /item/photo stops when HOLD fails, and doesn't wait for "Calculating..." to end. No list could follow, and asking on would only add work. If both fail, the first error stays.
- Ruling (334-4): an editor inside a row only pauses the waiting while numbers are on the screen. What was typed isn't thrown away. Cost: if the row doesn't come back (for example, on other dates), its editor is still open, not visible, and **pauses the updates of that page again as soon as numbers are there**, as before 334-4. An update still ends or fails by itself only when that pause ends. A later load still works.
- Ruling (334-4): the "To order now" text also says `…` while stock loads the first time. Before, that was "nothing urgent" too. The stock error also shows in the line for the same dates, because it already was an error there.
- Ruling (334-4): the text `A change is being saved.` is exactly the one that was asked for, without "Snapshot: ". If a note is being saved at the same time, the note's reason shows first. Both must end.
- Ruling (334-4): a save that gets no answer stays counted until the browser ends its request, as asked ("until their result is clear or unknown"). There's no time limit of its own. Cost: during that time, no snapshot can be saved on that page.
- Ruling (334-4): after a save in a window that was already closed, the numbers now load through A8's rule, after about 0.6 s and after all saves. Before, they loaded at once.
- Ruling (334-4): an entry that is older than `wanted_minutes` by the time the warm has the lock counts as gone, because `wanted()` already leaves it out. The next open asks again.
- Ruling (334-4): the checks use only the **cached** config. Without it, they say unknown and don't start the app, because that could open `.env` or write a log. Only 10c starts the app, for the schedule after the release, and only when its caches are there.
- Ruling (334-4): check 2 also needs some of this page's other keys on the same server. An empty or wrong cache would also have 0 v2 keys. The decision only asks for a count of 0. This is stricter.
- Ruling (334-4): the limits for sizes (8 MB and 24 MB) are suggestions, because no number was given.

## Merge danger

### The first open after the release
- **Take the whole branch.** Both the first version alone (up to 70f2c9b6) and 03051eb1 have a wrong-number problem.
- Nothing is saved under v2 yet. The first open of each range shows "Calculating… (N% ready)" until every day is read. With specs 326 and 332, /owner/private works in the same way. **/item and /item/photo now do too**, with the same 5 s per request, the same lock and the same background reads, so they no longer need one long request. Their default range has 29 to 62 days, so **it takes longer than /owner/private's 30 days** (here 19.1 s instead of 10.2 s on average, on MySQL). Nobody has to open another page first. How long it can take, and what the pages show: N4 above.
- Optional, for the person who releases: to avoid the wait for the default range, run `php artisan owner-private:fill` by hand at a quiet time **after the release, when the old processes have ended**, and again if it stopped early. It needs this version: each SELECT has a limit of 60 s, and a step starts no query after 240 s. First do check 15 below (15b), several times. If a read reaches its time limit, it reads that part one day at a time and skips a day that is too slow on its own for 23 hours (`... skipped after a time limit`). Pages still read those days. The second such day ends the run: then the database is too slow at that time, so don't repeat it then. Its line shows how many part-days are left. It works with the nightly run off.
- After that, the numbers show at once. The marks that are already in the cache stay valid. The first read of `before` also makes the missing marks of up to 400 days, in one cache write.
- There is no migration and no queued job changes. Rebuild the config cache with the deploy. If that doesn't happen, the code's own defaults are the same, and the fill stays off.
- **Cache:** up to about the size of the present saved days is added. The old v1 entries stay and are no longer used. Redis drops them when it needs the space. With a database cache, they stay in its table until it is cleaned. Nothing else needs to be cleared, and don't clear the whole cache for this.

### Old and new code at the same time
- They use different entries (v1 and v2), so neither can overwrite or show the other's. They use the same marks, so workers that still run the old code mark days for the new code too. Restart them as in a normal deploy. Until then, if the cache refuses one of their marks, they don't record it in app_settings.
- A warm that began with the old code finishes with v1, and the new one starts a minute later. The warm lock, range locks and list of ranges work with both. If both run at once, the old code reads today without the range lock, and its reads aren't on the new list. Don't run the fill until the old processes have ended.
- **Tabs that were opened before the release:** they can't show how old numbers are, so they never get changed ones. Their loads and Refresh wait for a full read. /owner/private says "Calculating…". **An old /item tab gets a 503 that it can't read until everything is read, so its rows stay as they are without a message, as after a timeout** (see "Tabs from before the release" in the 334-2 section). **Reload every open /owner/private, /item and /item/photo tab once after the release.** Until then, their edit windows still send refresh=1 when closed, which marks all 151 part-days as changed and makes each one be read again. Their Save Snapshot answers "Reload this page first". **Until then, old /item tabs also show HOLD items with zeros while they load, and a failed HOLD as 0, as they do today.** An open tab of an earlier version of this branch also needs the reload.
- **Main items:** workers that still run the old code don't mark the days whose main items changed. Their imports and edits still mark the days of their orders, so those days are read again. But **an alias recompute, a Primary Items click or the nightly refresh in an old process wouldn't mark its days.** The age limits cover recent days. Restart the workers (also the `default` queue) and the web processes with the release, and don't release at 03:50, when the nightly refresh runs. If one did run in old code, press Refresh on the ranges you need.

### Revert
- Revert all code and test commits in reverse order (4d91b5e3 to 4cac3acf), or set app, config, routes, resources and phpunit.xml back to 548d702e. The reverse patch of these applies cleanly to 4d91b5e3 (`git apply -R --check`; no revert was run). Then rebuild the config cache. Reverting only some of them isn't supported: the pages need the new answers, the snapshots need the new pages, both 70f2c9b6 and 03051eb1 have wrong numbers, fb215763 can show HOLD items with zeros, and d3c9eb2f has F1, F2, F5 and F6. **To go back only from 334-4 to d3c9eb2f,** revert 4d91b5e3, 8a62fea4, 72296e5f and ff1900e0, in this order. It has no saved data of its own.
- The old code uses its v1 entries again if they are still there. Days that now have a mark for the first time are read again, so the first open can show "Calculating...".
- **If the nightly fill was on, turn it off first** (below) and check that no fill is running, so none runs or starts during the revert.
- **Before any second release, the v2 files alone aren't enough.** The old code never reads v2 files or v2 cache entries. But while it runs, it doesn't mark days whose main items changed and doesn't record refused marks, so a v2 entry **in the cache** could look current later. Do **one** of these before a second release:
  1. **Raise VERSION (to v3) in the new release.** This is the safest way: nothing saved as v2 is ever used, and the first clean-up deletes the v2 files. VERSION is also in the entry keys that some tests use.
  2. Or remove **both**, after the old code has ended and before the new code starts: the folder `storage/app/private/owner-private-days` on every server, and all v2 cache entries (keys that contain `owner_private:day:v2:`, after the cache prefix). Delete only these. Don't clear the whole cache, because other parts of the app use it too. Deleting only one of the two isn't enough, because each is used when the other is missing.
- Either way, the cost is one calculation of each range. Without a second release, the leftovers do nothing and can stay: the files, the v2 cache entries, and the `owner_private_days_epoch` row, if there is one. After a revert, you can delete the folder at any time.
- Snapshots that were saved meanwhile have two more fields, `update` (since 334-3 also with `note`) and `rows_json`. The old page ignores them, so it doesn't show the time or "Newer changes came afterwards", and shows `rows`, which MySQL has changed only in the last digits. The snapshot records in the cache end by themselves after 10 minutes, an update's list of reads after 15 minutes, its used key after an hour, and skipped days after 23 hours. The old code treats an open mark that was left behind like any other mark. If a process was killed shortly before the revert, press Refresh once on the ranges you need.

### Disk use and file permissions
- See done-when 4: about 26 MB for the default range with 150 pages, and at most about 300 MB (an estimate, not measured). A full disk doesn't break the page. The newer numbers stay in the cache, with one warning per request or run. The older file is deleted.
- **Who writes:** the web user (PHP-FPM) when a request calculates days, and the user of the scheduler (the warm and the fill). A command started by hand runs as its own user. Queue workers only set marks in the cache, not files. The recommended setup is **one user for all of them**, and a folder that this user owns.
- **If they differ:** a new folder gets mode 0775 and new files 0666, both reduced by the umask of the user who creates them. With the usual umask 0022 (folder 0755, files 0644), others can read the files but can't replace or delete them. With 0077 (0700 and 0600), they can't read them either. Then:
  - the page works from the cache as usual, with one warning per request or run (`owner_private day file ...`);
  - **the files of the other user stay old.** The cache has the newer numbers. If the cache is lost, the older file shows as "Updating..." with its own time, until the day is read again. It never counts as up to date without its marks;
  - files that can't be read count as missing, so after a lost cache, those days show "Calculating...";
  - old files can't be cleaned up either.
- **Check this before the release** (check 4 below). If they differ, let the server's owner decide: run the scheduler as the web user, or create the folder before the release with a shared group and the setgid bit, and a umask of 0002 for both. Nothing in the code changes this.
- Numbers from a file are never loaded back into the cache. The file is used until the day is read again.

### More than one app server
- The marks, tickets and locks need one cache store that all servers share, as the present marks and locks do. A server with its own cache can't hear another one's marks (also true before).
- Each server has files only for the days that it saved. If the shared cache is lost, two servers can show numbers from different times until the update is done. Each shows its own time, and neither counts as current without its marks.
- A save looks at the shared entry and at its own server's file. If the cache is lost **between** a newer save on server A and an older, slow one on server B, B can put its older result in the empty cache. It isn't current, because its marks were lost, so it shows as "Updating..." and is read again. With one app server, the file prevents this, and it is tested. Guaranteeing this for several servers needs a shared place that outlives the cache.
- The fill and the warm run on one server (`onOneServer`), so the other servers' files can be older or missing.

### Read-only checks

**Nobody has run these on a server.** How each one was checked here is in "How these checks were checked" below. **Nothing here opens a page, saves anything, starts the app, or writes or redirects to a file.** Opens and saves are a separate list that needs approval.

#### How to use them

1. **Copy a block into a text editor. Replace every UPPERCASE name in it, and only then paste it** into **bash** on that site's server. Replace it in the text itself, and keep the quotes around it. Never use a value with a quote, a space or a line break. A name that was left over ends in an error or a `RESULT: unknown` line, not in a pass.
2. Run them as the site's own user (the one that the web uses). **Never use a password on a command line, and never open `.env`.** The database and Redis clients use the access that this account already has (`~/.my.cnf`, or `REDISCLI_AUTH` if it's already set). If there's none, the result is unknown. Ask the server's owner.
3. **The time limits:** `timeout -k 2 15` covers the whole block with all its commands and pipes: after 15 s, they all get a stop signal, and after 2 more seconds, they are ended. Each SQL block also has the database's own limit of 15 s. MySQL's only ends a SELECT, and the other statements here read no rows.
4. **The end of every block is one or more `RESULT` lines.** No such line, an error, or a block that was ended is **unknown. Unknown is never 0 and never a pass.** Don't repeat a block that reached its limit at a busy time.
5. Do this on **each** site, with its own values. Do check 0 first, because its output gives the other ones their names.

**What each mark means:**
- **Must pass.** Only the expected result passes. A wrong **or unknown** result stops the release.
- **Unknown means stop.** There's no fixed value, but the result must be known and the owner must accept it.
- **Useful only.** It never stops the release by itself.

| Name | What to put there |
|---|---|
| `SITE_DIR` | the site's folder, as a full path |
| `APPROVED_COMMIT` | the **full** hash (40 characters) that the owner approved for **this** site. Before the release, it's the approved hash of what is live now. After it, it's the released one. Likha and Incepxion have different ones |
| `DB_HOST`, `DB_PORT`, `DB_NAME` | from check 0 |
| `STATEMENT_LIMIT` | on MySQL `MAX_EXECUTION_TIME=15000`, on MariaDB `max_statement_time=15` (check 9 says which one it is) |
| `LAST_DAY`, `NEXT_DAY` | yesterday, and the day after it (today), as YYYY-MM-DD in Manila time |
| `FROM_7`, `FROM_31`, `FROM_90` | 6, 30 and 89 days before `LAST_DAY` |
| `REDIS_HOST`, `REDIS_PORT`, `REDIS_NUMBER` | one Redis server from check 0. Where it says so, run the block **once for the cache and once for the locks** |
| `QUEUE_KEY_1`, `QUEUE_KEY_2` | with Redis: the two full keys of the chatbot queues, from check 0 |
| `QUEUE_TABLE`, `QUEUE_1`, `QUEUE_2` | with a database queue: the table and the names, from check 0 |
| `CACHE_TABLE`, `CACHE_PREFIX` | with a database cache: from check 0 |
| `SLOW_LOG_FILE`, `NGINX_ERROR_LOG` | full paths, from check 6a and 6d |
| `RELEASE_AGE` | how many whole seconds ago the last restart of the release ended |

#### Must pass before the release (the review's list)

| What the review says must pass | Where |
|---|---|
| The exact approved commit of each site, with no unapproved changes | check 1 |
| Full tests without failures outside the known baseline | the final full run, not on the server |
| **The Node hash tests run and pass, and 0 Node tests are skipped**, on the live web's PHP version and precision | that run, with the values of check 7. See "The full run and Node" below |
| Web, worker and scheduler processes can be restarted safely. Old ones end before any new update or fill | the owner's plan, and check 3 |
| The fill is off, or its setting isn't there yet. After the release, it's **still off and not scheduled** | check 10, before **and** after |
| No usable v2 data, or VERSION is safely raised | check 2 |
| The correct shared cache and lock stores work | checks 0 and 8 |
| The owner's plan covers evictions and clearing the cache during a deploy | the owner's plan, and check 8 |
| No alias conflicts, and no alias recompute of the old code is waiting **or running** | checks 12 and 13 |
| The right users can use the files, with enough space and inodes | check 4 |
| Important query plans are acceptable | check 5 |
| Recent errors are known or checked | check 6 |
| The page, PHP, MySQL and snapshot sizes have enough room | checks 7 and 9, and the size test below |
| The server isn't under unusual load | check 15, just before the first open |
| MySQL or MariaDB, and its default isolation, are known | check 9 |
| **Check 3 passes again after the release**, when the old processes have ended | check 3b |

**Useful, but doesn't stop the release by itself:** the warm's past times (check 11; if they suggest a long wait, use stricter stop limits) and the waybill count of finding 10 (check 14; if it's high, the owner decides, because the projection can already count such an order twice).

#### 0. What the app uses

**Unknown means stop.** It gives the other checks their values. From each connection, it prints only the host, port and database, never a URL, username or password. If a URL sets a connection, Laravel's own parser takes these three values from it. If it says unknown, ask the server's owner. **The cache and its locks can be on two different Redis servers** (as in `deploy/redis`). The config of the running processes can be older than this file until they restart.

```bash
timeout -k 2 15 bash <<'CHECK'
set -u -o pipefail
cd 'SITE_DIR' || { echo 'RESULT: unknown (the folder)'; exit 1; }
php -d display_errors=0 -d log_errors=0 -d opcache.enable_cli=0 <<'PHP'
<?php
// Reads the cached config only. It doesn't start the app, and nothing is written. Any error is unknown.
try {
    if (!is_file('bootstrap/cache/config.php') || !is_file('vendor/autoload.php')) exit("RESULT: unknown (the config is not cached)\n");
    require 'vendor/autoload.php';
    $config = require 'bootstrap/cache/config.php';
    $server = function (string $name) use ($config) {
        $r = $config['database']['redis'][$name] ?? null;
        if (!is_array($r) || isset($config['database']['redis']['clusters'][$name])) return 'unknown (not a single server: ask the server owner)';
        try {
            $r = (new Illuminate\Support\ConfigurationUrlParser)->parseConfiguration($r);
        } catch (Throwable) {
            return 'unknown (its address: ask the server owner)';
        }
        [$host, $port, $number] = [$r['host'] ?? null, $r['port'] ?? null, $r['database'] ?? null];
        if (!is_string($host) || !preg_match('/^[A-Za-z0-9.-]+$/D', $host) || !preg_match('/^\d{1,5}$/D', (string) $port) || !preg_match('/^\d{1,3}$/D', (string) $number)) {
            return 'unknown (not a plain host, port and database: ask the server owner)';
        }

        return "host $host, port $port, database $number";
    };

    $db = $config['database']['connections'][$config['database']['default'] ?? ''] ?? [];
    if (isset($db['read']) || isset($db['write']) || ($db['unix_socket'] ?? '') !== '') {
        echo "database: unknown (several hosts or a socket: ask the server owner)\n";
    } else {
        $db = (new Illuminate\Support\ConfigurationUrlParser)->parseConfiguration($db);
        $plain = is_string($db['host'] ?? null) && preg_match('/^[A-Za-z0-9.-]+$/D', $db['host']) && preg_match('/^\d{1,5}$/D', (string) ($db['port'] ?? '')) && preg_match('/^\w+$/D', (string) ($db['database'] ?? ''));
        echo 'database (', $db['driver'] ?? 'unknown', '): ', $plain ? "host {$db['host']}, port {$db['port']}, database {$db['database']}" : 'unknown (ask the server owner)', "\n";
    }

    $name = $config['cache']['default'] ?? '';
    $store = $config['cache']['stores'][$name] ?? [];
    $driver = $store['driver'] ?? 'unknown';
    echo "cache store: $name, driver: $driver\n";
    if ($driver === 'redis') {
        $cache = $store['connection'] ?? 'default';
        $locks = $store['lock_connection'] ?? $cache;
        echo "cache: connection $cache, ", $server($cache), "\n";
        echo "locks: connection $locks, ", $server($locks), "\n";
    } elseif ($driver === 'database') {
        echo 'cache connection: ', $store['connection'] ?? 'the default one', ', its locks: ', $store['lock_connection'] ?? $store['connection'] ?? 'the default one', "\n";
        echo 'cache table: ', $store['table'] ?? 'unknown', ', cache key prefix: ', $config['cache']['prefix'] ?? 'unknown', "\n";
    }

    $names = $config['horizon']['defaults']['chatbot']['queue'] ?? null;
    $names = is_array($names) && count($names) === 2 ? array_values($names) : null;
    $show = function (string $what, string $connection) use ($config, $server, $names) {
        $q = $config['queue']['connections'][$connection] ?? [];
        echo "$what: connection $connection, driver ", $q['driver'] ?? 'unknown', "\n";
        if (($q['driver'] ?? '') === 'redis') {
            echo '  ', $server($q['connection'] ?? 'default'), "\n";
            $prefix = $config['database']['redis']['options']['prefix'] ?? '';
            foreach ($what === 'chatbot queues' ? ($names ?? []) : ['default'] as $n) echo "  key: {$prefix}queues:$n\n";
        } elseif (($q['driver'] ?? '') === 'database') {
            echo '  queue table: ', $q['table'] ?? 'unknown', ', database connection: ', $q['connection'] ?? 'the default one', "\n";
            if ($what === 'chatbot queues') echo '  names: ', $names ? implode(', ', $names) : 'unknown', "\n";
        }
    };
    $show('chatbot queues', $config['queue']['chatbot_connection'] ?? '');
    $show('alias recompute queue', $config['queue']['default'] ?? '');
    echo $names ? '' : "chatbot queue names: unknown (not in the config)\n";
    echo "RESULT: read. Any line with unknown stays unknown\n";
} catch (Throwable $e) {
    echo 'RESULT: unknown (', get_class($e), ")\n";
}
PHP
status=$?
if [ "$status" -ne 0 ]; then echo "RESULT: unknown (php ended with $status)"; fi
CHECK
```

- If a database connection, a cache connection or a queue connection isn't the default one, the SQL blocks don't reach it. Ask the server's owner for its host, port and database.
- With several app servers, the cache and the locks must each be **one** server that all of them share. A `file`, `array` or `octane` store doesn't do that.

#### 1. The exact commit

**Must pass.** Expected: `RESULT: pass`. Run it on each site with **its own** approved commit. It doesn't refresh or lock git's index and doesn't start git's file watcher.

```bash
timeout -k 2 15 bash <<'CHECK'
set -u -o pipefail
cd 'SITE_DIR' || { echo 'RESULT: unknown (the folder)'; exit 1; }
head=$(git --no-optional-locks -c core.fsmonitor=false rev-parse --verify HEAD) || { echo 'RESULT: unknown (git)'; exit 1; }
changed=$(git --no-optional-locks -c core.fsmonitor=false status --porcelain --untracked-files=normal | wc -l) || { echo 'RESULT: unknown (git status)'; exit 1; }
echo "commit: $head, changed or new files: $changed"
if [ "$head" = 'APPROVED_COMMIT' ] && [ "$changed" -eq 0 ]; then echo 'RESULT: pass'; else echo 'RESULT: not the approved commit, or there are changes'; fi
CHECK
```

It doesn't see ignored files (such as `bootstrap/cache`) or code that PHP still keeps in memory. Checks 3 and 7 help with the second one.

#### 2. Leftover v2 days

**Must pass.** v2 was never released, so nothing may be left: **0 files and 0 entries in the cache that the app uses.** **If this is unknown or not 0, it isn't proven that nothing is left.** Then the only safe release step is to **raise VERSION** (below). **Never clear the cache or delete entries for this.**

**2a. The files.** Run it on every app server. The folder has only this spec's files.

```bash
timeout -k 2 15 bash <<'CHECK'
set -u -o pipefail
cd 'SITE_DIR' || { echo 'RESULT: unknown (the folder)'; exit 1; }
if ! [ -r storage/app/private ] || ! [ -x storage/app/private ]; then echo 'RESULT: unknown (this account cannot read the folder)'; exit 1; fi
if ! [ -e storage/app/private/owner-private-days ]; then echo 'RESULT: pass (no such folder)'; exit 0; fi
if n=$(find storage/app/private/owner-private-days -maxdepth 1 -type f -name 'v2-*' | wc -l); then
  if [ "$n" -eq 0 ]; then echo 'RESULT: pass (0 files)'; else echo "RESULT: $n files are left"; fi
else
  echo 'RESULT: unknown (find failed)'
fi
CHECK
```

**2b. With a Redis cache:** use the **cache** server of check 0. (The days are only there. The locks are never days. You can also run it on the lock server, as a second look.) The SCAN is bounded: at most 200 steps of about 1,000 keys each, within the 15 s. It prints no key. **It passes only if every command succeeds, the last cursor is 0 and the count of v2 keys is 0.** An empty or wrong server would also have 0 of them. So it counts all keys of this page too (such as its marks), and **on the cache server, that count must be above 0**. On the lock server, it can be 0.

```bash
timeout -k 2 15 bash <<'CHECK'
set -u -o pipefail
cursor=0; found=0; known=0; steps=0
while [ "$steps" -lt 200 ]; do
  if ! reply=$(redis-cli -h 'REDIS_HOST' -p 'REDIS_PORT' -n 'REDIS_NUMBER' --raw SCAN "$cursor" MATCH '*owner_private:*' COUNT 1000 2>&1 </dev/null); then echo 'RESULT: unknown (redis-cli failed)'; exit 1; fi
  cursor=$(printf '%s\n' "$reply" | head -n 1)
  case "$cursor" in ''|*[!0-9]*) echo 'RESULT: unknown (an unexpected cursor or an error)'; exit 1;; esac
  keys=$(printf '%s\n' "$reply" | tail -n +2 | awk 'NF { n++ } END { print n + 0 }')
  mine=$(printf '%s\n' "$reply" | tail -n +2 | awk '/owner_private:/ { n++ } END { print n + 0 }')
  days=$(printf '%s\n' "$reply" | tail -n +2 | awk '/owner_private:day:v2:/ { n++ } END { print n + 0 }')
  if [ "$keys" -ne "$mine" ]; then echo 'RESULT: unknown (an unexpected answer)'; exit 1; fi
  found=$((found + days)); known=$((known + mine)); steps=$((steps + 1))
  if [ "$cursor" = 0 ]; then break; fi
done
echo "cursor: $cursor, steps: $steps, keys of this page: $known, of them v2 days: $found"
if [ "$cursor" != 0 ]; then echo 'RESULT: unknown (the scan is not complete)'
elif [ "$found" -ne 0 ]; then echo 'RESULT: v2 keys are left'
elif [ "$known" -eq 0 ]; then echo 'RESULT: unknown on the cache server (no key of this page: perhaps the wrong server). Pass on the lock server'
else echo 'RESULT: pass (cursor 0 and 0 v2 keys)'; fi
CHECK
```

**2c. With a database cache.** The primary key is the cache key, so this reads only that part of it. **It passes only if `v2_entries` is 0 and `known_entries` is above 0.** A wrong table or prefix has 0 of both, which is unknown.

```bash
timeout -k 2 15 bash <<'CHECK'
set -u -o pipefail
mysql --host='DB_HOST' --port='DB_PORT' --protocol=tcp --connect-timeout=5 --batch --database='DB_NAME' 2>&1 <<'SQL' | sed -E "s/'[^']*'@'[^']*'/(account)/g"
SET SESSION STATEMENT_LIMIT;
SELECT (SELECT COUNT(*) FROM `CACHE_TABLE` WHERE `key` >= 'CACHE_PREFIXowner_private:day:v2:' AND `key` < 'CACHE_PREFIXowner_private:day:v2;') AS v2_entries,
  (SELECT COUNT(*) FROM `CACHE_TABLE` WHERE `key` >= 'CACHE_PREFIXowner_private:' AND `key` < 'CACHE_PREFIXowner_private;') AS known_entries;
SQL
status=${PIPESTATUS[0]}
if [ "$status" -eq 0 ]; then echo 'RESULT: read. Only 0 v2 entries with some known entries pass'; else echo "RESULT: unknown (the client ended with $status)"; fi
CHECK
```

(`CACHE_PREFIX` is directly followed by `owner_private`, without a space.)

- **With a `file` cache, or any other one, this can't be proven**, because its names are hashes. That's unknown.
- **When VERSION must be raised (to v3):** if 2a, or the 2b or 2c that fits the cache, is **not 0 or unknown** on any app server. Also for **every release after a revert** of this one (see Revert). Nothing that was saved as v2 is then ever used, and the first clean-up of the new version removes the v2 files. **It changes the code, so it's another commit:** the tests that name the version change, the related tests and then the full tests must run again, and the owner has to approve the new hash of each site. Until then, don't release. No data is cleared.

#### 3. All processes that can run old code or read the days

**Must pass.** Pass means that **3a** shows the complete list and the owner's plan restarts every type in it (web, workers, scheduler). After the release, **3b** must say `RESULT: pass`. The list is taken before it's searched, so this check never finds itself. **If this account can't see the processes of others, the list is unknown, not 0.**

**3a. Before the release (and any other time):**

```bash
timeout -k 2 15 bash <<'CHECK'
set -u -o pipefail
list=$(ps -eo pid=,user:32=,etimes=,args=) || { echo 'RESULT: unknown (ps failed)'; exit 1; }
printf '%s\n' "$list" | awk '
  { args = $4; for (i = 5; i <= NF; i++) args = args " " $i; users[$2] = 1; name = "" }
  $1 == 1 && args !~ /^\[/ && args ~ /(systemd|init)/ { all = 1 }
  args ~ /^php-fpm[^:]*: pool / { name = "php-fpm: pool" }
  args ~ /artisan/ && $4 ~ /php[0-9.]*$/ {
    name = "other artisan"
    n = split("queue:work horizon schedule:run schedule:work owner-private: octane botcake: chatbot:", known, " ")
    for (k = 1; k <= n; k++) if (index(args, known[k])) { name = known[k]; break }
  }
  name != "" { count[name]++; if (oldest[name] + 0 < $3 + 0) oldest[name] = $3 }
  END {
    for (u in users) seen++
    for (name in count) print name ": " count[name] ", the oldest started " oldest[name] + 0 " s ago"
    if (!all || seen < 2) print "RESULT: unknown (this account cannot see all processes)"
    else if (!count["php-fpm: pool"]) print "RESULT: unknown (no web process was found)"
    else print "RESULT: read. Every line needs a place in the restart plan"
  }'
CHECK
```

A process that isn't started through `php ... artisan` or PHP-FPM isn't in it (for example, inside a container, or on another server). Ask the owner about those.

**3b. After the release,** when the restart has ended. `RELEASE_AGE` must be **smaller** than the real time since then, never larger. Running it again after a few minutes also shows that nothing old came back.

```bash
timeout -k 2 15 bash <<'CHECK'
set -u -o pipefail
age='RELEASE_AGE'
case "$age" in ''|*[!0-9]*) echo 'RESULT: unknown (the age is not a number)'; exit 1;; esac
list=$(ps -eo pid=,user:32=,etimes=,args=) || { echo 'RESULT: unknown (ps failed)'; exit 1; }
printf '%s\n' "$list" | awk -v age="$age" '
  { args = $4; for (i = 5; i <= NF; i++) args = args " " $i; users[$2] = 1; mine = 0 }
  $1 == 1 && args !~ /^\[/ && args ~ /(systemd|init)/ { all = 1 }
  args ~ /^php-fpm[^:]*: pool / { mine = 1; web++ }
  args ~ /artisan/ && $4 ~ /php[0-9.]*$/ { mine = 1; other++ }
  mine && age + 0 < $3 + 0 { old++ }
  END {
    for (u in users) seen++
    print "web processes: " web + 0 ", artisan processes: " other + 0 ", from before the release: " old + 0
    if (!all || seen < 2) print "RESULT: unknown (this account cannot see all processes)"
    else if (!web || !other) print "RESULT: unknown (no web or no artisan process was found)"
    else if (old) print "RESULT: old processes are still running"
    else print "RESULT: pass"
  }'
CHECK
```

#### 4. Users, file access, space and inodes

**Must pass.** Pass means: **one** web user, **the same** scheduler user, that user owns `storage/app/private` and can write there (`u+wx`), it isn't mounted read-only, and there's room for about 300 MB and 3,000 files (an estimate). **Nothing is created to try it.** If these can't be proved, it's unknown. If the users differ, see "If they differ" under Disk use, and ask.

**4a. The users who are really running.** Start this **about 5 s before a full minute**, because the scheduler only runs for a short time. It looks once a second, 12 times. Without a scheduler line, the scheduler's user is **unknown**: run it again once, at the next minute. With several sites on one server, it can't tell which site a process belongs to. Then it's unknown, unless the owner confirms it.

```bash
timeout -k 2 15 bash <<'CHECK'
set -u -o pipefail
seen=$(for i in 1 2 3 4 5 6 7 8 9 10 11 12; do
  list=$(ps -eo user:32=,args=) || exit 1
  printf '%s\n' "$list" | awk '
    $2 ~ /^php-fpm/ && $3 == "pool" { print "web user: " $1 }
    $2 ~ /php[0-9.]*$/ && /artisan/ && /(schedule:run|schedule:work|owner-private:warm)/ { print "scheduler user: " $1 }
    $2 ~ /php[0-9.]*$/ && /artisan/ && /(queue:work|horizon)/ { print "worker user: " $1 }'
  sleep 1
done | sort -u) || { echo 'RESULT: unknown (ps failed)'; exit 1; }
printf '%s\n' "$seen"
printf '%s\n' "$seen" | awk '
  /^web user: / { web++; w = $3 }
  /^scheduler user: / { scheduler++; s = $3 }
  END {
    if (web != 1 || scheduler != 1) print "RESULT: unknown (not exactly one web user and one scheduler user were seen)"
    else if (w != s) print "RESULT: the users differ. Ask before the release"
    else print "RESULT: one user, " w ". Compare it with 4b"
  }'
CHECK
```

**4b. The folders, space and inodes:**

```bash
timeout -k 2 15 bash <<'CHECK'
set -u -o pipefail
cd 'SITE_DIR' || { echo 'RESULT: unknown (the folder)'; exit 1; }
stat -c '%n: owner %U, group %G, mode %a' . storage storage/app storage/app/private || { echo 'RESULT: unknown (stat failed)'; exit 1; }
if [ -e storage/app/private/owner-private-days ]; then stat -c '%n: owner %U, group %G, mode %a' storage/app/private/owner-private-days; fi
findmnt -n -o OPTIONS -T storage/app/private | tr ',' '\n' | awk '$1 == "ro" || $1 == "rw" { print "mounted: " $1 }' || { echo 'RESULT: unknown (findmnt failed)'; exit 1; }
df -P -m storage/app/private | awk 'NR == 2 { print "free: " $4 " MB, used: " $5 }' || { echo 'RESULT: unknown (df failed)'; exit 1; }
df -P -i storage/app/private | awk 'NR == 2 { print "free inodes: " $4 ", used: " $5 }' || { echo 'RESULT: unknown (df -i failed)'; exit 1; }
echo 'RESULT: read. Compare the owner with 4a'
CHECK
```

It doesn't see ACLs or other security rules (such as SELinux or AppArmor). If the site uses them, ask its owner.

#### 5. The plans of every heavy query

**Must pass.** **Plain `EXPLAIN` only, never `EXPLAIN ANALYZE`.** It doesn't run the query. Do each block with the same days. **The one that stops the release for a decision:** a plan for **1 or 7 days** with `ALL` or `index` as the type of `macro_output` (`mo`, `m2`), `from_jnts` (`fj`, `j`) or `ads_manager_reports`, or with far more estimated rows than those days normally have. (For `j` in 5c, `type` can be `ALL` for the **derived** table `<derived2>`. That's its own small result, not a table.) For 31 and 90 days, MySQL may choose a full scan. Write down its estimated rows, because it decides how long "Calculating…" takes. The estimates come from the statistics, so they aren't a promise.

Expected: `range` on a `ts_date` index (5a, 5f) and on a `submission_time` index (5c), `range` on a `day` index (5b), and `ref` on `waybill` and `waybill_number` for the joins of 5d and 5e.

**5a. Orders, for 1, 7 and 31 days:**

```bash
timeout -k 2 15 bash <<'CHECK'
set -u -o pipefail
mysql --host='DB_HOST' --port='DB_PORT' --protocol=tcp --connect-timeout=5 --batch --database='DB_NAME' 2>&1 <<'SQL' | sed -E "s/'[^']*'@'[^']*'/(account)/g"
SET SESSION STATEMENT_LIMIT;
EXPLAIN select DATE(mo.ts_date) AS d, LOWER(TRIM(COALESCE(mo.`PAGE`,''))) AS page_key, TRIM(COALESCE(mo.`ITEM_NAME`,'')) AS item_raw, COUNT(*) AS orders_live, SUM(CASE WHEN LOWER(REPLACE(REPLACE(TRIM(mo.`STATUS`),' ',''),'_','')) = 'proceed' THEN 1 ELSE 0 END) AS proceed_orders, MAX(CAST(REPLACE(REPLACE(REPLACE(COALESCE(mo.`COD`,''), '₱',''), ',', ''), ' ', '') AS DECIMAL(18,2))) AS max_cod, MIN(CASE WHEN CAST(REPLACE(REPLACE(REPLACE(COALESCE(mo.`COD`,''), '₱',''), ',', ''), ' ', '') AS DECIMAL(18,2)) > 0 THEN CAST(REPLACE(REPLACE(REPLACE(COALESCE(mo.`COD`,''), '₱',''), ',', ''), ' ', '') AS DECIMAL(18,2)) ELSE NULL END) AS min_cod from `macro_output` as `mo` where (`mo`.`ts_date` >= 'LAST_DAY' and `mo`.`ts_date` < 'NEXT_DAY' and DATE(mo.ts_date) BETWEEN 'LAST_DAY' AND 'LAST_DAY') and TRIM(COALESCE(mo.`PAGE`,'')) != '' group by DATE(mo.ts_date), LOWER(TRIM(COALESCE(mo.`PAGE`,''))), TRIM(COALESCE(mo.`ITEM_NAME`,''));
EXPLAIN select DATE(mo.ts_date) AS d, LOWER(TRIM(COALESCE(mo.`PAGE`,''))) AS page_key, TRIM(COALESCE(mo.`ITEM_NAME`,'')) AS item_raw, COUNT(*) AS orders_live, SUM(CASE WHEN LOWER(REPLACE(REPLACE(TRIM(mo.`STATUS`),' ',''),'_','')) = 'proceed' THEN 1 ELSE 0 END) AS proceed_orders, MAX(CAST(REPLACE(REPLACE(REPLACE(COALESCE(mo.`COD`,''), '₱',''), ',', ''), ' ', '') AS DECIMAL(18,2))) AS max_cod, MIN(CASE WHEN CAST(REPLACE(REPLACE(REPLACE(COALESCE(mo.`COD`,''), '₱',''), ',', ''), ' ', '') AS DECIMAL(18,2)) > 0 THEN CAST(REPLACE(REPLACE(REPLACE(COALESCE(mo.`COD`,''), '₱',''), ',', ''), ' ', '') AS DECIMAL(18,2)) ELSE NULL END) AS min_cod from `macro_output` as `mo` where (`mo`.`ts_date` >= 'FROM_7' and `mo`.`ts_date` < 'NEXT_DAY' and DATE(mo.ts_date) BETWEEN 'FROM_7' AND 'LAST_DAY') and TRIM(COALESCE(mo.`PAGE`,'')) != '' group by DATE(mo.ts_date), LOWER(TRIM(COALESCE(mo.`PAGE`,''))), TRIM(COALESCE(mo.`ITEM_NAME`,''));
EXPLAIN select DATE(mo.ts_date) AS d, LOWER(TRIM(COALESCE(mo.`PAGE`,''))) AS page_key, TRIM(COALESCE(mo.`ITEM_NAME`,'')) AS item_raw, COUNT(*) AS orders_live, SUM(CASE WHEN LOWER(REPLACE(REPLACE(TRIM(mo.`STATUS`),' ',''),'_','')) = 'proceed' THEN 1 ELSE 0 END) AS proceed_orders, MAX(CAST(REPLACE(REPLACE(REPLACE(COALESCE(mo.`COD`,''), '₱',''), ',', ''), ' ', '') AS DECIMAL(18,2))) AS max_cod, MIN(CASE WHEN CAST(REPLACE(REPLACE(REPLACE(COALESCE(mo.`COD`,''), '₱',''), ',', ''), ' ', '') AS DECIMAL(18,2)) > 0 THEN CAST(REPLACE(REPLACE(REPLACE(COALESCE(mo.`COD`,''), '₱',''), ',', ''), ' ', '') AS DECIMAL(18,2)) ELSE NULL END) AS min_cod from `macro_output` as `mo` where (`mo`.`ts_date` >= 'FROM_31' and `mo`.`ts_date` < 'NEXT_DAY' and DATE(mo.ts_date) BETWEEN 'FROM_31' AND 'LAST_DAY') and TRIM(COALESCE(mo.`PAGE`,'')) != '' group by DATE(mo.ts_date), LOWER(TRIM(COALESCE(mo.`PAGE`,''))), TRIM(COALESCE(mo.`ITEM_NAME`,''));
SQL
status=${PIPESTATUS[0]}
if [ "$status" -eq 0 ]; then echo 'RESULT: read. Compare it with the expected values'; else echo "RESULT: unknown (the client ended with $status)"; fi
CHECK
```

**5b. Ads, for 1, 7 and 31 days:**

```bash
timeout -k 2 15 bash <<'CHECK'
set -u -o pipefail
mysql --host='DB_HOST' --port='DB_PORT' --protocol=tcp --connect-timeout=5 --batch --database='DB_NAME' 2>&1 <<'SQL' | sed -E "s/'[^']*'@'[^']*'/(account)/g"
SET SESSION STATEMENT_LIMIT;
EXPLAIN select DATE(day) AS d, LOWER(TRIM(COALESCE(page_name,''))) AS page_key, SUM(CAST(REPLACE(REPLACE(REPLACE(COALESCE(amount_spent_php,''), '₱',''), ',', ''), ' ', '') AS DECIMAL(18,2))) AS adspent from `ads_manager_reports` where (`day` >= 'LAST_DAY' and `day` < 'NEXT_DAY' and DATE(day) BETWEEN 'LAST_DAY' AND 'LAST_DAY') group by DATE(day), LOWER(TRIM(COALESCE(page_name,'')));
EXPLAIN select DATE(day) AS d, LOWER(TRIM(COALESCE(page_name,''))) AS page_key, SUM(CAST(REPLACE(REPLACE(REPLACE(COALESCE(amount_spent_php,''), '₱',''), ',', ''), ' ', '') AS DECIMAL(18,2))) AS adspent from `ads_manager_reports` where (`day` >= 'FROM_7' and `day` < 'NEXT_DAY' and DATE(day) BETWEEN 'FROM_7' AND 'LAST_DAY') group by DATE(day), LOWER(TRIM(COALESCE(page_name,'')));
EXPLAIN select DATE(day) AS d, LOWER(TRIM(COALESCE(page_name,''))) AS page_key, SUM(CAST(REPLACE(REPLACE(REPLACE(COALESCE(amount_spent_php,''), '₱',''), ',', ''), ' ', '') AS DECIMAL(18,2))) AS adspent from `ads_manager_reports` where (`day` >= 'FROM_31' and `day` < 'NEXT_DAY' and DATE(day) BETWEEN 'FROM_31' AND 'LAST_DAY') group by DATE(day), LOWER(TRIM(COALESCE(page_name,'')));
SQL
status=${PIPESTATUS[0]}
if [ "$status" -eq 0 ]; then echo 'RESULT: read. Compare it with the expected values'; else echo "RESULT: unknown (the client ended with $status)"; fi
CHECK
```

**5c. J&T, for 1, 7 and 31 days:**

```bash
timeout -k 2 15 bash <<'CHECK'
set -u -o pipefail
mysql --host='DB_HOST' --port='DB_PORT' --protocol=tcp --connect-timeout=5 --batch --database='DB_NAME' 2>&1 <<'SQL' | sed -E "s/'[^']*'@'[^']*'/(account)/g"
SET SESSION STATEMENT_LIMIT;
EXPLAIN select j.d AS d, LOWER(TRIM(COALESCE(psm.`PAGE`,''))) AS page_key, j.item_key AS item_key, j.cod_val AS cod_val, SUM(j.total) AS total, SUM(j.rts_cnt) AS rts_cnt, SUM(j.del_cnt) AS del_cnt, SUM(j.transit_cnt) AS transit_cnt from (select DATE(fj.submission_time) AS d, fj.sender_norm AS sender_key, LOWER(TRIM(COALESCE(fj.item_name,''))) AS item_key, ROUND(CAST(REPLACE(REPLACE(REPLACE(COALESCE(fj.cod,''), '₱',''), ',', ''), ' ', '') AS DECIMAL(18,2))) AS cod_val, COUNT(*) AS total, SUM(CASE WHEN LOWER(fj.status) LIKE '%return%' OR LOWER(fj.status) LIKE '%rts%' THEN 1 WHEN TRIM(COALESCE(fj.rts_reason,'')) <> '' AND LOWER(fj.status) NOT LIKE '%delivered%' AND LOWER(fj.status) NOT LIKE '%returned%' THEN 1 ELSE 0 END) AS rts_cnt, SUM(CASE WHEN LOWER(fj.status) LIKE '%delivered%' THEN 1 ELSE 0 END) AS del_cnt, SUM(CASE WHEN LOWER(fj.status) LIKE '%transit%' THEN 1 ELSE 0 END) AS transit_cnt from `from_jnts` as `fj` where `fj`.`submission_time` >= 'LAST_DAY' and `fj`.`submission_time` < 'NEXT_DAY' and TRIM(COALESCE(fj.sender,'')) != '' and TRIM(COALESCE(fj.item_name,'')) != '' and `fj`.`status` is not null group by DATE(fj.submission_time), fj.sender_norm, LOWER(TRIM(COALESCE(fj.item_name,''))), ROUND(CAST(REPLACE(REPLACE(REPLACE(COALESCE(fj.cod,''), '₱',''), ',', ''), ' ', '') AS DECIMAL(18,2)))) as `j` inner join `page_sender_mappings` as `psm` on `j`.`sender_key` = LOWER(TRIM(COALESCE(psm.`SENDER_NAME`,''))) where TRIM(COALESCE(psm.`PAGE`,'')) != '' group by j.d, LOWER(TRIM(COALESCE(psm.`PAGE`,''))), j.item_key, j.cod_val;
EXPLAIN select j.d AS d, LOWER(TRIM(COALESCE(psm.`PAGE`,''))) AS page_key, j.item_key AS item_key, j.cod_val AS cod_val, SUM(j.total) AS total, SUM(j.rts_cnt) AS rts_cnt, SUM(j.del_cnt) AS del_cnt, SUM(j.transit_cnt) AS transit_cnt from (select DATE(fj.submission_time) AS d, fj.sender_norm AS sender_key, LOWER(TRIM(COALESCE(fj.item_name,''))) AS item_key, ROUND(CAST(REPLACE(REPLACE(REPLACE(COALESCE(fj.cod,''), '₱',''), ',', ''), ' ', '') AS DECIMAL(18,2))) AS cod_val, COUNT(*) AS total, SUM(CASE WHEN LOWER(fj.status) LIKE '%return%' OR LOWER(fj.status) LIKE '%rts%' THEN 1 WHEN TRIM(COALESCE(fj.rts_reason,'')) <> '' AND LOWER(fj.status) NOT LIKE '%delivered%' AND LOWER(fj.status) NOT LIKE '%returned%' THEN 1 ELSE 0 END) AS rts_cnt, SUM(CASE WHEN LOWER(fj.status) LIKE '%delivered%' THEN 1 ELSE 0 END) AS del_cnt, SUM(CASE WHEN LOWER(fj.status) LIKE '%transit%' THEN 1 ELSE 0 END) AS transit_cnt from `from_jnts` as `fj` where `fj`.`submission_time` >= 'FROM_7' and `fj`.`submission_time` < 'NEXT_DAY' and TRIM(COALESCE(fj.sender,'')) != '' and TRIM(COALESCE(fj.item_name,'')) != '' and `fj`.`status` is not null group by DATE(fj.submission_time), fj.sender_norm, LOWER(TRIM(COALESCE(fj.item_name,''))), ROUND(CAST(REPLACE(REPLACE(REPLACE(COALESCE(fj.cod,''), '₱',''), ',', ''), ' ', '') AS DECIMAL(18,2)))) as `j` inner join `page_sender_mappings` as `psm` on `j`.`sender_key` = LOWER(TRIM(COALESCE(psm.`SENDER_NAME`,''))) where TRIM(COALESCE(psm.`PAGE`,'')) != '' group by j.d, LOWER(TRIM(COALESCE(psm.`PAGE`,''))), j.item_key, j.cod_val;
EXPLAIN select j.d AS d, LOWER(TRIM(COALESCE(psm.`PAGE`,''))) AS page_key, j.item_key AS item_key, j.cod_val AS cod_val, SUM(j.total) AS total, SUM(j.rts_cnt) AS rts_cnt, SUM(j.del_cnt) AS del_cnt, SUM(j.transit_cnt) AS transit_cnt from (select DATE(fj.submission_time) AS d, fj.sender_norm AS sender_key, LOWER(TRIM(COALESCE(fj.item_name,''))) AS item_key, ROUND(CAST(REPLACE(REPLACE(REPLACE(COALESCE(fj.cod,''), '₱',''), ',', ''), ' ', '') AS DECIMAL(18,2))) AS cod_val, COUNT(*) AS total, SUM(CASE WHEN LOWER(fj.status) LIKE '%return%' OR LOWER(fj.status) LIKE '%rts%' THEN 1 WHEN TRIM(COALESCE(fj.rts_reason,'')) <> '' AND LOWER(fj.status) NOT LIKE '%delivered%' AND LOWER(fj.status) NOT LIKE '%returned%' THEN 1 ELSE 0 END) AS rts_cnt, SUM(CASE WHEN LOWER(fj.status) LIKE '%delivered%' THEN 1 ELSE 0 END) AS del_cnt, SUM(CASE WHEN LOWER(fj.status) LIKE '%transit%' THEN 1 ELSE 0 END) AS transit_cnt from `from_jnts` as `fj` where `fj`.`submission_time` >= 'FROM_31' and `fj`.`submission_time` < 'NEXT_DAY' and TRIM(COALESCE(fj.sender,'')) != '' and TRIM(COALESCE(fj.item_name,'')) != '' and `fj`.`status` is not null group by DATE(fj.submission_time), fj.sender_norm, LOWER(TRIM(COALESCE(fj.item_name,''))), ROUND(CAST(REPLACE(REPLACE(REPLACE(COALESCE(fj.cod,''), '₱',''), ',', ''), ' ', '') AS DECIMAL(18,2)))) as `j` inner join `page_sender_mappings` as `psm` on `j`.`sender_key` = LOWER(TRIM(COALESCE(psm.`SENDER_NAME`,''))) where TRIM(COALESCE(psm.`PAGE`,'')) != '' group by j.d, LOWER(TRIM(COALESCE(psm.`PAGE`,''))), j.item_key, j.cod_val;
SQL
status=${PIPESTATUS[0]}
if [ "$status" -eq 0 ]; then echo 'RESULT: read. Compare it with the expected values'; else echo "RESULT: unknown (the client ended with $status)"; fi
CHECK
```

**5d. Projection, first query.** The app always reads **one day per query**, for 1, 7 or 31 days. So these are the one-day plans of the first day of each of these ranges:

```bash
timeout -k 2 15 bash <<'CHECK'
set -u -o pipefail
mysql --host='DB_HOST' --port='DB_PORT' --protocol=tcp --connect-timeout=5 --batch --database='DB_NAME' 2>&1 <<'SQL' | sed -E "s/'[^']*'@'[^']*'/(account)/g"
SET SESSION STATEMENT_LIMIT;
EXPLAIN select distinct `mo`.`waybill` from `macro_output` as `mo` inner join `macro_output` as `m2` on `m2`.`waybill` = `mo`.`waybill` where `mo`.`ts_date` between 'LAST_DAY' and 'LAST_DAY' and `mo`.`waybill` is not null and `mo`.`waybill` != '' and `m2`.`ts_date` != 'LAST_DAY';
EXPLAIN select distinct `mo`.`waybill` from `macro_output` as `mo` inner join `macro_output` as `m2` on `m2`.`waybill` = `mo`.`waybill` where `mo`.`ts_date` between 'FROM_7' and 'FROM_7' and `mo`.`waybill` is not null and `mo`.`waybill` != '' and `m2`.`ts_date` != 'FROM_7';
EXPLAIN select distinct `mo`.`waybill` from `macro_output` as `mo` inner join `macro_output` as `m2` on `m2`.`waybill` = `mo`.`waybill` where `mo`.`ts_date` between 'FROM_31' and 'FROM_31' and `mo`.`waybill` is not null and `mo`.`waybill` != '' and `m2`.`ts_date` != 'FROM_31';
SQL
status=${PIPESTATUS[0]}
if [ "$status" -eq 0 ]; then echo 'RESULT: read. Compare it with the expected values'; else echo "RESULT: unknown (the client ended with $status)"; fi
CHECK
```

**5e. Projection, second query,** for the same days:

```bash
timeout -k 2 15 bash <<'CHECK'
set -u -o pipefail
mysql --host='DB_HOST' --port='DB_PORT' --protocol=tcp --connect-timeout=5 --batch --database='DB_NAME' 2>&1 <<'SQL' | sed -E "s/'[^']*'@'[^']*'/(account)/g"
SET SESSION STATEMENT_LIMIT;
EXPLAIN select `mo`.`id`, `mo`.`ts_date`, `mo`.`COD`, `mo`.`waybill`, `mo`.`PAGE`, `mo`.`ITEM_NAME`, `j`.`status`, `j`.`submission_time` from `macro_output` as `mo` left join `from_jnts` as `j` on `j`.`waybill_number` = `mo`.`waybill` where `mo`.`ts_date` between 'LAST_DAY' and 'LAST_DAY' and `mo`.`waybill` is not null and `mo`.`waybill` != '' order by `mo`.`id` asc;
EXPLAIN select `mo`.`id`, `mo`.`ts_date`, `mo`.`COD`, `mo`.`waybill`, `mo`.`PAGE`, `mo`.`ITEM_NAME`, `j`.`status`, `j`.`submission_time` from `macro_output` as `mo` left join `from_jnts` as `j` on `j`.`waybill_number` = `mo`.`waybill` where `mo`.`ts_date` between 'FROM_7' and 'FROM_7' and `mo`.`waybill` is not null and `mo`.`waybill` != '' order by `mo`.`id` asc;
EXPLAIN select `mo`.`id`, `mo`.`ts_date`, `mo`.`COD`, `mo`.`waybill`, `mo`.`PAGE`, `mo`.`ITEM_NAME`, `j`.`status`, `j`.`submission_time` from `macro_output` as `mo` left join `from_jnts` as `j` on `j`.`waybill_number` = `mo`.`waybill` where `mo`.`ts_date` between 'FROM_31' and 'FROM_31' and `mo`.`waybill` is not null and `mo`.`waybill` != '' order by `mo`.`id` asc;
SQL
status=${PIPESTATUS[0]}
if [ "$status" -eq 0 ]; then echo 'RESULT: read. Compare it with the expected values'; else echo "RESULT: unknown (the client ended with $status)"; fi
CHECK
```

**5f. The recompute of the main items, for 90 days** (and for 1 and 7, as an edit and an import use it):

```bash
timeout -k 2 15 bash <<'CHECK'
set -u -o pipefail
mysql --host='DB_HOST' --port='DB_PORT' --protocol=tcp --connect-timeout=5 --batch --database='DB_NAME' 2>&1 <<'SQL' | sed -E "s/'[^']*'@'[^']*'/(account)/g"
SET SESSION STATEMENT_LIMIT;
EXPLAIN select mo.ts_date AS ts_date, MIN(TRIM(COALESCE(mo.`PAGE`,''))) AS page_label, LOWER(TRIM(COALESCE(mo.`PAGE`,''))) AS page_key, MIN(TRIM(COALESCE(mo.`ITEM_NAME`,''))) AS item_label, LOWER(REPLACE(REPLACE(REPLACE(TRIM(COALESCE(mo.`ITEM_NAME`,'')),' ',''),'-',''),'_','')) AS item_key, CAST(REPLACE(REPLACE(REPLACE(COALESCE(mo.`COD`,''), '₱',''), ',', ''), ' ', '') AS DECIMAL(18,2)) AS cod_val, COUNT(*) AS n, SUM(CASE WHEN LOWER(REPLACE(REPLACE(TRIM(mo.`STATUS`),' ',''),'_','')) = 'proceed' THEN 1 ELSE 0 END) AS p from `macro_output` as `mo` where TRIM(COALESCE(mo.`PAGE`,'')) <> '' and TRIM(COALESCE(mo.`ITEM_NAME`,'')) <> '' and mo.ts_date BETWEEN 'LAST_DAY' AND 'LAST_DAY' group by mo.ts_date, LOWER(TRIM(COALESCE(mo.`PAGE`,''))), LOWER(REPLACE(REPLACE(REPLACE(TRIM(COALESCE(mo.`ITEM_NAME`,'')),' ',''),'-',''),'_','')), CAST(REPLACE(REPLACE(REPLACE(COALESCE(mo.`COD`,''), '₱',''), ',', ''), ' ', '') AS DECIMAL(18,2));
EXPLAIN select mo.ts_date AS ts_date, MIN(TRIM(COALESCE(mo.`PAGE`,''))) AS page_label, LOWER(TRIM(COALESCE(mo.`PAGE`,''))) AS page_key, MIN(TRIM(COALESCE(mo.`ITEM_NAME`,''))) AS item_label, LOWER(REPLACE(REPLACE(REPLACE(TRIM(COALESCE(mo.`ITEM_NAME`,'')),' ',''),'-',''),'_','')) AS item_key, CAST(REPLACE(REPLACE(REPLACE(COALESCE(mo.`COD`,''), '₱',''), ',', ''), ' ', '') AS DECIMAL(18,2)) AS cod_val, COUNT(*) AS n, SUM(CASE WHEN LOWER(REPLACE(REPLACE(TRIM(mo.`STATUS`),' ',''),'_','')) = 'proceed' THEN 1 ELSE 0 END) AS p from `macro_output` as `mo` where TRIM(COALESCE(mo.`PAGE`,'')) <> '' and TRIM(COALESCE(mo.`ITEM_NAME`,'')) <> '' and mo.ts_date BETWEEN 'FROM_7' AND 'LAST_DAY' group by mo.ts_date, LOWER(TRIM(COALESCE(mo.`PAGE`,''))), LOWER(REPLACE(REPLACE(REPLACE(TRIM(COALESCE(mo.`ITEM_NAME`,'')),' ',''),'-',''),'_','')), CAST(REPLACE(REPLACE(REPLACE(COALESCE(mo.`COD`,''), '₱',''), ',', ''), ' ', '') AS DECIMAL(18,2));
EXPLAIN select mo.ts_date AS ts_date, MIN(TRIM(COALESCE(mo.`PAGE`,''))) AS page_label, LOWER(TRIM(COALESCE(mo.`PAGE`,''))) AS page_key, MIN(TRIM(COALESCE(mo.`ITEM_NAME`,''))) AS item_label, LOWER(REPLACE(REPLACE(REPLACE(TRIM(COALESCE(mo.`ITEM_NAME`,'')),' ',''),'-',''),'_','')) AS item_key, CAST(REPLACE(REPLACE(REPLACE(COALESCE(mo.`COD`,''), '₱',''), ',', ''), ' ', '') AS DECIMAL(18,2)) AS cod_val, COUNT(*) AS n, SUM(CASE WHEN LOWER(REPLACE(REPLACE(TRIM(mo.`STATUS`),' ',''),'_','')) = 'proceed' THEN 1 ELSE 0 END) AS p from `macro_output` as `mo` where TRIM(COALESCE(mo.`PAGE`,'')) <> '' and TRIM(COALESCE(mo.`ITEM_NAME`,'')) <> '' and mo.ts_date BETWEEN 'FROM_90' AND 'LAST_DAY' group by mo.ts_date, LOWER(TRIM(COALESCE(mo.`PAGE`,''))), LOWER(REPLACE(REPLACE(REPLACE(TRIM(COALESCE(mo.`ITEM_NAME`,'')),' ',''),'-',''),'_','')), CAST(REPLACE(REPLACE(REPLACE(COALESCE(mo.`COD`,''), '₱',''), ',', ''), ' ', '') AS DECIMAL(18,2));
SQL
status=${PIPESTATUS[0]}
if [ "$status" -eq 0 ]; then echo 'RESULT: read. Compare it with the expected values'; else echo "RESULT: unknown (the client ended with $status)"; fi
CHECK
```

**5g. The small reads** (the main items, the days before the range, the recompute's comparison without `FOR UPDATE`, and the setting). Expected: the date indexes, or one pass for the 400 days. The last line: the unique key (`const`), or "no matching row in const table".

```bash
timeout -k 2 15 bash <<'CHECK'
set -u -o pipefail
mysql --host='DB_HOST' --port='DB_PORT' --protocol=tcp --connect-timeout=5 --batch --database='DB_NAME' 2>&1 <<'SQL' | sed -E "s/'[^']*'@'[^']*'/(account)/g"
SET SESSION STATEMENT_LIMIT;
EXPLAIN SELECT ts_date, page_key, page_label, primary_item, primary_item_key, primary_orders, primary_mode_cod, is_tie FROM daily_page_primary_item WHERE ts_date BETWEEN 'LAST_DAY' AND 'LAST_DAY';
EXPLAIN SELECT ts_date, page_key, page_label, primary_item, primary_item_key, primary_orders, primary_mode_cod, is_tie FROM daily_page_primary_item WHERE ts_date BETWEEN 'FROM_7' AND 'LAST_DAY';
EXPLAIN SELECT ts_date, page_key, page_label, primary_item, primary_item_key, primary_orders, primary_mode_cod, is_tie FROM daily_page_primary_item WHERE ts_date BETWEEN 'FROM_31' AND 'LAST_DAY';
EXPLAIN SELECT ts_date, page_key, primary_item, primary_item_key, primary_mode_cod FROM daily_page_primary_item WHERE ts_date BETWEEN DATE_SUB('FROM_31', INTERVAL 400 DAY) AND DATE_SUB('FROM_31', INTERVAL 1 DAY) ORDER BY ts_date DESC;
EXPLAIN SELECT ts_date, page_key FROM daily_page_primary_item WHERE ts_date BETWEEN 'FROM_90' AND 'LAST_DAY' ORDER BY ts_date, page_key;
EXPLAIN SELECT value FROM app_settings WHERE `key` = 'owner_private_days_epoch' LIMIT 1;
SQL
status=${PIPESTATUS[0]}
if [ "$status" -eq 0 ]; then echo 'RESULT: read. Compare it with the expected values'; else echo "RESULT: unknown (the client ended with $status)"; fi
CHECK
```

#### 6. Recent slow queries and errors

**Unknown means stop.** The numbers must be known, and each error above 0 needs an explanation that the owner accepts. **Only the last 2 MB of each file are read, and only counts and times are printed.** A missing or unreadable file is **unknown**, not 0. Use an account that can read it.

**6a. Where the slow log is:**

```bash
timeout -k 2 15 bash <<'CHECK'
set -u -o pipefail
mysql --host='DB_HOST' --port='DB_PORT' --protocol=tcp --connect-timeout=5 --batch --database='DB_NAME' 2>&1 <<'SQL' | sed -E "s/'[^']*'@'[^']*'/(account)/g"
SET SESSION STATEMENT_LIMIT;
SELECT @@GLOBAL.slow_query_log AS is_on, @@GLOBAL.long_query_time AS from_seconds, @@GLOBAL.log_output AS goes_to, @@GLOBAL.slow_query_log_file AS slow_log_file;
SQL
status=${PIPESTATUS[0]}
if [ "$status" -eq 0 ]; then echo 'RESULT: read. If it is off, or goes only to a table, recent slow queries are unknown'; else echo "RESULT: unknown (the client ended with $status)"; fi
CHECK
```

**6b. The slow queries in it.** A path without a `/` at its start is in the database's data folder: ask for the full path.

```bash
timeout -k 2 15 bash <<'CHECK'
set -u -o pipefail
file='SLOW_LOG_FILE'
if ! [ -f "$file" ] || ! [ -r "$file" ]; then echo 'RESULT: unknown (no readable file)'; exit 1; fi
tail -c 2000000 "$file" | awk '
  /^# Time: / { if (first == "") first = $3; last = $3 }
  /^# Query_time: / { n++; t = $3 + 0; s += t; if (max < t) max = t; if (10 < t) a++; if (30 < t) b++; if (60 < t) c++ }
  /from_jnts|macro_output|ads_manager_reports/ { heavy++ }
  END { printf "from %s to %s: %d slow, average %.1f s, max %.1f s, over 10/30/60 s: %d/%d/%d, lines with a heavy table: %d\n", first, last, n, n ? s / n : 0, max, a, b, c, heavy }' || { echo 'RESULT: unknown (reading failed)'; exit 1; }
echo 'RESULT: read. It covers only these times'
CHECK
```

**6c. The app's errors:** 1038 (no memory for sorting), deadlocks, lock waits, lost or refused connections, query limits, PHP limits, and this page's own warnings. The two newest log files.

```bash
timeout -k 2 15 bash <<'CHECK'
set -u -o pipefail
cd 'SITE_DIR' || { echo 'RESULT: unknown (the folder)'; exit 1; }
files=$(find storage/logs -maxdepth 1 -type f -name 'laravel*.log' | sort | tail -n 2) || { echo 'RESULT: unknown (find failed)'; exit 1; }
if [ -z "$files" ]; then echo 'RESULT: unknown (no log file)'; exit 1; fi
good=1
IFS='
'; set -f
for file in $files; do
  if ! [ -r "$file" ]; then echo "unreadable: $file"; good=0; continue; fi
  echo "$file:"
  tail -c 2000000 "$file" | awk '
    /^\[[0-9][0-9][0-9][0-9]-/ { if (first == "") first = $1 " " $2; last = $1 " " $2 }
    /\.(ERROR|CRITICAL|ALERT|EMERGENCY):/ { n["errors of any kind"]++ }
    /1038 Out of sort memory/ { n["1038"]++ }
    /1213 Deadlock/ { n["deadlock"]++ }
    /1205 Lock wait timeout/ { n["lock wait"]++ }
    /\[(2002|2006|2013)\]|server has gone away|Lost connection|1040|Too many connections/ { n["connection"]++ }
    /3024|1969|maximum statement execution time exceeded|max_statement_time exceeded/ { n["query limit"]++ }
    /Maximum execution time|Allowed memory size/ { n["PHP limit"]++ }
    /owner_private|owner-private:(warm|fill) failed/ { n["this page"]++ }
    END {
      printf "  from %s to %s\n", first, last
      m = split("errors of any kind;1038;deadlock;lock wait;connection;query limit;PHP limit;this page", names, ";")
      for (i = 1; i <= m; i++) printf "  %s: %d\n", names[i], n[names[i]]
    }' || good=0
done
if [ "$good" -eq 1 ]; then echo 'RESULT: read. It covers only these times'; else echo 'RESULT: unknown (a file could not be read)'; fi
CHECK
```

**6d. The database's own error log and the web server's:** `NGINX_ERROR_LOG` is the site's own error log (often `/var/log/nginx/error.log`). Run it for each file. Ask for the database's error log if its account can't read it. Deadlocks are only in that log if the server is set to write them there (see also 15b).

```bash
timeout -k 2 15 bash <<'CHECK'
set -u -o pipefail
file='NGINX_ERROR_LOG'
if ! [ -f "$file" ] || ! [ -r "$file" ]; then echo 'RESULT: unknown (no readable file)'; exit 1; fi
tail -c 2000000 "$file" | awk '
  /upstream timed out/ { a++ }
  /upstream prematurely closed|no live upstreams|connect\(\) (to .* )?failed/ { b++ }
  /too large body/ { c++ }
  /[Dd]eadlock/ { d++ }
  /Out of sort memory/ { e++ }
  /Too many connections|Aborted connection/ { f++ }
  END { printf "timed out (504): %d, upstream closed or down (502): %d, too large (413): %d, deadlocks: %d, 1038: %d, connections: %d\n", a, b, c, d, e, f }' || { echo 'RESULT: unknown (reading failed)'; exit 1; }
echo 'RESULT: read. It covers only the last 2 MB'
CHECK
```

#### 7. The real limits of the web

**Must pass.** The **web's** PHP version, pool limits and `serialize_precision` must be known. **The CLI's values aren't proof.** The page, PHP, MySQL and snapshot sizes must have enough room (see "The size test"). **This doesn't use `nginx -T`** and reads only known config folders, at most 200 files of at most 1 MB. It prints only limits, and the version that each web pool uses. If a config includes other folders (7a lists how many of its `include` lines point outside these folders), or another web server or proxy is used, the effective web limits are **unknown**. Ask its owner. (With Cloudflare in front, its own limit of 100 s also counts.)

**7a. nginx: the limits, and where each site sends PHP:** (Folders that don't exist are named. The rest must be readable.)

```bash
timeout -k 2 15 bash <<'CHECK'
set -u -o pipefail
if ! [ -r /etc/nginx/nginx.conf ]; then echo 'RESULT: unknown (no readable /etc/nginx/nginx.conf)'; exit 1; fi
set -- /etc/nginx/nginx.conf
for path in /etc/nginx/conf.d /etc/nginx/sites-enabled /etc/nginx/snippets /etc/nginx/modules-enabled; do
  if [ -e "$path" ]; then set -- "$@" "$path"; else echo "not there: $path"; fi
done
files=$(find -L "$@" -maxdepth 1 -type f -size -1024k | head -n 200) || { echo 'RESULT: unknown (a folder cannot be read)'; exit 1; }
if [ -z "$files" ]; then echo 'RESULT: unknown (no file)'; exit 1; fi
good=1
IFS='
'; set -f
for file in $files; do if ! [ -r "$file" ]; then good=0; fi; done
printf '%s\n' "$files" | tr '\n' '\0' | xargs -0 awk '
  { sub(/#.*/, "") }
  /^[ \t]*(fastcgi_read_timeout|fastcgi_send_timeout|proxy_read_timeout|send_timeout|client_max_body_size|client_body_timeout)[ \t]/ { sub(/^[ \t]+/, ""); print "limit: " $0 }
  /^[ \t]*fastcgi_pass[ \t]/ { v = "unknown"; if (match($0, /php[0-9]+\.[0-9]+/)) v = substr($0, RSTART, RLENGTH); print "PHP of a site: " v }
  /^[ \t]*include[ \t]/ { p = $2; if (p !~ /^(\/etc\/nginx\/(conf\.d|sites-enabled|snippets|modules-enabled)\/[^\/]*;$|\/etc\/nginx\/(mime\.types|fastcgi_params|fastcgi\.conf);$|(conf\.d|sites-enabled|snippets|modules-enabled)\/[^\/]*;$|(mime\.types|fastcgi_params|fastcgi\.conf);$)/) outside++ }
  END { print "other includes: " outside + 0 }' | sort | uniq -c || good=0
if [ "$good" -eq 1 ]; then echo 'RESULT: read. Other includes, or several values, mean that the limits are unknown'; else echo 'RESULT: unknown (a file could not be read)'; fi
CHECK
```

No line for a limit means nginx's default (60 s, or 1 MB for the body), but only if nothing else is included. `fastcgi_pass` can be a name of its own (an `upstream`), and then its PHP version says unknown.

**7b. PHP-FPM: which versions run, and the limits of each pool.** **The web's version is only known when there's exactly one running version, or when 7a names the site's one.** With several pools, the owner says which one this site uses. Then that pool's values count, then its `php.ini`. The first `RESULT` line says whether the processes could be seen.

```bash
timeout -k 2 15 bash <<'CHECK'
set -u -o pipefail
list=$(ps -eo pid=,args=) || { echo 'RESULT: unknown (ps failed)'; exit 1; }
printf '%s\n' "$list" | awk '
  $1 == 1 && $2 !~ /^\[/ && /(systemd|init)/ { all = 1 }
  $2 ~ /^php-fpm/ && $3 == "master" { n++; print "running master: " $NF }
  END { if (!all || !n) print "RESULT: unknown (no master, or not all processes can be seen)"; else print "RESULT: " n " running" }'
good=1
for dir in /etc/php/*/fpm; do
  if ! [ -d "$dir" ]; then echo 'RESULT: unknown (no PHP-FPM folder in /etc/php)'; exit 1; fi
  for file in "$dir"/php.ini "$dir"/php-fpm.conf "$dir"/conf.d/*.ini "$dir"/pool.d/*.conf; do
    if ! [ -r "$file" ]; then echo "unreadable: $file"; good=0; continue; fi
    awk '
      /^[ \t]*;/ { next }
      /^[ \t]*\[[^\]]+\][ \t]*$/ && FILENAME ~ /pool\.d|php-fpm\.conf/ { section = $1 }
      /^[ \t]*(max_execution_time|max_input_time|memory_limit|post_max_size|serialize_precision|request_terminate_timeout|pm|pm\.max_children|pm\.max_requests)[ \t]*=/ ||
      /^[ \t]*php_(admin_)?value\[(max_execution_time|max_input_time|memory_limit|post_max_size|serialize_precision)\][ \t]*=/ { print FILENAME " " section ": " $0 }
      /^[ \t]*include[ \t]*=/ && $0 !~ /pool\.d\/\*\.conf/ { print FILENAME ": another include" }' "$file" || good=0
  done
done
if [ "$good" -eq 1 ]; then echo 'RESULT: read. Another include means that the limits are unknown'; else echo 'RESULT: unknown (a file could not be read)'; fi
CHECK
```

- **No `serialize_precision` line:** PHP's built-in value is -1. But a `.user.ini` file in the site's public folder, `PHP_VALUE` from nginx, or the code can change it. 7c looks for the first two. The app's own code doesn't set it.
- **Expected:** `serialize_precision` -1 or 17, and `memory_limit`, `post_max_size` and `client_max_body_size` with the room of the size test. **No `request_terminate_timeout` line, or 0, is no limit at all** (see "The range lock").

**7c. What else could change the web's PHP values** (counts only). Expected: 0 and 0.

```bash
timeout -k 2 15 bash <<'CHECK'
set -u -o pipefail
cd 'SITE_DIR' || { echo 'RESULT: unknown (the folder)'; exit 1; }
ini=$(find public -maxdepth 1 -name '.user.ini' | wc -l) || { echo 'RESULT: unknown (find failed)'; exit 1; }
if ! [ -r /etc/nginx/nginx.conf ]; then echo 'RESULT: unknown (no readable /etc/nginx/nginx.conf)'; exit 1; fi
set -- /etc/nginx/nginx.conf
for path in /etc/nginx/conf.d /etc/nginx/sites-enabled /etc/nginx/snippets /etc/nginx/modules-enabled; do
  if [ -e "$path" ]; then set -- "$@" "$path"; else echo "not there: $path"; fi
done
files=$(find -L "$@" -maxdepth 1 -type f -size -1024k | head -n 200) || { echo 'RESULT: unknown (a folder cannot be read)'; exit 1; }
value=$(printf '%s\n' "$files" | tr '\n' '\0' | xargs -0 awk '{ sub(/#.*/, "") } /PHP_(ADMIN_)?VALUE/ { n++ } END { print n + 0 }') || { echo 'RESULT: unknown (a file could not be read)'; exit 1; }
echo ".user.ini files: $ini, PHP_VALUE lines: $value"
echo 'RESULT: read. Both must be 0, or the owner says what they set'
CHECK
```

#### 8. The cache and lock servers

**Must pass.** Expected with Redis: both answer (`role:master`), **the lock server's policy is `noeviction`**, and the cache server has about 20 MB free for each range that is open (an estimate). Run 8a **once with the cache's values and once with the locks' values** from check 0. If both are the same server, its policy also counts for the locks. Evictions on the cache server cost another read, never wrong numbers. **A server that can evict locks isn't acceptable:** a lock could end early, and two reads of the same days could run at once. The owner's plan has to cover evictions, and the clearing of the cache during a deploy. Clearing it removes every saved day and mark **and, if they are on the same server, the locks**.

**8a. Redis, for each of the two servers:**

```bash
timeout -k 2 15 bash <<'CHECK'
set -u -o pipefail
out=$(redis-cli -h 'REDIS_HOST' -p 'REDIS_PORT' -n 'REDIS_NUMBER' --raw INFO 2>&1 </dev/null) || { echo 'RESULT: unknown (redis-cli failed)'; exit 1; }
printf '%s\n' "$out" | tr -d '\r' | awk -F: '
  $1 ~ /^(role|redis_version|used_memory_human|maxmemory_human|maxmemory_policy|evicted_keys|rejected_connections|blocked_clients|connected_clients|loading)$/ { print $1 ": " $2; n++ }
  $1 == "role" { role = $2 }
  $1 == "maxmemory_policy" { policy = $2 }
  END { if (role == "" || policy == "" || n < 8) print "RESULT: unknown (an error or an incomplete answer)"; else print "RESULT: read, the policy is " policy }'
size=$(redis-cli -h 'REDIS_HOST' -p 'REDIS_PORT' -n 'REDIS_NUMBER' --raw DBSIZE 2>&1 </dev/null) || { echo 'RESULT: unknown (DBSIZE failed)'; exit 1; }
case "$size" in ''|*[!0-9]*) echo 'RESULT: unknown (an unexpected DBSIZE)';; *) echo "keys in this database: $size"; echo 'RESULT: DBSIZE read';; esac
CHECK
```

This shows that the server answers this account, not that the app's account can write there or take locks. The site already uses both stores all the time, and 6c counts its failures.

**8b. With a database cache** (only estimates by the database; it doesn't read the rows). `cache_locks` is Laravel's own name for the lock table. If check 0 showed other connections, ask.

```bash
timeout -k 2 15 bash <<'CHECK'
set -u -o pipefail
mysql --host='DB_HOST' --port='DB_PORT' --protocol=tcp --connect-timeout=5 --batch --database='DB_NAME' 2>&1 <<'SQL' | sed -E "s/'[^']*'@'[^']*'/(account)/g"
SET SESSION STATEMENT_LIMIT;
SELECT table_name, table_rows AS estimated_rows, ROUND((data_length + index_length) / 1048576) AS mb FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('CACHE_TABLE', 'cache_locks');
SQL
status=${PIPESTATUS[0]}
if [ "$status" -eq 0 ]; then echo 'RESULT: read. Two lines are needed'; else echo "RESULT: unknown (the client ended with $status)"; fi
CHECK
```

#### 9. The database's version, isolation and packets

**Must pass.** It must be known whether it's MySQL 8.x or MariaDB, and its **default** isolation. Any isolation is fine, because the reads ask for REPEATABLE READ themselves. `max_allowed_packet` needs the room of the size test.

**9a. The version. Do this first,** because the form of the other limits depends on it. It reads no table. Its limit is a hint, which MySQL follows, and MariaDB ignores (its client limit still counts there):

```bash
timeout -k 2 15 bash <<'CHECK'
set -u -o pipefail
mysql --host='DB_HOST' --port='DB_PORT' --protocol=tcp --connect-timeout=5 --batch --database='DB_NAME' 2>&1 <<'SQL' | sed -E "s/'[^']*'@'[^']*'/(account)/g"
SELECT /*+ MAX_EXECUTION_TIME(15000) */ VERSION() AS version, @@version_comment AS server;
SQL
status=${PIPESTATUS[0]}
if [ "$status" -eq 0 ]; then echo 'RESULT: read. MariaDB has its name in the version'; else echo "RESULT: unknown (the client ended with $status)"; fi
CHECK
```

**9b. MySQL:** (On MariaDB, use 9c.)

```bash
timeout -k 2 15 bash <<'CHECK'
set -u -o pipefail
mysql --host='DB_HOST' --port='DB_PORT' --protocol=tcp --connect-timeout=5 --batch --database='DB_NAME' 2>&1 <<'SQL' | sed -E "s/'[^']*'@'[^']*'/(account)/g"
SET SESSION STATEMENT_LIMIT;
SELECT @@GLOBAL.transaction_isolation AS default_isolation, @@SESSION.transaction_isolation AS session_isolation, @@GLOBAL.max_allowed_packet AS max_allowed_packet, @@GLOBAL.innodb_lock_wait_timeout AS lock_wait_s, @@GLOBAL.max_execution_time AS default_select_limit_ms, @@GLOBAL.sort_buffer_size AS sort_buffer, @@GLOBAL.innodb_print_all_deadlocks AS logs_deadlocks;
SQL
status=${PIPESTATUS[0]}
if [ "$status" -eq 0 ]; then echo 'RESULT: read. Compare it with the expected values'; else echo "RESULT: unknown (the client ended with $status)"; fi
CHECK
```

**9c. MariaDB:**

```bash
timeout -k 2 15 bash <<'CHECK'
set -u -o pipefail
mysql --host='DB_HOST' --port='DB_PORT' --protocol=tcp --connect-timeout=5 --batch --database='DB_NAME' 2>&1 <<'SQL' | sed -E "s/'[^']*'@'[^']*'/(account)/g"
SET SESSION STATEMENT_LIMIT;
SELECT @@GLOBAL.tx_isolation AS default_isolation, @@SESSION.tx_isolation AS session_isolation, @@GLOBAL.max_allowed_packet AS max_allowed_packet, @@GLOBAL.innodb_lock_wait_timeout AS lock_wait_s, @@GLOBAL.max_statement_time AS default_limit_s, @@GLOBAL.sort_buffer_size AS sort_buffer, @@GLOBAL.innodb_print_all_deadlocks AS logs_deadlocks;
SQL
status=${PIPESTATUS[0]}
if [ "$status" -eq 0 ]; then echo 'RESULT: read. Compare it with the expected values'; else echo "RESULT: unknown (the client ended with $status)"; fi
CHECK
```

These are the global values and this connection's. The app's connection could set its own when it connects. Its config (`config/database.php`) doesn't set an isolation.

#### 10. The fill is off and not scheduled

**Must pass.** **Before and after the release.** Expected before: `not set` or `off`. After: `off`. The schedule has an entry for the fill only if this value is on (`routes/console.php`, S-334.4.3).

**10a. The value that the app uses:**

```bash
timeout -k 2 15 bash <<'CHECK'
set -u -o pipefail
cd 'SITE_DIR' || { echo 'RESULT: unknown (the folder)'; exit 1; }
php -d display_errors=0 -d log_errors=0 -d opcache.enable_cli=0 <<'PHP'
<?php
// Reads the cached config only. It doesn't start the app, and nothing is written. Any error is unknown.
try {
    if (!is_file('bootstrap/cache/config.php') || !is_file('vendor/autoload.php')) exit("RESULT: unknown (the config is not cached)\n");
    require 'vendor/autoload.php';
    $config = require 'bootstrap/cache/config.php';
    $owner = $config['owner_private'] ?? [];
    $fill = array_key_exists('fill_enabled', $owner) ? $owner['fill_enabled'] : null;
    echo 'fill: ', $fill === null ? 'not set' : ($fill === false ? 'off' : 'ON'), ', files: ', array_key_exists('files', $owner) ? ($owner['files'] ? 'on' : 'off') : 'not set', "\n";
    echo $fill === null || $fill === false ? "RESULT: pass\n" : "RESULT: the fill is not off\n";
} catch (Throwable $e) {
    echo 'RESULT: unknown (', get_class($e), ")\n";
}
PHP
status=$?
if [ "$status" -ne 0 ]; then echo "RESULT: unknown (php ended with $status)"; fi
CHECK
```

**10b. No other scheduler starts it.** It looks in the files that this account can read. **If one can't be read, it's unknown.** Run it as each user that has a crontab, or ask its owner (`crontab -l` only shows this account's).

```bash
timeout -k 2 15 bash <<'CHECK'
set -u -o pipefail
count=0; good=1
if own=$(crontab -l 2>&1); then count=$(printf '%s\n' "$own" | awk '$0 !~ /^[ \t]*#/ && /owner-private:fill/ { n++ } END { print n + 0 }')
else case "$own" in 'no crontab for '*) ;; *) good=0;; esac; fi
files=$(find -L /etc/crontab /etc/cron.d /etc/supervisor/conf.d /etc/systemd/system -maxdepth 1 -type f -size -1024k | head -n 500) || good=0
IFS='
'; set -f
for file in $files; do
  if [ -z "$file" ]; then continue; fi
  if ! [ -r "$file" ]; then good=0; continue; fi
  n=$(awk '$0 !~ /^[ \t]*#/ && /owner-private:fill/ { n++ } END { print n + 0 }' "$file") || good=0
  count=$((count + n))
done
echo "lines that start the fill: $count"
if [ "$good" -ne 1 ]; then echo 'RESULT: unknown (a crontab, folder or file could not be read)'
elif [ "$count" -eq 0 ]; then echo 'RESULT: pass for these files'
else echo 'RESULT: something starts the fill'; fi
CHECK
```

**10c. After the release, the schedule itself.** This one **starts the app** (read-only) to list its schedule, so do it only when the release's caches are there. It must find the warm, so an empty or failed list never counts as a pass. Expected: `RESULT: pass`.

```bash
timeout -k 2 15 bash <<'CHECK'
set -u -o pipefail
cd 'SITE_DIR' || { echo 'RESULT: unknown (the folder)'; exit 1; }
for file in config packages services; do if ! [ -r "bootstrap/cache/$file.php" ]; then echo 'RESULT: unknown (the app has no complete cache, so it could write one)'; exit 1; fi; done
list=$(php artisan schedule:list --no-ansi --no-interaction 2>&1 </dev/null) || { echo 'RESULT: unknown (the list failed)'; exit 1; }
printf '%s\n' "$list" | awk '
  /owner-private:warm/ { warm++ }
  /owner-private:fill/ { fill++ }
  END {
    print "warm: " warm + 0 ", fill: " fill + 0
    if (warm != 1) print "RESULT: unknown (the warm is not in the list exactly once)"
    else if (fill) print "RESULT: the fill is scheduled"
    else print "RESULT: pass"
  }'
CHECK
```

#### 11. The warm's recent times

**Useful only.** If they suggest a long wait (for example, a maximum near 240 s), use stricter stop limits for the first open. **A "nothing to do" line only says that no page had asked. It doesn't prove that an update works.** It also prints the last lines, at most 5 of at most 160 characters, and without error texts.

```bash
timeout -k 2 15 bash <<'CHECK'
set -u -o pipefail
cd 'SITE_DIR' || { echo 'RESULT: unknown (the folder)'; exit 1; }
file=$(find storage/logs -maxdepth 1 -type f -name 'laravel*.log' | sort | tail -n 1) || { echo 'RESULT: unknown (find failed)'; exit 1; }
if [ -z "$file" ] || ! [ -r "$file" ]; then echo 'RESULT: unknown (no readable log)'; exit 1; fi
tail -c 2000000 "$file" | awk '
  !/owner-private:warm/ { next }
  { line = $0; sub(/failed: .*/, "failed", line); last[++total] = substr(line, 1, 160) }
  match($0, /warm in [0-9.]+ s/) { t = substr($0, RSTART + 8) + 0; n++; s += t; if (max < t) max = t; if (10 < t) a++; if (30 < t) b++; if (60 < t) c++ }
  /nothing to do/ { idle++ }
  /warm failed/ { failed++ }
  END {
    printf "%d runs with work, average %.1f s, max %.1f s, over 10/30/60 s: %d/%d/%d; nothing to do: %d; failed: %d\n", n, n ? s / n : 0, max, a, b, c, idle, failed
    for (i = (total < 5 ? 1 : total - 4); i <= total; i++) print last[i]
    if (total) print "RESULT: read"; else print "RESULT: unknown (no line of the warm)"
  }' || echo 'RESULT: unknown (reading failed)'
CHECK
```

#### 12. Alias names that become the same, with different types

**Must pass.** Expected: `conflicts` is 0. It uses the app's rule (lower case, without spaces, `-` and `_`), compares the bytes, and prints only counts. The table is small (each name once).

```bash
timeout -k 2 15 bash <<'CHECK'
set -u -o pipefail
mysql --host='DB_HOST' --port='DB_PORT' --protocol=tcp --connect-timeout=5 --batch --database='DB_NAME' 2>&1 <<'SQL' | sed -E "s/'[^']*'@'[^']*'/(account)/g"
SET SESSION STATEMENT_LIMIT;
SELECT COUNT(*) AS conflicts FROM (
  SELECT 1 FROM item_type_mappings
  WHERE COALESCE(item_name, '') <> '' AND COALESCE(item_type, '') <> ''
  GROUP BY HEX(REPLACE(REPLACE(REPLACE(LOWER(TRIM(item_name)), ' ', ''), '-', ''), '_', ''))
  HAVING COUNT(DISTINCT HEX(REPLACE(REPLACE(REPLACE(LOWER(TRIM(item_type)), ' ', ''), '-', ''), '_', ''))) > 1
) AS t;
SQL
status=${PIPESTATUS[0]}
if [ "$status" -eq 0 ]; then echo 'RESULT: read. Only 0 passes'; else echo "RESULT: unknown (the client ended with $status)"; fi
CHECK
```

PHP's `trim` also removes tabs and line breaks, and its lower case can differ for rare letters. Names with those could be missed. Otherwise the two rules are the same.

#### 13. No alias recompute of the old code is waiting or running

**Must pass.** Expected: `jobs` is 0, right before the release, with nobody saving Item Types. Without it, such a job in old code wouldn't mark its days.

**What the app's own flag means:** `item_type_mapping:recompute_pending` in the cache is removed **when a job starts**, not when it ends. A new save sets it again. So "no flag" means that nothing waits behind a job, **but it doesn't prove that no job is running.** It also becomes old after 15 minutes. That's why this check looks at the queue itself.

**13a. With a database queue:** the row of a job stays in the table, also **while it runs**, until it ends. So 0 means that none waits or runs. A row can also stay after its worker was killed, so a number above 0 needs a look. It prints no data of the jobs.

```bash
timeout -k 2 15 bash <<'CHECK'
set -u -o pipefail
mysql --host='DB_HOST' --port='DB_PORT' --protocol=tcp --connect-timeout=5 --batch --database='DB_NAME' 2>&1 <<'SQL' | sed -E "s/'[^']*'@'[^']*'/(account)/g"
SET SESSION STATEMENT_LIMIT;
SELECT COUNT(*) AS jobs FROM `QUEUE_TABLE` WHERE `queue` = 'default' AND payload LIKE '%RecomputePrimaryItemsForAliases%';
SQL
status=${PIPESTATUS[0]}
if [ "$status" -eq 0 ]; then echo 'RESULT: read. Only 0 passes'; else echo "RESULT: unknown (the client ended with $status)"; fi
CHECK
```

**13b. With a Redis queue,** a job that is running is in another key, and the payloads aren't read. So this only passes when the **whole** queue is empty. `QUEUE_KEY_1` is here the key of the alias recompute queue from check 0.

```bash
timeout -k 2 15 bash <<'CHECK'
set -u -o pipefail
key='QUEUE_KEY_1'
waiting=$(redis-cli -h 'REDIS_HOST' -p 'REDIS_PORT' -n 'REDIS_NUMBER' --raw LLEN "$key" 2>&1 </dev/null) || { echo 'RESULT: unknown (redis-cli failed)'; exit 1; }
delayed=$(redis-cli -h 'REDIS_HOST' -p 'REDIS_PORT' -n 'REDIS_NUMBER' --raw ZCARD "$key:delayed" 2>&1 </dev/null) || { echo 'RESULT: unknown (redis-cli failed)'; exit 1; }
running=$(redis-cli -h 'REDIS_HOST' -p 'REDIS_PORT' -n 'REDIS_NUMBER' --raw ZCARD "$key:reserved" 2>&1 </dev/null) || { echo 'RESULT: unknown (redis-cli failed)'; exit 1; }
case "$waiting$delayed$running" in ''|*[!0-9]*) echo 'RESULT: unknown (an unexpected answer)'; exit 1;; esac
echo "waiting: $waiting, delayed: $delayed, running: $running"
if [ "$waiting" -eq 0 ] && [ "$delayed" -eq 0 ] && [ "$running" -eq 0 ]; then echo 'RESULT: pass, if the key is the right one'; else echo 'RESULT: unknown (there are jobs, and this cannot see which ones)'; fi
CHECK
```

A key that doesn't exist also gives 0. So compare it with check 0 first.

#### 14. The known problem: waybills on two days (334-1 item 10)

**Useful only.** For the 3 days to yesterday. If the count is high, the owner decides, because the projection can already count such an order twice. **First do 14a. Only run 14b if its plan uses a `ts_date` index** (`range` or `ref`, not `ALL` or `index`). Else, skip it: it's only useful.

**14a. Its plan:**

```bash
timeout -k 2 15 bash <<'CHECK'
set -u -o pipefail
mysql --host='DB_HOST' --port='DB_PORT' --protocol=tcp --connect-timeout=5 --batch --database='DB_NAME' 2>&1 <<'SQL' | sed -E "s/'[^']*'@'[^']*'/(account)/g"
SET SESSION STATEMENT_LIMIT;
EXPLAIN SELECT COUNT(*) FROM (
  SELECT mo.waybill FROM macro_output AS mo
  WHERE mo.ts_date >= DATE_SUB('NEXT_DAY', INTERVAL 3 DAY) AND mo.ts_date < 'NEXT_DAY' AND mo.waybill IS NOT NULL AND mo.waybill <> ''
  GROUP BY mo.waybill HAVING COUNT(DISTINCT mo.ts_date) > 1
) AS t;
SQL
status=${PIPESTATUS[0]}
if [ "$status" -eq 0 ]; then echo 'RESULT: read. Compare it with the expected values'; else echo "RESULT: unknown (the client ended with $status)"; fi
CHECK
```

**14b. The count:** (an upper limit: orders that already had both days at the time of the reads count once)

```bash
timeout -k 2 15 bash <<'CHECK'
set -u -o pipefail
mysql --host='DB_HOST' --port='DB_PORT' --protocol=tcp --connect-timeout=5 --batch --database='DB_NAME' 2>&1 <<'SQL' | sed -E "s/'[^']*'@'[^']*'/(account)/g"
SET SESSION STATEMENT_LIMIT;
SELECT COUNT(*) AS waybills_on_two_days FROM (
  SELECT mo.waybill FROM macro_output AS mo
  WHERE mo.ts_date >= DATE_SUB('NEXT_DAY', INTERVAL 3 DAY) AND mo.ts_date < 'NEXT_DAY' AND mo.waybill IS NOT NULL AND mo.waybill <> ''
  GROUP BY mo.waybill HAVING COUNT(DISTINCT mo.ts_date) > 1
) AS t;
SQL
status=${PIPESTATUS[0]}
if [ "$status" -eq 0 ]; then echo 'RESULT: read'; else echo "RESULT: unknown (the client ended with $status)"; fi
CHECK
```

#### 15. The load just before the first open, and while watching it

**Must pass.** Run all of them **in the minutes before the first open**, and compare them with the site's normal numbers at the same hour. Unusual load stops the open. Then use them to watch (below). To watch, run a block again about every 20 to 30 s by hand. They don't loop.

**15a. The server:** load, CPU count, free memory, swap, and I/O waits.

```bash
timeout -k 2 15 bash <<'CHECK'
set -u -o pipefail
read -r one five fifteen rest </proc/loadavg || { echo 'RESULT: unknown (the load)'; exit 1; }
cpus=$(nproc) || { echo 'RESULT: unknown (the CPUs)'; exit 1; }
echo "load: $one $five $fifteen on $cpus CPUs"
awk '$1 ~ /^(MemTotal|MemAvailable|SwapTotal|SwapFree):$/ { print $1 " " int($2 / 1024) " MB"; n++ } END { if (n != 4) exit 1 }' /proc/meminfo || { echo 'RESULT: unknown (the memory)'; exit 1; }
first=$(awk '$1 == "cpu" { print $2 + $3 + $4 + $5 + $6 + $7 + $8 + $9, $5, $6 }' /proc/stat) || { echo 'RESULT: unknown (the CPU time)'; exit 1; }
sleep 3
second=$(awk '$1 == "cpu" { print $2 + $3 + $4 + $5 + $6 + $7 + $8 + $9, $5, $6 }' /proc/stat) || { echo 'RESULT: unknown (the CPU time)'; exit 1; }
printf '%s %s\n' "$first" "$second" | awk '{ t = $4 - $1; if (t <= 0) { print "RESULT: unknown (no CPU time)"; exit } printf "CPU in the last 3 s: %d%% busy, %d%% waiting for the disk\n", 100 * (t - ($5 - $2) - ($6 - $3)) / t, 100 * ($6 - $3) / t; print "RESULT: read" }'
CHECK
```

If the database is on another server, its load isn't in this. Ask its owner.

**15b. The database:** running queries, connections, waits for locks and deadlocks (MariaDB has its own counter for those; on MySQL, the error log or 15c shows new ones).

```bash
timeout -k 2 15 bash <<'CHECK'
set -u -o pipefail
mysql --host='DB_HOST' --port='DB_PORT' --protocol=tcp --connect-timeout=5 --batch --database='DB_NAME' 2>&1 <<'SQL' | sed -E "s/'[^']*'@'[^']*'/(account)/g"
SET SESSION STATEMENT_LIMIT;
SHOW GLOBAL STATUS WHERE Variable_name IN ('Threads_running', 'Threads_connected', 'Max_used_connections', 'Aborted_connects', 'Slow_queries', 'Innodb_row_lock_current_waits', 'Innodb_row_lock_waits', 'Innodb_deadlocks', 'Sort_merge_passes');
SELECT @@GLOBAL.max_connections AS max_connections;
SQL
status=${PIPESTATUS[0]}
if [ "$status" -eq 0 ]; then echo 'RESULT: read. Compare it with the expected values'; else echo "RESULT: unknown (the client ended with $status)"; fi
CHECK
```

**15c. The heavy queries that are running now** (counts and the longest time, no texts). **If `visible` is clearly lower than `Threads_connected` in 15b, this account can't see the queries of others. Then the heavy ones are unknown, not 0.** On MySQL, `PROCESS` lets an account see them.

```bash
timeout -k 2 15 bash <<'CHECK'
set -u -o pipefail
mysql --host='DB_HOST' --port='DB_PORT' --protocol=tcp --connect-timeout=5 --batch --database='DB_NAME' 2>&1 <<'SQL' | sed -E "s/'[^']*'@'[^']*'/(account)/g"
SET SESSION STATEMENT_LIMIT;
SELECT COUNT(*) AS visible,
  SUM(id <> CONNECTION_ID() AND info LIKE '%macro_output%') AS macro_output_now,
  SUM(id <> CONNECTION_ID() AND info LIKE '%from_jnts%') AS from_jnts_now,
  SUM(id <> CONNECTION_ID() AND info LIKE '%ads_manager_reports%') AS ads_now,
  MAX(IF(id <> CONNECTION_ID() AND info REGEXP 'macro_output|from_jnts|ads_manager_reports', time, 0)) AS longest_heavy_s,
  SUM(state LIKE '%lock%') AS waiting_for_locks
FROM information_schema.processlist;
SQL
status=${PIPESTATUS[0]}
if [ "$status" -eq 0 ]; then echo 'RESULT: read. A lower number of visible connections than in 15b means unknown'; else echo "RESULT: unknown (the client ended with $status)"; fi
CHECK
```

**15d. The two chatbot queues.** With Redis, use the host, port, database and keys of the **chatbot queues** from check 0. LLEN only reads a length. **A key that doesn't exist also gives 0, so compare the keys with check 0 first.**

```bash
timeout -k 2 15 bash <<'CHECK'
set -u -o pipefail
first=$(redis-cli -h 'REDIS_HOST' -p 'REDIS_PORT' -n 'REDIS_NUMBER' --raw LLEN 'QUEUE_KEY_1' 2>&1 </dev/null) || { echo 'RESULT: unknown (redis-cli failed)'; exit 1; }
second=$(redis-cli -h 'REDIS_HOST' -p 'REDIS_PORT' -n 'REDIS_NUMBER' --raw LLEN 'QUEUE_KEY_2' 2>&1 </dev/null) || { echo 'RESULT: unknown (redis-cli failed)'; exit 1; }
case "$first" in ''|*[!0-9]*) echo 'RESULT: unknown (an unexpected answer)'; exit 1;; esac
case "$second" in ''|*[!0-9]*) echo 'RESULT: unknown (an unexpected answer)'; exit 1;; esac
echo "waiting jobs: $first and $second"
echo 'RESULT: read'
CHECK
```

With a database queue:

```bash
timeout -k 2 15 bash <<'CHECK'
set -u -o pipefail
mysql --host='DB_HOST' --port='DB_PORT' --protocol=tcp --connect-timeout=5 --batch --database='DB_NAME' 2>&1 <<'SQL' | sed -E "s/'[^']*'@'[^']*'/(account)/g"
SET SESSION STATEMENT_LIMIT;
SELECT
  (SELECT COUNT(*) FROM `QUEUE_TABLE` WHERE `queue` = 'QUEUE_1' AND reserved_at IS NULL AND available_at <= UNIX_TIMESTAMP()) AS first_queue,
  (SELECT COUNT(*) FROM `QUEUE_TABLE` WHERE `queue` = 'QUEUE_2' AND reserved_at IS NULL AND available_at <= UNIX_TIMESTAMP()) AS second_queue;
SQL
status=${PIPESTATUS[0]}
if [ "$status" -eq 0 ]; then echo 'RESULT: read'; else echo "RESULT: unknown (the client ended with $status)"; fi
CHECK
```

**Before the fill is ever used** (not part of this release): 15b ten times, some seconds apart, at a normal time and at about 03:15 Manila. `fill_max_queries` (6) should be above a quiet night's `Threads_running` and below a busy time's.

#### Read-only checks after the release

They have the same rules. **Must pass:** 1 (with the released commit), **3b**, 4, 8, 10a, 10b and 10c. **Must be known:** 0, 6 and 15. **Useful:** 11, also the morning after. (The nightly refresh at 03:50 shouldn't make 14 days "changed" if nothing really changed.) And:

**A1. The day files, after the first open.** **Unknown means stop.** Expected: about 151 files for /owner/private's range (up to 247 for /item's), one owner (the user of 4a), and 0 old temporary files.

```bash
timeout -k 2 15 bash <<'CHECK'
set -u -o pipefail
cd 'SITE_DIR' || { echo 'RESULT: unknown (the folder)'; exit 1; }
dir=storage/app/private/owner-private-days
if ! [ -d "$dir" ] || ! [ -r "$dir" ] || ! [ -x "$dir" ]; then echo 'RESULT: unknown (no readable folder)'; exit 1; fi
find "$dir" -maxdepth 1 -type f -name 'v2-*' -printf '%s %u\n' | awk '{ n++; s += $1; owners[$2]++ } END { printf "files: %d, %.1f MB\n", n, s / 1048576; for (o in owners) print "owner " o ": " owners[o] }' || { echo 'RESULT: unknown (find failed)'; exit 1; }
old=$(find "$dir" -maxdepth 1 -type f -name '*.tmp-*' -mmin +60 | wc -l) || { echo 'RESULT: unknown (find failed)'; exit 1; }
echo "temporary files older than an hour: $old"
echo 'RESULT: read'
CHECK
```

**A2. Whether the cache ever refused a mark.** **Unknown means stop.** Expected: 0. 1 means that it happened at some time. It's safe, but the owner should know.

```bash
timeout -k 2 15 bash <<'CHECK'
set -u -o pipefail
mysql --host='DB_HOST' --port='DB_PORT' --protocol=tcp --connect-timeout=5 --batch --database='DB_NAME' 2>&1 <<'SQL' | sed -E "s/'[^']*'@'[^']*'/(account)/g"
SET SESSION STATEMENT_LIMIT;
SELECT COUNT(*) AS refused FROM app_settings WHERE `key` = 'owner_private_days_epoch';
SQL
status=${PIPESTATUS[0]}
if [ "$status" -eq 0 ]; then echo 'RESULT: read'; else echo "RESULT: unknown (the client ended with $status)"; fi
CHECK
```

**After the page's update has ended,** 15c should show no heavy query that this page started, and 11 should have a line of the warm **with work and 0 missing** for that range. Only after that does a "nothing to do" line say something: that no more work is asked for. It can come up to 10 minutes after a failed update. While other people have the pages open, both can show their work.

**That the files can't be opened from the web** is covered by S-334.3.3 (403 or 404 without a signature). Trying it on the live site would be a request to it, so it's in the list below.

#### Opens and saves (each needs the owner's approval)

**These aren't read-only.** Opening a page can start reads and background work. Saving a snapshot stores one for good. **None of this starts before the owner has approved the first open with its limits, one by one:**
1. **The first open of one range on one site**, watched as described below.
2. /item's other range, separately, when the first one is complete and the server is normal. While it loads, no item, HOLD, total or zero shows. A change of dates clears them at once. If HOLD fails, it says "HOLD unavailable" with "Load HOLD again", never 0.
3. /item/photo: "Calculating..." and then its list. Without a valid HOLD answer, there is no list but an error.
4. Reload every open /owner/private, /item and /item/photo tab once (each reload is another open).
5. A request for a day file's address (`/storage/owner-private-days/v2-ads-LAST_DAY.json`), with a limit of 15 s. Expected: 403 or 404, never 200.
6. **Saving a snapshot on the live site needs a separate approval. There is no test snapshot on it, and none is needed:** the tests and the size test run outside production.
7. The same on the second site, also if the first one had no problems.

#### Watching the first open

**These limits are the review's suggestions. The owner has to approve them before anyone opens a page.** They're for safety and aren't proven server limits. **The local first-open times don't prove that live is safe, or that a request ends within 60 s.**

- **Open one range on one site first** (/owner/private's default range). Don't open /item's different range until the first page has a complete answer and the server is normal. **Other people can still open other ranges at the same time, so watch them too.**
- **Before it:** check 15 is normal, check 7's real limits are known, and someone who can decide is there.
- **If a limit is reached: open no more ranges, save the times and errors, and ask the owner.** Don't open another page, try again, start the fill, clear the cache, or stop MySQL queries. Don't roll back either, except with an **approved** rollback plan. A rollback of the code may not stop a query that is running.
- **Closing the tab doesn't stop the work at once:** the current query goes on, and the warm can work on that range for a while (up to 10 minutes after the last question, in runs that start no new read after 240 s).

| Stop and investigate if... (suggestion) | How to watch it | What it shows | What it doesn't prove |
|---|---|---|---|
| **A request takes over 20 s** | The browser's Network tab: the time of each `item-summary` request, and the total wait | The normal work of a request is about 5 s plus the read it has begun, so one read is slow | That a shorter request is safe, or that the next one stays under the web's limit. The warm's reads aren't in that tab |
| **A heavy query or wait lasts over 30 s.** One that gets close to the web server's real limit (7a and 7b) is **urgent** | 15c (`longest_heavy_s`, `waiting_for_locks`) and 15b (`Innodb_row_lock_current_waits`) | A long read or lock wait at that moment | Which page started it. Between two looks, anything can be missed. Not visible means unknown |
| **Any 502 or 504** | The Network tab, and 6d before and after | The web server gave up, or lost PHP | That the query has stopped: it can go on |
| **Any new 1038 error or deadlock** | 6c, and 6d with the database's log, before and after. 15b on MariaDB | The query failed, or a writer had a conflict | That there was none: a log that isn't read, or that doesn't record them, shows nothing |
| **An unexpected eviction** | 8a on **both** servers: `evicted_keys` before and after (from when you looked) | A full server removed keys. On the cache, that costs reads. On the locks, two reads can run at once | Which keys, or that it's caused by this page. 0 new ones says nothing about the next minute |
| **The 202 progress doesn't move** | The `ready` value (or "N% ready") of each 202 | Nothing was saved between the questions: a long read, a failure, or another process has the lock | Which of these. The page itself only stops after 5 minutes without progress, but stop and look before that |
| **CPU stays near full,** or free memory falls, or the disk wait rises | 15a, again and again | The app server is busy | That this page causes it, or how busy another database server is |
| **Database activity stays well above its normal busy level** | 15b (`Threads_running`, connections) and 15c, compared with the site's numbers at the same hour | More work at once than normal | The cause, or a safe number: no limit has been measured |
| **Either chatbot queue grows for 2 minutes** | 15d, about every 20 to 30 s: each queue by itself | Customers wait longer for replies | The cause. A short peak can be normal, and delayed jobs aren't counted |
| **PHP-FPM requests wait** | If its status page or log is set up, its owner watches `listen queue` and `max children reached` | No free web process, so all pages of that site get slower | It's **unknown** if there's no status page. This release doesn't add one |
| **New errors of the app or the web server** | 6c and 6d before and after | Something else went wrong | That an unread log is clean |

**After the complete answer:**
1. Its time, range and totals make sense: the line says "Updated" or a newer state with a time, the dates are the chosen ones, and the totals are close to those before the release.
2. The warm has no more work for it (see above), the chatbot queues are normal, and the Network tab has no new update requests.
3. Then, separately, /item's other range with the same limits. Then reload all old tabs.
4. Do the same on the second site, with the same care.

#### The full run and Node

- **The full run that counts for the release must have 0 skipped Node tests.** All Node tests skip themselves when Node isn't there, so without this, "OK" can mean that the hash through Node, the pages' states, HOLD and the snapshot rules **weren't tested at all**. In the two folders of this spec, the only skip without Node as its reason is `ReturnedQueryPerfTest` (`PERF_220`). The skipped test of every other run must also be named, and none may say "node not found".
- **Use the live web's PHP version and `serialize_precision`** from check 7, not the CLI's or this computer's: `php -d serialize_precision=VALUE vendor/bin/phpunit` with that version. S-334.9.10 itself runs with -1 and 17. If the web has another value, add it there first. If the version or the value is unknown, this doesn't pass.
- Here, the tests ran on PHP 8.4.16 with its own precision, which isn't the web's if the live web differs.

#### The size test

**One test outside production** (S-334.9.13, on this computer with SQLite, through the real save route). **There's never a test snapshot on a live site.** The rows are copies of a real one from the test data. Each has four notes (action, Claude, CEO and RTS comment) with quotes, line breaks, "ñ" and emoji. The request has the rows once. The stored JSON has them **twice** (`rows` and `rows_json`). The second copy is JSON inside JSON, so its quotes and special characters are escaped again:

| Rows | Request | Stored, with both copies |
|---|---|---|
| 150 pages without notes | 0.39 MB | 0.82 MB |
| 150 pages, four notes of 1,000 characters each | **1.15 MB** | **3.08 MB** |
| 300 pages, four notes of 2,000 characters each | **3.83 MB** | **10.68 MB** |

- **So nginx's default of 1 MB for a request isn't enough room**, and what is stored can be about 2.8 times the request. The earlier "0.4 MB and 0.8 MB" was only for rows without notes.
- **What has to have room (suggestion, for the owner to accept):** `client_max_body_size` and `post_max_size` for at least **8 MB**, and `max_allowed_packet` for at least **24 MB**. That's about twice the largest row of this table. If a site has more pages, or longer notes, repeat the test with its numbers (in the test, outside production).
- **`memory_limit`:** the whole test process, with all three cases, peaked at 148 MB (on the CLI, with PHPUnit and SQLite). **This isn't the memory of one web request**, so it doesn't prove that a web limit is enough. A limit of 128 M or less needs a closer look before anyone saves a large snapshot.
- If a limit is too small, the save fails (413 or an error) and stores nothing. It can't store a part of the rows. With MySQL's JSON column, the size on the disk can differ from these numbers.

### How these checks were checked

**None of them was run on a server, and no server, network or real database was used.** Three scripts (not in the repository) took the blocks **from this file, exactly as people copy them**. All of it ran on this computer (Windows with Git Bash 5.2.37, PHP 8.4.16 and Node 24.13.1).

**1. The text of each block** (44 of 44 pass; 21 of them have SQL, and 2 have PHP). For each one:
- **Every UPPERCASE name was replaced by a made-up value. Then `bash -n` parsed the whole block, and again the script inside its heredoc.** The second one is needed: bash doesn't look inside a quoted heredoc, so a broken inner script passes the first one.
- `php -l` parsed the PHP.
- The whole block is in one `timeout -k 2 15 bash <<'CHECK'`, so the limit covers every command and pipe. It ends, and has `RESULT` lines.
- **Every heredoc is quoted** (`CHECK`, `SQL` and `PHP` only). There's **no backtick in any shell part**, and no `mysql -e`. Backticks are only in the quoted SQL heredocs.
- **There's no output redirect at all**, not even to `/dev/null`, only `2>&1`. No `>` is in any shell or awk part, and no awk starts a command, writes or uses `getline`.
- **There's no `<...>` placeholder**, in a block or in the text. Outside the SQL, a name is always a whole text between single quotes, never part of one or of a printed label. Every name is in the table of names and is used.
- **SQL:** exactly the one `mysql` call with the host, port and database. The first line is the database's limit (only `VERSION()` in 9a has it as a hint). Only `SELECT`, plain `EXPLAIN` and `SHOW GLOBAL STATUS`. No `ANALYZE`, `FOR UPDATE`, `OUTFILE`, writes, locks, `SLEEP`, or commands of the client.
- **PHP:** only the cached config and Composer's autoloader are loaded. It doesn't start the app, open `.env`, or write, print or encode whole arrays. No output has a username, password or URL.
- **Redis:** only `SCAN`, `INFO`, `DBSIZE`, `LLEN` and `ZCARD`, always with the exact host, port and database, and never with input from the script. **git:** always with `--no-optional-locks` and without its file watcher. No `nginx -T`, `tinker`, `sudo`, or commands that change, stop or clear something.
- Each numbered check has exactly one mark. No command to paste is outside a block.

**2. That this checker really finds mistakes.** **34 of 34** unsafe changes were found, each in its own copy: unquoted heredocs, SQL with `-e` and backticks, `<...>` names, output to files and to `/dev/null` (also from awk), awk that starts a command, a limit for only the first command, SQL without its limit, `EXPLAIN ANALYZE`, `DELETE`, `OUTFILE`, `FOR UPDATE`, `KEYS`, Redis without its server or with the script as its input, git without its flag, `nginx -T`, `tinker`, `sudo`, PHP that prints the URL or password, starts the app or writes, code that doesn't parse (PHP and the inner bash), a missing `RESULT`, a command outside a block, a missing mark, and wrong names.

**3. What the blocks really answer, with fake commands and made-up files.** `mysql`, `redis-cli`, `ps`, `crontab`, `findmnt`, `sleep`, `nproc` and `php artisan` were fakes. The git repository, the config, logs, `/proc` files and nginx, FPM and cron folders were made up, and the real folders' paths were replaced by them. **196 of 196 expectations hold:**
- **All 21 SQL blocks send their client exactly the SQL that is written, with all backticks,** and only the host, port and database are on its command line. When the client fails, its account and host are hidden, and the result is unknown.
- **Check 0** prints each host, port and database for separate values and for URLs (cache, locks and database), also when the locks follow the cache's connection. With a secret in the host, a broken URL, a socket, a missing port, several hosts, no such connection, an error, or a config that isn't cached, it says unknown. **The made-up username and password never appeared in any output**, and neither did any URL.
- **Check 2b:** pass, v2 keys that are left, an empty server, `NOAUTH` with exit code 0, a failure, an empty answer, an error in the second step, another kind of key, and a scan that doesn't end. Only the first one passes. A block that reaches its own (shorter) limit has no result.
- **The processes:** the complete list, old processes, hidden processes, hidden texts, only this account's, a container, an empty list, no web process, and `ps` that fails. The check, its `grep` and its shell are never counted. The scheduler's user: the same, a different one, none, and two web users.
- **Check 1 doesn't change git's index**, in a case where a normal `git status` would refresh it. It finds another commit, a changed file, a new file, a name that wasn't replaced, and no repository. **Check 0 and 4b changed no file** of the made-up site. The other blocks have no way to write one (part 1).
- **Logs:** their counts and times, missing, unreadable or empty logs, and errors without the text after them. **The queues, Redis information, fill, schedule, cron, nginx, FPM and load:** right, wrong, missing and failing answers. **A failure never became 0 or a pass.**

**What this doesn't prove:**
- **The blocks on a real Linux server:** its `ps`, `stat`, `df`, `findmnt`, awk (mawk or gawk), `/proc`, permissions and real logs can differ. So can a real MySQL, MariaDB or Redis. Their SQL wasn't run in any database in 334-4. (The heavy queries in check 5 are the app's own SQL. 334-3 took them from the app's queries on MySQL 8.0.42.)
- **`timeout`** stops the local client, but the server may still finish a query. That's why each SELECT has the database's own limit. On MariaDB, 9a only has the limit of its client.
- That the values someone puts in are right, that all config includes can be read, or what happens between two looks. **The client's own settings file (`~/.my.cnf`) isn't checked.** If it has a `tee` line, the MySQL client writes its output to that file. Its owner has to check that first.
- `unknown` lines need a person. A block can't know whether a missing file is normal on that server.

### Turning the nightly fill on and off (out of scope here; not turned on)
- **On:** do checks 4, 8, 9 and 15 above and run `php artisan owner-private:fill` once by hand at a quiet time, as the scheduler's user (this version only: it has the time limits). Then set `OWNER_PRIVATE_FILL=true` in the site's env file (1, on and yes also work; any other value leaves it off) and run `php artisan config:cache`. `php artisan schedule:list | grep owner-private:fill` should show `15 3 * * *` with Asia/Manila. The next day, `grep "owner-private:fill" storage/logs/laravel-*.log | tail` has one line for the night, with how many were read, how many are left, and why it stopped. If it often says that the database is busy at that time, compare with check 15 before changing the limit. If it often ends after two skipped days, the database is too slow for it at that time.
- **Off:** set it to `false` or remove it, then run `php artisan config:cache`. A run that has already started ends by itself, at the latest after 20 minutes and its last step (about 6 minutes at most), or when a page asks for a range.

### Files the Incepxion cherry-pick touches
- **334-4 only (on top of d3c9eb2f):** new are resources/views/item/_hold_js.blade.php and tests/Feature/Item/HoldAnswerTest.php. Changed are app/Services/OwnerPrivate/SummaryDays.php, resources/views/owner/{_summary_load_js, private}.blade.php, resources/views/item/{index, photo, _agg_cells, _table_old, _table_order, _table_sales, _table_suppliers}.blade.php, tests/Feature/Item/{ItemPageTest, ItemStatusLineTest, PageAnswersTest, SuppliersGroupTest}.php, tests/Feature/OwnerPrivate/{InstantPageTest, SnapshotUpToDateTest}.php, tests/js/private-load.cjs, and the docs. **Both pinned-hash tests (ItemPageTest and SuppliersGroupTest) change again.** Their old hashes are still checked on the way. I didn't look at the two combined branches.
- **New:** app/Services/OwnerPrivate/{DayFiles, QuietCheck, QueryLimit, SnapshotRecords}.php, resources/views/owner/{_summary_load_js, _waiting_clock_js}.blade.php, resources/views/item/_hold_js.blade.php, app/Console/Commands/OwnerPrivateFill.php, tests/Feature/OwnerPrivate/{SavedDaysTestCase, SavedDaysTest, SavedDaysOrderTest, SameTimeTest, WholeAnswerTest, DayFilesTest, OwnerPrivateFillTest, InstantPageTest, InstantSpeedTest, SnapshotUpToDateTest}.php, tests/Feature/Item/{HoldAnswerTest, ItemPagesTestCase, ItemStatusLineTest, PageAnswersTest}.php, docs/specs/334-*
- **Changed:** app/Services/OwnerPrivate/SummaryDays.php, app/Services/{DailyPrimaryItemService, ItemAliasResolver, RtsProjection}.php, app/Services/OrderEncode/LiveOrder.php, app/Http/Controllers/{OwnerPrivateController, OwnerPrivateSnapshotsController}.php, app/Console/Commands/OwnerPrivateWarm.php (a comment), config/owner_private.php, routes/console.php, resources/views/owner/{private, private-snapshot-show, _claude_action_modal_js}.blade.php, resources/views/item/{index, photo, _table_old, _table_order, _table_sales, _table_suppliers, _agg_cells}.blade.php, phpunit.xml, tests/Feature/OwnerPrivate/{SummaryDaysTestCase, SummaryLoadingTest}.php, tests/js/private-load.cjs, tests/Feature/Item/{ItemPageTest, SuppliersGroupTest}.php, qa/stories.md
- SummaryDaysTest and WarmOnlyWhenAskedTest change in the middle of the branch (a9d1bcaa) and go back in 4ba8b57d, so the end result is no change. resources/views/item/_table_old.blade.php changes in 4b79d3c6, goes back in adf6ed5a, and changes on purpose in 638d70a5 (A9).
- Specs 326 and 332 must be there first. Nothing in this change is for one site only.
- **Likely conflicts:** qa/stories.md (the end of the file), phpunit.xml, the eight hashes in SuppliersGroupTest and the one in ItemPageTest if that site's /item page is different. In that case, check first that the old hashes match with the old views, then update them there. Don't copy Likha's hashes. **phpunit.xml must get both lines**, or tests could read each other's day files.

## Not verified

- **MySQL:** the isolation, two connections, the locking reads of two recomputes, a connection lost at the commit, the lock waits, and the opens were tested on a local **8.0.42** (the 334-2 section). For 334-3, the classes, the opens and two ranges at once ran again on it, with 0bece45d. After that, fba25292 changed only which reads join an update's list, without SQL, and it was only run on SQLite. **334-2's two-connection tests (isolation, `KILL` at the commit and lock waits) were not repeated:** 334-3 doesn't change the code they test, and their scratch files were gone. **Not** on 8.4, with the live data and load, or with a database cache in the same connection. A query that MySQL really stops wasn't tested either (the tests use its error texts and codes). The fill's real statements that set its limit and put it back ran on 8.0.42 without an error, but no test read the values on the server.
- **334-4 wasn't run on MySQL,** because no SQL, lock or saved data changed. F6's test uses one process. Two real processes (the warm, and a web request between its copy and its lock) weren't run.
- **The release checks on a server:** nobody has run them. "How these checks were checked" says what was checked here, and what it doesn't prove.
- **Postgres, Redis and other stores:** the tests use SQLite, and the local MySQL runs also used a cache in memory. Real Redis or database-cache calls, evictions, locks or counters, and the two busy looks on a real server weren't run.
- **Processes:** the recompute that waits ran as a real second process. In 334-3, two real processes read two ranges at once (on MySQL, with a shared file cache). Two that read the **same** range at the same time, two ranges without common days, more than two ranges, and two app servers weren't run. The order tests run one read inside the other in one process, and "killed" means that the code after the commit isn't run. **A6's two cases weren't run, as asked.** They follow from the code. A request that is really killed while it holds the range lock wasn't run either (A4).
- **Files:** Linux permissions with two users, a full disk and a server crash while a file is being written. The tests use a folder that can't be created, a short write, and broken files. Nothing forces a finished file from memory to the disk before the rename. After a power loss, an incomplete file fails its checksum and is ignored.
- **The pages:** a real browser (layout, scrolling, hidden tabs, back and forward) and a real screen reader. The code of /owner/private, /item and /item/photo ran in node (the timers with a clock that the test moves, so real browsers' slower timers in the background weren't tried), and the preview wasn't checked by eye. That a computer that slept ends "Updated" within about 5 s follows from the code and wasn't tried. This includes where the reason next to Save Snapshot goes in the header on narrow screens.
- **HOLD and the other requests:** a real network that stops without an error, and a real login page or 419 in a browser, weren't tried. The fake answers have the same statuses and contents. How often HOLD fails on a live site isn't known.
- **Live numbers for N4 and N5:** how long the first open takes on a live site (also /item's up to 62 days), and how often a newer answer can't be saved there because another range read the same day, isn't known. **The limits of the live servers (PHP-FPM, web server, body, packets, memory and evictions) aren't known either.** Checks 7 and 8 print them. All blocks were tried with fake commands and made-up files on this computer (see "How these checks were checked"), but not on Linux. Old tabs' own code wasn't run. What it does with a 503 comes from reading 548d702e.
- **The hash through Node:** the tests use the Node of this computer, which parses and writes JSON by the same standard as browsers. Other browsers weren't tried, and nor was a live PHP with other settings than `serialize_precision` -1 or 17.
- **The full suite:** it wasn't run. The sizes with 150 pages are estimates. How often an alias change really leads to "Calculating..." on the larger site isn't known.
