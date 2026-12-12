# 373: Meta ads sync looks up missing page ids, clear upload-log lines, fill old rows

## Why

Since the 368c amendment (live Dec 12), the Meta API sync (`App\Services\MetaAds\Sync`, upload_logs type
`ads_manager_api`) names an ad's page with `AdPages::name` only; it never asks Meta for a page id that the
file, `ad_catalog` and `ad_campaign_creatives` don't have (`AdPages::resolve` / `lookUp` run only for file
uploads). On Incepxion, 16 ads (58 `ads_manager_reports` rows, 12-06 to 12-12, PHP 74,591) were saved with
`page_id` NULL. All rows without a page id are pooled under key '' and named by the first row, so every run log
says: `Page not in your page list: add it in page settings: no page id (saved as "Nadine Quijano"), 57 rows`.
Staff checked page settings and the page is there, so the line sends them to the wrong fix.

A read-only check (Dec 12) asked Meta for each of the 16 ads with one GET (`creative{actor_id,object_story_spec}`,
adset `promoted_object`): 15 are ARCHIVED, 1 ACTIVE, none deleted; Meta returned a page id for all 16 and every
one is in `AdPages::pageList()`. For 15 of them `ad_catalog.account_id` is NULL; the account was in
`ad_campaign_creatives.account_id`. One ad (Ugat Dahon) already has its page id in `ad_catalog` and
`ad_campaign_creatives`, yet its report rows are NULL.

## Decisions already made (do not reopen)

| # | Decision | Why |
|---|---|---|
| P1 | A sync run resolves a missing page id the way a file upload does (file/row → `ad_catalog` → `ad_campaign_creatives` → Meta lookup), archived ads included, and saves it on the report rows, `ad_catalog` and `ad_campaign_creatives` (only where NULL). | The owner, 2026-12-13: fix it, as its own release. Meta answers for archived ads. |
| P2 | The upload-log lines name each page separately. "add it in page settings" is said only for a page id that is not in the page list. Ads Meta gave no page id for get their own line, e.g. `No page id from Meta: 3 ads, 12 rows (saved under: All Seasons Shop, Good Finds Avenue)`. Same on the "Pages without a page ID" screen (`PagesWithoutPageIdController` / `AdPages::missingPages`): one entry per saved page name, never one pooled bucket. | Staff followed the wrong fix. |
| P3 | Old rows are filled by an artisan command, dry run by default (prints counts per page only), `--apply` to write; batched by id, only rows with `page_id` NULL, stamped with the same company columns as new rows. It never renames a page name. Running it on production is a separate step after release, with a backup, on the owner's word. | It writes live data. |
| P4 | Ad account for a lookup: `ad_catalog.account_id`, else `ad_campaign_creatives.account_id`; token: the existing connection that lists that account (as `AdPages::lookUp` / `companyTokens` do now). | 15 of 16 had no account in ad_catalog. |

## Work

1. Find exactly why these rows stay NULL in a sync run (Sync.php ~467 `AdPages::name`, Insights.php ~284–345,
   ProcessAdsManagerReportsUpload for file uploads, `AdPages::resolve`/`lookUp`). Note it in the result with
   file:line. Include why the Ugat Dahon rows are NULL although `ad_catalog` has the page id.
2. P1 in the sync path. Reuse `AdPages::resolve`/`lookUp` (batches of 50, per token), one lookup per run for the
   ads still missing, bounded (no lookup storm: at most `API_MAX` ids per run, cached per run).
3. P2 in `AdPages::lines`, `addMissing`, `missingPages` and the screen.
4. P3 command (e.g. `ads:fill-page-ids`), with `--days` (default 60), `--apply`, `--limit`.

## Rules
- Two companies and one company: behaviour per company unchanged (host_scope stamping, `AdPages::host`); one company's SQL for screens not touched by this spec is unchanged.
- Tests: a sync-run test where the creative has no page id and the fake Meta lookup returns one (fails before, passes after); an archived-ad case; log lines with two pages missing (two lines, no pooled name); a page id not in the list still says "add it in page settings"; the command dry run writes nothing, `--apply` fills only NULL rows. Fake Graph only, never call Meta.
- `php -l`; tests/Feature folders touching MetaAds/Ads (find them), `tests/Feature/Company` pass; full suite adds no new failures (known on base: ExampleTest, ItemTableFitScriptTest, SharedPagesBasePinTest `/owner/private`; flakes: Chatblast speed files, AstraReplayCommandTest, 368f/OneCompanyChatSqlTest).
- PHP: `/c/Users/Forbeast/.config/herd/bin/php.bat -d sys_temp_dir=<a folder under C:/Users/Forbeast/AppData/Local/Temp/claude/2e760ef270dbe960/2fb52c53-4be0-43eb-aa8a-499578a21e95/scratchpad/373-tmp>`; vendor in this worktree is a real copy.
- No migrations. Page text in English. No company names in app code. No CREATE TABLE AS SELECT.
- Commits: no attribution lines (no Co-Authored-By, no "Generated with"), no person or assistant names.
- Never open `.env`; never call the real Meta API or any server.

## Done when
- A sync run saves page ids Meta gives for ads missing them, archived ads included (test).
- Run-log lines are per page; the pooled "saved as <first name>" line is gone; the screen lists per page.
- The fill command exists, dry run by default, tested.
- `docs/specs/373-ad-page-lookup.md` (this text) and `docs/specs/373.result.md` committed on branch `feat/373-ad-page-lookup`.

## Out of scope
368i items, page renames, anything about orders or Botcake, running the command on a server.

## Report back
`docs/specs/373.result.md`: the cause (file:line), each change, tests failed before / pass after, full-suite counts, the exact command and flags for production, open questions.
