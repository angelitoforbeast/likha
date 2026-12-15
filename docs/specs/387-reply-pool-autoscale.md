# 387 Reply pool auto-scale: add reply senders when replies wait, remove them when quiet

## Why
Spec 384 split the Botcake reply pool into N shards (`botcake:reply-pool --shard=K`, a shard owns pages where page_id % N = K, N from `services.botcake.reply_pools` / env `BOTCAKE_REPLY_POOLS`). Production runs a fixed N = 8 (supervisor numprocs 8). After the switch, priority-0 replies went created→claimed 1.8 s → 0.13 s. The owner wants the count to grow by itself when load grows ("dapat sobrang dami kayanin"), and to never break anything. The server (8 vCPU, ~20% CPU used, 8 GB free) has room: the 8 shards use ~16% CPU together, ~95 MB each. The limit seen in production was database work per reply (~40–150 ms per row), so more shards help only up to a point; the controller must notice when an increase does not help.

## Read first
- docs/specs/384-reply-pool-shards.md and .result.md, docs/specs/383-*.md (send pool, TicketPool::drive, slow-tick log)
- app/Services/Chatbot/BotcakeReplyPool.php (pools(), shardOf, beatKey, aliveShard, deadShards, liveOwners, start() refusing a mixed N, recover(), sweep on shard 0, share() = ceil(total/N), beatInfo)
- app/Services/Chatbot/BotcakeSendPool.php (takes replies only for dead shards), TicketPool.php, BotcakeSendQueue.php, SequenceSendPool::part
- the botcake:reply-pool command, config/services.php (botcake section), app/Console/Kernel.php or routes/console.php (scheduler)
- tests ReplyPoolShardsTest, GatewaySendStallsTest

## Decisions already made (don't reopen unless something is actually broken)
| Decision | Why |
|---|---|
| Off by default: new env `BOTCAKE_REPLY_POOLS_AUTO` (false). Off = exactly today's 384 behaviour, byte for byte in queries and keys. | Release first, switch on as its own step with a way back. |
| Floor = `BOTCAKE_REPLY_POOLS` (8 in production). Ceiling = new env `BOTCAKE_REPLY_POOLS_MAX` (default = floor; production will set 16; never above MAX_POOLS 32). | Never fewer than today. |
| Supervisor runs the ceiling's number of processes (16). Shards with K ≥ current N stand by: they beat (marked standby), own no pages, claim nothing, and are not "dead" to the send pool. | No server config edits per change; supervisor stays static. |
| The current N lives in the shared cache (the same store the beats use), with a generation number. No migration. | Lean; beats already live there. |
| A scheduled command `botcake:reply-pool-scale` runs every minute (withoutOverlapping, one server), only when the flag is on. It decides and writes the new N; it never restarts processes itself. | Scheduler already runs on the server. |
| Step size 4 (8→12→16 and back), at most one change per 10 minutes. Up when replies wait; down only after 30 quiet minutes. | Avoid flapping. |
| A change must never let two processes own one page, never reorder the replies of one page, and must not lose or double-send a reply. The pause in reply sending during a change must be ≤ 10 s. | The owner's condition: nothing may break. |
| If an increase does not help (after 10 minutes the wait signal is not better while database time per reply rose), go back down one step and hold increases for 60 minutes; log it. | The limit may be the database, not the senders. |

## What to build
1. Current-N store: read/write helpers (current N, generation, last change time, last reason). Flag off → pools() as today from config. Flag on → current N clamped to [floor, ceiling]; missing value = floor.
2. Shard processes: on each tick a shard compares the generation it started with to the stored one. On a change, the safe hand-over you design (suggested: every shard stops claiming, finishes or hands back its in-flight replies within a bounded wait, marks its beat with the generation it is ready for; then all adopt the new N and resume — or exit cleanly and let supervisor restart them, as long as start() never makes supervisor give up (a refused start must wait and retry inside the process, never crash-loop to FATAL)). start()'s "no live pool with another N" rule must keep holding. Per-shard limits = ceil(total / current N). Standby shards beat as standby.
3. Send pool: "dead shards" = shards < current N with a stale beat; standby shards are never dead; nothing else changes for it.
4. Controller `botcake:reply-pool-scale` (+ `--dry-run` printing the numbers and the decision, writing nothing): signals from the last 5 minutes of reply tickets (priority-0 bot replies): p90 created→claimed seconds and the count waiting unclaimed for over 5 s; plus database time per reply from the slow-tick data if available (else per-reply call time). Defaults: up when p90 > 2 s or waiting > 50 on two consecutive runs; down when p90 < 0.5 s and waiting = 0 for 30 consecutive minutes. Thresholds in config with these defaults. Every query bounded (an id or time bound that uses an existing index, LIMIT, and `MAX_EXECUTION_TIME` 15 s); the run must take well under a second on a table with millions of rows — show the EXPLAIN in the result.
5. Logging: one info line per change: `reply pools: 8 -> 12 (p90 3.1 s, waiting 140, db 85 ms/reply)`; a warning line for the "did not help, stepping back" case. No secrets, no message text.
6. A one-line status: `botcake:reply-pool-scale --status` prints current N, floor, ceiling, generation, last change and reason, and how many shards beat live/standby.

## Stories (cases become tests)
- S-387.A.1 Flag off: pools() and every reply-pool/send-pool query and cache key are exactly as on af861555 (existing ReplyPoolShardsTest and GatewaySendStallsTest pass unchanged).
- S-387.A.2 Flag on, no stored N: N = floor; shards ≥ floor stand by and claim nothing.
- S-387.B.1 Replies waiting (p90 3 s twice in a row) → N 8 → 12; generation +1; one log line.
- S-387.B.2 Already at ceiling → no change. Within 10 minutes of the last change → no change.
- S-387.B.3 Quiet 30 minutes → 12 → 8; quiet 29 minutes → no change. Never below floor.
- S-387.B.4 Increase did not help and db time per reply rose → back one step, increases held 60 minutes, warning logged.
- S-387.C.1 During a change from 8 to 12 with replies in flight on many pages: no page's replies are claimed by two processes at once, replies of one page are sent in created order, none lost, none sent twice (simulate with the existing fake gateway/clock helpers).
- S-387.C.2 A shard that refuses to start because others still run the old N waits and retries; it never exits in a way that would make supervisor mark it FATAL.
- S-387.C.3 Send pool takes the replies of a dead shard < N, never of a standby shard.
- S-387.D.1 `--dry-run` writes nothing; `--status` prints the fields.
- S-387.D.2 The controller's queries are bounded (assert the SQL has the bound and LIMIT) and use an index (result shows EXPLAIN on MySQL if you can, else explain why it's safe).

## Done when
- The stories above have passing tests; existing reply/send pool tests pass unchanged.
- Full suite adds no new failures versus the known list.
- Result file lists the release steps: deploy with the flag off (nothing changes); then the switch-on step on the server: back up the supervisor conf, set numprocs to the ceiling (16), add `BOTCAKE_REPLY_POOLS_AUTO=true` and `BOTCAKE_REPLY_POOLS_MAX=16` to .env (note: there is NO config cache on this server; never run config:cache), reread/update supervisor, check 16 processes RUNNING with 8 live + 8 standby, run `--status` and `--dry-run`. And the way back (flag off line removed, supervisor conf restored, reread/update), with what happens to in-flight replies.

## Out of scope
Server auto-scaling, the sequence send pool, changing the gateway or the database, any new page or table.

## Threat model and risk
No new input from users or the web; the controller reads ticket timing only. Risk tier: high (live sending path for both companies). Flag off by default.
