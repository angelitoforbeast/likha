# Plan 396: marketing reads (site side of bot spec 099)

Risk: high (a new signed read surface over customer data). Threat model: the rebuild brief's (untrusted = browser and
network input; trusted = signed server-to-server calls). Built in parallel with the generic read side (393); the shared
contract's names are used exactly, and only the pieces these keys need are made.

## Keys (config/site_page_reads.php)

| key | navPath | params | mirrors |
| --- | --- | --- | --- |
| ads_daily_output | /ads_manager/daily-output | day | AdsDailyOutputController::index view data |
| cpp_timeline | /ads_manager/cpp (+ the page's own Marketing/CEO rule) | start, end, cutoff_mode | CPPController::timelineData |
| cpp_hourly | /ads_manager/cpp (+ same rule) | date | CPPController::timelineHourly |
| cpp_hourly_totals | /ads_manager/cpp (+ same rule) | start, end | CPPController::timelineHourlyTotals |
| retrieve | /pancake/retrieve2 | preset, date_from, date_to, page_contains, name_contains, page | PancakeRetrieve2Controller::index (200 a page) |
| retrieve_export | /pancake/retrieve2 | the same filters, no page | a short-lived one-time site URL for PancakeRetrieve2Controller::export's JSON |

## Tasks

1. Pins first (backend, medium): golden copies of each site answer for made-up data, taken on the base code
   (daily output HTML, timeline JSON x3, retrieve HTML and export JSON). They must stay byte-equal after every later task.
2. Queries into services (backend, medium): AdsManager\DailyOutputReport (the controller's report moved; the tests that
   reflect into it follow it), MetaAds\CppTimelineData (grid, hourly, hourlyTotals), Pancake\Retrieve2Query (range,
   query, rows, export). The web controllers call them; the pins prove nothing changed.
3. Generic read (backend, high): GET /api/gateway/site/reads/page/{key} under SiteReadGuard (path signed with its key),
   PageRead interface, registry, controller: unknown key 404, signed site_user required, active person of the company,
   NavAccess on the person's role, 389 team check (refuses people with no pages; these pages are not narrowed on the
   site, so the reads are not either), Laravel validation of only the declared params, a time budget on every statement
   (default 4 s; MySQL max_execution_time / MariaDB max_statement_time from the time left, checked before each
   statement) and the answer {key, built_at, data, meta{rows, capped}} in the 357 envelope (1 MiB cap).
4. Read classes (backend, high): the six keys over the services; ranges bounded (31 days, CppRead::MAX_DAYS), row caps
   (over the cap: too_large, never a partial list), retrieve paged as the site (200).
5. Retrieve export (backend, high): a streamed answer through the bot cannot pass the shared read's 1 MiB cap (a month of
   conversations with their chat text is several MB), so the read answers a short-lived, one-time URL on the site
   (opaque 256-bit token in the cache, 120 s, bound to the company, site user, filters and the bot's origin). The URL
   answers exactly the site export's JSON, with CORS for the bot's origin only, no cookies, no-store; the bot never holds
   the rows. Time budget 20 s, 50,000 rows at most.
6. Docs, result and qa slice.
