# 381 result

Branch `fix/381-company-leaks-sweep`, rebased onto `37db43e8` (GitHub main, live on both servers). Nothing was pushed or
deployed. The head SHA is the commit that adds this version of the file (`git log -1`). Amendment 381-1 (custom field
names and tag names are shared like flows; their values stay per company) is part of the spec.

Rounds:
- **1. The plan.** Approved with the reviewer's answers: global-by-design reads move to clearly named methods with one
  allow entry each; H1 held; L9 scoped in SQL with a per-company cache; the seeds go in `scan-allow-381.php`; old method
  keys go once the statement scan passes; `LikhaImportStarter::activeRun` and `ChatbotAiController:42` became L21, L22.
- **2. Guard 1, first run.** About 20 leaks beyond L1–L22 (over the ~15 stop line): stopped and reported. Ruling: fix
  them here as L23 onward; owner-wide only on owner screens; tables without a company key are listed, not changed.
- **3. L1–L35 built** (four parallel workers in their own worktrees, cherry-picked here with no conflict). Guard 1 then
  found two more leaks and two reads needing an index: stopped and reported. Ruling: L36, L37 fixed here; the AI usage
  count fixed behind a new online index (L38); `min(sent_at)` allow-listed pending the owner's word; the POST pickers
  scoped too (L39); `owner/no-company` stays 404.
- **4. Rebase, Guard 1 allow list, Guard 2, stories, full suite, this file.**
- **5. Skeptic review (hold) of `37db43e8..48042c07`:** one blocker, three majors, minors: fixed below ("Review round").

## Story changes

- **S-381.1** covers L1–L39 (L24 has no change: its tables have no company key) plus the follow-ups.
- **H1** is not held any more (Amendment 381-1): `ChatbotFields::columns` keeps every company's field names; a test
  proves `/chatbot/data` shows the other company's field name as a column but none of their values.
- **Owner exception narrowed (L23, L39):** `CompanyNoOwner::isOwner` is true for every default-company CEO, not one fixed
  account. Lists and pickers outside owner screens are now own-company for everyone, the default-company CEO too. A
  picker that may need the single platform owner of spec 379 has a `TODO(379)` (on `UserCompanies::ownIds`).

## Changes

Red output of every item: `C:\Users\Forbeast\AppData\Local\Temp\claude\2e760ef270dbe960\2fb52c53-4be0-43eb-aa8a-499578a21e95\scratchpad\381-red\<item>.txt`.
Tests are in `tests/Feature/Company/381/`.

### Leaks of the spec (L1–L22)

| # | Fix | Test | Red line | Commit |
|---|---|---|---|---|
| L1 | `ChatbotPage::pagesUsing` scoped (`Company::scope`); rename and the delete check use `allCompaniesUsingFlow()`; the delete error names own pages and says "pages of another company"; sheet chats also `Company::scope(…,'page_id')` on the statement | `L1SharedFlowPagesTest` (S-381.1, S-381.2, S-381.3) | sheet-customers "actual size 2 matches expected size 1"; preview "Expected 404 but received 200" | `0ffd9dd3`, `cd146089` |
| L2 | `Company::scope(ai_checker_logs,'page')` in answers and logs; prune moved to `pruneAllCompaniesLogs()` (global) | `L2AiCheckerLogsCompanyTest` | likha answers `['Shop I','Shop L']` | `114f9e7d` |
| L3 | payments `supplier_id IN Company::table('suppliers')`, on the union and on the models loaded by id | `L3SupplyPaymentsCompanyTest` | likha transactions held incepxion's payment `[2,222.0]` | `52a72f39`, `063443b8`, `cd146089` |
| L4 | `JntRows::scope(from_jnts fj)` in `SummaryDays::jntQuery` | `L4OwnerJntCountsCompanyTest` | `'shop l' => 3`, expected 1 | `8695cdc1` |
| L5 | `Company::scope` on the used-by read | `L5FlowListUsedByTest` | used-by list not identical | `6d5ecd95` |
| L6 | `settingInfo` and `botfieldSide`'s key read scoped; a foreign setting id has no key, label, value or counts | `L6ResultsBotfieldTest` | "Failed asserting that 'promo_i' is null" | `7963e1a2` |
| L7 | `forbeastPages()` scoped; alarm and pending checks use `allCompaniesForbeastPages()` | `L7ForbeastPanelTest` | `page_ids` not identical | `04452e69` |
| L8 | `Company::scope` in `ButtonPages::textOnly` | `L8TextOnlyPagesTest` | pages not identical | `9a38bbd9` |
| L9 | grid `build`, poll `changes` (settings, sync runs, botcake cells) and customer counts scoped through `PageRows::settings` / `Company::scope`; counts, failed and lock cache keys get `cacheSuffix()` | `L9PageSettingsGridTest` | "an array does not contain 'shop i'"; counts gave `'shop i' => 3` to likha | `3da538c5`, `4e3f9ecb`, `cd146089` |
| L10 | `problems()` scoped; both banner keys `bannerKey()` = `'chatblast:setup-banner' . cacheSuffix()` | `L10SetupBannerTest` | likha's banner listed `Shop I` | `2553b7e6` |
| L11 | `usersOf` → `allCompaniesUsersOf()` (global); errors name own sequences and "N sequence(s) of another company" | `L11SequenceNamesTest` | `'Still used by Seq L, Seq I; …' does not contain "Seq I"` | `f412831a` |
| L12 | psm via `leftJoinSub(Company::table('page_sender_mappings'))` in the new `rowsQuery()` | `L12JntStatusExportCompanyTest` | WB-I page `'Shop L'` | `e6961cae`, `80436197` |
| L13 | same `leftJoinSub(Company::table(psm))` | `L13JntStatusPageCompanyTest` | WB-I page `'Shop L'` | `cdbf9b86` |
| L14 | the ID check moved to `allCompaniesPageWithBotcakeId()`; the error says "another company's page" | `L14BotcakeIdOwnerTest` | the error said "already used by Shop I." | `7d7e803a` |
| L15 | the page must also be `Company::ownsPageRows()` (the whole-site line stays) | `L15ProblemAckTest` | "Expected 422 but received 200" | `86a33750` |
| L16 | `pagesWith(…, ?$co)` scoped to `$co ?? current`; `allCompaniesPagesWith()` for the server-wide CLI and jobs; screens and per-company jobs pass their company; Guard 1 follow-up: the `/chatbot/test` page-to-flow map (a real leak), the "+ Page" list, keywords, Botcake account pages | `L16PagesWithTest`, `L16ChatbotScreensTest` | pages listed included `Shop I`; the Test map listed Shop I | `7a8e2a45`, `e1085b64` |
| L17 | creative rows inserted with `+ Company::hostColumns()`; the account lookup reads `Company::table('ad_campaign_creatives')` | `L17BackfillCreativesCompanyTest` | `'ad-i' => null` | `27df7635`, `cd146089` |
| L18 | each row built with `PageCompany::run($co)`; pages with no company skipped with a reason; the read is `allCompaniesShopDetails()` | `L18ShopDetailsDiffCompanyTest` | "1 of 3 pages differ" | `f0fb4919` |
| L19 | `LikhaImportStarter::ownRuns(…)->exists()` | `L21LikhaImportRunsCompanyTest` | likha reason "an import was still running (Likha)" | `f6c89832` |
| L20 | `RunsForCompany` (`--company`) and `$each('rts:daily-estimate', …)` in the per-company loop | `L20RtsDailyEstimatePerCompanyTest` (S-381.4) | `The "--company" option does not exist`; no incepxion schedule entry | `e67d1309` |
| L21 | `ownRuns`: run → sheets → `Company::table('likha_order_settings')`, for `activeRun`, `closeStaleRuns`, index, status (no schema change) | `L21LikhaImportRunsCompanyTest` | likha start refused with incepxion's run | `a4491db5` |
| L22 | `listedPage` uses `pagesWith(…, Company::current())` | `L22ChatbotAiPageTest` | 422 not returned for Shop I | `dd4b93f5` |

### Leaks Guard 1 found (L23–L39)

| # | Where | Fix | Test | Red line | Commit |
|---|---|---|---|---|---|
| L23 | staff and user lists: `/assign-roles`, `checklist/manage`, `ai-checker/access`, `finance/supply/settings`, `task/create` and everyday-task pickers, `chatbot/inbox` roles, `chat/people`, the checklist badge team on `/`, `encoder/timetable` | `UserCompanies::scope` in SQL; no owner see-all off owner screens (3 older tests updated: `AssignRolesCompanyTest`, `OwnerScreensCompanyTest`, `MergeItemsCompanyTest`) | `L23StaffListsTest` | `likha /assign-roles: shows Staff Ivo` | `641cb542` |
| L24 | boardroom | none: `br_agents` (mapped by handle), `br_groups`, `br_group_agents`, `br_credentials` have no company key | — | — | — |
| L25 | prompt generator history, `history/{id}`, prompt versions | `UserCompanies::scope(…,'user_id')` | `L25PromptGeneratorTest` | likha history listed the other company's | `287d0b57` |
| L26 | queue manager `history`, `history/data` | `UserCompanies::scope(…,'user_id')` | `L26QueueManagerHistoryTest` | `likha history/data: Staff Ivo, Staff Lina` | `9c62afd9` |
| L27 | checklist: today's submissions; `ai-followups` GET's UPDATE | own task ids; `expireStale` / `syncDone` scoped; the schedule uses `expireStaleAllCompanies` / `syncDoneAllCompanies` | `L27ChecklistTest` | the other company's stale draft went `expired` | `c56a35d8` |
| L28 | Pancake (H): `pancake/index`, `page-id-mapping`, `retrieve2`, `retrieve2/export` | `Company::scope` on `pancake_page_name`; unmapped ids stay the default company's | `L28PancakeTest` | `likha /pancake/index: shows Buyer Ingrid` | `30e6927b` |
| L30 | cancel detector and conversation tracker last runs | `setting_id IN Company::table('<tool>_settings')` | `L30SheetImportLastRunsCompanyTest` | likha map `[1, 2]`, expected `[1]` | `6ec3ba7d` |
| L31 | `macro/barcodes/logs` | `ViewerRows::scope(…, ['user_id'])` | `L31BarcodeLogsCompanyTest` | likha saw "Printer incepxion" | `3628cd82` |
| L32 | J&T track sync status | `JntAutoTrackSync::ownRuns(...)` (company in `kind`) | `L32JntTrackSyncRunsCompanyTest` | the status read had no `"kind"` clause | `89305086` |
| L33 | `owner/private/snapshots` list, show, delete | `ownSnapshots()` = `ViewerRows::scope` | `L33OwnerSnapshotsCompanyTest` | likha list `[2, 1]`, expected `[1]` | `5c813ae2` |
| L34 | access report; `owner/no-company` | by design, tests only (non-owner gets 404 on `owner/no-company`, as the code already did) | `L34OwnerScreensByDesignTest` | green first: no code change | `2749f376` |
| L35 | `owner/private/item-summary` mappings; `owner/private/daily/data` | `Company::scope(psm,'PAGE',view)`; `dailyJntQuery` = `JntRows::scope` + `Company::scope(psm.PAGE)` | `L35OwnerPrivateMappingsCompanyTest` | daily data `shop l||soap => 3` | `5d776199` |
| L36 | `macro/gsheet/import` last attempted and last successful run (the view's fallback read every company's) | the controller passes both through `ownRuns`; the view's fallback uses `MacroImportStarter::ownRuns` | `L36MacroImportLastRunsTest` | likha page showed "Run I failed" | `f6905bee` |
| L37 | `FacebookName::overview` (`/chatbot/pages`, Connections, the banner) | own pages only (`Company::scope`); the server-wide duplicate check is `allCompaniesPagesWithIds()` and adds "another company's page" to `same_id` | `L37FacebookNameSameIdTest` | likha keys `['shop l','shop i','shop i2']` | `63feed60` |
| L38 | AI usage counts on `chatbot/ai-keys/data` | `Company::scope(…, 'page_id', null, 'id')` on the count; needs the index below first | `L38AiUsageCountsTest` | likha `sent => 5, pending => 1`, expected `sent => 2` | `c8c3b330` |
| L39 | POST pickers: task create, everyday task, checklist store / update / bulk assign, chat direct / group / add members | `UserCompanies::ownIdsOrRefuse` (422) and `ownIds` (no owner exception); `idsForViewer` removed; a pick with any other-company id is refused as a whole (was: silently skipped) | `L39PostPickersTest` | likha CEO: every picker answered 302/200 instead of 422 | `7eb96603` |
| G14 | `chatblast/chats`, `chatbot/chats` page lists | already filtered in PHP (harness limit, proved); the `chat.key` read now scoped in SQL too | `G14ChatsPageListTest` | green first | `f85642f0` |
| G15 | `chatblast/page-settings/customers` with no page chosen | `Company::scope($q,'page')` (blank-page rows: the default company's) | `G15PageSettingsCustomersTest` | incepxion listed PSID `900` (page `''`) | `8ed659e3` |

No commit carries L29.

### Follow-ups

| Item | Fix | Test | Commit |
|---|---|---|---|
| `Company::scopeHost` and `''` | the default company also keeps `host_scope = ''` (`whereIn(col, [co, ''])->orWhereNull(col)`), like `JntRows::owns`; `CogsCeoMirrorTest` expected SQL updated | `ScopeHostEmptyTest` | `94089ae9` |
| `BotHealth::botOfPages`, `flowSpans` | read through `Company::scope` then `PageSettings::visibleRows` (not `PageRows::scope`: older `page_settings` rows have NULL `host_scope` whatever their company) | `BotHealthPageRowsTest` | `d051c2b4` |

### Deleted (D1)

| File | Grep | Commit |
|---|---|---|
| `app/Http/Controllers/MacroImportController.php` (declared `class MacroGsheetController`, no route) | no reference outside itself | `a855c8a2` |
| `app/Services/SenderMappingService.php` | no caller | `a855c8a2` |

`D1StaleFilesGoneTest` checks both are gone and the live `MacroGsheetController` is the routed class.

### Index migration (released on its own, before L38)

| Migration | Table | Online | Commit |
|---|---|---|---|
| `database/migrations/later/2026_12_15_381000_add_usage_page_index_to_chatbot_ai_requests.php` (`chatbot_ai_usage_page_idx (usage_status, usage_gateway, page_id)`) | `chatbot_ai_requests` | `CREATE INDEX … ALGORITHM=INPLACE LOCK=NONE`; fails instead of locking; waits at most 5 s for the metadata lock; skipped when present | `f1f63237` (migration and its test only) |

It is in `later/`, so a plain `migrate` does not run it. `f1f63237` holds only the migration and its test; it is
cherry-picked onto main by itself.

Runbook, on each server:
1. **Off-peak.** Check for long transactions first; if one is open on `chatbot_ai_requests`, wait:
   `SELECT trx_id, trx_started, TIMESTAMPDIFF(SECOND, trx_started, NOW()) AS secs, trx_query FROM information_schema.innodb_trx ORDER BY trx_started;`
2. `php artisan migrate --path=database/migrations/later/2026_12_15_381000_add_usage_page_index_to_chatbot_ai_requests.php`
3. The 5 s metadata-lock wait applies at the start **and at the commit step** of the online build: a run that cannot
   get the lock fails (nothing is left half-built, the table is not locked) and is retried later. A rerun after success
   is skipped.
4. Check: `SHOW INDEX FROM chatbot_ai_requests WHERE Key_name = 'chatbot_ai_usage_page_idx';` (3 rows).
5. **Build it before the Likha history copy reaches `chatbot_ai_requests`**: the copy adds about 4.7M rows. Build time
   not measured.

The code no longer depends on the order (review item 3): until the index is there, `/chatbot/ai-keys` shows today's
count of every company and logs one warning per 10 minutes; once `SHOW INDEX` finds it (checked every 10 minutes), the
count is the company's. The covering index makes that an index-only read.

### Global by design (each one allow entry; never shown on a screen)

| Method | Why |
|---|---|
| `ChatbotPage::allCompaniesUsingFlow` | a shared flow's rename keeps every company's page on its name; a flow in use anywhere can't be deleted |
| `ForbeastSendHealth::allCompaniesForbeastPages` | the alarm and pending checks watch the one Forbeast service |
| `ChatbotConnections::allCompaniesPageWithBotcakeId` | one Botcake ID, one page, across the server |
| `PageSettings::allCompaniesPagesWith` | server-wide CLI commands and jobs that run each page as its own company |
| `Chatblast::allCompaniesUsersOf` | messages are shared: every company's sequences block a delete and are resynced |
| `FacebookName::allCompaniesPagesWithIds` | one page ID, one page, across the server; returns IDs only |
| `MacroCheckerController::pruneAllCompaniesLogs` | the 90-day prune deletes by age |
| `ChatbotShopDetailsDiff::allCompaniesShopDetails` | operator check, each page built as its own company |
| `AiFollowups::expireStaleAllCompanies`, `syncDoneAllCompanies` | the scheduled run's server-wide upkeep |
| `ChatbotFields::columns` | Amendment 381-1: field names are shared like flows; values scoped |

### Guard 1: every GET route, both companies (S-381.5)

`tests/Feature/Company/381/EveryGetRouteTest.php` with `RouteGuard.php` and `route-allow-381.php`. It walks every GET
route of the web group (404 per company), fills route ids from rows seeded per company (`PARAMS`, 54 routes) and date
input (`QUERY`), and calls each as a Likha CEO and an Incepxion CEO with `DB::listen`. Every statement on a Catalog company
table (not `skip`, minus the shared tables in `RouteGuard::SHARED`: the flow library, `chatblast_messages`,
`app_settings`, the map tables) must carry a predicate whose **bound values** are the viewer's: `host_scope`, a page name
/ key / sender (including `pancake_page_name`), a `page_id`, or ids / natural keys that look up to the viewer's rows; a
plain insert must be stamped for the viewer. A predicate whose values are all another company's fails.

Last run on this branch: likha 319 × 200, 24 × 422, 14 × 302, 29 × 404, 3 × 400, 1 × 409, 1 × 202, 1 × 301; incepxion the
same with 314 × 200 and 34 × 404 (owner screens answer 404 to a non-owner); no 403, no 500, no unmapped id, no flagged
statement.

**On e53f4590** (S-381.5 red, run by the guard's first version):
`C:\Users\Forbeast\AppData\Local\Temp\claude\2e760ef270dbe960\2fb52c53-4be0-43eb-aa8a-499578a21e95\scratchpad\381-guard1-e53f4590.txt`:
`FAILURES! Tests: 1, Assertions: 2, Failures: 1`, flagging `jnt/remittance` (the `from_jnts` sums), L2, L3, L9 (the
grid) and 380's `item`, `jnt/item-types/inline`, `jnt/supply`, `likha_order/view`.

Allow list, routes not called:

| Route | Reason |
|---|---|
| `ads-manager/import-form` | dead: `AdsManagerReportController::showImportForm()` does not exist |
| `ads_manager/cpp/data` | dead: `CPPController::data()` does not exist |
| `encoder/tools/ai/health` | dead: `AiController::health()` does not exist |
| `fb_ads_data` | dead: `FacebookAdsController::fetch()` does not exist |
| `from_jnt` | dead: view `from_jnt` does not exist |
| `ads_manager/adsets` | broken: undefined `$campaigns` in the view |
| `cpp` | broken: undefined `$start` in the view |
| `orders/tally/{date}` | broken: undefined property `all_user_input` |
| `ads_manager/campaigns/assignments/log`, `ads_manager/employees` | SQLite limit: REGEXP |
| `ads_manager/insights/preview` | SQLite limit: DISTINCT aggregate with two arguments |
| `jnt/shipped` | SQLite limit: `information_schema.columns` |
| `system-monitor/data` | SQLite limit: `information_schema.tables` (server health) |
| `owner/private/data` | SQLite limit: MySQL temporary-table SQL; its reads are covered by the 380/381 owner-private tests |
| `gsheet_groups/{id}/values` | missing `storage/app/credentials.json` |

The fixture gap (`macro_output/download` without a date) is closed (`QUERY` gives it one; `CHAR_LENGTH` added for SQLite).
The 8 dead or broken routes are follow-up bugs, not fixed here.

Allow list, statements (global by design or a reviewed harness limit, each with its proof):

| Statement | Reason |
|---|---|
| `page_settings` site/company rows; `select distinct page_name from page_settings` | `Company::map()` / `Company::load()`: the company rule itself |
| `page_settings` botcake page_id rows; `distinct page_id from botcake_chats` | `BotcakeChat::pageMap()` / `pageIds()`: cached lookups, filtered before display (`G14ChatsPageListTest`) |
| `distinct key from page_settings` (provider chatbot) | Amendment 381-1: shared field names (`H1ChatbotDataFieldsTest`) |
| `page_name from page_settings group by page_name` | `PageSettings::storedNames()`: spelling lookup, never shown |
| `botcake_psid_import_runs` latest per page; `page_settings` setup cells; `distinct page_name from botcake_messages` | `PageSettingsGrid::info()`, `ChatblastReady::states()`, `::spellings()`: keyed maps read only for own page keys |
| `page_settings … value in (…)` (botcake page_id) | `FacebookName::allCompaniesPagesWithIds()` (L37) |
| `min(sent_at) from chatbot_replies` | **global by design (372u): one date, no per-company meaning, pending the owner's word** |
| `delete from ai_checker_logs where created_at < ?` | the 90-day prune |
| `employee_profiles` × `users` with `u.id not in (…)` | harness limit: the default company's people by NOT IN the other company's ids (`L23StaffListsTest`) |
| `count(*) from fromgsheet` | **known: no company key** (only `column1`–`column4`), follow-up |
| `jnt_track_sync_runs` | harness limit: company in `kind` (`L32JntTrackSyncRunsCompanyTest`) |
| `access_records` | by design: access report (`L34OwnerScreensByDesignTest`) |
| `owner/no-company` reads (`pancake_conversations`, `pancake_id`, `from_jnts`, `page_sender_mappings`) | by design: platform owner only (non-owner 404) |
| `users … password_plain` | `owner/users`: spec 379 binds it per company; check after 379 merges |
| unmapped Pancake ids (`pancake_conversations` anti-join) | by design: no page, so the default company's (`L28PancakeTest`) |
| `CREATE TEMPORARY TABLE _jnt_agg` | safe: waybills from the already scoped temp table |
| `br_agents`, `br_groups`, `br_group_agents`, `br_credentials` | **known: no company key**, follow-up |

Leaks Guard 1 found beyond the spec's list: L23–L28 and L30–L39 (above), all fixed here except boardroom (L24) and
`fromgsheet`, which have no company key.

### Guard 2: statement scan (S-381.6)

- The strict per-statement scan of `scan-380-wip.patch`, adopted in `CompanyReadScan.php`, with two additions:
  - a `Schema::…(…)` call is not a read (a schema check names a table but reads no rows);
  - `UserCompanies::scope|forViewer|idsOf|foreignIds|ownIds|ownIdsOrRefuse` and `ViewerRows::scope|scopeCompany` count
    as row scopes.
- At the base (`973528ce`) the scan finds exactly the triage's sites (727 = the 733 rows less 380's six fixed sites).
- `tests/Feature/Company/scan-allow-381.php`: 539 triage seeds (every SAFE row still found, with its class and reason)
  and 13 entries 381 added (the global-by-design methods, H1, and the four below). 160 SAFE rows are not listed: their
  sites no longer exist or were schema checks only.
- Every LEAK and UNSURE row is gone from the flagged list because it was fixed or deleted, **except three**, each with an
  entry and its reason:
  - `ChatbotFields::columns@PageSetting`: H1, shared by Amendment 381-1;
  - `ChatbotSheetController::pageIds@BotcakeChat`: fixed upstream (the names come from the scoped `pagesUsing()`); the
    read left is `BotcakeChat::pageMap()`, the global id => name map;
  - `ChatbotProblemAckController::store@BotcakeChat`: fixed on the same statement by `Company::ownsPageRows()`, which the
    scan does not count as a row scope; the read is `pageMap()`.
- Two 381 sites are by row: `ChatbotResults::botfieldSide@chatbot_reply_tags` (a setting id checked on the line above,
  reply ids from scoped orders) and `ExportJntStatusToGsheet::rowsQuery@macro_output` (psid subquery joined by waybill).
- **Old method-level keys:** 190 removed (they cover nothing under the statement scan). **325 stay**: removing them
  flags 430 sites the triage never saw (they were inside methods the old keys covered). List:
  `C:\Users\Forbeast\AppData\Local\Temp\claude\2e760ef270dbe960\2fb52c53-4be0-43eb-aa8a-499578a21e95\scratchpad\only-method.txt`.
- `CompanyScanTest`: no new site, no stale key, every entry has a reason, no key in both files, and the S-381.6 probe
  (`Company::current()` beside an unscoped `DB::table('from_jnts')`) is flagged.

### Review round (skeptic review of `37db43e8..48042c07`)

Red output: `C:\Users\Forbeast\AppData\Local\Temp\claude\2e760ef270dbe960\2fb52c53-4be0-43eb-aa8a-499578a21e95\scratchpad\381-red\R<n>-*.txt`.

| # | Finding | Fix | Test | Red line | Commit |
|---|---|---|---|---|---|
| 1 (blocker) | `ai_checker_allowed_user_ids` is one key with both companies' ids (the data move merged it); the page lists one company, so a save dropped the other's | the save replaces only the viewer's company's ids (`UserCompanies::othersOf` kept); a new id of another company: 422 (`UserCompanies::pickedOrRefuse`) | `L23AiCheckerAccessSaveTest` | saved list `[3]`, expected `[2, 3]`; "Expected 422 but received 302" | `5f6503c1` |
| 2 (major) | checklist toggle posts every assignee: a task with another company's assignee (368d owner rule) got 422; the edit form dropped them | every L39 picker: an id already on the record is never refused, only a new one of another company. Checklist edit and bulk assign keep the task's other-company assignees (server side; edit form carries them as hidden inputs); an existing direct chat with another company's active person opens; adding people skips existing members. One company: the same SQL (368d/M and 368f SQL tests) | `L39ExistingPicksTest` | toggle "received 422"; hidden input count 1, expected 2; bulk assign dropped the assignee; chat direct and members 422 | `21d39b27` |
| 3 (major) | L38 without the index: a full read; `page_id = ''` on a BIGINT; the default company with two active companies (D9) dropped page ids not in `BotcakeChat::pageMap()` | the count is scoped only when the index is built (cached `SHOW INDEX`, 10 min; else today's count and a log warning); `companyRequests()`: default company `NOT IN` the other companies' page ids (keeps unnamed ids), another company `IN` its own; no NULL / `''` compare. One company: no clause, no index check. Guard 1 builds the index in its setup (the released order) | `L38AiUsageCountsTest` (2 new) | default company `sent => 1`, expected 2 (unnamed id dropped); without the index `sent => 1`, expected 2 | `35e54970` |
| 4 (major) | index commit placement | `f1f63237` unchanged; runbook above | — | — | — |
| 5 | `LikhaImportStarter` created a run with no sheets (a company with none) | no run: `started=false`, `reason=no_sheets`; the start button answers 422 "No sheet to import."; the night step "Skipped: no sheet to import" | `L21LikhaImportRunsCompanyTest::…_a_company_with_no_likha_sheet_starts_no_run` | "Failed asserting that true is false" | `f5ab741d` |
| 6 | allow reasons | `owner/users` `password_plain`: "spec 379 removes every stored copy (migration clears them); until it is released the default-company CEOs see them". `min(sent_at)` unchanged (owner's ruling pending) | Guard 1 | — | `8310500f` |
| 7 | test names without item id | 17 test files renamed `L<n>…Test` / `D1…Test`; `L34` and `L38` methods renamed (rename only) | — | — | `ff9a1be6` |

## Tests

| Run | Tests | Assertions | Failing | Skipped |
|---|---|---|---|---|
| `tests/Feature/Company/381` (on `ae4cd9d9`) | 82 | 431 | 0 | 0 |
| `tests/Feature/Company/CompanyScanTest.php` | 6 | 8 | 0 | 0 |
| Review round, on `ff9a1be6`: `tests/Feature/Company/381` | 94 | 469 | 0 | 0 |
| Review round: `CompanyScanTest` | 6 | 8 | 0 | 0 |
| Review round, related: `Company/368d` 118, `368e` 69, `368f` 17, `368g` 22, `368c/S3` 36, `Checklist` 292, `Chat` 204 (9 skipped, as before), Chatblast `AiKey*` / `AiUsage*` (6 files) 44, NightRun `ImportStart`, `NightAstraTick`, `NightImportCommand`, `NightSettings` 37, `--filter AiChecker` 9 | 848 | — | 0 | 9 |

No full suite in the review round: the shared code change is two new methods on `UserCompanies` (no existing method
changed); every caller's folder is above.
| Full suite on `ae4cd9d9` (`likha-prun.sh`, 397 units, 12 at a time; assertions summed from the unit logs) | 10,448 | 304,018 | 10 tests in 7 units | 28 |

**Full suite: no new failure.** Each failing test, rerun:
- **The 3 known ones** (380 result): `ExampleTest`, `ItemTableFitScriptTest`, `SharedPagesBasePinTest` `/owner/private`.
- **Parallel collisions, all pass alone:**
  - `368c/S4/AdPagesUploadTest` ×2 and `MetaAds/AdsManagerUploadCharacterizationTest` (the shared upload file, known
    from 380); rerun: OK (16 tests, 737 assertions) and OK (1 test, 3 assertions);
  - `368d/C/OneCompanySqlTest` C3 (known from 380); rerun: OK (7 tests, 121 assertions);
  - `MetaAds/AdsDataHealthAfterUploadTest` S_253_2 ×2 (the same upload file); rerun: OK (4 tests, 18 assertions);
  - `NightRun/AstraReplayCommandTest` S_31_3 ("changes no table and no file", disturbed by the units writing files at
    the same time); rerun: OK (19 tests, 505 assertions).

Guard 1 rerun after Guard 2's code changes: OK (1 test, 3 assertions), the statuses above.

## Accepted findings

- **Owner exception is broader in code than one account:** `CompanyNoOwner::isOwner` is every default-company CEO. This
  branch removes its see-all from non-owner lists and pickers (L23, L39) and adds no new use. The access report and
  `owner/no-company` keep it. The single platform owner of spec 379 (`platform.owner_user_id`) replaces it when 379 lands
  (`TODO(379)` on `UserCompanies::ownIds`).
- **L39 behaviour change:** a pick with a new other-company user id is refused as a whole (422), where before the
  foreign id was skipped silently. An id already on the record is kept (review item 2).
- **Checklist "blank = anyone":** on a task that still has another company's assignee, this company's form cannot make
  the task open to anyone (the other company's assignee is kept); bulk assign's "clear" still clears every assignee.
- **D9 tension (L38):** with two active companies, `Company::scope` gives the default company only its own page ids
  (unnamed rows belong to no company, D9). The AI usage count does not follow D9: the default company keeps unnamed page
  ids (review item 3). Every other `Company::scope(…, 'id')` site still follows D9.
- **Follow-up (D9 via `owner/no-company`):** `PageRows::settings` leaves out pages with no company row; they show only on
  `owner/no-company`. Left as is.
- **`min(sent_at)` on `chatbot/health`** stays global (372u) until the owner says otherwise; if not, an index spec.
- **No company key:** boardroom (`br_agents`, `br_groups`, `br_group_agents`, `br_credentials`), `prompt_generator_settings`
  (a map table: the prompt settings values are shared), `fromgsheet`. Follow-up.
- **The 8 dead or broken routes** in the Guard 1 allow list are follow-up bugs.
- **325 old method keys** still hide 430 untriaged sites (above): a follow-up triage, like this spec's.
- **Vendor junction trap:** a worktree whose `vendor` is a junction to another worktree runs that worktree's `app/`
  (Composer resolves its base path through the junction). The workers replaced theirs with copies and re-ran.

## Merge danger

- **Code** (every commit but `f1f63237`):
  - Door type: two-way.
  - Blast radius: what every fixed screen lists for a viewer with two companies on the server; the people pickers refuse
    another company's user; the daily RTS estimate also runs for the second company (writes that company's own rows);
    `scopeHost` also keeps `''` rows for the default company. With one company every changed statement is the same SQL
    (S-381.3; `OneCompanySqlTest` in 368h/368i).
  - L38 no longer needs the index first: without it the count stays today's (every company's) and logs a warning.
  - Revert: `git revert` the commits; no data is written differently except the RTS estimate rows of the second company
    and creative rows backfilled with their company.
- **Index migration** (`f1f63237`):
  - Door type: two-way.
  - Release: its own run, before the code, off-peak, with `--path` (above).
  - Revert: `migrate:rollback --path=…` (drops the index online), or leave it.
