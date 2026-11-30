# Result: spec 330 Chatblast "Needs setup": sent, failed and the percentage of each page

**Status:** done (waiting for the reviewer's check; not looked at in a browser; no EXPLAIN on MySQL; nothing deployed)
**Date:** 2026-11-30
**Branch:** `feat/330-chatblast-failed-percent` (cut from 30efeeca)

## Plan

What the code says first:
- **Queries of one build today: 5.** `Schema::hasTable`, the grouped `no_config` / `failed` / `field_mismatch` query, all candidate failed rows with their `steps` (not in chunks), and the tries grouped twice (3 days, 1 hour). 4 of them are on `botcake_messages`.
- **Broadcasts today:** no query filters by `kind`, so broadcast rows (not test) are in the tries, the failures and the unreachable customers of their page. Kept.
- **`steps`:** a JSON list of steps (`write`, `read`, `flow`), each with the answer as text (cut at 1,500 characters). `sent_at` is set when a row becomes sent. Every change of a row moves `updated_at`. The app's time zone is Manila.
- **The read-back answer is customer data.** A `field_mismatch` row can hold a successful read-back answer: the customer's saved fields. A text such as "(#123)" in it is not a Meta error. An answer that says `success: true` is skipped, and so is a successful read-back answer that was cut off before its `success`.
- `Lock::block()` reads the clock to know when to stop, and tests freeze the clock. The short wait is a fixed number of cache reads with `Sleep` between them.

Build:
1. Base full suite on 30efeeca's app code in this worktree, started right after the spec commit. Only docs and test files change while it runs.
2. Red tests first, named after the case IDs, in a new `ChatblastFailedPercentTest`. The older tests of the box get the new heading. A test of `list()`, `unreachable()` and the JSON is run on the base code first (2.6).
3. `ChatblastNeedsSetup`:
   - The grouped `no_config` / `failed` / `field_mismatch` query stays as it is, so `list()` keeps its rows and names.
   - One pass over the failed rows and one over the field_mismatch rows, each in chunks of 1,000 in (created_at, id) order. Each pass has one status, so the (status, created_at) index gives the order without a sort, and MySQL has no reason to walk the primary key. Only counts, times and labels stay in memory.
   - One grouped query for sent and unknown, with conditional sums for 3 days, 24 h and 1 hour, and `MAX(sent_at)`. It replaces the two queries for tries.
   - Expected: 5 queries, the same as today, plus 1 for each further 1,000 failed (or field_mismatch) rows.
   - A new `screen()` gives the two screens the box and the "can't be reached" list from one build. `list()` and `unreachable()` keep what they return, for the JSON.
   - Cache: a new key with a version and the build time. It is fresh for 60 s and kept for 10 minutes. A lock lets one request build; the others use the kept result, or wait at most 2 s. After a failed build, nobody tries again for 60 s.
4. `ChatblastSendError` (a small class next to it): the error table only. It gives one fixed label and its fixed action.
5. The partial, and one line in each of the two controllers.
6. The preview from the real partial, the stories, targeted runs, the full suite, the result, push.

## What shipped

Commits: 669ce31a (spec, template), 358d394c (plan), b5825a8b (red tests), dcf8d721 (code and preview), then this result and the stories.

- **`ChatblastNeedsSetup`**
  - New `screen()` returns `['box' => … or null, 'unreachable' => […]]`, both from one build. The two screens use only this. `list()` and `unreachable()` give what they gave before, and the JSON still uses them.
  - The build keeps the grouped `no_config` / `failed` / `field_mismatch` query. It reads the failed rows, then the field_mismatch rows, 1,000 at a time in (created_at, id) order. It keeps only counts, times, row ids for ties, and labels. One grouped query counts sent and unknown for 3 days, 24 h and 1 hour, and reads `MAX(sent_at)`. It replaces the two queries for tries.
  - Constants: `MIN_TRIES` 5, `FAIL_RATE` 0.10 (already there), `CHUNK` 1000, `TTL` 60 s, `KEEP` 600 s. `percent()` writes the percentage.
  - "Now" is cut to the whole second, so SQL and PHP use the same limits.
- **Cache and lock:** key `chatblast:problems` holds `{v: 2, at, data}`, and a wrong version or shape counts as empty. One request builds, under a lock of 120 s. The others use the last result (up to 10 minutes). With no last result, they read the cache 10 times, 200 ms apart (2 s in all), then show the page without the box. If a build fails, the error is reported, the last result is used if there is one, and nothing tries again for 60 s. `screen()` never throws.
- **`ChatblastSendError`** (new, 72 lines): the error table only, as `label()` and `action()`.
- **Partial:** `needs-setup.blade.php` is the box, and the new `needs-setup-page.blade.php` is one page in it. The script and the "can't be reached" line are unchanged.
- **Controllers:** `ChatblastController::page()` and `PageSettingController::index()` call `screen()` once instead of `list()` and `unreachable()`.
- **Broadcasts as today:** no query filters by `kind`. Broadcast rows (not test) count in their page's tries, failures, sent and unreachable. Case 1.2 pins this.

## Evidence per done-when item

**1. Every case has a passing test; which were red first.** Run on 30efeeca's app code (the tests of b5825a8b): 26 tests, 19 errors, 5 failures, 2 passes.
- The two that passed first are 2.6 and 4.3. They guard what must not change: `list()`, `unreachable()`, the JSON and the "can't be reached" line.
- The other 24 were red. 16 errors were the missing `screen()`, and 3 were missing constants (`MIN_TRIES`, `CHUNK`, `LOCK`). So those were red for that one reason, not for their own rule. The 5 failures were real differences: the old heading (4.1), no details lists (4.4), 2 of the 4 expected queries (5.3), the box still shown (5.3, failed build; see the next point) and the old cache key (5.4).
- With the code, 25 of 26 passed on the first run. The failed-build test failed because of its own setup, so its red run on the base proved nothing: sqlite reads a missing `"steps"` column as text, so renaming that column breaks nothing. The test now renames `sent_at`, which the query uses without quotes. No expected value changed. The fix is in dcf8d721.
- To check that each rule has a test that would notice it breaking, I ran the tests on 14 altered copies of the new classes, in a git-ignored folder. Each one made at least one test fail: the same second counted as "after"; "more than" instead of "at least" for 5 tries, for 5 in the hour and for 10%; microseconds kept in "now"; rows of the same second skipped between chunks; created_at used for `Last failed`; the 3-day errors used first; Fix now pages outside the list not shown; no pause after a failed build; no check of the cached shape; a whole or a cut read-back read as an error; long numbers cut to 6 digits. Not altered: the order of the pages, the 2 s wait and the Blade.
- On dcf8d721 all 26 pass: 1.1 to 1.4 (5 tests), 2.1 to 2.6 (6), 3.1 to 3.3 (3), 4.1 to 4.4 (4), and 5.1 to 5.4 (8: 2 for 5.1 and 4 for 5.3).
- 4.4 checks markup and classes only (button, `aria-expanded`, details, focus classes, text that can break, no fixed width, status words). No browser was used.
- **Extra check for 2.6:** a throwaway test ran the 30efeeca class and the new class on the same 150 random datasets: names in several spellings, every reason, unreachable answers, limits at the exact second, test rows and broadcasts. `list()` and `unreachable()` were identical every time, including the order. 139 datasets had a list and 98 had unreachable customers. This was on sqlite, not MySQL.

**2. Full suite** (`php -d memory_limit=4G vendor/bin/phpunit --log-junit …`, Herd PHP 8.4, this worktree):

| Run | Tests | Assertions | Failures | Skipped | Time |
|---|---|---|---|---|---|
| Base: 30efeeca's app code | 7153 | 114470 | 3 | 15 | 21:01 |
| Branch: dcf8d721 | 7179 (+26, the new tests) | 114863 | 3 | 15 | 22:23 |

The same 3 tests fail on both, and the branch adds no new failure:
- `ExampleTest::test_the_application_returns_a_successful_response`
- `ItemTableFitScriptTest::test_every_catalog_column_id_has_a_minimum_width_and_a_place_in_the_drop_order`
- `SharedPagesBasePinTest::test_S_42_4_the_shared_owner_pages_render_byte_for_byte_as_at_the_base` with data set "/owner/private"

I compared the two junit files by test name. Every base test is in the branch run with the same result (passed, failed or skipped), and the only added ones are the 26 of `ChatblastFailedPercentTest`.

I ran the base suite myself. It started right after the spec commit, before any test or app change. While it ran, I only changed docs, test files (PHPUnit had already loaded its test files) and drafts in the git-ignored `storage/logs`. `git diff 30efeeca --stat` on app, resources, routes, config, database and public was empty when it ended. Some targeted test runs ran beside each full suite.

**3. Queries for one build** (measured on sqlite, for 1 page and for 30 pages):

| | Before (30efeeca) | After |
|---|---|---|
| All queries | 5 | 5 (0 added) |
| On `botcake_messages` | 4 | 4 |

- The fifth one, before and after, is `Schema::hasTable`.
- The count does not depend on the number of pages. It does depend on the number of failed rows: chunks mean 1 more query for each full 1,000 failed (or field_mismatch) rows. An exact multiple also needs a last, empty read. With fewer than 1,000 field_mismatch rows, a build stays within "at most 2 more" up to 2,999 failed rows in 3 days. See the rulings.
- `steps` is now read for every failed and field_mismatch row of the 3 days, because the error label needs it. Before, it was read only for the failed rows with the two "was not sent / was not written" reasons, all at once.

Changed queries (placeholders only):

```sql
-- failed rows, then the same for field_mismatch (replaces the single read of candidate rows with their steps)
select "id", "page_name", "reason", "steps", "created_at", "updated_at" from "botcake_messages"
where "status" = ? and "is_test" = ? and "created_at" >= ?
order by "created_at" asc, "id" asc limit 1000

-- the next chunk: created_at >= the last row's created_at
select "id", "page_name", "reason", "steps", "created_at", "updated_at" from "botcake_messages"
where "status" = ? and "is_test" = ? and "created_at" >= ? and ("created_at" > ? or "id" > ?)
order by "created_at" asc, "id" asc limit 1000

-- sent and unknown for the three time ranges (replaces the two queries for tries)
select page_name, status, COUNT(*) AS d3, SUM(CASE WHEN created_at >= ? THEN 1 ELSE 0 END) AS d1,
       SUM(CASE WHEN created_at >= ? THEN 1 ELSE 0 END) AS h1, MAX(sent_at) AS last_sent
from "botcake_messages" where "created_at" >= ? and "is_test" = ? and "status" in (?, ?)
group by "page_name", "status"
```

Not changed: the grouped `no_config` / `failed` / `field_mismatch` query. It has `created_at >= ?` too, and case 5.2 checks all of them.

**Indexes:** the present ones look like enough, and none was added. `(status, created_at)` serves the chunk reads: one status, a range of created_at, and InnoDB keeps the id at the end of the index, so the order should need no sort. The grouped query can use `(status, created_at)` or `(created_at)`, as today. It still reads each matching row for `is_test`, `page_name` and now `sent_at`. **I did not run EXPLAIN on MySQL** (no server access). The read-only check below covers it.

**4. Preview:** `docs/specs/330-preview.html`, made from the real partial and the real service, with made-up data. It has four frames: closed with pages to fix, opened, opened at 375 px, and the calm heading. The opened frames show Fix now (three pages), Not enough data, Watch, Recovered and Not set up. The styles are Tailwind's values for the partial's classes, written by hand in the file, so it needs no network. The real screens load Tailwind from its CDN, so small differences are possible. The opened frames have one extra script that clicks the heading and opens the two lists. **I did not look at it in a browser.** The built-in browser cannot open local files. I did not publish the page or start a server, because neither is in the allowed commands. The look, the phone width and the keyboard still need a check on a real screen.

**5. `git diff 30efeeca --stat`** (no migration and no unrelated file):

```
 app/Http/Controllers/ChatblastController.php                  |   7 +-
 app/Http/Controllers/PageSettingController.php                |   4 +-
 app/Services/ChatblastNeedsSetup.php                          | 399 ++++++++++++++++----
 app/Services/ChatblastSendError.php                           |  72 ++++
 docs/specs/330-chatblast-failed-percent.md                    |  98 +++++
 docs/specs/330-chatblast-failed-percent.result.md             | 179 +++++++++
 docs/specs/330-preview.html                                   | 512 +++++++++++++++++++++++++
 qa/stories.md                                                 |  45 +++
 resources/views/chatblast/partials/needs-setup-page.blade.php |  16 +
 resources/views/chatblast/partials/needs-setup.blade.php      |  60 ++-
 tests/Feature/Chatblast/ChatblastFailedPercentTest.php        | 799 ++++++++++++++++++++++++++++++++++++++++
 tests/Feature/Chatblast/ChatblastNeedsSetupTest.php           |  14 +-
 12 files changed, 2099 insertions(+), 106 deletions(-)
```

**6. Stories:** `qa/stories.md`, `## Slice 330 – Chatblast sent, failed and percentage per page`.

**7. Pushed:** branch `feat/330-chatblast-failed-percent`. The last commit (this result and the stories) is in the report, because a commit cannot contain its own hash. The code is dcf8d721.

**Commands outside the allowed list:** simple shell file and wait commands, and PHP one-off scripts for exact-match edits, the plan text, the junit comparison and the check that the preview has every style. Throwaway phpunit tests in the git-ignored `storage/logs` measured the queries, compared the old and new classes and made the preview. The altered copies ran through a throwaway `--bootstrap` file. All of these files are deleted. Nothing touched a server, and no real outside service was called.

## Story changes

- New slice 330 in `qa/stories.md`.
- `ChatblastNeedsSetupTest`: four older tests now look for the new box. No rule of `list()` changed.
  - S-084.3 and S-110.6: "no box" is now checked by the box's id, because the old heading text is gone everywhere. The counts in the heading are now "1 not set up" and "2 not set up".
  - S-139.1 and S-271.A1: the heading is "Chatblast problems: no page to fix now" with "1 not set up". The "nothing starts open" check now looks for an `open` attribute on section, div and details tags. It used to look for the text " open" anywhere, and the new text says "only opens".

## Rulings

- Ruling: exactly 100% is written `100%`, not `100.0%`. The spec says "one decimal" with `0%` as the exception, but it also writes `100%` as the end of the scale, next to `10.0%` — cost if wrong: one line in `percent()` and its test.
- Ruling: with no tries, the line is `24 h: 0 of 0 failed (no tries) · 0 sent`. Anything above zero but under 0.1% is `<0.1%`, also 0.07%, which would round to 0.1% — cost if wrong: one line. Rounding can also show `10.0%` for 9.95% to 9.99%, which is not Fix now, because the limit uses the exact numbers.
- Ruling: the "present rule" for an invalid token has no 24 h limit. One such row from the last 3 days makes the page Fix now, even if the token was fixed and the page has sent many messages since (case 2.2 pins this). Its main error can also be another one, if that is more common — cost if wrong: such a page stays red for up to 3 days, which is one of the complaints in "Why". A limit such as "and no message sent after it" is a small change, but it would change a settled rule. **Please confirm this one.**
- Ruling: an answer that says `success: true` is not an error, and neither is a 2xx read-back answer that was cut off. The read-back answer holds the customer's own saved fields, so "(#777)" in a customer's text would show as a Meta error. An answer that says `success: false` is always read — cost if wrong: an error inside an answer that says it succeeded shows as `Other send error` or the field label.
- Ruling: the `(#2022)` and `(#<number>)` rules do not need the closing bracket, because stored answers can be cut. A number with more than 6 digits never matches, not even partly — cost if wrong: none found.
- Ruling: on a tie, "newest" is the newest updated_at (as for `Last failed`), then the highest id — cost if wrong: only which of two equally common errors is shown.
- Ruling: "a fixed number of queries" means for any number of pages. "Read `steps` in chunks" makes the count depend on the number of failed rows. A large outage therefore runs a few more small queries instead of one big read — cost if wrong: more than 2 added queries only from 3,000 failed rows in 3 days. A bigger `CHUNK` means fewer queries but more memory.
- Ruling: after a failed build, nothing tries again for 60 s. Without this, every page view would try again on a database that is already struggling — cost if wrong: after a short database error, the box shows the last result, or is missing, for up to a minute.
- Ruling: when there is no result at all (another request is building and there is no last one, or the build failed), needs-setup.json answers 503 "try again". Its shape has no way to say "not known yet", and an empty list would say that no page has a problem. Before, a failed build gave a 500 — cost if wrong: whoever reads the JSON must handle a 503 as well.
- Ruling: without a result, the "can't be reached" line is missing too, because it comes from the same build — cost if wrong: none found; its text is unchanged.
- Ruling: the "can't be reached" line stays in Tagalog. Case 4.3 says it is unchanged, although all website text should be English — cost if wrong: one sentence to translate.
- Ruling: the Not set up list keeps today's one line per page and reason. Its count, like the one in the heading, counts pages — cost if wrong: a page with two reasons shows as two lines but counts once.
- Ruling: `role="alert"` is only on the red box, so screen readers do not announce the calm one as urgent — cost if wrong: one attribute.

## Merge danger

- **Migration, setting, package, route, permission:** none. The sender, the page-ready check, History and Retry failed are unchanged. The screens only read.
- **How to revert:** `git revert` of dcf8d721, then b5825a8b (its tests need the code). There is no data to undo. As usual, the release must clear the compiled views.
- **Cached data on release:** the new code never reads or writes the old key (`chatblast:needs-setup`), which expires within 60 s. The first view after the release builds the new key (`chatblast:problems`). There is no last result yet, so requests that arrive during that build wait up to 2 s and may show the page without the box once. While old and new PHP workers both run, each version builds its own key at most once a minute.
- **Cached data on revert:** the old code reads only the old key, so it builds its own list at once. The new keys expire by themselves (result 10 minutes, lock 2 minutes, failed mark 1 minute). Nothing needs to be cleared.
- **If a build stops without releasing the lock** (for example, PHP is killed): for up to 2 minutes, the others show the last result, if it is under 10 minutes old. If there is none, each view waits 2 s and shows no box.
- **Database load:** a build has the same number of queries and runs at most about once a minute (a build longer than the 2-minute lock could overlap another). Before, requests that found the cache empty at the same time each built it. A build now reads the `steps` of more failed rows (see item 3). During a large outage, that is the heaviest part.
- **What staff will see:** the red "Needs setup (N pages)" becomes "Chatblast problems: N pages to fix", or a calm "no page to fix now". Each Send failed page has a status, its 24 h and 3-day numbers, the main error, what to do, and the last failed and last sent times. Recovered and Not set up are closed lists. "Fix" becomes "Open settings" and goes to the same place. A page that is Fix now only because of the 24 h numbers is new in the box, and it is not in needs-setup.json. A Recovered page can stay in its closed list for up to 3 days. After a token is fixed, its page stays Fix now for up to 3 days (see the rulings).
- **Files the Incepxion cherry-pick touches:**
  - Changed: `app/Services/ChatblastNeedsSetup.php`, `app/Http/Controllers/ChatblastController.php`, `app/Http/Controllers/PageSettingController.php`, `resources/views/chatblast/partials/needs-setup.blade.php`, `tests/Feature/Chatblast/ChatblastNeedsSetupTest.php`, `qa/stories.md`.
  - New: `app/Services/ChatblastSendError.php`, `resources/views/chatblast/partials/needs-setup-page.blade.php`, `tests/Feature/Chatblast/ChatblastFailedPercentTest.php`, and the three `docs/specs/330-*` files.
  - I did not look at Incepxion's code. `qa/stories.md` is the likeliest conflict. Check that its two controllers still call `list()` and `unreachable()` as 30efeeca does, and that its table has the `(status, created_at)` index. Nothing in the code is site-specific.
- **Read-only check after the release** (use the app's own database connection, so the times match. `<now>` is the Manila time of the view, `<3 days ago>` is 3 days before it, and `<24 h ago>` is 24 hours before it):
  1. Run EXPLAIN only, on the chunk read. It should use `(status, created_at)`, with no "Using filesort" and nowhere near the whole table in `rows`:
     `EXPLAIN SELECT id, page_name, reason, steps, created_at, updated_at FROM botcake_messages WHERE status = 'failed' AND is_test = 0 AND created_at >= '<3 days ago>' ORDER BY created_at, id LIMIT 1000;`
     Run EXPLAIN on the grouped query above as well, with real times. It should use an index that has created_at, not a scan of the whole table (`type` ALL).
  2. Count the failed rows. This shows how many chunks one build reads:
     `SELECT /*+ MAX_EXECUTION_TIME(15000) */ status, COUNT(*) FROM botcake_messages WHERE status IN ('failed','field_mismatch') AND created_at >= '<3 days ago>' GROUP BY status;`
  3. Open /chatblast and /chatblast/page-settings. The heading and numbers should be the same on both when opened within a minute, and the box should be closed. Open it and the two lists, also on a phone and with the keyboard. Click nothing that sends.
  4. Compare one page with the box. Its rows can have other spellings, so add those if the numbers differ:
     `SELECT /*+ MAX_EXECUTION_TIME(15000) */ status, COUNT(*) AS d3, SUM(created_at >= '<24 h ago>') AS d1, MAX(updated_at), MAX(sent_at) FROM botcake_messages WHERE page_name = '<page>' AND created_at >= '<3 days ago>' AND created_at <= '<now>' AND is_test = 0 AND status IN ('sent','unknown','failed','field_mismatch') GROUP BY status;`
     Here, `failed` also includes the customers who can't be reached. In the box they are a separate count, and they do not change `Last failed`.
  5. needs-setup.json still has `window_days`, `pages`, `rows` and `unreachable`. For 10 minutes, watch the database CPU, the slow query log, and the Laravel log for errors that name `ChatblastNeedsSetup`.
