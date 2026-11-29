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

## Evidence per done-when item

## Story changes

## Rulings

## Merge danger
