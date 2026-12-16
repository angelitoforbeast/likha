# Spec 395 result: Marketing Summary read by key for the bot (read only)

Branch `feat/395-s3-marketing-summary-read`, base `aad91c4c` (live). The bot's side is spec 098 in the bot repo
(`feat/098-s3-marketing-summary`, `docs/specs/098-marketing-summary.result.md`).

## What changed

| Commit | What |
|--------|------|
| `401330cf` | The spec, saved as given. |
| `aaf3113a` | Pin test first, on the code before the move: every Marketing Summary GET (36 cases, CEO / Marketing - OIC / Marketing) recorded byte for byte in `tests/Feature/OwnerPrivate/fixtures/395` (`Read395PinTest`). |
| `88de77cf` | The plan. |
| `d64f2e4e` | The reads move verbatim from `OwnerPrivateController` (5,620 lines) into `App\Services\OwnerPrivate\OwnerPrivateRead` (4,878 lines); the controller (894 lines) keeps the writes and calls the service. Split out so a key can call them without a view: `indexData`, `editLogsData`, `breakdownMatrixFor` / `breakdownRange` / `breakdownSinglePage` / `breakdownMatrixData`. Scan allow-lists follow the moved methods. The pin test passes unchanged. |
| `e95c352b` | Shared contract, read half (site side, only as far as these keys need): `GET /api/gateway/site/reads/page/{key}` (`SitePageReadController`), `config/site_page_reads.php`, `App\Services\SiteReads\Pages\PageRead`, and the Marketing Summary keys. Tests in `MarketingSummaryReadTest`. |
| `ba639068` | After the independent review and the timing: the data key removed; Daily up to 7 days and refused under a team scope; Breakdown up to 14 days with a team item list; edit logs filtered to the team before paging; the timing test and its seed; the site page screenshots. |
| `644fa0b7` | Breakdown's limit from the timing; team items matched without case; a guard on the seed; a MySQL same-answer check. |
| (this commit) | This result and qa slice 395. |

No migration, no new table, no new switch: a key is read only by an actor in `site_read.actors` (spec 357/388), exactly as Replies, Results and CPP.

## Contract

`GET /api/gateway/site/reads/page/{key}` (key `[a-z0-9][a-z0-9-]{0,63}`), behind `SiteReadGuard` like every site read: the same signing (the signed path names the key), actors, nonce, rate limits, errors and company scoping. Then, in `SitePageReadController`, in order:

1. the key is registered, else 404 `not_enabled`;
2. the actor is a site actor (a `*` pages actor is 403 `actor`), and the signed `site_user` is there (else 422 `filters`) and is an active person of the read's company (else 403 `actor`);
3. `NavAccess::allows(role, '/owner/private')`: Marketing, Marketing - OIC and CEO; else 403 `actor`. The page's own stricter checks run too (Daily: CEO only; edit logs: CEO and Marketing - OIC; others `checkAccess`);
4. the parameters are exactly the key's rules, else 422 `filters`;
5. the 389 team scope: a person whose teams give no page reads nothing (403); otherwise the team's page keys go to the read and only those pages are returned.

The read runs as that person (the page's own code, the person's own view: CEO columns only for the CEO) under the key's time limit (MySQL session `max_execution_time` for plain SELECTs, plus a wall-clock check: a late answer is 503 `too_slow`, never sent) and row cap (`meta.capped`). Answer: `{"key", "built_at", "data", "meta": {"rows", "capped"}}` in the read envelope; 202 when the page is still calculating days.

| Key | Page endpoint it answers as | Parameters | Range | Limit | Row cap (list) |
|-----|-----------------------------|------------|-------|-------|----------------|
| `marketing-summary` | `/owner/private/item-summary` (async, as the page asks) | `start_date`, `end_date`, `partial_date`, `view_as` | 92 days | 12 s | 1000 (`rows`) |
| `marketing-summary-columns` | `/owner/private` view data + `OwnerColumnSettingsController` (columns, formats, breakeven, fees, pages) | `view_as` | – | 4 s | – |
| `marketing-summary-page` | `/owner/private/page-range-breakdown` (expand rows) | `start_date`, `end_date`, `page_key` | 92 days | 8 s | 400 (`rows`) |
| `marketing-summary-breakdown` | `/owner/private/breakdown` (matrix view) | `start_date`, `end_date`, `item` | 14 days | 12 s | 1000 (`pages`) |
| `marketing-summary-daily` | `/owner/private/daily/data` | `start_date`, `end_date` | 7 days | 12 s | 400 (`rows`) |
| `marketing-summary-edit-logs` | `/owner/private/edit-logs` | `user`, `page` (page-name filter), `item`, `from_date`, `to_date`, `scope`, `source`, `changed_only`, `p` (page number) | – | 6 s | 50 (`rows`) |

Net profit is untouched: the page's own formula (gross − adspent − shipping_fee − cod_fee_actual − cod_fee_vat − cogs), moved verbatim.

## Timing (S-395.3)

`MarketingSummaryPerfTest` on a throwaway MySQL 8.0.42 on this computer, seeded by `perf-395-seed.sql` with made-up data sized like live (spec 388's sizes): 100 pages, 120 days, 1,560,000 orders (13,000 a day), 976,181 J&T rows, 72,000 ad rows (600 a day), 12,000 primary-item rows, 60,000 edit-log rows. Each read goes through the whole signed route as a CEO. Two runs each (run 1 / run 2, ms); "cold" is the first read with an empty cache.

| Key | 1 day | 7 days | 14 days | 31 days | 92 days | Answer size |
|-----|-------|--------|---------|---------|---------|-------------|
| `marketing-summary` cold | 5,178 (200) | 5,557 (202, 76/81 days) | 5,237 (202) | 5,238 (202) | 5,262 (202, 49/336) | 252 KB |
| `owner-private:warm` (job) | 421 | 2,487 | 9,577 | 23,449 | 64,946 | – |
| `marketing-summary` warm | 1,123 / 1,053 | 1,092 / 1,136 | 1,232 / 1,183 | 1,181 / 1,102 | 1,106 / 1,162 | 255 KB |
| `marketing-summary-page` | 2,434 / 2,501 | 2,330 / 2,493 | 2,499 / 2,125 | 2,456 / 2,633 | 2,284 / 2,305 | 1–80 KB |
| `marketing-summary-breakdown` | 1,182 / 1,116 | 1,296 / 1,413 | 9,578 / 2,176 | over 1 MiB (refused 422 now) | over 1 MiB (refused) | 83–734 KB |
| `marketing-summary-daily` | 3,016 / 337 | 5,824 / 3,254 | refused 422 | 16,000–20,000 before the cap | 52,000 before the cap | 1–3 KB |
| `marketing-summary-columns` | 175 cold, 21–23 warm | | | | | 11 KB |
| `marketing-summary-edit-logs` | all 290 / 230; one page 31 / 50; rts since Dec 1 83 / 74; page 500 of 1,200: 287 / 305 | | | | | 30 KB |

- The item summary answers within its inline 5 s and then 202 "calculating" while `owner-private:warm` builds the missing days (as on the page); warm reads take about 1.1 s at any range.
- Breakdown 14 days: 9.6 s on the first read (cold buffer pool, with the bot suite running alongside), 2.2 s after. Limit 12 s.
- Daily over 7 days and the removed data key cannot meet 15 s (see Decisions).
- Same answers on MySQL: `test_S_395_1_on_mysql_the_keys_answer_as_the_page` compares Daily (7 days) and the page breakdown with the page's own endpoints on this data: identical.

## Decisions

- **No `marketing-summary-data` key.** `/owner/private/data` is not called by the page's script (left from an older page). With `page_name=all` it adds up every page, past the team scope, and it builds a temporary table with `CREATE TEMPORARY TABLE … AS SELECT` over the order tables, which MySQL's `max_execution_time` does not stop: 49–66 s at 31–92 days. The spec's list (main table, daily, breakdown, item summary, edit logs, column settings) is covered by the other keys; the main table is the item summary, as on the page.
- **Daily is limited to 7 days.** The page's daily/data also builds a temporary table from a SELECT (`_jnt_agg_daily`), which the time limit can't stop; 31 days took 16–20 s and 92 days 52 s. At 7 days it takes 3–6 s. A late answer is still refused (`too_slow`), but the statement runs to its end on the server.
  **Proposal (not built):** a per-day pre-aggregate of the J&T/order join (date, page, item → counts and sums), filled by the existing warm job, so Daily and longer ranges read a few thousand rows instead of joining 1.5 M orders.
- **Breakdown is limited to 14 days:** every page × every day; 31 days is over the 1 MiB answer cap.
- **Expand rows** read the page breakdown (the page's days). The site's own chevron shows ad campaigns from another controller (`AdsManagerCampaignsController`); not in this section's keys.
- **The page's own role checks stay**, on top of the menu rule: Daily CEO only, edit logs CEO and Marketing - OIC.
- **Edit logs' `page` is the page-name filter only** and the page number is `p` (on the page the same `page` is both).
- **A MySQL timeout inside Daily** comes back from the page as a 200 with `error`; the key answers 503 `unavailable` and never passes the text (it holds SQL).

## Screenshots

`docs/specs/395-site-marketing-summary.png` (whole page, fit to width), `395-site-marketing-summary-left.png` and `395-site-marketing-summary-right.png` (2x clips): this branch's `/owner/private` for the made-up data the bot's fixtures come from (Nov 22–28, 2026, CEO), served locally on a scratch SQLite database. The bot's screen for the same data is in the bot repo (`docs/specs/098-*.png`): same columns and numbers, e.g. TOTAL ₱24,426.00 adspent, 183 orders, CPP ₱133.48, 116 proceed, P.CPP ₱210.57, TCPR 36.6%; Pahina Alpha's Prof.Profit ₱-1,831.51 in red.

## Checks

- `MarketingSummaryReadTest` 17 tests, `Read395PinTest` 36 cases, `CompanyScanTest` + `Owner385`: pass (70 tests with the pins).
- `MarketingSummaryPerfTest` on the throwaway MySQL: both tests pass (timing above; same answers as the page).
- Full suite (`likha-prun.sh`, 406 units, 10,813 tests, on `644fa0b7` plus nothing else) while the bot's suite ran on the
  same computer: 6 units not zero, each one test:
  - on the known list: `ExampleTest`, `ItemTableFitScriptTest`, `SequencePoolThroughputTest` BP_2_H, `AdsDataHealthAfterUploadTest`;
  - `BigBroadcastTest` S_167_1: fails the same way on base `aad91c4c` under load (seen in the first full run, base and
    branch side by side); passes alone on this branch (10 tests);
  - `Company/368f/ChatPerCompanyTest` 368f_3 (a stored chat file answered 404 under load): passes alone, twice, and
    the whole `Company/368f` folder passes alone (17 tests). Nothing in this branch touches chat.
- First full run (before the review fixes): `Company/381` hit the 300 s wall-clock limit under load and
  `AstraAddressRulesTest` failed; both are the same on base under the same load, and `Company/381` passes alone (94 tests).

## Spec review

- S-395.1: met for every key. The pin test was written and recorded before the move and passes after it; each key is compared with the page's own endpoint for the same person and filters (sqlite), and Daily and the page breakdown also on MySQL.
- S-395.2: met. Menu rule (`NavAccess`), the page's own checks, company (the person must be the company's; reads run under its scope), and the 389 team scope on every key (rows, page lists, item list, edit-log totals and users; Daily refused).
- S-395.3: met with bounded ranges. Each key has its own limit (4–12 s) and cap; the timing table is above. Two reads could not meet 15 s at long ranges (data, Daily over 7 days): data was removed, Daily is capped at 7 days, and pre-aggregation is proposed, not built.
- Spec vs code: the spec named "the main data table" as a key; the page's main table is the item summary (`/owner/private/item-summary`), while `/owner/private/data` is unused and unsafe to expose (above). Reported, not built.

## Correctness review

An independent reviewer read both diffs before the fixes and again after them.

First pass findings, all fixed in `ba639068` / `644fa0b7`:
- (blocker) the data key passed the team scope (`page_name=all`): removed;
- (major) temporary tables from a SELECT are not stopped by the time limit: data removed, Daily 7 days, the controller's note corrected;
- (major) no test of Daily's success path: a stubbed-answer test and the MySQL same-answer check;
- (minor) edit logs filtered after paging (short pages, company-wide totals and users), and `p` overriding the page filter: filtered in SQL before paging, `p` passed to the paginator; the web page's call is unchanged (null/null, pins pass);
- (minor) Breakdown's item list not team-filtered: now the team's items.

Second pass: no blockers or majors. Minors fixed: the seed SQL now stops unless the database's name contains "perf"; team items are matched without case. Left as notes: edit-log page names are matched by `LOWER(TRIM())` in SQL (the database's collation) and by `Company::pageKey` in PHP; an odd name (double inner spaces) can be counted in the total but dropped by the second guard. Nothing leaks either way. The Daily team guard can't be reached by a narrowed CEO (a CEO is never narrowed); it stays as a second guard.

## Way back

Nothing reads the keys until the bot's `FORBEAST_SITE_PAGES` is on. To stop them on the site, remove the bot's actor from `site_read.actors` (all site reads), or empty `config/site_page_reads.php` (page reads only; every key 404). To take the code out, revert `644fa0b7`, `ba639068` and `e95c352b`; the move (`d64f2e4e`) can stay (the pins prove the page unchanged) or be reverted after them.
