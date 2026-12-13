# 368d: two companies on one server, the remaining gaps

## Why

368a–368c let one server hold several companies; 368c is live with one company per server. A release review of
368c (two active companies on one database) found places where one company's staff or background work can still
read, change or send with another company's data, or where activation would break the server's own company. This
spec closes them, so the second company can be activated after the data move (spec 372). Until this is live, no
second company is activated anywhere.

**With one company on a server, nothing may change**: same SQL, cache keys, lock names, schedule and screens. Every
family keeps a one-company test (SQL log or schedule list) proving it.

## Decisions already made (do not reopen)

| # | Decision | Who, why |
|---|---|---|
| D1–D10 | As in `docs/specs/368c-company-shared.md` and its amendments (every user one company; companies are rows; per-company address notes; inactive company gets no background work or login; schedule loop over active companies; unowned rows owner-only; shop-name check per company; company stamped at write time on waybills, ads and orders; orders never refused; order channels are data). | Owner, 368c. |
| D11 | `ff` and `manual` order names are channels like `4ro`, `tele`, `tcp`, `rid` (data, not code). | Owner: "parang manual lang din yun." |
| D12 | The owner (CEO of the server's own company) sees everything; another company's CEO and admins see and change only their own company. | Owner, D1/D9. |

## Work, in four slices (parallel; each slice owns its files; the reviewer merges)

Line numbers are from the review at 368c `74f48d47`; check them at the base.

### Slice A: users, access, activation (owns `app/Support/Company*.php`, `CompanySetting`, users/accounts/owner controllers, `company:activate`)
1. `/owner/users` (`OwnerUsersController` ~L38 list with `password_plain`, ~L91 reset): the owner sees all users;
   any other CEO sees and resets only users of their own company. 404 for another company's user.
2. New accounts (`AccountController` ~L59 and any other user-creating path): write the creator's company row
   (`company.user.<id>`) in the same transaction. A user created by the owner gets the owner's company unless a
   company is chosen; with two or more active companies show a company picker to the owner (English).
3. `company:activate <slug>` refuses while any active page or user of the server's own company has no company row,
   and lists them (bounded). Add `company:tag-own [--dry-run]` that writes the server's company row for those pages
   and users in bounded batches (logged). Activation output says to run it first.
4. `Company::enterJob` refuses an inactive company (throws `CompanyInactive`, so `CompanyJobGuard` drops the job).
5. Order-encode settings per company: `order_encode_import_shadow`, `_daily_cap`, `_skip_pages`, `order_encode_rules`,
   `_duplicate_hold`, `_spot_astra`, `_address_sequence` (and any other key saved by `OrderEncodeFinalController`
   ~L160–168) join `CompanySetting::KEYS`; the server's company keeps today's key names.
6. `page_settings` is unique on (page, provider, key): two companies can't have the same page name. "+ Page" and the
   Page Settings first save refuse a name used by another company ("This page name is used by another company").

### Slice B: chatbot, broadcast, Botcake, site reads (owns chatbot, Botcake, broadcast, chatblast, site-read code)
1. `Broadcast::pages()` and `validate()` (~L74, ~L86): only pages of the current company.
2. Unlooped Botcake commands (`botcake:sync-customers` via `BotcakeCustomerSync::pages()` ~L74,
   `botcake:setup-check --all`, `botcake:image-flow-check --all`, and any other command that walks every page with a
   token): filter pages through `PageCompany::of` (skip unowned and inactive, counted like the gateway).
3. `AutoChatblast` (~L50): per company through `Company::forEachActive`, so one company's error doesn't stop the next.
4. `AdGroups::storeParents` (~L388): stamp `ad_catalog` with the company (`hostColumns()`).
5. `BotcakeAccounts` "Update tokens" (~L353): only pages of the user's company.
6. `OrderEncodeTelesmsController` (~L58) resend: 404 for another company's order.
7. #26: signed site reads (`SiteIdentity`, `SiteReadGuard`): a read names its company (from the read's page or an
   explicit company parameter in the signed payload); it runs as that company when active, else 404. One company:
   unchanged.

### Slice C: orders and J&T (owns order-encode, macro, J&T, waybill, fee code)
1. `CreateJntOrder` (~L55–57): company from `OrderPages::companyOf($moId, $page)`; a null company is handled as
   `TelesmsOrders::send` does (logged, booking waits, never a TypeError). Channel orders (tele, rid, …) book with
   their stamped company.
2. `ConsolidateAndMergeJntV2Run` (~L474–503): truncate staging and winners only when the single remaining
   `bulk_run_id` equals this run's id.
3. Id-taking routes with a company check (404 for another company's row): `JntWaybillFilesController` download and
   delete (~L98, ~L121; `destroy-old` only for the user's company's files), `FeeSettingController` (~L58, ~L88),
   `JntReturnScannedController`, `MacroGsheetController` cancel (~L34: only the user's company's import).
4. Order reads by page name (about 106 reads in 58 files, listed in `docs/specs/368c-s3.result.md`): convert to
   `OrderPages::scope` at least every order, J&T, print, encoder, TeleSMS and report screen; list any left with the
   reason. One company: same SQL as today (SQL-log test per family).

### Slice D: sheets and imports (owns gsheet groups, Checker2, PSID sheet, J&T chatblast sheet, conversation tracker, cancel detector)
1. `GsheetGroupController` (~L195 delete-rows, update, destroy, values): only the user's company's groups (company
   column the 368a way, NULL = server company).
2. Import settings controllers (Checker2 sheet, Botcake PSID sheet, J&T chatblast sheet, conversation tracker,
   cancel detector): settings per company; list, change and delete only the user's company's.
3. `CancelDetectorImportController`, `ConversationTrackerImportController`: list and delete only the user's
   company's rows.
4. Their scheduled or queued imports run per company (`forEachActive` or the row's company with `runAs`); list
   commands for the schedule loop in the result (slice A wires them at merge, or the merge does).

## Rules for every slice
- Migrations: add nullable columns (INSTANT where MySQL allows, else INPLACE/LOCK=NONE, never COPY on a live table);
  one statement per change; `lock_wait_timeout` 5; rerun-safe; no backfill of existing rows (NULL = server company).
- Default company keeps today's key names, cache keys, lock names and schedule entries.
- Only slice A edits `app/Support/Company*.php`, `CompanySetting` and `routes/console.php`; others list what they need.
- Every item: a two-company test (both active) that fails before the fix, plus the one-company check.
- `php -l` on changed files; `tests/Feature/Company` passes; full suite adds no new failures (known: ExampleTest,
  ItemTableFitScriptTest, SharedPagesBasePinTest `/owner/private`; parallel flakes in `docs/specs/368c.result.md`).
- Page text in English. No company name in app code. No attribution lines and no person names in commits.

## Done when
- Every item above is done or listed in the result with its reason.
- The review's proven leaks (other company's users and passwords; new account company; broadcast on another
  company's page; CreateJntOrder TypeError) each have a failing-before, passing-after test.
- A two-company test shows: activation refuses until own pages and users are tagged; after `company:tag-own` it
  succeeds and the server's company keeps all its pages, orders and sends.
- One company: SQL logs and `schedule:list` equal the base.

## Out of scope
The data move (372), activating a company on a live server, the `from_jnts` index (`database/migrations/later/`),
incepxionbot/DNS, the ads screens reading by page id (follow-up).
