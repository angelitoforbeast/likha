# 384 result: several reply pools, each with its own share of the pages

Branch `feat/384-reply-pool-shards`, from `df73b90f` (spec 383, built and tested, not released). Not pushed, merged or
deployed. No migration, no `.env` change, no new program in the repo.

Commits, oldest first:
- `9e3d2df7`: the spec;
- `a5b65d3e`: the code, the tests, the supervisor template comment, slice 384 in `qa/stories.md`;
- this result file.

**Release order:** 383 is not live on this branch's base in the sense that 384 sits on top of it. Release 383 first or
together; 384 adds nothing to 383's behaviour while `BOTCAKE_REPLY_POOLS` is unset.

## What changed
- **Setting.** `services.botcake.reply_pools` (`BOTCAKE_REPLY_POOLS`, default 1). Read once when a process starts (as
  every config value; `php artisan config:cache` and a restart to change it). A value outside 1..32 is 1.
- **`botcake:reply-pool --shard=K`** (`RunBotcakeReplyPool`, `BotcakeReplyPool`):
  - share K claims only the replies of pages with `page_id % N = K`. The rule is the sequence pool's own:
    `SequenceSendPool::part()` builds `[N, K]` and `BotcakeSendQueue::inPart()` writes it into the claim's candidate
    query. `BotcakeReplyPool::shardOf()` is the same rule in PHP (for tests and readers). N = 1: `part()` is null, no
    filter, the old SQL;
  - its own heartbeat: share 0 keeps the old key `botcake-reply-pool:beat` (so `BotcakeReplyPool::alive()` and N = 1 are
    unchanged), share K > 0 is `botcake-reply-pool:beat:K`. With N > 1 the beat also carries `pools` and `shard`;
  - `start()` refuses: a share outside 0..N-1; another live process of the same share (as before); any live reply pool
    with another number of pools (as `SequenceSendPool::start`), so an old and a new layout never run side by side;
  - the command prints `botcake:reply-pool --shard=K is outside the number of reply pools, N (services.botcake.reply_pools,
    BOTCAKE_REPLY_POOLS; shares 0 to N-1).` or `Another botcake:reply-pool is running for share K, or with another number
    of reply pools.`, waits 10 s (as before, so supervisor does not spin; now through `Sleep` so tests can fake it) and exits 1;
  - limits: `replyMax()` = ceil(`send_concurrency` / N), `gatewayCap()` = ceil(`gateway.pool_in_flight` / N). Per-page
    limits (`pool_per_page`, the Botcake lane tickets, `rate_per_page`) are untouched. `claim_per_tick` and
    `answers_per_pump` are per tick, not in-flight limits; each share keeps them whole;
  - the sweep (whole table) runs in share 0 only, as the sequence shares do; with N = 1 that is the one pool, as before;
  - the slow tick line carries `shard` and `pools` when N > 1.
- **`botcake:send-pool` fallback** (`BotcakeSendPool::replyFallback`), reading every share's beat at most once a second:
  - N = 1: exactly as before (reply pool alive: chatblast only; dead: both);
  - N > 1, no share dead: chatblast only; every share dead: every reply, as with the one pool dead;
  - some shares dead: the chatblast, plus the replies of the dead shares' pages only. The candidate query gets
    `(priority > 0 or page_id % N in (dead shares))` (`BotcakeSendQueue::inParts`);
  - while taking replies for d dead shares of N its reply limits are d × ceil(total / N) (never above the total), so the
    live shares plus the send pool never hold more than one pool did (S-384.C.2).
- **Recovery never takes what a live process holds (N > 1 only).** See "Not decided by the spec" #1.

With N = 1 the SQL of a reply pool and a send pool doing start (with a dead pool's ticket to recover), claims, calls,
answers and both sweep paths was recorded on `df73b90f` and on this branch: 85 queries, **identical**. The existing
`BotPoolsCompanyTest` SQL fixtures (send pool, one company) also pass unchanged.

## Does a shard pay for another share's rows? (coordinator's note)
No per-row work for another share's pages:
- the claim's candidates are filtered by `page_id % N = K` in SQL, so the claim UPDATE + SELECT, `take`, `owns`,
  `called`, the skip checks, the lanes and every answer are for its own pages only;
- recovery at start: its own pages only (`recover(..., part, repliesOnly)`);
- the sweep (expired tickets, stuck resumes, prune): share 0 only, not N times.

What each share still pays that grows with the others' backlog: the **candidates query** itself. Each share runs it
once per tick, and MySQL cannot use an index for `page_id % N`, so it walks the pending replies of the index
(`status, priority, id`) until it has `5 × claim_per_tick` of its own. With N = 8 that is 8 candidate queries per round
instead of 1, each reading up to ~8× the rows it keeps. While the backlog is small (it is drained in milliseconds) this
is cheap; under a backlog of thousands it is the first query to watch in the slow query log. A later fix, if needed: a
stored share column (or `page_id` range) with an index, which needs a migration (out of scope here).

## Tests
New: `tests/Feature/Chatblast/ReplyPoolShardsTest.php`, 11 tests, 400 assertions, spec 383's harness (gateway pages, a
fake handler whose promises we answer, the frozen clock), one handler per process so each call shows who sent it.
Pages 1001..1008: with 4 shares, 1004/1008 are share 0, 1001/1005 share 1, 1002/1006 share 2, 1003/1007 share 3.

| Case | What it shows |
|---|---|
| S-384.A.1 | 4 shares, 400 replies over 8 pages: each share claims only its pages (100 each), every reply claimed once (attempts 1) and called once; all answered: 400 done, 400 `sent` rows. |
| S-384.A.2 | Page 1006 with 30 customers plus one customer with two replies: only share 2 calls for 1006, in ticket order; the second reply of the customer waits for the first, then share 2 sends it. |
| S-384.A.3 | 2, 4 and 8 pools, page ids up to 17 digits: the reply share that claims a page's reply is the sequence share whose own query (`SequenceSendPool::part` + `inPart`) finds that page's sequence ticket; `shardOf` agrees. |
| S-384.A.4 | Setting absent, 0, -1, text, 33, empty: 1 pool. Share 0: old key and beat (no `pools`/`shard`), the whole limits, no `%` in the claim. Plus the existing tests (below) and the 85-query SQL comparison. |
| S-384.B.1 | All alive: the send pool takes no reply. Share 2's beat stale: it takes 1002 and 1006 (all 6), nothing else; live shares keep theirs. Share 2 back: nothing new for the send pool. Every share stale: it takes every reply. |
| S-384.B.2 | Share 1 running: a second share 1 refuses (pool and command); share 3 starts; a 2-pool or single pool refuses beside 4-pool shares; share 1 stopped: a new one starts. |
| S-384.B.3 | `--shard=4`, `7`, `-1` with 4 pools and `--shard=1` with 1: exit 1, the message above, a 10 s sleep (faked), nothing started. |
| S-384.B.4 (extra) | Share 1 dies with 2 calls out; its new process recovers only those (recorded failed, never re-sent), the other 6 calls untouched; a restarted send pool and the sweep with the send pool dead a minute take nothing a live share holds; the 6 finish normally. |
| S-384.C.1 | 4 shares: `send_concurrency` 100 → 25 (101 → 26; 8 → 2, checked on Botcake pages), `pool_in_flight` 40 → 10 each; `pool_per_page` 5 per page as before (share 1: 5 + 5 on its two pages). |
| S-384.C.2 | `pool_in_flight` 20, 240 replies on all shares, half the calls answered each round, share 2 dying mid-way and the send pool taking its pages: the sum in flight over all 5 processes reaches 20 and never exceeds it; each reply claimed once. |
| S-384.D.1 | The measurement below; asserts each reply done once and each share's own time < 0.6 × the single pool's. |

**Mutations checked** (each reverted): the share claiming every page fails A.1, A.2, A.3; the send pool taking every
reply when one share is dead fails B.1; the send pool's fallback not capped fails C.2; the old unscoped recovery in the
share, in the send pool, or in the sweep each fails B.4.

Existing tests run alone on the new code, all OK: `GatewaySendStallsTest` (14), `BotcakeAsyncSendTest` (25),
`BotPoolsCompanyTest` (12, including the SQL fixtures).

Full suite: see "Full suite" below.

## D.1: replies per second, 1 and 4 shares
Spec 383's measurement setup: SQLite in memory, a gateway that answers at once, no slowdown, 1,200 replies over 8
pages. A process's time is the sum of its ticks.

| | ticks' time | replies/s | queries per reply |
|---|---|---|---|
| 1 share | 1.78 s | **673** | 8.1 |
| 4 shares, run in turn in one PHP process | 1.92 s in all | 624 | 8.1 |
| 4 shares, each share's own time | 0.47 / 0.47 / 0.48 / 0.50 s | **~2,400** as 4 processes (1,200 / the slowest share) | 8.1 |

So one share costs the same per reply as the single pool (8.1 queries, the same work), and the work splits evenly: four
processes need a quarter of the time each. In one PHP process the four run one after another, so that number is flat by
construction; the 4-process figure is the projection from each share's own time, not a run of four real processes
(SQLite in memory cannot be shared by processes, and a file SQLite serializes writes, so it would measure SQLite).

**Production, from the coordinator (383 live since 14:14 Manila today):** reply-pool ticks of 1.9–4.7 s with 20
claimed and 20 answers each; the claim 0.66–1.5 s per 20 rows (~40–75 ms per row) and the answers 1–2.9 s per 20
(~50–150 ms per answer); `answers_waiting` 0 → 6 → 14 → 15 in 40 s. One reply pool carries only **~8–10 replies/s**,
near today's peak, not 383's estimated 120–250/s. Gateway no-answer failures are now 0.

What that means for sizing:
- the per-reply cost on production is ~100–200 ms of pool time, ~30–60× the 8 round trips 383 assumed. So it is not
  round trips; it is query time on the server (lock waits, large tables, the inserts' indexes) or the queue dispatch;
- sharding splits that per-reply work by N, so 8 shares give **~64–80 replies/s** if the slow part is per query and
  does not get slower with more processes in parallel. If it is contention on the same rows or index pages (for example
  every share's candidate query and claim UPDATE on the same hot part of `botcake_send_requests`), 8 shares give less.
  Measure after the switch (below) before counting on more;
- sharding is the relief now; the per-reply queries below are the lasting fix.

**The heaviest per-row and per-answer queries** (from the recorded SQL and the code; the production split by query is
not measured here — the slow query log of the reply hour will say which):

Per claimed reply (the "claim" and "lanes" part of the tick):
1. `UPDATE botcake_send_requests SET status='sending', claimed_by… WHERE id=? AND status='pending'`, then
   `SELECT * … WHERE id=?`: one round trip each per row (`claim()`), on the hottest rows of the table. Folding them into
   one UPDATE for all accepted rows plus one SELECT, as `claimSequence` already does (spec 305), is the cheapest win;
2. the candidates query (`NOT EXISTS` per candidate on `customer, status, id`), once per tick per share (see above);
3. `SELECT EXISTS … WHERE id=? AND status='sending' AND claimed_by=?` (`owns`) and
   `UPDATE … SET called_at … WHERE id=? … AND called_at IS NULL` (`called`): could be one conditional UPDATE;
4. two reads of `chatbot_customer_values` (`page_id, psid`: the bot-paused field and the reach check);
5. on a reply with a chat: `botcake_chats` find (`mismatch`).

Per answer (the "pump" part):
1. `UPDATE botcake_send_requests SET status='done', result=… WHERE id=? AND status='sending' AND claimed_by=?`;
2. `INSERT INTO chatbot_replies` (a large, much-indexed table: the likeliest slow insert);
3. on a gateway reply to a chat: `ForbeastWatch::answered`: `botcake_chats` find, a read of the customer's chats in a
   ±window by `page_id, psid, received_at`, and a transaction (update + delete) when a standby copy exists;
4. the resume (`ResumeChatbotSend::dispatch`) and on gateway replies the watcher (`GatewayAfterSend`, chatbot-high): two
   queue pushes per answer; if the queue connection is slow these are as heavy as a query;
5. on a failed Botcake send: `CustomerReach::note`, and the failover's reads.

## Not decided by the spec (my choices)
1. **Recovery is scoped when N > 1.** A pool's start (`recover`) takes back every `sending` ticket that is not its own,
   and the sweep (when `botcake:send-pool` has been dead 60 s) takes back every `sending` ticket. With 8 shares
   restarting every hour (`--max-time`) that would, every hour, fail the other shares' calls in flight as "did not
   answer" and resume their runs, while the calls were actually out: a double-send risk. So with N > 1:
   - a share takes back only the bot replies of its own pages, and never one held by a live process (the other
     shares, `botcake:send-pool`; "live" = beat in the last 60 s, `DEAD_POOL_SECONDS`), as the sequence shares do (spec 301);
   - `botcake:send-pool`'s start skips every live share's tickets;
   - the sweep's recovery skips every live share's tickets.

   With N = 1 all three are as before (the 85-query comparison). **That old behaviour has the same flaw today**, with
   one reply pool and one send pool: when `botcake:send-pool` restarts (every hour), it takes back the reply pool's
   in-flight replies (called ones are recorded failed "did not answer" and resumed while the call was out), and the
   reply pool's restart takes back the send pool's in-flight chatblast. Spec 361's result noted it. Fixing it for
   N = 1 is a one-line change (use the N > 1 path always), but the spec says N = 1 behaves exactly as at `df73b90f`, so
   I did not. **Decision for the owner:** apply the live-owner rule to N = 1 too (recommended), or leave it. Setting
   `BOTCAKE_REPLY_POOLS=8` already gets it.
2. **The send pool's reply limit during a fallback** is d × ceil(total / N) for d dead shares (C.2 needs it: without it
   the send pool would add up to the whole limit beside the live shares).
3. **Limits are rounded up**, as the spec says: with `send_concurrency` 100 and 8 shares each holds 13, 104 in all
   (4 above 100 at most, only if every share is full at once). `pool_in_flight` 100 → 13 each, 104 in all. If exact is
   wanted, choose totals divisible by N (e.g. 96 or 104).
4. **The setting is config only** (no `app_settings` row, unlike the sequence pools), and N is fixed for a process's
   life; no automatic stop when it changes (spec: no automatic start/stop). Valid 1..32 (`MAX_POOLS`), anything else 1.
5. **The sweep runs in share 0 only**; if share 0 is down, `botcake:send-pool` still sweeps (as it always has).
6. **Sleep through Laravel's `Sleep`** in the reply-pool command (same 10 s), so B.2/B.3 test the command without waiting.
7. **The supervisor file.** The repo keeps `deploy/supervisor/likha-botcake-reply.conf` (the old Likha server's program,
   which stays stopped and untouched), not the live `incepxion-botcake-reply`. I updated that file's comment ("numprocs
   MUST stay 1" was no longer true) and added the sharded program as a commented block; its live program is unchanged.
   I did not add an `incepxion-botcake-reply.conf`: I cannot see the live file (paths, log, user), and the release edits
   it in place below.

## Full suite
`likha-prun.sh`, 401 units, 12 at a time, on `a5b65d3e`: 10,642 tests, 7 units nonzero. **No new failure.**
- The 3 known ones on main: `ExampleTest`, `ItemTableFitScriptTest`, `SharedPagesBasePinTest` `/owner/private`.
- Parallel collisions, each OK when run alone:
  - `NightRun/AstraReplayCommandTest` S_31_3 (the shared `laravel.log`, as in 383): alone OK, 19 tests;
  - the ads upload file: `Company/368c/S4/AdPagesUploadTest` (alone OK, 16), `MetaAds/AdsDataHealthAfterUploadTest` (2 cases; alone OK, 4), `MetaAds/MetaAdsAdLinkTest` (alone OK, 24);
  - `SequencePoolThroughputTest::test_BP_2_H`, a wall-clock rate of the sequence pool under parallel load (also seen in 383; that code is not changed here): alone OK, 18.

## Release steps (write-up only; nothing was run)
Server: the AWS server that runs both companies (Incepxion's app at `/var/www/incepxion.pro`; supervisor program
`incepxion-botcake-reply`). Through the deployer, with the owner's go for each release. The old frozen Likha server's
`likha-botcake-reply` stays stopped and untouched.

**Step 1: deploy the code with `BOTCAKE_REPLY_POOLS` unset** (no change in behaviour). The normal deploy of both sites,
then restart the pools so they run the new code (they are long-running):
```
sudo supervisorctl restart incepxion-botcake-reply incepxion-botcake-send
```
(also the Likha app's send/reply programs if both sites run their own; check `sudo supervisorctl status | grep botcake`.)
Check:
- `sudo supervisorctl status | grep botcake`: RUNNING;
- `tail -n 5 /var/log/supervisor/incepxion-botcake-reply.log` (or the program's `stdout_logfile`): `botcake:reply-pool
  started, up to 100 bot replies at a time.` (no "share");
- `php artisan tinker --execute="dump(cache()->get('botcake-reply-pool:beat'));"`: `at` advancing, no `pools` key;
- bot replies still go out (priority-0 rows reaching `done` in `botcake_send_requests` within seconds).

**Step 2: switch to 8 shares.** Read the live program first: `sudo cat /etc/supervisor/conf.d/incepxion-botcake-reply.conf`.
1. Env: add `BOTCAKE_REPLY_POOLS=8` to the app's `.env`, then `php artisan config:cache` (as the app user).
   Check: `php artisan tinker --execute="dump(config('services.botcake.reply_pools'));"` → `8`.
2. Edit `/etc/supervisor/conf.d/incepxion-botcake-reply.conf`, in `[program:incepxion-botcake-reply]` only:
   - `command=… artisan botcake:reply-pool --shard=%(process_num)s --max-time=3600` (keep the existing php path and
     options, add `--shard=%(process_num)s`);
   - `numprocs=8`, `numprocs_start=0`, `process_name=%(program_name)s_%(process_num)02d`;
   - keep `stopwaitsecs=70`, `stopsignal=TERM`, user, directory and log as they are (one log file for all 8 is fine:
     each start line names its share).
3. `sudo supervisorctl reread` → `incepxion-botcake-reply: changed`.
4. `sudo supervisorctl update incepxion-botcake-reply`: stops the single process, then starts
   `incepxion-botcake-reply:incepxion-botcake-reply_00` … `_07`. While the single process drains its in-flight calls
   (usually seconds, at most 65 s) it claims nothing new and still beats, so `botcake:send-pool` does not take its
   replies either: new replies wait until it exits (the same pause as every hourly `--max-time` restart today). On exit
   it removes its beat, so the 8 shares start at once. If a share ever starts while a live pool with another number of
   pools beats, it refuses and retries every ~10 s until that one is gone.
5. `sudo supervisorctl restart incepxion-botcake-send` (it must read N = 8 to fall back per share).
Check after 2 minutes:
- `sudo supervisorctl status incepxion-botcake-reply:`: 8 × RUNNING, uptime growing (not restarting every 10 s);
- the log: 8 lines `botcake:reply-pool started (share K of 8), up to 13 bot replies at a time.`, K = 0..7, and no
  repeating "Another botcake:reply-pool is running" / "is outside";
- `php artisan tinker --execute="foreach (range(0,7) as \$k) dump(\$k, cache()->get(App\Services\Chatbot\BotcakeReplyPool::beatKey(\$k)));"`:
  each `at` fresh, `pools` 8, `shard` K, `ticks` > 0;
- `botcake_send_requests`, priority 0, last 10 minutes (bounded by id): `claimed_by` has 8 distinct owners and none is
  `botcake:send-pool`'s (its owner is in `cache()->get('botcake-send-pool:beat')`);
- no reply in `sending` older than a minute; claim-to-call and called-to-done back near today's values or better.

**The way back** (any time): remove `BOTCAKE_REPLY_POOLS` (or set it to 1), `php artisan config:cache`, put the
program back (`command` without `--shard`, `numprocs=1`, remove `numprocs_start` and use the old `process_name`), then
`sudo supervisorctl reread && sudo supervisorctl update incepxion-botcake-reply`, then
`sudo supervisorctl restart incepxion-botcake-send`. Same checks as step 1. Supervisor stops the 8 (each drains, at
most 65 s) before it starts the single one; new replies wait during that drain, as in step 2.4.

**Risks:**
- **N must match everywhere.** A process that read the old config (send pool not restarted, or `config:cache` not run)
  sees the wrong shares. The shares refuse to run beside a layout with another N, but the send pool with N = 1 beside 8
  shares only watches share 0: if another share dies, its pages wait until it is back (supervisor restarts it within
  seconds). Hence step 2.5.
- **During the switch** new replies wait while the old process drains (seconds usually, 65 s at most): it takes no new
  tickets and its fresh beat keeps the send pool off them. Do it outside the busiest minutes if a pause of up to a
  minute matters.
- **Database load.** 8 candidate queries per round instead of 1, and 8 processes doing per-reply work at once. On a
  server where one reply costs ~100–200 ms of query time, parallel processes may slow each query. Watch the slow query
  log and the slow tick lines in the first hour; the way back is one config change.
- **Rounding.** 8 × 13 = 104 in-flight replies at most against 100 today (see #3), only when every share is full.

## What to watch after the switch
- `send pool: slow tick` lines now carry `shard`/`pools`: `ms`, `claim_ms`, `pump_ms` per share should drop (each share
  has an eighth of the rows), and `answers_waiting` should stay near 0;
- per-reply time: if `claim_ms / claimed` and `pump_ms / answers` per share stay at today's 40–150 ms, the cost is per
  query and sharding scales; if they grow with 8 shares, it is contention, and the queries above are the next work;
- the slow query log in the reply hour: the candidates query (`not exists`, now with `page_id % 8 = K`), the claim
  UPDATE, the `chatbot_replies` insert, the `botcake_chats` reads of `ForbeastWatch::answered`;
- `botcake:send-pool` should claim no replies while all 8 beats are fresh (any reply it claims means a share was dead);
- `gateway send: no answer` stays at 0 (spec 383).
