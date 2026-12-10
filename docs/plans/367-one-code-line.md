# Plan 367: One code line for Likha and Incepxion.pro

Spec: `docs/specs/367-one-code-line.md`. Base: `72d0fb86` (live Likha = GitHub `main`). Incepxion live: `7b1c4551`
(`release/incx-366`). No migration, no route, no view change.

## Steps (test first, one commit each)
1. **S-367.A label after booking.** Tests in `JntLabelsAheadTest`: `jnt.labels.after_booking=true` → FetchJntLabel
   queued on `jnt-label`; `false` → not queued, the waybill is still booked; config file with no
   `JNT_LABEL_AFTER_BOOKING` → `false`, with `true` → `true`. Then `config/jnt.php` gets
   `labels.after_booking => (bool) env('JNT_LABEL_AFTER_BOOKING', false)` and `CreateJntOrder::book()` queues the
   label only when it is on (Incepxion's code, comments made site-neutral).
2. **S-367.B bulk print queue.** Tests in `JntQueuesTest`: print route with `jnt.queues.print=jnt-print` → jobs on
   `jnt-print`; with `default` → on `default`; config file with no `JNT_PRINT_QUEUE` → `default`, with
   `jnt-print` → `jnt-print`; job with the config key removed → `default`. Then the config default and the
   `BuildJntWaybillBulkPrint` fallback become `default`. The whitespace fix in JntQueuesTest comes along.
3. **S-367.C data health.** Port `AdsDataHealthUploadOnlyTest` (English docblock) and the one `connect()` line in
   `AdsDataHealthAfterUploadTest`, then `$apiOn` in `DataHealth::evaluate()`.
4. **Supervisor and env docs.** Add `deploy/supervisor/incepxion-queue-jnt.conf` from 7b1c4551 next to
   `likha-queue-jnt.conf`; note in each which env lines go with it. `.env.example` gets the two JNT lines with
   comments (no real `.env` touched). The ChatbotEvents whitespace fix.
5. **S-367.D cross-check.** Run every test file that differs between the two commits (main's versions) plus the
   new ones twice: with `JNT_PRINT_QUEUE=jnt-print JNT_LABEL_AFTER_BOOKING=true` (Likha) and with no JNT env
   (Incepxion). Then the full suite against the 72d0fb86 baseline.
6. **Result.** `git diff 7b1c4551 HEAD --stat -- app config routes database resources`, each file explained; env
   lines per server before deploy; supervisor note; merge dangers for Incepxion (315 sweep of `encoding` tickets,
   275 live poll and sound, pending encode tickets); deploy order.

## Reading the env in tests
Tests that check the config file's defaults read `config/jnt.php` again with the variable removed from (or set
in) `$_SERVER`, `$_ENV` and `putenv`, then restore it, so a developer `.env` never changes the outcome.
