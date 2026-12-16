# Spec 393 result: the generic site page read and six order pages for the bot

Branch `feat/393-s1-order-reads`, base `aad91c4c`. The bot's side is spec 096 in the Forbeast repo (`feat/096-s1-site-pages-shell`).
Scope 1 only: the read side. Nothing is written by a page read except rate-limit counters and the guard's nonce.

## What changed

| Commit | What |
|--------|------|
| `ba10a181` | The spec, saved as given. |
| `1faf3c9a` | The plan (`docs/plans/393-order-page-reads.md`). |
| `7ea61d8c` | Pin of the six pages' view data, recorded on the base before any query moved (`OrderPagesPinTest`, fixture `order-pages-pin.json`, 12 page URLs). |
| `6df0f294` | Each page's query moved into a service the page and the read share (`app/Services/SiteReads/Pages/Reports/*`); the controllers call them; the pin passes unchanged. |
| `af097a78` | The generic read: route, signing path, `SitePageReadController`, registry `config/site_page_reads.php`, `PageRead`, `PageReadLimits`, `ReadBudget`, the six read classes and their tests. |
| `c26c2e32` | Rate limits: per site user within a wide actor cap (S-393.2). |
| `9c1244b0` | The partner sample for the new error code `not_found`. |
| (next) "review fixes and live-volume limits" | See "Independent review" and the timings below. |
| (this commit) | This result, qa slice 393 and the site screenshots. |

## Contract (shared with bot spec 096)

`GET /api/gateway/site/reads/page/{key}?<params>&site_user=<id>` behind `SiteReadGuard`: the same headers, HMAC signature (over the
exact path, key included), nonce, actors row and company choice as Replies, Results and CPP (specs 357, 360, 378). Only an actor
listed as an exact pair reads pages; a `*` actor is 403.

In the controller, before anything is read:
1. the key is in `config/site_page_reads.php` (else 404 `not_found`);
2. `site_user` is digits (else 422 `filters`), every other parameter is one the key names in `rules()` and passes them (else 422);
   an empty value counts as left out;
3. `site_user` is an active person of the read's company (`People::find`; else 403 `actor`);
4. their role's site menu shows the page (`NavAccess::allows(role, navPath())`; CEO and Owner always; else 403 `actor`);
5. their team (spec 389, `TeamPages::visibleTo`): no page left is 403 `actor`; a list narrows the read.

Then `read()` runs in one time budget (`ReadBudget`, 4 s for every key: each statement's MySQL `max_execution_time` is the time
left, and a statement with no time left is never sent), with its caps.

Success, 200, `Cache-Control: no-store`, at most 1 MiB:

```json
{"key":"purchases","built_at":"2026-12-12T10:00:00+08:00",
 "data":{"from":"2026-12-10","to":"2026-12-11",
         "rows":[{"page":"Shop L","purchases":5,"orders":5,"diff_pct":0.0},{"page":"Shop M","purchases":0,"orders":4,"diff_pct":100.0}],
         "total":{"purchases":5,"orders":9}},
 "meta":{"rows":2,"capped":false}}
```

- `meta.rows` is the number of rows in this answer's table (`data.rows`; address search: `data.results`).
- `meta.capped` is true when the table had more rows than the key's row cap and was cut; totals are always the whole range's.
  (Both as the bot's 096 result read them: confirmed.)
- 403 `actor` means the site will not show this page to this person (not their company, inactive, the role's menu hides it, or
  their team has no page); it is also what an unlisted reader gets from the guard. (As the bot read it: confirmed.)

Errors keep the 357 envelope `{"v":1,"error":code}`:

| Code | Status | When |
|---|---|---|
| refused | 401 | signature, time, nonce or path (another key's path) wrong |
| actor | 403 | see above; also a `*` actor |
| not_found | 404 | unknown key (new code; sample `tests/Fixtures/site-reads/likha-samples/error-404-not-found.json`) |
| not_enabled, company | 404 | as in 357/378 |
| method | 405 | anything but GET |
| filters | 422 | `site_user` missing or malformed, an unknown parameter, a value the rules refuse, a range over the key's limit |
| slow_down | 429 | rate limits below |
| too_slow | 503 | the 4 s budget ran out |
| too_large | 503 | a source statement over its cap, or the answer over 1 MiB (never part of a table) |
| unavailable | 503 | anything else (logged) |

### The six keys

Same columns, filters, totals and order as the site page. Each read calls the service the page now calls.

| Key | Site page | Params | Range limit | Row cap | Source cap |
|---|---|---|---|---|---|
| `order-summary` | `/encoder/summary` | `start_date`, `end_date` (both or neither; neither = today), `page` | 60 days, the page's own test | 3,000 | 200,000 orders |
| `pending-rate` | `/encoder/pending-rate` | `start_date`, `end_date` (defaults: the 7 days to today; reversed swapped) | 31 days (the page has none) | 31 | |
| `encoding-timetable` | `/encoder/timetable` | `date_from`, `date_to` (default the 14 days to yesterday; over 62 days the last 62 with `notice: "clamped"`, as the page) | 62 days | 62 | |
| `address-search` | `/jnt/address` (search) | `q` (to 200 chars), `limit` (1 to 200, default 50) | | 200 | no database |
| `purchases` | `/ads_manager/pancake-subscription-checker` | `from`, `to` (both or neither; neither = today) | 31 days (the page has none) | 2,000 | 300,000 orders |
| `macro-orders` | `/macro/orders` | `from`, `to` (default the 7 days before today), `q`, `by` (name, name_full, alias, alias_base) | 31 days (the page has none) | 2,000 | 200,000 groups |

Data fields per key are in the plan. `*_text` fields are the page's own clock text; the page's Taglish placeholders are sent in
English ("(no page)", "(all pages)", "(all)").

Read-only differences from the page, all in the read path only (the page's own statements are unchanged):
- Purchases and macro orders add the indexed `ts_date` range (the page filters on `TIMESTAMP LIKE` / `STR_TO_DATE(TIMESTAMP)`,
  which reads the whole table). The `ts_date` trigger fills it from the same `TIMESTAMP`, so the rows are the same.
- Pending rate, purchases and macro orders are told to use `macro_output_ts_date_index` on MySQL (`TsDateIndex`): for a range
  over about a fifth of the table MySQL otherwise chose a full scan.

### Team scope (389)

For a person the chart narrows, the read gets their page names. Order summary, pending rate, purchases and macro orders keep
only those pages' rows (SQL `PAGE IN (...)`, exact names; purchases by page key). The timetable keeps the team's encoding,
J&T runs, per-page breakdown and Excel line; of the waybill print runs it drops those for another page (runs by item or for all
pages have no page and stay, with their counts). Address search has no page. A person not narrowed reads what the page shows.

## Rate limits (S-393.2)

| Call | Before the signature | After it |
|---|---|---|
| no `site_user` | 60 a minute per connection address (as today) | 30 a minute per gateway and actor (as today) |
| names `site_user` | its own address bucket of 1,200 a minute; its refusals before the signature also count in a bucket of 60 a minute per address, and once that is spent every call naming `site_user` from the address is 429 | 60 a minute per gateway, actor and site user, within 1,200 a minute per gateway and actor |

The per-person buckets apply to every read that carries `site_user`, as the spec says: the bot already sends it on Replies,
Results and CPP for linked people, so those move from 30 a minute for the whole bot to 60 per person. See "For the owner".

## Live-volume timings and EXPLAIN (local MySQL 8.0.42, made-up data)

A throwaway MySQL 8.0.42 on this PC (1 GB buffer pool, `utf8mb4_unicode_ci`, the site's migrations and indexes), loaded by other
work at the same time. 2.0 M `macro_output` orders over 150 days (about 13,300 a day, 60 pages), 0.84 M `from_jnts`, 27,000
`ads_manager_reports`, 18,000 download logs. Each read end to end (`read()` in its budget), 3 runs:

| Read | Range | Time | Plan of the big statement |
|---|---|---|---|
| order-summary | 1 day | 0.18 s | range on `macro_output_ts_date_index` (23,000 rows); `from_jnts` lookups range on `from_jnts_waybill_number_index`, 1,000 a statement |
| order-summary | 7 days | 1.55 s | range, 170,000 rows |
| order-summary | 14 days | 2.8–2.9 s | range (about 186,000 orders, under the 200,000 cap) |
| order-summary | over about 15 days | 503 `too_large` | over 200,000 orders: the page itself loads every order row into PHP |
| pending-rate | 7 days | 0.28 s | range on `ts_date` |
| pending-rate | 31 days | 1.34–1.45 s | range on `ts_date` (forced; MySQL's own choice was a full scan: 7.0 s) |
| encoding-timetable | 62 days | 0.05 s | `staff_events` range on `created_at`, `macro_output` by primary key (no staff events in this data) |
| address-search | | 1–100 ms | no database (file cached) |
| purchases | 7 / 14 / 21 days | 0.5 / 1.2 / 1.75 s | range on `ts_date` (forced) |
| purchases | over about 22 days | 503 `too_large` | over 300,000 orders (the page loads every order row) |
| macro-orders | 7 days | 0.37 s | range on `ts_date` (forced) |
| macro-orders | 31 days | 2.4 s | range on `ts_date` (forced; unforced a full scan, 2.6 s here and growing with the table) |

- The budget on MySQL: 7 days of the order summary with 50 ms answered `too_slow` after 56 ms, and the session's
  `max_execution_time` was 0 again afterwards.
- Found and fixed by measuring: the order summary's `from_jnts` lookup sent every waybill in one `IN` list. With 13,000 values
  MySQL read the whole waybill index (0.6 s for each 10,000), and over 65,535 values MySQL refuses the statement. It now sends
  1,000 at a time (range lookups); 1 day went from 0.73 s to 0.18 s. The site page shares this code and gets the same fix.
- `downloaded_macro_output_logs` has no index on `timestamp`; the page and the read scan it (18,000 rows here, 5–25 ms).

## Tests

New, in `tests/Feature/SiteRead/Pages/`:
- `OrderPagesPinTest` (pin, recorded on the base).
- `PageReadSameNumbersTest`: each key's answer equals the page's view data for the same rows and filters (6).
- `PageReadAccessTest`: unknown key, 15 bad inputs, other company / inactive / unknown person, role hidden and shown by nav
  settings, signature over the key, `*` actor, POST, each company only its own rows on both hosts, team scope (20).
- `PageReadLimitsTest`: row cap with totals kept, source caps, time budget (the next statement never sent), 1 MiB, unavailable,
  per-person and wide buckets, refusals before the signature, today's limits unchanged, empty parameters (9).

Runs (developer, 2026-12-16, after the review fixes): `tests/Feature/SiteRead` 252 tests pass (Pages: 37); `CompanyScanTest`,
`EncoderTimetable`, `368c/S3/OrdersCompanyTest`, `NightRun/OrderSummaryByDateTest`, `381/L23StaffListsTest` pass. Full suite
(parallel runner, 10 workers): 10,795 tests, 3 failures, all on the known list (`ExampleTest`, `ItemTableFitScriptTest`,
`AstraReplayCommandTest` parallel-only). An earlier full run under heavy load on this PC also had timing failures in code this
branch does not touch (`BigBroadcastTest` S_167_1, `AstraAddressRulesTest` S_26_18, `Org389/LevelsTest` S_389_A_2, which
passes alone); they did not recur.

## Screenshots

Same made-up rows (Shop L, Shop M, Dec 9–11 2026) on both sides: the bot screens (`docs/specs/096-*-desktop.png` and `-phone.png`
in the Forbeast repo) show the site's own read answers for those rows; the site pages are `393-order-summary-site.png`,
`393-pending-rate-site.png`, `393-encoding-timetable-site.png`, `393-purchases-site.png`, `393-macro-orders-site.png` (rendered
offline without the site's stylesheet, so the menu shows as plain links). Address search draws with a script: no site shot.

## Release steps

1. Site first (Likha, then Incepxion, same code): deploy. Nothing to migrate, no setting. The route answers only for readers
   already listed in `site_read.actors` as exact pairs.
2. Bot (096) with `FORBEAST_SITE_PAGES` off (the default): deploy.
3. Turn `FORBEAST_SITE_PAGES` on.

## Way back

- Bot: `FORBEAST_SITE_PAGES` off hides every page screen (404); nothing else to undo.
- Site: revert the 393 commits after `7ea61d8c` and deploy; the pin test can stay. Nothing is migrated or stored. The rate-limit
  change alone is in `c26c2e32` and the review fix to `SiteReadGuard`.

## Not decided by the spec (decisions made)

- `site_user` is required on page reads (422 without it); a `*` actor never reads a page (403).
- Success uses the contract's own top-level envelope `{key, built_at, data, meta}`; errors keep the 357 envelope.
- Range limits where the page has none (pending rate 31, purchases 31, macro orders 31 days), sized by the timings above.
- An empty parameter is the parameter left out (as the pages' forms send it).
- Placeholders in English in the answer; the page keeps its Taglish.

## Spec review

- S-393.1: each key's answer equals the page's (same-numbers tests on the page's own view data, plus the pin); unknown key 404;
  a role the menu hides is refused and the same role is let in once nav settings show it; another company's rows never appear
  on either host; row caps, source caps, the 1 MiB cap and the time budget are each tested; on MySQL the budget was seen to stop.
- S-393.2: per-site-user and wide buckets tested; calls without `site_user` keep 60 per address and 30 per actor (the existing
  `SiteReadLimitsTest` passes unchanged).
- The contract names are exactly the brief's.

## Correctness review

- Same numbers: the six queries moved, not copied; the pin recorded on the base passes after the move; the read is compared with
  the page's view data in the same test for each key, both sites' rows present.
- Company: every moved statement keeps its scope (`OrderPages::scope` / `Company::scope` / `UserCompanies::scope`); the guard
  runs the read as the signing company; `CompanyScanTest` passes with the one moved `from_jnts` entry re-pointed.
- Live tables: every `macro_output` statement of a read has the indexed `ts_date` range (forced on MySQL where MySQL would scan),
  bounded ranges, a source cap, and one 4 s budget; `chatbot_replies` and `chatbot_events` are not read.
- Team: the list only narrows; `_team_pages` cannot be sent by the caller (unknown parameter → 422).

## Independent review

A separate reviewer read both diffs (site `aad91c4c..HEAD`, bot `64c54ff2..HEAD`). Site findings and what was done:

| Finding | Done |
|---|---|
| Major: a call naming `site_user` without a valid signature got the 1,200 address bucket instead of 60 | Fixed: its refusals before the signature count in a 60-a-minute address bucket checked first (test `naming_site_user_buys_no_extra_tries_without_a_valid_signature`). An address can still spend 60 plain and 60 named tries a minute (120, was 60). |
| Major: the per-person buckets also loosen Replies, Results and CPP for linked people | Kept as the spec says ("reads that carry site_user"); raised for the owner below. |
| `from_jnts` lookup over 65,535 values fails | Fixed (1,000 per statement; also faster, see timings). |
| Empty parameters passed the rules and broke reads | Fixed (empty = left out; tested). |
| `ReadBudget` left a short limit if the old value couldn't be read | Fixed (puts 0 back); MySQL path measured above. |
| Timetable showed team members other pages' waybill print runs | Fixed (dropped; tested). |
| Macro orders 3,000 rows × 92 days could pass 1 MiB | Row cap 2,000 and 31 days. |
| Team filter matches page names exactly (the company scope trims and lowercases) | Kept: it can only under-count for a page name stored with extra spaces; noted. |
| The budget covers statements, not PHP work after the last one | Kept; PHP work after the statements is bounded by the source caps. |

Checked and found fine by the reviewer: company scope of all six moved statements against the base, the pages' defaults, error
texts, redirect and ordering, the pin fixture unchanged since its commit, access checks, the signature over the key, and the
contract names.

## For the owner

- The per-person rate limit applies to every bot read that names the person, as the spec says. Replies, Results and CPP for
  linked people go from 30 a minute for the whole bot to 60 a minute per person (1,200 for the bot). Those reads keep their own
  time limits and caps, and the bot's own read slots still limit them. If you want the per-person buckets on page reads only, it
  is a one-line change.
- At live volume the order summary answers up to about 15 days and purchases about 22 days; longer ranges answer "too large".
  The site pages themselves load every order row for these two; a grouped read would lift the limit (not in this scope).
