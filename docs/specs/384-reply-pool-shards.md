# Spec 384: the bot's reply sender scales out: several reply pools, each with its own share of the pages

**Shape:** change · **Weight:** bounded to medium · **Risk tier:** high (the live send path of every bot reply for two companies; a mistake can double-send, reorder or stop replies)

## Why

All bot replies of the server (both companies, Likha and Incepxion) go through one process, `botcake:reply-pool` (`BotcakeReplyPool`, a `BotcakeSendPool` with `onlyReplies()`). Spec 383 keeps its curl transfers moving during long ticks and caps the work per tick, and measured roughly 120–250 replies/s as the estimated ceiling of one process on production MySQL (peak today about 8/s). The owner wants the sender to scale out so that adding pages or companies never again hits a one-process limit.

The sequence sender already does this: `chatbot:sequence-pool --shard=N` (`RunSequenceSendPool`, `SequenceSendPool`, spec 301), with supervisor `numprocs=8` and `--shard=%(process_num)s`. Each shard owns a fixed share of the pages. Follow that pattern.

## Design (decided)

1. **Shards by page.** `botcake:reply-pool` gets `{--shard=0}`. The number of reply pools is a setting, `services.botcake.reply_pools` (env `BOTCAKE_REPLY_POOLS`, **default 1**). A shard claims only the replies of the pages it owns, using the same page-to-shard rule as the sequence pool (reuse its helper if there is one; one rule for both). All sends of one page stay in one process, so per-page order, `rate_per_page`, lane timing and the per-page gateway limit behave exactly as today.
2. **Heartbeat per shard.** Each shard has its own heartbeat key (`TicketPool::ownBeatKey`, as the sequence pool does). A second process with the same shard refuses to start, as now. `botcake:send-pool` takes replies only for the pages whose reply shard looks dead (stale heartbeat), the same fallback it has today for the single reply pool, now per shard. With `reply_pools=1` everything behaves exactly as at df73b90f.
3. **Total limits unchanged.** The total in-flight limits across all shards stay what one pool has now: each shard gets `ceil(total / reply_pools)` of `send_concurrency`, `GATEWAY_POOL_IN_FLIGHT` and any other pool-wide in-flight limit. Per-page limits are unchanged. The owner's servers (Forbeast, Botcake) never see more concurrent calls than today.
4. **Company handling unchanged** (`takeCompany` / `asTicket`, spec 368c). A shard serves pages of every company.
5. **Release plan (write it, do not run it):** deploy the code with `BOTCAKE_REPLY_POOLS` unset (no change in behaviour); then on the server set `BOTCAKE_REPLY_POOLS=8`, change the supervisor program `incepxion-botcake-reply` to `--shard=%(process_num)s` with `numprocs=8`, `numprocs_start=0`, `process_name=%(program_name)s_%(process_num)02d`, and reread/update. Write the exact steps, the check after each, and the way back (set it to 1 and numprocs=1) in the result. Note the old frozen Likha server has its own `likha-botcake-reply` program; it stays stopped and untouched.
6. Out of scope: chatblast claims in `botcake:send-pool`, the sequence pools, the chatbot AI pool, timeouts, retries, Forbeast, Cloudflare, any automatic start or stop of processes.

## Stories (add a slice 384 to `qa/stories.md`; each case a test named after its id)

- S-384.A Shares.
  - A.1 With `reply_pools=4`, each shard claims only replies of its own pages; together they claim every reply exactly once (a backlog over many pages, all shards ticked).
  - A.2 All replies of one page are claimed and sent by one shard, in order.
  - A.3 The page-to-shard rule is the same as the sequence pool's.
  - A.4 With the setting absent or 1, `--shard=0` behaves exactly as before (existing reply-pool tests unchanged and green).
- S-384.B Fallback.
  - B.1 When shard 2's heartbeat is stale, `botcake:send-pool` takes the replies of shard 2's pages only; the other shards' pages are not taken by it.
  - B.2 A second process with the same shard refuses to start; a different shard starts.
  - B.3 A shard number outside 0..reply_pools-1 refuses to start with a clear message.
- S-384.C Limits.
  - C.1 With `reply_pools=4`, each shard's in-flight limits are ceil(total/4); per-page limits unchanged.
  - C.2 Under a backlog spread over all shards, the sum of in-flight calls never exceeds today's total.
- S-384.D Scale (measured, in the result).
  - D.1 Using spec 383's tests' harness, measure replies/s for 1 and 4 shards on the same backlog and report both.

## Constraints

- Read specs 301, 361, 368c and 383 in `docs/specs/` with their results, and the existing reply-pool, send-pool and sequence-pool tests; reuse their fakes.
- Full suite: about 7 minutes through `C:\tools\likha-prun.sh` (read it first; paratest doesn't work here). Done-when: the new tests pass; the full suite adds no new failures compared with df73b90f (3 known failures on main; tests sharing a log or upload file can fail in parallel and pass alone); the result file is committed.
- No migrations. No `.env` changes; settings only through `config/services.php` with defaults. No supervisor files in the repo unless the repo already keeps them (then update them to match the release plan).
- Budget: medium job; 2 attempts per failing step. If the design proves wrong in the code, stop and write it in the result instead of guessing.
