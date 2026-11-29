# Result: spec 329 Order encode and Astra on workers that scale, switched off

**Status:** done, ready for the reviewer's check (switched off; nothing merged, released or switched on)
**Date:** 2026-11-30
**Branch:** `feat/329-encode-autoscale` (cut from b2f75ac1)

## Plan

1. **One switch, three values.** `queue.encode_scaling`, from env `ENCODE_SCALING`: `off` (default, and any unknown value), `standby` (the new workers run, new jobs still go to the database queue), `on` (new jobs go to Redis). `on` always comes with its workers in the same config. `standby` is for the check before switching on and for draining Redis when switching off. The 088 precedent (an env connection name, config/queue.php:20-21) can name any connection, including the chatbot's `redis` with its 400 s `retry_after`, and one on/off value can't keep the workers up while Redis drains (ruling 1).
2. **`app/Services/OrderEncode/EncodeScaling.php`** (new): reads the switch, checks the limits, builds the Horizon pools, and gives the four jobs their connection. The methods the config files call use no facades, so `config:cache` works.
3. **Queue connection `redis-encode`** (config/queue.php): the existing Redis server, `retry_after` 900, `after_commit` true. The four jobs keep their queue names, timeouts, tries and backoff.
4. **Four Horizon pools, one queue each**: `encode-live` and `astra-live` scale; `encode` and `astra` are fixed. They run in their **own Horizon master** (environment `order-encode`, started by `php artisan encode:horizon`), not in the chatbot's (Phase 1, item 5; ruling 2). The command refuses to start while the switch is `off`.
5. **Reruns** (Phase 1, item 1): test an overlapping second job and a rerun after the end first. Where the test is red, guard it in the job class, not in the encode or Astra logic.
6. **Readers** (Phase 1, item 4): BotHealth's encode queue and the `horizon:snapshot` schedule.
7. A new reference conf for the new master (`deploy/supervisor/likha-horizon-encode.conf`, not installed), the runbook, S-329 stories, targeted tests, the full suite, and a push.

Tests first: `tests/Feature/OrderEncode/EncodeScalingTest.php` (S-329.1, 2 and 4) and `EncodeScalingSafetyTest.php` (S-329.3).

## Phase 1 answers

Line numbers are for b2f75ac1. `OE/` is `app/Services/OrderEncode/`; `HZ/` is `vendor/laravel/horizon/src/` (v5.50.1).

### 1. Is it safe to run more than 2 encode jobs and more than 2 Astra jobs at once?

**Yes, with the design above. Nothing found relies on there being exactly 2 workers**: each guard below is a shared atomic lock, a conditional UPDATE or a unique key, and none of them counts workers. Two gaps already exist with 2 workers and can be closed in the job classes: an overlapping second job and a repeated job (the last two rows). The R5 duplicate check is also not atomic, at any number of workers (its row says what catches the rest).

| Shared resource | What protects it | Where |
|---|---|---|
| The customer (live orders that are not an upload) | Cache lock per page + PSID (or name), 660 s, longer than the 600 s job. The status is read again inside the lock. A waiting job holds its worker for up to 240 s, then throws `LockTimeoutException` and is retried after 60 s; after attempt 2 it goes to `Runner::fail`. This is a capacity cost, not a correctness one, and more live workers make it smaller. Upload orders (Encode order on an uploaded row) don't take this lock: two different rows of one customer may be encoded at the same time, as today | OE/Runner.php:22, 31-44, 47-56; config/order_encode.php:18; EncodeOrder.php:25-37 |
| The same macro_output row (encode, RunEncodeAstra, RunSpotAstra, night run, Upload update) | `RowLock` per row, 600 s. Encode waits up to 180 s, night 200 s, Upload 20 s; both live Astra jobs wait 0 s (busy). Every one of these writers is also a conditional "STATUS is blank" UPDATE | OE/RowLock.php:13-28; OE/Runner.php:79, 104; OE/FlowEncode.php:174; RunSpotAstra.php:48; RunNightAstraRow.php:136; OE/Upload.php:53; OE/LiveOrder.php:319-334; AstraEncoder.php:316-327 |
| Whether the locks are atomic | Redis and database cache locks both are. On Redis they live on the `default` connection (the noeviction instance), not with the evictable cache data. `array` would not work across processes. The code can't tell which store production uses: runbook check A3 | config/cache.php:18, 45-46, 77 |
| R5 duplicates: different customers, same phone | **Not atomic, with any number of workers.** The check reads macro_output and finished encodes, and the row is written later. There is no lock across customers, so two orders at the same moment can miss each other. More workers make that more likely. It isn't what stops a double parcel: the R5 hold is off by default (it only adds a note), and the Validate step counts phones across its whole scope. With the hold on, a missed pair is still left to Validate. Not changed (encode logic; ruling 5) | OE/Duplicates.php:27-82; OE/Runner.php:211-227; OE/Settings.php:82-85; MacroOutputController.php:643-657, 785 |
| Status changes on `order_encodes` | Each order is dispatched once, by the code that created it or (FlowEncode) after the in-flight check. A chatbot run and its resume hold the chatbot's customer lock. The encode job writes nothing to `input` after it dispatches Astra, so a faster Astra pickup can't be overwritten | OE/FlowHook.php:126-132, 168-169; OE/ImportShadow.php:107-113 (unique source key); OE/FlowEncode.php:56-67, 130-132; OE/AddressQuestion.php:36-38; ChatbotRunner.php:24, 37; OE/Runner.php:105-108 |
| Night run rows | Claim `queued -> running` with one conditional UPDATE; results are written only from `running`. The breaker counts with an atomic increment, so more bulk Astra workers would reach its 10 failures sooner. The bulk Astra pool therefore stays at today's 2 | RunNightAstraRow.php:56-64, 247-256; NightAstraRun.php:35-44, 405-427 |
| TeleSMS | One row per order (primary key + `insertOrIgnore`). `waiting -> queued` is a conditional UPDATE, so only one of encode, Astra and the backstop can release it. `send()` only sends from `queued` | OE/TelesmsOrders.php:217-289; 2026_11_28_100000_create_macro_output_telesms_table.php:21 |
| Forbeast | PUT by ref with a rising version; the job ignores an old version or any state but `queued`; nothing is queued when no column changed | OE/ForbeastOrders.php:107-137, 412-422; OE/LiveOrder.php:234-240 |
| Address question | Unique (sequence, page, psid), and a conditional restart | 2026_10_26_100000_create_chatbot_sequence_tables.php:58; ChatbotSequences.php:151-163 |
| Main item of the day (after a live create) | Delete + insert in one transaction. A deadlock would be reported and swallowed, and never fails the order. The chatbot workers already do this in parallel through Upload to macro | DailyPrimaryItemService.php:367-383; OE/LiveOrder.php:270-297, 432-444 |
| A dispatch before its row is committed | No dispatch of these jobs found inside a DB transaction (the night run dispatches after its transaction; Upload doesn't dispatch them). On the database queue, a job inserted in a transaction commits with it. Redis doesn't do that, so the new connection sets `after_commit` | NightAstraRun.php:272-337; OE/Upload.php:53, 90; config/queue.php:85 |
| Worker killed partway (out of memory, SIGKILL) | The job comes back after `retry_after`. Both locks expire first: 600 s (row) and 660 s (customer) are below 900 s (new) and 1900 s (database). A live order whose row id is saved uses that row again. A kill in the milliseconds between creating the row and saving its id makes the rerun find the customer's own row: if that row is PROCEED, the order is marked "second order not accepted", and it was not yet queued for Forbeast or TeleSMS. This is the same today and doesn't depend on the number of workers | OE/LiveOrder.php:38-66; OE/Runner.php:54-66 |
| **Two jobs for the same order at the same moment** | Live: the customer lock, then the status is read again (done once). **Upload, shadow and import have no lock**: both would call OpenAI, and an upload could queue Astra twice. Normal dispatch doesn't create two jobs, but a queue can deliver one again after a crash. Planned: one lock per order in `EncodeOrder` | OE/Runner.php:30-40, 93-109 |
| **A job delivered again after it finished** | EncodeOrder: `done` does nothing, and uploads run only from `queued`. **RunEncodeAstra and RunSpotAstra don't check whether their result is already saved.** A rerun could pay for Astra again (a `partial` row still has a blank STATUS), ask for the address again, or (`failed()` on RunEncodeAstra, tries 1) replace a good result with `failed`. The window is a kill, or a Redis crash, between the end of the job and its removal from the queue. Planned: the job does nothing once its result is saved | OE/Runner.php:30-33; RunEncodeAstra.php:30-40; RunSpotAstra.php:41-96 |

Not protected, at any number of workers: the browser's Astra Check and Fix take no row lock (MacroCheckerController.php:180-200).

### 2. OpenAI 429, 5xx or timeout

A failed call doesn't make the **EncodeOrder** job fail, so its 2 tries and 60 s backoff don't retry OpenAI. No step reads `Retry-After`, and there is no limit shared between workers.

| Step | Attempts and wait | After the last failure |
|---|---|---|
| `Gpt::extract` (address line when the strong model is not live; missing name, phone, province, city, barangay) | **1** per field, 60 s timeout by default (`OPENAI_TIMEOUT`), no wait. A 429 or 5xx returns an empty string; a timeout is caught | The field stays blank, the step says `EMPTY_RESPONSE` (with the body) or `ERR...`, and the encode goes on. A blank place or address line keeps the order from PROCEED. A blank name or phone alone isn't checked by this call. OE/Gpt.php:58-88; OE/Encoder.php:82-94, 270-279; config/services.php:70 |
| `Gpt::strictJson` (place fixes, verify, name/address) | **2 requests, one right after the other**: Responses, then chat completions with the same model; 60 s each, no wait | A failed place fix keeps the value already there. A failed verify sets `Full Address`, so the order is not PROCEED. A failed name/address step changes nothing. The order still ends `done`; if it isn't PROCEED, it goes on to Astra or staff. OE/Gpt.php:91-127; OE/Checker.php:293-301, 355-362, 411-418, 503-513, 608-618 |
| `AddressLineWriter` | **2 requests, one right after the other**, 120 s each, no wait. It repeats after any failure, including a 4xx or invalid JSON | **Live: yes, a failed call leaves a blank line and holds the order.** `accepted` is false, so ADDRESS is blank (on a re-encode, an ADDRESS staff didn't edit is cleared) and the order isn't PROCEED (R7, or the hold it already had). The checker code gets "Address Line", as if the customer had never given a street, so the bot may ask for it again. If that is the only code, **Astra is skipped too**. Only the `address_line_model` step (`FAILED`) and its error tell an API failure from a missing address. Nothing retries it later. Shadow: only recorded. An ADDRESS staff edited makes no call. OE/AddressLineWriter.php:23-25, 77-89, 112-135; OE/Encoder.php:186-203, 219-235; OE/LiveOrder.php:142, 159-162, 201; OE/FlowEncode.php:128, 146-152; OE/AddressQuestion.php:35 |
| Astra, one model round | **2 requests** for a 429, 5xx or connection error, with a fixed **1.2 s** wait; other 4xx are not retried, except the 400 that drops a parameter. 120 s each, up to 8 rounds, all inside the 540 s job | Nothing is written to the order (`failed`). AstraEncoder.php:33, 286-289, 595-602, 693-730 |
| ...in RunEncodeAstra (Encode order) | tries 1: no job retry | `astra.status = failed`; the row stays as the encode left it, held. The waiting flow continues and TeleSMS is released. OE/FlowEncode.php:155-168, 171-193 |
| ...in RunSpotAstra | Transient error: released for 65 s, up to 3 attempts in total. A credit or billing 429 is not retried | `failed`, then the address question and TeleSMS. RunSpotAstra.php:69-96, 99-106 |
| ...in the night run | Transient error: one more run after 65 s. Bad key or no credit: the run stops at once. 10 failures in a row can stop the run | The row is `failed` and its order isn't changed. RunNightAstraRow.php:183-212; NightAstraRun.php:405-427 |

**What this means for more workers:** more workers start more calls at the same moment. The encode steps have no wait between attempts, so one short 429 burst can use up every attempt. In live Address Line mode, each order hit this way becomes a blank address line, a hold, and possibly a question the customer already answered. The 429 count and the OpenAI limits must be part of the peak data before the limits are raised (runbook A8 and D; ruling 6).

### 3. Does a normal encode write to Google Sheets?

**No. Only the failure fallback writes.** `Runner::fail` adds one row, and only for a live order that is still `queued`, has no macro_output row, has a real sheet id, and wasn't already written to the sheet (OE/Runner.php:192-203). A normal encode may **read** the sheet's header row, cached for 5 minutes, but not for an Encode order step or an import (OE/Runner.php:230-240; ChatbotSheet.php:77-87). Uploads read nothing (OE/Runner.php:96). The flow's own Sheet step runs in the chatbot worker, not in these jobs (FlowEngine.php:647-659).

### 4. What reads or clears `jobs`, or shows these queues

| Where | With the switch on | Change? |
|---|---|---|
| BotHealth `queue()` (/chatbot/health), BotHealth.php:224-239 | It reads `encode` on `queue.default`, so it would show **0** while Redis has encode jobs | **Yes**: read the connection the jobs use. It still shows only `encode`, not `encode-live` or Astra, as today |
| `horizon:snapshot`, routes/console.php:270-272 | Runs only if the chatbot or chatblast is on Redis, so the new pools could have no metric snapshots | **Yes**: also when scaling isn't `off` |
| Queue Manager page and `data`, QueueManagerController.php:90-165 | Pending counts, classes and recent jobs come from `jobs` only, so Redis jobs don't show (as with the chatbot's). Failed jobs still show: both drivers write to `failed_jobs` (config/queue.php:127-131) | No |
| Queue Manager "Clear pending" and "Nuclear reset", and J&T Upload V2 "clear queue": they **TRUNCATE `jobs`** (QueueManagerController.php:203-230, 248-260; JntUploadV2Controller.php:171-183) | They delete waiting database jobs, **including leftover encode and Astra jobs during a switch-over**, but not Redis jobs. Today they delete every queued encode and Astra job | No: on Redis the jobs are safe from them. The runbook says not to use them during a switch-over |
| Queue Manager "Clear failed", and the two resets: TRUNCATE `failed_jobs` (QueueManagerController.php:234-245, 258; JntUploadV2Controller.php:183) | Same for both connections | No |
| Queue Manager "Restart workers" and Nuclear reset: `queue:restart` (QueueManagerController.php:188-200, 260) | Horizon's workers read it too: each stops after its current job and its supervisor starts it again | No |
| Active worker count (QueueManagerController.php:171-185) and System Monitor (SystemMonitorController.php:297-307) | They only look for `queue:work`, so Horizon's `horizon:work` processes aren't counted, as with the chatbot's | No |
| J&T Upload V2 page and queue-status counts (JntUploadV2Controller.php:80-81, 107-108) | Total of `jobs` only | No |
| J&T cancel and pipeline deletes (JntUploadV2Controller.php:145-150, 1172; JntV2PipelineController.php:83, 117) | They delete only their own classes or queue | No |
| BotcakeSyncAll.php:245-254, ForbeastWatch.php:828-848, BotcakeStressPage.php:178 | They read their own job or the chatbot queues only | No |
| Night run: "Waiting for the worker" and the sweep (NightRunSummary.php:25, 41; NightAstraRun.php:435-502) | They use the night run's own tables, not `jobs`, so they work on either connection. If a push fails after its `dispatched_at` is set (for example, Redis is down), that row isn't sent again and becomes "Not run: out of time" at the stop time; the next tick sends the rest | No |
| Horizon dashboard (/horizon, CEO) | Shows the new master and its four pools | No |

I found no watch command for these four queues or their workers (searched `app` and `routes` for the queue names, `supervisorctl`, `pgrep`, `horizon:status` and the Horizon repositories).

### 5. How Horizon handles releases, restarts and config changes

- **The config is read when a process starts.** The master provisions its pools once, at start (HZ/Console/HorizonCommand.php `handle()`; HZ/ProvisioningPlan.php `deploy()`). `config:cache` alone changes new web requests and new commands, but no process that is already running.
- **`horizon:terminate`** (part of the release steps in the 088 result) sends TERM to **every** master on the host. It also sets the `queue:restart` mark, so the database workers restart after their current job too (HZ/Console/TerminateCommand.php `handle()`).
- **A stopping master waits for all of its own pools**, up to the longest timeout of any active pool (HZ/MasterSupervisor.php `terminate()`; HZ/Supervisor.php `terminate()`; `fast_termination` is false in config/horizon.php). Supervisor starts a new master only after the old one exits, and pools that finish early are not started again meanwhile.
  **So in one shared master, the chatbot would have no workers after every release until the longest running encode or Astra job finished**: 18.8 s for an average Astra job, 39 s for the longest one measured, and about 10 minutes at the limit. Today it waits only for chatbot and chatblast jobs (up to 320 s at the limit). I treat that as unsafe for live customers, so encode and Astra get **their own master**. Each Horizon process names its master host + a random token (HZ/MasterSupervisor.php `name()`), so two masters can share one host, and each waits only for its own pools. The wait limit is the longest timeout across both masters, but the chatbot workers' own timeouts (300/320 s) still end their jobs first.
- **What remains:** on a release, the encode master also waits for its own jobs, so no new encode or Astra job starts until the longest running one finishes. Today the 2 + 2 workers restart one by one. Release outside peak and outside the night run (runbook C; ruling 3).
- **Scaling down** sends TERM, so the worker finishes its job first. Horizon force-stops a worker that is still running one pool timeout later (HZ/ProcessPool.php `stopTerminatingProcessesThatAreHanging()`). The pool timeouts are therefore 20 s longer than the job timeouts (620 and 560 s).
- **Can stopping Horizon kill a 600 s job?** With `supervisorctl stop` or `restart`, Supervisor sends SIGKILL to the program after `stopwaitsecs`. The existing conf has **330 s** (deploy/supervisor/likha-horizon.conf), which is too short if the new pools ran in that master. SIGKILL goes to the master only (no `killasgroup`), so its workers may still finish, but that isn't guaranteed (for example, if the Supervisor service itself is restarted). These jobs won't run in that master, so it stays at 330 s. The new program uses **650 s** (620 + 30). If the pools are ever moved into the existing master, set `stopwaitsecs=650` there first. `horizon:terminate` signals the master directly, so `stopwaitsecs` doesn't apply to it.
- **Horizon starts a pool at the average of its minimum and maximum** (HZ/Console/SupervisorCommand.php `start()`), then scales. From reading the scaler: it counts workers that are still stopping, so a new burst while long jobs are stopping can briefly run a pool above its maximum by up to `balanceMaxShift` (HZ/AutoScaler.php `scalePool()`; HZ/ProcessPool.php `scale()`). The test for 2.2 runs the real scaler to check this, and the table counts it.
- **To switch on or off**, after `config:cache`: the encode master, and every running process that can dispatch these jobs (the chatbot Horizon and its workers, the database workers, and the other long-running commands). Web requests read the new cached config at once, or after a PHP-FPM reload if OPcache doesn't check file times. `horizon:terminate` covers both masters and the database workers. Exact steps are in the runbook.

### 6. How a wait for the result ends

- **On time:** the end of the encode (OE/Runner.php:107), the end of Astra (OE/FlowEncode.php:166) or a failed encode (OE/Runner.php:176) calls `EncodeWait::wake(row)`, which settles that row's tickets. The result comes from `OrderVars::state` (the database), not from the queue, so either connection behaves the same. While Astra is queued the state is `running`, so the end of the encode doesn't end the wait early (OE/OrderVars.php:55-69).
- **Only once:** the ticket moves `encoding -> answered/failed` with a conditional UPDATE, and only the winner queues `ResumeChatbotAi` (OE/EncodeWait.php:157-161). The resume then claims `-> resumed` inside the customer lock (ChatbotRunner.php:236-241; ChatbotSequences.php:803 and 941 hold the same kind of claim for sequences). If a resume is lost, the sweep queues it again, and that claim still lets it run only once (ChatbotAiQueue.php:246-251).
- **Late:** the AI pool's sweep (about every 5 s) settles the ticket once its deadline passes (the step's max wait, 180 s by default): the flow leaves by "timeout", or "next" if timeout isn't connected. The encode carries on, but it can't end the same wait a second time (OE/EncodeWait.php:145-151; ChatbotAiQueue.php:244).
- **Ticket added after the job started:** Redis workers can take a job almost at once. If the encode finishes before the ticket is added, its `wake` finds nothing, and the sweep settles the ticket within about 5 s (OE/FlowEncode.php:64-76; OE/EncodeWait.php:60-84). The flow isn't lost.
- **Lost job, or a worker killed partway:** the wait ends at its deadline through the sweep. A killed EncodeOrder comes back after 900 s on Redis or 1900 s on the database, which is after the longest allowed wait (600 s) either way. Nothing dispatches a job again if it is lost completely. The order stays `queued`, `OrderVars` reads it as failed after 30 minutes, and the Encode order step can then encode the row again (OE/OrderVars.php:65-68). **A database job is stored in MySQL with the order. Redis writes its append-only file once a second, so a Redis crash can lose about the last second of pushes**, or bring back a job that had just finished (deploy/redis/likha-redis.conf, `appendfsync everysec`). It is the Redis the chatbot already uses; ruling 4.
- If the AI pool is down, a run doesn't start waiting (OE/EncodeWait.php:44-52). A wait that already started still ends when its job finishes; a late or lost one waits until the pool is back.

**Phase 1 conclusion:** the design is safe to build, with one ruling. A shared Horizon master would pause the chatbot on each release, and the spec doesn't require one, so encode and Astra get their own (ruling 2). The two rerun gaps are fixed in the job classes, so there is no reason to stop.

## What shipped

Commits: 9c722bea (spec and template), 61c60296 (Phase 1 and plan), f33ccf4f (red tests), f6b6afc7 (the code), c4a7b020 (the switch is off in the test suite), then this result and the stories.

- **`app/Services/OrderEncode/EncodeScaling.php`** (new): the switch, the limits with their defaults and ceilings, the four pools, and the connection for the four jobs.
- **`config/queue.php`**: `encode_scaling` (env `ENCODE_SCALING`: `off` by default, `standby`, `on`) and the `redis-encode` connection: the existing Redis server, `retry_after` 900, the chatbot's `block_for`, `after_commit` true. The `redis` and `database` connections are unchanged. While the switch is off, nothing uses `redis-encode`.
- **`config/horizon.php`**: in standby and on, an `order-encode` environment before `*`, with the four pools. Horizon merges its `defaults` into every environment, so chatbot and chatblast are set to 0 processes there. When off, the config is the same as before.
- **The four jobs**: each gets its connection from `EncodeScaling::connection()`. There is still only one way to dispatch each job.
- **Reruns (on and off)**: `EncodeOrder` holds one lock per order (660 s). If a second job for that order starts meanwhile, it ends without doing anything, and the first job keeps its own retry and `failed()`. `RunEncodeAstra` and `RunSpotAstra` do nothing once their result is saved, including in `failed()`. Runner, FlowEncode, Encoder, AddressLineWriter, AstraEncoder and all prompts are unchanged.
- **`php artisan encode:horizon`** (new command): starts Horizon with only the `order-encode` environment. When off, it starts nothing and exits with an error. Otherwise that name would match `*` and start a second set of chatbot workers.
- **Readers**: `/chatbot/health` reads `encode` on the connection the jobs use; `horizon:snapshot` also runs in standby and on.
- **`deploy/supervisor/likha-horizon-encode.conf`** (new, reference only, not installed): `encode:horizon`, 1 process, `stopwaitsecs` 650, no `stopasgroup` or `killasgroup`. Like the other reference files, it uses Likha's folder and program name; on Incepxion use that site's. No existing Supervisor file was changed.
- **`phpunit.xml`**: `ENCODE_SCALING=off`, so no test can push to Redis, whatever the machine's env says.

### The switch

| `ENCODE_SCALING` | New jobs go to | The four pools | For |
|---|---|---|---|
| `off`, not set, or any other value | database, as today | not in the config; `encode:horizon` refuses to start | today (the default) |
| `standby` | database, as today | run, with nothing to do or finishing what is on Redis | the check before `on`, and finishing Redis after it |
| `on` | `redis-encode` | run | scaling |

By config, `on` always comes with a pool for every queue. Config can't show that the Horizon process is actually running, so the runbook starts `standby` and checks it first (B3), and never goes from `on` straight to `off` (E).

### Pools, limits and cost

Every number is a **placeholder: set from peak data**. All of them can be changed by env without a code change, up to the ceiling, which is in the code.

| Pool (queue) | Env | Min | Max | Ceiling | Job timeout | Pool timeout |
|---|---|---|---|---|---|---|
| `encode-live` (encode-live) | `ENCODE_LIVE_MIN`, `ENCODE_LIVE_MAX` | 2 | 6 | 12 | 600 | 620 |
| `encode-bulk` (encode: shadow, import) | `ENCODE_BULK_WORKERS` | 1 | 1 | 4 | 600 | 620 |
| `astra-live` (astra-live) | `ASTRA_LIVE_MIN`, `ASTRA_LIVE_MAX` | 2 | 4 | 8 | 540 | 560 |
| `astra-bulk` (astra: night run) | `ASTRA_BULK_WORKERS` | 2 | 2 | 4 | 540 | 560 |

- The bulk Astra pool keeps today's 2 workers because the night run used 68.6% of them. With 1, the measured run (304 x 16.2 s) would need about 82 minutes.
- The bulk encode pool has 1 fixed worker, because no customer waits for it. When no live orders are waiting, both of today's workers can do bulk work, so a large import will finish more slowly.
- While any job waits, a live pool adds up to 2 workers about every 1-2 s, until it reaches its maximum.
- An empty limit, or one that isn't a whole number above zero, uses its default. A maximum below its minimum uses both defaults. Anything above a ceiling uses the ceiling. Bulk minimum and maximum always match.

| | Encode + Astra workers | Worker memory (encode 140 MB, Astra 75-115 MB) | Worker database connections (1 each) |
|---|---|---|---|
| Today (Supervisor) | 2 + 2 = 4 | 430-510 MB | 4 |
| Minimum (idle) | 3 + 4 = 7 | 720-880 MB | 7 |
| Just after a Horizon start | 5 + 5 = 10 | 1,075-1,275 MB | 10 |
| Maximum | 7 + 6 = 13 | 1,430-1,670 MB | 13 |
| Brief peak above it (+2 per live pool) | 9 + 8 = 17 | 1,860-2,180 MB | 17 |
| Code ceiling, all limits raised | 16 + 12 = 28 | 3,140-3,620 MB | 28 |
| Brief peak above that | 18 + 14 = 32 | 3,570-4,130 MB | 32 |

- **The configured total can't pass 28.** With live pools, Horizon can run up to 2 more per pool for a moment (4 in all) while stopping workers finish their last job, so 32 processes is the real worst case. The 2.2 test with Horizon's own scaler reached this: 8 at most with a maximum of 6, and 6 at most with a maximum of 4.
- **Also 5 Horizon processes** (1 master + 4 supervisors). Their memory was not measured; B3 measures it. They use Redis. If each also held a database connection (an assumption), that would be 5 more.
- **During a switch-over, and as long as the old workers are kept for switching back**, add their 4 workers (430-510 MB and 4 connections, already part of the highest counts below).
- **Database connections, worst case:** the highest counts so far are 109 (Incepxion) and 73 (Likha) of 300. Adding 17 + 5 gives 131 and 95; adding 32 + 5 gives 146 and 110. The old peak is counted on top, so these are upper estimates.
- **Memory:** each server has about 10-11 GB available. Workers would need up to about 2.2 GB with the placeholders or 4.1 GB at the ceiling. The Horizon processes and, during a switch-over, the old workers come on top. This says nothing about CPU, and neither does it say how many calls OpenAI allows: up to 17 jobs (32 at the ceiling) could call it at once, compared with 4 today.

## Evidence per done-when item

1. **Phase 1:** answered above with file and line, and committed before any code (61c60296).
2. **Cases:** all 82 tests (data sets included) pass. Each case ID is in its test name.
   - **Red first** (f33ccf4f, b2f75ac1's app code): 82 tests, 37 red (35 failures, 2 errors). Those were 1.3 (on), 2.1, 2.2, 2.3, 2.4 (all 11), 2.5, 3.1 for upload, shadow and import (6), 3.4 for both live Astra jobs and their `failed()` (8), 4.1 for the three switch directions, and 4.2 (health when on, snapshot in standby and on, and the new command). For example: 3.1 "Failed asserting that actual size 8 matches expected size 4" (OpenAI was called twice as often); 3.4 "Astra run 1" became "Astra run 2", or `partial` became `failed`; 4.2 `The command "encode:horizon" does not exist.`
   - **Green from the start (45), as checks of today's behaviour:** 1.1, 1.2, 1.3 (off), the other 3.1 sets, all of 3.2, 3.3 and 3.5, the encode and night sets of 3.4, one 4.1 test, and the other sets of 4.2.
   - **Changed after the red commit:** 2.2 now uses a seeded search of 3,000 steps. The first sequence never reached the case where a pool passes its maximum. A check that the config survives `var_export` was added to 2.1. One comment typo was fixed.
   - Targeted runs on the code: tests/Feature/OrderEncode 1,538 tests and tests/Feature/NightRun 386 tests pass; Redis/Horizon, priority, health, payload, J&T queue and related tests: 76 tests, 1 skipped (it needs a Redis server).
   - **What the tests don't prove:** see "To check before switching on" below. The overlap tests run the second job inside the first one's call, in one process and with the array cache. That shows the locks refuse it. It doesn't show Redis's locks between processes, real simultaneous database writes, or `SIGTERM` and timeouts. 4.1 uses a database table in place of Redis.
3. **Off:** 1.1 and 1.2 (7 values each) and 1.3 (off) show the same connections, queues and Horizon config. 1.2 compares the defaults, environments, main options and key names with b2f75ac1's. Not "as today" in either state: the rerun guards above, on purpose (ruling 7).
4. **Full suite** (Herd PHP 8.4, `-d memory_limit=4G vendor/bin/phpunit`, in this worktree, in-memory SQLite per process):

| Run | Tests | Assertions | Failures | Errors | Skipped | Time |
|---|---|---|---|---|---|---|
| Branch c4a7b020 (all the code and tests; later commits only change the result and stories) | 7196 | 114663 | 3 | 0 | 15 | 23:52 |
| Base b2f75ac1 | **not run by me** (7114 by count: 7196 less the 82 new tests; no existing test file changed) | not measured | not measured | not measured | not measured | not measured |

   The 3 failures on the branch:
   - `ExampleTest::test_the_application_returns_a_successful_response`: 302 instead of 200;
   - `ItemTableFitScriptTest::test_every_catalog_column_id_has_a_minimum_width_and_a_place_in_the_drop_order`: 0 instead of 45;
   - `SharedPagesBasePinTest::test_S_42_4_the_shared_owner_pages_render_byte_for_byte_as_at_the_base`, data set "/owner/private".

   **I didn't run the base suite**, because checking out another commit isn't among the allowed commands. So no failure is confirmed on b2f75ac1 itself. The evidence that none is new:
   - The spec 326 result (in this branch's history) records these same 3 tests failing on both its base (3e244072, 7038 tests) and its branch (08806b03, 7064 tests), and no others. Those are not b2f75ac1, so this isn't a base run.
   - None of the 3 tests concerns the encode, Astra, queue or Horizon code, and this branch changes none of the pages or scripts they check. They could still share the app's startup (the config files).
   - **For the reviewer:** to confirm it, run these 3 tests on b2f75ac1, or the full suite for real base counts.

   **Shared machine:** spec 328's full suite was running in its own worktree when this one started. `phpunit.xml` sets `DB_CONNECTION=sqlite` and `DB_DATABASE=:memory:`, so each phpunit process has its own database. I found no shared temp file that tests write to; `storage` is separate in each worktree. The runs shared only the machine, so the time isn't a clean benchmark.

5. **The table, placeholders and runbook** are in this file.
6. **`git diff b2f75ac1 --stat`:** below. No migration, no package, no flow builder file (FlowGraph, FlowEngine, editor.blade.php), and nothing unrelated.

```
 app/Console/Commands/EncodeHorizon.php                |  28 +++
 app/Jobs/EncodeOrder.php                              |  15 +-
 app/Jobs/RunEncodeAstra.php                           |  13 +-
 app/Jobs/RunNightAstraRow.php                         |   3 +-
 app/Jobs/RunSpotAstra.php                             |  13 +-
 app/Services/Chatbot/BotHealth.php                    |   2 +-
 app/Services/OrderEncode/EncodeScaling.php            | 106 ++++++++++
 config/horizon.php                                    |   9 +-
 config/queue.php                                      |  16 ++
 deploy/supervisor/likha-horizon-encode.conf           |  37 ++++
 docs/specs/329-encode-autoscale.md                    |  88 +++++++++
 docs/specs/329-encode-autoscale.result.md             | 375 +++++++++++++++++++++++++++++++++++
 phpunit.xml                                           |   2 +
 qa/stories.md                                         |  34 ++++
 routes/console.php                                    |   6 +-
 tests/Feature/OrderEncode/EncodeScalingHelpers.php    |  72 +++++++
 tests/Feature/OrderEncode/EncodeScalingSafetyTest.php | 423 +++++++++++++++++++++++++++++++++++++++
 tests/Feature/OrderEncode/EncodeScalingTest.php       | 516 ++++++++++++++++++++++++++++++++++++++++++++++++
 18 files changed, 1743 insertions(+), 15 deletions(-)
```

7. **Stories:** `qa/stories.md`, `## Slice 329`. **Likely merge conflict:** spec 328 also adds to the end of qa/stories.md. Keep both slices, in order.
8. **Pushed:** `feat/329-encode-autoscale`. A commit can't name itself, so the final commit is in the report and at the tip of the branch. Merge danger is below.

### To check before switching on (not tested here)

1. A real Redis server: pushing, reserving, releasing, delays, `retry_after` and deleting on `redis-encode`, and locks between processes (runbook A2, A3, B4).
2. A real second Horizon master next to the chatbot's on Linux: two masters, four new pools, no second set of chatbot workers. The fact that two can run together comes from Horizon's code, not a run (B3).
3. Real workers: timeouts (600/540 s), TERM on scale-down and on a release, and the length of the release pause. Testing a killed worker's return after 900 s needs a test server.
4. How many workers the pools really start, and their memory and CPU, including the 5 Horizon processes (B3, D).
5. OpenAI's limits with more calls at once (A8, D).
6. `config:cache` on the server (here only a `var_export` round trip). Whether OPcache makes PHP-FPM need a reload (A6).
7. The read-only commands below were not run on any server. Their program names and folder must be matched to the site first.

## Story changes

Added `## Slice 329` to qa/stories.md: S-329.1.1-1.3, 2.1-2.5, 3.1-3.5 and 4.1-4.2 (15 cases, all P1). No existing story or test changed. Additions to the spec's cases:
- 1.1 and 1.2 also cover unknown values.
- 1.3 also runs with the switch on.
- 2.1 and 2.5 also cover standby.
- 3.1 also checks that a failed job can still be retried.
- 4.1 also covers standby (draining) and a released job.
- 4.2 also covers the snapshot and the new command.

## Rulings

1. **The switch has three values, not one on/off value or a free connection name.** 088's pattern can name the chatbot's 400 s connection. One on/off value would take away the Redis workers as soon as it is turned off, and leave jobs on Redis with no worker. A value that isn't recognised means off.
2. **Encode and Astra run in a second Horizon master, not the chatbot's.** In one master, every release would leave the chatbot without workers until the longest encode or Astra job ended (about 10 minutes at the limit). It costs one new Supervisor program. With two masters, `horizon:status` says "running" if either is, so the runbook checks each one by name.
3. **Known limit: a release or restart pauses encodes while the switch is on (or standby, for jobs still on Redis).** The encode master waits for its longest running job before any new one starts: about 19 s for an average Astra job, up to about 10 minutes at the limit. A waiting flow could reach its timeout. Today's workers restart one at a time. Options, not built: turn on Horizon's `fast_termination` (for the chatbot too, unless it can be kept separate), or add one master per pool. Until then, release outside peak and the night run, and measure the pause before deciding. **This should be decided before any flow depends on the result.**
4. **Redis can lose about the last second of pushes if it crashes** (`appendfsync everysec`). An order whose job is lost stays `queued`; `OrderVars` reads it as failed after 30 minutes, and nothing dispatches it again. The database queue doesn't have this risk. Proposed follow-up: a sweep that finds live orders with no running job and queues them again. Decide on it before switching on.
5. **R5 (same phone, different customers) isn't atomic with any number of workers**, and more workers make a miss more likely. Validate still counts duplicate phones. Proposed follow-up if a site turns on `order_encode_duplicate_hold`: a lock per phone around the check and write. Not changed, because it is encode logic.
6. **OpenAI errors: proposed as a follow-up, not changed.** (a) Wait and honour `Retry-After` on 429 and 5xx in Gpt, AddressLineWriter and Astra, with a limit on calls at once that all workers share. (b) Give an AddressLineWriter **API failure** its own result, separate from "no street", so an OpenAI error doesn't make the bot ask for a street the customer already gave, or skip Astra. Do (b) before raising the live encode limit if Address Line is live.
7. **The rerun guards also apply with the switch off.** They are needed in both directions of a switch-over, and normal jobs do the same work as before. With them off, a job still has the same connection, queue, timeout, tries and backoff. Two effects:
   - If the cache is down, every encode job fails and follows the job's own retries. Before, only live encodes that aren't uploads took a cache lock before starting.
   - If a worker dies after saving a live Astra result but before the follow-up, a rerun no longer does it (the address question on the spot, or the send to TeleSMS). The TeleSMS backstop still applies. Before, the rerun ran Astra again, paid again and could ask again.
8. **The pools' memory limit is 256 MB, as in the chatbot's pools.** The existing Supervisor commands have no `--memory` and use Laravel's 128 MB. This setting controls when a worker restarts after a job; it doesn't reserve memory.
9. **Redis jobs get a fixed `retry_after` of 900 s, not an env value.** No env setting can put it below the job timeouts (1900 s on the database is unchanged).
10. **`ENCODE_SCALING` isn't in `.env.example`.** This spec leaves env files alone; the runbook lists every setting.

## Switch-on runbook

**Nothing below was run in this spec.** Every step marked **[OWNER'S YES]** changes production and needs the owner's yes for that site and that run. A yes for one step or site doesn't cover another.

**Do one site at a time, from start to finish.** The second site starts only after the first has had a good peak and the owner says yes again. All commands run in the site's app folder as the app user; program names are from this repo. **If a program or folder name is different on the server, stop and correct the runbook first.** Never print `.env` or a password. Don't use Queue Manager "Clear pending" or "Nuclear reset", J&T "clear queue", `queue:clear`, `horizon:clear` or a Redis flush during any step. Never copy jobs between queues.

Settings (all env, read through `config:cache`):

| Setting | Placeholder | Final value |
|---|---|---|
| `ENCODE_SCALING` | not set (= `off`) | `standby`, then `on` |
| `ENCODE_LIVE_MIN` / `ENCODE_LIVE_MAX` | 2 / 6 (ceiling 12) | **set from peak data** |
| `ENCODE_BULK_WORKERS` | 1 (ceiling 4) | **set from peak data** |
| `ASTRA_LIVE_MIN` / `ASTRA_LIVE_MAX` | 2 / 4 (ceiling 8) | **set from peak data** |
| `ASTRA_BULK_WORKERS` | 2 (ceiling 4) | **set from peak data** |

Don't change the chatbot's settings (`CHATBOT_QUEUE_CONNECTION`, `HORIZON_*`, `REDIS_QUEUE_RETRY_AFTER`). `REDIS_QUEUE_BLOCK_FOR` and `REDIS_READ_WRITE_TIMEOUT` are shared with the chatbot: the second must stay higher than the first (defaults 5 and 60).

**Read-only checks used in several steps**
- **R1 (state):** `php artisan tinker --execute="echo config('queue.encode_scaling').' '.config('queue.connections.redis-encode.retry_after').' '.config('cache.default');"`
- **R2 (Redis jobs):** `php artisan queue:monitor redis-encode:encode-live,redis-encode:encode,redis-encode:astra-live,redis-encode:astra` shows the total, pending, delayed and reserved jobs for each queue. "0 on Redis" means every one of them is 0 in all four queues.
- **R3 (database jobs):** `select queue, count(*) total, sum(reserved_at is not null) running, sum(available_at > unix_timestamp()) delayed from jobs where queue in ('encode-live','encode','astra-live','astra') group by queue;` No rows means all four are empty, with nothing running or delayed.
- **R4 (processes):** `sudo supervisorctl status`, `php artisan horizon:list` and `php artisan horizon:supervisors`. **Don't rely on `horizon:status` alone**: one running master is enough for it to say "running".
- **R5 (failed jobs):** `select connection, queue, count(*) from failed_jobs where failed_at > now() - interval 1 hour group by connection, queue;`
- For any other query on `order_encodes` or `ai_checker_logs`, set a lower limit on `id`, and add `/*+ MAX_EXECUTION_TIME(15000) */` after SELECT.

### A. Before switching on (read-only)

| Check | Pass | If it fails |
|---|---|---|
| A1. The release is live with the switch off: R1 | starts with `off 900` | Stop: check the release and `config:cache` |
| A2. Redis instance 1 (queue and locks), as in the 088 result: `redis-cli ... config get maxmemory-policy`, `config get appendonly`, and `info memory` | `noeviction`, `yes`, and well below `maxmemory` at peak | Stop; the Redis setup is its own change. Also settle ruling 4 |
| A3. Locks: R1's third value. If it is `redis`, also check `config('cache.stores.redis.lock_connection')` | `redis` with lock connection `default`, or `database` | Stop. `array` is unsafe; check with the reviewer for anything else |
| A4. Worker PHP: `php -m \| grep -E 'pcntl\|posix'` | both | Stop: worker timeouts and Horizon need them |
| A5. R4 and R3 | the chatbot Horizon, 2 encode and 2 Astra workers are RUNNING, serving all four queues, and those queues are keeping up | Stop: fix today's workers first |
| A6. PHP-FPM's OPcache `validate_timestamps`, read from the FPM config (not CLI) | known; if it is 0, include an FPM reload in C2 | Stop until it is known |
| A7. Memory (`free -m`), CPU, and the database's `Threads_connected` and `Max_used_connections`, at peak | room for the table's numbers, including the old workers | Lower the limits, or don't go on |
| A8. From the same peak: encode and Astra wait and run times, the OpenAI request and token limits, and 429s. For Astra, count `ASTRA_ENCODER_HTTP` lines with status 429; for Address Line, count `FAILED` with `http 429` in `address_line_model` steps. The other steps have no separate 429 count: check the OpenAI usage page | limits chosen from this data; 429s allow more calls; rulings 3 and 6 decided | Don't go on: don't replace missing data with a guess |
| A9. `order_encode_duplicate_hold` on this site | off, or the owner accepts ruling 5 | Decide first |
| A10. `grep -E 'command=\|stopwaitsecs\|asgroup' ` on the installed chatbot Horizon conf | `artisan horizon`, 330, no `killasgroup`; keep 330, since the new jobs use the new program. If encode pools are ever put in this master, this must be **`stopwaitsecs=650`** first | Stop and review it with the conf |

### B. Standby: start the workers, with no new jobs on Redis

1. **[OWNER'S YES]** Back up the env file. Set the limits chosen from peak data (don't rely on the placeholders by accident) and `ENCODE_SCALING=standby`, then run `php artisan config:cache`.
   - Check: R1 starts with `standby 900`, R2 is 0, and R3 still shows normal processing.
   - If not: go back to the saved env, run `config:cache`, and stop.
2. **[OWNER'S YES]** Copy `likha-horizon-encode.conf` to the site's Supervisor folder, with this site's folder, user, program name and logs, and with `stopwaitsecs=650` and no `stopasgroup` or `killasgroup`. Read it once more, then run `supervisorctl reread` and `supervisorctl update likha-horizon-encode` (this program only).
   - Check `reread` **before** `update`: it must list no other program as changed. If it does, stop.
3. Check R4 a few times over 2 minutes:
   - There are 2 masters: the existing one, and one with exactly `encode-live`, `encode-bulk`, `astra-live` and `astra-bulk`, all running on `redis-encode`, at their minimums once idle.
   - There is still **one** chatbot and one chatblast supervisor, and the chatbot Horizon's uptime was not reset.
   - `ps -eo pid,ppid,rss,args | grep -E '[h]orizon'` shows `--timeout=620` for encode and `560` for Astra, and the memory of the 5 new Horizon processes.
   - **If it fails** (a second chatbot set, a missing pool, or restarts): run `supervisorctl stop likha-horizon-encode`. Once R2 is 0, restore the env and `config:cache` (**[OWNER'S YES]** for both), and stop. Investigate before trying again.
4. Wait at least 30 minutes, then check R4 (no restarts), R2 (0) and R5 (nothing new). New orders still run on the database. If not, undo B as above. **Before the first site goes on**, also run the real-worker tests ("To check before switching on", items 1-4) on a test server, or have the owner accept that they were skipped.

### C. On

Choose a time outside peak, the imports and the night run. Between 00:30 and 07:00 is not suitable with the default times (imports at 01:00 and 02:00, Astra from 03:00 to 07:00; use the site's own times). Check that nothing long is running. While on, later releases and `horizon:terminate` also pause encodes (ruling 3), so use the same times for them.

1. Check again: A1-A10 haven't changed, R1 is `standby`, R4 is as in B3, the old encode and Astra workers are RUNNING, and R2 is 0. **If any of the four new pools is missing, don't go on.**
2. **[OWNER'S YES]** Set `ENCODE_SCALING=on` and run `php artisan config:cache`. If A6 needs it, reload PHP-FPM. Then run `php artisan horizon:terminate`: it restarts both Horizons and, after their current jobs, the database workers. Workers and dispatchers that are still on the old config use the database meanwhile, and its workers are still running.
   - Why so many: web requests, chatbot workers, database workers (imports, encode, Astra) and the scheduler all dispatch these jobs. The scheduler starts again every minute and needs no restart. The AI and Botcake pools don't dispatch these jobs. **Any other long-running command must be checked or restarted** by its own procedure.
   - Check: R1 starts with `on 900`. In R4, both masters are new, all four pools are running, and every chatbot and database program has restarted and is RUNNING. Give both masters up to 11 minutes to finish old jobs. Measure and write down how long encodes paused.
   - If a program doesn't come back: go to **E2** (standby) right away, with the owner's yes.

### D. Watch, and finish the old queue

1. **First 5 live orders that need an encode (and one that needs Astra):** check each in `/order-encode`, and the new pools in `/horizon`.
   - **Pass:** each order is encoded and has the right row and status; the flow continues once; Forbeast and TeleSMS each get the order once; R5 shows nothing new; R2 doesn't keep growing; R3's old jobs only go down.
   - If no order arrives or the flow doesn't reach this step, wait. Don't create a customer order for the test.
2. **During the first full peak,** every 5 minutes, record:
   - queue wait and run time: average, maximum, and how many took over 10, 30 and 60 s, with the slowest orders. Compare with that site's baseline (Incepxion's hour: wait 8.1 s average, 37 s max; run 4.7 s average, 15 s max);
   - how many workers each pool used, and how long it stayed at its maximum;
   - 429, 5xx and timeouts from OpenAI (A8), and `FAILED` in `address_line_model`;
   - CPU, available memory, database connections, Redis memory, and R5.

   **Proposed stop limits, to be set from peak data (placeholders):**
   - any lost or repeated order, or an R5 failure from these jobs;
   - more 429s than the baseline, or any in live Address Line;
   - encode wait over 37 s for 5 minutes, while a pool is at its maximum;
   - CPU over 70% for 10 minutes, less than 3 GB memory available, or more than 200 of 300 database connections.

   If one is reached: don't raise a limit on the spot. Keep the evidence and go to E2 with the owner's yes. Lower limits alone may not fix it, and need `config:cache` and a restart of the encode Horizon (**[OWNER'S YES]**).
3. **Finish the old queue:** repeat R3. **Pass:** no rows, twice, at least 35 minutes apart. The database's `retry_after` is 1900 s, about 32 minutes, so a job left by a dead worker is given back within that time. A row that stays running or delayed means "not finished": leave the old workers on and find out why. Don't delete or move rows.
4. **Keep the old encode and Astra workers running, even when idle.** They are what makes switching back safe. Stopping them later is its own step: **[OWNER'S YES]**, only after D3 passes, the first peak was good, R1 is still `on`, and nothing that could still use the old config is running. After that, check R3 twice more, at least 35 minutes apart. If any row appears, start the old workers again (**[OWNER'S YES]**).
5. **The next night run:** every row must finish or have a clear reason, as on other nights; compare the time it took. If there's a problem, go to E2 with the owner's yes, outside the night run if it is safe to wait.

### E. Switching off

1. Check R4: the old encode (`encode-live,encode`) and Astra (`astra-live,astra`) workers are RUNNING. If not, **[OWNER'S YES]** start them first, then check again. **Don't switch new jobs back to the database without workers there.**
2. **[OWNER'S YES]** Set `ENCODE_SCALING=standby`, **not `off`**. Run `config:cache`, reload PHP-FPM if A6 says so, and run `horizon:terminate` as in C2. Outside peak if it can wait; in an emergency, accept the pause from ruling 3.
   - Check: R1 starts with `standby 900`, and R4 is as in B3. Once the restart is complete, new orders appear on the database side and R2 only goes down.
   - If the new Horizon doesn't start, keep the switch on standby and fix that first: the Redis jobs need it. New orders run on the database meanwhile. **If Redis itself is down**, also use standby (not off) so new orders use the database. Don't clear Redis: its remaining jobs need Redis to come back. An order whose push failed follows its own fallback and can be missing from both queues, so check the failed and `queued` orders in `/order-encode` by hand.
3. Wait until R2 is 0 for **all four** queues, pending, delayed and reserved, twice, at least 16 minutes apart. Redis's `retry_after` is 900 s, so a job left by a dead worker comes back within that time. R4 must still show the four pools. **Don't go to off while any count is above 0.** Look for a worker that stopped or a job that keeps coming back.
4. **[OWNER'S YES]** Run `supervisorctl stop likha-horizon-encode` (it can wait up to 650 s). Check R2 once more: it must still be 0, and no encode `horizon:work` process may be left (`ps`, as in B3). If it isn't 0, start the program again (same yes) and go back to step 3.
5. **[OWNER'S YES]** Set `ENCODE_SCALING=off` (or remove it) and run `config:cache`. Run `horizon:terminate`, so every remaining process has the off config, and reload PHP-FPM if needed. Keep the encode Horizon stopped. Turn off its autostart or remove its conf, check that `reread` lists nothing else as changed, and run `supervisorctl update likha-horizon-encode`, so a server restart doesn't start it.
   - Check: R1 starts with `off 900`, R4 shows only the chatbot Horizon (one chatbot set) and the old workers, R2 is 0, and new orders are encoded as before.
   - If a process still pushed to Redis (R2 above 0), go back to standby, start the encode Horizon and go back to step 3 (**[OWNER'S YES]**).
6. Don't run `queue:retry` for a failed job whose connection is `redis-encode` while the switch is off, because no worker would take it. Find and check the order by hand instead.
7. Run A5 and R5 again, and watch the next peak and the next night run.

**Before rolling back this code**, complete E so the switch is `off`, R2 is 0 and the encode Horizon is stopped. b2f75ac1 has no `redis-encode` connection, so Redis jobs would be left without a worker.

## Merge danger

**Conflicts:** qa/stories.md (spec 328 also adds at the end; keep both). The code files aren't flow builder files. If 328 changes RunEncodeAstra, RunSpotAstra, EncodeOrder, BotHealth, queue.php, horizon.php, phpunit.xml or routes/console.php too, merge them by hand and run S-329 again. I didn't look at 328's worktree.

**Releasing with the switch off:**
- **Unchanged:** connections, queues and their priority, retries, timeouts, the Horizon pools and Supervisor. There are no migrations or packages. Don't copy the new conf to the server.
- **Changed:** the lock per order and the rerun guards (ruling 7), which need a working cache. The lock's name is new. During a release, a worker still running old code doesn't take it, so an overlap with one is as unprotected as today.
- **After the release (read-only):** A1 and R4 (one chatbot set, 2 + 2 old workers), then R3 and R5 and the next few orders: encoded, Astra ran, the waiting flow resumed, and Forbeast and TeleSMS got each order once. `/chatbot/health` still shows the database's `encode` queue. `php artisan encode:horizon` must refuse to start: **don't run it on the server as a check**; the tests cover that.
- **To revert:** release b2f75ac1 with the site's own rollback steps, and only while the switch is off (with Redis at 0). Waiting database jobs have the same data under both versions, and no data needs to be changed back. Then repeat the same read-only checks. The rerun guards go away with it.

**Turning the switch on:** new jobs move to Redis; live pools can use more calls, memory, CPU and database connections; the bulk encode pool can be slower; encodes pause during a release (ruling 3); and Redis has the crash risk in ruling 4. It needs the runbook and its own yes from the owner. Check with B3, C2 and D.

**To undo the switch:** E (on → standby → Redis at 0 → off). Changing the env alone isn't enough, because running processes keep their old config. Check with E2-E5 and D's checks on the old side.

**Never:** go from `on` straight to `off`, release older code while jobs are still on Redis, or put the new pools in the chatbot's Horizon without deciding ruling 2 again (and setting `stopwaitsecs=650` first).

Cherry-pick the same commits on Incepxion's line and run S-329 there. In its runbook, change only the folder, user and program names to that site's.
