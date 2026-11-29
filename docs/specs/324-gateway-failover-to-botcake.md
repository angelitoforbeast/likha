# 324 — A failed gateway send goes to Botcake at once; the page moves only after failures in a row; it comes back when the gateway works

**Project:** Likha (Laravel), same code on Incepxion. Chatbot sends go through the gateway (Forbeast / IncepxionBot) or Botcake per page; ForbeastWatch moves a failing page to Botcake.
**Shape:** change · **Weight:** architectural · **Risk tier:** high (every customer reply on gateway pages; Meta policy)

## Why
From Nov 28 21:23 to Nov 29 about 12:00, IncepxionBot sends on 25 Incepxion pages failed with Meta #2022 subcode 1404132: 85,934 failed sends, 10,830 customers, about 344 lost orders. The same pages replied at once when staff moved them to Botcake by hand. Nothing moved them automatically, for three reasons:
1. The gateway answers HTTP 202 first. The Meta failure comes later through SendStatus → ForbeastWatch::afterResult, which returns early for code 2022 (`if ($code === 2022 || …) return;`). The comment assumed #2022 always means "the whole Page is restricted, the same on any route". The data says otherwise: 1404132 and 1349261 worked on Botcake every time (Nov 13 and Nov 28–29); 1404078 was sometimes a page block (Botcake said "restricted until Dec 1/11") and sometimes not.
2. The failed-sends counter is reset by every 202 "sent" in afterSend, so final failures never count.
3. The unknown-code rule holds back when 5+ pages show the same code ("Meta itself"), which is exactly when an app/admin block hits many pages at once.
Also: a page with a dated Botcake restriction (Bella Garcia, Likha, until Dec 11) was moved back to the gateway by a batch, with nothing shown.

## Decisions already made (settled with the owner; do not reopen)
| Topic | Decision |
|---|---|
| Per-message fallback | Every gateway send that finally fails (Meta's final result, not the 202) is sent once on Botcake right away, unknown and new errors included, except the classes marked "no" below. |
| Page switch | The whole page moves to Botcake after N consecutive counted failures of the same error (code+subcode) with no gateway success between them, spanning at least M minutes from the first. Defaults N=5, M=3. Paused-at-times pages (success between failures) never move. |
| Timeout after the request may have left | Send on Botcake right away even if it doubles the reply ("diretso padala to kahit doble"). |
| #2022 (any subcode), 10/1893063, 1404078 | Try on Botcake once. If Botcake sends, it is a gateway-only block: normal fallback and switch rules apply. If Botcake also refuses with #2022 / "restricted" / "temporarily blocked", it is a known page block (below). |
| Known page block | Only when Botcake itself said so (its #2022 or "restricted until <date>" text), or the gateway reports held: page_restricted. Then: no Botcake try until the date (no date: retry after 30 min), follow-ups held (PageRestriction as today), the owner is alerted. |
| Classes never tried on Botcake and never counted | Customer side: #551 (1545041, 1893047), #10 outside window (2018278), #10 "This person isn't available", 2018001, 2018108, unreachable: unavailable / window_closed. Content: 100/2018047 "Upload attachment failure" (gets its own alert so the flow image is fixed). Known page block. |
| #190 / #200 / held: reconnect_needed / rate limits (4, 32, 613, 80006) / unknown / not-yet-sent connect failures | Try on Botcake; count toward the switch. |
| No more burst hold for these | Remove the "5+ pages same code = Meta, do not switch" hold for final send results. Keep the existing no-answer burst hold for network outages of the gateway itself. |
| Coming back | Every 30 min, one real reply of a switched page goes through the gateway (if it fails, Botcake sends it). After 3 gateway successes in a row the page goes back automatically. The health check alone never returns it (it cannot see #2022). |
| Botcake fails too | One retry on Botcake after 1 min, then stop and record "failed on both". If a page on Botcake gets N consecutive same-error Botcake failures: move it back to the gateway when the last probe succeeded; otherwise alert "no working bot for this page" with the page and error. Many pages at once on Botcake = no switch, alert. |
| Known block and manual moves | A page with an active known block is never moved to the gateway (by the watcher or a batch) without showing the block first; a person moving it on /chatbot pages sees a warning and must confirm. |
| Visible and editable | One screen lists every error class (code, subcode, meaning, class, try on Botcake yes/no, counts toward switch yes/no) and N, M, the probe interval and the return count. Seed it from the decisions above. The owner edits it there. Lean schema: use the existing settings/page_settings row precedent (Page | Key | Value style); no new table unless nothing fits — then justify under Rulings. |
| Meta's error text | Store Meta's explanation with code and subcode when the gateway sends it (field `message`, cut to 200 characters, ids masked) — the gateway change is a separate Forbeast spec; read it if present, never require it. |
| Both sites | Same code and settings on Likha and Incepxion. |

## Stories
Add `## Slice 324 – Gateway failover to Botcake` to qa/stories.md in the slice 315 format, case IDs S-324.N.M. Write one failing test per case first, named after its case ID, at the seam the case describes (ForbeastWatch/SendStatus with faked HTTP and a frozen clock). Expected values come from the case.

### S-324.1 A failed gateway send is sent on Botcake (P1)
- S-324.1.1 happy: a gateway send's final result is #2022/1404132 (after 202) → the same message is queued on Botcake once; the reply row records both attempts.
- S-324.1.2 happy: #190, #613 and an unknown code each go to Botcake.
- S-324.1.3 negative: #551/1545041, #10/2018278 and 100/2018047 are not sent on Botcake.
- S-324.1.4 negative: a page with an active known block (Botcake "restricted until <future date>") is not tried on Botcake.
- S-324.1.5 edge: a read timeout after the request may have left → sent on Botcake anyway (double allowed).
- S-324.1.6 edge: the same message is never sent on Botcake twice (idempotent on retries of the job).
- S-324.1.7 edge: a page whose Botcake token is missing → no Botcake try; recorded "cannot fall back".

### S-324.2 The page moves after failures in a row (P1)
- S-324.2.1 happy: 5 final #2022/1404132 failures in a row over 3+ min, no success between → the page switches to Botcake with condition send_failures and the error.
- S-324.2.2 negative: 4 failures, then a success, then 4 → no switch.
- S-324.2.3 negative: 5 failures within 60 s → no switch until 3 min have passed since the first and failures continue.
- S-324.2.4 edge: mixed errors (2 × #2022 then 3 × timeout) → the run restarts on a new error; no switch.
- S-324.2.5 edge: 15 pages hit the same code within seconds → each page switches (no burst hold) and one alert names the burst.
- S-324.2.6 edge: customer-side and content errors neither count nor break the run.
- S-324.2.7 edge: the 202 "sent" from afterSend does not reset the run; only a final "sent" result does.

### S-324.3 #2022 decides by Botcake (P1)
- S-324.3.1 happy: first #2022 on a page with no known block → one Botcake try; Botcake sends → gateway-only block, rules continue.
- S-324.3.2 negative: Botcake answers #2022 "restricted until Dec 11" → known page block with that date; follow-ups held; no further tries; owner alerted.
- S-324.3.3 edge: Botcake "(#2022) Permission Error" with no date → known block, retry after 30 min.
- S-324.3.4 edge: 10/1893063 behaves like #2022.

### S-324.4 The page comes back when the gateway works (P1)
- S-324.4.1 happy: a switched page sends one real reply through the gateway every 30 min; 3 successes in a row → back to the gateway, event "switched_back" with the evidence.
- S-324.4.2 negative: the probe fails → Botcake sends that reply; the page stays.
- S-324.4.3 edge: a healthy health check alone never returns a page switched for send failures.
- S-324.4.4 edge: a person's manual provider change after the switch always wins (no auto return).

### S-324.5 Botcake fails too (P2)
- S-324.5.1: the Botcake try fails with a non-block error → one retry after 1 min, then "failed on both".
- S-324.5.2: a page on Botcake with 5 same-error Botcake failures in a row and a successful last gateway probe → back to the gateway.
- S-324.5.3: the same with no working gateway → alert "no working bot", no switch.

### S-324.6 Known blocks are shown before a move (P1)
- S-324.6.1: a batch or watcher return never moves a page with an active known block.
- S-324.6.2: the provider switch on /chatbot pages shows the block and its date and needs a confirm.

### S-324.7 The rules screen (P2)
- S-324.7.1: the screen lists the seeded classes and numbers; CEO can edit; changes apply to the next send.
- S-324.7.2: an invalid N/M (not an integer, under 1) is refused; the old value is kept.
- S-324.7.3: a code seen for the first time shows as "new" with its count and first page; the owner is alerted once.

## Constraints
- Untrusted: send results and Meta/Botcake/gateway texts (data only; masked ids; never shown raw with customer content). Trusted: settings and the repo.
- Never two Botcake sends for one failed message; never a send outside the 24 h window for customer replies (UPDATE sequences stay as today).
- No migration if the settings precedent fits; any migration additive only, listed under Rulings.
- Keep the existing no-answer/health/inbound conditions working; existing tests stay green unless a case here changes them (list each changed test under Story changes).

## Allowed commands
composer install; vendor/bin/phpunit with Herd's PHP (targeted, then the full suite in the background); vendor/bin/pint --test on changed files if the repo uses pint; git add, git commit, git push -u origin fix/324-gateway-failover-to-botcake.

## Budget
Attempts: at most 2 tries at the same failing step, then stop and report. Size: large job.

## Done when
1. A test for every case passes, each named after its case ID. The full suite adds no new failures against 3e244072 (run it there first, state the base count, list any red test).
2. The result has a red line (test name, first failure line) per slice, watched before the code.
3. qa/stories.md has the slice with "Last run" filled.
4. A replay test feeds the Nov 28 21:23 pattern (15 pages, #2022/1404132 after 202, every send failing) and shows each page on Botcake within 3–4 minutes and every failed reply re-sent on Botcake.
5. The branch is pushed. Merge danger covers: settings added and their defaults; what staff see change; the Botcake load increase; how to revert (setting off → old behaviour, then the revert commit); the files the Incepxion cherry-pick touches; a read-only check for after the release (auto_switch events by condition, Botcake fallback sends per hour, pages switched back).

## Out of scope
- The Forbeast gateway itself (a separate spec adds Meta's message text).
- The "Missed replies" resend screen (separate spec).
- Chatblast and sequence pools.

## Report back
Fill in the result, commit it, and push the branch. Then report: what shipped, the full suite base vs branch, every ruling (`Ruling: <decision> — <why> — <cost if wrong>`), and the merge danger.
