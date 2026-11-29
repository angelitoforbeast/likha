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

## What shipped

## Evidence per done-when item

## Story changes

## Rulings

## Merge danger
