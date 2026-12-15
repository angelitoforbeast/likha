# 383 result: the send pool keeps gateway transfers moving during long ticks

Branch `fix/383-gateway-send-stalls`, from `origin/main` `4c69eda8`. Not pushed, merged or deployed. No migration and no
`.env` change. No new process.

Commits, oldest first:
- `3598e10c`: the spec;
- `4f5bb7c2`: the fix, the tests and slice 383 in `qa/stories.md`;
- `2d1a8c60`: the light driver tested on real curl;
- `97ac33ff`: Amendment 383-1 (S-383.A.4 and A.5), and two existing tests that follow the per-tick cap;
- this result file.

The spec includes **Amendment 383-1**, kept uncommitted in the main checkout at
`handoff/383-gateway-send-stalls/AMENDMENT-1.md`. It adds:
- S-383.A.4: the drive gap must not grow with the backlog;
- S-383.A.5: answers per pump are bounded too;
- a "Limits" section in this file.

## Is the cause right? Yes, reproduced with real curl
`CurlMultiHandler` moves transfers forward only inside `curl_multi_exec`, and the pool calls that only from `pump()`.
Curl checks its timers only when it is driven. A transfer left undriven for longer than its limit therefore fails on
the next exec, with a total time past that limit.

A scratch script (not committed) used Guzzle 7.9.3 `CurlMultiHandler`. It sent 5 real HTTPS requests to Cloudflare
with `connect_timeout` 1 s and `timeout` 1.5 s, then kept the loop busy for 2 s:
- with no drive (old pool): 5 of 5 failed, as "Connection timed out after 2001–2003 milliseconds" and "Resolving timed out after 2003 milliseconds". That is past their own limit, the same signature as production;
- with the light driver every 5 ms: 5 of 5 were HTTP 200.

A second run checked the light driver against real HTTPS (example.com and Cloudflare):
- 177 light drives over 3 s: both transfers finished, and **no callback ran**;
- the next normal `tick()` delivered both answers.

## What changed
- **Light driver** (`TicketPool::drive()`):
  - It calls only `curl_multi_exec` on the handler's multi handle, at most once per 5 ms (`DRIVE_MS`), and only while the pool holds tickets.
  - It never calls `curl_multi_info_read`, so finished transfers stay in curl until `pump()`. It never resolves a promise and never runs Guzzle's task queue.
  - Guzzle's multi handle is private (`$_mh`). It is read through a closure bound to `CurlMultiHandler`'s scope. `isset()` never creates a handle (`__get` would). If Guzzle ever renames it, the driver finds nothing and the pool behaves as before. An error inside it is reported and never stops the tick.
  - `BotcakeSendPool` calls it after every claimed row (the claim's `$then`), after every issued ticket (both the gateway lanes and the Botcake lanes in `lanes()`), and after every handled answer.
- **Answers go through the pool's own inbox.**
  - The promise callbacks and the mock's timers only record the answer (`arrived()`).
  - `BotcakeSendPool::pump()` runs `TicketPool::pump()` (curl tick, task queue, timers), then handles up to `answers_per_pump` answers in the order they arrived, driving between them. The rest are handled in the next pump.
- **Per-tick caps** (`config/services.php`):
  - `services.botcake.claim_per_tick` (`BOTCAKE_CLAIM_PER_TICK`, default 20): the claim's `n` is `min(capacity, cap)`;
  - `services.botcake.answers_per_pump` (`BOTCAKE_ANSWERS_PER_PUMP`, default 20);
  - a missing, null or below-1 value means 20. `pool_in_flight`, `pool_per_page`, `send_concurrency`, `chatblast_in_flight` and the lane rates are unchanged.
- **Slow tick log.**
  - A tick over 1 s writes `send pool: slow tick` with: `pool` (`botcake:reply-pool` / `botcake:send-pool`), `ms`, `claim_ms`, `lanes_ms`, `pump_ms`, `claimed`, `answers`, `answers_waiting`, `jobs`, `gateway_jobs`.
  - At most one line per 10 s per process, timed on the pool's clock.
- **No-answer timing.** `GatewayProvider::noAnswer()` also reads `appconnect_time`, `pretransfer_time` and `starttransfer_time` from Guzzle's handler context, so the `gateway send: no answer` warning shows them next to connect and total. The reply's error text (`noAnswerText`) is unchanged.

Unchanged: routes, timeouts, the connect-phase retry, the failover, priorities and lane order, `takeCompany` / `asTicket`, chatblast, `chatbot:sequence-pool` and `chatbot:ai-pool`. They extend `TicketPool` but never call `drive()`, and their `pump()` is unchanged. No resend was added.

## Tests
New: `tests/Feature/Chatblast/GatewaySendStallsTest.php`, 14 tests (A.4 runs 3 backlog sizes). All but one use the existing fake: promises we answer, the frozen `FakeBotcakeClock`, and one more method on the fake handler, `drive()`, which records the time of each drive. The tenth uses real curl.

| Case | What it shows |
|---|---|
| S-383.A.1 | A gateway call is in flight; the next tick claims 100 rows, each claim UPDATE slowed by 10 ms. The fake transfer times out after 250 ms without a drive and succeeds once it has been in flight 300 ms. Result: the claim took ~1.54 s, 108–112 drives, **max gap 17–26 ms, average ~15.6 ms** (3 runs). The 202 came in during the claim and was handled after it (reply `sent`). |
| S-383.A.1 (real curl) | `TicketPool::driveCurl` on a real `CurlMultiHandler`, against a local socket that takes the connection and never answers (`timeout` 0.2 s), during a 0.6 s busy loop. The light driver resolves nothing (the promise stays pending until the next tick). Curl's timeout fires at ~0.21 s. With the drive removed it fires at **0.60 s**, the production signature, and the test fails. This also checks that the driver still finds Guzzle's private multi handle. |
| S-383.A.2 | Two answers arrive during the claim, one also through a run of Guzzle's own task queue. There is one claim per tick, no lane runs inside the claim, and both answers are handled after the claim and the lanes. |
| S-383.A.3 | 30 answers over 3 pages, interleaved: one finish per ticket, handled in arrival order, calls per page in lane order, 20 handled by the first pump. |
| S-383.A.4 (amendment) | The A.1 setup with backlogs of 100, 1,000 and 5,000 rows, every claimed row 10 ms slower, and room for all of them in flight (`pool_in_flight` 10,000). The pool ticks as its loop does, with the start of every pump counted as a drive (on curl, `pump()` drives every transfer), for at least 1 s and until the in-flight answer is handled. Max gap: **32 / 25 / 25 ms**. Each case: 4 ticks of 20 rows in ~1.3 s (flat), and the in-flight call completes. |
| S-383.A.5 (amendment) | 500 answers arrive at once, each answer's finish 10 ms slower, while one more call is in flight. Handled in 26 ticks at 20 per pump, max gap **32 ms**. The in-flight call completes. 501 reply rows, 501 finishes, one per ticket. |
| S-383.B.1 | A backlog of 100 claims 20, 20, 20, 20, 20, 0: none left pending, attempts 1 each, one call each. Run on both pools (data provider). |
| S-383.B.2 | The config default is 20; a removed setting gives 20; 30 tickets claim 20 then 10. |
| S-383.B.3 | `pool_in_flight` 8 and `pool_per_page` 5 hold under the cap, and one answer frees one place. |
| S-383.C.1 | A 1.05 s tick writes one line with its fields. A slow tick 9 s later writes none, a slow tick 11 s after the first writes one, a fast tick writes none. |
| S-383.C.2 | The no-answer warning has the three times; the reply's error text is unchanged; a context without them gives null. |

**Before and after, on the old code** (`4c69eda8` app and config files, the new tests):
- 6 failures and 2 errors.
- A.1: no drive at all during the claim. The in-flight call went undriven for the whole ~1.5 s claim, so the gap is the whole claim.
- A.3 and B.1: a single tick claims and handles everything.
- B.2, C.1 and C.2: the setting, the log line and the times did not exist.
- B.3 passes on both, as it should.

**Amendment before and after** (old app and config files, the same A.4/A.5 tests). The gap grows with the backlog on the
old code and stays flat on the new:

| Case | Old code: one tick claims all; longest gap | New code: longest gap |
|---|---|---|
| A.4, 100 rows | 1 tick, 100 claimed, **1.59 s** | 32 ms |
| A.4, 1,000 rows | 1 tick, 1,000 claimed, **15.99 s** | 25 ms |
| A.4, 5,000 rows | 1 tick, 5,000 claimed, **79.92 s** | 25 ms |
| A.5, 500 answers | all 500 in one pump, **7.80 s** | 32 ms |

In production the old claim was bounded by the free places: `send_concurrency` 100 plus `GATEWAY_POOL_IN_FLIGHT` 100,
so up to ~200 rows a tick. That matches the ~3 s ticks seen in the heartbeat. The test raises the in-flight limit only to
show the growth.

**A.2 checked by mutation.** Two variants of the new code each fail A.2 with "no answer handled inside the claim":
1. answers handled straight from the promise callback (no inbox);
2. a re-entrant `pump()` used as the driver.

Existing pool tests, run alone on the new code: `GatewayRepliesPoolTest`, `BotcakeAsyncSendTest`, `BotLaneShareTest`, `BotRepliesBeforeBlastsTest`, `BigBroadcastTest`, `LaneTicketsTest`, `GatewayFailoverPoolTest`, `ImageViaFlowTest`, `GatewayRoutePerPageTest`: all OK.

Full suite: see "Full suite" below.

## Not decided by the spec (my choices)
- **The answer cap needs our own inbox.** Guzzle's handler can't be bounded: `processMessages()` resolves every finished transfer at once, and the task queue runs all their callbacks. So the callbacks now only record the answer.
  - Side effect: an answer can no longer be handled inside any synchronous Guzzle `wait()` elsewhere in the pool process. `Promise::wait` runs the global task queue, which could run our callbacks re-entrantly before.
- **Answer errors are now logged.** An exception while handling an answer is now `report()`ed and the pool goes on. Before, it went into an unobserved promise rejection and was swallowed silently.
- **Constants, not settings.** The drive throttle (5 ms), the slow tick threshold (1 s) and its window (10 s) are constants: the spec named no settings for them.
- **The claim cap covers chatblast too.** It applies to `botcake:send-pool`'s chatblast claims as well as replies ("at most N rows per tick"). Chatblast claims at most 20 per tick now; with ticks every few ms this is not a limit in practice.
- **A small test seam.** A handler that is not curl multi but has a `drive()` method is driven through it. This is the seam for the fake.
- **Extra log fields.** `answers_waiting` and `gateway_jobs` are in the slow tick line, beyond the fields the spec listed.

## Two existing tests changed (they assumed an unbounded claim)
- `SequencePoolThroughputTest::test_LC_1_E_the_reply_pool_lanes_stay_at_lane_tickets` expected one tick to claim 30 chatblast rows (the lane cap). It now ticks three times (20 per tick) and still asserts the lane stops at 30.
- `Company/368c/S2/BotPoolsCompanyTest`, the two "SQL equals the base" fixtures. The only change is the claim's candidate `LIMIT`, 1495 → 100 (20 × 5). This was re-recorded with `S2_RECORD_FIXTURE=1` and checked by word diff: nothing else in the SQL changed.

## Full suite
`likha-prun.sh`, 400 units, 12 at a time. Final run on `97ac33ff`: 10,631 tests, 4 units nonzero. **No new failure.**
- The 3 known ones: `ExampleTest`, `ItemTableFitScriptTest`, `SharedPagesBasePinTest` `/owner/private`.
- `NightRun/AstraReplayCommandTest` S_31_3. In parallel it saw `storage/logs/laravel.log` change size, because other units write that shared log. Alone: OK (19 tests, 505 assertions). This is a parallel collision, as with the ads upload file.

The first run, on `4f5bb7c2`, found two real failures from the per-tick cap: `test_LC_1_E` and the two
`BotPoolsCompanyTest` SQL fixtures. Both are fixed in `97ac33ff` (see above) and pass alone.

The same run also failed `SequencePoolThroughputTest::test_BP_2_H`: "the big page sends 7.86 steps/s", against ≥ 8.0.
That is a wall-clock rate of the sequence pool, whose code is not changed here, and it failed under parallel load plus
my own test runs. It passes alone (OK, 18 tests) and passed in the final run. The ads upload flakes did not show in the
final run.

## Limits (Amendment 383-1 #3)
**What still grows with load inside one pool process:**
- **DB work per reply.** About 8 queries per reply, measured in tests: claim UPDATE + SELECT, `owns`, `called`, the finish UPDATE, the `chatbot_replies` insert, and a few reads. Then the resume dispatch (Redis). This is linear in replies and is now the ceiling: one process does these one after another.
- **The candidate query.** It is bounded to 100 rows (20 × 5) now, and with 5,000 pending rows the tick time stayed flat in A.4. But its `NOT EXISTS` per candidate (index `customer, status, id`) on MySQL with a much larger table is the first query to watch in the slow query log.
- **PHP loops per tick.**
  - `room()` walks every held job for every candidate: up to 100 × in-flight per tick, fine at today's 100 + 100 places, but it grows if the in-flight limits are raised to thousands.
  - `lanes()` walks every lane (page) every tick.
- **The sweep (every 5 s in the loop) runs with no drive.** Its SELECTs are time-capped (SweepLimit), but it can finish up to 500 expired tickets one by one. If the pool is so far behind that hundreds of replies expire, that pass can leave transfers undriven for seconds. That brings the stall back exactly when the pool is overloaded. The spec's design names claim, lanes and answers, not the sweep, so I did not add a drive there. It is a one-line follow-up (a `drive()` per swept row) if wanted. It is not covered by the slow tick line either.
- Heartbeat and cache writes: constant, negligible.

**Measured throughput.** A scratch test (not committed) used one reply pool, SQLite in memory, a fake gateway that answers at once and no slowdown. It ran 3,000 replies, from claim to finished ticket, in 4.44 s:
- **~680 replies/s**;
- 151 ticks, the longest 59 ms;
- 8.1 queries per reply.

On production MySQL each query is a network round trip. At an assumed 0.5–1 ms each, one process carries roughly **120–250 replies/s** (7,000–15,000 a minute). This is an estimate, not a production measurement.

The 2026-12-15 10:14–10:48 peak was ~16,000 priority-0 replies in 34 min, **~8/s**. The ~3 s ticks then came from the unbounded claim (up to ~200 rows a tick), not from the process being full.

**The next step if one process is ever not enough** (not built):
- **Split the reply pool by page.** Shard on `page_id % N`, as `chatbot:sequence-pool` already does since spec 301: `--shard`, its own heartbeat key per part, `BotcakeSendQueue::inPart`. Each part claims only its pages, so the processes never compete for a row, and each page's lane order stays in one process.
- **Or a pool per company.** That is coarser: one company can still outgrow its own process.
- Before either, check the per-reply query count. A few round trips could be folded together, for example `owns` + `called` into the one conditional UPDATE.

## What to watch after release
- The pools are long-running processes (`--max-time=3600`). They run the new code only after they restart: on deploy, or within the hour.
- **`gateway send: no answer` per hour** against 2026-12-14 (1,156) and 2026-12-15 (2,886). The new times show where any that remain stopped:
  - `appconnect_time` 0: TLS never finished;
  - `pretransfer_time` set but `starttransfer_time` 0: sent, with no first byte from the gateway, so look at Forbeast, not the pool.
- **`send pool: slow tick` lines:**
  - `claim_ms` high: the database (claim UPDATE/SELECT per row; read the slow query log);
  - `pump_ms` high: answer handling;
  - `answers_waiting` growing: answers arrive faster than 20 per tick. Raise `BOTCAKE_ANSWERS_PER_PUMP`.
- The heartbeat's `ms.claim_max` / `pump_max` should drop (a claim is at most 20 rows now). `ticks` per window should stay well above 0 under load.
- In `botcake_send_requests` priority 0: claim-to-call wait (was 4–5 s average at peak) and called-to-done (was 20–26 s) should return to roughly 0.2 s and 1 s.
- The new `report()` of an answer error: any such line is a bug that was silent before.
- **Risk:** the light driver reads Guzzle's private `$_mh` (Guzzle 7.9.3). A Guzzle upgrade that renames it turns the driver into a no-op (old behaviour, not a crash). The real-curl A.1 test fails in that case, so the suite catches it.
