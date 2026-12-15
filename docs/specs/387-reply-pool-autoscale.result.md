# 387 result: the reply pools scale by themselves

Branch `feat/387-reply-pool-autoscale`, from `af861555` (what is live). Not pushed, merged or deployed. No migration, no
new table or page, no `.env` change in the repo, no supervisor file change.

Commits, oldest first:
- `74e09163` docs(specs): 387 reply pool auto-scale (the spec);
- `dc971e2d` test: the flag-off SQL and cache-key fixtures, recorded on `af861555` before any 387 code;
- `6135f39c` feat: the auto scale (store, shares' hand-over, send pool, controller, command, schedule, config);
- `9895c638` test: stories A.1–D.2;
- `ea34bf8b` fix: a share takes a generation only after `botcake:send-pool` said it takes no reply;
- `970cdefb` fix: the schedule entry exists only with the flag on;
- this result file and slice 387 in `qa/stories.md`.

## What was built
- **Settings** (`config/services.php`, botcake): `reply_pools_auto` (`BOTCAKE_REPLY_POOLS_AUTO`, default false),
  `reply_pools_max` (`BOTCAKE_REPLY_POOLS_MAX`; absent or not a number = the floor; clamped to [floor, 32]), and
  `reply_pools_scale` with the spec's defaults (step 4, one change per 600 s, window 300 s, wait 5 s, up p90 2.0 s or
  waiting 50 on 2 runs, down p90 0.5 s for 1,800 s, check 600 s after an increase, hold 3,600 s, worse ratio 1.1). Env
  overrides exist for step, min change, up p90, up waiting, down p90, quiet and hold (`BOTCAKE_REPLY_POOLS_STEP`,
  `…_MIN_CHANGE_SECONDS`, `…_UP_P90`, `…_UP_WAITING`, `…_DOWN_P90`, `…_QUIET_SECONDS`, `…_HOLD_SECONDS`).
- **The store** `App\Services\Chatbot\ReplyPoolScale`: `auto()`, `floor()` (= spec 384's `BOTCAKE_REPLY_POOLS`),
  `ceiling()`, `read()`/`current()` (`{pools, gen, at, reason}`, clamped, nothing stored = floor and generation 0;
  `current()` is read at most once a second per process), `write(N, reason)` (generation + 1, `Cache::forever` in the
  default store, the store of the beats), `beats()` (every share's live beat and the send pool's, one `Cache::many`, at
  most once a second), `handingOver()`, `othersReady()`, `heldElsewhere()`, `sendPoolQuiet()`. Keys:
  `botcake-reply-pool:scale` (the number) and `botcake-reply-pool:scale-state` (the controller's memory).
- **The shares** (`BotcakeReplyPool`): `pools()` is the stored number with the flag on, `configured()` with it off (the
  old body). With the flag on: shares 0..ceiling-1 start; a share at or above N is standby (beats `standby: 1`, claims
  nothing); limits `ceil(total / N)` of the N it runs; the hand-over below; beats carry `auto`, `gen`, `pools`, `shard`,
  `floor`, `ceiling`, `work` (busy ms and answers since start), and when it applies `ready`, `held`, `standby`.
- **The send pool** (`BotcakeSendPool`, flag on only): takes no reply while a hand-over goes on; dead shares are still
  `k < N` with a stale beat (a standby share is never one); its beat carries `auto`, `held` (pages of the replies it holds)
  and `quiet_at` (when it last took no reply at all; it beats at most once a second while so).
- **Recovery**: with the flag on, a share's start takes back the bot replies of every page whose holder is not live,
  never a live process's (the pages of a share change with N and a standby share owns none); the send pool's start and the
  sweep use the live-owner path whatever N is (`BotcakeReplyPool::scoped()`).
- **`botcake:reply-pool`** with the flag on: `--shard` must be below the ceiling (else the 384 message with "ceiling", 10 s,
  exit 1); a refused start waits and tries again every 5 s inside the process until `--max-time` or a stop signal, then
  exits 0. Flag off: unchanged.
- **The controller** `App\Services\Chatbot\ReplyPoolScaler` and the command `botcake:reply-pool-scale` (`--dry-run`,
  `--status`), on the schedule every minute, `withoutOverlapping(5)`, `onOneServer()`, **only when the flag is on** (off:
  no entry at all, as the night-run steps, so `schedule:list` is unchanged).

## The hand-over (decided here) and why a page is never held by two processes
Shares do not exit on a change: they hand over in place (no 16 restarts, no boot time, no start refusals). Every share
runs `follow()` at the start of each tick:
1. **New generation seen** (≤ 1 s after the write, plus the tick it is in): it stops claiming at once, and gives back every
   reply it holds that was not called yet: `UPDATE … SET status='pending', claimed_by=NULL WHERE id=? AND status='sending'
   AND claimed_by=<own> AND called_at IS NULL` (never one already called: those stay until their answer).
2. **Ready**: when it holds nothing more, or after `DRAIN_SECONDS` (5 s), it beats `ready: <gen>`. What is still out
   (called, waiting for the answer) stays its own, and the pages of those replies are in the same beat as `held`.
3. **Adopt**: it takes the new N only when (a) every other live share's beat says `gen = <gen>` or `ready = <gen>`, (b)
   `botcake:send-pool` is not live, does not scale, or has a `quiet_at` later than the change (it takes no reply during a
   hand-over, and that beat lists the pages it still holds), and (c) `SETTLE_SECONDS` (3 s) have passed since the change.
4. **Claim**: under the new N, never a page that another live share or the send pool lists as `held`.

Why no page is ever claimed by two processes:
- before a share adopts, it claims nothing; it adopts only after every other live share has stopped claiming under the
  old N for good (`ready` is set only after the share stopped claiming, and it claims again only in the new generation);
  so at any moment all claiming shares use the same N, and each page has one owner among them;
- the only replies of the old layout still out are listed as `held` in the beat written in the same `Cache::put` as
  `ready`, so the snapshot that shows the share ready also shows its held pages; held lists only shrink after that;
- the send pool stops taking replies while any live share is on another generation or holds pages; a share waits for its
  `quiet_at` (written after it saw the hand-over, with its held pages), so pages it took for a dead share are excluded;
- the same rules apply when a share starts (hourly `--max-time`, a crash): a new process begins "ready", adopts no sooner
  than 3 s after its start and after the send pool's quiet beat, and excludes held pages;
- a hung share (beat stale over 10 s) is no longer counted; as in spec 384, its pages are then the send pool's.

Order and loss: a handed-back reply is pending again (never sent) and is claimed by its new share in id order; the claim
takes each customer's oldest open ticket only (unchanged), so a customer's replies are always in created order and a
page's replies are claimed in created order except that a customer's next reply waits for its previous one (as today:
another customer's later reply can pass it). Every reply is called once: a called reply is never handed back.

**The pause.** Pages without a reply out wait for the change to be seen, `max(3 s settle, the drain)`, and the next beat
read (≤ 1 s): in C.1 every share was on the new generation **6.0 s** after the change (with calls held past the 5 s
drain). Worst case about 5 s drain + 1 s detection + 1 s beat read + the ticks in between, under 10 s. Pages with a call
still out after the drain wait for that call's answer (at most its timeout: 10 s gateway, 15 s Botcake), those pages only.
A share that is still waiting after 10 s logs one warning (`botcake:reply-pool: share K still waits for the other shares
to take generation G after 10 s`).

**In-flight limits during a change.** The new N's limit (e.g. ceil(100/12) = 9) counts what a share already holds, so
it never adds beyond it; but replies held from the old layout (only those out past the 5 s drain) can sit beside the
new shares' claims for a few seconds, so the sum in flight can briefly exceed the pool-wide total by those held replies.

## Other decisions the spec left open
1. **"No live pool with another N" (start).** Flag on: a share refuses beside any live reply pool that does not scale (no
   `auto` in its beat) or scales with another floor or ceiling; within the auto scale the shares agree on N through the
   generation (above). Flag off: the 384 rule, plus a refusal beside a live pool that scales.
2. **p90 is in whole seconds.** `created_at` and `claimed_at` are `TIMESTAMP(0)`, so each wait is a whole number of
   seconds. Up: p90 > 2 s means more than 10% of replies waited 3 s or more on the clock. Down: p90 < 0.5 s means p90 =
   0, i.e. at least 90% of replies claimed in the clock second they were created; a reply with a true wait of w < 1 s
   crosses a second boundary with probability ≈ w, so this holds only when the mean wait is ≲ 0.1 s. After 384 production
   averages 0.13 s, so with the default the pools may not scale down by themselves (the safe direction: more senders,
   never fewer than the floor). If they should, set `BOTCAKE_REPLY_POOLS_DOWN_P90=1.5` (p90 ≤ 1 s on the clock) — a
   decision for the owner; I kept the spec's default.
3. **Database time per reply** = the shares' busy time (claim + lanes + answers of every tick, the time the slow-tick line
   splits) per answer handled, summed over the shares, between this run and the last (each share's beat carries the
   running totals; a restarted share counts from its start). The calls are asynchronous, so on production this is
   database (and queue) time. When there is no sample (first run, or no answers), the fallback is the per-reply call time
   claimed → done from the same tickets (whole seconds). The log says `db … ms/reply` or `call … ms/reply`.
4. **"Did not help"** (checked at the first run 10 minutes or more after an increase): not better = neither p90 nor the
   waiting count is lower than at the increase; rose = more than 1.1 × the value at the increase, comparing like with like
   (db with db, else call with call; neither known: no step back). Then one step back (never below the floor), increases
   held 60 minutes, one warning and no info line. If it helped or the time did not rise, nothing happens and normal rules
   apply.
5. **Waiting** = pending priority-0 replies created more than 5 s ago and still before their deadline, counted up to 1,000
   ("over 1000"). It includes a customer's next reply waiting for the previous one (a small overcount).
6. **An increase needs the shares**: up only when shares 0..new N-1 all beat; otherwise no change and one warning at most
   every 10 minutes (`reply pools: 8 -> 12 wanted, but shares 8, 9 are not running`), e.g. supervisor numprocs below the
   ceiling. No change either while a hand-over is still going on.
7. **Streaks**: two hot runs in a row means two runs at most 3 minutes apart; a longer gap restarts the streaks. After a
   step down the quiet window starts again (the next step down after another 30 quiet minutes). An empty window (no
   replies) counts as quiet.
8. **Where things are kept**: the number and the controller's state in the default cache with no expiry (`Cache::forever`);
   if the cache is cleared, the number is the floor, generation 0, and the shares hand over to it (safe).
9. **The schedule entry** exists only with the flag on (`schedule:list` and spec 368c's schedule pin unchanged when off).
10. **Cost of the flag**: every share and the send pool read the number and the 33 beat keys once a second (one
    `Cache::many`); the send pool beats once a second while quiet. Nothing of this runs with the flag off.

## Tests
New: `tests/Feature/Chatblast/ReplyPoolAutoScaleTest.php`, 11 tests (`test_S_387_*`), spec 384's harness moved into a
trait (`ReplyPoolHarness`, with one shared call log); fixtures `tests/Feature/Chatblast/fixtures/387-flag-off-{4,1}-pools.json`.

| Case | What it shows |
|---|---|
| S-387.A.1 | Flag off, 4 pools and 1: shares, send pool fallback, a restart, the sweep and the command: every SQL statement and every cache hit/miss/write/forget key equal the fixtures recorded on `af861555` (653 and 328 lines). |
| S-387.A.2 | Flag on, nothing stored: N 8, gen 0; no claim before the settle and the send pool's quiet beat; then 0..7 claim their pages (13 each), 8..15 standby, the send pool takes nothing. |
| S-387.B.1 | p90 3 s: 1 of 2, then 8 → 12, gen 1, one info line `reply pools: 8 -> 12 (p90 3.0 s, waiting 0, db 85 ms/reply)`; 51 waiting twice: 8 → 12. |
| S-387.B.2 | At 16: no change. After a change: no change for minutes 1..9, 12 → 16 at 10. |
| S-387.B.3 | Quiet 0..29 min: no change; 30: 12 → 8; another hour: stays 8; a non-quiet run ends the window. |
| S-387.B.4 | 85 → 120 ms/reply, wait not better: 12 → 8 at +10 min with the warning; held 60 min; then 8 → 12. An increase that helped is kept. |
| S-387.C.1 | 8 → 12 with calls out on every page (see the slice): no page with two holders after any tick, held pages, hand-backs, 6.0 s, order, once each. |
| S-387.C.2 | Refused beside the fixed layout: waits every 5 s, leaves at `--max-time` with 0; other refusals; `--shard=16`: exit 1 after 10 s. |
| S-387.C.3 | Send pool: dead share below N only, never standby, nothing during the hand-over, `held` in its beat. |
| S-387.D.1 | `--dry-run` writes no cache key; `--status` lines (on, off, handing over). |
| S-387.D.2 | The three reads' bounds and LIMITs (SQLite), and compiled for MySQL: `MAX_EXECUTION_TIME(≤15000)`, `use index`. |

**Mutations checked** (each reverted): no held-page exclusion → C.1 fails (two holders); no barrier (`othersReady`
always true) → C.1 fails; no hand-back → C.1 fails; the send pool taking replies during a hand-over → C.3 fails; the share
not waiting for the send pool's quiet beat → A.2 fails.

Existing tests, unchanged and green on the final code: `ReplyPoolShardsTest` (11), `GatewaySendStallsTest` (14),
`BotcakeAsyncSendTest` (25; 2 PHPUnit doc-comment deprecations, also on main), `BotPoolsCompanyTest` (12).

## D.2: the controller's reads on MySQL
MySQL 8.0.42 (a throwaway local server), the production table definition with its indexes, **2,000,000 rows** over two
days (~11.6/s, 70% priority-0 replies), ANALYZE TABLE, "now" = the newest row. The SQL as the code compiles it:

1. The window: `select /*+ MAX_EXECUTION_TIME(15000) */ id, created_at, claimed_at, done_at from botcake_send_requests use
   index (botcake_send_requests_created_at_index) where created_at >= ? and created_at <= ? and priority = 0 and kind =
   'chatbot' order by created_at desc, id desc limit 20000`
   - EXPLAIN: `range`, key `botcake_send_requests_created_at_index`, rows 3484, `Using index condition; Using where;
     Backward index scan` (no filesort);
   - EXPLAIN ANALYZE: index range scan (reverse) over 5 minutes, 3,484 rows read, 2,437 kept, **5.7 ms**.
2. The floor id: `select /*+ MAX_EXECUTION_TIME(…) */ id from botcake_send_requests use index (…created_at_index) where
   created_at >= ? order by created_at asc, id asc limit 1`
   - `range`, `Using where; Using index` (covering); 1 row read, **0.2 ms**.
3. Waiting: `select /*+ MAX_EXECUTION_TIME(…) */ id from botcake_send_requests use index
   (botcake_send_requests_status_priority_id_index) where status = 'pending' and priority = 0 and id >= ? and created_at
   <= ? and deadline_at > ? order by id asc limit 1001`
   - `range` on (status, priority, id ≥ floor), rows 140, `Using index condition; Using where`; **0.3 ms**.

Every read: an index range with a time or id bound, a LIMIT, and the hint with the run's time left (15 s for the whole
run, `SweepLimit`; on a timeout the run logs one warning and decides nothing). At a peak of 80 replies/s the window is
24,000 rows: still one reverse range scan of at most 20,000 rows (newest first), tens of milliseconds.

## Full suite
`bash /c/tools/likha-prun.sh` (404 units in parallel), on `970cdefb` (the final code; this commit only adds docs):
**10,681 tests**; 4 units red, all known or not 387's:
- `tests/Feature/ExampleTest.php` and `ItemTableFitScriptTest` (in `tests/Feature/Item`): known, also on main;
- `AstraReplayCommandTest::test_S_31_3_…` (in `tests/Feature/NightRun`): known parallel-only (another unit wrote
  `laravel.log` meanwhile); alone: OK (19 tests, 505 assertions);
- `AdsDataHealthAfterUploadTest::test_S_253_2_…` (in `tests/Feature/MetaAds`): "Permission denied" opening a fake-disk
  `t.xlsx` while another parallel unit held it (Windows file lock); alone: OK (4 tests, 18 assertions).
`SharedPagesBasePinTest` passed this time.

An earlier run (on `9895c638`, before the last two fixes) also showed `BackgroundPerCompanyTest`: the 368c pin of the
one-company `schedule:list` saw the new entry even with the flag off (`->when()` hides a run, not the listing). Fixed in
`970cdefb` (the entry is registered only with the flag on); it passes in the final run.

## Release steps (write-up only; nothing was run)
Through the deployer, with the owner's go for each step. Server: the AWS server(s) running the `botcake-reply` program
(spec 384: `incepxion-botcake-reply`, 8 shares, `BOTCAKE_REPLY_POOLS=8`). Same values on both sites if each runs its own
pools (`sudo supervisorctl status | grep botcake`). There is no config cache on the server: never run `config:cache`.

**Step 1: deploy with the flag off** (nothing changes). Normal deploy of both sites, then restart the pools so they run
the new code: `sudo supervisorctl restart incepxion-botcake-reply: incepxion-botcake-send`. Check:
- `sudo supervisorctl status | grep botcake`: 8 reply shares and the send pool RUNNING;
- `php artisan botcake:reply-pool-scale --status` → `reply pools: auto scale off, 8 (BOTCAKE_REPLY_POOLS); shards live 8, standby 0`;
- `php artisan schedule:list | grep reply-pool-scale` → nothing (no entry while off);
- bot replies still go out (priority-0 rows reaching `done` within seconds).

**Step 2: switch on.**
1. Back up the program: `sudo cp /etc/supervisor/conf.d/incepxion-botcake-reply.conf /root/incepxion-botcake-reply.conf.bak-387`.
2. Edit it: `numprocs=8` → `numprocs=16` only (keep `--shard=%(process_num)s`, `numprocs_start=0`, `process_name`,
   `stopwaitsecs=70`, user, directory, log).
3. `.env` (as the app user): add `BOTCAKE_REPLY_POOLS_AUTO=true` and `BOTCAKE_REPLY_POOLS_MAX=16`; keep
   `BOTCAKE_REPLY_POOLS=8`. Check: `php artisan tinker --execute="dump(config('services.botcake.reply_pools_auto'), App\Services\Chatbot\ReplyPoolScale::ceiling());"` → `true`, `16`.
4. `sudo supervisorctl restart incepxion-botcake-send` **first**: it reads the flag, and beside the 8 shares of the fixed
   layout it takes no reply at all (they are not on a generation: "handing over"); its beat says so (`quiet_at`).
5. `sudo supervisorctl reread` → `incepxion-botcake-reply: changed`; `sudo supervisorctl update incepxion-botcake-reply`:
   supervisor stops the 8 (each drains its calls, ≤ 65 s, claiming nothing new), then starts 16. Each new share adopts
   generation 0 (N 8) 3 s after its start and after the send pool's quiet beat. Replies wait from the moment the 8 stop
   claiming until the new shares adopt (the drain, the boot, 3 s), as in the 384 switch. In this order the send pool never
   holds a reply the new shares could also claim.

Check after 2 minutes:
- `sudo supervisorctl status incepxion-botcake-reply:` → 16 × RUNNING, uptime growing (not restarting every few seconds);
- the program log: 16 lines `botcake:reply-pool started (share K, auto scale 8 to 16, now 8[, standing by]).`, 8 of them
  "standing by"; no repeating "trying again every 5 s";
- `php artisan botcake:reply-pool-scale --status` → `reply pools: auto scale on, now 8 (floor 8, ceiling 16), generation 0, never changed; shards live 8, standby 8` (no "still handing over");
- `php artisan botcake:reply-pool-scale --dry-run` → the signals, `now 8 (floor 8, ceiling 16, generation 0)`, `decision: no change (…) [dry run: nothing written]`;
- `php artisan schedule:list | grep reply-pool-scale` → every minute;
- `storage/logs/laravel.log`: no `still waits for the other shares` warning.

What to watch afterwards: `reply pools: 8 -> 12 (…)` info lines and `the increase did not help` warnings; the slow tick
lines (`shard`, `pools`); the slow query log in the busy hour; `--status` now and then (no shares stuck "handing over").

**The way back** (any time):
1. Remove `BOTCAKE_REPLY_POOLS_AUTO=true` and `BOTCAKE_REPLY_POOLS_MAX=16` from `.env`.
2. `sudo cp /root/incepxion-botcake-reply.conf.bak-387 /etc/supervisor/conf.d/incepxion-botcake-reply.conf`, then
   `sudo supervisorctl reread && sudo supervisorctl update incepxion-botcake-reply`: supervisor stops the 16 and starts
   the 8 shares of spec 384. The send pool, still on the flag, takes no reply beside them meanwhile.
3. Then `sudo supervisorctl restart incepxion-botcake-send` (back to spec 384's fallback).
4. Same checks as step 1 (`--status` says "auto scale off, 8 …; shards live 8, standby 0").

In-flight replies on the way back (and on every stop): a stopping share claims nothing new and keeps sending what it
holds (its lanes still issue the replies it claimed) until it holds nothing, up to 65 s; it keeps beating meanwhile, so no
other process takes its pages. Anything still held when it exits is taken back by the next start: not called yet →
pending again and sent once by its new owner; called with no answer → recorded "did not answer" and the run goes on
(never sent twice), as spec 384. The 8 fixed-layout shares refuse to start while any auto share still beats and retry
(10 s, as spec 384); supervisor stops all 16 before it starts the 8, so normally they start at once. The cache keys
`botcake-reply-pool:scale` and `…-state` stay but are not read with the flag off (`php artisan cache:forget` both to tidy).
