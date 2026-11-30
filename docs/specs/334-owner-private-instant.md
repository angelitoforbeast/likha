# 334 - Owner private shows its last saved numbers at once, then updates them

**Project:** Likha (Laravel), /owner/private. The same code will also run on Incepxion.
**Shape:** change · **Weight:** bounded · **Risk tier:** medium (the owner's numbers)

## Why
The owner wants /owner/private to open very fast every time. Specs 326 and 332 save the heavy reads per day, and read in the background only for ranges that a page opened. Four things still make an open slow:
1. When a day is marked as changed (a new order, an edit, an import or an ads sync), its saved numbers count as missing. The page then shows "Calculating..." and no rows until the whole range is ready, even when it has slightly older numbers for every day.
2. A new day has no saved numbers until somebody opens the page.
3. The saved days are only in the cache. If it is lost, the whole range has to be computed again.
4. Closing the edit window reads the whole range again (refresh=1), even when nothing was saved.

## Decisions already made (do not reopen)
| Topic | Decision |
|---|---|
| Show at once | When every day of the range has saved numbers, even old or marked as changed, the request answers from them without any heavy read (orders, ads, J&T or projection) and marks the answer as updating. Today's numbers work the same way: the last saved ones show first. The day or days that need it are then read in the background. The page updates by itself when they are ready. |
| What the page says | While it updates: `Updating... numbers as of <time>`. When done: `Updated <time>`. Both times are in Manila time, as Y-m-d H:i. "As of" is the oldest time among the day parts the numbers use that are marked as changed, or older than the present limits for recent days and today. If the update fails, the numbers stay, with `Could not update. Numbers as of <time>.` and "Try again". Never show partial totals: the numbers are either the complete saved ones or the complete new ones. |
| No saved numbers for a day | Only then does the page show "Calculating... (N% ready)", as now. It never shows a total with a day missing. |
| Never mix up | A saved day is used only for the same part, day and stored shape (VERSION). Its numbers are never shown as up to date when the day is marked as changed, when its sender mappings have changed, or when it is older than the present limit. Once a newer result is saved, an older one can never replace it, not even from a slow reader that started earlier. |
| A day marked again during a read | If a day is marked as changed while it is being read, its result may be saved, but the day stays marked as changed and is read again. |
| A copy that survives the cache | Each saved day is also kept as a file on the app's private local disk (never in public), with its part, day, VERSION, marks and time. It is written to a temporary file and then renamed, so a half-written file is never read. A missing, broken, or different-shape file is ignored and never breaks the page. When the cache has no entry, the file is used for the first numbers, and its day is then read again, unless the marks prove that it is still current. The marks must not be lost in a way that makes an old file look current. Files of days that no range can use are removed (say which days, and why). No new table or package. |
| Preparing new days | A new command, `owner-private:fill`, computes the days of the page's default range (30 days to yesterday, plus the J&T and projection days that range needs) that have no saved numbers. It works in small steps with a pause between them, stops after a set time, continues from there next time, and stops early when the chatbot or the database is busy. Find a light, safe way to tell (for example, the number of the app's active queries, or the size and wait of the chatbot queues), and explain it. The nightly schedule is off by default and is turned on only by one config value. It runs at a set quiet time (default 03:15 Manila), one at a time. |
| After an edit | Closing the edit window without a save reads nothing again. After a save, the page reloads its normal numbers (saved days plus the values that are read live), without refresh=1. The Refresh button still re-reads every day of its range. Until the new numbers are ready, it shows the old ones with `Updating...`. |
| Other pages | /item and /item/photo also answer from the saved numbers at once when every day has them, and ask for the update. When a day has none, they compute it as now. Their response's shape stays the same, apart from added fields. |
| Same numbers | Once the update is done, every number equals a full new computation, as today. The item-summary rows keep their keys, values and order. New information goes only in new fields outside the rows. |

## Threat model
Owner-only pages, as today. The files hold business numbers: they stay on the private disk, their names use only the part, day and version, and no route serves them. Read their content only as plain data (JSON), and check its shape before use; never use unserialize. No new route or permission.

## Stories
**S-334.1 First numbers**
- 1.1 happy: all days are saved and some are marked as changed. The request answers 200 with the saved numbers, runs no heavy query (count them), and says it is updating and since when. The next warm reads only the days that need it. The following poll gives the new numbers, equal to a full computation.
- 1.2 happy: all days are saved and fresh. One request answers with `Updated <time>`, runs no heavy query and asks for nothing.
- 1.3 happy: today's saved numbers are shown first and updated afterwards.
- 1.4 edge: one day never had numbers. The page shows "Calculating..." and no totals, as now.
- 1.5 edge: a mapping change. The old J&T numbers show with "Updating...", never as up to date.
- 1.6 edge: several open ranges, two tabs with the same range, and a range that changes while an update runs. An answer for an old range never replaces the newest range's numbers.
- 1.7 negative: a read fails or takes too long. The old numbers stay, with the message and "Try again". Today's number is also never shown as new after a failed read. A failed J&T or projection read never saves or shows empty columns as new numbers. (Today such a failure leaves those columns empty for that answer. With saved numbers for that day, use those instead. Without any, keep today's behaviour and write it in the result.)

**S-334.2 Right order**
- 2.1 a slow reader that started first and finishes last never replaces the newer result, in the cache or the file. Test this with controlled order, not sleeps.
- 2.2 a day marked as changed during its read stays marked, and is read again.
- 2.3 `Refresh`, a full mark of every day (touchAll) and a VERSION change work as today. An entry with the old VERSION is never shown.

**S-334.3 Files**
- 3.1 happy: with the cache emptied, the first open shows the numbers from the files with "Updating...", and then the new ones. The marks for "changed" survive, or their loss makes the day be read again.
- 3.2 edge: a missing folder, no write permission, a full disk, a broken or half-written file, a wrong shape or version, and two writers at once. The page works, with one warning in the log at most per run or request, and never with wrong numbers.
- 3.3 the files are on the private disk, hold no names outside their data, and the unused ones are removed as decided.

**S-334.4 Filling**
- 4.1 happy: the command fills only the days without numbers, in steps, and continues later from where it stopped. Running it again reads nothing.
- 4.2 edge: it stops when the system is busy, when the time is up, or when another run or an open page holds the lock. It never starts a second heavy read at the same time.
- 4.3 the schedule: off by default. With the config value on, it is the one nightly run, one at a time, at the set time in Manila time.

**S-334.5 Page**
- 5.1 the node test of load() covers: saved numbers shown first, polling until updated, one timer at a time, no flicker or scroll jump, the failed update, a never-computed day, changing the range, and leaving the page.
- 5.2 closing the edit window without a save sends no request. After a save, it sends one normal request. Refresh sends refresh=1, as today.
- 5.3 all new text is English and is announced to screen readers politely (aria-live).
- 5.4 /item and /item/photo answer from the saved numbers, and their pages still read the response.

**S-334.6 Speed**
- 6.1 on seeded data at least as large as the present spec 326 speed data, an open with every day saved takes under 2 s on the test machine and makes no heavy query. Report the average, the maximum and the number of runs. Do this also with the numbers read from files.
- 6.2 the number of cache calls and file reads for a 30-day open is fixed (not one query or lock per row), and is in the result.

## Constraints
- Reuse SummaryDays and its per-day parts. Keep the page's columns, formulas and layout, apart from the new status line.
- Don't weaken spec 332: with nothing asked for, the every-minute run makes no heavy query. The nightly fill is the only other background work, and only when its config value is on.
- No migration, no new table, no new package, no new route or permission.
- Every heavy read stays in bounded steps, one at a time per range, and never waits on a web request when saved numbers exist.

## Done when
1. Every case has a passing test. The result says which were red first.
2. All owner private, item, item photo, summary and J&T sender tests pass. State the counts and compare any failure with 548d702e.
3. The spec 326 fixtures give the same rows as at 548d702e once everything is up to date.
4. The result has the speed numbers of S-334.6, the cache and file calls, where the files are, their total size for the seeded data and an estimate for 150 pages, and a clear table of every state (fresh, old, changed, never computed, failed) with what the page shows and what is read.
5. The result explains how an older result can't replace a newer one, and what protects the marks if the cache is lost.
6. qa/stories.md has the S-334 stories. `git diff 548d702e --stat` is in the result and shows no migration and no unrelated file.
7. A static preview of the status line in each state is saved as docs/specs/334-preview.html, with made-up numbers and nothing loaded from outside.
8. The branch is pushed, and the result gives the final commit. Merge danger covers the first open after the release, old and new code running together, a revert (including leftover files), disk use, file permissions for the web user and the scheduler's user, and more than one app server. It also gives the read-only checks for after release and the steps to turn the nightly fill on and off.

## Out of scope
Removing duplicate mappings, changing any number or formula, marking days as changed when J&T data changes (they are re-read after an open when older than fresh_minutes, as now), other pages' reads, and turning the nightly fill on.
