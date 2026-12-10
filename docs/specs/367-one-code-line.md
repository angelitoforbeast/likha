# 367: One code line for Likha and Incepxion.pro

## Why
Likha deploys GitHub `main`; Incepxion.pro deploys its own line (`release/incx-366`, live 7b1c4551), kept by cherry-picking. The two differ in 53 files and no migrations. The owner wants the same code on both sites unless that breaks something, so both can later share one database. This spec makes `main` able to run Incepxion.pro unchanged, so Incepxion can deploy `main` from now on.

## What differs today (72d0fb86 vs 7b1c4551)
- Only on Likha: 315 order_missing + "Wait for the result" (opt-in per flow), 275 live-chat sound, 318 Checker 1 bars. Incepxion gains these by moving to main; nothing to do here except keep them working.
- Only on Incepxion: 253 data-health rule (`app/Services/MetaAds/DataHealth.php` `$apiOn`, test `tests/Feature/MetaAds/AdsDataHealthUploadOnlyTest.php`, one added line in `AdsDataHealthAfterUploadTest.php`). Port to main as shared code.
- Site behaviour (J&T 267/269): `config/jnt.php` `queues.print` default (`jnt-print` on Likha, `default` on Incepxion) and `labels.after_booking` (missing on Likha; on Incepxion `JNT_LABEL_AFTER_BOOKING` default false, and `app/Jobs/CreateJntOrder.php` queues the label job only when it is on), plus the queue fallback in `app/Jobs/BuildJntWaybillBulkPrint.php`. Supervisor: `deploy/supervisor/likha-queue-jnt.conf` only on main, `incepxion-queue-jnt.conf` only on Incepxion.
- Cosmetic only: whitespace in ChatbotEvents/JntQueuesTest, qa/stories.md block order, docs.

## Decisions
| Decision | Reason |
|---|---|
| `main` is the one line; Incepxion's differences come into main, never the other way | Incepxion is main minus three features plus small patches |
| J&T differences become env-backed config: `JNT_PRINT_QUEUE` → `jnt.queues.print`, `JNT_LABEL_AFTER_BOOKING` → `jnt.labels.after_booking` | They depend on which workers run on each server |
| Config defaults are Incepxion's values (`default`, `false`) | A missing env line then degrades safely (slower print on Likha), never piles up jobs with no worker |
| Likha's behaviour must not change once its env has `JNT_PRINT_QUEUE=jnt-print` and `JNT_LABEL_AFTER_BOOKING=true` | Release safety |
| Both supervisor files live in deploy/supervisor | Each server installs its own |
| Tests check each config value, not each site | Same code, settings decide |
| No host-scope / APP_SITE refactor | Already identical code; own spec later |

## Stories
- S-367.A: With `jnt.labels.after_booking=true`, booking queues the label job (Likha today); with false, it doesn't (Incepxion today). Cases: true → queued; false → not queued; env missing → false.
- S-367.B: Bulk print uses `jnt.queues.print`; env missing → `default`; `jnt-print` when set.
- S-367.C: Data health: upload-only sites (no Meta Ads API connection) don't show "Not readable by API"; sites with a connection behave as before. Cases from Incepxion's tests.
- S-367.D: Every test file that differs between 72d0fb86 and 7b1c4551 passes on this branch with each config value (main's versions of the 315 tests win; Incepxion's rewrites without 315 are dropped).

## Done when
1. `git diff 7b1c4551 HEAD --stat -- app config routes database resources` shows only: the 315/275/318 files Incepxion lacks, and nothing that changes Incepxion behaviour beyond them when Incepxion's env has no JNT lines (list and explain each file in the result).
2. S-367.A–D cases have tests; they and JntQueuesTest, JntLabelsAheadTest, AdsDataHealth*, EncodeWait*, OrderMissing*, ChatbotLiveSound*, Checker1SidebarBars* pass.
3. Full suite: no new failures vs 72d0fb86 (known: ExampleTest, ItemTableFitScriptTest, SharedPagesBasePinTest; parallel flakes must pass alone).
4. Result `docs/specs/367-one-code-line.result.md`: files changed, the env lines each server needs BEFORE deploy (Likha: `JNT_PRINT_QUEUE=jnt-print`, `JNT_LABEL_AFTER_BOOKING=true`; Incepxion: explicit `default`/`false`), the supervisor note, the merge danger for Incepxion moving to main (315 ChatbotAiQueue sweep settles every `encoding` ticket; 275 live page polls every 5 s with sound on; pending encode tickets at deploy), and the deploy order.

## Out of scope
Database merge, company scoping, host_scope/APP_SITE refactor, deploying, editing any .env.
