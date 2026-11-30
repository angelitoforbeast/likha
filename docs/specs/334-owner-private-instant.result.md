# Result: spec 334 /owner/private shows its last saved numbers at once, then updates them

**Status:** in progress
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

## Evidence per done-when item

## Story changes

## Rulings

## Merge danger
