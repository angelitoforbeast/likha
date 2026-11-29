# 325 — "Missed replies": answer the customers an outage left unanswered, from one screen

**Project:** Likha (Laravel), same code on Incepxion.
**Shape:** build · **Weight:** bounded · **Risk tier:** high (sends messages to many customers; Meta 24-hour rule)

## Why
Three times (Likha Nov 8, Incepxion Nov 13, Incepxion Nov 28–29) a bot outage left customers without a reply, and each time a one-off script on the live server was needed. On Nov 29 the script took hours, its unbounded queries slowed the site, and its first try re-ran chats that ChatbotRunner skips as "chat too old" (older than 30 min). The 24-hour window was running out the whole time. Staff need a screen that does it right, in minutes.

## What worked (Nov 29, 3,036 customers, Incepxion)
- Candidates: customers whose own message (botcake_chats) arrived in the chosen window on the chosen pages and whose reply then failed or never went out.
- The run: a FlowRun for the page's main flow, built like ChatbotRunner builds it, with startedBy null, under the lock 'chatbot-run:<page_id>:<psid>'. The engine's resumePoint then starts at Start when the customer has no '__wait', and re-asks the pending question when '__wait' equals '__wait_unsent' (the question never arrived). A customer whose wait question WAS delivered is skipped (the engine would treat the run as their answer).
- Skip: already ordered (chatbot_events type 'order' since the window start), bot paused, page not running, outside the 24 h window (from the customer's own message, with a 1 h margin), already done (a per-customer mark).
- Doubles are fine ("okay lang kahit madoble, basta di pa nakakaorder"): a customer who got some reply later is still included unless they ordered.
- Sequence-only customers (no own message in the window) are not candidates: a RESPONSE needs their message.
- 200 customers per minute, least window time left first; result Nov 29: 4,228 sent, 763 failed (551 and attachment failures), no #2022.

## Decisions already made (settled with the owner; do not reopen)
| Topic | Decision |
|---|---|
| Where | A "Missed replies" screen under /chatbot/speed, same access as that page. |
| Language | Every label on the screen is English (the owner asked for it). |
| Reply | "Main Flow" (start at Start, or re-ask the undelivered pending question) as the default; nothing else for now. |
| Doubles | Allowed; the only "already" skips are ordered and already-done-by-this-tool. |
| Both sites | Same code on Likha and Incepxion. |

## Stories
Add `## Slice 325 – Missed replies` to qa/stories.md in the slice 315 format, case IDs S-325.N.M. One failing test per case first, named after its case ID, at the seam it describes (service with a frozen clock, controller JSON, rendered page).

### S-325.1 Preview before sending (P1)
- S-325.1.1 happy: choose From, To and Pages → the screen shows "Unanswered", "Still within 24h", "Already ordered", "Question already delivered", "Bot paused", "Already done", and "First window closes at <Manila time>", with counts per page.
- S-325.1.2 edge: a 20-hour window on 25 pages with millions of reply rows answers within 15 s (every query bounded by id range or an index; max_execution_time set).
- S-325.1.3 negative: From after To, or a window over 48 h → refused with a message.

### S-325.2 Send (P1)
- S-325.2.1 happy: "Send to N customers" → runs start at 200 per minute, least window time first; each customer gets one Main Flow run as described.
- S-325.2.2 negative: a customer who ordered in the meantime, or whose window closed before their turn, is skipped at send time.
- S-325.2.3 edge: pressing Send twice, or two people at once → each customer is run once (the per-customer mark and a lock on the job).
- S-325.2.4 edge: the run uses a fresh received_at for the runner's age check and keeps the customer's original time for the window.
- S-325.2.5 negative: if more than 20% of the first 200 fail, or any #2022 / "restricted" appears, the job stops and says why.

### S-325.3 Progress (P2)
- S-325.3.1: the screen shows Sent / Failed / Skipped with reasons, refreshing until done; the job survives a page reload.
- S-325.3.2: a finished job stays listed with who started it, when, the window and the totals.

## Constraints
- Untrusted: the form inputs (dates, page ids) — validate. Trusted: settings, the repo.
- Never send to a customer outside the 24 h window. Never set FlowRun startedBy. Never delete a chatbot_waits row.
- Runs go through a queued job, not the web request; the web request only previews and enqueues.
- Lean schema: keep job state in the existing cache/settings precedent; any migration additive only, under Rulings.

## Allowed commands
composer install; vendor/bin/phpunit with Herd's PHP (targeted, then the full suite in the background); vendor/bin/pint --test on changed files if the repo uses pint; git add, git commit, git push -u origin feat/325-missed-replies-screen.

## Budget
Attempts: at most 2 tries at the same failing step, then stop and report. Size: medium job.

## Done when
1. A test for every case passes, each named after its case ID. The full suite adds no new failures against 3e244072 (run it there first and state the base count).
2. The result has a red line per slice, watched before the code.
3. qa/stories.md has the slice with "Last run" filled.
4. The branch is pushed. Merge danger covers: no migration (or the additive one); what staff see; the send load; how to revert; the files the Incepxion cherry-pick touches; a read-only check after release (a preview on a past window returns in under 15 s).

## Out of scope
The auto-switch (spec 324); sequence-only customers; chatblast.

## Report back
Fill in the result, commit it, push the branch, then report what shipped, the full suite base vs branch, every ruling (`Ruling: <decision> — <why> — <cost if wrong>`) and the merge danger.
