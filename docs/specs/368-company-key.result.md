# 368 result – 368a (stages 0–5 and 7)

Branch `feat/368-company-key`, cut from `0dedd97c` (main, live on both sites). Head: see "Head and tests" below.
368a puts the company key everywhere the plan lists, but changes nothing on today's servers: each server has one
company and no company rows. 368b (stage 6, the list filters, ending with an empty scan allow list) is the next run on
this branch.

## Before deploy, per server

Add the env line first, then deploy (the migrations run with the deploy).

| Server | Env line (before deploy) | Rows |
|---|---|---|
| Likha (AWS 52.76.224.105) | `APP_COMPANY=likha` | none |
| Incepxion (AWS 47.130.227.170) | `APP_COMPANY=incepxion` | none |

- Without the line the default comes from the APP_URL host (contains "incepxion" → incepxion, else likha), so a
  missed line still behaves as today; the line makes it explicit. A wrong value (likha on Incepxion) would change fee
  rates, lists and order refs: check it before the deploy.
- Leave `APP_COMPANY_ROWS` out (off). Off, the company rows are never read: no request, job or command makes an
  extra query or cache read, so the query budgets of today's tests hold. It is the switch for the day a second
  company's pages and users move onto a server (with its rows), after 368b.
- No company env lines are needed: every `<NAME>_LIKHA` / `<NAME>_INCEPXION` credential (config/company.php) falls
  back to today's env name for the server's own company. They are only needed once a second company lives on a server.
- No `site/company` page rows and no `company.user.<id>` rows: with none, `Company::single()` is true and every path
  takes today's route. Adding the first row of the other company is what turns the company key on (after the data move
  and 368b, never before 368b is live).
- Migrations (both servers): `2026_12_10_368100` adds nullable `host_scope` + index to `offline_ads` and
  `payment_activity_ads_manager`; `2026_12_10_368200` adds nullable `host_scope` + index to 25 item/supply/account
  tables and, on 12 of them, a virtual `host_key = COALESCE(host_scope,'')` with the unique index widened to include it
  (MySQL 8: the columns are added in place; the unique swaps are on small tables). No backfill (answer 3).

## How S-368.I (no change today) was checked

0. The switch: with `APP_COMPANY_ROWS` off, `Company` reads no row and no cache at all; every page and user is the
   server's company and `single()` is true (`CompanyTest::test_S_368_I_with_the_rows_switch_off_no_company_row_is_read`
   counts 0 queries). The first full run, before the switch, found +1 to +5 queries per request from the company map
   (cache read and row load) in two query-budget tests; the switch removed them.
1. SQL comparison: with no company rows, `Company::scope()` returns the query untouched; the test compares the SQL
   string before and after (`CompanyTest::test_S_368_I_scope_adds_no_sql_without_company_rows`). The same for
   `Company::table('cogs')` and the company models (`ItemTablesTest::test_S_368_I_one_company_reads_add_no_sql`:
   `select * from "cogs"` both ways). `scopeHost()` adds no clause when the server has one company.
2. Deletes: `Company::deleteAll` TRUNCATEs exactly as before when single (`DeleteAllTest::test_S_368_I_…`).
3. Inserts: `hostColumns()` is empty for the default company, so new rows keep `host_scope` NULL like today's rows.
4. Settings: the default company reads and writes the plain key (`CompanySettingTest::test_S_368_I_…`).
5. Credentials: empty company env lines read today's config (`CompanyConfigTest::test_S_368_I_…`).
6. Schedule: no `--company` entry with one company (`BackgroundPerCompanyTest::test_S_368_I_…`); today's command lines
   and mutex names are unchanged.
7. Cache keys, labels, error texts and JSON `host` values use `Company::host()`, which is today's APP_URL host for the
   default company (existing tests asserting `…:localhost:` keys pass unchanged).
8. Order refs skip the row read when single (`HostChecksTest::test_S_368_I_…`).
9. Full suite (below).

## Per-company test database cases (tests/Feature/Company, 54 tests)

One sqlite database with Shop L (likha) and Shop I, Shop I2 (incepxion); the server default is likha.
A (page company, 4), B (user company, context, request host never decides, ensurePage 404), C (blacklists, whitelist,
fee rate, host → company, order refs), D (meta_ads.accounts, rts_projection_rates, jnt_pickup_days_offset, `_all`
page per company, unlisted keys shared), E (same item name = two items with own COGS and item type, unique still
guards one company, stock-in per company, sender check, migration down/up), F (own keys, no borrowing, order goes out
with its page company's key), G (own schedule entries at own times, `--company` runs as that company), H (both
directions of delete-all, host_scope tables, single → TRUNCATE, queued jobs run as their dispatcher's company, queue
admin clears logged), I (see above), plus the three scans. Stories: `qa/stories.md` Slice 368a.

## What was built (files)

- New: `config/company.php`, `app/Support/Company.php` (company of page/user/id/sender, `scope`, `scopeHost`,
  `table`, `deleteAll`, `as`, `served`, `single`, `host`, `url`, `allPage`, queue context), `app/Support/CompanySetting.php`,
  `app/Support/CompanyConfig.php`, `app/Services/ValidationLists.php`, `app/Models/Concerns/BelongsToCompany.php`
  (20 models), `app/Console/Concerns/RunsForCompany.php` (13 commands), `app/Console/Commands/CompanySenderCheck.php`
  (`company:sender-check`), the two migrations, `tests/Feature/Company/*` and `scan-allow.php`.
- Removed: `app/Jobs/ClearLikhaOrders.php` and the stray `AppServiceProvider::deleteAll` (dead code).
- Changed: 36 controllers, 17 commands, 5 jobs, 39 services, 3 support classes, 27 models, AppServiceProvider,
  `routes/console.php`, 3 views, `qa/stories.md`.
  Full list: `git diff --stat 0dedd97c..HEAD`.
- Stages: 0 helper (c2b793dd), 1 host checks (eb5f68ed), 2 safe deletes + queue context (64943974), 3 settings and
  `_all` page (95f95d72), 4 credentials (816936d8), 5 item/supply rows (2264883a), queue clear log (c4451a96),
  7 background (02e059a7), read scan (bff3efc1).

## Done when 2 (the grep)

`git grep -nP "getHost\(\)|str_contains\([^)]*incepxion|APP_URL" -- app` → only comments (ItemStockService:426,
MetaAds/Connections:44, SiteIdentity:7) and `app/Support/Company.php`. Infrastructure lines that still read
`config('app.url')` because they address this server, not a company: ChatblastChatController:140 and
BotcakeChatBlock:87 (our chat API URL), ChatbotConnections:434 (which webhook is ours), ChatbotSequences:549 (per-server
id prefix), Gateways:90 (our events webhook), SiteIdentity:22 (357 read API). `CompanyScanTest` keeps it that way.

## Deletes that cross companies, allowed by the owner, logged

The queue tables (`jobs`, `failed_jobs`) are shared by both companies. Owner's answer to Q4: these may clear the whole
queue for now, every use logged.

| Action | Route | Who |
|---|---|---|
| Clear pending | POST /queue-manager/clear-pending | CEO, Marketing - OIC |
| Clear failed | POST /queue-manager/clear-failed | CEO, Marketing - OIC |
| Nuclear reset | POST /queue-manager/nuclear-reset | CEO |
| J&T v2 clear-queue | POST /jnt_upload_v2/clear-queue | CEO |

- Log: the existing `queue_manager_logs` table (precedent: it already logged these three queue-manager actions; no new
  table). One row per use: `user_id`, `user_name` (and email, role, ip as before), `action`, `created_at`, and in
  `details`: `company` (the user's), `tables`, `deleted` (rows per table per queue name, counted before the clear),
  plus the old counts. A failed run writes one row with `ok: false` and the error class only. The J&T v2 clear-queue
  (`jnt_v2_clear_queue`) was not logged before; it is now. /queue-manager/history shows the company and failures.
- Warning: the three queue-manager confirm dialogs now start with "This clears the whole queue for both companies."
  The J&T v2 clear-queue route has no screen (no view calls it), so there is no dialog to add the warning to.
- Tests: `QueueClearLogTest` (count per queue, company, failure row, no-access users still get 404, warning text).

## What the data move must remap (change nothing now)

Ids (+205,000,000 per the plan): app_settings `meta_ads.connection.<uid>`, `ai_checker_allowed_user_ids`,
`supply.access.user.<id>`, `site_read.actors`, `company.user.<id>` (new); env `STAFF_FEED_BOT_USER_IDS`;
page_settings `chatbot/flow_id` rows; flow graph JSON `sequence_id` and go-to-flow nodes; `address_notes.order_ids`;
`chatbot_replies.message_ids` (check: FB mids or our ids); order refs `<site>-mo-<id>`; `nav_link_role_visibility` and
`user_roles` (map roles by name). Listed only, no remap: `botcake_psids.ad_ids` (FB ids), `chatblast_campaigns.pages`
and `jnt_waybill_print_runs.pages` (page names).
Also for the move: rows moved from Incepxion get `host_scope = 'incepxion'` on every table with the column, their
settings keys become `company.incepxion.<key>` (the list in `CompanySetting::KEYS` and `meta_ads.app.*`), their `_all`
page_settings rows become `_all@incepxion`, their credentials become `<NAME>_INCEPXION` env lines, and every page and
user gets its company row. Run `php artisan company:sender-check` first: a sender mapped to pages of both companies
makes its J&T rows count for both.

## Head and tests

Code head `7f7fde84` (this file is committed on top of it). Full suite on `7f7fde84`, run as 36 groups, 6 at a time
(tests/Unit, each tests/Feature folder, ExampleTest), sqlite `:memory:`, 2026-12-11:

| | Tests listed | Ran | Failures | Errors | Skipped |
|---|---|---|---|---|---|
| 0dedd97c | 9,113 | – | known: 3 | – | – |
| head | 9,168 (+55 in tests/Feature/Company) | 9,168, 291,857 assertions | 5 | 1 | 27 |

- Known failures (also at 0dedd97c): `ExampleTest`, `ItemTableFitScriptTest::test_every_catalog_column_id_…`,
  `SharedPagesBasePinTest` `/owner/private`.
- Parallel flakes, each passes alone: `Chat\VoiceTest` (7/7 alone), `NightRun\AstraReplayCommandTest` (19/19 alone; it
  checks that laravel.log did not change, and another group wrote to it), `Jnt\JntLabelsAheadTest` (20/20 alone; the
  shared fake disk folder). An earlier run also had `Chat\MessagesTest` flake once (passes alone).
- One existing test changed: `Jnt\JntCheckerTest::test_RU_H_RS_upload_…` asserted the queued job carries the request
  host (`likha.test`). The job now carries `Company::host()` (spec: the request host never decides; on the live
  servers the two are the same address). The assertion expects `Company::host()`; see decision 9.
- The first full run (before the `APP_COMPANY_ROWS` switch) also failed `SummaryOverall\SameNumbersTest` (22 vs 21
  statements) and `Chatblast\ChatbotDataSpeedTest` S-207.9 (65 vs 60 cold queries): the company map's cache read and
  row load. With the switch off both pass (checked alone and in the second full run). Base and head SQL were compared
  statement by statement to find them.

## For the reviewer to decide

1. Default-company setting writes stay on the plain key (spec text: "saving from a screen writes the company key").
   The default company reads `company.<co>.<key>` first but writes the plain key unless its company row already
   exists: today's rows stay byte-identical and a rollback loses nothing. A second company always writes its own key.
2. `supply_finance` (answer 5) is a nav-link key, not an app setting: nothing to make per company.
3. Broken route: `DELETE /ads_manager/payment/records` (routes/web.php:614) points to a missing
   `PaymentActivityController::destroyAll`. No route added; the unrouted `truncate()` is company-safe now.
4. `JntV2PipelineController::clearTable` (not one of the four queue actions) refuses with 409 once a server has two
   companies, because its table has no company column. Keep, or give it one in 368b?
5. Warm caches: the chatbot speed/results/problems and owner-private warmers stay shared in 368a (no `--company`
   entry): their numbers are the same for both companies until 368b filters the lists, and their cache keys get the
   company then. Stock warm, Nexus, rts, holds, night, Meta Ads, J&T track sync and AI load do run per company.
6. `chatblast_campaigns.kind` stays unique across companies (it keys botcake_messages.kind); two companies cannot use
   the same campaign kind. Widen in 368b?
7. A widened unique index cannot be rolled back once both companies have the same item (the down migration restores
   the old index). Roll back only before the data move.
8. The scan allow list starts with 838 methods (`scan-allow.php`, "waiting on 368b"); the test fails if a new one
   appears or a converted one is not removed.
9. The JntChecker test edit above: accept, or keep the request host in that one job?
10. `APP_COMPANY_ROWS` (new, off by default) is how 368a stays query-for-query identical; the data move turns it on.
