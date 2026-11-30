# Result: spec 336 pages list timer

**Status:** done (pending the reviewer's full test run; nothing deployed or checked on a server or in a browser)
**Date:** 2026-11-30
**Branch:** `feat/336-pages-list-timer` (cut from 2d2a3531, pushed)

## Plan

What the code says first:
- **One method, measured in place.** `data()` becomes one line that runs the old body (now `listData()`) inside the timer. The body keeps its order and indentation, so the difference stays short. `step('name')` ends one step and starts the next; `time('name', fn () => ...)` measures a part inside another step and then goes back to it. Every moment belongs to one step only, so nothing is counted twice.
- **JSON without encoding it twice.** `JsonResponse` encodes once, in its constructor. The array is built first and then passed to `response()->json()`, so the `json` step is that one encoding.
- **Removing only our own listeners.** Laravel's `forget()` removes every listener of an event. The timer reads the raw listeners, removes the event, and puts the others back in the same order. If it cannot read them, it adds none and measures nothing, because a line with 0 queries would mislead.
- **`Cache::many`.** Laravel sends `RetrievingManyKeys` and then a hit or a miss for each key. Only hits, misses and `KeyWritten` are counted, and only for the default store. A store that reads through another store sends the events of both, and the inner ones are not counted. `add()` on Redis and the database, `increment()`, and locks send no event, so they cannot be counted.
- **Exception class.** The class name of an anonymous class holds a file path, so it is cut at `@`.
- **Steps added to the list:** `access` (its query must not look unexplained) and `lists` (the flow names, gateway, bot and AI values that are read after the rows).

Build:
1. Red tests first, one per case, with a fake clock bound in the container.
2. `App\Services\Chatbot\PagesListTimer`: the steps, the per-page numbers, the listeners, the cache families in one constant, and one log line. Each of its own calls catches its own failure and stops measuring. The work's own exceptions are never caught, except to be thrown again unchanged.
3. The markers in `ChatbotController`.
4. Compare the answer byte for byte with a copy of the old body kept in the tests.
5. The related tests, compared with the base.
6. S-336.4 on a throwaway MySQL (own port, own folder), one run at a time, then delete it.

## What shipped

Commits: cd4b7a70 (spec, template), 6a5b8d67 (plan), b8ceb497 (red tests), b76789a4 (the timer), then the speed script, the stories and this result. No product file changed after b76789a4.

- **`App\Services\Chatbot\PagesListTimer`** (new). `run()` starts the timer, runs the work and returns its answer, or throws its exception again unchanged. `step()` ends one step and starts the next. `time()` measures a step inside another and then goes back. `page()` starts the next page. Each moment belongs to at most one step, and the rest is `unexplained_ms`. The clock is `hrtime`, in `clock()`, which tests replace.
- **`ChatbotController::data()`** is now one line that runs the old body, now in `listData()`, inside the timer. The body has the same calls in the same order, plus step markers. The answer array is built first (`lists`) and then passed to `response()->json()` (`json`). `JsonResponse` encodes it once, so nothing is encoded twice.
- **Tests:** `PagesListTimerTest`, and `Support/BaseChatbotData` (the body of `data()` at 2d2a3531, unchanged). `tests/perf/pages336.php` made the numbers for S-336.4. It never reads `.env`, and it refuses any database except its own (127.0.0.1:3336, its own data folder).

**Listeners.** Four are added in `run()` (query, cache hit, cache miss, cache write) and removed when it ends, also on an exception and before the 60 s cache call. Laravel's `forget()` removes every listener of an event, so the timer puts the others back in the same order. If the listeners can't be read, or any part of the timer fails, the work continues and no line is written, because the numbers would be wrong.

**Cache families** (one constant, `FAMILIES`): `page-settings:` → `page_settings`; `chatbot-adgroups:seen:` → `ad_group_seen`; `chatbot-adgroups:parents` (also `parents-many`) → `ad_parents`; `chatbot-adgroups:status:` → `ad_status`; `chatbot:chat-stats` → `chat_stats`; `chatbot:page-check:` → `page_check`; anything else → `other`. A test runs the real page, so a changed prefix in the app makes it fail.

**Allowed fields** (nothing else is logged):
- Top level: `total_ms`, `pages`, `ad_based_pages`, `peak_memory_mb`, `unexplained_ms`, `exception` (a class name, only on an exception) and `steps`.
- Every step: `ms`, `queries`, `query_ms`, `query_max_ms`, `outside_query_ms`. `cache` only if the step used the cache: family → `hits`, `misses`, `writes`.
- Per-page steps also have `page_max_ms`, `pages_over_100ms` and `pages_over_1s`.
- Steps: `access`, `columns`, `pages`, `settings_read`, `chat_stats`, `flows`, `preload`, `image_checks`, `check_prints`, `cached_checks`, `keywords`, `ai_settings`, `facebook`, `routes`; per page `cells`, `gateways`, `connections`, `forbeast`, `ai_row`, `ad_based`, `new_ads`, `row_rest`; then `ai_load`, `lists`, `json`. A step that did not run shows 0.

**Example line (made-up numbers, not from any run or site):**

```
[2026-12-01 09:00:00] production.WARNING: Chatbot pages list slow {"total_ms":12100,"pages":180,"ad_based_pages":60,"peak_memory_mb":100,"unexplained_ms":1.9,"steps":{"access":{"ms":5,"queries":1,"query_ms":1,"query_max_ms":1,"outside_query_ms":4},"columns":{"ms":80,"queries":3,"query_ms":78,"query_max_ms":77,"outside_query_ms":2},"pages":{"ms":12,"queries":4,"query_ms":4,"query_max_ms":2,"outside_query_ms":8},"settings_read":{"ms":150,"queries":1,"query_ms":70,"query_max_ms":70,"outside_query_ms":80},"chat_stats":{"ms":400,"queries":5,"query_ms":380,"query_max_ms":200,"outside_query_ms":20,"cache":{"chat_stats":{"hits":0,"misses":1,"writes":1},"other":{"hits":1,"misses":0,"writes":0}}},"flows":{"ms":5,"queries":4,"query_ms":4,"query_max_ms":2,"outside_query_ms":1},"preload":{"ms":300,"queries":1,"query_ms":200,"query_max_ms":200,"outside_query_ms":100,"cache":{"page_settings":{"hits":200,"misses":160,"writes":0}}},"image_checks":{"ms":10,"queries":0,"query_ms":0,"query_max_ms":0,"outside_query_ms":10},"check_prints":{"ms":600,"queries":18,"query_ms":590,"query_max_ms":500,"outside_query_ms":10,"cache":{"page_check":{"hits":2,"misses":0,"writes":0}}},"cached_checks":{"ms":20,"queries":0,"query_ms":0,"query_max_ms":0,"outside_query_ms":20,"cache":{"page_check":{"hits":150,"misses":30,"writes":0}}},"keywords":{"ms":4,"queries":2,"query_ms":1,"query_max_ms":0.5,"outside_query_ms":3},"ai_settings":{"ms":5,"queries":2,"query_ms":1,"query_max_ms":0.5,"outside_query_ms":4,"cache":{"other":{"hits":0,"misses":1,"writes":1}}},"facebook":{"ms":5,"queries":2,"query_ms":1,"query_max_ms":0.5,"outside_query_ms":4},"routes":{"ms":0.1,"queries":0,"query_ms":0,"query_max_ms":0,"outside_query_ms":0.1},"cells":{"ms":200,"queries":0,"query_ms":0,"query_max_ms":0,"outside_query_ms":200,"page_max_ms":3,"pages_over_100ms":0,"pages_over_1s":0},"gateways":{"ms":900,"queries":100,"query_ms":150,"query_max_ms":4,"outside_query_ms":750,"page_max_ms":9,"pages_over_100ms":0,"pages_over_1s":0,"cache":{"page_settings":{"hits":0,"misses":500,"writes":100}}},"connections":{"ms":30,"queries":0,"query_ms":0,"query_max_ms":0,"outside_query_ms":30,"page_max_ms":2,"pages_over_100ms":0,"pages_over_1s":0},"forbeast":{"ms":20,"queries":0,"query_ms":0,"query_max_ms":0,"outside_query_ms":20,"page_max_ms":1,"pages_over_100ms":0,"pages_over_1s":0},"ai_row":{"ms":250,"queries":0,"query_ms":0,"query_max_ms":0,"outside_query_ms":250,"page_max_ms":5,"pages_over_100ms":0,"pages_over_1s":0},"ad_based":{"ms":2,"queries":0,"query_ms":0,"query_max_ms":0,"outside_query_ms":2,"page_max_ms":0.1,"pages_over_100ms":0,"pages_over_1s":0},"new_ads":{"ms":9000,"queries":360,"query_ms":7000,"query_max_ms":800,"outside_query_ms":2000,"page_max_ms":1200,"pages_over_100ms":50,"pages_over_1s":2,"cache":{"ad_group_seen":{"hits":0,"misses":60,"writes":60},"ad_parents":{"hits":0,"misses":60,"writes":60},"ad_status":{"hits":0,"misses":60,"writes":60}}},"row_rest":{"ms":8,"queries":0,"query_ms":0,"query_max_ms":0,"outside_query_ms":8,"page_max_ms":0.2,"pages_over_100ms":0,"pages_over_1s":0},"ai_load":{"ms":70,"queries":2,"query_ms":4,"query_max_ms":2,"outside_query_ms":66},"lists":{"ms":2,"queries":2,"query_ms":1,"query_max_ms":0.5,"outside_query_ms":1,"cache":{"other":{"hits":2,"misses":0,"writes":0}}},"json":{"ms":20,"queries":0,"query_ms":0,"query_max_ms":0,"outside_query_ms":20}}}
```

## Evidence per done-when item

1. **Every case has a passing test, or a measurement.** 18 test runs, 591 assertions. S-336.4.2 is a measurement, and the time part of 4.1 and the numbers of 4.3 are also measured. **Red first (b8ceb497):** 16 of the 18 runs. Nine failed because the class did not exist, and seven because no line was written or the limit was never used. The other two were green on the old code, as they should be, because they check that nothing changes: 1.1 and the 9,999 ms run of 1.2. The check for unreadable listeners (1.4) was added after the timer, so it was never red.
2. **Related tests: 67 files, 922 tests, 10,247 assertions, no failures** (at b76789a4, one file at a time). They are every test file that mentions `chatbot/data`, `ChatbotController`, `AdGroups`, `newUnassigned` or the timer, plus `tests/Feature/PageSettings` (spec 333). They include `ChatbotDataSpeedTest` (spec 207), unchanged. Some files report PHPUnit deprecations. There was no failure to compare, so the base was not run. The full suite was not run. The speed script and the documents came later, and no test loads them.
3. **Example, allowed fields, cost, 4.2 and 4.3:** above and below.
4. **Stories** added. `git diff 2d2a3531 --stat` is at the end. No migration.
5. **Merge danger** is below. The read command was tried on two made-up log files and on the local run's log, with crafted lines: it printed the numbers and none of the sentinel text.
6. **The branch is pushed.** The final commit is in the report.

### Cost (S-336.4.1)

Old code and new code took turns, with the first one swapped each time, in one process. Each got one load first that isn't counted. The data is that of 4.2. Other work was running on this computer.

| Loads | Code | Count | Average | Maximum | Over 10 / 30 / 60 s |
|---|---|---|---|---|---|
| Warm | 2d2a3531 | 40 | 1,740.0 ms | 2,092.1 ms | 0 / 0 / 0 |
| Warm | timer | 40 | 1,748.4 ms | 2,149.4 ms | 0 / 0 / 0 |
| Cold (cache cleared before each) | 2d2a3531 | 20 | 9,301.2 ms | 15,054.1 ms | 3 / 0 / 0 |
| Cold | timer | 20 | 9,207.9 ms | 11,530.8 ms | 5 / 0 / 0 |

- **Warm: 8.4 ms more on average (0.48%).** This is within the limit of 2% or 50 ms.
- **Cold: 93.3 ms less (-1.00%).** This is noise, not a speed-up. Single loads differ by seconds, so these loads can't show a cost this small.
- In the warm runs, Laravel's clock stood still, so no cache expired on only one side. The measuring clock was real.
- A test shows that the queries and cache store calls are the same, in the same order. A slow request adds one cache `add`. Lock calls are not part of that test.

### Local findings (S-336.4.2)

**This is made-up data on one computer. It shows what can be slow. It does not prove the cause on production.**

- **Setup:** MySQL 8.0.42 (already installed), 127.0.0.1:3336, its own data folder, 512 MB buffer pool, no binary log. Each load was its own PHP process. `data()` was called directly, without middleware. The data folder was 1.2 GB. Free disk space was 168 GB before and 167 GB after. 358 of the 359 migrations ran; the other one is SQL for Postgres only, and earlier migrations add its indexes. Half of the pages have a made-up Forbeast token.
- **Cache:** the file store. It serializes values, as Redis does. It reads one file per key with no network, so `many()` of 360 keys is 360 file reads. Redis does it in one network call. The cost of cache calls is therefore different on production, and a lock is a file lock here.
- **Data:** 180 pages, 60 of them Ad-based with 3 groups each; 420,000 chats over 30 days (320,000 with an ad id, all on Ad-based pages); 120,000 customers (1 in 20 without page_id); 390,240 ad report rows; 7,200 ad catalogue rows; 433,260 page settings rows (420,000 inactive history, 13,260 active). No page has a cached Check or a stored image check, no gateway is set up, and there are no bot replies.

| Load | Time | Queries | Query time | `new_ads` | `gateways` | `check_prints` |
|---|---|---|---|---|---|---|
| Cold, first run (15:48:37) | 12,329.1 ms | not totalled | not totalled | 8,545.0 ms | 1,002.7 ms | 873.1 ms |
| Second, right after it (15:48:39) | 2,196.5 ms | not totalled | not totalled | 145.3 ms | 14.0 ms | 1,128.3 ms |
| After the caches expired (16:00:01) | 10,356.7 ms | 588 | 6,770 ms | 6,830.4 ms | 626.6 ms | 791.3 ms |
| Second, 13 s after that one (16:00:14) | 2,151.3 ms | 98 | 1,410 ms | 164.8 ms | 14.5 ms | 1,189.8 ms |
| Cold, with query shapes listed (16:10:31) | 10,155.8 ms | 594 | 6,214 ms | 5,996.2 ms | 986.4 ms | 931.3 ms |

`unexplained_ms` was 0 in every load. The full numbers of the last three loads are at the end. The first two were only shown on screen and not saved, so the table has only their main numbers. The expired load ran about 11 minutes after the one before it, so every cache of up to 10 minutes had really expired. The flow check print is kept for 24 hours, so it was still cached.

1. **`newUnassigned()` takes most of a cold or expired load:** 6.0 to 8.5 s in the three. With nothing cached, it makes about 6 queries for each Ad-based page (362 for 60 pages, including the table check), and 28% to 39% of the step's time is outside queries. In the load with query shapes, the 60 chat queries took 1.8 s in total, the 60 customer queries 0.9 s, and the two status queries on ad reports 0.8 s. The longest page took 1.0 s in the first cold load, and 33 to 45 pages took over 100 ms. Its caches last 120 s (chats and customers) and 300 s (parents and status). A repeat at 77 s, as on the larger site, could still hit them. So on this data, this step alone doesn't explain a second slow load.
2. **What `preload()` reads is kept for only 2 s** (`MEMO_TTL`). It does not put what it reads from the database in the cache. Once a load passes 2 s, each page is read again. On cold and expired loads, `gateways` (the first step that reads each page's settings) makes 165 to 177 more queries, 825 to 885 cache misses and as many writes as queries, and 0.5 to 0.8 s outside queries. The later steps then use the new copy. Other steps also read pages again.
3. **On a repeat load, `check_prints` is the slowest step:** 1.1 to 1.2 s of 2.2 s, and 0.8 to 0.9 s of a slow load. Almost all of it is one query on page settings (`MAX(id)`, `MAX(replaced_at)`, grouped by page). MySQL's plan is an index scan of about 421,576 rows, so it reads the whole table, including the history. It is not cached and runs on every load. It took 0.7 to 1.9 s in the loads.
4. **`columns` and `check_prints` each run the same `SELECT DISTINCT key` query** on active chatbot settings: 0.3 s for the two in both loads with query shapes.
5. **On a second load,** `new_ads` still makes one table check per Ad-based page (60 queries), although its caches hit. They took 40 to 87 ms here.
6. **PHP and cache work outside queries:** `ai_row` takes about 0.2 to 0.3 s and `cells` about 0.15 to 0.2 s, and neither makes any query. The answer is about 3.8 MB, and the JSON step takes 12 to 19 ms.

None of these explains 44 to 54 s. The site's first line should show which step takes the time there.

### Spec 207 query count with Ad-based pages (S-336.4.3)

A temporary test (deleted, not committed) used the spec 207 data, with the cache in the database on SQLite, and called `data()` directly. The counts are the timer's. The test's own listeners stacked up from round to round. In the third and fourth rounds, their totals were exactly 3 and 4 times the timer's, as expected. The first two rounds matched once and twice.

| Ad-based pages | Cold queries | Warm queries | `new_ads`, cold / warm |
|---|---|---|---|
| 0 | 66 | 45 | 0 / 0 |
| 39 of 117 | **535** | **201** | 470 / 156 |

- The spec 207 test allows 60 queries, and no query shape more than 10 times. With 39 Ad-based pages, the count goes over the total both cold and warm. Each Ad-based page adds about 12 queries cold and 4 warm, including the reads and writes of the database cache. A cold load also runs the chat query and the customer query once for each Ad-based page (39 each).
- The 66 without Ad-based pages isn't a failure of that test. Here, cold means that the whole cache is cleared. The real test clears only the settings, the chat stats and the page map, and it passes unchanged.
- The limits did not change.

## Story changes

S-336.1 to S-336.4 were added to `qa/stories.md` as slice 336. No other story changed.

## Rulings

- **Two steps added:** `access` (its query would otherwise be unexplained) and `lists` (the flow names, gateway, bots and site AI, read after the rows).
- **"Whole request" is `data()` only.** Starting Laravel, the session, middleware and sending the answer are not in the total. Nginx or the browser can show a longer time.
- **`pages` counts the pages the loop started,** and `ad_based_pages` the pages where the new ads were looked up. On an exception, they show how far it got.
- **"Over" means more than 100 ms or 1 s.**
- **An exception from a class without a name:** only the part before `@` is logged, because PHP puts the file path after it.
- **If the timer itself fails, there is no line.** The line would have wrong numbers.
- **If the cache says no without an error** (a store that fails quietly, or the `null` store), it looks the same as the 60 s limit, and no line is written. Checking would need another cache call.
- **What the cache counts leave out:** `add()` on Redis, file and database, `increment()` and locks send no events. Only the default store is counted, so a store that reads through another one is not counted twice. The app has no `Cache::store()` call.
- **What the query numbers leave out:** a query that fails sends no event, so its time is in `outside_query_ms`, as is the wait for a connection. Laravel rounds each query to 0.01 ms.
- **A request that PHP stops** (time limit, out of memory, or a killed worker) can't write a line.
- **The speed script is committed,** so the reviewer can repeat the run.

## Merge danger

- **Risk of the change:** a screen that staff use all day. The answer is checked byte for byte against the old code. The timer catches its own failures.
- **Mixed code:** the new controller needs the new class. If the controller arrives without it, `/chatbot/data` fails with a 500. Release both together, and reload PHP-FPM after the files are in place. The new class alone does nothing. There is no migration, queued job, saved value or setting. The only new cache key is `chatbot:pages-list-slow` (60 s).
- **Log size:** about 3.3 to 3.7 KB per line, at most one a minute per site: at most about 5.3 MB a day, if every minute has a slow load. If the cache fails, every slow request writes a line. A log level above `warning` hides it. This command prints only that level: `php artisan config:show logging.channels.single.level` (`daily` if the site uses that channel).
- **Long-running processes:** listeners and numbers live only during `data()`, and the tests run it many times in one process. Queue workers don't call it. Peak memory is for the whole PHP process, so it is exact for a PHP-FPM request, but not for a long-running one.
- **Reverting:** revert b76789a4, or the whole branch, and reload PHP-FPM. Nothing else is needed. Any key left in the cache expires within 60 s, and log lines already written stay.
- **Incepxion cherry-pick (6ae5949b):** the product files are `app/Services/Chatbot/PagesListTimer.php` and `app/Http/Controllers/ChatbotController.php`. The tests are `tests/Feature/Chatblast/PagesListTimerTest.php`, `tests/Feature/Chatblast/Support/BaseChatbotData.php` and `tests/perf/pages336.php`. The documents are the spec, this result and `qa/stories.md`. At 6ae5949b, the controller, `AdGroups`, `PageSettings` and `ChatbotPageCheck` are the same as at 2d2a3531, and so is the Laravel version (12.19.3). Of the files compared, only `qa/stories.md` differs, so expect a conflict only there. The cherry-pick itself was not tried.
- **Check after release (read-only).** A person opens the Chatbot pages list as usual. If `data()` takes 10 s or more, one line is written. No line can also mean a load under 10 s, a line in the last 60 s, or the log level. Do not open the page again and again to get a line. Then, in the site's folder, run the command below. It reads at most the last 300 MB of each of the two newest `laravel*.log` files, and takes the last 5 lines with this message. It loads the class constants without starting Laravel, and prints only the line's time, its numbers for known step and family names, and the exception's class. It changes nothing.

```bash
tail -qc 300000000 $(ls -tr storage/logs/laravel*.log | tail -2) | grep -a 'Chatbot pages list slow' | tail -n 5 | php -r '
require "vendor/autoload.php";
$steps = App\Services\Chatbot\PagesListTimer::STEPS;
$num = fn ($a, $keys) => implode(" ", array_map(fn ($k) => $k . "=" . $a[$k], array_filter($keys, fn ($k) => is_int($a[$k] ?? null) || is_float($a[$k] ?? null))));
while (($l = fgets(STDIN)) !== false) {
    if (!preg_match("/^\[(\d{4}-\d\d-\d\d \d\d:\d\d:\d\d)\] \w+\.WARNING: Chatbot pages list slow (\{.*\})\s*$/", $l, $m) || !is_array($c = json_decode($m[2], true))) continue;
    echo $m[1], " ", $num($c, ["total_ms", "pages", "ad_based_pages", "peak_memory_mb", "unexplained_ms"]);
    if (preg_match("/^[A-Za-z0-9_\\\\]{1,150}\z/", is_string($c["exception"] ?? null) ? $c["exception"] : "")) echo " exception=", $c["exception"];
    echo "\n";
    foreach ($steps as $s) {
        $v = is_array($c["steps"][$s] ?? null) ? $c["steps"][$s] : [];
        echo "  ", $s, ": ", $num($v, ["ms", "queries", "query_ms", "query_max_ms", "outside_query_ms", "page_max_ms", "pages_over_100ms", "pages_over_1s"]);
        foreach (["page_settings", "ad_group_seen", "ad_parents", "ad_status", "chat_stats", "page_check", "other"] as $f) if (is_array($v["cache"][$f] ?? null)) echo " | ", $f, " ", $num($v["cache"][$f], ["hits", "misses", "writes"]);
        echo "\n";
    }
}'
```

## Full numbers of the saved local loads (made-up data, not production)

Cold, with the query shapes listed (16:10:31). The listing adds a small cost:

```json
{"total_ms":10155.8,"pages":180,"ad_based_pages":60,"peak_memory_mb":104,"unexplained_ms":0,"steps":{"access":{"ms":3.8,"queries":1,"query_ms":0.4,"query_max_ms":0.4,"outside_query_ms":3.4},"columns":{"ms":255.2,"queries":3,"query_ms":254.1,"query_max_ms":253.1,"outside_query_ms":1.2},"pages":{"ms":10,"queries":4,"query_ms":3.3,"query_max_ms":1.8,"outside_query_ms":6.7},"settings_read":{"ms":133.4,"queries":1,"query_ms":57,"query_max_ms":57,"outside_query_ms":76.3},"chat_stats":{"ms":246.9,"queries":5,"query_ms":228.4,"query_max_ms":115.9,"outside_query_ms":18.5,"cache":{"chat_stats":{"hits":0,"misses":1,"writes":1},"other":{"hits":0,"misses":1,"writes":1}}},"flows":{"ms":3.3,"queries":4,"query_ms":2.4,"query_max_ms":1.1,"outside_query_ms":0.9},"preload":{"ms":907.4,"queries":1,"query_ms":884.8,"query_max_ms":884.8,"outside_query_ms":22.7,"cache":{"page_settings":{"hits":0,"misses":360,"writes":0}}},"image_checks":{"ms":14.6,"queries":0,"query_ms":0,"query_max_ms":0,"outside_query_ms":14.6},"check_prints":{"ms":931.3,"queries":26,"query_ms":914.2,"query_max_ms":824.8,"outside_query_ms":17.1,"cache":{"page_check":{"hits":0,"misses":2,"writes":2}}},"cached_checks":{"ms":10.7,"queries":0,"query_ms":0,"query_max_ms":0,"outside_query_ms":10.7,"cache":{"page_check":{"hits":0,"misses":180,"writes":0}}},"keywords":{"ms":3.6,"queries":2,"query_ms":1.1,"query_max_ms":0.6,"outside_query_ms":2.4},"ai_settings":{"ms":6.9,"queries":2,"query_ms":1.3,"query_max_ms":1.1,"outside_query_ms":5.5,"cache":{"other":{"hits":0,"misses":1,"writes":1}}},"facebook":{"ms":4.2,"queries":2,"query_ms":1.1,"query_max_ms":0.8,"outside_query_ms":3.1},"routes":{"ms":0.1,"queries":0,"query_ms":0,"query_max_ms":0,"outside_query_ms":0.1},"cells":{"ms":188.4,"queries":0,"query_ms":0,"query_max_ms":0,"outside_query_ms":188.4,"page_max_ms":2.5,"pages_over_100ms":0,"pages_over_1s":0},"gateways":{"ms":986.4,"queries":174,"query_ms":206.8,"query_max_ms":2,"outside_query_ms":779.6,"page_max_ms":79.2,"pages_over_100ms":0,"pages_over_1s":0,"cache":{"page_settings":{"hits":0,"misses":870,"writes":174}}},"connections":{"ms":25.6,"queries":0,"query_ms":0,"query_max_ms":0,"outside_query_ms":25.6,"page_max_ms":1.2,"pages_over_100ms":0,"pages_over_1s":0},"forbeast":{"ms":16.9,"queries":0,"query_ms":0,"query_max_ms":0,"outside_query_ms":16.9,"page_max_ms":0.5,"pages_over_100ms":0,"pages_over_1s":0},"ai_row":{"ms":280.4,"queries":0,"query_ms":0,"query_max_ms":0,"outside_query_ms":280.4,"page_max_ms":3.3,"pages_over_100ms":0,"pages_over_1s":0},"ad_based":{"ms":1.6,"queries":0,"query_ms":0,"query_max_ms":0,"outside_query_ms":1.6,"page_max_ms":0,"pages_over_100ms":0,"pages_over_1s":0},"new_ads":{"ms":5996.2,"queries":362,"query_ms":3651,"query_max_ms":45.2,"outside_query_ms":2345.3,"page_max_ms":133.4,"pages_over_100ms":33,"pages_over_1s":0,"cache":{"ad_group_seen":{"hits":0,"misses":60,"writes":60},"ad_parents":{"hits":0,"misses":60,"writes":60},"ad_status":{"hits":0,"misses":60,"writes":60},"page_settings":{"hits":0,"misses":5,"writes":1}}},"row_rest":{"ms":7.2,"queries":0,"query_ms":0,"query_max_ms":0,"outside_query_ms":7.2,"page_max_ms":0.1,"pages_over_100ms":0,"pages_over_1s":0},"ai_load":{"ms":103.4,"queries":5,"query_ms":6.3,"query_max_ms":1.4,"outside_query_ms":97.1,"cache":{"page_settings":{"hits":133,"misses":158,"writes":5}}},"lists":{"ms":2.8,"queries":2,"query_ms":1.5,"query_max_ms":1.2,"outside_query_ms":1.3,"cache":{"other":{"hits":2,"misses":0,"writes":0}}},"json":{"ms":15.4,"queries":0,"query_ms":0,"query_max_ms":0,"outside_query_ms":15.4}}}
```

Second, 13 s after the expired load (16:00:14):

```json
{"total_ms":2151.3,"pages":180,"ad_based_pages":60,"peak_memory_mb":94,"unexplained_ms":0,"steps":{"access":{"ms":4.5,"queries":1,"query_ms":0.5,"query_max_ms":0.5,"outside_query_ms":3.9},"columns":{"ms":105,"queries":3,"query_ms":103,"query_max_ms":102.2,"outside_query_ms":2},"pages":{"ms":10.9,"queries":4,"query_ms":3.3,"query_max_ms":1.2,"outside_query_ms":7.6},"settings_read":{"ms":132.3,"queries":1,"query_ms":65.3,"query_max_ms":65.3,"outside_query_ms":67},"chat_stats":{"ms":2.2,"queries":1,"query_ms":0.8,"query_max_ms":0.8,"outside_query_ms":1.4,"cache":{"chat_stats":{"hits":1,"misses":0,"writes":0}}},"flows":{"ms":3.4,"queries":4,"query_ms":2.4,"query_max_ms":1.2,"outside_query_ms":0.9},"preload":{"ms":53,"queries":0,"query_ms":0,"query_max_ms":0,"outside_query_ms":53,"cache":{"page_settings":{"hits":180,"misses":180,"writes":0}}},"image_checks":{"ms":13.7,"queries":0,"query_ms":0,"query_max_ms":0,"outside_query_ms":13.7},"check_prints":{"ms":1189.8,"queries":18,"query_ms":1181.1,"query_max_ms":1102.2,"outside_query_ms":8.7,"cache":{"page_check":{"hits":2,"misses":0,"writes":0}}},"cached_checks":{"ms":10.5,"queries":0,"query_ms":0,"query_max_ms":0,"outside_query_ms":10.5,"cache":{"page_check":{"hits":0,"misses":180,"writes":0}}},"keywords":{"ms":3.1,"queries":2,"query_ms":0.9,"query_max_ms":0.5,"outside_query_ms":2.3},"ai_settings":{"ms":3.7,"queries":0,"query_ms":0,"query_max_ms":0,"outside_query_ms":3.7,"cache":{"other":{"hits":1,"misses":0,"writes":0}}},"facebook":{"ms":4.1,"queries":2,"query_ms":0.9,"query_max_ms":0.6,"outside_query_ms":3.2},"routes":{"ms":0.1,"queries":0,"query_ms":0,"query_max_ms":0,"outside_query_ms":0.1},"cells":{"ms":151,"queries":0,"query_ms":0,"query_max_ms":0,"outside_query_ms":151,"page_max_ms":1.8,"pages_over_100ms":0,"pages_over_1s":0},"gateways":{"ms":14.5,"queries":0,"query_ms":0,"query_max_ms":0,"outside_query_ms":14.5,"page_max_ms":0.3,"pages_over_100ms":0,"pages_over_1s":0},"connections":{"ms":17.3,"queries":0,"query_ms":0,"query_max_ms":0,"outside_query_ms":17.3,"page_max_ms":2.3,"pages_over_100ms":0,"pages_over_1s":0},"forbeast":{"ms":8.8,"queries":0,"query_ms":0,"query_max_ms":0,"outside_query_ms":8.8,"page_max_ms":0.2,"pages_over_100ms":0,"pages_over_1s":0},"ai_row":{"ms":233.2,"queries":0,"query_ms":0,"query_max_ms":0,"outside_query_ms":233.2,"page_max_ms":15.1,"pages_over_100ms":0,"pages_over_1s":0},"ad_based":{"ms":1.2,"queries":0,"query_ms":0,"query_max_ms":0,"outside_query_ms":1.2,"page_max_ms":0,"pages_over_100ms":0,"pages_over_1s":0},"new_ads":{"ms":164.8,"queries":60,"query_ms":50.8,"query_max_ms":1.5,"outside_query_ms":114,"page_max_ms":4,"pages_over_100ms":0,"pages_over_1s":0,"cache":{"ad_group_seen":{"hits":60,"misses":0,"writes":0},"ad_parents":{"hits":60,"misses":0,"writes":0},"ad_status":{"hits":60,"misses":0,"writes":0}}},"row_rest":{"ms":3.8,"queries":0,"query_ms":0,"query_max_ms":0,"outside_query_ms":3.8,"page_max_ms":0.1,"pages_over_100ms":0,"pages_over_1s":0},"ai_load":{"ms":1.7,"queries":0,"query_ms":0,"query_max_ms":0,"outside_query_ms":1.7},"lists":{"ms":1.7,"queries":2,"query_ms":1,"query_max_ms":0.7,"outside_query_ms":0.7,"cache":{"other":{"hits":2,"misses":0,"writes":0}}},"json":{"ms":17,"queries":0,"query_ms":0,"query_max_ms":0,"outside_query_ms":17}}}
```

After the caches expired (16:00:01):

```json
{"total_ms":10356.7,"pages":180,"ad_based_pages":60,"peak_memory_mb":104,"unexplained_ms":0,"steps":{"access":{"ms":6.9,"queries":1,"query_ms":0.9,"query_max_ms":0.9,"outside_query_ms":5.9},"columns":{"ms":80.8,"queries":3,"query_ms":77.8,"query_max_ms":76.8,"outside_query_ms":3},"pages":{"ms":10.4,"queries":4,"query_ms":2.8,"query_max_ms":1.3,"outside_query_ms":7.7},"settings_read":{"ms":137,"queries":1,"query_ms":61.1,"query_max_ms":61.1,"outside_query_ms":75.9},"chat_stats":{"ms":631.8,"queries":5,"query_ms":605.7,"query_max_ms":310.8,"outside_query_ms":26.1,"cache":{"chat_stats":{"hits":0,"misses":1,"writes":1},"other":{"hits":0,"misses":1,"writes":1}}},"flows":{"ms":4.7,"queries":4,"query_ms":3,"query_max_ms":1.3,"outside_query_ms":1.7},"preload":{"ms":602.7,"queries":1,"query_ms":332,"query_max_ms":332,"outside_query_ms":270.7,"cache":{"page_settings":{"hits":0,"misses":360,"writes":0}}},"image_checks":{"ms":19.8,"queries":0,"query_ms":0,"query_max_ms":0,"outside_query_ms":19.8},"check_prints":{"ms":791.3,"queries":20,"query_ms":777.4,"query_max_ms":682.7,"outside_query_ms":13.9,"cache":{"page_check":{"hits":1,"misses":1,"writes":1}}},"cached_checks":{"ms":16.9,"queries":0,"query_ms":0,"query_max_ms":0,"outside_query_ms":16.9,"cache":{"page_check":{"hits":0,"misses":180,"writes":0}}},"keywords":{"ms":4.9,"queries":2,"query_ms":1.6,"query_max_ms":0.9,"outside_query_ms":3.4},"ai_settings":{"ms":7.7,"queries":2,"query_ms":0.9,"query_max_ms":0.7,"outside_query_ms":6.8,"cache":{"other":{"hits":0,"misses":1,"writes":1}}},"facebook":{"ms":6.5,"queries":2,"query_ms":1.2,"query_max_ms":0.9,"outside_query_ms":5.3},"routes":{"ms":0.1,"queries":0,"query_ms":0,"query_max_ms":0,"outside_query_ms":0.1},"cells":{"ms":170.9,"queries":0,"query_ms":0,"query_max_ms":0,"outside_query_ms":170.9,"page_max_ms":2.4,"pages_over_100ms":0,"pages_over_1s":0},"gateways":{"ms":626.6,"queries":165,"query_ms":152.7,"query_max_ms":2.4,"outside_query_ms":473.9,"page_max_ms":6.4,"pages_over_100ms":0,"pages_over_1s":0,"cache":{"page_settings":{"hits":0,"misses":825,"writes":165}}},"connections":{"ms":26.6,"queries":0,"query_ms":0,"query_max_ms":0,"outside_query_ms":26.6,"page_max_ms":4.4,"pages_over_100ms":0,"pages_over_1s":0},"forbeast":{"ms":15,"queries":0,"query_ms":0,"query_max_ms":0,"outside_query_ms":15,"page_max_ms":0.3,"pages_over_100ms":0,"pages_over_1s":0},"ai_row":{"ms":244.1,"queries":0,"query_ms":0,"query_max_ms":0,"outside_query_ms":244.1,"page_max_ms":2.2,"pages_over_100ms":0,"pages_over_1s":0},"ad_based":{"ms":1.4,"queries":0,"query_ms":0,"query_max_ms":0,"outside_query_ms":1.4,"page_max_ms":0,"pages_over_100ms":0,"pages_over_1s":0},"new_ads":{"ms":6830.4,"queries":362,"query_ms":4740.6,"query_max_ms":96.8,"outside_query_ms":2089.8,"page_max_ms":164.4,"pages_over_100ms":37,"pages_over_1s":0,"cache":{"ad_group_seen":{"hits":0,"misses":60,"writes":60},"ad_parents":{"hits":0,"misses":60,"writes":60},"ad_status":{"hits":0,"misses":60,"writes":60},"page_settings":{"hits":0,"misses":5,"writes":1}}},"row_rest":{"ms":6.3,"queries":0,"query_ms":0,"query_max_ms":0,"outside_query_ms":6.3,"page_max_ms":0.1,"pages_over_100ms":0,"pages_over_1s":0},"ai_load":{"ms":93.1,"queries":14,"query_ms":11.5,"query_max_ms":1,"outside_query_ms":81.6,"cache":{"page_settings":{"hits":124,"misses":194,"writes":14}}},"lists":{"ms":1.8,"queries":2,"query_ms":1,"query_max_ms":0.8,"outside_query_ms":0.8,"cache":{"other":{"hits":2,"misses":0,"writes":0}}},"json":{"ms":18.9,"queries":0,"query_ms":0,"query_max_ms":0,"outside_query_ms":18.9}}}
```

The longest query shapes in the cold load (placeholders only):

```
60 x, total 1802 ms, longest 45.2 ms: select psid, MAX(received_at) as last_at, MIN(received_at) as first_at, json_unquote(json_extract(`payload`, '$."ad_id"')) as `ad` from `botcake_chats` where (json_extract(`payload`, '$."_standby"') is null OR json_type(json_extra
1 x, total 885 ms, longest 884.8 ms: (select `id`, `provider`, `key`, `value`, `is_secret`, `page_name` from `page_settings` where `page_name` in (?…) and `active` = ?) union all (select null as `id`, null as `provider`, null as `key`, null as `value`, null as `is_se
60 x, total 876 ms, longest 18.6 ms: select `psid`, `ad_id`, `last_interactive_at`, `first_seen_at` from `botcake_psids` where (`page_id` = ? or (`page_id` is null and LOWER(TRIM(page)) = ?)) and `ad_id` is not null and `ad_id` <> ? and (`last_interactive_at` >= ? or
1 x, total 825 ms, longest 824.8 ms: select page_name, MAX(id) AS max_id, MAX(replaced_at) AS max_replaced from `page_settings` where `provider` in (?…) group by `page_name`
60 x, total 578 ms, longest 16.3 ms: select ad_id, MIN(day) AS first_day, MAX(day) AS last_day, MAX(CASE WHEN amount_spent_php > 0 THEN day END) AS last_spend, MIN(CASE WHEN NOT (LOWER(TRIM(COALESCE(campaign_delivery, ''))) LIKE 'active%' AND LOWER(TRIM(COALESCE(ad_s
2 x, total 332 ms, longest 253.1 ms: select distinct `key` from `page_settings` where `provider` = ? and `active` = ?
60 x, total 255 ms, longest 5.8 ms: select a.ad_id, SUM(COALESCE(a.amount_spent_php, 0)) AS spend, MAX(CASE WHEN (LOWER(TRIM(COALESCE(a.campaign_delivery, ''))) LIKE 'active%' AND LOWER(TRIM(COALESCE(a.ad_set_delivery, ''))) LIKE 'active%') THEN 1 ELSE 0 END) AS on_
180 x, total 215 ms, longest 2.0 ms: (select `id`, `provider`, `key`, `value`, `is_secret`, `page_name` from `page_settings` where `page_name` in (?) and `active` = ?) union all (select null as `id`, null as `provider`, null as `key`, null as `value`, null as `is_sec
1 x, total 116 ms, longest 115.9 ms: select (select `received_at` from `botcake_chats` where (json_extract(`payload`, '$."_standby"') is null OR json_type(json_extract(`payload`, '$."_standby"')) = 'NULL') and `page_id` = ? and `received_at` is not null order by `rec
1 x, total 88 ms, longest 87.6 ms: select (select `received_at` from `botcake_chats` where (json_extract(`payload`, '$."_standby"') is null OR json_type(json_extract(`payload`, '$."_standby"')) = 'NULL') and `page_id` = ? and `received_at` is not null order by `rec
```

And in a second load 5 s after it (4,009 ms in total; its one grouped read took 1,874 ms):

```
1 x, total 1874 ms, longest 1874.5 ms: select page_name, MAX(id) AS max_id, MAX(replaced_at) AS max_replaced from `page_settings` where `provider` in (?…) group by `page_name`
2 x, total 319 ms, longest 207.1 ms: select distinct `key` from `page_settings` where `provider` = ? and `active` = ?
1 x, total 128 ms, longest 127.8 ms: select * from `page_settings` where `active` = ? and `provider` in (?…) and `key` in (?…) order by `id` asc
60 x, total 87 ms, longest 3.0 ms: select exists (select 1 from information_schema.tables where table_schema = schema() and table_name = 'ads_manager_reports' and table_type in ('BASE TABLE', 'SYSTEM VERSIONED')) as `exists`
5 x, total 7 ms, longest 1.7 ms: select exists (select 1 from information_schema.tables where table_schema = schema() and table_name = 'chatbot_flows' and table_type in ('BASE TABLE', 'SYSTEM VERSIONED')) as `exists`
```

## Cleaning up, mistakes and not verified

- **Cleaned up:** only the server on port 3336 was shut down (after checking its data folder), and its log says "Normal shutdown". Nothing listens on the port, its process is gone, and `mysql336` and `perf336` are deleted. The other MySQL servers, on ports 3306 and 3313 to 3319, were never connected to.
- **Denials:** none.
- **Mistakes, all fixed:** the first related-test loop ran only one file, so it was run again. The first warm cost run stopped on a typing mistake in the speed script before any load, so it ran after the cold one. A test of the read command copied `vendor` into the scratch folder because Git Bash copies instead of linking. The copy was checked for links and deleted, and this worktree's `vendor` was not touched. The first read command could show older lines than the newest ones, and now it doesn't. Two short temporary files were made in `/tmp` while writing the plan, and deleted.
- **Not verified:** production data, MySQL 8.4, Redis, PHP-FPM with OPcache, several people loading at once, a browser, and the full suite. Other test runs shared this computer, so every time here may be affected.

### git diff 2d2a3531 --stat

```
 app/Http/Controllers/ChatbotController.php          |  49 +++-
 app/Services/Chatbot/PagesListTimer.php             | 263 +++++++++++++++++++++
 docs/specs/336-pages-list-timer.md                  |  64 +++++
 docs/specs/336-pages-list-timer.result.md           | 225 ++++++++++++++++++
 qa/stories.md                                       |  29 +++
 tests/Feature/Chatblast/PagesListTimerTest.php      | 766 ++++++++++++++++++++++++++++++++++++++++++++++++++++++++++++
 tests/Feature/Chatblast/Support/BaseChatbotData.php | 151 ++++++++++++
 tests/perf/pages336.php                             | 256 ++++++++++++++++++++
 8 files changed, 1792 insertions(+), 11 deletions(-)
```
