# 430 — Fewer Meta requests: no hourly run during a sync, no nightly page-name retries

## Why
The second company's Meta app hits Meta's request limit (code 4, subcode 1504022) a few times a day. On the day it cost data, the `:10` hourly job (`meta-ads:hourly`) ran while the 15:00 sync (`meta-ads:sync`, about 10 minutes) was still running; the hourly call got code 4, the client then paused every Meta call for 5 minutes, and the sync skipped 5 accounts (Partial). Separately, the nightly `chatbot:connections-check` (22:15) asks Meta for each page's name through every Meta Ads connection when the gateway check could not name it: about 520–555 calls a night, every one fails (code 100 or 10), and it repeats every night. In 15,910 name checks since Oct 31, none ever came from the Meta step.

## Stories
A. As the owner, the hourly ads job never runs on top of a sync, so the two never trip the limit together.
- 430-A1: a sync of the same company is running → the hourly run is skipped with a clear log line and an upload_logs row like today's "run skipped" (reason: sync running), and does not call Meta.
- 430-A2: a sync of the same company finished less than 15 minutes ago → skipped the same way (reason: sync just finished).
- 430-A3: no sync running and none in the last 15 minutes → the hourly runs as today.
- 430-A4: a sync of the OTHER company running → this company's hourly still runs (each company has its own Meta app).
- 430-A5: a crashed sync left a "running" record older than its overlap window (Sync::OVERLAP_MINUTES) → it does not block the hourly forever.
Use the existing records the sync already writes to decide "running" (its upload_logs row type `ads_manager_api` with start/finish/status, and/or the scheduler mutex); read Sync.php, the hourly command and routes/console.php (~373-378, ~494-497) and reuse what exists. Per company (Company::current()).

D. As the owner, Meta is asked a page's name only when that page ID has never been tried, so the nightly run stops making hundreds of failing calls.
- 430-D1 nightly: a page whose current page ID already has a name check saved (`facebook.name_checked` with the same ID, any source incl. unknown) → no Meta Ads connection calls; gateway probes run as today; the check is stamped as today so screens look the same.
- 430-D2 nightly: a page ID never checked (new page, or page ID changed) → one Meta try as today (all connections in order, stop at first answer).
- 430-D3 Save/Test (ChatbotController.php:1188): unchanged — still tries Meta once.
- 430-D4: a page with a saved name and a gateway that can read it keeps refreshing its name from the gateway (unchanged).
Code: app/Services/Chatbot/FacebookName.php::lookup (Meta step lines ~100-116), called from app/Console/Commands/ChatbotConnectionsCheck.php:83-104 with $since. Add a parameter or a small separate path so only the nightly run skips Meta; don't change overview() or what screens show.

## Done when
- Tests for every case above, failing on 25180970 where behaviour changes and passing after. Existing tests touching these paths pass (FacebookNameTest S-208.1/.2/.7 and any meta-ads hourly/sync tests); if a test asserted the old nightly Meta call for an already-checked ID, update it and say why in the result.
- Full suite adds no new failures.
- `git diff 25180970 --stat` lists only the files the change needs, tests, spec, result.

## Out of scope
The sync's day range (7 days), ad-detail requests, reading Meta's throttle headers, the reach-refusal rule, page-name sources, any setting or migration (none expected; if one seems needed, stop and report).

## Constraints
Conventional Commits, no Co-Authored-By / Generated-with lines, no names or decision ids. Comments say the reason plainly in the file's style. Write docs/specs/430-meta-request-cuts.result.md (changes with file:line, tests with fail-before/pass-after, suite totals, any story change) and commit it.
