# Result: spec 341, page settings opens fast

**Status:** the customer count no longer runs when the page opens, polls or plans Sync all. **Amendment 1 is built. Its section at the end replaces earlier text where they differ.** Nothing is pushed or released. The full suites run on the release commits, so their results are in the final report, not here.
**Branch:** `fix/341-page-settings-fast`, from `e6a12a31` (the spec 339 release candidate; whether it's live wasn't checked).
**Product code:** `1a01d34f` (amendment 1 changed one line of the page and added a comment). Later commits only change the Chrome script, screenshots and documents.

## Closed by amendment 1: another query can still slow the first load

**This was one of the spec's stop points, so I didn't change that query. Amendment 1 closed it:** the count's share of live loads was confirmed, and this query is out of scope. On the made-up MySQL data, the page without the count still averaged **6.88 s when 135 of 180 pages needed a last send** (maximum 7.63 s), and 3.82 s when 9 did (maximum 5.07 s). The base averaged 26.99 s and 20.88 s.

- **The query:** `ChatblastReady::lastSends()`, called by `states(true)` in `build()`. It looks for the last real send in `botcake_messages` for each page that isn't Ready without one. With 135 pages, it averaged **3.75 s (maximum 4.17 s)**. With 9 pages, it averaged 0.33 s (maximum 0.69 s).
- **Why:** for an equivalent list of 135 names, MySQL's plan used only the index that starts with `status`, and estimated 439,606 rows. 784,213 rows have the status `sent` here. The plan for 9 pages wasn't checked.
- **What these tests don't show:** how many live pages need it, how many rows the live table has, and which plan MySQL uses there. Neither version is proven to be like a live site.
- **Why it isn't fixed here:** it's in `ChatblastReady`, which isn't one of the allowed files, and Ready depends on its result (`last_send`).

The count change doesn't depend on that query, so I finished it.

## What the count affects

In the app code, only the two places on the page that show the number use the count: the Orders / Customers cell and one line of an open row. Sort order, search, filters, row colour, Ready, next sync and Sync all planning don't use it. So that stop point doesn't apply.

## What changed

| File | Change |
|---|---|
| `PageSettingsGrid` | `info()` reads only the last sync. `customers()` is the new count, below |
| `PageSettingController`, `routes/web.php` | `GET /chatblast/page-settings/customer-counts`, in the page's own route group and with the same `checkAccess()`. Limit of 60 requests a minute per user |
| `page_settings/index.blade.php` | Asks for the counts after the table is drawn, and shows loading, unavailable and Retry |

`BotcakeSyncAll` didn't need to change. No migration, table, index, job, setting or package was added, and the settings save code is unchanged.

### The count

- **The same query and rules as before.** Only the query's groups (page name, page id, number) are cached, not the final number of each page. They're matched to pages in each answer, after the query, with the old rules and `BotcakeChat::pageMap()`. **So a page or page id that's saved while the count runs, or after it, is used in the answer.** Databases without `page_id` have their own cache key.
- **The browser sends no page list.** The answer holds every page with customers. A page that isn't in it had none in that result. It can include a page that isn't in the grid, such as an old page name that still has customers.
- **At most 10 minutes old, counted from the start of the query.**
- **One count at a time:** the lock lasts 180 s (the slowest logged query was 54 s), and nobody waits for it. Other requests get `202 {"pending": true}` straight away. **If one count took longer than 180 s, a second one could start.** That hasn't been seen.
- **If the cache read, lock, query or mapping fails, the answer is 503.** A failed query stores no counts, and nothing is ever stored as zeros. If only saving the result or releasing the lock fails, the right numbers are still sent. **After a failed query, every request gets 503 for 15 s, including Retry,** so waiting tabs don't each run it again. If the result can't be saved, each later request counts again, still one at a time. Answers never include an error message or SQL.
- **A lock that isn't released** (for example, if its process dies) blocks new counts for up to 180 s. The page itself still opens.

### The page

- Until the numbers arrive, both places say `loading…`. After a failure, they say `unavailable`, and one Retry is shown in the "Sync all plan" line. It isn't in the table, so redrawing the table can't remove it. If Retry has the focus when the numbers arrive, it stays until the focus leaves it.
- `pending` is asked again every 5 s, at most 24 times. A request with no answer after 90 s stops and shows unavailable. **No other failure is tried again automatically.** A 503, 504, 401, 429, sign-in page, or anything else that isn't a map of whole numbers counts as a failure.
- A 504 shows unavailable, but the count can still finish on the server. If it does, Retry can use its result. I worked this out from the code; it wasn't tested with nginx or PHP-FPM.
- An answer is only used if no newer load has started, only for the rows that were there when it was asked for, and only if their number hasn't changed since. A row added later stays on `loading…` and is asked for in a new request. Page names like `constructor`, or with only digits, also work.
- Only the count texts change. Nothing is redrawn.

**What staff will notice:**
- **After a sync, the customer number on an open screen no longer changes by itself.** Before, the poll counted again. Now a new number shows after a reload, but it can be up to 10 minutes old. A new row also asks for new counts.
- The full grid at `/grid` without `since` also has no counts. The page doesn't use it, and nothing else in this code does.

## Tests

Herd PHP 8.4, one file per process, with the local `vendor` copied from another worktree (same `composer.lock`). No network, `.env` or install was used.

| Run | Result |
|---|---|
| Red, on the base | All 33 tests I had then failed: 21 server and 12 page tests. Opening, polling and Sync all fail because they run the count. Most of the rest fail only because the new request isn't there yet, **so those failures prove little by themselves; the breaks below do.** The 34th test came after this run, to catch a break. It passes on the new code, but **it wasn't run on the base** |
| Green | `PageSettingsCountsTest` has 21 tests (365 assertions) and `PageSettingsScreenTest` has 13 (130). **All 34 pass** |
| Breaks: 30 changes, one at a time, in a separate copy | **All 30 were noticed.** 29 were in the first run. Redrawing the table wasn't, because an open cell delays redraws. I added the 34th test, then it was |
| Related files: every file in PageSettings, Botcake and Chatblast, plus the 3 others that use this page or grid | **266 files, 3,189 tests. 264 files pass and 2 have one failure each. I ran those 2 on the base too, and the same tests fail there:** `BigBroadcastTest` (5,000 messages on 50 pages) and `SequencePoolThroughputTest` (a huge page's send rate). One test was skipped: the MySQL-only one in `SequenceReRunTest`. This was on `ef53750a`, so it had 33 of the 34 new tests. The final test files were run again by themselves. Both failing files were also run a second time on this branch, with the same failures |

**The standard is the old code.** `OldPageSettingsGrid` is the old class. Only its namespace, name, imports and opening comment are different, and a byte comparison showed that the rest is the same. The old planning steps are copied in the test of 7.1.

| Story | Evidence |
|---|---|
| 341.1 | 1_1: no count on open, with empty and filled caches. 1_2: the whole grid is the same as the old one except for the customer numbers, with the same order and types |
| 341.2 | 2_1 to 2_4 run the page's whole script: loading, 13 kinds of failure, time limit, Retry, 24 retries, edits, search, filters and polls. Chrome also covers loading, unavailable, a poll and Retry |
| 341.3 | 3_1: the old numbers, on a fixed set and 12 rounds of made-up data. 3_2: pages saved during and after the count. 3_3: no `page_id`. **On MySQL 8.0.42 too**, the grid and the numbers of all 180 pages (2,370,201 customers) were the same as the old code's, also with names that differ only in accents, capitals or spaces |
| 341.4 | 4_1 to 4_3, and 5 processes at once on MySQL: **the count ran 5 times on the base and once here.** The other 4 got 202 |
| 341.5 | 5_1: the same refusals as the page for the wrong role, a blocked address and signed-out people, with nothing counted. 5_2: only page keys and whole numbers, and request input changes nothing |
| 341.6 | 6_1 and 6_2 in Node. 6_3: the poll against the old one, in Node and in Chrome. **See Chrome below** |
| 341.7 | 7_1: the same pages, order and skipped number as the old planning code, then the real button, with no count |

**Two older tests were changed:** `PageSettingsGridTest` and one helper in `BotcakePsidPageIdTest` now read the number from the new request. They still expect the same numbers. `pages-screen.cjs` has new options for another page. Without those options, it works as before, and its 12 `PagesScreenTest` tests pass.

## Chrome

I ran `browser341.mjs` in the installed headless Chrome, with a throwaway SQLite file, made-up pages and no sign-in. The only outside host it asked for was the Tailwind CDN. The script answered that request itself, with a small stand-in style. **This section covers the first two runs. The third run, allowed after amendment 1, passed all 22 checks, including typing (see the end).**

- **First run: 9 of 14 checks passed.** All 5 failures came from my script using the wrong cache folder. It used old order counts from the MySQL runs. I fixed that before the second run.
- **Second run: 20 of 22 passed.** At 1366 px, it showed the loading text, the right numbers, and a failure with Retry from the keyboard. The focus stayed on Retry, and polls updated the sync details without changing the count. When the numbers arrived, the rows kept their position and height, and the scroll position and filter stayed. At 390 px, it showed unavailable, with Retry on the screen.
- **Both failures in the second run: typing isn't proven in Chrome.** My click was outside the visible area, so no cell opened and nothing was saved. The check for "the same input keeps the focus" passed, but **it proved nothing.** Typing when an answer arrives, and saving an edit, are only tested in Node, with the page's whole script.
- **Changed after the second run:** the click position, the focus check (it now needs an open cell) and the hidden disk space. All three were used in the third run. The screenshots of the first two runs weren't committed, because they show this computer's disk space.
- **At 390 px, `unavailable` is wider than its narrow cell.** This table was already unreadable at that width. Retry can also move to a second line there and push the table down.

## Timings

**Setup:** a throwaway MySQL 8.0.42 on this computer (127.0.0.1:3341, its own data folder, 512 MB buffer pool). It had 2,650,000 `botcake_psids` rows, 388,000 `page_settings` rows (16,400 active), 919,000 `botcake_messages` rows, 473,000 orders (215,000 in the last 30 days) and 180 pages. It also had 30,000 sync runs. **That number is a guess:** about one per page per night for 5.5 months. Each load was a whole page request in a new process, but the sign-in page was skipped. Base and head took turns. PHP ran from the command line, not PHP-FPM, and **the numbers don't predict live times.** One uncounted load of each version came first. The page and count cases start with empty Laravel caches, but MySQL's memory isn't emptied. Each version used its own file cache.

| Case | Base | Head |
|---|---|---|
| Page, 135 pages need a last send | **average 26.99 s**, maximum 27.98 s, over 10/30/60 s: 8/0/0 of 8 | **average 6.88 s**, maximum 7.63 s, 0/0/0 of 8 |
| The same, with filled caches | average 26.18 s, maximum 26.85 s, 4/0/0 of 4 | average 6.21 s, maximum 6.33 s, 0/0/0 of 4 |
| Page, 9 pages need a last send | **average 20.88 s**, maximum 21.30 s, 5/0/0 of 5 | **average 3.82 s**, maximum 5.07 s, 0/0/0 of 5 |
| The same, with filled caches | average 22.19 s, maximum 24.14 s, 4/0/0 of 4 | average 2.29 s, maximum 2.71 s, 0/0/0 of 4 |
| Poll after a sync | average 21.73 s, maximum 23.38 s, 4/0/0 of 4 | average 0.74 s, maximum 0.83 s, 0/0/0 of 4 |
| New count request | – | average 20.24 s, maximum 22.89 s, 5/0/0 of 5 |
| New count request, using a recent result | – | average 0.04 s, maximum 0.07 s, 0/0/0 of 10 |

- **The count isn't faster. It just doesn't hold back the page any more.** On the base, it took an average of 19.35 s of the page's 26.99 s. Its plan uses the `status` index and a temporary table, and estimates 1,278,495 rows.
- **5 people at once:** the base ran the count 5 times, and this code once (answers: one 200 and four 202). I only trust the run where the counter worked, which showed 5 on the base. The first counter showed 0 even on the base, so I fixed it and ran that case again. **Don't compare the page times of that case:** only this code's cache was emptied first, not the base's.
- **Earlier single loads took about 13.6 s** (135 pages). With base and head taking turns, they averaged 6.88 s, with a maximum of 7.63 s. I don't know why. Other work on this computer is possible but not proven. The table uses only the loads where they took turns.
- **After these runs,** I changed the script so that both versions use one private cache folder. It stops if it gets another folder. It hasn't been run on MySQL since then, so the next `together` run must empty that cache before each version, as the script now does. The `same` check ran before that change.

**Other queries on the first load (head, empty caches, average of the turns):** A = 135 pages need a last send, B = 9 pages.

| Query | A: average (maximum) | B: average (maximum) |
|---|---|---|
| `ChatblastReady::lastSends()` on `botcake_messages` | **3,750 ms (4,170 ms)** | 325 ms (688 ms) |
| Orders per page in 30 days (`macro_output`, cached for 10 minutes) | 767 ms (1,614 ms) | **1,061 ms (1,491 ms)** |
| Active `page_settings` (its plan goes through the whole table in id order) | 703 ms (864 ms) | 735 ms (1,182 ms) |
| `botcake_psid_import_runs`: the two `ROW_NUMBER()` plans | 188 and 167 ms (296 and 185 ms) | 167 and 163 ms (199 and 196 ms) |
| Chatblast problems: failed percent on `botcake_messages` (cached for 60 s) | 89 ms (119 ms) | 69 ms (82 ms) |
| Last run of each page | 64 ms (72 ms) | 56 ms (69 ms) |
| Last clean run of each page | 39 ms (45 ms) | 37 ms (42 ms) |

Every other query on these loads averaged under 25 ms (maximum 77 ms). From the rounded numbers, about 1.1 s of each head page load wasn't spent in the listed queries. That includes PHP, and I didn't measure its parts.

**What makes the HTML large, on this data:** 4.29 MB, of which 4.15 MB is the grid's JSON. Its 16,400 cells take up 4.07 MB, and chatbot settings are 3.93 MB of that, **although the page's main table doesn't show them.** By field, cell values take 2.27 MB, and `ts`, `at`, `by`, `secret` and `id` take 1.44 MB together. The sizes of the made-up values aren't taken from a live site, so the live split could be different. Nothing was changed for this.

## Incepxion, release and going back

- **Applying it on Incepxion:** at first I only simulated it, on `17d6826e`. The release commits for both sites are in the final report.
- **Before any release:** the owner's approval must be for the exact commit.
- **Release order:** **the page file first, then `PageSettingsGrid`, the controller and the routes.** Amendment 1 has the reason. If routes are cached, rebuild that cache. Clear the compiled views and reload PHP. No migration, setting or worker change is needed.
- **Tabs that are already open** keep the old script until they're reloaded. They keep the counts they know, because the new polls don't send any. New rows still show the old 0. This is from reading the code; no old tab was tested with the new server.
- **Going back:** **PHP files first (`PageSettingsGrid`, the controller and the routes), and the page file last.** Then rebuild the route cache if it's used, clear the compiled views and reload PHP. No data needs to be changed. The new cache entries (the groups, the failure mark and the lock) last at most 10 minutes, and the old code doesn't use them. Ask staff to reload. Until then, a tab with the new page can show unavailable, but the rest still works. After going back, polls run the slow count again.
- **After the release,** check read-only: the page's load time, 503s and errors from the new request, and the slow query log. The count should no longer run because of page loads, polls or Sync all. Also check if `lastSends()` is slow there.

## Differences from the spec

- **After a sync, the number isn't refreshed on open screens** (see above).
- The page still averaged 6.88 s on the 135-page data, because of `lastSends()`. Amendment 1 put that query out of scope.
- The first two Chrome runs didn't prove typing. The third run did (amendment 1).
- **The first commit** has the spec, stories and plan. The spec title uses `#` and not `---`, and its body is unchanged.

## Suggested next steps (none of them started)

1. Measure the live page again after the release. `lastSends()` may then get its own spec, which must compare Ready exactly.
2. Read the live plans for the orders and `page_settings` queries before changing anything. The plans here are from made-up data.
3. Decide if open screens should ask for new counts after a sync. It could add work to the database, so it needs a limit.
4. A separate look at leaving settings that the page doesn't show out of its HTML, if the live data has the same shape.
5. (Done: the third Chrome run passed.)

## Mistakes, clean-up and what's not verified

- **No permission check or guard blocked any of the work.** The task-list tool refused once because I'm a subagent, and I didn't use it again.
- **My mistakes, all fixed or listed here:** the shell removed backslashes from two scripts. My first related-test run used an option that PHPUnit doesn't have, so it ran no tests. After I stopped it, part of it kept running and wrote lines into the next run's summary. I only counted files with a real PHPUnit result, and all 266 have one. Some expected numbers in my tests were wrong, although the comparison with the old code passed. The first MySQL data had no order dates, because a trigger sets them from `TIMESTAMP`. I fixed that before the timings. The cache folder, the counter, the click and the screenshots are described above.
- **Clean-up:** I shut down only my MySQL on port 3341, after checking its data folder. It ended with "Normal shutdown", and the port was closed. Its data folder is deleted, and the other MySQL servers kept running. The Chrome check stopped its own server and Chrome and deleted its folder, and ports 8341 and 9341 were free afterwards. The first red screen run left 22 empty temporary files, and I deleted exactly those. The copies of the base and the broken code, and my leftover cache files, are removed after the last commit, and the final report confirms it. The copied `vendor` stays for the reviewer.
- **Not verified:** any live site, database or real customer data, the live query plans, and nginx or PHP-FPM after a 504. Also real Redis and its locks, real phones, screen readers, other browsers, the real Tailwind style, and old tabs that were already open. The MySQL script's cache fix and folder check weren't run again on MySQL. The final report has the full suite results.

# Amendment 1

## The address of the counts

The page now takes the address from the grid route's own address and changes only its last part: `preg_replace('~/grid$~', '/customer-counts', route('page-settings.grid'))`. **If the new route isn't loaded, the page opens, the counts say `unavailable` with Retry, and the rest works.** Nothing else in the product code changed.

| Story | Test (S_341) | Red first? |
|---|---|---|
| 8.1 The route is missing: the page, the poll and an edit still work | 8_1, with the real route removed from the router | **Yes: the page gave a 500** |
| 8.2 The address is exactly the new route's address | 8_2 (6 runs): this host, another host and port, HTTPS, a subfolder, subfolders named `grid`, and a forced address | No. The old line also gave the right address while the route was there. The breaks prove these tests |
| 8.3 The limit | 8_3: request 61 gets 429 and nothing is counted. 71 grid requests don't use up the limit, another person has their own limit, and the request works again after a minute | No. The limit didn't change. The breaks prove this test |
| 8.4 The page with the server's real 404 and 429 | 8_4 (2 runs, the whole script in Node): `unavailable` and Retry, no automatic new try, and edits, search, polls and the row order still work | The 404 run, yes: the page gave a 500. The 429 run, no |

- **Breaks:** 11 changes, one at a time, in a separate copy. **All 11 were noticed:** the address from the route's name, three ways of replacing the wrong `grid` or dropping the subfolder, a fixed host, no limit, 61 or 59 allowed, the grid using the same limit, a 429 tried again by itself, and a 404 counted as no customers.
- **Now:** `PageSettingsCountsTest` has 29 tests (543 assertions) and `PageSettingsScreenTest` has 15 (204). **All 44 pass.**
- **My mistake:** the forced-address test was wrong twice, and it was still wrong in the red commit. First, its forced subfolder also went into the request. Then it expected HTTPS, but Laravel only uses HTTPS there if the app forces it. The page's address was right both times. The test now forces HTTPS, as `AppServiceProvider` can.

## Chrome, third run (the one that was allowed)

**All 22 checks passed** on `1a01d34f`. It used no MySQL, downloads or other folders. The script answered the Tailwind request itself, and this computer's disk space was hidden. **Typing is now proven in Chrome:** a cell was open in a scrolled, filtered table, with `12345` typed and the cursor after the 3. When the numbers came, the input, text, cursor, scroll position, filter, and every row's position and height stayed the same. The edit was then saved.

Before that run, I changed one thing in the script. The page saves a cell 1.5 s after the last key, and "Saving…" makes its row taller. On a slow computer, that could have looked like the answer moved the rows. So the script first asks the real server for the numbers, then gives exactly that answer to the waiting request. The Retry check still uses the real server's answer directly.

The screenshots are `341-1` to `341-4`. They show only made-up pages.

## Old and new files mixed during a release

I tried **all 16 mixes** of the old and new page, `PageSettingsGrid`, controller and routes in a throwaway copy, with the real requests and the page's whole script. **The page, the poll and Sync all answered 200 in all 16.** "Old" is `e6a12a31`.

| Mix | What staff see |
|---|---|
| **Old page with the new `PageSettingsGrid`** (4 mixes) | **A false 0 for every page's customers.** The old script shows a missing number as 0 and never asks for the counts. From reading the code, a tab opened then keeps those zeros until it's reloaded |
| New page with the old `PageSettingsGrid` (4 mixes) | The right numbers, as before. The page doesn't ask for the counts |
| New page and new `PageSettingsGrid`, with an old controller or old routes (3 mixes) | `unavailable` with Retry. The counts request gets 404 (old routes) or 500 (new routes, old controller) |
| Both old (4 mixes), or all four new (1 mix) | The right numbers. The old page has them at once, and the new one after loading |

- **So the page file goes first in a release, and last when going back.** Files that are copied together can still be mixed for a moment. So can the old compiled view with new PHP, or PHP processes that still have the old code in OPcache. **If the old page meets the new `PageSettingsGrid`, the zeros are only wrong on the screen.** No settings or customer data change, and Sync all doesn't use the count. Reload any tab that was opened during the release.
- **After the switch:** clear the compiled views and reload PHP. Then open the page, check that it says loading and then shows the numbers, and that it doesn't show 0 for every page.
- **The route cache still matters, but no longer for opening the page.** If a server caches routes and the cache isn't rebuilt or cleared, the new request gets 404 and every count stays `unavailable` until it is. **Neither server's cache setup was checked,** and this repository doesn't say if they cache routes, compiled views or PHP code.
- A direct request to the counts address can also give a 500, if the routes are new but the controller or `PageSettingsGrid` is old. If the page asks then, it shows `unavailable`.
- The release bases have spec 342's changes too, but 342 didn't change these four files, so these mixes are the same there.

## Accepted limits (amendment 1)

- After a failed count, Retry can stay unavailable for up to 15 seconds.
- Several open tabs of one person share the limit of 60 requests a minute.
- Open screens don't refresh the counts after a sync.
- At 390 px, `unavailable` can be wider than its cell.
- The slow `lastSends()` query is out of scope.
