# Spec 396 result: marketing read pages for the bot (site side)

Branch `feat/396-s4-marketing-reads`, base `aad91c4c` (live). Bot side: Forbeast spec 099, branch
`feat/099-s4-marketing-pages`. Not pushed, merged or deployed.

## What changed

| Commit | What |
|--------|------|
| `99fb67e3` | The spec, saved as given. |
| `d84d692a` | The plan (`docs/plans/396-marketing-reads.md`). |
| `b3fe6392` | Pins taken on the base code: the daily output HTML (today and Dec 4), the timeline JSON (buckets, hourly, hourly totals), Retrieve HTML and the Retrieve export JSON for made-up data (`tests/Fixtures/396-pins`). |
| `01d4799d` | The queries move out of the controllers into services the pages call: `AdsManager\DailyOutputReport`, `MetaAds\CppTimelineData`, `Pancake\Retrieve2Report`. The controllers are thin; the pins stay byte-equal. |
| `99bee498` | The page reads: `GET /api/gateway/site/reads/page/{key}` behind `SiteReadGuard` (key in the signed path), registry `config/site_page_reads.php`, `PageRead`, `QueryBudget`, six keys, and the one-time export URL `GET /api/gateway/site/exports/{token}`. |
| `2a5765a0` | The `not_found` error sample for the bot's fixtures (`SiteReadSamplesTest` requires one per error code). |
| `4571a6c4` | Review fix: the daily output read takes the main items of the read person's company, not the default company's. |
| `1bdea929` | The export link uses the company's own address (`Company::url`) only; no address: `unavailable` (the company scan forbids reading `app.url` outside the company helper). |
| `f0b6a8e9` | Screenshots of the site pages for the same made-up data the bot shows (`docs/specs/396-screens/`). |
| (this commit) | This result and qa slice 396. |

No migration, no new table, no setting. Nothing changes for the site's own pages (pins).

## Keys

| Key | Site page | Params | Bounds |
|-----|-----------|--------|--------|
| `ads_daily_output` | /ads_manager/daily-output | `day` | D, D-1 and the 14-day table, as the page; 4 s |
| `cpp_timeline` | /ads_manager/cpp timeline, Buckets | `start`, `end`, `cutoff_mode` | 31 days (`CppRead::MAX_DAYS`), 4 s; no row cap of its own (finding 3) |
| `cpp_hourly` | timeline, Hourly | `date` | one day, 4 s, 500 pages (`CppRead::MAX_PAGES`) |
| `cpp_hourly_totals` | timeline, Hourly totals | `start`, `end` | 31 days, 4 s |
| `retrieve` | /pancake/retrieve2 | `preset`, `date_from`, `date_to`, `page_contains`, `name_contains`, `page` | 31 days, 200 a page (as the site), 4 s |
| `retrieve_export` | Retrieve, Copy All | the same filters, no page | link only; the URL: 20 s, 50,000 rows |

Every read: signed `site_user` required, active person of the company, `NavAccess` on the person's role for the page's
path (the timeline keeps `CPPController`'s own Marketing/CEO rule too), 389 team check, only the declared params
(Laravel validation, 422 `filters`), a time budget on every statement (MySQL `max_execution_time` from the time left;
timeouts answer `too_slow`), over a row cap `too_large` (never a partial list), envelope
`{key, built_at, data, meta: {rows, capped}}` in the 357 answer, 1 MiB cap. Unknown key: 404 `not_found`.

## Decision: the Retrieve export is a short-lived site URL

Streaming the file through the shared read is not possible: the read answer is capped at 1 MiB and a month of
Retrieve rows with their chat text is several MB. So `retrieve_export` answers a one-time site URL:
`<company address>/api/gateway/site/exports/<64 hex>`, a 256-bit token in the cache for 120 s, bound to the company, the
site user, the page path and the filters. The URL answers exactly the site export's JSON (same rows as
`PancakeRetrieve2Controller::export` for the same filters), once (`Cache::add` on a used marker), re-checks that the
person is still active and still sees the page, with `Cache-Control: no-store` and `nosniff`. The bot never holds the
rows: the browser fetches the URL (no cookies) and builds the copy text itself.

Change against the plan: the plan bound the token to the bot's origin with CORS for that origin only. Laravel's CORS
middleware answers the API's configured CORS (`api/*`, any origin, never credentials) before the route runs, so an
origin-only rule could not be kept without changing the API's CORS for every route. The URL therefore takes the API's
CORS. What protects it is the token itself (256 bits, one use, 120 s, no cookies used or sent), not the origin.

## Spec review notes

- S-396.1: pins per page (`MarketingPagesPinTest`, base code answers kept byte-equal), read = page for the same made-up
  data and filters per key (`MarketingPageReadsTest`), menu-hidden role and inactive person refused, other company's
  data never returned (`MarketingPageCompaniesTest`, two companies), caps (`too_large`) and time limits (`too_slow`).
- S-396.2: the URL answers the site export's own JSON for the same filters; no file is stored anywhere (cache holds
  only the token's filters for 120 s).
- Gap against the spec's CppRead bounds: the timeline reads keep 31 days and 4 s, and Hourly keeps 500 pages, but the
  Buckets grid has no 200k-row cap (it reads grouped snapshot rows, one per page per bucket per day; 4 s stops it).
- Not team-narrowed: these pages are not narrowed by team on the site, so the reads are not either; a person with no
  pages in a 389 team setup is refused as in 389.
- Not in the reads (site page parts that are not data): the timeline cell detail modal (`/timeline/detail`), the daily
  output Video modal, the Hourly totals 5-minute auto-refresh.

## Correctness review notes

An independent reviewer read both diffs. Findings and what was done:

1. Major: the daily output read used the default company's roster for main items: fixed (`4571a6c4`, test
   `OwnRosterScreensTest::test_396_a_signed_read_takes_the_main_item_of_the_read_person_s_company`).
2. The export ran `Company::runAs` even on a one-company server: fixed (single company runs as is).
3. The CPP Buckets grid groups by `DATE()` with no index use and has no 200k row cap of its own: it is the site's own
   query, bounded by 31 days and the 4 s budget. Left as is.
4. 200 Retrieve rows with long chats could pass 1 MiB (answer `too_large`), and invalid UTF-8 in chat text answers
   `unavailable`. Risk noted; same rows the site page shows.
5. The export holds up to 50,000 rows in memory (as the site's own export). Left as is.
6. Copy All on browsers without the clipboard API: fixed on the bot (copy command fallback).
7. `app.url` fallback for the export address: removed (`1bdea929`); no company address answers `unavailable`.
8. CORS differed from the plan: see the decision above.
9. No menu link to the bot screens: the menu is spec 095.
10. Missing tests: export `too_slow` added; export `too_large` (over 50,000 rows) is not tested.

## Checks

- `tests/Feature/SiteRead/Pages`: 64 tests, 644 assertions, OK. `tests/Feature/SiteRead` (all): OK after the samples
  fix. `CompanyScanTest` OK. `OwnRosterScreensTest` OK. AdsDailyOutput, 368l, 376, CPP (158), scan and 381 tests OK.
- Full suite (`likha-prun.sh`, 406 units, 10,727 tests): 12 units non-zero. Known: ExampleTest, ItemTableFitScriptTest;
  parallel-only known: AstraReplayCommandTest, GatewaySendStallsTest, SequencePoolThroughputTest BP_2_H,
  AdPagesUploadTest (368c), AdsDataHealthAfterUploadTest. Rerun alone: PageSettingsScreenTest OK (15),
  SiteReadResultsTest OK (19), CompanyScanTest failed on the `app.url` line, fixed in `1bdea929`, OK.
  BigBroadcastTest S_167_1 (3,797 of 5,000 handed at once) and AstraAddressRulesTest S_26_18 (38.7 s over a 25 s
  limit) also fail alone on this machine: timing tests in files this branch does not touch (Chatblast, NightRun).

## Screenshots

`docs/specs/396-screens/396-site-*.png`: the site pages (daily output today and Dec 4, Retrieve, CPP Buckets, Hourly,
Hourly totals) for the made-up data; the bot's screens for the same data are in Forbeast `docs/specs/099-screens/`.
The site page labels are Taglish ("Araw", "Tingnan"); the bot's are English.

## Way back

Revert the commits above (no data to undo). The bot switch `FORBEAST_SITE_PAGES` off hides every bot screen; the site
reads answer only signed bot calls.
