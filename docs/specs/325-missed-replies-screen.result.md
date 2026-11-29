# 325 — Missed replies: result

## Plan

1. Base: the full suite on 3e244072 in this worktree, started before any test or code of 325 existed; counts and red tests recorded.
2. Red tests first, one per case, named after the case ID (`test_S_325_N_M_...`), in `tests/Feature/Chatblast/MissedRepliesTest.php`:
   - S-325.1.x at the service (`MissedReplies::preview`, frozen clock), the controller JSON (`GET /chatbot/speed/missed/preview`) and the rendered page (`GET /chatbot/speed/missed?from=…&to=…&pages[]=…`).
   - S-325.1.2 at the queries: every SELECT of a preview on the big tables is run through SQLite's `EXPLAIN QUERY PLAN` and must read through an index (no full `SCAN`), the preview is wrapped in a statement budget (MySQL `max_execution_time`), and a 20-hour, 25-page preview over a seeded table answers well under 15 s.
   - S-325.2.x at the job (`MissedReplies::tick`, frozen clock, fake Botcake HTTP), and at `POST /chatbot/speed/missed/send` (Queue::fake for the dispatch).
   - S-325.3.x at `GET /chatbot/speed/missed/progress` (JSON) and the rendered page.
   - Commit the red tests with the red lines.
3. Build:
   - `app/Services/Chatbot/MissedReplies.php`: validate the window, find the candidates (bounded reads), the preview counts per page, start a job (job state in the cache, the RunChatblastSetupCheck precedent), one tick (up to 200 customers, least window time left first), one customer's run (a Main Flow FlowRun built like ChatbotRunner builds it, startedBy null, under `chatbot-run:<page_id>:<psid>`), the outcome tally and the stop rules.
   - `app/Jobs/RunMissedReplies.php`: one tick on the chatbot queue; the next tick is dispatched 60 s after this one started.
   - `app/Http/Controllers/ChatbotMissedRepliesController.php`: page, preview JSON, send, progress; same access as /chatbot/speed (NavAccess `/chatblast`).
   - `resources/views/chatbot/speed-missed.blade.php`, a "Missed replies" link on /chatbot/speed, routes, the Inbox line for the per-customer mark event.
4. Stories in `qa/stories.md`, targeted runs, full suite on the branch, result, push.

### Base and red lines (watched before any code of 325)

- Base, full suite on 3e244072 in this worktree (Herd PHP 8.4, `-d memory_limit=4G vendor/bin/phpunit --log-junit`): 7038 tests, 112107 assertions, 3 failures, 0 errors, 15 skipped, 23:56. The 3 red at base: `ExampleTest::test_the_application_returns_a_successful_response`, `ItemTableFitScriptTest::test_every_catalog_column_id_has_a_minimum_width_and_a_place_in_the_drop_order`, `SharedPagesBasePinTest::test_S_42_4_the_shared_owner_pages_render_byte_for_byte_as_at_the_base` with data set "/owner/private".
- Red, `tests/Feature/Chatblast/MissedRepliesTest.php` alone with no code: 15 tests, 13 errors, 2 failures.
  - S-325.1: `test_S_325_1_1_…` and `test_S_325_1_2_…` → `Class "App\Services\Chatbot\MissedReplies" not found`; `test_S_325_1_3_…` → `Expected response status code [422] but received 404.`
  - S-325.2: `test_S_325_2_1_send_runs_200_…` → `Expected response status code [202] but received 404.`; `test_S_325_2_1_the_undelivered_question_…`, `2_2`, `2_3`, `2_4`, both `2_5` → `MissedReplies` not found.
  - S-325.3: `3_1` (three tests), `3_2`, `3_3` → `MissedReplies` not found.
  - (A first red run failed in setUp on `chatbot.active is written by the system`: a fixture mistake, fixed to the repo's `set(..., true)` system write before the red above.)

## What shipped

- **Screen** `/chatbot/speed/missed` (link "Missed replies" in the day row of /chatbot/speed; same access: NavAccess `/chatblast`, 403 otherwise). Every label English. From / To (Manila, datetime) and page checkboxes with "All pages" → Preview: a table per page and a Total row with Unanswered, Already ordered, Already done, Page not running, Bot paused, Question already delivered, Window closed, Still within 24h, First window closes; the line "First window closes at <Y-m-d H:i> (Manila)"; the button "Send to N customers" (N = Still within 24h, confirm, disabled while a send runs). While a send runs: Customers / Sent / Failed / Skipped / Sending / Not reached yet with the reasons, refreshed every 5 s, and a Stop button. Finished sends listed under "Past sends" (started, by, window, pages, totals, status and stop reason).
- **Endpoints** (in the `chatbot.` group, `web, auth, allowed_ip`): `GET /chatbot/speed/missed` (page, throttle 30/min), `GET …/missed/preview` (JSON counts, 422 with the message, 503 when too slow), `POST …/missed/send` (202 + job, 422 bad window, 409 refused), `POST …/missed/stop`, `GET …/missed/progress` (JSON + the progress block's HTML).
- **`App\Services\Chatbot\MissedReplies`**:
  - `window()`: validates From/To (strict `Y-m-d H:i`, From before To, at most 48 h) and the pages (Botcake page IDs of the page list only).
  - `preview()`: candidates = the customer's last own message in the window on the chosen pages (not ignored attachments, Botcake standby copies or ad opens; twin rows are one message) that has no delivered reply of its own (`chatbot_replies.chat_id`). The window base is the customer's newest own message (also after the window). Each candidate goes in one bucket, first match wins: ordered (chatbot_events `order` since From), done (this tool's mark since From), page not running (`ChatbotPage::runs`), bot paused, question delivered (`__wait` set and `__wait_unsent` differs), window closed (newest own message older than 23 h), else still within 24h. Reads: botcake_chats by page + received_at an hour at a time, chatbot_replies by chat_id in chunks of 500, chatbot_events by type + created_at, chatbot_customer_values by page + psid + key. 12 s total deadline in PHP, and the controller wraps it in `ResponseSpeed::withBudget(12)` (MySQL `max_execution_time` per statement); a timeout answers "The preview is taking too long. Try a shorter window or fewer pages."
  - `start()`: refused while replies are switched off, while another send runs, or while another start holds the lock; stores the job (cache), its customer list (least window time left first) and dispatches `RunMissedReplies`.
  - `tick()`: one tick at a time (cache lock); first the send-pool results of earlier runs, then up to 200 runs or 50 s, then the next tick 60 s after this one began. Per customer, under `chatbot-run:<page_id>:<psid>`: checked again (ordered, done, window from the original message time, paused, a run waiting for AI/send, delivered question, page/flow), then the mark (chatbot_events `missed_reply`), `__last_chat` moved up to the chat, then a FlowRun of the page's (or ad group's) Main Flow built like ChatbotRunner builds it, `startedBy` null, chat id = the customer's newest own message (so the sends are RESPONSE), engine `resumePoint` starts at Start or re-asks the undelivered question.
  - Stop rules: more than 40 send failures among the first 200 sends, or any error matching `#2022` / `restrict` → stopped with the reason, no next tick. Also: replies switched off mid-run → stopped; a tick that throws → stopped (job `failed()`); no tick for 10 minutes → reads as stopped (a lost tick never blocks the screen); Stop button.
- **`App\Jobs\RunMissedReplies`**: one tick on the chatbot connection, queue `chatbot` (Horizon), timeout 280, tries 1.
- **Inbox line** (`ChatbotEvents::text`): "Missed replies: the Main Flow ran again for this customer (started by <name>)".
- No migration, no new table or column, no change to the runner, the engine, ForbeastWatch or the send pool.

## Evidence per done-when item

**1. A test for every case, named after its case ID; the full suite adds no new failures against 3e244072.** `tests/Feature/Chatblast/MissedRepliesTest.php`, 15 tests, 1434 assertions, all pass (5.3 s):

| Case | Test(s) | Seam |
|------|---------|------|
| S-325.1.1 | `test_S_325_1_1_the_preview_counts_every_bucket_per_page_and_the_first_window_that_closes` | service (frozen clock) + preview JSON + rendered page |
| S-325.1.2 | `test_S_325_1_2_a_20_hour_window_on_25_pages_reads_only_through_indexes_within_the_budget` | every SELECT on the four big tables through `EXPLAIN QUERY PLAN`: each is `SEARCH … USING (COVERING) INDEX`, none `SCAN`; 25 pages, 2,000 chats, 100,000 reply rows, 3,000 events; time < 15 s; the budget wrap; a 3024 timeout → 503 / page message |
| S-325.1.3 | `test_S_325_1_3_a_wrong_window_or_page_is_refused_with_a_message` | preview JSON 422, page, send 422 for 8 bad inputs; exactly 48 h allowed; 403 for a role without /chatblast on all parts |
| S-325.2.1 | `test_S_325_2_1_send_runs_200_a_minute_least_time_first_one_main_flow_run_each`, `test_S_325_2_1_the_undelivered_question_is_asked_again_and_the_others_start_at_start` | POST → 202 and one dispatch, no send in the request; tick 1 = 200 sends, psids 8000–8199 in order, next tick delayed to 12:01:00; tick 2 = the last 5, done; one `run` event "new" per customer, `__wait` set, `__last_chat` = the chat, reply `chat_id` = the chat and no sequence; 205 marks; Inbox text. Outage set: 7002, 7001, 7006, 7010 in that order, 7006 "question not delivered; asking again" |
| S-325.2.2 | `test_S_325_2_2_a_customer_who_ordered_meanwhile_or_whose_window_closed_before_their_turn_is_skipped` | order after start + clock at 20:30 → only 7006, 7010 sent; reasons Already ordered 1, Window closed 1; no mark for the skipped |
| S-325.2.3 | `test_S_325_2_3_send_twice_or_two_people_at_once_runs_each_customer_once` | second POST 409 "A send is already running (started by CEO User at 2026-11-29 12:00)…", one dispatch, one job; start lock held → 409; tick lock held → nothing; run lock held → skipped "The bot was answering this customer"; a duplicate tick of a finished job → nothing; the same window again → only 7010; a stale copy of the first list → 3 "Already done", each customer sent once |
| S-325.2.4 | `test_S_325_2_4_the_run_skips_the_runners_age_check_and_keeps_the_original_time_for_the_window` | `ChatbotRunner::handle` on a 5 h old chat → skipped "chat too old", no send; the tool sends to a 5 h old chat with "You wrote at 2026-11-29 07:00" (original time), no skipped event, chat row unchanged; a customer 23 h 10 min after their message → Window closed at their turn |
| S-325.2.5 | `test_S_325_2_5_more_than_20_percent_failing_in_the_first_200_stops_the_job_and_says_why`, `test_S_325_2_5_a_2022_or_restricted_answer_stops_the_job_at_once` | every 4th send fails → stopped after 161 sends, "Stopped: 41 of the first 161 sends failed (more than 20% of the first 200).", no next tick, a later tick sends nothing, shown in progress; #2022 and "restricted" each stop right after that send (4 sent, 1 failed) |
| S-325.3.1 | `test_S_325_3_1_the_screen_shows_sent_failed_skipped_with_reasons_and_refreshes_until_done`, `test_S_325_3_1_sends_in_the_send_pool_are_counted_when_their_result_arrives`, `test_S_325_3_1_a_job_whose_ticks_stopped_reads_as_stopped_and_does_not_block_the_next_send` | page "Sending now", 5 s refresh script, progress JSON running → done with sent 3 / failed 1 and the reason; reload shows "Last send"; send pool: 4 sending → 2 sent, 1 failed, 1 sending after the pool's rows; no tick for 11 min → stopped, new send can start |
| S-325.3.2 | `test_S_325_3_2_a_finished_job_stays_listed_with_who_when_the_window_and_the_totals` | next day the page lists the row 2026-11-29 12:00, CEO User, window, pages, 4/4/0/0, Done; Speed links to the screen |
| S-325.3.3 (added) | `test_S_325_3_3_stop_ends_the_running_send_and_nothing_more_is_sent` | Stop → "Stopped by CEO User.", next tick sends nothing, second Stop 409, 403 for other roles |

Neighbor run (Speed, ResponseSpeed, Not sent, QueuedJobCompat, Inbox, events, runner, AdOpenWait, nav): 206 tests pass.

Full suite (`php -d memory_limit=4G vendor/bin/phpunit --log-junit <file>`, Herd PHP 8.4, the same worktree and vendor):

| Run | Tests | Assertions | Failures | Errors | Skipped | Time |
|-----|-------|------------|----------|--------|---------|------|
| Base 3e244072 (this worktree, started before any test or code of 325 existed) | 7038 | 112107 | 3 | 0 | 15 | 23:56 |
| Branch dae50514 | 7053 | 113541 | 3 | 0 | 15 | 22:32 |

The 3 failures are the same on both, and red at base: `ExampleTest::test_the_application_returns_a_successful_response`, `ItemTableFitScriptTest::test_every_catalog_column_id_has_a_minimum_width_and_a_place_in_the_drop_order`, `SharedPagesBasePinTest::test_S_42_4_the_shared_owner_pages_render_byte_for_byte_as_at_the_base` with data set "/owner/private". No new failure; the +15 tests are the 325 tests.

Pint is not enforced in this repo (no pint.json; existing files such as ChatbotRunner.php fail `pint --test` on the same rules); `pint --test` on the five new PHP files reports the repo's own style (one-line ifs, concat spacing), left as is.

**2. A red line per slice, watched before the code:** above, under "Base and red lines" (commit c3651a66, before the code commit dae50514).

**3. `qa/stories.md` has the slice with "Last run" filled:** `## Slice 325 – Missed replies`, S-325.1.1 to S-325.3.3.

**4. Branch pushed; Merge danger below.**

## Story changes

- S-325.1.1: also shows "Page not running" and "Window closed" (the two other skips of the spec, so every unanswered customer is in exactly one column and the columns add up to Unanswered).
- S-325.3.3 added (edge): a Stop button for the running send. Not in the spec; added because the send is high-risk and the only other way to stop it would be on the server.
- S-325.3.1: also covers a job whose ticks stopped (no tick for 10 minutes reads as stopped).

## Rulings

- Ruling: a candidate is judged by their last own message in the window and the reply tied to that message (`chatbot_replies.chat_id`, status sent/partial); a reply to a later message does not answer it — this is the spec's "a customer who got some reply later is still included", and an earlier failed message followed by an answered last message is the customer in a normal conversation, so it is not sent again — cost if wrong: a customer whose earlier question failed but whose last message was answered gets no second run.
- Ruling: the 24 h window runs from the customer's newest own message (even after the window), and the tool sends only while that message is less than 23 h old (the 1 h margin), checked in the preview and again at each customer's turn — Messenger's window runs from the newest user message — cost if wrong: none for Meta; a customer who wrote again later is counted as within.
- Ruling: each unanswered customer is counted once, under the first skip that applies in the order Already ordered, Already done, Page not running, Bot paused, Question already delivered, Window closed, else Still within 24h, and only "Still within 24h" is sent — the columns then add up to Unanswered and the button's N is one number — cost if wrong: a reader may expect overlapping counts (e.g. "paused and also closed").
- Ruling: "a fresh received_at for the runner's age check" is met by not going through `ChatbotRunner::handle` at all: the FlowRun is built directly (as `ChatbotRunner::handle` and `::skip` build it), so the 30-minute "chat too old" check never applies, and no chat row is copied or changed (unlike ForbeastWatch's re-run copy), so the window, the Speed numbers and `{{last_interaction}}` keep the customer's original time — cost if wrong: if a replicated chat row was wanted, the only difference is that the Inbox shows no extra copy of the customer's message.
- Ruling: the per-customer mark is a `chatbot_events` row of type `missed_reply`, written under the customer's run lock before the run (at most once, like the runner's `__last_chat`); "Already done" = such a row since the window's From — no new table or column, it shows in the Inbox, and the 30-day prune is far longer than any 48 h window — cost if wrong: a run that throws after the mark is not retried by the tool (it is counted Failed with the reason).
- Ruling: job state lives in the cache (the RunChatblastSetupCheck precedent): the job, its customer list, the sends still in the pool, the current job id and the last 20 job ids, 30 days — no migration — cost if wrong: a cache flush loses the progress and the past-sends list; the sends and the marks stay in the database, so the same window run again skips everyone already done.
- Ruling: the job runs on the chatbot connection, queue `chatbot` (Horizon), one tick a minute; inside a tick the runs are one after another (each under its customer lock), at most 200 runs or 50 s; skips do not count toward the 200 — cost if wrong: when sends are slow (a gateway at its 10 s timeout) fewer than 200 run a minute.
- Ruling: the 20% rule counts send failures only (not skips, not a run that sent nothing) among the first 200 sends, and stops as soon as failures pass 40 (it can no longer end under 20%) instead of waiting for all 200 — cost if wrong: none found; it stops earlier than "after 200".
- Ruling: "Question already delivered" = `__wait` set and `__wait_unsent` different, whatever flow the wait belongs to — the engine would read the run as the answer to that question; a wait of another flow would restart at Start, but it is skipped too to stay on the safe side — cost if wrong: a few customers parked in an old flow's wait are skipped.
- Ruling: a customer whose run is waiting on the AI or the send pool (`ChatbotAiQueue::pending`) or whose run lock is held is skipped with that reason, like the runner's "locked" — cost if wrong: such a customer is not re-sent by this job (a new job later can).
- Ruling: replies switched off (`services.chatbot.replies_enabled`) refuses the start and stops a running job — otherwise the marks would be written while nothing is sent — cost if wrong: none.
- Ruling: sends in the Botcake send pool are counted when their result reaches `chatbot_replies` (chat_id, id above the job's start floor); after the last run the job waits up to 15 more ticks for them, then finishes with any left under "Sending". Gateway sends count as sent when the gateway accepts them; a later Meta send_status failure is not read back — cost if wrong: the Failed count can be lower than Meta's.
- Ruling: window errors answer 422, refusals of the start (running, start lock, no customer left, replies off) 409, too slow 503 — cost if wrong: none (the screen shows the message either way).
- Ruling: S-325.1.2 "millions of reply rows" is shown by the query plans (every read of the four big tables is an index SEARCH, so its cost does not grow with the table) on 100,000 rows in SQLite plus the time, not by seeding millions — cost if wrong: a MySQL plan that differs from SQLite's; the read-only check after release covers it.

## Merge danger

- **Migration:** none. No new table, column or index; job state is in the cache.
- **What staff see:** a "Missed replies" button on /chatbot/speed and the new screen for the roles that can open /chatbot/speed; a line "Missed replies: the Main Flow ran again for this customer (started by …)" in the Inbox of each customer the tool runs. Nothing else changes until someone presses Send.
- **The send load:** at most 200 Main Flow runs a minute, one tick at a time, on the `chatbot` Horizon queue beside the normal runs (one worker busy up to 50 s a minute). Botcake pages hand their sends to botcake:send-pool (its rate per page still applies); gateway pages send directly. The preview is a handful of indexed reads with a 12 s budget; it never writes.
- **How to revert:** press Stop on the screen (the next tick sends nothing). To remove the feature, `git revert` the code commit dae50514 (and the docs commits if wanted); nothing to roll back in the database (the `missed_reply` event rows can stay; they are pruned after 30 days).
- **Files the Incepxion cherry-pick touches:** new `app/Services/Chatbot/MissedReplies.php`, `MissedRepliesRefused.php`, `MissedRepliesTooSlow.php`, `app/Jobs/RunMissedReplies.php`, `app/Http/Controllers/ChatbotMissedRepliesController.php`, `resources/views/chatbot/speed-missed.blade.php`, `resources/views/chatbot/partials/speed-missed-progress.blade.php`, `tests/Feature/Chatblast/MissedRepliesTest.php`; changed `routes/web.php` (5 routes after `/speed/not-sent`), `app/Services/Chatbot/ChatbotEvents.php` (one match arm), `resources/views/chatbot/speed.blade.php` (one link). Nothing site-specific; ForbeastWatch.php untouched (spec 324 edits it in parallel, no overlap). Docs: `docs/specs/325-*`, `qa/stories.md`.
- **Read-only check after release:** as a role with /chatblast access, open `/chatbot/speed/missed/preview?from=2026-11-28T08:00&to=2026-11-29T04:00&pages[]=<each page id>` (a past 20-hour window on every page) and time it: it must answer in under 15 s with counts (most will be "Window closed"); then open the screen with the same window and press nothing. The log line "Missed replies too slow" means the budget was hit.
