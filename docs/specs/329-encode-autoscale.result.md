# Result: spec 329 Order encode and Astra on workers that scale, switched off

**Status:** in progress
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

(pending)

## Evidence per done-when item

(pending)

## Story changes

(pending)

## Rulings

(pending)

## Switch-on runbook

(pending)

## Merge danger

(pending)
