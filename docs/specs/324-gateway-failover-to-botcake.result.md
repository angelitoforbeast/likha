# 324 result — Gateway failover to Botcake

## Plan

One new service, `GatewayFailover`, owns the per-message fallback, the same-error run, the probe, and the rules. ForbeastWatch keeps its
conditions and calls the service only while failover is on. With failover off (setting), every path is the code at 3e244072.

1. **Settings and rules (lean schema).** Site rows in page_settings on the reserved page `_all` (the ChatbotAiSettings precedent):
   `chatbot.failover.enabled|switch_after|switch_minutes|probe_minutes|return_after` and one row per error class
   `chatbot.failover.rule.<code>.<sub|any>` (JSON: meaning, class, botcake, counts). The seeded classes are a constant in the code, and a
   row overrides its class. First-seen codes: `chatbot.failover.new.<code>.<sub>` (first page, time, Meta's text); the running count is kept
   in the cache. Defaults in `services.gateway.failover` (env `GATEWAY_FAILOVER`, default on). No migration.
2. **Per-message fallback.** A gateway send that finally fails goes to `GatewayFailover::afterFailure(reply, failure)`. The flow send
   (BotcakeOutbox, failure in the HTTP answer) sends on Botcake in the same run, and the flow sees the Botcake result. The final Meta result
   (SendStatus after the 202) queues the job `SendOnBotcake` on the chatbot queue, so the gateway-event worker never waits on Botcake. Each
   Botcake attempt is its own chatbot_replies row (`via botcake`, `client_ref likha-fb-<gateway reply id>-<attempt>`). It is idempotent
   through a cache claim plus a check that the row exists, under the page lock. Skipped: sequence rows (UPDATE sequences stay as today), Inbox
   (manual) rows, a customer whose last message is older than 24 h, classes with "try on Botcake: no", a page with an active known block, and a
   page with no Botcake token (an alert saying "cannot fall back").
3. **Same-error run and switch.** A counted failure updates a per page and gateway run in the cache (error key, count, first time). A different
   key restarts it. Only a final "sent" from send_status resets it; the 202 does not. N failures spanning M minutes → `ForbeastWatch::switch`
   with condition `send_failures`, straight to Botcake. Classes that need a Botcake verdict (#2022, 10/1893063) are counted after that verdict.
   No-answer failures (timeout, connect, 5xx) update the run key but still switch only through the existing no-answer path, which keeps its
   burst hold. One alert per error key when burst_pages or more pages switch on it within 10 min. When failover is on, the 2022 early return,
   the immediate `connection_error` switch on Meta codes, the HTTP `failed_sends` count, and the unknown-code trip and settle (the "5+ pages = Meta"
   hold) are replaced by this run.
4. **#2022 decided by Botcake.** When Botcake also refuses with #2022, "restricted" or "temporarily blocked", or the gateway answers
   held: page_restricted, the page gets a known block through PageRestriction (with the date, or 30 min): follow-ups are held, Botcake is not
   tried again, and the owner is alerted. When failover is on, the gateway's own #2022 no longer marks the page (it is not proof). It still does
   when no Botcake try is possible.
5. **Return by probe.** For a page switched for `send_failures` with no person's change since, BotcakeOutbox sends one RESPONSE through the
   gateway every probe_minutes (`client_ref likha-p-…`). A failed probe falls back to Botcake. return_after confirmed "sent" probes in a row
   move the page back (`switched_back`, condition `probe`, with the probe reply ids). `send_failures` is not a health-return condition.
6. **Botcake fails too.** A non-block Botcake failure is retried once after 60 s (delayed job), then an alert says "failed on both". On a page
   switched for send_failures, N same-error Botcake failures in a row move it back when the last probe was sent, or alert "no working bot".
   burst_pages pages at once → no move, one alert.
7. **Known block before a move.** The health return, the probe return and the Botcake-failure return skip a page with an active block. On
   /chatbot/pages, moving a blocked page to the gateway answers 409 with the block and its date, and the JS asks before resending with
   `confirm_block`.
8. **Rules screen** `/chatbot/failover` (view: chatbot access; save: CEO), linked from /chatbot/health. Every class with its flags, N, M, probe
   interval, return count, the on/off, and the new codes with count and first page. Saves all or nothing.
9. **Alerts** are rows of `chatbot.auto_switch_alert` (own key, so the switch rows that the return logic and /chatbot/pages read are untouched).
   They appear in /api/chatbot/provider-events and as an orange line on the problems banner.
10. **Meta's text**: HandleGatewayEvent keeps `send.message` when the gateway sends it; it is cut to 200 characters with long digit runs masked,
    and stored on new-code rows and switch events. Nothing requires it.
11. **Tests**: `tests/Feature/Chatblast/GatewayFailoverTest.php`, one test per case (test_S_324_N_M_…), faked HTTP, frozen clock, plus the
    replay test. phpunit.xml sets `GATEWAY_FAILOVER=false`, so the existing tests keep covering the off path, and every new test turns it on.

## What shipped

Commits on `fix/324-gateway-failover-to-botcake` (from 3e244072): ac83dc08 spec + skeleton, fbf9c021 plan, 04281a8d red tests,
571c803f the feature, bc79ec56 review fixes (the probe on pool pages, pool Botcake failures, a failed probe resets, the no-answer reset, a cached
lookup), then this result.

- `app/Services/Chatbot/GatewayFailover.php` (new) holds the rules (SEED + `_all` rows), the classifier, the per-message Botcake fallback
  (`afterFailure`, `attempt`), the same-error run (`count`) with the send_failures switch and the burst alert, the probe (`probeGateway`,
  `probed`, `delivered`), the Botcake-failure return (`botcakeResult`), the new codes and the alerts.
- `app/Jobs/SendOnBotcake.php` (new) is one Botcake attempt on the chatbot queue (attempt 2 delayed by botcake_retry_seconds).
- `SendStatus::receive`, when on: the gateway's #2022 no longer marks the page, a failed result goes to `afterFailure`, a sent one goes to `delivered`,
  and Meta's error text is passed to `afterResult`. `HandleGatewayEvent` keeps `send.message`.
- `ForbeastWatch`, when on: `afterSend` and `afterResult` count in the failover's run instead of the old Meta-code rules (no-answer rules kept),
  `tally` has no unknown-code trip for replies, `switch` sends send_failures straight to Botcake, `mayGoBack` skips a known block, and a new
  `moveBack()` is the failover's return. New REASONS: send_failures, probe, botcake_failures.
- `BotcakeOutbox::send`: the probe pick (or the one FlowEngine claimed), the in-run fallback on a gateway failure (the flow sees the Botcake result,
  `retried` stops FlowEngine's own retry), and `botcakeResult` on Botcake sends. `record()` now wraps a new `recordRow()`, and the gateway's
  own failure no longer marks a restriction when on.
- `FlowEngine::send`: a due probe skips the Botcake pool (`FlowRun::$probe`). `BotcakeSendQueue::finishChatbot` feeds `botcakeResult`.
- `PageRestriction::block()` records a block from Botcake's text even without "#2022" ("temporarily blocked").
- `/chatbot/failover` (ChatbotFailoverController + view, routes `chatbot.failover`, `chatbot.failover.save`), linked from /chatbot/health.
- `/chatbot/pages`: `ChatbotController::provider` answers 409 `{needs_confirm, blocks, error}` for a known block. The page's `postProvider`
  asks and resends with `confirm_block` (single select and bulk).
- Alerts: `chatbot.auto_switch_alert` rows (SYSTEM_KEYS) in the provider-events feed and the problems banner.
- `config/services.php` `gateway.failover`; `phpunit.xml` `GATEWAY_FAILOVER=false`.
- Tests: `tests/Feature/Chatblast/GatewayFailoverTest.php` (32 tests) and `GatewayFailoverPoolTest.php` (2 tests, the live Botcake-pool path).
- Pint: not run as a gate. The repo does not follow it (untouched files such as Gateways.php, PageRestriction.php and ChatbotHealthController.php fail
  `pint --test` at the base), so the new code follows the files' own style.

## Evidence per done-when item

1. **A test for every case passes, each named after its case ID; no new failures against 3e244072.**
   `vendor/bin/phpunit tests/Feature/Chatblast/GatewayFailoverTest.php tests/Feature/Chatblast/GatewayFailoverPoolTest.php` → OK (34 tests,
   201+ assertions). Every case S-324.1.1 … S-324.7.3 has a `test_S_324_N_M_…` test, plus the replay.
   Full suite, base 3e244072: **7038 tests, 3 failures, 15 skipped**. The red tests are `Tests\Feature\ExampleTest::test_the_application_returns_a_successful_response`,
   `Tests\Feature\Item\ItemTableFitScriptTest::test_every_catalog_column_id_has_a_minimum_width_and_a_place_in_the_drop_order`, and
   `Tests\Feature\OwnerPrivate\SharedPagesBasePinTest::test_S_42_4_the_shared_owner_pages_render_byte_for_byte_as_at_the_base` with data set "/owner/private".
   Full suite, branch bc79ec56: **7072 tests (7038 + the 34 new), 3 failures, 15 skipped**. The same three tests are red as at the base, and nothing new is red.
2. **Red lines, watched before the code** (run at 04281a8d, the tests only; 27 of 32 red):
   - S-324.1: `test_S_324_1_1_a_final_2022_1404132_after_the_202_is_sent_once_on_botcake_and_both_attempts_are_recorded`: "Failed asserting that actual size 0 matches expected size 1."
   - S-324.2: `test_S_324_2_1_five_final_2022_failures_in_a_row_over_3_minutes_switch_the_page_to_botcake`: "Failed asserting that two strings are identical." (gateway, expected botcake)
   - S-324.3: `test_S_324_3_1_the_first_2022_is_tried_once_on_botcake_and_a_botcake_send_makes_it_a_gateway_only_block`: "Failed asserting that actual size 0 matches expected size 1."
   - S-324.4: `test_S_324_4_1_one_reply_every_30_minutes_goes_through_the_gateway_and_3_successes_move_the_page_back`: "one probe per 30 min / Failed asserting that actual size 0 matches expected size 1."
   - S-324.5: `test_S_324_5_1_a_failed_botcake_try_is_retried_once_after_1_minute_then_failed_on_both`: "The expected [App\Jobs\SendOnBotcake] job was not pushed."
   - S-324.6: `test_S_324_6_1_a_batch_or_watcher_return_never_moves_a_page_with_an_active_known_block`: "the watcher does not return a blocked page / Failed asserting that two strings are identical."
   - S-324.7: `test_S_324_7_1_the_screen_lists_the_seeded_classes_and_numbers_the_ceo_edits_and_the_next_send_follows`: "RouteNotFoundException: Route [chatbot.failover] not defined."
   - Replay: "every page on Botcake / Failed asserting that actual size 0 matches expected size 15."
   - Green before the code, because nothing fell back or probed yet: S-324.1.4, 2.2, 4.3, 4.4 and the 2.5 no-answer-hold guard. To show they test
     their guard, I mutation-checked them: with the person-change check in `lastSendSwitch` removed, 4.4 fails; with the block check in `mayGoBack`
     removed, 6.1 fails.
   - The two pool tests were added after the review that found the pool path, so they have no red-before-code run. Mutation instead: with the FlowEngine
     probe skip removed, `GatewayFailoverPoolTest::test_S_324_4_1_…` fails; with the `finishChatbot` hook removed, `…test_S_324_5_2_…` fails.
3. **qa/stories.md** has `## Slice 324 – Gateway failover to Botcake` with every case, its test, and Last run filled in.
4. **Replay**: `test_S_324_replay_nov_28_2123_fifteen_pages_2022_1404132_every_send_failing_move_within_3_to_4_minutes_and_every_reply_is_resent`.
   15 pages each answer a customer every 20 s, and every gateway reply is accepted (202) and then fails #2022/1404132. Each page is on Botcake at
   180 s after its first failure (asserted 180–240 s). Every failed reply has a Botcake send and a `likha-fb-…` sent row (150 = 150), and there is one burst alert.
5. **Pushed**: `git push -u origin fix/324-gateway-failover-to-botcake` (see the report). The merge danger is below.

## Story changes

- No existing test changed. phpunit.xml's `GATEWAY_FAILOVER=false` keeps every existing watcher test on the off path, which is exactly the revert path.
- S-324.2.5 has a second test: the no-answer burst hold of the gateway still holds when failover is on (the decision "keep the existing no-answer burst
  hold").
- S-324.4.1 and S-324.5.2 each have a second test on the live Botcake-pool path (`GatewayFailoverPoolTest`).
- S-324.4.2 is tested after one probe was sent, so "the probe count starts over" is visible (1 → 0).
- A replay row, S-324.R (done-when 4), was added to the slice.

## Rulings

- Ruling: no migration and no new table. The rules, numbers and on/off are page_settings rows of the reserved page `_all` (provider chatbot, keys `failover.*`), the ChatbotAiSettings precedent (Page | Key | Value, with history). The seeded classes are a constant (`GatewayFailover::SEED`), and a row overrides one class. — Why: the lean-schema rule; every value is editable and has a history in Changes. — Cost if wrong: the seed is in code, so a changed default reaches pages only through a deploy (a saved row always wins).
- Ruling: each Botcake attempt is its own chatbot_replies row (`via botcake`, `client_ref likha-fb-<gateway reply id>-<attempt>`, same chat/flow/node). It is idempotent through a cache claim (2 days) plus a check that the row exists. — Why: "the reply row records both attempts" without a column; client_ref is indexed. — Cost if wrong: if a worker dies between the claim and the send, that attempt is lost (never doubled). The claim chooses "never two" over "never none".
- Ruling: the fallback skips sequence rows, Inbox (manual) rows and test runs. — Why: "UPDATE sequences stay as today", and an Inbox send is a person's single try in a web request (they see the error). — Cost if wrong: failed follow-ups and failed manual sends are not re-sent on Botcake (as before 324).
- Ruling: the 24 h window check is the customer's last message on the page (any chat row), at least 60 s inside 24 h; no message found = no fallback. — Why: never a send outside the window for customer replies. — Cost if wrong: a reply to a customer whose chat row was pruned is not re-sent.
- Ruling: a #2022-type failure (class page_block_check) is counted toward the switch only after Botcake's verdict: Botcake sent, or Botcake failed for another reason. A Botcake block is never counted. When no Botcake try is possible (no token), the gateway's #2022 still marks the page restricted, as before. — Why: "If Botcake sends, it is a gateway-only block: normal fallback and switch rules apply". — Cost if wrong: on a page with no Botcake token, #2022 never moves the page (there is nowhere to move it anyway; cannot_switch).
- Ruling: when failover is on, the gateway's own #2022 no longer writes chatbot.restricted_until. Only Botcake's #2022 / "restricted" / "temporarily blocked" text, or the gateway's held: page_restricted, does. — Why: "Known page block: only when Botcake itself said so". — Cost if wrong: a real page block reported only by the gateway does not hold follow-ups until a reply's Botcake try confirms it (one Botcake try per failed reply).
- Ruling: no-answer failures (timeout, connect, 5xx) are tried on Botcake and set the run's key (so they break a #2022 run, S-324.2.4), but they switch only through the existing no-answer rules (strikes, no_answer_min_seconds, the burst hold, the server-side check). — Why: "Keep the existing no-answer burst hold for network outages of the gateway itself". — Cost if wrong: a gateway that times out on only one page switches on the no-answer rules' timing, not N over M.
- Ruling: when failover is on, these old paths are off: the `#2022 → return` and the immediate `connection_error` switch in afterResult and afterSend (#190, #200, #613, 4, 32 now count toward N over M), the HTTP-error `failed_sends` count (reset by any 202), and the unknown-code trip and settle that held when 5+ pages showed the same code. The unknown-code UPDATE banner line and the "first seen today" list stay. — Why: the decisions replace them ("try on Botcake; count toward the switch", "no more burst hold for these"). — Cost if wrong: a revoked token (#190) moves the page after about 3 min instead of at once; each failed reply meanwhile goes to Botcake, so no reply is lost.
- Ruling: send_failures switches go straight to Botcake, not to the other gateway first. — Why: the decisions say "the whole page moves to Botcake"; a Meta block of one gateway app is what Botcake routes around. — Cost if wrong: a page that IncepxionBot could serve goes to Botcake instead.
- Ruling: the probe is the next RESPONSE reply of the page after probe_minutes (an atomic claim per interval), through the gateway the page left. Return needs return_after confirmed "sent" send_status results in a row. A sync failure or a failed send_status starts over, and that reply falls back to Botcake. — Why: "every 30 min, one real reply"; the 202 is not proof. — Cost if wrong: a page with few replies waits longer than 90 min to return; a gateway that never sends send_status never returns a page (a person moves it back on /chatbot/pages).
- Ruling: the Botcake-failure return (S-324.5.2) counts switch_after same-error Botcake failures in a row (no M), and needs the last probe to have been sent. — Why: the decision gives N only. — Cost if wrong: a short Botcake outage of 5 replies sends the page back to a gateway whose last probe worked.
- Ruling: alerts are rows of a new key, chatbot.auto_switch_alert (page_settings, with history; listed in SYSTEM_KEYS). They appear in /api/chatbot/provider-events (result "alert", condition = the kind) and as orange lines on the problems banner. One alert per page, kind and detail per hour; a burst alert once per error per burst window. — Why: the auto_switch row is the one active row that /chatbot/pages and the return logic read, so an alert there would hide the switch note and break the return. — Cost if wrong: a consumer that reads only key auto_switch misses the alerts (the feed was extended).
- Ruling: the gateway's held/unreachable answers are read from the body (`held`, `unreachable`, or `status` held/unreachable with `reason`) or from "held: <reason>" in the error text. — Why: Likha has no parser for them yet, and the gateway's format is a separate Forbeast spec. — Cost if wrong: a held answer in another shape is classed by its HTTP status ("unknown": tried on Botcake, counted).
- Ruling: Meta's `message` is read from send_status when present (HandleGatewayEvent keeps it, up to 500 characters). It is stored cut to 200 with every run of 5+ digits masked as [id], on the new-code row (shown on /chatbot/failover). The switch event carries the code and subcode label only (`count()` takes a message, but no caller passes one yet). — Why: the decision; ids in Meta texts are customer/page ids; one place is enough until the gateway sends the text. — Cost if wrong: a 4-digit id stays visible; a known code's Meta text is not kept (its class meaning is on the screen).
- Ruling: phpunit.xml sets GATEWAY_FAILOVER=false, so the existing watcher tests cover the off path unchanged, and GatewayFailoverTest turns it on. — Why: "setting off → old behaviour" is the revert, and no existing test had to change. — Cost if wrong: an old behaviour that must also hold when on is covered only where a 324 test checks it (the no-answer burst hold has one).

- Ruling: on a Botcake page whose replies go through botcake:send-pool, a due probe skips the pool. FlowEngine claims it (`FlowRun::$probe`) and the outbox sends that one reply through the gateway in the run. The pool's recorded Botcake results (`BotcakeSendQueue::finishChatbot`) feed the Botcake-failure count. — Why: otherwise a pool page never probes and never counts Botcake failures, so it never comes back. — Cost if wrong: the probe reply waits on the gateway inside the run (up to the gateway timeout, 10 s) instead of the pool.
- Ruling: the alert kinds are upload_failure, page_block, cannot_fall_back, failed_both, burst, botcake_burst, no_working_bot and new_code. — Why: one per decision that says "alert". — Cost if wrong: a consumer that filters by kind needs this list.
- Ruling: Pint is not a gate here. The repo's files do not follow it at the base, so the new code follows the files' own style. — Why: the allowed command says "if the repo uses pint". — Cost if wrong: none at runtime.

## Merge danger

**Settings added and their defaults.** `config/services.php` `gateway.failover`: `enabled` (env GATEWAY_FAILOVER, **true**), `switch_after` 5,
`switch_minutes` 3, `probe_minutes` 30, `return_after` 3, `botcake_retry_seconds` 60, `burst_minutes` 10. The burst size reuses
`auto_switch.burst_pages` (5). /chatbot/failover writes `_all` / chatbot rows (`failover.enabled`, `failover.switch_after|switch_minutes|probe_minutes|return_after`,
`failover.rule.<id>`) only when the CEO saves. `failover.new.<id>` rows are written on a code's first sighting. Per page, a new key
`chatbot.auto_switch_alert` (system). No migration.

**What staff see change.**
- A failed gateway reply is followed in the Inbox and Results by a Botcake row (same chat). Failed counts stay; sent counts go up.
- New auto-switch events with condition `send_failures` (to Botcake) and switched_back with `probe` or `botcake_failures`. Pages that moved because of
  #2022/#190/rate limits now move after about 3 min of the same error instead of never (2022) or at once (#190).
- Orange "Failover at HH:MM: …" lines on the problems banner.
- /chatbot/pages asks before moving a page that Meta restricts (with the date) to the gateway.
- The new /chatbot/failover screen (link on /chatbot/health).
- With failover on, the gateway's own #2022 no longer holds follow-ups. Only Botcake's #2022 or "restricted" text, or held: page_restricted, does.
- The provider-events feed has rows with result `alert`.

**Botcake load increase.** Every gateway reply that finally fails (not customer-side, content or a known block) is one extra Botcake send_content,
plus one retry when Botcake fails. A SendOnBotcake job is queued on the `chatbot` queue per failed send_status. On the Nov 28 pattern that is every failed reply until the page
switches (about 3 min per page, about 9 replies per page in the replay). After that the page is on Botcake anyway (normal volume).
Steady state: one probe per switched page per 30 min goes to the gateway instead. A page whose sends keep failing on both routes costs at most 2 Botcake
tries per reply and one alert per hour.

**How to revert.**
1. Set "Failover: Off" on /chatbot/failover (`_all` chatbot.failover.enabled = 0; or GATEWAY_FAILOVER=false then config:cache). Every hook checks
   `GatewayFailover::on()`, so this is the code at 3e244072: no fallback, no probe, the old #2022/connection/failed_sends/unknown-code rules.
   Pages already switched for send_failures stay on Botcake (they are not health-returnable): move them back on /chatbot/pages.
2. Then revert bc79ec56, 571c803f and 04281a8d (tests). There is no migration to undo. The leftover `_all` failover rows and auto_switch_alert rows are
   ignored by the old code.

**Files the Incepxion cherry-pick touches** (code; plus docs/specs/324-*, qa/stories.md): app/Http/Controllers/ChatbotController.php,
app/Http/Controllers/ChatbotFailoverController.php (new), app/Http/Controllers/ChatbotProviderEventsController.php, app/Jobs/HandleGatewayEvent.php,
app/Jobs/SendOnBotcake.php (new), app/Services/Chatbot/BotcakeOutbox.php, BotcakeSendQueue.php, FlowEngine.php, FlowRun.php, ForbeastWatch.php,
GatewayFailover.php (new), PageRestriction.php, ProblemsPanel.php, SendStatus.php, app/Services/PageSettings.php (SYSTEM_KEYS), config/services.php,
phpunit.xml, resources/views/chatbot/failover.blade.php (new), health.blade.php, index.blade.php, routes/web.php,
tests/Feature/Chatblast/GatewayFailoverTest.php and GatewayFailoverPoolTest.php (new). No site-specific values: the same defaults on both sites.

**Read-only check after the release** (plain SELECT only, no CREATE TABLE AS; run on each site's own database):
```sql
-- auto_switch events by condition and result, last 24 h
SELECT JSON_UNQUOTE(JSON_EXTRACT(value,'$.result')) AS result, JSON_UNQUOTE(JSON_EXTRACT(value,'$.condition')) AS cond, COUNT(*) AS n
FROM page_settings WHERE provider='chatbot' AND `key`='auto_switch' AND created_at >= NOW() - INTERVAL 1 DAY GROUP BY result, cond ORDER BY n DESC;
-- Botcake fallback sends per hour, by status (client_ref is indexed; the prefix uses it)
SELECT DATE_FORMAT(sent_at,'%Y-%m-%d %H:00') AS hour, status, COUNT(*) AS n
FROM chatbot_replies WHERE client_ref LIKE 'likha-fb-%' AND sent_at >= NOW() - INTERVAL 1 DAY GROUP BY hour, status ORDER BY hour;
-- pages switched back, and how
SELECT page_name, created_at, JSON_UNQUOTE(JSON_EXTRACT(value,'$.condition')) AS cond, JSON_UNQUOTE(JSON_EXTRACT(value,'$.error')) AS why
FROM page_settings WHERE provider='chatbot' AND `key`='auto_switch' AND JSON_UNQUOTE(JSON_EXTRACT(value,'$.result'))='switched_back'
  AND created_at >= NOW() - INTERVAL 1 DAY ORDER BY created_at;
-- probes and their final results; failover alerts by kind
SELECT confirmed_status, COUNT(*) FROM chatbot_replies WHERE client_ref LIKE 'likha-p-%' AND sent_at >= NOW() - INTERVAL 1 DAY GROUP BY confirmed_status;
SELECT JSON_UNQUOTE(JSON_EXTRACT(value,'$.alert')) AS kind, COUNT(*) FROM page_settings
WHERE provider='chatbot' AND `key`='auto_switch_alert' AND created_at >= NOW() - INTERVAL 1 DAY GROUP BY kind;
```
Expect: send_failures switches only on pages with a real outage; `likha-fb-%` rows mostly `sent`; probes `sent` on pages that came back.
