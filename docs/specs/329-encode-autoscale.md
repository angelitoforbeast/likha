# 329 - Order encode and its Astra step can run on workers that scale up and down, switched off until needed

**Project:** Likha (Laravel), same code on Incepxion. Order encoding has 2 fixed Supervisor workers per site, and so does Astra. Both use the database queue.
**Shape:** change · **Weight:** architectural · **Risk tier:** high once it is switched on (every order encode), low while it is off

## Why
The owner plans to have the main flow wait for the encode result before its next step. After that, a queue delays the customer, not just staff: the bot's next message comes later, and past the max wait (180 s) the run leaves by "timeout". That wait also includes the Astra step when an order needs it, so both must keep up. The owner wants this built and ready now, but not used yet: real peak data is collected first, and the worker limits come from that.

Measured on production (Manila time). These are inputs for the design, not a reason to switch it on:
- Incepxion, Nov 29 19:00-20:00: 689 encodes, 3,046 s of run time (42% of 2 workers). Encode wait: average 8.1 s, max 37 s. Encode run: average 4.7 s, max 15 s. In the busiest 5 minutes, 75 orders came in and 318 s were run (53%). With spec 322's AI call added, the estimates are 70% for the hour and 89% for those 5 minutes (assumed, not measured).
- Astra in the same hour on Incepxion: 114 jobs, average 18.8 s, max 39 s, 29.7% of 2 workers.
- Likha, Nov 30 about 01:02: 16 orders were created almost at once, and the slowest took 102 s with 2 workers. 11 orders around that time had mode `import`. The cause of the batch is not confirmed.
- Likha, Nov 29 03:00: the night run used 68.6% of the 2 Astra workers (304 jobs, average 16.2 s).
- Both servers have 8 CPUs and about 10-11 GB of available memory. Around the Nov 29 evening peak, CPU was about 27% busy on Incepxion and 17% on Likha (10-minute samples). An encode worker uses about 140 MB and an Astra worker about 75-115 MB. MySQL allows 300 connections on both sites; the most used so far was 109 on Incepxion and 73 on Likha.

## Decisions already made ("owner": settled, do not reopen; "design": change one only if Phase 1 shows it is unsafe, and record it as a ruling)
| Topic | Decision |
|---|---|
| Off first (owner) | Build it ready to use but not in use. Switching it on and releasing it are separate, later decisions. |
| Both sites (owner) | The same code and settings on Likha and Incepxion. |
| Limits (owner) | Final worker limits come from the peak data. Until then, the defaults are placeholders that can be changed without a code change. |
| Off = as today (design) | While it is off: the same connection, queues, priority, retries and timeouts as today, and no extra Horizon process starts. The existing Supervisor programs keep working. |
| The switch (design) | Follow the 088 precedent (a config value with an env default) unless Phase 1 finds a safer existing pattern. One switch covers encode and all three Astra jobs, so neither is moved without the other. It must be impossible for jobs to go to a queue that no worker serves; if config alone can't guarantee that, the switch-on runbook must have a read-only check for it before the switch. |
| Own Redis queue connection (design) | Encode and Astra get their own Laravel queue connection on the existing Redis server. The chatbot's connection has retry_after 400 s, shorter than the 600 s encode and 540 s Astra timeouts, so a long job could run twice. The new connection's retry_after must be longer than the longest job timeout, with room to spare. The chatbot and chatblast connections and supervisors do not change. |
| Live orders first (design) | The live queues (encode-live, astra-live) scale up and down. The bulk queues (encode and astra: shadow, import, night run) have their own small, fixed limits. Bulk work must never use up the live workers, or the other way around. Today's order is live first. |
| Idle cost (design) | Keep a small minimum of live workers so a new order starts quickly. The result states the total processes, memory and database connections at the minimum and maximum, worked out from the figures above. |
| Job rules (design) | Timeouts, tries and backoff stay as each job has them now. Worker timeouts must fit each job's timeout. |
| Changing over (design) | Jobs already queued on the database queue are finished by the existing Supervisor workers, in both directions. Nothing is copied between queues. Turning it off again must not lose or duplicate jobs. |

## Phase 1 (answers in the result, with file and line, before building)
1. Is it safe for more than 2 encode jobs and more than 2 Astra jobs to run at the same time? Cover: the customer lock (a waiting job can hold a worker for up to 240 s), the row lock and whether the cache store's locks are atomic, the duplicate check between different customers and the same phone number, two jobs for the same order, status changes, jobs run again after a worker is killed, and the writes to macro_output, TeleSMS and Forbeast. List each shared resource and what protects it. If something is only safe today because there are 2 workers, say so and stop if it can't be fixed within this spec.
2. What happens on an OpenAI 429, 5xx or timeout in each step: Gpt, AddressLineWriter and Astra. How many attempts are made, with what wait, and what the order looks like after the last failure. For AddressLineWriter in live mode, say whether a failed call leaves a blank line and holds the order. More workers make more calls at once, so state this clearly. Don't change it in this spec: if it needs a change, propose it under Rulings as a follow-up.
3. Whether a normal encode writes to Google Sheets, or only the failure fallback does.
4. Everything that reads or clears the database `jobs` table, or lists queue status, for these queues: what it would show or do once the jobs are on Redis. Include anything that truncates `jobs`. Change only what would be wrong or unsafe with the switch on, and list the rest.
5. How Horizon treats its supervisors on a release, on restart and when the config changes; whether stopping Horizon could kill a 600 s job (compare with stopwaitsecs in the Horizon Supervisor conf); and what must be restarted to switch on or off.
6. How the wait for the result ends (EncodeWait::settle/wake and the sweep) when an encode or Astra job is late, lost, or run on either connection.

## Stories (one failing test per case first, named after its case ID)
**S-329.1 Off (the default)**
- 1.1 each of the four jobs goes to the same connection and queue as before.
- 1.2 the loaded Horizon config is exactly as before: no new supervisor, and chatbot and chatblast unchanged.
- 1.3 every dispatch path (live order, Encode order box, import or shadow, spot Astra, night run) keeps its queue and priority.

**S-329.2 On**
- 2.1 all four jobs go to the new connection, each on its own queue. The three Astra jobs and encode all move together.
- 2.2 the live and bulk queues have separate worker pools. Bulk queues cannot go over their fixed limit, and the live pools scale between their minimum and maximum.
- 2.3 for each supervisor, the worker timeout covers the job's timeout, and the connection's retry_after is longer than both. The test fails if someone later breaks that order.
- 2.4 invalid limits (not a number, zero or below, or a maximum below the minimum) fall back to safe values, and the total has a hard upper limit.
- 2.5 the chatbot and chatblast supervisors and connections are the same as when it is off.

**S-329.3 Safe with more workers**
- 3.1 two jobs for the same order do the work once.
- 3.2 two orders from the same customer take turns, and different customers can run at the same time, as far as this can be shown without real parallel processes. State what the tests do not prove.
- 3.3 two Astra runs, or an Astra run and an encode, on the same row: the row lock still protects the row.
- 3.4 a job that runs again after the encode finished changes nothing and sends nothing twice (macro_output, TeleSMS, Forbeast).
- 3.5 the waiting flow is resumed once, whether the encode, Astra, a failure or the sweep ends the wait, with the switch on and off.

**S-329.4 Changing over**
- 4.1 a job queued on the database connection before the switch still runs correctly after it, and the same in the other direction.
- 4.2 any page or command changed under Phase 1 item 4 works with the switch on and off.

## Constraints
- No migration, no new table, no new package.
- Do not change the encode, Address Line or Astra logic, prompts or models, or the flow builder (spec 328 is being built now, so stay out of FlowGraph, FlowEngine and editor.blade.php). If you must change one of these, stop and report it.
- Do not edit any Supervisor file that runs today. The Horizon Supervisor conf is only for reference: if its stopwaitsecs is too short for a 600 s job, put the exact new value in the runbook instead of changing the file.
- Keep the change small, with no second way to dispatch the same job.

## Switch-on runbook (in the result; nothing in it is run in this spec)
Exact steps, each with a read-only check and what to do if the check fails: before switching on; on one site at a time; watching the first orders and the first peak (queue wait, run time, 429s, CPU, database connections, failed jobs); finishing the old queue before any old worker is stopped; and switching off again. Name every setting and process restart it needs. Leave every worker limit marked "set from peak data", with the placeholder next to it. Mark every step that changes production as needing the owner's yes.

## Allowed commands
vendor/bin/phpunit (targeted tests, then the full suite in the background); php -l; php artisan commands only in the test environment, without a real Redis server or .env; git status, diff, add, commit, log, show and grep; git push -u origin feat/329-encode-autoscale. Budget: medium. Make at most 2 attempts at the same failing step, then stop and report.

## Done when
1. The Phase 1 answers are in the result with file and line.
2. Every case above has a passing test, and the result says which tests were red first. Anything that only a real Redis server or real parallel workers can prove is listed as "to check before switching on", not claimed as tested.
3. With the switch off, 1.1-1.3 show that nothing changes.
4. The full suite adds no new failures against b2f75ac1. State both counts and name any test that fails on both. If you did not run the base suite yourself, say so and give the evidence you have.
5. The result has a table of processes, memory and database connections at the minimum and maximum, the placeholder limits and the runbook.
6. `git diff b2f75ac1 --stat` is in the result and shows no migration, no flow builder file and no unrelated file.
7. qa/stories.md has the S-329 stories. Spec 328 also adds to that file, so note the likely merge conflict.
8. The branch is pushed, and the result gives the final commit. Merge danger covers: what a release with the switch off changes, what the switch changes, how to revert each, and the read-only checks after each.

## Out of scope
Releasing or switching it on, final worker limits, any server, Redis, Supervisor or OpenAI account change, changing a flow to wait, scaling the servers themselves, the default, J&T, orders and psid queues, and changing how AI errors are handled.

## Report back
Fill in the result, commit and push. Then report: the final commit, the Phase 1 answers in short (safe or not with more workers, the 429 behaviour, Google Sheets), what shipped, test counts (base and branch), the process, memory and connection table, rulings, story changes, merge danger, and anything not verified.
