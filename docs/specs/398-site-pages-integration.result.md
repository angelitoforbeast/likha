# 398 Site pages integration: result

One integration branch, `integ/398-site-pages`, from `3cc30dd6` (main). It merges the five finished site branches of the
rebuild, in order, with `git merge --no-ff` (no rebase). Spec 393's shared pieces won every conflict. Every other branch's
keys and classes are registered against 393's `PageRead` and its controller checks (NavAccess, team scope, row caps,
time limits). Each branch keeps its own per-key limits. Nothing is pushed, deployed or migrated.

## What merged

| Merge | Branch | Head |
|---|---|---|
| `673b5671` | `feat/393-s1-order-reads` (the generic page read, six order pages) | `29796d6a` |
| `e042623c` | `feat/394-s2-write-gateway-checker1` (signed write gateway, Checker 1 reads and writes) | `62626499` |
| `c92e7876` | `feat/395-s3-marketing-summary-read` (Marketing Summary, six keys) | `e378ccc8` |
| `b7e3ea05` | `feat/396-s4-marketing-reads` (Ads Daily Output, CPP timeline views, Retrieve and its export link) | `2ce0fe02` |
| `a0cbb4fd` | `feat/397-s5-shipping-reads` (RTS, Hold, Hold orders, Supply, the Hold orders export) | `c2aabb5f` |

## Conflicts and resolutions

All of them are in the merge commits' messages too.

**One implementation of the shared pieces (393's).** `PageRead`, `PageReadLimits`, `PageReadRefused`, `ReadBudget`,
`SiteReadGuard`, `SiteReadSigning`, `SiteReadResponse`, `SitePageReadController`, the `reads/page/{key}` route, the rate
limits and the envelope `{key, built_at, data, meta: {rows, capped}}` all come from 393. Each later branch's copy of them
was dropped:

- 394: its duplicate `not_found` code, `pagePath`, page route and controller copy.
- 395: its route group, and its nested 357 envelope (`{v, site, generated_at, data: {...}}`).
- 396: its page route and `SiteReadController::page()`.
- 397: its copies of the shared classes and its `pathOf`.

**393's controller, extended with small additions (each marked "Spec 398" in the code):**

- `data.capped === true` from a read is honoured as `meta.capped` (394's Checker 1 reads cap themselves).
- `data._status = 202` answers HTTP 202: Marketing Summary still calculating (395).
- A read's `ROWS` constant names its list (`null`: no list, the controller never cuts it). This covers 395's Columns and
  Breakdown, and 396's reads.
- `data._rows` and `data._capped` become `meta.rows` and `meta.capped`: 396's reads count their own rows (the
  `CountsOwnRows` trait).
- The key pattern allows underscores: 396's keys are kept as the site built them. The read error renderer's path pattern
  allows them too.
- 397's export, `GET /api/gateway/site/reads/export/{key}` (`site-read.export`), was added on 393's pieces:
  - `SiteReadSigning::exportPath` and the guard's check of that signed path.
  - `SitePageReadController::export`, which runs the same person checks as a read (now one shared `person()` step).
  - A 15 s and 16 MiB cap, and 409 `empty` when nothing matches.
- The `WholeTimeLimit` marker. 397's reads and export limit their whole time, PHP included, as built. Under 393's
  `ReadBudget` alone only the statements are stopped. The controller now refuses `too_slow` when such a read finishes late.

**Adapted reads:**

- 394's Checker 1 reads run as the person (`SiteUser::readAs`, which turns a `PageRefused` into a `PageReadRefused`).
  They have one 4 s total budget (`ReadBudget`) on top of 394's own 4 s per statement (`PageQuery`). That is tighter than
  394 alone.
- 395's six reads keep their own limits and clock through `MarketingSummaryRead::timed()`, now `PageReadLimits`. They
  convert `_team_pages` names to page keys.
- 396's six reads keep their row counting and refusals. The Retrieve export's one-time download link
  (`/api/gateway/site/exports/{token}`, `SiteExportController`) and `SiteReadController::pagePerson` stay. `QueryBudget`
  stays for that link.

**Other files:**

- `config/site_page_reads.php`: one registry with every key below.
- `tests/Feature/Company/scan-allow.php`: the moved entries of 395 and 396.
- The samples: one `not_found` sample (393's) and 397's `error-409-empty`.
- `qa/stories.md`: every slice kept (393 to 397).

**Tests changed to fit the shared pieces:**

- The 393 envelope keeps a float's `.0`. 394's `avg_ms` and 396's bucket figures now expect `1500.0`, `50.0` and `25.0`,
  and 395's JSON compare uses `JSON_PRESERVE_ZERO_FRACTION`.
- 395 and 396 tests read the 393 envelope at the top level. Unknown keys are `not_found` (was `not_enabled`).
- 395's clock hook is `MarketingSummaryRead::$clock`.
- 396's companies test checks `key` and `data.url`.
- 396's slow test read implements `PageReadLimits`.
- `PageReadAccessTest`'s role test iterates 393's six keys: the other keys need parameters and answer 422 first.
- 397's row-cap test: `meta.rows` is the rows sent (393's meta). Its budget check uses `ReadBudget::left()`, which is null
  outside a read.

## Read keys (GET /api/gateway/site/reads/page/{key}, signed, `site_user` required)

The defaults are 2,000 rows and 4,000 ms. "Whole" means the limit covers PHP time too (397).

| Key | Spec | Class | Site page (NavAccess) | Row cap | Time limit |
|---|---|---|---|---|---|
| `order-summary` | 393 | OrderSummaryRead | /encoder/summary | 3,000 | 4 s |
| `pending-rate` | 393 | PendingRateRead | /encoder/pending-rate | 31 | 4 s |
| `encoding-timetable` | 393 | EncodingTimetableRead | /encoder/timetable | 62 | 4 s |
| `address-search` | 393 | AddressSearchRead | /jnt/address | 200 | 4 s |
| `purchases` | 393 | PurchasesRead | /ads_manager/pancake-subscription-checker | 2,000 | 4 s |
| `macro-orders` | 393 | MacroOrdersRead | /macro/orders | 2,000 | 4 s |
| `checker1` | 394 | Checker1Read | /encoder/checker_1 | 2,000 | 4 s (plus 4 s per statement) |
| `checker1-idle-summary` | 394 | Checker1IdleSummaryRead | /encoder/checker_1/idle-summary | 2,000 | 4 s |
| `checker1-ai-logs` | 394 | Checker1AiLogsRead | /encoder/checker_1/ai-checker/logs | 2,000 | 4 s |
| `marketing-summary` | 395 | Items | /owner/private | 1,000 | 12 s (202 while calculating) |
| `marketing-summary-columns` | 395 | Columns | /owner/private | no list | 4 s |
| `marketing-summary-page` | 395 | PageBreakdown | /owner/private | 400 | 8 s |
| `marketing-summary-breakdown` | 395 | Breakdown | /owner/private | 1,000 (`pages`) | 12 s |
| `marketing-summary-daily` | 395 | Daily | /owner/private | 400 | 12 s (7 days at most) |
| `marketing-summary-edit-logs` | 395 | EditLogs | /owner/private | 50 | 6 s |
| `ads_daily_output` | 396 | AdsDailyOutputRead | /ads_manager/daily-output | own count (too_large) | 4 s |
| `cpp_timeline` | 396 | CppTimelineRead | /ads_manager/cpp | own count | 4 s |
| `cpp_hourly` | 396 | CppHourlyRead | /ads_manager/cpp | own count | 4 s |
| `cpp_hourly_totals` | 396 | CppHourlyTotalsRead | /ads_manager/cpp | own count | 4 s |
| `retrieve` | 396 | RetrieveRead | /pancake/retrieve2 | own count | 4 s |
| `retrieve_export` | 396 | RetrieveExportRead (one-time link, 120 s) | /pancake/retrieve2 | link only | 4 s |
| `rts` | 397 | RtsRead | /jnt_rts | 5,000 | 8 s, whole |
| `hold` | 397 | HoldRead | /jnt/hold | 2,000 | 8 s, whole |
| `hold-download` | 397 | HoldDownloadRead | /jnt/hold | 100 a page | 8 s, whole |
| `supply` | 397 | SupplyRead | /jnt/supply | 1,500 | 15 s, whole |

**Export** (GET `/api/gateway/site/reads/export/{key}`, signed, same checks): `hold-download` (HoldDownloadExport,
/jnt/hold) runs within 15 s, whole. It is a CSV of up to 20,000 rows, at most 16 MiB, and 409 `empty` when no row
matches.

**Download link** (396): `GET /api/gateway/site/exports/{token}`. The token is 64 hex characters, good once within
120 s, and the person is checked again. The route is throttled at 30 a minute.

**Rate limits (393, every read naming `site_user`):**

- Before the signature: 1,200 a minute per address. Refusals also count in 60 a minute per address.
- After the signature: 60 a minute per gateway, actor and site user, within 1,200 a minute per gateway and actor.
- Reads without `site_user` keep today's limits.

## Write actions (POST /api/gateway/site/writes/{action}, 394)

The writes are signed with `FORBEAST_SITE_WRITES_KEY` and the site user is the actor. Each write needs an
`Idempotency-Key` (kept 24 h in the cache). A write runs as the person through `Checker1Edits`, the web page's own code.
Limits: 60 writes a minute per site user, and 60 refused calls a minute per address.

| Action | Site page | Body |
|---|---|---|
| `checker1-update-field` | /encoder/checker_1 | `{id, field, value, updated_at}`, one of the grid's columns |
| `checker1-bulk-update` | /encoder/checker_1 | `{records: [{id, updated_at, fields}]}`, at most 100 rows |
| `checker1-validate` | /encoder/checker_1 | `{ids: [...]}` |

## Switches and settings

| Name | Where | Default | What it does |
|---|---|---|---|
| `site_writes.enabled` | app_settings row | off (no row) | Opens the write gateway. When off, every write is 404 `not_enabled`. |
| `FORBEAST_SITE_WRITES_KEY` | .env | empty | The write signing key, at least 32 characters, the same value as the bot's. Empty means no write is accepted. |
| `bot_sign_on.enabled` | app_settings row (392, unchanged) | off | The bot's site menu and one-time sign-on. |

Page reads need no new switch. They answer only the bot's signed reader, with `site_user`, behind the existing
reader rows.

## Release order

1. Site first: Likha, then Incepxion. They run the same code and need the same values. Nothing to migrate.
2. Leave `site_writes.enabled` off and `FORBEAST_SITE_WRITES_KEY` empty until the bot's 101 is live with
   `FORBEAST_SITE_PAGES` on. Reads work without them.
3. Bot 101. Then set the same write key on both sides and turn `site_writes.enabled` on, when Checker 1 writes should
   start.

To go back: revert the five merges on the site. Nothing is stored except rate-limit counters, nonces and the 24 h
idempotency cache.

## Tests

- Full suite (`likha-prun.sh`, `a0cbb4fd`): 11,053 tests in 409 units. Four units were non-zero:
  - `ExampleTest` and `ItemTableFitScriptTest`: known failures.
  - `SequencePoolThroughputTest` BP_2_H: known, load-only.
  - `Company/368d` `OneCompanySqlTest::test_S_368d_C3`: failed only in the parallel run. Alone it is OK (7 tests, 121
    assertions).
- `MarketingSummaryPerfTest`'s two MySQL tests are skipped and marked risky, as on the 395 branch.
- Per merge, the touched areas:
  - SiteRead: 316 tests OK.
  - SiteRead/Pages: 101 OK.
  - SiteReads/Shipping397: 30 OK.
  - Checker1: 31 OK.
  - OwnerPrivate: 557 OK.
  - MarketingSummaryReadTest: 17 OK.
  - Jnt: 159 OK.
  - Company/380: 41 OK.
  - CompanyScanTest: 6 OK.
  - JntSupplyLifecycleTest: 51 OK.
  - Samples pin: OK.

## Open

- 393's per-person rate limits apply to every read naming `site_user`, Replies, Results and CPP included (as 393 says).
- 397's Supply search has a bug on MySQL. It was found while merging and not changed here. Hold and Supply scan whole
  tables (397's own notes).
- 395's Daily key is limited to 7 days.
- Checker 1 reads now have a 4 s total budget as well as 394's per-statement limit.
