<?php

/*
 * Spec 381 Guard 1 (EveryGetRouteTest): what the test leaves out, each with its reason. A new GET route is walked as both
 * companies and fails until it reads only the viewer's company, or is listed here with a reviewed reason.
 * - routes: GET routes not called: a dead route (its own follow-up bug), or SQL / files the sqlite test can't run.
 * - statements: statements that are global by design (or a reviewed harness limit with a two-company proof test),
 *   matched on "<sql> <json bindings>" (whitespace collapsed).
 */
return [
    'routes' => [
        // Spec 414: platform admins only (404 for every company's CEO before anything is read); reads app_settings and a
        // stored logo file, no company table. Its id is a sign-up request (an app_settings row), not a company row.
        'platform/companies/{id}/logo' => 'spec 414: platform admins only, 404 for a company CEO; no company table read',
        // Dead routes: follow-up bugs (listed in the 381 result), not company leaks.
        'ads-manager/import-form' => 'dead route: AdsManagerReportController::showImportForm() does not exist (follow-up bug)',
        'ads_manager/cpp/data' => 'dead route: CPPController::data() does not exist (follow-up bug)',
        'encoder/tools/ai/health' => 'dead route: Encoder\Tools\AiController::health() does not exist (follow-up bug)',
        'fb_ads_data' => 'dead route: FacebookAdsController::fetch() does not exist (follow-up bug)',
        'from_jnt' => 'dead route: view [from_jnt] does not exist (follow-up bug)',
        'ads_manager/adsets' => 'broken route: undefined $campaigns in ads_manager/adsets.blade.php (follow-up bug)',
        'cpp' => 'broken route: undefined $start in cpp.blade.php (follow-up bug)',
        'orders/tally/{date}' => 'broken route: undefined property all_user_input (follow-up bug)',
        // SQLite can't run their SQL (MySQL only).
        'ads_manager/campaigns/assignments/log' => 'SQLite limit: REGEXP / REGEXP_REPLACE',
        'ads_manager/employees' => 'SQLite limit: REGEXP / REGEXP_REPLACE',
        'ads_manager/insights/preview' => 'SQLite limit: DISTINCT aggregate with two arguments',
        'jnt/shipped' => 'SQLite limit: information_schema.columns',
        'system-monitor/data' => 'SQLite limit: information_schema.tables (server health, no company data)',
        'owner/private/data' => 'SQLite limit: MySQL temporary-table SQL (":" token); its reads are covered by 380/381 OwnerPrivate tests',
        // Needs a file the test has no copy of.
        'gsheet_groups/{id}/values' => 'missing storage/app/credentials.json (Google service account), no company data read before it',
    ],
    'statements' => [
        '/^select \* from "page_settings" where "provider" = \? and "key" = \? and "active" = \? order by "id" asc \["site","company",true\]$/'
            => 'Company::map(): the company rows of every page, read to know which company each page is (the company rule itself)',
        '/^select distinct "page_name" from "page_settings" \[\]$/'
            => 'Company::load(): every recorded spelling of the pages that have a company row (the company rule itself); never shown',
        '/^select \* from "page_settings" where "provider" = \? and "key" = \? and "active" = \? order by "id" asc \["botcake","page_id",true\]$/'
            => 'BotcakeChat::pageMap(): the page id to page name map of every page, a cached lookup (Company::ofPageId reads it)',
        '/^select distinct "page_id" from "botcake_chats" where "page_id" is not null \[\]$/'
            => 'BotcakeChat::pageIds(): a cached id list, filtered by Company::ofPageId before display (proof: G14ChatsPageListTest)',
        '/^select distinct "key" from "page_settings" where "provider" = \? and "active" = \? \["chatbot",true\]$/'
            => 'global by design: field names are shared between companies like flows; values are scoped (Amendment 381-1, H1ChatbotDataFieldsTest)',
        '/^select "page_name" from "page_settings" group by "page_name" \[\]$/'
            => 'PageSettings::storedNames(): how a page name the caller already has (company-checked) is spelled; no names reach a screen',
        '/^select \* from "botcake_psid_import_runs" where "id" in \(select MAX\(id\) from "botcake_psid_import_runs" where "source" = \? and "page_name" is not null group by LOWER\(TRIM\(page_name\)\)\) order by "id" asc/'
            => 'PageSettingsGrid::info(): the last sync run per page key, a keyed map; only the grid\'s own (scoped) page keys are read from it',
        '/^select "page_name", "key", "value", "created_at", "created_by" from "page_settings" where "active" = \? and "provider" = \? and "key" in \(/'
            => 'ChatblastReady::states(): a keyed map of the setup cells per page key; callers read only their own scoped page keys (triage SAFE-ROW)',
        '/^select distinct "page_name" from "botcake_messages" \[\]$/'
            => 'ChatblastReady::spellings(): spelling lookup of page names already company-checked; never shown',
        '/^select "page_name", "value" from "page_settings" where "provider" = \? and "key" = \? and "active" = \? and "value" in \(/'
            => 'FacebookName::allCompaniesPagesWithIds(): global by design, the server-wide one-page-ID-one-page check; the other company\'s page is never named (L37)',
        '/^select min\("sent_at"\) as aggregate from "chatbot_replies" where "via" = \? and "confirmed_status" = \?/'
            => 'global by design (372u): one date, no per-company meaning, pending the owner\'s word (scoping it defeats the MIN() index seek); spec 401: one MIN per via and status',
        '/^select "batch_id", MAX\(created_at\) AS last_at from "ai_checker_logs" where "batch_id" is not null (and "created_at" >= \? )?group by "batch_id"/'
            => 'AiCheckerLogs::latestBatches() step 1 (spec 408): batch ids and newest times only, the order to read candidates in; each candidate\'s rows are read with the company predicate and nothing of another company is shown (proof: S408 SiteReadSpeedTest, mixed-company batches)',
        '/^delete from "ai_checker_logs" where "created_at" < \?/'
            => 'MacroCheckerController::pruneAllCompaniesLogs(): the 90-day prune deletes by age only, for every company',
        '/from "employee_profiles" as "e" inner join "users" as "u" on "u"\."id" = "e"\."user_id" where \("u"\."id" not in \(/'
            => 'harness limit: UserCompanies::scope keeps the default company\'s people by NOT IN the other companies\' user ids (proof: L23StaffListsTest, finance/supply/settings)',
        '/^select count\(\*\) as aggregate from "fromgsheet" \[\]$/'
            => 'known: no company key (fromgsheet has only column1-4), follow-up',
        '/from "jnt_track_sync_runs" where/'
            => 'harness limit: the company is in "kind" (auto / auto@<company>), which the guard can\'t read as a company predicate (proof: L32 L32JntTrackSyncRunsCompanyTest)',
        '/^select "id", "date_from", "date_to", "dry_run", "status", "total", "processed", "updated", "unchanged", "skipped", "unmapped", "failed", "created_at", "finished_at" from "jnt_track_sync_runs"/'
            => 'harness limit: track-sync history, company in "kind" (proof: L32 L32JntTrackSyncRunsCompanyTest)',
        '/from "access_records" where "day" >= \?/'
            => 'by design: the access report; the platform owner counts every company\'s people, others their own (L34 L34OwnerScreensByDesignTest)',
        '/^select pancake_page_id as k, COUNT\(\*\) as n, MAX\(updated_at\) as last_seen from pancake_conversations where id >= \?/'
            => 'by design: owner/no-company, the platform owner\'s screen only (L34, a non-owner gets 404)',
        '/^select "pancake_page_name", "pancake_page_id" from "pancake_id" \[\]$/'
            => 'by design: owner/no-company, the platform owner\'s screen only (L34)',
        '/^select LOWER\(TRIM\(COALESCE\(sender,\'\'\)\)\) as k, MIN\(sender\) as sender, COUNT\(\*\) as n, MAX\(created_at\) as last_seen from from_jnts where id >= \?/'
            => 'by design: owner/no-company, the platform owner\'s screen only (L34)',
        '/^select "PAGE", "SENDER_NAME" from "page_sender_mappings" \[\]$/'
            => 'by design: owner/no-company, the platform owner\'s screen only (L34)',
        '/^select "u"\."id", "u"\."email", "u"\."created_at", "ep"\."name" as "employee_name", .* from "users" as "u" left join "employee_profiles" as "ep" on "ep"\."user_id" = "u"\."id" left join "users" as "cu" on "cu"\."id" = "u"\."created_by" where \(\("u"\."id" is not null and "u"\."id" not in \(/'
            => 'owner/users (spec 379): harness limit, UserCompanies::scope keeps the default company\'s people by NOT IN the other companies\' user ids; no password column is read (proof: Company/368d/A UsersAccessTest, SiteIdentity/AdminRoleTest)',
        '/^select "pc"\."pancake_page_id", COUNT\(\*\) as conversations_count from "pancake_conversations" as "pc" left join "pancake_id" as "pi" on "pi"\."pancake_page_id" = "pc"\."pancake_page_id" where "pi"\."pancake_page_id" is null/'
            => 'by design: the unmapped Pancake page ids (no pancake_id row, so no page name to scope on); spec 382 keeps each company to its own in PHP (PancakeIdAutoMapper::companyOf), an id of no company to the default company only (proof: L28PancakeTest, 382 UnmappedPerCompanyTest)',
        '/^\s?CREATE TEMPORARY TABLE _jnt_agg AS SELECT/'
            => 'safe: _jnt_agg takes its waybills from the already scoped temp table of summary/overall/data',
        // Boardroom: spec 415 gave br_agents and br_groups their company (host_scope, read through the model scope). The link and
        // key rows have no company column: they are read by the ids of the company's agents and groups only.
        '/from "br_(group_agents|credentials)"/'
            => 'by row (415): read by the ids of the company\'s own agents and groups (br_agents, br_groups carry host_scope)',
    ],
];
