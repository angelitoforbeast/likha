# 367 result: one code line for Likha and Incepxion.pro

Branch `feat/367-one-code-line` from `72d0fb86` (live Likha = GitHub `main`). Not pushed, not deployed.

## Commits

| Step | Commit |
|---|---|
| Spec | `5daf1410` |
| Plan | `733b75bf` |
| S-367.A label job after booking is a setting | `849f88e1` |
| S-367.B bulk print queue defaults to `default` | `184f0649` |
| S-367.C upload-only data health (Incepxion's 253 rule) | `43a0ac2a` |
| Both supervisor files, env lines, ChatbotEvents spacing | `5fdf0f76` |
| qa stories | `9b27a968` |

## Files changed (vs 72d0fb86)

| File | Change |
|---|---|
| `config/jnt.php` | `queues.print` default `jnt-print` → `default`; new `labels.after_booking = (bool) env('JNT_LABEL_AFTER_BOOKING', false)` |
| `app/Jobs/CreateJntOrder.php` | the label job is queued only when `jnt.labels.after_booking` is on (Incepxion's line) |
| `app/Jobs/BuildJntWaybillBulkPrint.php` | the queue fallback is `default` |
| `app/Services/MetaAds/DataHealth.php` | `$apiOn = $all !== []`: no "Not readable by API" when the site has no Meta Ads API connection at all |
| `app/Services/Chatbot/ChatbotEvents.php` | spacing only (`=>'` → `=> '`) |
| `deploy/supervisor/incepxion-queue-jnt.conf` | new, from 7b1c4551, plus the env note; `likha-queue-jnt.conf` keeps its programs and gets the env note |
| `.env.example` | the two JNT lines with comments (no real `.env` touched) |
| `tests/Feature/Jnt/JntConfigFile.php` | test helper: reads `config/jnt.php` again with only the given JNT env lines |
| `tests/Feature/Jnt/JntLabelsAheadTest.php`, `JntQueuesTest.php` | S-367.A and B cases; each test sets the config value it needs |
| `tests/Feature/MetaAds/AdsDataHealthUploadOnlyTest.php` (new), `AdsDataHealthAfterUploadTest.php` | S-367.C, ported from 7b1c4551 |
| `qa/stories.md` | Slice 367 |

## Done when 1: what main still has that Incepxion does not

`git diff 7b1c4551 HEAD --stat -- app config routes database resources public`: 24 files, no route, no migration.

| File | Why it differs | Changes Incepxion behaviour? |
|---|---|---|
| `app/Jobs/BuildJntWaybillBulkPrint.php`, `app/Jobs/CreateJntOrder.php`, `config/jnt.php`, `app/Services/MetaAds/DataHealth.php` | comments only (site-neutral wording); the code lines are Incepxion's | no |
| `app/Services/Chatbot/ChatbotEvents.php` | 315 `encode_wait` event text | only for a flow with "Wait for the result" on |
| `app/Services/Chatbot/FlowGraph.php`, `FlowRun.php`, `FlowEngine.php`, `ChatbotRunner.php`, `ChatbotSequences.php`, `app/Services/OrderEncode/EncodeWait.php`, `FlowEncode.php`, `Runner.php`, `resources/views/chatbot/editor.blade.php` | 315 "Wait for the result" on Encode order (opt-in per step; `timeout` port only when on) | not until someone ticks it; see dangers for the sweep |
| `app/Services/Chatbot/ChatbotAiQueue.php` | 315 sweep through `EncodeWait::settleRows` | yes, slightly: see dangers |
| `app/Services/OrderEncode/OrderMissing.php`, `OrderVars.php`, `app/Http/Controllers/ChatbotFlowController.php` | 315 new `order_missing` variable (and its line in the variable help) | a new variable; `order_hold_reason` is computed the same way (same basis, refactored) |
| `public/js/chatbot-live-sound.js`, `public/sounds/new-message.wav`, `resources/views/chatbot/live.blade.php` | 275 live-chat sound | yes: see dangers |
| `resources/views/components/layout.blade.php`, `resources/views/macro_output/index.blade.php`, `page-fullname.blade.php` | 318 Checker 1 bars start where the content starts (`.lk-content-x`) | layout only: the fixed bars no longer sit under the sidebar |

With no JNT lines in Incepxion's env, the J&T behaviour is exactly Incepxion's today (`default`, `false`).

## Tests

- S-367.A–C: 9 new or changed cases (`qa/stories.md`, Slice 367), all pass.
- S-367.D: every test file that differs between 72d0fb86 and 7b1c4551 (main's versions; Incepxion's rewrites without 315 dropped), plus all of `tests/Feature/Jnt` and `AdsDataHealthTest`: 394 tests, run twice.
  - No JNT env (Incepxion): 393 pass, 5 skipped (J&T, as on main), 1 fail = known `SharedPagesBasePinTest` `/owner/private`.
  - `JNT_PRINT_QUEUE=jnt-print JNT_LABEL_AFTER_BOOKING=true` (Likha): same.
- Full suite on `9b27a968` (serial, no JNT env): 9113 tests, 291686 assertions, 27 skipped, 3 failures, all three
  the known ones: `ExampleTest`, `ItemTableFitScriptTest`, `SharedPagesBasePinTest` `/owner/private`. No new failure
  vs 72d0fb86.

## Env lines each server needs BEFORE the deploy

| Server | Lines | If missing |
|---|---|---|
| Likha (52.76.224.105) | `JNT_PRINT_QUEUE=jnt-print`, `JNT_LABEL_AFTER_BOOKING=true` | print runs go to `default` (the one shared worker, slower, a 30-min print blocks it); no label fetched after booking (prints fetch the labels themselves, slower) |
| Incepxion (47.130.227.170) | `JNT_PRINT_QUEUE=default`, `JNT_LABEL_AFTER_BOOKING=false` (explicit; same as the defaults) | nothing changes |

Then `php artisan config:cache` (the deploy already does it) and check with
`php artisan tinker --execute="echo json_encode([config('jnt.queues.print'), config('jnt.labels.after_booking')]);"`:
Likha `["jnt-print",true]`, Incepxion `["default",false]`.

## Supervisor

Nothing to install or change on either server. Both files are now in `deploy/supervisor`; each server keeps the one
it already runs: Likha `likha-queue-jnt.conf` (jnt-book, jnt-print, jnt-label), Incepxion `incepxion-queue-jnt.conf`
(jnt-book only). Never install the Likha file on Incepxion: its paths are `/var/www/likha`.

## Dangers when Incepxion moves from release/incx-366 to main

1. **315 sweep.** `ChatbotAiQueue::sweep` now reads every `encoding` ticket (up to 500 a run), not only the late ones,
   and settles a 315 ticket as soon as its encode (and Astra) is done. Old 137 tickets (no `order_encode` in the
   context) are still settled only at their deadline, with the same result and error text as today. Check before the
   deploy (bounded, read-only): `SELECT COUNT(*), MIN(id), MAX(id), MIN(deadline_at) FROM chatbot_ai_requests WHERE status = 'encoding' AND id > <recent bound>`.
   A large number means more work per sweep, not a change of result.
2. **275 live page.** `/chatbot/live` has sound on by default and, while sound is on, keeps polling every 5 s even
   when the tab is hidden (before: paused when hidden). Each open live tab on Incepxion is then a steady 12 requests a
   minute. Staff can turn sound off per browser.
3. **315 "Wait for the result".** Off on every existing Encode order step; a flow only waits once someone ticks it.
   The new `order_missing` variable is read with the other order_* variables when a flow names it.
4. **Pending encode tickets at the deploy.** A run already waiting on an `encoding` ticket from the old line resumes
   through main's code (`EncodeWait::answer`, legacy branch): same port `next`, as before. Deploy when the count in 1
   is low, then `php artisan queue:restart` / Horizon terminate so no worker keeps the old classes.
5. **318.** Checker 1 / Page + FB name bars move right of the sidebar; layout only.

## Deploy order (each step needs the owner's go)

1. Likha: add the two Likha lines to Likha's `.env` (owner or deployer), then deploy main with 367 as usual; confirm the
   config check above and that a bulk print lands on `jnt-print`.
2. Incepxion: add the two explicit lines; run the read-only `encoding` count; change Incepxion's deploy procedure from
   `release/incx-366` to `main`; deploy; config check; `queue:restart`; watch the AI sweep and the live page load for a day.
3. After that, `release/incx-366` is frozen; no more cherry-picks.
