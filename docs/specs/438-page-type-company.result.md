# 438 — result

Branch `fix/438-page-type-company`, from 33ed4031 (live). No migrations.

## Cause

`PageType::ofPages` (app/Support/PageType.php) read the `chatbot.page_type` rows with
`Company::scope($q, 'page_name', $co)`, where `$co` was the caller's company or, when null, `Company::current()`. A page of
another company was outside that scope, so its row was never read and the page fell back to a business type (its own
company's when `$co` was null, the caller's when `$co` was given). Under the server's company (command line, a job or
webhook running as incepxion) a Likha Appointments page in an Orders company therefore answered Orders; under Likha an
Incepxion Appointments page answered Orders too.

## 438-1 Callers and their company context

| Caller | Runs in | Wrong answer before 438? |
|---|---|---|
| `PageType::of/ofPages/appointments` with no `$co` (the root) | whatever company is current | yes, whenever current is not the page's company (CLI, a job or webhook as the server's company) |
| `PageSettingsScreen::summaries` 243, `ofPages($pages, Company::current())` | web request / identity API (`PageSettingsIdentityController` 42, `Company::as(actor company)`); pages = the company's own list | no (the pages are the current company's) |
| `PageSettingsScreen::editor` 553, `save` 771 (`PageType::of($page)`) | web / identity API, as the person's company; page checked against the person's pages | no in practice; yes if ever reached for another company's page |
| `PageSettingsScreen::fields` 134 → `ChatbotFields::usedForMap` 269 (used_for filtering) | current company; it is the company's own "+ Column" setting, not a page's | no (company setting by design; out of scope) |
| `PageSettingsApi::generate` 155 (`PageType::of`) | web / identity API, as the person's company | no in practice |
| `PageGenerate::plan` 249 (Generate) | after the response, inside `Company::as($co)` of the person who started it (`start` 113/135) | no in practice; yes if the runner's company is not the page's (test 438-3 Generate) |
| `BookingPages::appointmentsOf` 53 (`ofPages($all, $co)`), `pick`, `forUser`, `ofCompanyPage` | web (`BookingsController` 183), identity API (`BookingsIdentityController` 88), flow steps; pages filtered to `Company::ofPage($name) === $co` first | no (the pages are `$co`'s) |
| `BookingDesk::setupTarget` 176 (`of($own, $co)`), `guard` 49 / 170 (`companyHasAppointments($co)`) | web / identity API, `$co` = the person's company | no |
| `BookingFlow::create` 48 (`appointments($page, $co)`) | web / identity API; page from `BookingDesk::page` (the person's pages) | no |
| `BookingSteps::run` 247-248 (flow reply path: Botcake webhook `BotcakeChatController` 181 / gateway `GatewayPageValuesController` 61 / FlowEngine) | `Company::as(Company::ofPage($run->pageName))`, then `page()` 272 `companyHasAppointments($co)` + `ofCompanyPage` | no (switches to the page's company first) |
| `BookingSteps::forEditor` 224 | flow editor web request, `$co` given | no (company-level) |
| `Reminders::run` (bookings:remind, every minute, `Company::forEachActive`) | scheduled command, each active company | no: it does not ask a type (amendment 424-2, follows the bookings) |
| `ChatblastNav` 90, `PageSettingsGrid` 131, `BusinessType::of($co)` in Integrations / Platform companies / SiteIdentity | web, the person's company | no (company-level business type, not a page's) |
| `BusinessType::anyAppointments`, `PageType::anyAppointmentsPage` (nav switch) | any | no (server-wide by design) |
| Scheduled commands (routes/console.php, per-company entries with `--company`), queue jobs, listeners | — | none of them asks a page's type today (no PageType/BusinessType/usedFor use in app/Console, app/Jobs, app/Listeners) |
| Gateway / bot page values (`GatewayPageValuesController`) | `Company::as($co)` of the page | reads the stored `page_type` value by page name (PageSettings), no fallback computed; bot out of scope |

## 438-2 Change

`app/Support/PageType.php`:

- 29-53 `ofPages`: groups the pages by `companyOf($page, $co)` and reads each group's stored types in that company
  (`stored()`, one read per company of the pages asked: one for a list of one company's pages, as before); a page with no
  valid row takes `BusinessType::of(<that page's company>)`. Answers in the order asked.
- 55-63 `companyOf` (new, public): `Company::tagOf($page) ?? $co ?? Company::ofPage($page) ?? Company::current()`: the
  page's own company row wins; a page with no company row keeps the rule before (the caller's company, else ofPage, else
  current), so untagged pages and one-company servers read as before.
- 65-79 `stored` (new, private): the old read, `Company::scope(..., 'page_name', $co)` of the given company (its rows only).

No other file changed; every caller above gets the fix through `of` / `ofPages` / `appointments`.

## 438-3 Tests

New `tests/Feature/Bookings412/PageTypeCompany438Test.php` (7 tests): a Likha Appointments page in an Orders Likha
(production's shape) asked with no context (CLI, webhook), as incepxion, with `$co = incepxion`, from a queued job
dispatched by incepxion, from a command with and without `--company` (RunsForCompany), and by Generate's plan under
incepxion; an Incepxion Appointments page under Likha (also with `$co = likha`, and mixed lists in order); no-row pages
falling back to their own company's business type both ways; isolation (reading writes no row, Incepxion's booking pages
and `companyHasAppointments` do not take Likha's page, Likha's do not take Incepxion's).

Before the fix (33ed4031 PageType.php): 6 of 7 fail (`orders` instead of `appointments`), isolation passes.
After: OK (7 tests, 72 assertions).

## 438-4 Suite

Full suite (C:\tools\likha-prun.sh, 6 jobs): 449 units, 11777 tests, 8 units nonzero. The failures:

- Known at 33ed4031: ChatbotDataSpeed S_207_9, CopyValues S_343_3 and S_343_4, ExampleTest, ItemTableFitScript,
  Read395Pin S_395_1; flaky: AstraReplayCommand S_31_3. MarketingSummaryPerf: skipped (2 skipped, as at the base).
- Company/368c `AdPagesUploadTest::test_S3_the_missing_pages_of_the_last_60_days_for_the_owner_page`: failed once in
  the parallel run; it does not touch page types. Run again alone with this change: OK (16 tests); the whole
  tests/Feature/Company/368c folder with this change: OK (121 tests, 2050 assertions). Same file with the 33ed4031
  PageType.php: OK (16 tests). Flaky under load, not a new failure.

No new failures. Bookings412 (PageType424, BookingSetup436 and the rest), Chatblast PageType424 / PageType424Script,
Company (368*, ScanAllow424) and SiteIdentity all pass in the run.
