# 368 result – 368a (stages 0–5 and 7) and amendment 368-1

Branch `feat/368-company-key`, cut from `0dedd97c`, rebased onto `ab596ed5` (main with spec 369, live; 2026-12-11; one
conflict, both slices kept at the end of `qa/stories.md`). Head: see "Head and tests" below.
368a puts the company key everywhere the plan lists, but changes nothing on today's servers: each server has one
company and no company page/user rows. Amendment 368-1 (owner, 2026-12-11; saved outside the repo as
`projects/likha/handoff/368-company-key/AMENDMENT-1.md`) makes the companies N rows instead of two names in code, and
moves the per-company env values into the database. 368b (stage 6, the list filters, ending with an empty scan allow
list) is the next run on this branch.

## Companies are rows (amendment 368-1)

- The list: app_settings rows, one per field, `company.<slug>.name` (a company is listed when it has this row),
  `company.<slug>.url` (site address), `company.<slug>.mail_from_address`, `company.<slug>.mail_from_name`,
  `company.<slug>.ref_prefix` (J&T order reference prefix). Adding a company = adding these rows; no code change
  (`ManyCompaniesTest::test_S_368_1_a_third_company_works_by_rows_only`: page, user, schedule entries, keys, refs,
  `company:check`, by rows only).
- The first two companies are `database/companies.php`: likha (Likha, https://likhaaitech.com, LIKHA), incepxion
  (Incepxion, https://incepxion.pro, LIKHA), the only file outside the tests that names them. The seed migration
  `2026_12_10_368000_seed_company_rows` writes them as rows (insertOrIgnore, so a row changed by hand stays); it sorts
  before the two 368 ALTER migrations. Nothing depends on it having run: a database without company rows uses the same
  file as `config('company.list')`, so the J&T prefix (`LIKHA` on both servers), the read API's site, the Forbeast
  transfer sites and the checklist links are today's values before the seed (`NoCompanyRowsTest`, with APP_COMPANY
  likha and incepxion).
- A company's own values: `company.<slug>.config.<config key>` (e.g. `company.likha.config.services.openai.key`),
  secrets encrypted with `Crypt` (APP_KEY), plain otherwise. `App\Support\CompanyConfig::MOVED` is the list.
- Read order (`CompanyConfig::resolve`): the company's row; else today's env value through config (the server's
  default company only; two non-secret keys, `BOTCAKE_INBOX_URL` and `JNT_LABEL_AFTER_BOOKING`, for every company);
  else empty (another company never borrows; the two order-encode/Astra OpenAI keys fall back to the company's own
  `OPENAI_API_KEY` row, as config/services.php does with env).
- `CompanyConfig::apply()` puts a company's values into `config()` while its work runs (`Company::as`, queued jobs,
  the signed-in user's request through the `ApplyCompanyConfig` web middleware), so the 22 places that read
  `config('services.openai.key')` and the rest need no change. The three direct `env('OPENAI_API_KEY')` /
  `env('ASTRA_ENCODER_API_KEY')` fallbacks (AstraEncoder, MacroChecker, OpenAIAdsAdvisor) now apply to the server's own
  company only.
- The default company's own rows (its `company.<slug>.config.*` values, and the page/user company rows) are read only
  with `APP_COMPANY_ROWS=true`, so with the switch off every value is today's env value. The company list itself
  (`company.<slug>.name/url/ref_prefix`) is read either way, but only where a list is needed (partner sites, the read
  API site check, checklist links, the J&T prefix, `--company`, another company's work): one `Cache::get` per web
  request that needs it (a queue worker or the scheduler keeps it in memory: at most one per 30 seconds), a database
  query only when that cache is empty (then cached for 10 minutes; a database without company rows caches nothing and
  uses `database/companies.php`). Another company's rows are read
  whenever its work runs (it has nothing else).
- `APP_COMPANY` is required. Empty: the listed company whose slug is in the APP_URL host is used so the site keeps
  running, `COMPANY_DEFAULT_MISSING` is logged as critical, and `php artisan company:check` fails (exit 1). Unknown
  (e.g. a typo): used as written, no quiet fallback to another company, and `company:check` fails with the list.
  Tests: `CompanyTest::test_S_368_1_empty_app_company_…`, `…_an_unknown_app_company_…`.
- No code names a company: `Company::LIKHA/INCEPXION/ALL`, `config('company.all')`, the `<NAME>_LIKHA` /
  `<NAME>_INCEPXION` / `APP_URL_<CO>` env map, the APP_URL "incepxion" guess, `ForbeastSite::SITES` and `other()`,
  `SiteIdentity::HOSTS`, `TelesmsOrders::source()`'s pair, the `LIKHA-` J&T reference and remark, the checklist
  `likhaaitech.com` link rule and the AI follow-up prompt's company name now come from the rows. The scan
  `CompanyScanTest::test_S_368_1_no_company_literal_in_app` fails on any string in app/ holding a company slug as a word
  or a company's site address. What it still allows is the product name "Likha" (the app itself, the same on every
  company's server) in 29 files, each listed with its reason, plus one help-text example of a gateway route name
  ("e.g. Incepxion", asserted by an existing test). The 29: the Likha sheet import (command argument `night:import
  likha`, cache keys, summary), the Likha encode (column names), stored keys and protocol names (nav item key `likha`,
  flow field source `likha`, hold reason `likha`, gateway message refs `likha-`, `likha-p-`, `likha-fb-`, push tag
  `likha-chat-`, Astra chat stream events `likha.start/notice/saved`) and screen text. Renaming those would change stored
  rows and what other systems match on; see decision A.

## Env names: moved to company rows, and kept

Moved (37; `company:import-env` copies them; the env line stays the fallback until removed by hand):

| Env name | Row (`<slug>` = the company) | Encrypted |
|---|---|---|
| `FORBEAST_SITE_KEY` | `company.<slug>.config.services.forbeast_site.key` | yes |
| `FORBEAST_SITE_SECRET` | `company.<slug>.config.services.forbeast_site.secret` | yes |
| `FORBEAST_ORDERS_SITE` | `company.<slug>.config.order_encode.forbeast.site` | no |
| `FORBEAST_ORDERS_SINCE` | `company.<slug>.config.order_encode.forbeast.since` | no |
| `INCEPXIONBOT_SITE_KEY` | `company.<slug>.config.services.incepxionbot.site_key` | yes |
| `INCEPXIONBOT_SITE_SECRET` | `company.<slug>.config.services.incepxionbot.site_secret` | yes |
| `INCEPXIONBOT_APP_ID` | `company.<slug>.config.services.incepxionbot.app_id` | no |
| `INCEPXIONBOT_KEY` | `company.<slug>.config.services.incepxionbot.key` | yes |
| `GATEWAY_KEY` | `company.<slug>.config.services.gateway.key` | yes |
| `JNT_API_KEY` | `company.<slug>.config.jnt.credentials.api_key` | yes |
| `JNT_SECRET` | `company.<slug>.config.jnt.credentials.secret` | yes |
| `JNT_CUSTOMERID` | `company.<slug>.config.jnt.credentials.customerid` | no |
| `JNT_ECCOMPANYID` | `company.<slug>.config.jnt.credentials.eccompanyid` | no |
| `JNT_SENDER_NAME` | `company.<slug>.config.jnt.sender.name` | no |
| `JNT_SENDER_PHONE` | `company.<slug>.config.jnt.sender.phone` | no |
| `JNT_SENDER_MOBILE` | `company.<slug>.config.jnt.sender.mobile` | no |
| `JNT_SENDER_PROV` | `company.<slug>.config.jnt.sender.prov` | no |
| `JNT_SENDER_CITY` | `company.<slug>.config.jnt.sender.city` | no |
| `JNT_SENDER_AREA` | `company.<slug>.config.jnt.sender.area` | no |
| `JNT_SENDER_ADDRESS` | `company.<slug>.config.jnt.sender.address` | no |
| `JNT_TRACK_SYNC_AUTO` | `company.<slug>.config.services.jnt.track_sync_auto` | no |
| `JNT_LABEL_AFTER_BOOKING` | `company.<slug>.config.jnt.labels.after_booking` | no |
| `TELESMS_URL` | `company.<slug>.config.services.telesms.url` | no |
| `TELESMS_ORDER_FEED_KEY` | `company.<slug>.config.services.telesms.order_feed_key` | yes |
| `TELESMS_ORDER_FEED_SINCE` | `company.<slug>.config.telesms.order_feed.since` | no |
| `META_ADS_APP_ID` | `company.<slug>.config.services.meta_ads.app_id` | no |
| `META_ADS_APP_SECRET` | `company.<slug>.config.services.meta_ads.app_secret` | yes |
| `META_ADS_CONFIG_ID` | `company.<slug>.config.services.meta_ads.config_id` | no |
| `NEXUS_API_URL` | `company.<slug>.config.services.nexus.url` | no |
| `NEXUS_API_TOKEN` | `company.<slug>.config.services.nexus.token` | yes |
| `NEXUS_STOCK_HISTORY_FROM` | `company.<slug>.config.services.nexus.history_from` | no |
| `BOTCAKE_INBOX_URL` | `company.<slug>.config.services.botcake.inbox_url` | no |
| `OPENAI_API_KEY` | `company.<slug>.config.services.openai.key` | yes |
| `ORDER_ENCODE_OPENAI_KEY` | `company.<slug>.config.services.openai.order_encode_key` | yes |
| `ASTRA_ENCODER_API_KEY` | `company.<slug>.config.services.openai.astra_encoder_key` | yes |
| `MAIL_FROM_ADDRESS` | `company.<slug>.mail_from_address` | no |
| `MAIL_FROM_NAME` | `company.<slug>.mail_from_name` | no |

Kept in env, checked against the code (`CompanyConfig::KEPT`):

| Env name | Why it stays one value per server |
|---|---|
| `INCEPXIONBOT_WEBHOOK_SECRET`, `GATEWAY_WEBHOOK_SECRET` | check inbound gateway webhooks before the page (and so the company) is known |
| `GATEWAY_APP_IDS` | names the gateway apps of inbound echo webhooks, read before the page is known |
| `BOTCAKE_CHAT_KEY` | the shared key Botcake presents on inbound chat calls (BotcakeChatGuard) |
| `STAFF_FEED_KEY`, `RTS_CHECK_KEY`, `ANALYST_RTS_KEY`, `AUTOMATION_KEY`, `CHATBOT_EVENTS_KEY` | inbound keys: the caller presents them, no company is known |
| `STAFF_FEED_BOT_USER_IDS` | user ids of this server's users table, read by the inbound staff feed |
| `APP_NAME` | makes the cache, session, Redis and Horizon prefixes (config/cache.php, database.php, session.php, horizon.php); the company's name is its `company.<slug>.name` row |
| `APP_URL` | the address this server answers on (links, webhooks, cache keys); another company's address is its `url` row |
| `APP_KEY` | encrypts the company rows; never in the database |
| `JNT_PRINT_QUEUE` | a queue name (368a had a per-company line for it; now server-wide like every other queue setting) |

Also server-wide, not in the amendment's list and unchanged: the gateway and incepxionbot base URLs, timeouts,
DB/Redis/queue/log/session/tuning. `FORBEAST_SITE_SECRET` moved, but the inbound signed calls of Forbeast
(`/api/gateway/site/*`) carry no user, so they are checked with the server's own company's secret (its row, else env):
the same as today on a one-company server; inbound calls for a second company on one server are 368b.

## company:import-env (run by hand, never in the deploy hook)

`php artisan company:import-env [--dry-run]` copies the server's current values of the 37 moved names into the default
company's rows: secrets encrypted, `1`/`0` for switches, empty values skipped. It reads them through config (so a cached
config works) and is idempotent (a row with the same value is left alone; a second run prints `set: 0`). It refuses
(exit 1) when `company:check` would fail. Not in `routes/console.php` or any script (`ImportEnvTest` checks). Output,
names and states only, never a value:

```
Company: likha (dry run: nothing is written)
FORBEAST_SITE_KEY            company.likha.config.services.forbeast_site.key          would set (encrypted)
...
TELESMS_ORDER_FEED_SINCE     company.likha.config.telesms.order_feed.since            skip (empty)
OPENAI_API_KEY               company.likha.config.services.openai.key                 would set (encrypted)
MAIL_FROM_ADDRESS            company.likha.mail_from_address                          would set
would set: 15, same: 0, skip (empty): 22
```

Without `--dry-run` the states read `set` / `same` / `skip (empty)`.

## Before deploy, per server

| Server | Env (before deploy) | Rows the deploy writes |
|---|---|---|
| Likha (AWS 52.76.224.105) | `APP_COMPANY=likha`; `APP_COMPANY_ROWS` absent (off) | the six seed rows (likha, incepxion) |
| Incepxion (AWS 47.130.227.170) | `APP_COMPANY=incepxion`; `APP_COMPANY_ROWS` absent (off) | the same six rows |

- No other env change. Every moved env line stays: with the switch off it is still the only source, exactly as today.
- Migrations: `2026_12_10_368100` adds nullable `host_scope` (no index: it is filtered only once a server has a second
  company; 368b adds the index if its list reads need it) to `offline_ads` and `payment_activity_ads_manager`;
  `2026_12_10_368200` adds nullable `host_scope` + index to 25 item/supply/account tables and, on 12 of them, a virtual
  `host_key = COALESCE(host_scope,'')` with the unique index widened to include it; `2026_12_11_368300` writes the six
  company rows. The two ALTER migrations set `lock_wait_timeout = 5` for their session (MySQL only) and restore it:
  if a long report holds a table, the migration stops with a lock wait error instead of queueing every query on that
  table; run `php artisan migrate` again when the report is done (each step skips what is already there). No backfill.
- What changes on deploy day with these settings: on Incepxion's server the AI follow-up prompt says "Marketing head of
  Incepxion" (was "Likha"), checklist text `incepxion.pro/...` becomes a local link (as `likhaaitech.com/...` already
  is), and `order-encode:backtest` uses Incepxion's lists (see "Commands whose host changed"). Nothing else.

## Deploy order (each server, Likha then Incepxion)

1. Add `APP_COMPANY=<slug>` (table above).
2. Deploy as usual (the migrations run).
3. `php artisan company:check` → `APP_COMPANY likha (Likha). Companies: likha, incepxion.` and exit 0. Exit 1 = stop and
   fix the env line.
4. Later, by hand, when the owner says: `php artisan company:import-env --dry-run`, read the names, then
   `php artisan company:import-env`, then once more (expect `set: 0`).
5. Set `APP_COMPANY_ROWS=true` and reload config. The values now come from the rows (the same values). This also turns
   on the page/user company map (one cached read per request); there are no page/user rows until the data move.
6. Only after that has run cleanly: remove the moved env lines if wanted (they are the fallback; nothing needs them
   once the rows are read).

## How S-368.I (no change today) was checked

0. The switch: with `APP_COMPANY_ROWS` off, `Company` reads no page/user row (no query and no cache read for the map),
   and `CompanyConfig` reads no row of the server's own company; every page and user is the server's company and
   `single()` is true (`CompanyTest::test_S_368_I_with_the_rows_switch_off_no_company_row_is_read` and
   `CompanyConfigTest::test_S_368_1_with_the_switch_off_the_default_company_reads_no_row` count 0 queries). Not zero:
   the company list (names, addresses, prefix) is still read where a list is needed (partner sites, the read API site
   check, checklist links, the J&T prefix, `--company`): one `Cache::get` per web request that needs it
   (a queue worker or the scheduler: at most one per 30 seconds), a query only when that cache is empty, and a
   database without company rows caches nothing (it uses `database/companies.php`, so each of those reads is also one
   query).
1. SQL comparison: with no company rows, `Company::scope()` returns the query untouched; the test compares the SQL
   string before and after (`CompanyTest::test_S_368_I_scope_adds_no_sql_without_company_rows`). The same for
   `Company::table('cogs')` and the company models (`ItemTablesTest::test_S_368_I_one_company_reads_add_no_sql`:
   `select * from "cogs"` both ways). `scopeHost()` adds no clause when the server has one company.
2. Deletes: `Company::deleteAll` TRUNCATEs exactly as before when single (`DeleteAllTest::test_S_368_I_…`).
3. Inserts: `hostColumns()` is empty for the default company, so new rows keep `host_scope` NULL like today's rows.
4. Settings: the default company reads and writes the plain key (`CompanySettingTest::test_S_368_I_…`).
5. Credentials: no rows (or the switch off) reads today's config (`CompanyConfigTest::test_S_368_I_…`).
6. Schedule: no `--company` entry with one company (`BackgroundPerCompanyTest::test_S_368_I_…`); today's command lines
   and mutex names are unchanged.
7. Cache keys, labels, error texts and JSON `host` values use `Company::host()`, which is today's APP_URL host for the
   default company (existing tests asserting `…:localhost:` keys pass unchanged).
8. Order refs skip the row read when single (`HostChecksTest::test_S_368_I_…`). The J&T reference prefix is the
   company's `ref_prefix` row, else the one in `database/companies.php`: `LIKHA` for both companies, as today, with or
   without the rows (`NoCompanyRowsTest::test_ref_prefix_is_todays_LIKHA`).
9. Full suite (below).

## Per-company test database cases (tests/Feature/Company, 87 tests + 37 smoke data sets)

One sqlite database with the seeded company rows, Shop L (likha) and Shop I, Shop I2 (incepxion); the server default is
likha; `ManyCompaniesTest` adds a third company (acme) by rows only and runs its cases with two and with three companies.
A (page company), B (user company, context, request host never decides, ensurePage 404), C (blacklists, whitelist,
fee rate, host → company, order refs), D (meta_ads.accounts, rts_projection_rates, jnt_pickup_days_offset, `_all`
page per company, unlisted keys shared), E (same item name = two items with own COGS and item type, unique still
guards one company, stock-in per company, sender check, migration down/up), F (own keys from rows, encrypted secrets,
no borrowing, config() inside a company's work, order goes out with its page company's key), G (own schedule entries at
own times, `--company` runs as that company), H (both directions of delete-all, host_scope tables, single → TRUNCATE,
queued jobs run as their dispatcher's company, queue admin clears logged), I (see above), 368-1 (two/three companies:
own keys, settings, fees, lists, ref prefix; a third company by rows only; import-env; company:check), plus four scans
and the controller smoke test. Stories: `qa/stories.md` Slices 368a and 368-1.

## Done when 1 (php -l and one route per changed controller)

```
for f in $(git diff --name-only --diff-filter=AM 0dedd97c -- '*.php'); do php -l "$f"; done
```
Output: 178 files, each "No syntax errors detected" (0 errors) at the code head. The review found three files that
did not parse (`FinanceController.php:16`,
`PhoneWhitelistController.php:15`, `ValidationListController.php:18`: the statement's `;` was inside the comment);
fixed in `c7602c7a`.

`ControllerSmokeTest`: for each of the 37 controllers changed since 0dedd97c, one route (a GET without parameters
first) as the CEO, on a database built from every migration that runs on sqlite (13 MySQL-only data fixes are
skipped), every outside call faked: no answer is a 500. `QueueManagerController` uses `/queue-manager/history/data`
(its index page runs MySQL-only `JSON_UNQUOTE`, unchanged by 368). Two controllers have no working route since before
368, so only the class is built: `FacebookAdsController` (its route names a missing `fetch()`) and
`PhoneWhitelistController` (no route uses it).

## Commands whose host changed (review item)

- `order-encode:backtest` (OrderEncodeBacktest) builds a `MacroChecker` without a host. Before 368 that meant Likha's
  blacklists and whitelist on both servers (an empty host did not contain "incepxion"); now it means the server's own
  company, so on Incepxion's server the backtest checks with Incepxion's lists. The command itself is unchanged.
- `astra:replay-address-rules` (AstraReplayAddressRules) set the checker's host once from APP_URL; it now sets each
  order's page company before the duplicate-phone check. Same lists as before on a one-company server.

## What was built (files)

- New: `config/company.php`, `app/Support/Company.php` (company list from rows, company of page/user/id/sender, `scope`,
  `scopeHost`, `table`, `deleteAll`, `as`, `served`, `single`, `host`, `url`, `name`, `refPrefix`, `problem`, `allPage`,
  queue context), `app/Support/CompanySetting.php`, `app/Support/CompanyConfig.php` (rows, read order, `apply`),
  `app/Http/Middleware/ApplyCompanyConfig.php`, `app/Services/ValidationLists.php`,
  `app/Models/Concerns/BelongsToCompany.php` (20 models), `app/Console/Concerns/RunsForCompany.php` (13 commands),
  commands `company:sender-check`, `company:check`, `company:import-env`, the three migrations, `database/companies.php`,
  `tests/Feature/Company/*` and `scan-allow.php`.
- Removed: `app/Jobs/ClearLikhaOrders.php` and the stray `AppServiceProvider::deleteAll` (dead code).
- Kept for one release as thin aliases: `FeeSetting::forHost`, `FinanceCategory::forHost`, `PhoneWhitelist::phonesForHost`.
- Changed: 37 controllers, 17 commands, 5 jobs, 42 services, 4 support classes, 27 models, AppServiceProvider,
  `bootstrap/app.php` (middleware), `routes/console.php`, 3 views, `phpunit.xml` (`APP_COMPANY=likha`),
  `tests/TestCase.php` (resets the company statics per test), `qa/stories.md`.
  Full list: `git diff --stat 0dedd97c..HEAD`.
- Existing tests changed: `Jnt\JntCheckerTest` (accepted earlier), `Chatblast\ChatbotLiveScoreboardTest`,
  `OrderEncode\TelesmsOrdersTest`, `NightRun\NightAstraRowJobTest` (their Incepxion case now also sets
  `company.default`, since APP_URL no longer picks the company), `Unit\ChecklistTextTest` (extends `Tests\TestCase`:
  the in-app site host comes from the company list), the 357 race fixture (`SiteRead\RunsRaceChildren`,
  `Fixtures/race_child.php`: the child process gets `APP_COMPANY` and the company list).
- Commits: stages 0 helper (c2b793dd), 1 host checks (eb5f68ed), 2 safe deletes + queue context (64943974), 3 settings
  and `_all` page (95f95d72), 4 credentials (816936d8), 5 item/supply rows (2264883a), queue clear log (c4451a96),
  7 background (02e059a7), read scan (bff3efc1), switch (7f7fde84); amendment: parse fix (c7602c7a), review fixes
  (e913745d), companies as rows (0a5d466d), tests (6fee8276), smoke (f07cab72), wording and checklist (0583dd5d), test fixes
  (86150ce5), smoke list (87ac5b72), result (36ef2d4e); review of 36ef2d4e: no-rows fallback and seed order (278f602e),
  migration reruns (4a7767fa), COGS to CEO copy (2cc62f66), warning (fac00ad0), this file (head).

## Done when 2 (the grep)

`git grep -nP "getHost\(\)|str_contains\([^)]*incepxion|APP_URL" -- app` → only comments, `app/Support/Company.php` and
`app/Support/CompanyConfig.php` (the kept env list). Infrastructure lines that still read `config('app.url')` because
they address this server, not a company: ChatblastChatController and BotcakeChatBlock (our chat API URL),
ChatbotConnections (which webhook is ours), ChatbotSequences (per-server id prefix), Gateways (our events webhook).
`CompanyScanTest` keeps it that way, and `test_S_368_1_no_company_literal_in_app` keeps company names out of app/.

## Deletes that cross companies, allowed by the owner, logged

The queue tables (`jobs`, `failed_jobs`) are shared by every company on a server. Owner's answer to Q4: these may clear
the whole queue for now, every use logged.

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
- Warning: the three queue-manager confirm dialogs now start with "This clears the whole queue for all companies."
  (decision E). The J&T v2 clear-queue route has no screen (no view calls it), so there is no
  dialog to add the warning to.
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
page_settings rows become `_all@incepxion`, their credentials become `company.incepxion.config.*` rows (run
`company:import-env` on Incepxion's server before the move and copy its `company.incepxion.*` rows), and every page and
user gets its company row. Run `php artisan company:sender-check` first: a sender mapped to pages of more than one
company makes its J&T rows count for each.

## Head and tests

Code head: the commit before this file (see `git log`; this file is committed on top). Runs, sqlite `:memory:`,
2026-12-11, no company rows beyond the seed, `APP_COMPANY_ROWS` off (`APP_COMPANY=likha` in phpunit.xml):

| Run | Tests | Assertions | Failures + errors | Skipped |
|---|---|---|---|---|
| 0dedd97c (listed) | 9,113 | – | known 3 | – |
| Full suite on f07cab72, 36 groups, 6 at a time | 9,220 | 292,024 | 32 (below) | 27 |
| Affected groups again at 86150ce5, one at a time (Unit, Chat, NightRun, Company, Jnt, Checklist, SummaryOverall) | 1,525 | 79,879 | 0 | 14 |
| Full suite after the review fixes (fac00ad0 + the first fix-4 version), 36 groups, 4 at a time | 9,237 | 292,114 | 6 (below) | 27 |
| OwnerPrivate and Company again at the code head, one at a time | 602 | 7,543 | 1 (known) | 0 |
| After the rebase onto ab596ed5: Company and Accounts, one at a time | 202 | 765 | 0 | 0 |

Head lists 9,253 tests: 9,129 at ab596ed5 (9,113 + 369's 16; the same known 3) + 124 in tests/Feature/Company (87
tests + 37 smoke data sets). From now on compare against ab596ed5. After the rebase, `php -l` on the 178 PHP files
added or changed since ab596ed5 and on 369's 10: 0 errors. The tree is the pre-rebase head plus exactly 369's 14 files.

The 6 of the run after the review fixes: the known 3 (`ExampleTest`, `ItemTableFitScriptTest::test_every_catalog_
column_id_…`, `SharedPagesBasePinTest` `/owner/private`); `NightRun\AstraReplayCommandTest::test_S_31_3_…` (the
laravel.log flake; 19/19 alone); `OwnerPrivate\JntDateFirstTest` `ceo-30-cogs-save` and `SummaryDaysTest::test_S_326_1_3_…`:
the first fix-4 version added a sqlite `INSERT OR IGNORE`, so on sqlite the COGS to CEO copy ran for the first time and
changed those fixtures. Removed (sqlite keeps today's failing-and-logged copy); both pass in the OwnerPrivate rerun.

The 32 of the full run on f07cab72:

- Known, also at 0dedd97c (3): `ExampleTest`, `ItemTableFitScriptTest::test_every_catalog_column_id_…`,
  `SharedPagesBasePinTest` `/owner/private`.
- Fixed after the run (25): `Unit\ChecklistTextTest` (23; the class needs the app now, 0583dd5d), `ShowRealRouteTest::
  test_S_224_1_5_…` (the gateway help text is back to "e.g. Incepxion"), `NightAstraRowJobTest::test_the_blacklist_scope_
  comes_from_the_app_url` (sets `company.default` with its Incepxion address). All pass in the rerun.
- Parallel flakes that pass alone and in the rerun (4): `Chat\VoiceTest` (3), `NightRun\AstraReplayCommandTest` (it
  checks that laravel.log did not change; another group wrote to it).
- Query budgets: `SummaryOverall\SameNumbersTest` and `Chatblast\ChatbotDataSpeedTest` pass (no extra query with the
  switch off; the company list's one `Cache::get` per request, at most one per 30 seconds in a worker, happens only where a list
  is needed).
- Done when 1: `php -l` on every PHP file added or changed since 0dedd97c: 178 files, 0 errors (at the code head).

## For the reviewer to decide

Accepted in the amendment (no longer open): the JntChecker test edit, the default company writing the plain setting key,
`JntV2PipelineController::clearTable` refusing with more than one company, widening `chatblast_campaigns.kind` in 368b.
Still open from 368a: `supply_finance` is a nav-link key (nothing to make per company); the broken route
`DELETE /ads_manager/payment/records` → missing `PaymentActivityController::destroyAll` (no route added); the warm
caches stay shared until 368b; a widened unique index cannot be rolled back once two companies share an item name; the
scan allow list starts at 838 methods for 368b; `APP_COMPANY_ROWS` is how the code stays query-for-query identical.

Amendment 368-1 decisions, answered in the review of 36ef2d4e:

A. Product name: accepted. The word "Likha" stays in the 29 files listed in `CompanyScanTest::PRODUCT_NAME` (feature
   names, stored keys, protocol names, screen text), plus the gateway help example "e.g. Incepxion".
B. Loud APP_COMPANY: kept as built. No boot failure, `/up` unchanged; `php artisan company:check` becomes a deploy step
   (run by the reviewer).
C. One switch (`APP_COMPANY_ROWS`) for the page/user rows and the default company's config rows: accepted.
D. Incepxion's `ref_prefix` stays `LIKHA`.
E. The queue warning now reads "This clears the whole queue for all companies." (`QueueClearLogTest` asserts it).
F. APP_URL stays the server's own company's address: accepted.
G. The three deploy-day changes on Incepxion's server (AI follow-up prompt, checklist links, backtest lists): accepted;
   the owner will be told.
H. Inbound signed calls and webhooks checked with the server's own company's values: accepted for now.
I. The test edits: accepted.

## Review of 36ef2d4e (fixes)

1. Today's values never depend on migration order or on the seed. The seed migration is now
   `2026_12_10_368000_seed_company_rows` (before `…368100` and `…368200`). With no company rows, the list is
   `database/companies.php` through `config('company.list')`: `refPrefix()` is `LIKHA` for both companies,
   `SiteIdentity::current()` answers the server's company (no 503), `ForbeastSite::sites()`/`other()` still give the
   other site, the checklist links still link both sites, and `company:check` passes. `refPrefix()` also falls back to
   that file's prefix when a company has rows but no `ref_prefix` row. Tests: `NoCompanyRowsTest` (5 tests × APP_COMPANY
   likha and incepxion, app_settings present and empty, the list as `config/company.php` ships it).
2. `2026_12_10_368200`: each step is guarded on what it makes. The unique swap is skipped when the new index exists; on
   MySQL it is one statement, `ALTER TABLE t DROP INDEX old, ADD UNIQUE new (cols…, host_key)` (only `ADD UNIQUE` when
   the old index is not there), so a failed or timed-out run keeps the old unique index and the next `migrate` finishes
   the job; sqlite (tests) keeps the schema-builder path. Tests: `ItemTablesTest::test_a_rerun_after_a_stopped_unique_
   swap_finishes_it`, `…_a_second_run_changes_nothing`, `…_the_mysql_unique_swap_is_one_statement` (the SQL text).
3. Same file: the `host_scope` column and its index are added separately, each when missing (the index by its name);
   `down()` drops an index or column only when it is there and puts the old unique index back with the same one-statement
   swap. Test: `ItemTablesTest::test_down_skips_a_missing_index`.
4. `OwnerPrivateController::mirrorMissingCogsToCogsCeo` reads `Company::table('cogs')` (the current company's rows) and
   writes `host_scope` for a company other than the server's (none for the server's own, so with one company the
   statement is today's, with `CURRENT_TIMESTAMP` for `NOW()`). Postgres: `ON CONFLICT (item_name, date, host_key)`.
   On the tests' sqlite the statement still fails and is logged, as before 368 (two OwnerPrivate fixtures were built on
   that), so `CogsCeoMirrorTest` (4) reads the statement the copy sends (`DB::pretend`): one company sends today's
   statement, another company reads only its own cogs rows and writes its `host_scope`, the default company reads its
   own rows only and writes none, and the postgres conflict key. Scan allow list: `mirrorMissingCogsToCogsCeo` is no longer listed; `mirrorCogsSql` (the INSERT text
   only) is, with its reason.
5. The cache-read statements above are corrected: with the switch off there is no page/user/config row read, but the
   company list costs one `Cache::get` per request that needs it (a worker: at most one per 30 seconds).
