# Spec 397 result: the RTS, Hold and Supply pages read by the bot

Branch `feat/397-s5-shipping-reads`, base `aad91c4c` (live). Bot side: spec 100 on `feat/100-s5-shipping-pages`.

## What changed

| Commit | What |
|--------|------|
| `c642d942` | The spec, saved as given. |
| `3f98d7d0` | The plan. |
| `bd5ab098` | Pin tests of the four pages and the Hold export on made-up rows, before anything moved (`ShippingPagePinTest`, fixtures in `tests/Feature/SiteReads/Shipping397/fixtures`). |
| `bddea9b6` | The pages' work moved unchanged into `app/Services/Jnt/RtsReport`, `HoldReport`, `HoldDownloadReport` and `SupplyReport`; the four controllers call them. Two older tests now call the services. |
| `0c6fc0c8` | The shared page read (the pieces spec 393 names, kept minimal) and a page export: `GET /api/gateway/site/reads/page/{key}` and `GET /api/gateway/site/reads/export/{key}`, `config/site_page_reads.php`, `config/site_page_exports.php`, `PageRead`, `PageReadLimits`, `PageReadRefused`, `PageExport`, `ReadBudget`, `TeamFilter`, `SitePageReadController`. New error codes `not_found` (404) and `empty` (409) with their samples. |
| `3dc9dccf` | The keys `rts`, `hold`, `hold-download`, `supply` and the export `hold-download`; the reports take a reader's team (`forTeam`); tests. |
| `7afcaeb2` | Review fixes: a team's Supply profit counts only its own pages' slices and ads; a `*` actor never reads a page or export; export file names at most 120 characters. |
| `6cebb275` | A team's RTS senders come from its company's mappings only (`Company::scope` on `page_sender_mappings`); the company scan allow list follows the Supply reads from `JntSupplyController` to `SupplyReport` (same reasons). |
| (this commit) | This result, the site screenshots and qa slice 397. |

No migration, no new index, no new table. The site pages answer as before (pin tests).

## Keys

| Key | Site page | Menu path | Row cap | Time limit | Parameters |
|-----|-----------|-----------|---------|------------|------------|
| `rts` | `/jnt_rts` | `/jnt_rts` | 5,000 groups | 8 s | `from`, `to` (both or neither; no dates = this month; at most 93 days) |
| `hold` | `/jnt/hold` | `/jnt/hold` | 2,000 rows | 8 s | `from`, `to` (no dates = the 1st of last month to today), `q`, `group`, `per_date`, `include_blank`, `lookback_days`, `as_of_date` |
| `hold-download` | `/jnt/hold/download` | `/jnt/hold` | 100 a page | 8 s | `from`, `to`, `page_name`, `q`, `p` |
| `supply` | `/jnt/supply` | `/jnt/supply` | 1,500 items | 15 s | the page's 14 form parameters |
| export `hold-download` | `/jnt/hold/export` | `/jnt/hold` | 20,000 rows, 16 MiB | 15 s | `from`, `to`, `page_name`, `q` |

Every answer is `{"key","built_at","data","meta":{"rows","capped"}}` (at most 1 MiB); the export is the page's CSV with
`Content-Disposition: attachment`, `no-store`, `nosniff`. Supply is view only: `can_edit` is always false and the bot
shows the 11 write controls disabled with "Edit on the site".

## Decisions

- **Export: streamed through the bot, not a signed site URL.** The bot asks the site for the file with the same signed
  server-to-server call as every read and sends the bytes to the browser. Nothing in the browser ever holds a link to a
  file of names, phones and addresses, and no new kind of signed URL exists. The file is at most 16 MiB and 20,000 rows
  (refused `too_large` above that) and is held in memory in the bot, never on disk.
- **Hold and Hold orders have a default range** (the 1st of last month to today, at most 93 days) where the site page,
  with no dates, reads every order. An unbounded read of `macro_output` is not allowed for the bot.
- **Team scope narrows the rows** (spec 389), as the 393 contract does for its keys. The plan said the shipping keys
  would answer as the site page with no team narrowing; the review showed that would let a team member read every page's
  orders, so each report takes the team's pages: orders by `mo.PAGE`, RTS by the senders mapped to the team's pages,
  Supply's primary-item slices (and so their ad spend) by page key. The site pages pass no team and answer as before.
- **Row caps**: Hold 2,000 and Supply 1,500 (the plan said 3,000): Supply's 1,500 trimmed rows stay under the 1 MiB answer.
- **Merging with 393**: `PageRead`, `PageReadLimits`, `PageReadRefused`, `ReadBudget`, `TeamFilter`, the registry and
  the page route are the same contract as 393's. Keep 393's copies at the merge, and add from this branch: the `export`
  route and `SitePageReadController::export`, `PageExport`, `config/site_page_exports.php`, the `empty` status, and the
  signing path of `export/{key}`. The four shipping keys need only `rules()`, `navPath()`, `read()` and `_team_pages`.

## Timing (made-up data sized like production)

A throwaway MySQL 8.4 in Docker on the developer's Windows laptop (1 GB buffer pool), seeded with 2,000,000
`macro_output` rows over 150 days (60 pages, 300 items with "2 x"/"3 x" variants), 843,229 `from_jnts` rows, 27,000 ad
rows, 9,000 primary-item slices. Each key ran through the read's own `ReadBudget` with no limit, 3 rounds, "now"
2026-12-10 12:00. The seed covers only 150 days, so the default ranges are a large share of the table: MySQL picks a
full scan of `macro_output` for the Hold ranges (EXPLAIN: `type ALL`, 1.9 M rows) where a table of more months would
use `ts_date`. Production may be faster or slower; these are the shapes.

| Key | Case | Avg | Max | Over 10 s | Over 30 s | Over 60 s | Rows | Answer | Limit | Meets it |
|-----|------|-----|-----|-----------|-----------|-----------|------|--------|-------|----------|
| rts | this month (default) | 0.6 s | 0.7 s | 0/3 | 0/3 | 0/3 | 238 | 64 KiB | 8 s | yes |
| rts | 93 days | 5.2 s | 5.4 s | 0/3 | 0/3 | 0/3 | 1,946 | 523 KiB | 8 s | yes |
| hold | default (item name per date) | 12.4 s | 20.4 s | 1/3 | 0/3 | 0/3 | 104 | 15 KiB | 8 s | **no** |
| hold | ITEM units per date, 93 days | 34.9 s | 35.1 s | 3/3 | 3/3 | 0/3 | 189 | 47 KiB | 8 s | **no** |
| hold | page list, search | 15.7 s | 17.9 s | 3/3 | 0/3 | 0/3 | 3 | 0 KiB | 8 s | **no** |
| hold-download | default, page 1 | 21.8 s | 22.7 s | 3/3 | 0/3 | 0/3 | 100 | 30 KiB | 8 s | **no** |
| hold-download | 93 days, last page | 43.7 s | 44.6 s | 3/3 | 3/3 | 0/3 | 0 | 1 KiB | 8 s | **no** |
| hold-download | one page, search | 7.1 s | 9.2 s | 0/3 | 0/3 | 0/3 | 100 | 30 KiB | 8 s | mostly (1 of 3 over) |
| supply | default | 20.0 s | 24.7 s | 3/3 | 0/3 | 0/3 | 82 | 47 KiB | 15 s | **no** |
| supply | search, 7-day velocity | — | — | — | — | — | — | — | 15 s | fails on MySQL (below) |
| export | default range | 10.6 s | 10.7 s | 3/3 | 0/3 | 0/3 | 9,697 | 1,092 KiB | 15 s | yes |
| export | 93 days | 1.1 s | 1.1 s | 0/3 | 0/3 | 0/3 | over 20,000 | — | 15 s | refused `too_large` (by design) |

On the live server a key over its limit answers `too_slow` (MySQL stops the statement at the time left) and the bot
shows its error state; nothing runs past 15 s. These keys answer as slowly as the site pages themselves, which run the
same statements with no limit.

### Why, and the pre-aggregation proposed (not built)

- **Hold and Hold orders**: every case is an anti-join of the range's `macro_output` rows against `from_jnts`
  (`LEFT JOIN from_jnts ON waybill_number = waybill WHERE waybill_number IS NULL`), plus the label universe and the
  recent window over the same range. Proposal: a `hold_orders` table (order id, page, item, `ts_date`, waybill) kept by
  the J&T import and the order encode (insert on PROCEED with a waybill, delete when its waybill arrives in `from_jnts`).
  Hold and Hold orders then read only the held orders (thousands, not millions), by `ts_date`.
- **Supply**: two statements have no date bound and scan all of `macro_output` (EXPLAIN `type ALL`, no usable index):
  `MAX(ts_date)` and `MIN(ts_date)` per `ITEM_NAME` (last order date and first order date for the lifecycle). Proposal:
  an `item_order_dates` table (item name, first date, last date) updated when orders are encoded; or, cheaper and not a
  pre-aggregation, an index on (`ITEM_NAME`, `ts_date`), which turns both into a loose index scan. Velocity and class
  counts are bounded by `ts_date`.

## Found, not changed

- **Supply's item search fails on MySQL, on the live page too.** `SupplyReport` (moved unchanged from
  `JntSupplyController`, line 291 at `aad91c4c`) does `->where($itemCol, 'like', …)` with `$itemCol` already quoted
  (`` `ITEM_NAME` ``), so Laravel quotes it again: `Unknown column '`ITEM_NAME`'`. The site page's search answers a
  500; the bot's Supply with a search shows its error state. The fix is one line (`'ITEM_NAME'` or `whereRaw`); it is
  a change of the site page's behaviour, so it waits for the owner.
- The Hold CSV does not neutralise cells starting with `=`, `+`, `-` or `@` (spreadsheet formulas); same as the site's
  own export.

## Spec review (S-397.*)

- S-397.1: each key returns the page's rows, totals and order for the same made-up rows and filters (pins in
  `ShippingReadTest`, the page's own view data compared); the site pages answer as before (`ShippingPagePinTest`); a
  role whose menu hides the page, an inactive person, an unknown person, a person of the other company, a `*` actor and
  a team with no page are refused before any shipping table is read; another company's rows never come back
  (`ShippingCompanyTest`); row caps and the time limit are tested; the timing table is above. Differences from the site
  page: the default range of Hold and Hold orders (above), and a team reads only its pages.
- S-397.2: the export is the page's file byte for byte for the same filters; 409 `empty` when there is nothing; refused
  over 20,000 rows; nothing is stored by the bot (bot test).

## Correctness review

An independent reviewer read both diffs. Fixed: Supply profit for a team counted other pages' slices and ads (medium);
a `*` actor could read pages (low); long page names made export names over the bot's 120 characters (low). Reported, not
changed: the full scans above (medium; proposal above). Also fixed after the review: RTS team senders were read from
every company's `page_sender_mappings` (rows stayed in the company through `JntRows::scope`); now `Company::scope`.

## Tests

- `tests/Feature/SiteReads/Shipping397`: 30 tests (pins, reads, company, team, refusals, caps, time limit, export).
- `tests/Feature/SiteRead`: 215 tests, all pass (the samples now include `not_found` and `empty`).
- Full suite (`likha-prun.sh`, at `7afcaeb2`): 10,788 tests, 9 failures in 8 classes. Known: ExampleTest,
  ItemTableFitScriptTest; known parallel-only: SequencePoolThroughputTest BP_2_H, Company/368c AdPagesUploadTest, MetaAds,
  AstraReplayCommandTest. New: CompanyScanTest (this branch: the Supply reads moved files; fixed in `6cebb275`, now
  passes); BigBroadcastTest and AstraAddressRulesTest pass alone (10 and 100 tests), timing under parallel load, files
  this branch does not touch.
- After `6cebb275`: Shipping397 30, CompanyScanTest 6, JntSupplyLifecycleTest and Company/380 pass.

## Way back

Revert the branch's commits (or do not merge it). The pages keep working either way: the refactor commit is the only one
that touches them, and its pin tests show the same answers. The throwaway timing database was a local Docker container,
removed after the run.
