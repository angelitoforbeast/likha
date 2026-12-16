# 401 result: chatbot event clean-up by date, and the send-health query

Branch `fix/401-prune-by-date`, built on `1d777893` (live). Not pushed, merged or deployed. No migration.

Commits, oldest first:
- `b3bbb1c0` docs(specs): the spec;
- `6b377df4` fix(chatbot): the prune by date, the hourly budgeted command, firstConfirmed per via, the tests;
- `1e6940ae` test(company): the 381 route scan's allow pattern for the new firstConfirmed shape;
- this result file and slice 401 in `qa/stories.md`.

## What changed

| Where | What |
|---|---|
| `ChatbotEvents::prune(?budget, ?pauseMs)` | Walks by created_at instead of id (below). Same rows: `created_at < now - 30 days`, every type but `order`, one pass per served company through `Company::scope(…, 'page_id', null, 'id')` (no clause with one company). Returns the rows deleted. |
| `botcake:prune-chats {--budget=}` | botcake_chats (90 days): once per Manila day (`BotcakeChat::pruneDaily`, the same day flag as before). chatbot_events: every run, within the budget (`--budget` seconds, else `chatbot.events_prune.budget_seconds`). |
| `chatblast:auto` | No prune any more (S-401.4). |
| Schedule (`routes/console.php`) | `botcake:prune-chats`: was daily 04:25 Manila; now `hourlyAt(35)` Manila, `withoutOverlapping(60)`, `runInBackground()`. |
| `config/chatbot.php` `events_prune` | `budget_seconds` 600 (`CHATBOT_EVENTS_PRUNE_BUDGET_SECONDS`), `pause_ms` 500, `batch` 5000, `window_minutes` 10 (each with a `CHATBOT_EVENTS_PRUNE_*` env). |
| `RealSendTime::firstConfirmed` | One MIN per via value and status; a found date cached a day (was 10 minutes); a null still 60 s. |
| `BotcakeChat::pruneDaily` | Now botcake_chats only and returns the count (null when already done today); called only by the command. |

## The prune walk

Per company (inside `Company::as`):

1. Start: where this company's last run stopped today (cache `chatbot-events:prune-from:<company>` = {Manila day, created_at}),
   else the oldest row (`MIN(created_at)`). The first run of each Manila day starts from the oldest row again, so a row
   that becomes the company's later (a page re-assigned, rows moved in with old dates) is deleted within a day, as with
   the daily prune.
2. Window: `[from, min(from + 10 min, cutoff))`. One batch select in that window (below). The ids are deleted by
   `DELETE … WHERE id IN (…)`.
3. A full batch (5000): the next batch starts at the last row's created_at (keyset, same window). A short batch: the
   window is done; the next one starts at `MIN(created_at) WHERE created_at >= window end` (one seek), so empty stretches
   cost one query, not one per 10 minutes.
4. A pause (500 ms) between batches. When the company's share of the budget is spent, the position is saved and the run
   stops; the next run goes on from there. At the cutoff the position is saved as the cutoff (the next hourly run only
   reads the hour that aged out).

The companies share the budget: each gets the time left divided by the companies left, so a company with little to do
leaves its time to the next and one company's backlog never starves the other.

Rows read per batch: at most the rows in one 10-minute created_at window (about 35k at the ~5M/day average; a busy
window a few times that), plus, after a full batch, the kept rows in the same second. Each row is read about once per
pass (keyset), so a pass reads O(rows in the range), where the id walk read ~160M rows per batch.

### Queries, before and after (MySQL)

| | SQL shape | Why |
|---|---|---|
| Before (slow log #1/#29) | `select id from chatbot_events where [scope] and created_at < ? and type <> ? order by id asc limit 5000` | The planner walks the PRIMARY key in id order and tests each row; ids are not in time order (moved-in rows above 1e9), so a batch examined ~160M rows (avg 1,361 s, max 2,577 s; 52 runs in 24 h). |
| After, batch | `select id, created_at from chatbot_events force index (chatbot_events_created_at_index) where [scope] and created_at >= ? and created_at < ? and type <> ? order by created_at asc, id asc limit 5000` | A range on the created_at index, bounded on both sides (one window). The secondary index holds (created_at, id), already in the ORDER BY's order: no filesort, and LIMIT stops at the 5000th match. FORCE INDEX keeps the planner off the PRIMARY and off (type, created_at) (`type <>` is two ranges over every type). The hint is added only if the index exists (`Schema::hasIndex`, as ChatEchoes does). |
| After, jump | `select min(created_at) from chatbot_events where created_at >= ?` | MIN of the indexed column with a range on it: one index dive ("Select tables optimized away"). Returns a date only. |
| After, delete | `delete from chatbot_events where id in (…5000 ids…)` | PRIMARY lookups, unchanged from before. |
| firstConfirmed before (slow log, ~every 9 min) | `select min(sent_at) from chatbot_replies where via in (?, ?) and confirmed_status = ?` × 3 statuses | An IN on the first column of `chatbot_replies_pending_idx (via, confirmed_status, sent_at)` disables the MIN() dive: ~45M index entries scanned. |
| firstConfirmed after | `select min(sent_at) from chatbot_replies where via = ? and confirmed_status = ?` × 2 gateways × 3 statuses = 6 | Equality on both leading columns: each MIN is one index dive. The smallest of the six is the same value as before (S-401.5). Cached a day when found. |

[scope]: with two active companies the default company's filter is `(page_id in (…) or page_id is null or page_id = '')`,
another company's `page_id in (…)`; with one company there is none. Unchanged from before.

### The one read without the company filter

`ChatbotEvents::nextAt` (the jump and the start) runs `MIN(created_at)` over the table without `Company::scope`. It
returns a date only, never a row; every row the prune reads or deletes comes from the batch select, which has the
company filter. With the filter the MIN would not be one seek (the filter's columns are not in the created_at index), and
a scoped "next own row" query would read an unbounded number of the other company's rows, which the spec rules out. It is
listed in `tests/Feature/Company/scan-allow.php` as a date bound, like the existing `MissedReplies::start` id bound and
`RealSendTime::firstConfirmed` (372u). If this is not acceptable, the alternative is a fixed start date (setting) and a
walk of every 10-minute window from it with no jumps; rows older than that date would then never be deleted.

## How the numbers were chosen

- **Hourly, at :35 Manila.** ~5M rows a day age out (~210k an hour); hourly keeps each run's new work small and steady.
  :35 is clear of the :00 crowd, :10 (meta-ads:hourly, nexus:sync-stock), :15 (chatblast refresh) and :20
  (jnt:track-sync-auto).
- **10-minute budget (spec default).** At most a sixth of each hour. With 1-2 s per batch of 5000 (select + delete,
  unmeasured on the live table) plus the 0.5 s pause, a run deletes roughly 1.2M-2.4M rows when the rows are dense, so
  24 runs a day can delete well over the ~5M new per day; the ~13M backlog should be gone within one to a few days. If
  it goes slower, raise `CHATBOT_EVENTS_PRUNE_BUDGET_SECONDS` (no deploy) or run `php artisan botcake:prune-chats
  --budget=1800` by hand at a quiet hour.
- **500 ms pause.** Gives the app's inserts and reads the database between deletes; costs at most a third of the
  budget.
- **10-minute window.** Bounds a batch's reads to ~35k index entries at the average rate; the spec's one hour would be
  ~210k (and more at the busy hours).
- **Mutex 60 minutes.** A run that dies does not block the next for more than an hour; a normal run ends after about
  10 minutes plus one batch.

## Tests

- `tests/Feature/Chatblast/ChatbotEventsPruneByDateTest.php` (new): 7 tests, S-401.1 x3, S-401.2, S-401.3 x3. S-401.1
  compares the deleted ids with the old id walk's selection (run as reference in the test) on rows of two companies and
  an unmapped page, ids above 1e9 out of time order, orders, the cutoff second, a gap, a window edge and more than a
  batch in one second (batch 2 in the tests). Time is faked (`Sleep::fake(syncWithCarbon: true)`) for the budget tests.
- `tests/Feature/Chatblast/BotcakeChatTest.php`: S-059.12 now asserts botcake_chats is pruned once a day by the command;
  new S-401.4 (chatblast:auto deletes nothing, runs no delete, sets no day flag).
- `tests/Feature/Company/368b/A/RealSendTimeCompanyTest.php`: new S-401.5 (same value as the old query on mixed via
  rows; 6 queries, each `via = ? and confirmed_status = ?`); the 372u cache test now expects a day, not 10 minutes.
- `tests/Feature/Company/368b/A/ChatbotEventsCompanyTest.php`: counts the batch selects only (the MIN seeks read no page).
- Fixture and allow lists: `schedule-one-company.json` (the new prune-chats entry), `scan-allow.php` (`ChatbotEvents::nextAt`,
  a date bound), `scan-allow-381.php` (the stale `AutoChatblast::handle@BotcakeChat` entry removed),
  `381/route-allow-381.php` (the firstConfirmed pattern follows the new SQL shape; same reason).

Runs (2026-12-16, this branch):
- `tests/Feature/Chatblast` + `tests/Feature/Botcake`: 3425 tests in 5 parallel chunks; 3418 passed, 6 skipped, 1 failure
  in `SequencePoolThroughputTest::test_BP_2_H…` (a throughput timing test: 7.98 steps/s against 8, on a machine running
  other workers' suites); it passed alone on a rerun (1 test, 2959 assertions). It does not touch the prune.
- `tests/Feature/Company`: 1091 tests, 1 failure (`EveryGetRouteTest` S-381.5: the route allow pattern still had the
  old `via in (` shape), 1 skipped. Fixed in `1e6940ae`; `tests/Feature/Company/381` + `CompanyScanTest`: 100 tests OK.
- `CompanyScanTest` + `BackgroundPerCompanyTest`: 14 tests OK.
- Full suite not run (per the brief).

## Deploy notes

- No migration.
- The prune now runs only from the scheduler: the server's crontab must run `schedule:run` (it did run the 04:25
  `botcake:prune-chats`; check `crontab -l` before the release).
- A prune still running from today's `chatblast:auto` (the old id walk) keeps its MySQL query running after the deploy:
  look for `select id from chatbot_events … order by id` in `SHOW PROCESSLIST` and kill it (and its php process).
- The firstConfirmed cache key is the same; the old 10-minute entry expires on its own.
- Way back: revert the code commit (the schedule goes back to 04:25 daily and chatblast:auto prunes again).

## Open

- The batch timings and the backlog speed are estimates, not measured on the live table (no production access here).
  The first hourly runs show the real numbers: `chatbot_events: N row(s)` in the command output.
- `BotcakeChat::prune` (botcake_chats, 90 days) still walks by id (`received_at < ? order by id limit 5000`); it is not
  in this spec and stays once a day.
