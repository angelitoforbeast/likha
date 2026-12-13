# 368l: own company on the shared screens, item settings per company, own roster on the other screens

Branch `feat/368l` from `ff01012b` (368k with its review fixes). Not pushed, merged or deployed. One additive, nullable
migration; no new table.

## The owner's rulings

- "sariling company lang": tasks, checklists, playbooks, AI follow-ups and the users screen show only the viewer's own
  company, the owner included (a CEO of the server's company sees the server's company).
- 368k still holds: "walang pagpipilian dapat. kung anong company ka, yun dapat makikita" and "sariling orders lang dapat".

## Rules

- One company on the server: every screen and command changed here sends the SQL it sent at `ff01012b` and writes the same
  cache keys. `tests/Feature/Company/368l/OneCompanySqlTest.php` records that SQL (fixture recorded on the `ff01012b` app
  code). The earlier one-company SQL tests and fixtures are not touched and must pass.
- Each item has a two-company test that fails before and passes after. Page text in English. No company names in app code.
- The "what this viewer sees" decision stays in one place (`CompanyView::of`, `ViewerRows::companyOf` and the scope
  helpers), so a later change can narrow a view by role or team. No role or team filtering now.

## Items

### (iii) Own company on the ViewerRows screens and the users list

- `ViewerRows::companyOf()` is the viewer's own company for everyone, the owner included; null only with one company on the
  server (no read, no clause, as before). Tasks, the Daily Checklist, the AI follow-ups, the playbook (every `ViewerRows`
  caller) follow from it.
- `/owner/users`: the list shows only the signed-in CEO's own company's users, scoped as `ViewerRows` scopes (the server's
  company: every user without another company's row). The company column goes (every row is one company). The management
  actions (password reset) are not changed.
- `ViewerRows::ownerOnlyWhenShared()` (roles) is not changed.
- The 368e tests that expect the owner to see every company's rows are updated to the owner's own company.

### (i) Item settings per company

- Migration: `page_item_settings.host_scope` VARCHAR(20) NULL (MySQL: `ALGORITHM=INSTANT`, 5 s lock wait, as 368e item 3).
  NULL = the server's company. Nothing is backfilled. The table is small (a few thousand rows), so no index is added.
- Every read and write of `page_item_settings` goes through `Company::table('page_item_settings')` (the current company's
  rows; one company: `DB::table()` as before) and every insert adds `Company::hostColumns()`, so two companies with the same
  page name (a shared channel) keep separate RTS%, promo and comments:
  - owner private: the settings reads of the item summary, the breakdown, the page range and daily, the save (old values,
    carry-forward, upsert, cascade, delete) and the field clear;
  - `PageExpectedItem` (the chat check runs as the page's company), `RtsProjection`, `AnalystRts`, the JNT supply RTS%,
    the ads daily output promo (the campaigns RTS% lookup is in the turned-off block, see (ii));
  - the `mode_cod_int` backfill of `DailyPrimaryItemService`: with two or more companies each company's NULL rows are filled
    from its own roster (one company: the SQL as before).
- The log (`page_item_settings_log`) already carries `host_scope` (368c #12). Its readers that still use the page rule
  (`RtsProjection::lastSetBy`, the owner private RTS history) read by `ItemSettingsLog::scope()`.

### (ii) Own roster on the other screens

With two or more companies these read the viewer's own roster (368k's `SummaryDays` part `roster`, by order id) instead of
`daily_page_primary_item`; with one company the stored table, as before:

- ads daily output: the main item of each page (the mini days);
- campaigns: no change. Its primary item and RTS% reads sit in a block that is turned off (`if (false)`, the profit is
  computed in the browser), so nothing reads them;
- CPP "Days running": the streak, read back in 31-day chunks up to the 120-day window;
- JNT supply: the projected profit slices.

The roster code of 368k (the per-request index, the chunked load under a budget, the streak walk) moves out of
`OwnerPrivateController` into one service, `App\Services\OwnerPrivate\OwnRoster`, used by owner private and these screens.
Its behaviour on owner private is unchanged (the 368k tests).

## Not changed (listed for the owner)

The other `CompanyNoOwner::isOwner` sites keep letting the owner act across companies: `AccountController`,
`OwnerUsersController` (password reset), `RoleAssignmentController`, `NavSettingsController`, `PageSettingController`,
`AllowedIpController`, `ChatAccess`, `OwnerNoCompanyController`. The result lists each with what it allows.

## Done when

- Two-company tests for (iii), (i) and (ii) fail on `ff01012b` and pass.
- `OneCompanySqlTest` (368l) passes against the fixture recorded on `ff01012b`.
- Company, OwnerPrivate, the campaign tests and the full suite pass, but for the known failures.
