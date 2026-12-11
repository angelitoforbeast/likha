# 368 plan: company key

Branch `feat/368-company-key` from `0dedd97c`. Spec `docs/specs/368-company-key.md`. Line numbers are at `0dedd97c`.
Tokens: `likha`, `incepxion`. "co" below = a company token.

## 1. The Company helper

One class `App\Support\Company` (plus two small siblings for settings and credentials). Nothing else decides a company.

### 1.1 Default
- `config/company.php`: `'default' => env('APP_COMPANY', 'likha')`, `'all' => ['likha', 'incepxion']`.
- `Company::default()` returns it; an unknown value falls back to `likha` (same as `FeeSetting::getRate`'s fallback today,
  so a test host `localhost` keeps reading the `likha` rows exactly as now).
- No `APP_COMPANY` line on a server = `likha`. Incepxion's env must get `APP_COMPANY=incepxion` BEFORE this deploys
  (today Incepxion is chosen by the host `incepxion.pro`; see risks R1).

### 1.2 The page's company
- Row: `page_settings (page_name, provider 'site', key 'company', value likha|incepxion, active 1)`.
- `site.company` goes into `PageSettings::SYSTEM_KEYS` (not editable in the grid, S-368.A).
- `Company::ofPage(string $pageName): string` = the row's value, else `default()`. Case-insensitive, through the
  same spellings `PageSettings` already uses for `macro_output.PAGE`.
- `Company::ofPageId(string $pageId)`: page id → page name via `BotcakeChat::pageMap()` (page_settings
  `botcake/page_id`, active), then `ofPage`. An id not in the map → `default()`.
- `Company::pages(co)`: the page names whose row says `co`; `Company::foreignPages(co)`: the page names whose row
  says another company. Both also as page ids (`pageIds`, `foreignPageIds`).

### 1.3 The user's company
- Row: `app_settings company.user.<id>` = `likha|incepxion`. `Company::ofUser(?User)`: the row, else `default()`.
- `Company::current()`: inside `Company::as(co, fn)` → that co; else the signed-in user's company; else `default()`.
  Never from the request host, a query string or a form field (threat model).
- `Company::as(co, callable)` sets the context for a job/command/row run and restores it after (try/finally).

### 1.4 Filtering a query by the company's pages
`Company::scope($query, string $column, ?string $co = null, string $kind = 'name')`, for Builder and Eloquent:
- `co` is `default()` → `whereNotIn($column, foreignPages(co))`; when `foreignPages` is empty → **no clause at all**.
- any other `co` → `whereIn($column, pages(co))` (empty list → `whereRaw('1 = 0')`).
- `kind = 'id'` uses the page-id lists. `kind = 'sender'` (J&T rows) uses the senders of the company's pages from
  `page_sender_mappings` (see Q2).
- `Company::scopeHost($query, $column = 'host_scope', ?co)`: small tables. Default co → `(host_scope = co OR host_scope
  IS NULL)`; other co → `host_scope = co`. Today's existing host_scope tables already hold explicit values; the new
  host_scope columns are nullable, NULL = the server's default company (Q3).

Why "not in the other company's pages" for the default company: on today's servers there is no `site/company` row, so
every query is byte-for-byte the same SQL as now (S-368.I), with no 100–245-name `IN` list on the 63M-row tables.
After the data move the Incepxion server (default `incepxion`) gets one `site/company = likha` row per Likha page, and
Likha users get `company.user.<id> = likha`.

### 1.5 Caching
- Per request/job: a static array memo (`Company::flush()` in tests and after writes).
- Cross-request: `Cache::remember('company:pages:v1', 600, …)` holding `{co: [names], ids: {co: [ids]}}`. Forgotten by
  `PageSettings` when a `site/company` row or a `botcake/page_id` row changes (it already forgets `BotcakeChat::pageMap`).
- User company: memo per request only (one indexed app_settings read).

### 1.6 Settings per company (S-368.D)
`CompanySetting::get(key, default, ?co)`: `company.<co>.<key>`, else the plain `<key>`, else default.
`CompanySetting::set(key, value, ?co)`: writes `company.<co>.<key>`. Only for the keys in list 2.5; every reader of a
listed key moves in the same commit (a plain `AppSetting::get` of a listed key fails the scan test).

### 1.7 Credentials per company (S-368.F)
`CompanyConfig::get('services.forbeast_site.key', ?co)`: reads the config value for `co` from a new config block
`config/company.php 'credentials' => [co => [...]]` filled from env lines with the company in the name
(`FORBEAST_SITE_KEY_LIKHA`, …). Empty for `co` and `co === default()` → today's config value (today's env names).
Config stays cacheable (`config:cache`); no `env()` outside config.

### 1.8 The `_all` page_settings rows
The reserved page `_all` (`ChatblastSetupCheck::ALL_PAGE`, 28 uses in 19 files: Botcake accounts, chatblast setup
names, AI site defaults, failover, table sources, webhook destinations, FacebookName, PageTransfers…) holds settings
"for all pages". Both companies have their own today. `Company::allPage(?co)` = `_all` for the default company and
`_all@<co>` for another; every `ALL_PAGE` reader goes through it (stage 3). Today: always `_all`, no change. The data
move renames Likha's `_all` rows to `_all@likha`. `_all@…` is excluded wherever `_all` is excluded today
(`PageSettings`, `PageSettingsGrid`, BotcakeSetupDelivered.php:21, ChatbotController.php:963).

## 2. The full lists

Story tags: A page company, B user filters, C host checks, D settings, E products/COGS, F credentials, G background,
H deletes. "Infra" = stays as it is and is listed in the result as an allowed line.

### 2.1 Site checks (request host, APP_URL, `str_contains(…incepxion)`, SiteIdentity, host_scope reads) – 52 items

| # | file:line | Today | Change | Story |
|---|---|---|---|---|
| 1 | app/Models/FeeSetting.php:31 `getRate($key,$host,$date)` | host → scope | `getRate($key, string $co, $date)`; callers pass a company | C |
| 2 | app/Models/FeeSetting.php:52 `forHost` | host → scope | `forCompany(co)` | C |
| 3 | app/Models/PhoneWhitelist.php:29 `phonesForHost` | host → scope | `phonesFor(co)` | C |
| 4 | app/Models/FinanceCategory.php:30 `forHost` | host → scope | `forCompany(co)` | C |
| 5 | app/Http/Controllers/FeeSettingController.php:12-15, 28-29, 43, 47, 76 | request host | `Company::current()` | C/B |
| 6 | app/Http/Controllers/FinanceController.php:16 (scope), 38, 54, 90, 134, 193, 215 | request host | `Company::current()` | C/B |
| 7 | app/Http/Controllers/PhoneWhitelistController.php:15, 55, 79, 89 | request host | `Company::current()` | C/B |
| 8 | app/Http/Controllers/ValidationListController.php:18 (scope), 58, 80, 87, 111, 133, 140, 164, 186, 193, 218, 240, 247 | request host | `Company::current()` | C/B |
| 9 | app/Http/Controllers/MacroOutputController.php:428, 432-446 | host → whitelist + 3 blacklists | the row's page company (`Company::ofPage($row->PAGE)`) | C |
| 10 | app/Http/Controllers/MacroOutputController.php:658, 662-676 | same, second screen | same | C |
| 11 | app/Services/MacroChecker.php:955 `setHost`, 1159-1165 | host → refs | `setCompany(co)`; refs cached per co | C |
| 12 | app/Services/AiCheckerRowRunner.php:54 (`processRow(..., $host)`) | host passed down | company of the row's page | C |
| 13 | app/Services/AstraEncoder.php:446 `$mc->setHost($this->host)` | host | company of the row's page | C |
| 14 | app/Http/Controllers/MacroCheckerController.php:190 | request host → row runner | row's page company | C |
| 15 | app/Jobs/RunSpotAstra.php:52 | `config('app.url')` | row's page company | C |
| 16 | app/Jobs/RunNightAstraRow.php:133-136 | app.url | row's page company | C/G |
| 17 | app/Services/OrderEncode/FlowEncode.php:178 | app.url | page company of the flow's page | C |
| 18 | app/Console/Commands/AstraDryRun.php:147 | app.url | `--company` option, default `default()` | C |
| 19 | app/Console/Commands/AstraReplayAddressRules.php:92-94 | app.url | per row's page company | C |
| 20 | app/Services/OrderEncode/Duplicates.php:100 | app.url → whitelist | page company of the order | C |
| 21 | app/Services/OrderEncode/ForbeastOrders.php:74-79 (`ForbeastSite::self()`) | ref site from app.url | page company (order ref `<co>-mo-<id>`); `FORBEAST_ORDERS_SITE` config (config/order_encode.php:35-36) still wins when set | C |
| 22 | app/Services/OrderEncode/TelesmsOrders.php:567-572 | ref site else app.url | ref site else page company | C/F |
| 23 | app/Services/Chatbot/ForbeastSite.php:83-88 `self()` | app.url | `self(?co)` = `co ?? Company::current()`; `other()` unchanged | C |
| 24 | app/Services/Chatbot/PageTransfers.php:134 | `other(self())` | `other(ofPage(page))` | C |
| 25 | app/Http/Controllers/ChatbotOwnersController.php:60, 101 | `self()` fallback | `Company::current()` | C/B |
| 26 | app/Http/Controllers/ItemController.php:89-93 | request host → fees | `Company::current()` | C/E |
| 27 | app/Http/Controllers/JntCheckerController.php:149 → app/Services/Jnt/JntCheckerMatcher.php:138-141 | host stored on the run | store company on the run (existing host field holds the token) | C |
| 28 | app/Http/Controllers/JntRemittanceController.php:18, 34, 58-60, 74, 222 | host | `Company::current()` | C |
| 29 | app/Http/Controllers/JntSupplyController.php:596-599 | host | `Company::current()` | C |
| 30 | app/Http/Controllers/SummaryOverallController.php:137-141 | host | `Company::current()` | C |
| 31 | app/Http/Controllers/AdsManagerCampaignsController.php:1872-1875 | host | `Company::current()` | C |
| 32 | app/Http/Controllers/OwnerPrivateController.php:333 (`'host'` in a cache key/params) | host | company | C/G |
| 33 | OwnerPrivateController.php:400-404 | host → fees | company | C |
| 34 | OwnerPrivateController.php:520-531 | host → fees | company | C |
| 35 | OwnerPrivateController.php:1789-1814 | host → fees | company | C |
| 36 | OwnerPrivateController.php:2291 `FeeSetting::forHost` | host | `forCompany` | C |
| 37 | OwnerPrivateController.php:3945-3956 | host → fees | company | C |
| 38 | OwnerPrivateController.php:4482-4484 | host → forHost | company | C |
| 39 | OwnerPrivateController.php:4971-4981, 5203 (cache key `owner_daily_jnt_v2:<host>`) | host | company in fees and key | C/G |
| 40 | app/Services/NavBadgeService.php:100-111 | host → fee_settings scope | `Company::current()` | C/B |
| 41 | app/Services/ItemStockService.php:49, 267 (`hostOverride ?? request host`), 428-439 (warm from APP_URL), 791 (cache key host) | host in cache keys | company in cache keys; warm runs per company | E/G |
| 42 | app/Services/MetaAds/Connections.php:44-52 (app domain, callback from APP_URL) | APP_URL | company base URL (`CompanyConfig url`, falls back to APP_URL) | F |
| 43 | resources/views/chatbot/live.blade.php:7 (site name by APP_URL) | APP_URL | `Company::current()` label | C |
| 44 | app/Services/SiteRead/SiteIdentity.php:7-22 + app/Http/Middleware/SiteReadGuard.php:62 | exact host list from APP_URL | Infra until the cutover spec: the signed read API answers for the server. Listed in the result (see Q-note N3) | infra |
| 45 | app/Services/Chatbot/ChatbotConnections.php:434 (`$ours` host from APP_URL) | which webhook is ours | infra; after cutover becomes the list of company hosts | infra |
| 46 | app/Services/Chatbot/ChatbotSequences.php:549 (sha1(app.url) prefix) | per-server id prefix | infra (one server = one prefix) | infra |
| 47 | app/Services/Chatbot/Gateways.php:90 (events URL) | webhook URL | infra | infra |
| 48 | app/Services/BotcakeChatBlock.php:87, app/Http/Controllers/ChatblastChatController.php:140 | our API URL | infra | infra |
| 49 | config/app.php:55, config/filesystems.php:44, config/mail.php:49 | framework | infra | infra |
| 50 | resources/views: access/blocked:22, astra/index:82, components/sidebar:35, layouts/chatblast:101 (`url('/')`) | links home | infra (current host) | infra |
| 51 | app/Http/Middleware/AllowedIpMiddleware.php:35-36, app/Support/AccessRule.php:38-40,107, app/Support/NavAccess.php:19 (CEO bypass) | path/IP bypass | unchanged code: the bypass only opens paths; the data on every path is filtered by the user's company (B). Tests prove a likha CEO sees no incepxion row | B |
| 52 | app/Services/Jnt/JntAutoTrackSync.php:72 (no JNT creds = Incepxion) | env presence | `CompanyConfig` J&T creds of the company | F/G |

Comments mentioning hosts (RunNightAstraRow:133, ForbeastOrders:74, TelesmsOrders:567, config/order_encode.php:35) are
rewritten with the code. The "incepxionbot" literals (Gateways, ChatEchoes, LiveFeed, ReplyLife, views…) are the second
gateway's name, not a site check: unchanged.

### 2.2 Background work that runs across all pages – 47 schedule entries (routes/console.php) + pools

"Per row" = it already loops pages/rows; the fix is that each row uses its page's company (credentials, fees,
blacklists), done by C/F, no loop change. "Per company" = it computes one shared result; it runs once per company
(`--company=<co>`, only added for a company other than the default so today's command lines and mutex names stay the
same) and writes per-company results.

| line | entry | Kind | Change | Story |
|---|---|---|---|---|
| 32 | holds:snapshot (time from `hold_snapshot_time`) | per company | one entry per company at its own time; snapshot rows get host_scope | G/E/D |
| 50 | night:import macro/likha 1/2 (NightRunSettings) | per company | the importers write sheet rows; per-company sheet settings (gsheet settings rows get host_scope) | G/D |
| 69 | night:astra-tick | per company | night_* keys per company; rows by page company | G/D |
| 77 | supply:refresh-primary-items | per company | daily_page_primary_item is per page: per row; COGS read per company | G/E |
| 84 | checklist:ai-followups | per user (tasks) | no change (tasks belong to users) | — |
| 92 | staff-events:prune | global prune by age | infra | — |
| 99 | chatbot:resume-skipped | per row | none | G |
| 104 | chatbot:sequence-tick | per row | none | G |
| 110 | chatbot:speed-warm | per company | cache key with company; warm each company | G |
| 118 | chatbot:content-check | per page | item/price check reads the page company's items | G/E |
| 125 | chatbot:results-warm | per company | cache key with company | G |
| 133 | chatbot:problems-warm | per company | cache key with company (banner per company) | G |
| 142 | owner-private:warm | per company | cache key with company (already has host in some keys) | G |
| 149 | chatbot:replied-backfill | per row | none | G |
| 155, 163 | botcake:setup-check --all / --chatblast | per page | none | G |
| 172 | chatbot:connections-check | per page | gateway site key by page company | G/F |
| 177 | botcake:setup-delivered | per page | none | G |
| 182 | botcake:accounts-check | per account | Botcake accounts live in the `_all` page_settings rows (BotcakeAccounts.php:27): per company through `Company::allPage()` (1.8) | G/B |
| 189 | botcake:image-flow-check --all | per page | none | G |
| 196 | jnt:prune-labels | by age | infra | — |
| 202 | botcake:prune-chats | by age | infra | — |
| 213, 220 | botcake:sync-customers (+ --full) | per page | none | G |
| 229 | chatblast:auto | per campaign | chatblast_campaigns host_scope; send by page | G |
| 236 | chatblast:broadcast-feed | per row | none | G |
| 243 | chatbot:forbeast-watch | per page | gateway creds by page company | G/F |
| 249 | server:cpu-steal | server | infra | — |
| 256 | job SendChatbotAiUsage | per page | usage posted with the page company's site key (S-368.F case) | G/F |
| 260 | chatbot:ai-load | per company | site key per company; load stored per company | G/F |
| 270 | horizon:snapshot | server | infra | — |
| 274 | jnt:track-sync-auto | per company | J&T creds per company; `jnt_track_sync_auto` setting per company | G/F/D |
| 282 | rts:learn | per company | `rts_projection_rates` per company (S-368.D case) | G/D |
| 290 | rts:daily-estimate | per page+item | reads rates of the page company | G |
| 298, 303 | order-encode:compare / compare-final | per row | none | G |
| 309 | order-encode:forbeast-resume | per gateway | probe per company key | G/F |
| 315 | telesms:orders-resume | per company key | probe per company key | G/F |
| 321 | order-encode:notes-build | per order | address_notes shared (spec) | — |
| 331, 339 | meta-ads:sync / meta-ads:hourly (schedule, interval from settings) | per company | accounts/schedule/interval per company | G/D |
| 348 | meta-ads:account-health | per company | `meta_ads.account_health` per company | G/D |
| 355 | ads:data-health --record | per company | `meta_ads.data_health/first_seen` per company | G/D |
| 362, 368 | nexus:sync-stock (+ --days=7) | Likha only (Nexus creds) | runs for the company that has Nexus creds; nexus_stock_ins host_scope; `nexus_stock_*` keys per company | G/E/F |
| 375, 382 | stock:warm (+ --closed-days=7) | per company | cache keys with company (item 41) | G/E |

Long-running pools (supervisor, not schedule): `chatbot:ai-pool`, `botcake:send-pool`, `botcake:reply-pool`,
`chatbot:sequence-pool`: per row; each row's AI usage and gateway creds come from its page company. No loop change.

Totals: 47 schedule lines (42 commands after merging pairs) + 4 pools; 20 need per-company work, 22 per row only, 9 infra/none.

### 2.3 Delete-all / truncate actions – 15 items

| # | file:line | Action | Change | Story |
|---|---|---|---|---|
| 1 | app/Http/Controllers/MacroGsheetController.php:260-262 `deleteAll` (route web.php:1205) | `MacroOutput::truncate()` | `Company::scope(MacroOutput::query(), 'PAGE')->delete()` in id chunks; no TRUNCATE | H |
| 2 | app/Jobs/ClearLikhaOrders.php:24 | truncate macro_output | no dispatcher in the code (dead): same change, or delete the job (ask in result) | H |
| 3 | app/Providers/AppServiceProvider.php:45-48 `deleteAll()` | truncate macro_output | a stray controller method inside the provider, no route: remove | H |
| 4 | app/Http/Controllers/LikhaOrderImportController.php:136 (`DELETE /likha_order/view`, web.php:1109) | `LikhaOrder::truncate()` | scoped delete by `page_name` | H |
| 5 | app/Http/Controllers/CancelDetectorImportController.php:130 | `CancelDetector::truncate()` before import | scoped delete by `page_name` | H |
| 6 | app/Http/Controllers/ConversationTrackerImportController.php:113 | `ConversationTracker::truncate()` | scoped delete by `page_name` | H |
| 7 | app/Http/Controllers/OfflineAdController.php:65-67 (web.php:1264) | `OfflineAd::truncate()` | offline_ads gets host_scope; scoped delete | H/E |
| 8 | app/Http/Controllers/FacebookAdsController.php:65-67 | `OfflineAd::truncate()` | same | H |
| 9 | app/Http/Controllers/PaymentActivityController.php:266-268 `truncate()` | truncate payment_activity_ads_manager | table gets host_scope (or filter by the company's ad accounts); scoped delete. Note: route web.php:614 names `destroyAll`, which does not exist; `truncate()` has no route | H |
| 10 | app/Http/Controllers/JntV2PipelineController.php:130-154 `clearTable` (web.php:1351) | TRUNCATE from_jnts_2_staging / winners | shared work tables: allowed only when no run of the other company is in them; else refuse with a message | H |
| 11 | app/Jobs/ConsolidateAndMergeJntV2Run.php:454-484, app/Jobs/MaterializeWinnersV2Pipeline.php:68 | TRUNCATE staging/winners "if only this run" | the existing "only this run's rows" check already protects other runs: keep, add a test with a second company's run | H |
| 12 | app/Http/Controllers/QueueManagerController.php:203-258 (clear-pending, clear-failed, nuclear-reset; web.php:1360-1362) | truncate jobs / failed_jobs | infra shared by both companies (Q4) | H/infra |
| 13 | app/Http/Controllers/JntUploadV2Controller.php:171-183 `clearQueue` (web.php:1329) | truncate jobs, failed_jobs | same as 12 (Q4) | H/infra |
| 14 | app/Http/Controllers/ItemCogsController.php:202, OwnerPrivateController.php:3399-3401 | delete cogs by item+date | add `host_scope` condition | E/H |
| 15 | app/Http/Controllers/MacroImportController.php:159-162 `deleteAll` | comment only, deletes nothing | none | — |

### 2.4 Product / item / category / price / COGS / stock tables and readers

There is no `items` table: an item is its name/key string. So every item table needs the company, or the same item
name in both companies is one row (S-368.E).

Tables (16 get a nullable `host_scope`, NULL = default company; 4 are per page already):

| Table | Company by | Unique index to widen |
|---|---|---|
| cogs, cogs_ceo | new host_scope | (item_name, date) if unique → + host_scope |
| item_categories, item_category_assignments | new host_scope | category name / (item_key) |
| item_class_rules, item_class_thresholds | new host_scope | check at build |
| item_images | new host_scope | item_name |
| item_supplier_quotes, item_supplier_quote_history | new host_scope | (item_key, …) |
| item_type_mappings | new host_scope | item_name |
| item_hold_snapshots, hold_snapshot_logs | new host_scope | (date, item_key) |
| item_edit_logs | page_name when set, else new host_scope | — |
| nexus_stock_ins | new host_scope | check at build |
| suppliers, supply_orders (+ supply_order_items, supply_payments, supply_payment_receipts through the order), supply_settings, supply_item_settings, supply_finance_logs, supply_excluded_pages (page_name) | new host_scope on parents | check at build |
| page_item_settings, page_item_settings_log, daily_page_primary_item, cpp_snapshots | page_name / page_key: per page already | — |
| from_jnts, from_jnts_2 (stock and COGS joins) | sender → page_sender_mappings → page (Q2) | — |

Readers (file: count of lines that read these tables, `git grep` at 0dedd97c): OwnerPrivateController 120,
ItemController 67, SupplyFinanceController 59, JntSupplyController 37, SummaryOverallController 13,
ItemStockService 12, ItemTypeMappingController 12, ItemCogsController 10, AdsManagerCampaignsController 9,
DailyPrimaryItemService 7, CPPController 7, RtsProjection 5, MetaAds/HourlySpend 4, ItemHoldSnapshotController 4,
AdsDailyOutputController 4, SuggestItemCategories 4, CogsSyncFromMacro 4, ItemSettingsLog 3, HoldService 3,
JntWaybillPrintController 3, NavMenu 2, ItemEditLog 2, ItemBaseKey 2, AccessRule 2, PageDayClaudeActionService 2,
NavBadgeService 2, ItemAliasResolver 2, Chatbot/PageExpectedItem 2, LiveSupplyOrders 1, SupplyFinanceLog 1,
Nexus/StockInSync 1, MetaAds/HourlyTimeline 1, AnalystRts 1, BuildJntWaybillBulkPrint 1, plus the 13 models
(Supply*, Item*, Cogs*) – 47 files. Each gets `Company::scopeHost` (or `scope` for page tables). Writes leave
`host_scope` NULL for the default company (today's rows and new rows look the same) and write the token for any
other company (Q3). The `cogs` unique index `(item_name, date)` (its create migration, line 17) becomes
`(item_name, date, host_scope)`.

COGS of an order (S-368.E case 2): every COGS join (OwnerPrivate, SummaryOverall, AdsManagerCampaigns, RtsProjection,
DailyPrimaryItemService) joins `cogs` on item name AND the order's page company (the default company also matches NULL).

### 2.5 app_settings keys that become per company (`company.<co>.<key>`) – 34 keys (meta_ads.app.* and sync.progress.* counted once)

| Key | Read/written at | Story |
|---|---|---|
| campaigns_cols, daily_summary_cols, owner_private_cols, owner_private_col_format | OwnerColumnSettingsController.php:34-36, 58 (28 uses in the file); app/Support/OwnerPrivateColumns.php (2) | D |
| encoder_checker_1_shift_times | Encoder/Checker1SettingsController.php:28 (KEY_SHIFT, 3 uses) | D |
| item_stock_start | ItemStockService.php:43 | D/E |
| jnt_pickup_days_offset | JntAccountController.php:18, 25; Jobs/CreateJntOrder.php:141; Jobs/ProcessJntCreateOrdersBatch.php:130-131 | D (spec case) |
| jnt_sender_default_columns | PageSenderMappingController.php:13, 55 | D |
| meta_ads.accounts, .schedule, .interval_minutes, .write_mode? (see Q5), .sync.progress.* | Services/MetaAds/Sync.php:21-34, 439 | D (spec case: accounts) |
| meta_ads.account_health | MetaAds/AccountHealth.php:21 | D |
| meta_ads.data_health, meta_ads.first_seen | MetaAds/DataHealth.php:27-28 | D |
| meta_ads.app.* (Incepxion-only) | MetaAds/AppConfig.php:17 (4 uses) | D/F |
| nav.299_chat_before | not found as a literal in app/ at 0dedd97c (built from parts or no reader): checked at build, reported | D |
| rts_projection_rates | RtsProjection.php:20 (5 uses) | D (spec case) |
| night_macro_import_enabled, night_likha_import_enabled, night_astra_enabled, night_import_time_1/2, night_astra_time, night_astra_stop_time, night_astra_max_rows | app/Support/NightRunSettings.php:16-22, 59-92; NightRunController.php:37-57; NightAstraRun.php:149-528; NightRunSummary.php:33-279; routes/console.php:41-69 | D/G |
| nexus_stock_last_synced_at, _synced_through, _last_error, _pending_days, _unconfirmed_empty, _daily_pass, _history_done_from | Services/Nexus/StockInSync.php:38-48 | D/G |
| hold_snapshot_time | routes/console.php:17-23; ItemHoldSnapshotController.php:79, 101 | D/G |

Also per company by the spec's "Per company" row (supply finance, J&T), not in its key list: `supply_finance`
(JntSupplyController / SupplyAccess), `supply_dlo_color_rules`, `ui_supply_table_state` (JntSupplyController.php:1033,
1088, 1231-1269), `jnt_track_sync_auto` (JntAutoTrackSync.php:23), `stock_returned_source`
(Stock/ReturnedSources.php:15). Proposed per company too (Q5). Everything else in app_settings stays shared.

### 2.6 Credentials read from env that become per company (`<NAME>_<CO>`, fallback to today's name for the default) – 22 env names

| Env (config key) | Readers | Story |
|---|---|---|
| FORBEAST_SITE_KEY, FORBEAST_SITE_SECRET (config/services.php:399-402) | Chatbot/Gateways.php:50-51 → ForbeastSite.php:61-67,177, ChatbotAiUsage.php:34-125, ChatbotAiLoad.php:120-122 | F |
| INCEPXIONBOT_SITE_KEY, INCEPXIONBOT_SITE_SECRET (services.php:392-393) | Gateways.php:41-45 → same readers | F |
| TELESMS_URL, TELESMS_ORDER_FEED_KEY (services.php:407-409) | OrderEncode/TelesmsOrders.php (3), Chatbot/WebhookDestinations.php:64-66 | F |
| JNT_ECCOMPANYID, JNT_CUSTOMERID, JNT_SECRET, JNT_API_KEY (config/jnt.php:9-12) | Jnt/JntClient.php:31-86, JntOrderQueryClient.php:20-22, JntWaybillClient.php:20-22, JntPayloadBuilder.php:25-26, JntShipmentController.php:93-94, JntAutoTrackSync.php:72 | F |
| JNT_SENDER_NAME/PHONE/MOBILE/PROV/CITY/AREA/ADDRESS (config/jnt.php:64-70) | JntPayloadBuilder and senders | F |
| META_ADS_APP_ID, META_ADS_APP_SECRET, META_ADS_CONFIG_ID (services.php:52-54) | MetaAds/AppConfig.php (4, DB value first), MetaAds/Graph.php | F |
| NEXUS_API_URL, NEXUS_API_TOKEN (services.php:41-42) | Nexus/StockInSync.php (8), ItemStockService.php (3) | F/E |

Plus `JNT_PRINT_QUEUE`, `JNT_LABEL_AFTER_BOOKING` (the two 367 settings, config/jnt.php): per company by the spec;
they pick queues on one server, so on one server they become `CompanyConfig` lookups by the order's page company.
Not per company: GATEWAY_URL/KEY/WEBHOOK_SECRET, INCEPXIONBOT_URL/KEY (the gateways serve both; each page has its
own token), OPENAI/ASTRA keys (AI model settings are shared), BOTCAKE_*, RTS_CHECK_KEY, ANALYST_RTS_KEY,
STAFF_FEED_KEY (server feeds; see N3), VAPID, AWS.

`jnt_accounts` (label, eccompanyid, customerid) are rows: they get host_scope (J&T accounts per company) and
page_jnt_mappings already map a page to an account.

### 2.7 Ids stored inside settings or JSON that the data move must remap (+205,000,000) – change nothing now

| Where | Id kind |
|---|---|
| app_settings `meta_ads.connection.<uid>` (MetaAds/Connections.php:24) | user id in the key |
| app_settings `ai_checker_allowed_user_ids` (Support/AiCheckerAccess.php:18) | user ids in the value |
| app_settings `supply.access.user.<id>` (Support/SupplyAccess.php:25) | user id in the key |
| app_settings `site_read.actors` (SiteRead/SiteReadActors.php:18) | user ids in the value |
| app_settings `company.user.<id>` (new, this spec) | user id in the key |
| env `STAFF_FEED_BOT_USER_IDS` (services.php:425) | user ids |
| page_settings `chatbot/flow_id` rows | chatbot_flows.id (flows shared: only Likha's flows move) |
| chatbot_flows / versions graph JSON: `sequence_id` (Chatbot/FlowGraph.php:244-247) and any go-to-flow node | chatbot_sequences.id, chatbot_flows.id |
| address_notes.order_ids (text) | macro_output ids |
| chatbot_replies.message_ids (json) | message ids (check at move: FB mids or our ids) |
| botcake_psids.ad_ids (json) | FB ad ids (not ours: no remap, listed to be sure) |
| order refs `<site>-mo-<id>` sent to Forbeast/TeleSMS | macro_output id in the ref |
| chatblast_campaigns.pages, jnt_waybill_print_runs.pages | page names (no remap), listed |
| nav_link_role_visibility, user_roles | role/nav ids (roles shared: map to Incepxion's ids by name) |

## 3. The scan test (unfiltered reads)

`tests/Feature/Company/CompanyScanTest.php`, no database:
1. Reads every PHP file under `app/Http/Controllers`, `app/Services`, `app/Jobs`, `app/Console/Commands`, `app/Support`.
2. Splits each file into methods with `token_get_all` (function token → matching brace).
3. A method "reads a company table" when it names one of: `macro_output`/`MacroOutput`, `likha_orders`/`LikhaOrder`,
   `chatbot_*` except the shared ones (`chatbot_flows`, `chatbot_flow_versions`, `chatbot_sequences`,
   `chatbot_sequence_steps`), `botcake_*`, `ads_manager*`, `ad_*`, `offline_ads`, `payment_activity_ads_manager`,
   `from_jnts*`, `jnt_*`, `order_encodes`, `page_item_settings*`, `page_day_*`, `cpp_snapshots`,
   `daily_page_primary_item`, `cogs*`, `item_*`, `supply_*`, `suppliers`, `nexus_stock_ins`, `chatblast_campaigns`,
   the Eloquent models of those tables, and the listed app_settings keys / `AppSetting::get` of them.
4. It passes when the method also calls `Company::` / `CompanySetting::` / `CompanyConfig::`, or is in
   `tests/Feature/Company/scan-allow.php` (`'File.php::method' => 'reason'`).
5. A second check: `git grep -nP "getHost\(\)|str_contains\([^)]*incepxion|APP_URL|config\('app\.url'\)" -- app` lines
   must all be in the infra list of 2.1 (items 44-50) or inside `app/Support/Company*.php` (Done when 2).

The allow list starts with every method found today that is not yet converted (generated once, committed). Each stage
deletes its entries. At the end it holds only reviewed infra/by-row reasons (by-id reads like `find($id)` inside a
method that already checked the row's page are allowed with the reason "row checked by Company::ensurePage").

Direct URL → 404 (S-368.B): `Company::ensurePage($pageName)` aborts 404 when the page is not the user's company; used
in every route that takes a row id or page name (macro_output rows, chatbot page screens, J&T rows).

## 4. Stages (smallest safe first; each commit runs its tests and the files around it)

| Stage | Content | Tests |
|---|---|---|
| 0 | `config/company.php`, `Company` (default, ofPage, ofPageId, ofUser, current, as, scope, scopeHost, ensurePage, caches), `site.company` system key | Unit: row likha → likha; no row → default; system key not editable in grid; page_id through the map; user row/no row; `scope()` adds no clause when no foreign pages (SQL string compared) (A, B, I) |
| 1 | Host checks → company (list 2.1 items 1-43, 52), FeeSetting/PhoneWhitelist/FinanceCategory signatures | Two-company sqlite DB: each row gets its company's blacklist, fee rate and order ref prefix (C); existing fee/whitelist/finance/validation tests unchanged |
| 2 | Safe deletes (2.3) | macro_output of both companies, likha deletes all → incepxion rows remain; same for likha_orders, offline_ads, cancel_detectors, conversation_trackers, payment_activity (H) |
| 3 | `CompanySetting` + the keys of 2.5; schedule entries per company only for non-default companies | meta_ads.accounts, rts_projection_rates, jnt_pickup_days_offset (D); `schedule:list` output unchanged with one company (I) |
| 4 | `CompanyConfig` + credentials of 2.6 | likha page order goes out with Likha's key; AI usage under the page's company; J&T creds by page (F); empty `_LIKHA/_INCEPXION` env → today's config (I) |
| 5 | Migrations: nullable `host_scope` (+ widened unique indexes) on the 2.4 tables, ad_accounts, offline_ads, payment_activity_ads_manager, jnt_accounts, chatblast_campaigns, macro_gsheet_settings, likha_order_settings, gsheet_settings; readers of 2.4 | same item name in both companies = two items with own COGS; likha order's COGS/profit use Likha cost; stock moves only the order's company (E); migration up/down on sqlite |
| 6 | List filters (S-368.B), by area, one commit each: macro_output screens; chatbot/botcake screens; ads; J&T; owner private + summary; supply/finance; nav badges; search | likha staff never see an incepxion page (lists, search, direct URL 404); likha CEO sees none; badges count own company (B); allow list shrinks |
| 7 | Background per company (2.2): warm cache keys, holds snapshot, rts, night runs, meta ads, nexus | two companies: each gets its own snapshot/rates/cache (G) |
| 8 | Full suite vs 0dedd97c; Done-when grep; qa/stories.md Slice 368; result file | I |

Size: about 2,400 controller lines (106 files) and 2,600 service/job lines (304 files) name a company table today.
Stage 6 is most of the work (Q1).

## 5. Risks (S-368.I first)

- R1 **Incepxion without `APP_COMPANY=incepxion`** reads the `likha` fee rates, blacklists and whitelist (today it gets
  `incepxion` from the host). The env line must be on Incepxion before the deploy; the result lists it first. A boot
  guard could refuse a host containing `incepxion` with default `likha` — proposed in the result, not built unless asked.
- R2 Tests run on host `localhost` → `likha` today; default `likha` keeps them identical.
- R3 `scope()` must add no SQL when no foreign page exists; a test compares the SQL. Otherwise query plans on the big
  tables could change.
- R4 Schedule: adding `--company` to today's entries would rename their mutexes (one overlap possible at deploy). Only
  non-default companies get the option.
- R5 New `host_scope` columns: nullable, no backfill; MySQL 8 adds them INSTANT. Widening a unique index is a rebuild:
  only on small tables (cogs, items, supply); sizes checked by the deployer before the deploy (read-only count).
- R6 Case/spelling of page names: macro_output.PAGE is matched case-insensitively today; `pages()` lists use the
  recorded spellings; MySQL's `_ci` collation makes `IN/NOT IN` case-insensitive, sqlite tests use `COLLATE NOCASE`.
- R7 page ids not in the page map fall to the default company. The map is `BotcakeChat::pageMap()` (active
  `botcake/page_id` rows only); a page with no such row, or an old id, is unmapped. After the move, every Likha page id
  must be mapped (data-move check), else Likha rows show to Incepxion. Stage 0 checks whether gateway-only pages carry
  a page id elsewhere (`forbeast.*` rows) and adds it to the map if so.
- R8 Cache keys that gain a company: the first request after deploy recomputes (one slow load per warm cache).
- R9 Writes of listed settings go to `company.<default>.<key>` after deploy; a rollback to 0dedd97c would read the
  old plain key (stale value). Result lists this.
- R10 Order refs keep `likha-mo-<id>` / `incepxion-mo-<id>` from the page company: same as today on each server.

## 6. Notes for the reviewer (spec points)

- N1 Route `DELETE /ads_manager/payment/records` (web.php:614) points to `destroyAll`, which does not exist in
  PaymentActivityController; `truncate()` (line 266) has no route. `ClearLikhaOrders` is never dispatched;
  `AppServiceProvider::deleteAll` is a stray method. Proposed: fix the route to a scoped delete, remove the two dead ones.
- N2 `from_jnts` has no page column; its company comes from the sender (Q2).
- N3 SiteIdentity / SiteReadGuard (357 signed API) and the server feeds (RTS check, analyst RTS, staff feed) answer for
  the server, by design "never from the request". Kept as infra here; the cutover spec decides per-company keys.
- N4 `nav.299_chat_before` has no literal reader in app/ at 0dedd97c.

## 7. Questions (recommended answer in brackets)

1. Size: about 5,000 lines in 410 files name a company table; stage 6 (list filters) is most of it. Ship 368 as two
   releases from this branch: 368a = stages 0-5 and 7 (helper, host checks, deletes, settings, credentials, products,
   background; all no-ops on today's servers) and 368b = stage 6 with an empty scan allow list? Both before the data
   move. [Yes]
2. J&T rows (`from_jnts`, `from_jnts_2`) have no page: company by `sender` → `page_sender_mappings` → page. OK, with a
   check that lists any sender mapped to pages of both companies (expected 0)? [Yes]
3. New `host_scope` columns nullable, NULL = the server's default company (no backfill, instant ALTER, today's rows
   unchanged; the data move writes `likha`)? [Yes]
4. Queue admin (clear pending/failed, nuclear reset, J&T v2 clear-queue) empties `jobs`/`failed_jobs`, shared by both
   companies on one server. Keep them whole-table as infrastructure with a "clears both companies' queue" warning,
   instead of an exception to "deletes only the company's rows"? [Yes, keep whole-table, warn, list in the result]
5. app_settings keys not in the spec list but company-specific by the spec's "Per company" row: `supply_finance`,
   `supply_dlo_color_rules`, `ui_supply_table_state`, `jnt_track_sync_auto`, `stock_returned_source`,
   `meta_ads.write_mode`. Per company too? [Yes; every other key stays shared]
