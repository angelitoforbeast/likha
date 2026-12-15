# Spec 383: bot replies sent through the gateway stall when the send pool loop is busy

**Shape:** bug · **Weight:** bounded · **Risk tier:** high (the live send path of every bot reply for two companies; a mistake can double-send or stop replies)

## Why

Since Likha moved onto the same server as Incepxion (evening of 2026-12-14), one `botcake:reply-pool` / `botcake:send-pool` process sends for both companies. Bot replies to the Forbeast gateway (`GatewayProvider`, route `incepxion`, host incepxionbot.com, behind Cloudflare) started failing in bursts:
- `laravel-2026-12-14.log`: 1,156 lines `gateway send: no answer` (1,109 in the 20h hour, when Likha arrived). `laravel-2026-12-15.log`: 2,886, in bursts at 06:00–06:01, 06:19–06:34, 10:14–10:47 Manila (1,480 in the 10h hour). Before the move: near 0.
- 1,824 are "SSL connection timeout", 676 "Operation timed out" with 0 bytes received, 386 "Connection timed out after N ms". Most fired 1–3+ s **past** their own limit (`connect_timeout` 5 s, `timeout` 10 s): totals of 10–21 s against a 10 s limit.
- Cloudflare's analytics for the server's IP in 10:00–11:00: 38,580 requests, 5 5xx, 0 blocked. The stalled calls never became HTTP requests there. Forbeast's nginx and load balancer saw no errors.
- The reply-pool heartbeat (`beatInfo`) right after a restart showed single ticks of about 3 s (claim 0.8–1.1 s, lanes 0.65–0.77 s, pump 1.1–1.6 s) and heartbeat windows with 0 ticks; with few jobs it recovers to about 25 ticks per second.
- In 10:14–10:48, `botcake_send_requests` priority 0: Incepxion's volume was flat against yesterday (11,443 → 10,544), Likha added 5,446 (+48%). Claim-to-call wait went from 0.0–0.2 s to 4–5 s average (max 69 s), and called-to-done from about 1 s to 20–26 s.

**Cause (likely, from the code):** `TicketPool::run` → `BotcakeSendPool::tick` runs `BotcakeSendQueue::claim` (a candidates query, then per row an UPDATE and SELECT, plus `take()`), then `lanes()` / `issueNow()` (per ticket `owns()`, `skipNow()`, `called()`, `Company::as`), then one `pump()` (`TicketPool::pump`, `CurlMultiHandler::tick()`), which also runs every answer callback (`respond` → `gatewayDone`, DB writes). Curl transfers only progress inside `pump()`. When a tick claims many rows, in-flight TLS handshakes to Cloudflare are not driven for seconds, so their timers expire with 0 bytes sent. Botcake's own calls mostly reuse open connections, so they suffer less.

## Design (decided)

1. **Drive transfers during long ticks.** In-flight curl transfers must be driven at least every ~50 ms while the pool does claim, lanes and answer handling. For example: call a light driver between claimed rows and between issued tickets that only advances the curl transfers (`curl_multi_exec` / `CurlMultiHandler` progress) **without re-entering** claim, lanes or the answer handling of another ticket. Answers that arrive meanwhile are handled at the normal place in the tick, as now. If a safe light driver isn't possible with Guzzle's `CurlMultiHandler`, stop and write why in the result; do not use a re-entrant pump.
2. **Cap the work per tick.** At most N rows claimed per tick (config `services.botcake.claim_per_tick`, env `BOTCAKE_CLAIM_PER_TICK`, default 20) and at most M answers handled per pump (same pattern, default 20, if the handler lets you bound it). The rest wait for the next tick, which comes within milliseconds. Total in-flight limits (`GATEWAY_POOL_IN_FLIGHT`, per-page limits, `rate_per_page`) are unchanged.
3. **Log slow ticks.** When a tick takes over 1 s, log one warning `send pool: slow tick` with claim, lanes and pump ms, rows claimed, answers handled, jobs in flight, the pool name. At most one such line per 10 s per process.
4. **Better timing on failures.** Add `appconnect_time`, `pretransfer_time` and `starttransfer_time` (from the transfer stats) to the existing `gateway send: no answer` warning in `GatewayProvider`, next to `connect_time` and `total_time`.
5. Nothing else changes: same routes, same retry behaviour, same timeouts, same order of priorities, same company handling (`takeCompany` / `asTicket`), same chatblast and sequence behaviour. **No resend of a failed send is added** (a duplicate reply to a customer is worse than a missed one; that is a separate decision).

## Stories (add a slice 383 to `qa/stories.md`; each case a test named after its id)

- S-383.A Transfers keep moving.
  - A.1 With 100 rows to claim and a slow claim per row (simulated), an in-flight gateway request is driven at least every ~50 ms (measure the gaps between drives) and completes within its timeout.
  - A.2 The light driver never runs claim, lanes or an answer handler re-entrantly (a test that fails if a handler runs inside a claim).
  - A.3 Every answer is still handled exactly once, in the same order guarantees as before (per page lane order).
- S-383.B Bounded ticks.
  - B.1 One tick claims at most `claim_per_tick` rows; a backlog of 100 is fully claimed over following ticks with no row lost or claimed twice.
  - B.2 With the setting absent, the default is 20.
  - B.3 Per-page and in-flight limits behave exactly as before (existing tests stay green).
- S-383.C Logging.
  - C.1 A tick over 1 s writes one `send pool: slow tick` warning with the fields; two slow ticks within 10 s write one line.
  - C.2 A gateway no-answer warning includes appconnect, pretransfer and starttransfer times.

## Constraints

- Read specs 361 and 368c in `docs/specs/` and their results (the gateway pool places and company per ticket), and how the existing `BotcakeSendPool` / `TicketPool` tests fake the handler and clock. Reuse that fake.
- Full suite: about 7 minutes through `C:\tools\likha-prun.sh` (read it first; paratest doesn't work here). Done-when: the new tests pass; the full suite adds no new failures compared with main (3 known failures on main; tests that share the ads upload file can fail in parallel and pass alone, as in spec 382's result); the result file is committed.
- No migrations. No new supervisor programs or processes. No change to `.env` files; new settings only through `config/services.php` with defaults.
- Out of scope: Forbeast, Cloudflare, timeout values, retry/resend, the chatbot AI pool, sequence pools.
- Budget: medium job; 2 attempts per failing step. If the design proves wrong in the code (for example the light driver can't be done safely), stop and write it in the result instead of guessing.
