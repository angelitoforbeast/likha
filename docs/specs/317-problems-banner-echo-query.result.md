# Result 317: the problems banner never slows a page, and its echo query stays small

**Status:** done (pending the reviewer's check; nothing deployed)
**Branch:** `fix/317-problems-banner-echo-query`, cut from origin/main 2ed68f27
**Amendment:** 317-1 (7-day look-back for the older CBB echo check), applied; see Rulings.

## Plan

Risk tier: medium (spec). No migration, no new table, no new index.

**G1. Background banner (PB-1, PB-3)**
- `ProblemsPanel::warm()` computes every source of the banner (sends, Meta codes, echoes, ForbeastWatch events, slow,
  quiet, AI, setup, same IDs, CPU steal) and stores the raw lines in the cache (`chatbot:problems-panel:store:v1`,
  15 min TTL) with the time of each part. A part that fails keeps the lines of the previous run (with its own age);
  one warning line per run names the failed parts.
- Before the lines it runs `ChatEchoes::warm()` (stores `health()`'s result, 15 min TTL) and refreshes
  `BotHealth::problems()`, so the banner and /chatbot/health read the same fresh echo numbers.
- `ProblemsPanel::panel()` (layout, ack-all) only reads the store and applies the acks (page settings, as today), so an
  Acknowledge/Done still shows at once. No store yet: a neutral "Checking for problems…" bar and one warning log per
  15 min. Store older than 3 min: the banner says "as of HH:MM".
- `ChatEchoes::health()` only reads its store (empty until the first run); `BotHealth` and `/chatbot/health` read it.
- New command `chatbot:problems-warm`, every minute, `withoutOverlapping(15)`, `onOneServer()`, `runInBackground()`,
  plus a `Cache::lock` inside (manual runs too) and the 60 s statement limit of `chatbot:results-warm` (MySQL).
- The ack controller no longer forgets the banner cache (the acks are applied at render).

**G2. Bounded echo query (PB-2, amendment 317-1)**
- The older CBB echo check reads only `ECHO_LOOKBACK_DAYS = 7` days before the window start, one query per page with that
  page's own new customers, in chunks of 200 psids: `page_id = ? AND psid IN (...) AND created_at >= ? AND created_at < ?`,
  the (page_id, psid, created_at) index.

**G3.** Tests for every H/N/E case; the existing banner/echo tests warm the store first; full suite vs base 2ed68f27.

## What shipped

Commits on the branch (after 2ed68f27):
- `983e4f05` docs: spec 317 and its result plan.
- `e35b7c71` fix: the problems banner is computed in the background and the older CBB echo check reads 7 days (PB-1, PB-2, PB-3).
- `868e3b0d` fix: the banner hides a stored part older than 15 min also between runs.
- the test and docs commit: ChatEchoTest warms before /chatbot/health, this result, the S-317 stories.

**Schedule, lock, TTL**
- `chatbot:problems-warm` (`app/Console/Commands/ChatbotProblemsWarm.php`), in `routes/console.php`: `everyMinute()`,
  `withoutOverlapping(15)`, `onOneServer()`, `runInBackground()`. Inside: `Cache::lock('chatbot:problems-warm', 900)`; a
  second run while one holds the lock logs `chatbot:problems-warm skipped: the previous run is still going` and stores
  nothing. On MySQL every SELECT of the run has the 60 s session limit of `chatbot:results-warm` (`ChatbotResultsWarm::guard()`,
  `unguard()` made public for this), so a bad plan fails in 60 s instead of holding the database for minutes.
- One log line per run: `chatbot:problems-warm stored in X s (echo_health 0.4 s, sending …, sends …, …)` (info) or
  `chatbot:problems-warm failed <parts> in X s (…)` (warning, with the error of each failed part, 200 chars).
- Stores: `chatbot:problems-panel:store:v1` (the banner's lines per part, each with its time) and `bot-health:echoes:v3`
  (`ChatEchoes::health()`'s result plus `at`), both `Cache::put` for 900 s (15 min, much longer than the 1 min interval).
- Every minute rather than "every few minutes": the banner's unanswered-customers line is red/urgent, and with the old
  60 s cache a busy site already computed it about once a minute; the lock and `withoutOverlapping` keep it to one run.

**What the page does now** (`resources/views/layouts/chatblast.blade.php`, `ProblemsPanel::panel()`)
- Reads the store only, then applies the acks (page settings reads, as before, so Acknowledge/Done/Undo show at once
  without a recompute; the ack controller's two `Cache::forget(ProblemsPanel::CACHE)` calls are gone).
- No store yet: a thin grey bar "Checking for problems…" (`data-alert="problems-checking"`), and one warning
  `Problems banner: nothing stored yet; chatbot:problems-warm has not run (is the scheduler running?)` at most every 15 min.
- The oldest part older than 3 min (`STALE_SECONDS = 180`): the collapsed line ends with "· as of HH:MM" (Manila).
- A part that fails keeps its previous lines while they are at most 15 min old (`STORE_SECONDS`), then they are dropped
  (an old problem is worse than none). If echo health fails, the echo lines count as failed too (no fresh-looking old numbers).
  If every part fails and nothing was stored, nothing is written (the page keeps "Checking…", not "no problems").

**The new query (PB-2)** — `ChatEchoes::newCustomers()`, per page that has new customers, per 200 psids:
```sql
select distinct psid from chatbot_events FORCE INDEX (chatbot_events_page_id_psid_created_at_index)
where page_id = ? and psid in (?, … up to 200)
  and created_at >= ?   -- window start − 30 s − 7 days   (ECHO_LOOKBACK_DAYS = 7, amendment 317-1)
  and created_at <  ?   -- window start − 30 s            (as before)
  and type = 'echo' and json_extract(detail, '$.sender') in ('chatbot_builder')
```
- Before: `page_id IN (all pages) AND psid IN (all new customers) AND created_at < window start` with no lower bound, one
  query over ~53M rows (2–3+ min on MySQL).
- `PSID_CHUNK = 200`: MySQL's default `eq_range_index_dive_limit` is 200, so up to 200 ranges are estimated by index dives
  (exact), not by statistics.
- The index is forced when it exists (`Schema::hasIndex`, the same pattern as `ResponseSpeed::lastBefore`): SQLite's planner
  chose `(type, created_at)` for the bounded query (all echoes of 7 days); with the hint it is
  `SEARCH chatbot_events USING INDEX chatbot_events_page_id_psid_created_at_index (page_id=? AND psid=? AND created_at>? AND created_at<?)`.
  If the index has another name on a server, the query runs without the hint (still bounded).

**Moved off the page request (PB-1, PB-3)** — all of these ran on a web request on a 60 s cache miss, now only in the run:
- `ChatEchoes::health()` build: the echoes of the last hour, the window's chats, the `botcake_chats` first-chat query
  (`MIN(received_at)` per customer over all history, on the (page_id, psid, received_at) index), the older CBB echo query,
  the `chatbot_replies` main-flow sends. Also no longer computed by /chatbot/health (it reads the store).
- `BotHealth::problems()` for the banner (grouped `chatbot_replies` of the last 60 min, per-page failures of 24 h).
- ProblemsPanel's own sources: ForbeastWatch events (page_settings), slow and quiet (`ResponseSpeed::pageSeconds` and
  `botcake_chats` for now and the 7-day "usual"), the AI queue (`chatbot_ai_requests`, flow versions), same page IDs
  (`FacebookName::overview`), `Chatblast::sendingPages`, the order and ad-spend grouped queries (`macro_output`,
  `ads_manager_reports`), the setup check, the Meta codes and CPU steal (cache reads).
- Left on the request: the acks (`ProblemAcks::state`, page settings, as before). /chatbot/health still computes
  `BotHealth::problems()` for its own table on its 60 s cache (bounded by `sent_at` ≥ now − 60 min, `sent_at` index); it
  is not the banner.

## Evidence per done-when item

1. **Tests.** New `tests/Feature/Chatblast/ProblemsBannerBackgroundTest.php`, 7 tests, all pass:
   - PB-1 H "empty store → fast, no heavy query": `test_S_317_1_1_…` renders /chatbot, /chatbot/inbox and
     /chatblast/page-settings with seeded failing sends, a setup X and a CBB double; each shows "Checking for problems…",
     no "with problems (", and `DB::listen` sees no query on `chatbot_events` or `chatbot_ai_requests`; `health()` is empty;
     exactly one missing-store warning over the three pages.
   - PB-1 H "two runs overlap → the second skips": `test_S_317_1_2_…` holds the lock, runs the command (exit 0, nothing
     stored, the "skipped" info line), releases, runs again (stored); the schedule event is `* * * * *`,
     withoutOverlapping with 15 min expiry, onOneServer, runInBackground.
   - PB-1 H "stored result → same content": `test_S_317_1_3_…` (send line, main-flow double, setup line, as today; no age;
     no banner query on the request; /chatbot/health shows the same stored echo numbers). The existing banner tests
     (S-169, S-184, S-202, S-204.6, S-208.5, S-221, S-226.2, S-231, S-235, S-271, S-273; S-245 fakes the panel and is unchanged) now run the warm before reading the page and
     assert the same texts as before, unchanged.
   - PB-1 N "run fails → last good result with its age, one warning": `test_S_317_1_4_…` (BotHealth throws on the second run:
     exit 1, one warning `chatbot:problems-warm failed sends …`, the send line still shown with "· as of 12:00"; 16 min after
     the last good run that part is gone; the whole run throwing writes nothing over the store and logs one warning).
   - PB-2 H "same result inside the window": `test_S_317_2_1_…` (CBB echo 6 days and exactly 7 days before: old, leftovers,
     as before). The S-202, S-235 and S-226 echo tests pass unchanged in what they assert.
   - PB-2 E "older than the bound → no longer old": `test_S_317_2_2_…` (one second beyond 7 days, and months ago: new,
     main-flow double).
   - PB-2 evidence: `test_S_317_2_3_…` (450 new customers → 3 queries, each `page_id = ?`, `created_at >= ?` with
     `2026-10-20 10:59:30` and `< 2026-10-27 10:59:30`, 205 bindings; `EXPLAIN QUERY PLAN` uses
     `chatbot_events_page_id_psid_created_at_index`).
   - Full suite: see below.
2. Schedule/lock/TTL, the query with its bound and index, and the list of what moved: under What shipped.
3. Pushed: see Merge danger.

**Full suite** (Herd PHP 8.4, `-d memory_limit=4G vendor/bin/phpunit`):
- Base 2ed68f27: 6757 tests, 3 failures, 15 skipped: `ExampleTest::test_the_application_returns_a_successful_response`,
  `ItemTableFitScriptTest::test_every_catalog_column_id_has_a_minimum_width_and_a_place_in_the_drop_order`,
  `SharedPagesBasePinTest::test_S_42_4_…` ("/owner/private"). Not touched by 317.
- Branch at e35b7c71: 6764 tests (+7 new), the same 3 failures, plus 3 errors in `ChatEchoTest` (S-183.3, S-183.3b, S-183.4:
  they read /chatbot/health's echoes without a run before). Fixed by warming before the page (test only); 12/12 pass.
- Final code 0724e027: 6764 tests, the same 3 failures as the base and nothing else (no new failure, no error), 15 skipped.

**Style.** `vendor/bin/pint --test` fails on these files and on the base version of `ProblemsPanel.php` alike (the repo
is not pint-formatted); the new code follows the files' own style.

## Story changes
- New S-317.1.1 to S-317.2.3 in `qa/stories.md`.
- S-169.9 and S-184.6 said "cached up to 60 s"; they now say the banner shows what the last background run stored
  (every minute). Their tests (`test_S_169_9_…`, `test_S_184_6_…`, renamed `…_a_new_problem_shows_after_the_next_background_run`)
  read the page without a run in between and see the stored result, then run and see the new problem.
- S-221.1.5 and S-271.3 ("the next build within the cache time reads the cache"): the second page read now makes no
  order/ad query at all (it only reads the store).
- Test helper `TestCase::warmProblems()` / `warmedPanel()` stands for the scheduler's run before a page.

## Rulings
- **Amendment 317-1 (verbatim):** "Amendment 317-1 (save it verbatim under Rulings; it changes PB-2): use a 7-day look-back
  before the window start for the "older CBB echo" check, not 30 days, as one named constant. Reason (owner): the shorter
  the better, "pwede namang malapit lang". Document the edge: a customer last answered by the CBB more than 7 days before the
  window counts as new again. Update the tests accordingly."
  Applied: `ChatEchoes::ECHO_LOOKBACK_DAYS = 7`, from the window's early edge (window start − 30 s, the same edge the old
  query used as its upper bound).
- **The edge (documented):** a customer whose last CBB echo is more than 7 days before the window, and whose first chat in
  Likha is in the window, counts as a new customer again. If the CBB and the Likha main flow both answer him, that is a
  main-flow double (orange) instead of a white leftover. A CBB sequence or loop silent for over 7 days is not a leftover.
- **Every minute**, not "every few minutes": see What shipped (same freshness as the old 60 s cache; one run at a time).
- **Index hint:** the spec said "first try the existing index"; it is the existing index, forced only when it exists,
  because the planner (SQLite here) otherwise picks `(type, created_at)` for the bounded query. No new index.
- **Per-part fallback:** the spec's N case is "the last good result stays"; it is kept per part (a failing AI check does
  not freeze the send lines), up to 15 min old, and the banner's age is that of the oldest part.

## Merge danger
- **No migration**, no new table, no new index.
- **New scheduled command** `chatbot:problems-warm` (every minute, one server, in the background). The server's scheduler
  (`php artisan schedule:run` every minute) must run it; without it the banner stays "Checking for problems…" and
  /chatbot/health's "who answered" shows no pages, and the log has the missing-store warning every 15 min.
- **What staff see change:** the banner may lag the data by up to about a minute plus one run (as before with the 60 s
  cache); right after the release it shows "Checking for problems…" until the first run (≤ 1 min); if runs fail for
  over 3 min the line ends with "· as of HH:MM"; after 15 min without a good run a failed part's lines disappear.
  /chatbot/health's echo section (who answered, doubles, unanswered) is the stored run too.
- **Revert:** `git revert e35b7c71` (and the docs commit if wanted). No data to undo; the new cache keys expire in 15 min.
  The old code would compute the banner on page requests again (the 504 risk).
- **Files the Incepxion cherry-pick touches:** `app/Console/Commands/ChatbotProblemsWarm.php` (new),
  `app/Console/Commands/ChatbotResultsWarm.php` (`unguard` public), `app/Http/Controllers/ChatbotProblemAckController.php`,
  `app/Services/Chatbot/ChatEchoes.php`, `app/Services/Chatbot/ProblemsPanel.php`,
  `resources/views/layouts/chatblast.blade.php`, `routes/console.php`, `tests/TestCase.php`,
  `tests/Feature/Chatblast/ProblemsBannerBackgroundTest.php` (new) and the warmed tests: AdOpenReaders, AiProblems, CbbEcho,
  DoubleReplyUrgent, FacebookName, GatewaySwitchSteadier, IncepxionEcho, PageProblems, ProblemsPanel, QuietSetup,
  SetupProblemsBanner, ShippingSetupRequired, UnknownMetaCode; docs: this spec, this result, `qa/stories.md`.
- **Read-only check after the release:**
  - `php artisan schedule:list | grep problems-warm` shows it every minute.
  - The log: `chatbot:problems-warm stored in X s (…)` once a minute, X well under 60; no `failed` warnings.
  - MySQL: `SELECT id, time, LEFT(info, 200) FROM information_schema.processlist WHERE command = 'Query' AND time > 10 AND info LIKE '%chatbot_events%';`
    returns no rows (before: the distinct echo query ran 2–3+ min, several at once).
  - /chatbot timings: the nginx/PHP request time for `GET /chatbot` and `/chatbot/flows/<id>` stays in the tens of ms
    (average, max, and counts over 10/30/60 s); the page shows the banner (or "Checking…" in the first minute).
