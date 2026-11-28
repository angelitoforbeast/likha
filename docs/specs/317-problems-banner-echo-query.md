# 317 — The problems banner never slows a page, and its echo query stays small

## Why
On 2026-11-28 evening the signed-in /chatbot page (and earlier /chatbot/flows/33) answered 504. The page's own work takes 11 ms; the chatblast layout renders the problems banner (ProblemsPanel->panel(), cached 60 s), which on a cache miss calls ChatEchoes::health(). Its query `select distinct page_id, psid from chatbot_events where type='echo' and page_id in (...) and psid in (...) and created_at < ... and detail->sender in (CBB)` reads a ~53M-row table with no lower date bound; MySQL took 2-3+ minutes per run, and each 60 s cache miss started another copy while the earlier ones still ran (three were found running together). The page waits for it, so it times out.

## Stories and cases
**PB-1 A page never waits for the banner (P1).** The banner's data (ProblemsPanel and ChatEchoes::health) is computed only in the background (a scheduled command every few minutes, or a queued job), at most one run at a time (Cache lock / withoutOverlapping / onOneServer as the repo does it), and stored (cache with a longer TTL than the interval, e.g. 15 min). The layout only reads the stored result: if there is none yet it shows the banner without those parts (or "checking…"), never computes it inline.
- H: render of /chatbot with an empty store → fast, no heavy query run on the web request (assert no chatbot_events query in the request).
- H: two scheduler runs overlap → the second skips (lock).
- H: stored result present → the banner shows it (same content as today).
- N: the background run fails → the last good result stays shown (and its age), one warning log.

**PB-2 The echo query is bounded (P1).** The "older CBB echo" check looks back a fixed window (e.g. 30 days before the window start; constant, explain the choice) instead of all history, so it is served by the (page_id, psid, created_at) index; split very large psid lists into chunks (e.g. 500) if that keeps the plan on that index. Keep the meaning of "a customer the CBB answered before the window is not new" within that horizon; note the edge (a customer last answered more than 30 days ago counts as new again) under Rulings.
- H: same result as today on a seeded case inside the window.
- E: an echo older than the bound no longer marks the customer as old (documented edge).
- Evidence: EXPLAIN on a seeded MySQL-like setup (or the SQL with the bound and the index it can use) in the result.

**PB-3 Same treatment for other heavy banner parts (P2).** If ProblemsPanel or BotHealth run other queries on the web request that scan large tables (chatbot_events, botcake_chats, chatbot_replies) without a tight bound, move them to the same background computation. List what you moved.

## Decisions already made (don't reopen)
| Decision | Reason |
|---|---|
| The banner is computed in the background, never on the page request | A convenience must not time out the work page |
| Bounded look-back for the echo check | All-history scans on 53M rows do not finish |
| No index migration on chatbot_events in this spec | A new index on a 53M-row live table is heavy; first try the existing (page_id, psid, created_at) index |

## Constraints
- Same stack and style as recent specs. No migration. Nothing site-specific.
- Do not change what the banner means, only when and how it is computed.

## Threat model and risk
- Tier: medium. Risks: a stale banner (show its age), a scheduler that never runs (show "checking…", log a warning), a wrong "new customer" count from the bound (documented).

## Allowed commands
composer install; vendor/bin/phpunit with Herd's PHP (targeted, then the full suite in the background); vendor/bin/pint --test on changed files if the repo uses pint; git add, git commit, git push -u origin fix/317-problems-banner-echo-query.

## Done when
1. A test for every H, N and E case passes; the full suite adds no new failures against 2ed68f27 (run it there first and state the base count); list any red.
2. The result states the schedule/lock/TTL, the new query with its bound and the index it uses, and everything moved off the page request.
3. The branch is pushed, with a Merge danger section: no migration; the new scheduled command (and that the scheduler must run it); what staff see change (banner may lag up to N minutes, "checking…" right after release); how to revert; files the Incepxion cherry-pick touches; a read-only check for after the release (no long chatbot_events queries in the processlist; /chatbot timings).

## Out of scope
Pruning chatbot_events; new indexes; the banner's content.

## Budget
Medium job, about 2 hours. At most 2 attempts at the same failing step, then stop and report.
