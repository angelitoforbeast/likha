# 380 result

Branch `fix/380-company-leaks-slow-pages`, based on `e53f4590` (live). Nothing was pushed or deployed. The head SHA is
the commit that adds this version of the file (`git log -1`).

Rounds:
- **1. The spec.** The plan was approved, along with the reviewer's answers: join the Catalog table list with the old
  list; `Company::host()`/`current()` counts as a scope only as the operand of a `host_scope` predicate; the collation is
  case-insensitive; build the index; the `macro_output` aggregate goes to the follow-up; leave `later/…369440` unreleased.
- **2. The scan, strict (per statement everywhere).** It flagged 733 sites, so I stopped and reported. The reviewer
  chose option B for this branch.
- **3. Fixes and the scan, option B.** All the fixes are built. Option B also flags more than 30 sites (304, or 209
  with the narrowest trigger), so the scan rework is **not committed**; I stopped and report it here (see "Scan rework").
- **4. The reviewer's ruling.** S-380.9 moves to the follow-up spec. No unreviewed site is allow-listed (that would bless
  it). The two-company route test (S-380.10) is this branch's guard.

## Story changes

- **S-380.9 moved to the follow-up spec.** Option B still flags 209–304 unreviewed sites, and the strict scan flags 733.
  On this branch, the two-company route test (S-380.10) guards the routes of this spec instead. The follow-up also covers
  `rts:daily-estimate` running only for the default company (see accepted findings).

## Changes

### Leaks (A1–A7)

| # | Where | Fix | Commit |
|---|---|---|---|
| A1 | `JntRemittanceController@index` (three `from_jnts` sums) | `JntRows::scope()` on each statement | `fedb7a5a` |
| A2 | `JntSupplyController@index` ad spend per (day, page key) | `CompanyView::ads(…, Company::current())`. It could mix: two companies keeping the same page name added up each other's spend | `3db2238e` |
| A3 | `JntOrderUiController` status gate (`index`) and `batchPage`'s gate and orders | one helper `pageOrders()` = `OrderPages::scope(…, 'PAGE', $co)` + day + page. It could mix: `ensurePageName()` allows the company's own order channels, and a shared channel name carries the other company's orders (their `macro_output_pages` row); the batch would have shipped them | `768aaca2` |
| A4 | `ItemController@index` page filter | `CompanyView::adPageNames()` (below) | `08c1e2e2` |
| A6 | `LikhaOrderImportController@view` list and page filter | `Company::scope(…, 'page_name')`, the rule `deleteAll` in the same method already used | `84431556` |
| A7 | `ItemTypeMappingController` `grouped` (unmapped names) and `inline` (item list) | `OrderPages::scope()` on both. The unmapped query moved into `unmapped()` (its page uses MySQL `GROUP_CONCAT … SEPARATOR`, which SQLite can't run) | `53b45467` |
| found | `AnalystRts::all`, `AnalystRtsDaily::dayRowsSince` / `pctRows` (page_settings, provider `analyst`) | `PageRows::table('page_settings')` (host_scope, NULL = the default company), through the new `AnalystRts::rows()` | `250040c9` |

### Slow pages

| Page | Statement | Cause | Change | Commit |
|---|---|---|---|---|
| `/jnt/remittance` | the three `from_jnts` aggregates | `DATE(col) BETWEEN`, `LOWER(status)` | `col >= 'start 00:00:00' AND col < 'end+1 00:00:00'`; `status LIKE 'delivered%'` (collation below); `DATE()` stays in SELECT / GROUP BY | `fedb7a5a` |
| `/jnt/hold` | count, label universe, by item / page, "within N days", per date | `STR_TO_DATE(mo.TIMESTAMP)` in every WHERE | `mo.ts_date >= first day AND mo.ts_date < last day + 1` (the trigger-set, indexed column). The per-date `GROUP BY` keeps `DATE(STR_TO_DATE(…))` over the range's rows | `e135445e` |
| `/owner/private/item-summary` | `AnalystRts::all()` page_settings reads | `LIKE 'rts_pct:%'`: `_` is a wildcard, so the range on `(provider, key, active)` stops at `rts` (every `rts_day:` row), and the active read had no key at all | escaped prefixes (`rts\_pct:%`, `rts\_reason:%`, `rts\_day:%`; SQLite adds `ESCAPE '\'`). No index | `250040c9` |
| `/owner/private` (and `/item`) | `SELECT DISTINCT TRIM(page_name) … WHERE host_scope …` | no index on `host_scope`; `TRIM()` blocks a loose index scan | `CompanyView::adPageNames()`: inner `SELECT DISTINCT host_scope, page_name` (index columns only), outer `TRIM`, `DISTINCT`, `ORDER BY` on a few hundred rows; plus the index migration | `08c1e2e2`, `677e6d1b` |

### Index migrations (released separately)

| Migration | Table | Rows / size | Online | Expected build time |
|---|---|---|---|---|
| `database/migrations/later/2026_12_15_380000_add_host_scope_page_name_index_to_ads_manager_reports.php` (`ads_report_host_page_idx (host_scope, page_name)`) | `ads_manager_reports` | about 1.27M rows, 792 MB data, 513 MB index | `CREATE INDEX … ALGORITHM=INPLACE LOCK=NONE`; fails instead of locking; waits at most 5 s for the metadata lock; skipped when present | estimate about 1 minute (one read of about 800 MB, then a sort of 1.27M short keys). Not measured |

It is in `later/`, so a plain `migrate` does not run it. **It is released and verified before the code** (runbook under
"Merge danger"). The code does not work well without it: the new page list reads `host_scope, page_name`, which no other
index holds, so without this index it reads the table (792 MB) where the old statement read an index. That can be
slower than before, not the same.

### Scan rework (S-380.9): moved to the follow-up spec, not committed

- **Strict, per statement everywhere:** 733 new sites in 522 methods (362 direct table reads, 371 model reads), and 165
  allow keys go stale. The full list is
  `C:\Users\Forbeast\AppData\Local\Temp\claude\2e760ef270dbe960\2fb52c53-4be0-43eb-aa8a-499578a21e95\scratchpad\scan-380-new-sites.txt`.
  It **seeds the follow-up spec**.
- **Option B:** the method-level check of before stays exactly; methods that also call Company without a row scope
  get the statement-level check.
  - With every non-row call as the trigger, it flags 304 new sites in 185 methods (164 table reads, 140 model reads).
    The triggers by method: `current` 98, `single` 46, `ofPage` 22, `as` 21, `host` 13, `cacheSuffix` 13,
    `allPages` 13, …
  - With only `host()` / `current()` / `CompanySetting::` / `CompanyConfig::` as triggers, it flags 209 sites in 114
    methods.
  - Both are over 30, so nothing was allow-listed and the rework is not committed.
  - Lists: `scan-380-optionB-sites.txt` and `scan-380-optionB-host-current-sites.txt`, same folder.
  - Patch: `scan-380-optionB.patch`. It keeps the method check byte for byte, adds the statement check, the
    Catalog-built table list and the model list.
  - The strict scan's patch, `scan-380-wip.patch`, is in the same folder. Both patches and all three lists are kept there
    for the follow-up spec.
- The 165 stale keys were not dropped: option B keeps the old method-level check, under which they are not stale.
- Every fix above is caught by the option-B scan before its fix. In the strict list: `JntRemittanceController::index@from_jnts`,
  `ItemController::index@ads_manager_reports`, `LikhaOrderImportController::view@LikhaOrder`, `ItemTypeMappingController::inline@macro_output`,
  `JntSupplyController::index@ads_manager_reports`, the `JntOrderUiController` methods, and `AnalystRts::all@page_settings`.

## EXPLAIN before and after

Production, read-only, run by the reviewer on 2026-12-15 about 02:55 Manila:

| Statement | Before | After |
|---|---|---|
| remittance delivered (signingtime) | full scan / half-table scan of 3.6M | `range` on `idx_from_jnts_signing_status`, about 453k rows, Using index |
| … with the host filter | | `range` on `idx_from_jnts_signingtime`, about 382k rows, filtered 9.5% |
| remittance pickups / anomalies (submission_time) | full scan / half-table scan of 3.6M | `range` on `idx_from_jnts_submission_time`, about 437k rows |
| … with the host filter | | `range` on `rts_cover`, about 421k rows |
| hold count, 2026-11-30 to 2026-12-14 | 9.2M examined | `range` on `macro_output_ts_date_index`, about 376k rows, plus `fj` `ref` on waybill (rows 1) |
| `page_settings` analyst `rts_pct:` | `type=index` on PRIMARY, 720,178 rows | `range` on `provider_key_active`, about 15,060 rows (filesort) |
| `DISTINCT page_name WHERE host_scope='incepxion'` | full index scan of 1.27M | Incepxion, after the index (built in 17 s, live): both statements below "Using index for group-by", 0.003 s |

`ts_date` against the parsed `TIMESTAMP` (the reviewer, production, read-only):
- Over the last 400k ids (280,398 rows): 0 NULL, 0 different from `DATE(STR_TO_DATE(TIMESTAMP))`.
- Over all of `macro_output` (about 3.3M rows, ids up to 1,001,326,319): 0 rows where `ts_date` differs from the parsed
  `TIMESTAMP`.
- `ts_date` NULL with a non-empty `TIMESTAMP`: 37 rows, all text no format reads (`"2026-08- 10"` ×36, and one
  sentence). `STR_TO_DATE` with the page's format gives NULL for them too, so the old filter left them out as the new
  one does: the hold page's result is unchanged. `HoldSpeedTest` seeds one such row (`"2026-08- 10"`, `ts_date` NULL)
  inside the range; it passes on the new code and on the e53f4590 controller (both leave it out).

**To run after the index is built, read-only.** On the Likha server, as below; on a server whose default company is
Incepxion, swap the two names. A server with one company sends no `host_scope` test (the inner query is
`SELECT DISTINCT page_name`, about the cost it had), so these matter where two companies are active.
1. A company that is not the server's default (Incepxion on Likha):
   `EXPLAIN SELECT DISTINCT host_scope, page_name FROM ads_manager_reports WHERE page_name IS NOT NULL AND host_scope = 'incepxion';`
2. The server's default company, the shape `CompanyView::ads` sends for it:
   `EXPLAIN SELECT DISTINCT host_scope, page_name FROM ads_manager_reports WHERE page_name IS NOT NULL AND (host_scope = 'likha' OR host_scope IS NULL);`

Expected: `key = ads_report_host_page_idx`, Extra "Using where; Using index for group-by" (a loose scan: a few hundred
reads, not 1.27M).

If either one shows "Using index" without "for group-by" (a covering scan of the whole slice: for the default company
likely most of the 1.27M rows), these are the changes I'd make, in `CompanyView::adPageNames` only. Their
EXPLAINs can run in the same session:
- **Move `page_name IS NOT NULL` to the outer query** (it runs on the few hundred distinct pairs), so the inner query
  has only the `host_scope` range on the index's first column. A condition on a later key part can turn the loose
  scan off.
  `EXPLAIN SELECT DISTINCT host_scope, page_name FROM ads_manager_reports WHERE (host_scope = 'likha' OR host_scope IS NULL);`
  (and the same with `host_scope = 'incepxion'`).
- **If the `OR … IS NULL` still blocks it, one inner `DISTINCT` per `host_scope` value, joined by `UNION ALL`**: each an
  equality on the first key part. The outer query already does `TRIM`, `DISTINCT` and `ORDER BY`.
  `EXPLAIN SELECT DISTINCT host_scope, page_name FROM ads_manager_reports WHERE host_scope = 'likha' UNION ALL SELECT DISTINCT host_scope, page_name FROM ads_manager_reports WHERE host_scope IS NULL;`

Either change keeps the returned list the same (the tests in `AdPageListTest` would show it). I would make it only
after these EXPLAINs, and before the code is released.

For the remittance and hold rows of the table, the test database shows the same in SQLite `EXPLAIN QUERY PLAN`. The remittance and hold tests assert
`SEARCH … USING INDEX` for every statement, and fail on the old SQL with `SCAN`.

## `/jnt/item-types/grouped`: the unmapped list (A7)

`ItemTypeMappingController::unmapped()` reads every `macro_output` row, before and after this branch (no date range).
Before, only the `item_type_mappings` subquery was scoped, so a company saw the other company's item names. The first fix
scoped every row with `OrderPages::scope` (one or two primary-key probes on `macro_output_pages` per order); production
showed it 2.8x slower, so the built form now scopes only the unmapped orders (below).

Exact SQL, MySQL quoting, as the Incepxion company (dumped from the query builder with two companies; the page keys are
the test's, so paste the company's own keys: they don't change the plan):

Old (`e53f4590`):
```sql
EXPLAIN SELECT DISTINCT `mo`.`ITEM_NAME` FROM `macro_output` AS `mo`
WHERE `mo`.`ITEM_NAME` IS NOT NULL AND `mo`.`ITEM_NAME` != ''
  AND NOT EXISTS (SELECT 1 FROM `item_type_mappings` AS `itm`
                  WHERE `itm`.`host_scope` = 'incepxion' AND `itm`.`item_name` = `mo`.`ITEM_NAME`)
ORDER BY `mo`.`ITEM_NAME`;
```

New, first form (replaced, timed below):
```sql
EXPLAIN SELECT DISTINCT `mo`.`ITEM_NAME` FROM `macro_output` AS `mo`
WHERE (EXISTS (SELECT 1 FROM `macro_output_pages` AS `mop`
               WHERE `mop`.`macro_output_id` = `mo`.`id` AND `mop`.`host_scope` = 'incepxion')
       OR (NOT EXISTS (SELECT 1 FROM `macro_output_pages` AS `mop` WHERE `mop`.`macro_output_id` = `mo`.`id`)
           AND LOWER(TRIM(COALESCE(mo.PAGE,''))) IN ('_all@incepxion', 'shop i', 'shop i2')))
  AND `mo`.`ITEM_NAME` IS NOT NULL AND `mo`.`ITEM_NAME` != ''
  AND NOT EXISTS (SELECT 1 FROM `item_type_mappings` AS `itm`
                  WHERE `itm`.`host_scope` = 'incepxion' AND `itm`.`item_name` = `mo`.`ITEM_NAME`)
ORDER BY `mo`.`ITEM_NAME`;
```

For the default company the `mop` test is `(mop.host_scope = 'likha' OR mop.host_scope IS NULL)`, the `itm` test is
`(itm.host_scope = 'likha' OR itm.host_scope IS NULL)`, and the page test is `Company::scope`'s default form (`NOT IN`
the other company's keys, or `IN (own keys, '')` when unowned pages are hidden).

Expected: old `mo` `ALL` (about 3.1M rows) plus an `itm` lookup on `item_type_mappings_item_company_unique`; new the same,
plus two `DEPENDENT SUBQUERY` lines on `mop` `eq_ref PRIMARY`. To measure the added cost within the 15 s cap, run each
as `EXPLAIN ANALYZE SELECT /*+ MAX_EXECUTION_TIME(15000) */ …` with `AND mo.id > <MAX(id) - 400000>` added.

**Production timing of the form above** (the reviewer; slice `mo.id > 2046000 AND mo.id <= 2446051`, Incepxion server,
the default company's forms, two runs each): old 20 rows in 0.25 s, new 20 rows in 0.68–0.71 s, the same rows. About
2.8× slower (about 2 s to 6 s on the whole table), so it does not ship.

**Second form (`4108bc96`), timed by the reviewer** (400k-id slices, two runs each):

| Company | Old | `4108bc96` | Inner rows |
|---|---|---|---|
| Incepxion (default; ids 2046000–2446051) | 0.25 s | 0.26 s | 243 |
| Likha (ids 1000926319–1001326319) | 0.37–0.44 s | 1.75–1.81 s | 280,363 |

It scoped only the unmapped orders, which is cheap where the company has mappings. Likha has 0 item type mappings
(as on its old server), so for a Likha viewer nearly every order of the table, Incepxion's too, is "unmapped", and the
per-order `macro_output_pages` subqueries ran on about all of it.

**Third form (`17123211`), timed by the reviewer:** `OrderPages::scopeParts()`, the scope as a `UNION` of a join on
`macro_output_pages` and an anti-join. Incepxion 0.25 s old to 0.88 s, Likha 0.37 s to 1.28–1.30 s: about 3.5x both.
Any per-order lookup costs more than the whole old statement.

**Built: one pass with no per-order lookup, the company decided per page.**
`OrderPages::distinctValues($query, $valueColumn, $pageColumn)`:
1. `$query GROUP BY page, value`: the old scan, filters and mapping check, with no `macro_output_pages` read. The result
   is pages × values, small.
2. Each page's company in PHP, `OrderPages::clearOwner()`: a page with a company row (`Company::tagOf`) that is not an
   order channel of any active company (`OrderChannels`), not a shared channel (`Company::sharedChannel`) and not a
   name a company move assigned (`CompanyMove\AssignedPages::owner`) belongs to that company. Its values are kept for
   it and dropped for the other.
3. The other pages (no company row, empty, channels, shared or assigned names: where orders can carry rows of either
   company), on those pages only (`PAGE IN (…)`, the `(PAGE, fb_name)` index), through `scopeParts()`.
4. Values distinct and sorted ignoring case and trailing spaces, as MySQL's `DISTINCT` / `ORDER BY` do with the
   case-insensitive collation.

**Timed by the reviewer on production (`bb631bb6`, the same slices), accepted:**

| Company | Step 1, grouped pass | Old | Step 3, pages step 2 can't decide | Total vs old |
|---|---|---|---|---|
| Incepxion | 0.26 s (20 pairs) | 0.25 s | 83 pages, 1,680 orders in the slice: 0.05 s warm, 0.39 s cold; `EXPLAIN` uses `macro_output_page_fb_name_idx` (range, about 16.7k rows) | about 1.2x warm |
| Likha | 0.42–0.43 s (650 pairs) | 0.37 s | 1 page (the empty one), 2 orders | about 1.16x |

**Known difference to the exact scope:** an order whose `macro_output_pages` row names a company other than its page's
company row, on a page step 2 calls clear, counts for the page's company. Rows are written with the company of the
order's page id (`OrderPages::record()`), so on a page with a company row they usually agree. The exceptions are
channels, shared names and assigned (pinned) names, which step 3 reads exactly. Two cases remain:
- a page whose company row changed after its orders were saved;
- the skeptic review's wider case: an order with no page id gets `Company::current()` in `record()`, so an order on a
  page tagged for one company, saved by a user of the other, has the saver's row but counts for the tagged company.

Both are accepted: on these lists (unmapped item names and pages, and their badges) a page name goes to its tagged
owner.

**Digit-only page names** (skeptic review): the pages step 3 reads were PHP array keys, so a name like `123` became an
integer and was bound as a number in `PAGE IN (…)`. MySQL then compares PAGE as a number: no `(PAGE, fb_name)` index,
the whole table on each cache miss (production has one such name in Likha's recent orders). They are bound as strings
now; `ItemTypeListsTest::test_S_380_8_a_digit_only_page_name_is_bound_as_a_string` failed before (the binding was
`123`, an integer).

One company: the old statements, uncached. The tests in `ItemTypeListsTest` cover the same lists with orders on a
channel name with rows of each company, a name of no company with and without a row, and an empty page, and they pass
on the exact scope (`17123211`) as on this one. The shape test (one grouped pass with no `macro_output_pages`, then
`PAGE IN (?)` for the channel page only) fails on `17123211`.

**Cache, unchanged from `17123211`:** with more than one company the list is kept per company for 10 minutes
(`item_types:unmapped` plus `Company::cacheSuffix()`), and `aliasesChanged()` clears the writer's key. Every create,
update and delete in `ItemTypeMappingController` calls it. Mapping rows written by a company move (`CompanyMove`) are
not cleared; they show within 10 minutes.

**Nav badges** (`NavBadgeService`): `unmappedItems()` and `unmappedPagesForSender()` ran the per-order scope over the
whole table, live since 368b/368h, cached 60 s. With more than one company they now use `distinctValues()`. They are
kept per company for 10 minutes in their own keys (`nav_badges:unmapped_items`, `nav_badges:unmapped_sender_pages`, plus
the suffix); the other badges keep their 60 s. `NavBadgeService::forgetMappings()` clears the company's two counts and
its badge counts. It is called on every item type write (`aliasesChanged()`) and every sender mapping write
(`PageSenderMappingController` save and delete, `PageItemSenderMappingController` save and delete). One company: the old
statements, uncached. `NavBadgeSpeedTest`:
- the counts for each company (passes before and after);
- the grouped pass with no `macro_output_pages`, which fails before;
- the 10 minutes, past the other badges' minute;
- an item type write and each of the 4 sender writes clearing the writer's counts only. These fail before, and fail
  again with the clearing lines removed.

`unmappedPagesForJntAccount()` (the J&T account badge) had the same per-order shape and takes the same fix: its own
10-minute key (`nav_badges:unmapped_jnt_pages`), cleared by `forgetMappings()` from `JntAccountController::saveMapping`
(map and unmap; deleting an account keeps its mapping rows, `nullOnDelete`, so the count does not change).
`NavBadgeSpeedTest` covers its counts, the 10 minutes and both writes; red before, and the write tests red with the
clearing line removed.

**SQL that was timed** (Incepxion server, your slices; the id bound goes in every statement). Each load is step 1 plus, when
step 2 finds pages it can't decide, step 3 on those pages.

Step 1, the list, default company (Incepxion, ids 2046000–2446051):
```sql
SELECT `mo`.`PAGE`, `mo`.`ITEM_NAME` FROM `macro_output` AS `mo`
WHERE `mo`.`ITEM_NAME` IS NOT NULL AND `mo`.`ITEM_NAME` != ''
  AND NOT EXISTS (SELECT 1 FROM `item_type_mappings` AS `itm`
                  WHERE (`itm`.`host_scope` = 'incepxion' OR `itm`.`host_scope` IS NULL) AND `itm`.`item_name` = `mo`.`ITEM_NAME`)
  AND `mo`.`id` > 2046000 AND `mo`.`id` <= 2446051
GROUP BY `mo`.`PAGE`, `mo`.`ITEM_NAME`;
```
Step 1, the list, Likha (ids 1000926319–1001326319): the same with `` `itm`.`host_scope` = 'likha' `` (no `OR … IS NULL`)
and that id range.

The pages step 2 can't decide, and their orders, on a slice (approximately as `clearOwner()`: no active company row, or
a channel prefix; add the names in `database/company_move/pages.php` if it lists any; the prefixes are each active
company's `company.<slug>.orders.channel_prefixes` in `app_settings`, `4ro,tele,tcp,rid` by the seed):
```sql
SELECT `mo`.`PAGE`, COUNT(*) AS orders FROM `macro_output` AS `mo`
WHERE `mo`.`id` > 2046000 AND `mo`.`id` <= 2446051
  AND `mo`.`ITEM_NAME` IS NOT NULL AND `mo`.`ITEM_NAME` != ''
  AND (LOWER(TRIM(COALESCE(`mo`.`PAGE`, ''))) NOT IN (SELECT LOWER(TRIM(`ps`.`page_name`)) FROM `page_settings` AS `ps`
                                                     WHERE `ps`.`provider` = 'site' AND `ps`.`key` = 'company' AND `ps`.`active` = 1)
       OR LOWER(TRIM(`mo`.`PAGE`)) REGEXP '^(4ro|tele|tcp|rid)( |$)')
GROUP BY `mo`.`PAGE` ORDER BY orders DESC;
```

Step 3, on those pages (Incepxion; for Likha: `'likha'` without `OR … IS NULL` in both `itm` and `mop`, and Likha's
page keys with `'_all@likha'` and no `''`):
```sql
(SELECT `mo`.`ITEM_NAME` FROM `macro_output` AS `mo`
   INNER JOIN `macro_output_pages` AS `mop` ON `mop`.`macro_output_id` = `mo`.`id`
 WHERE `mo`.`ITEM_NAME` IS NOT NULL AND `mo`.`ITEM_NAME` != ''
   AND NOT EXISTS (SELECT 1 FROM `item_type_mappings` AS `itm`
                   WHERE (`itm`.`host_scope` = 'incepxion' OR `itm`.`host_scope` IS NULL) AND `itm`.`item_name` = `mo`.`ITEM_NAME`)
   AND `mo`.`PAGE` IN (/* the pages above */)
   AND (`mop`.`host_scope` = 'incepxion' OR `mop`.`host_scope` IS NULL)
   AND `mo`.`id` > 2046000 AND `mo`.`id` <= 2446051)
UNION
(SELECT `mo`.`ITEM_NAME` FROM `macro_output` AS `mo`
 WHERE `mo`.`ITEM_NAME` IS NOT NULL AND `mo`.`ITEM_NAME` != ''
   AND NOT EXISTS (SELECT 1 FROM `item_type_mappings` AS `itm`
                   WHERE (`itm`.`host_scope` = 'incepxion' OR `itm`.`host_scope` IS NULL) AND `itm`.`item_name` = `mo`.`ITEM_NAME`)
   AND `mo`.`PAGE` IN (/* the pages above */)
   AND NOT EXISTS (SELECT 1 FROM `macro_output_pages` AS `mop` WHERE `mop`.`macro_output_id` = `mo`.`id`)
   AND LOWER(TRIM(COALESCE(mo.PAGE,''))) IN ('_all', /* Incepxion's page keys */ '')
   AND `mo`.`id` > 2046000 AND `mo`.`id` <= 2446051);
```
An empty or NULL page among them goes in as `` OR `mo`.`PAGE` IS NULL OR `mo`.`PAGE` = '' `` beside the `IN`.

The nav badges, step 1 (the same shape on `macro_output` without an alias). Items:
```sql
SELECT `macro_output`.`PAGE`, `macro_output`.`ITEM_NAME` FROM `macro_output`
WHERE `ITEM_NAME` IS NOT NULL AND `ITEM_NAME` != ''
  AND NOT EXISTS (SELECT 1 FROM `item_type_mappings`
                  WHERE (`item_type_mappings`.`host_scope` = 'incepxion' OR `item_type_mappings`.`host_scope` IS NULL)
                    AND `item_type_mappings`.`item_name` = `macro_output`.`ITEM_NAME`)
  AND `macro_output`.`id` > 2046000 AND `macro_output`.`id` <= 2446051
GROUP BY `macro_output`.`PAGE`, `macro_output`.`ITEM_NAME`;
```
Sender pages:
```sql
SELECT `macro_output`.`PAGE` FROM `macro_output`
WHERE `PAGE` IS NOT NULL AND `PAGE` != ''
  AND NOT EXISTS (SELECT 1 FROM `page_sender_mappings`
                  WHERE `page_sender_mappings`.`PAGE` = `macro_output`.`PAGE`
                    AND (`page_sender_mappings`.`host_scope` = 'incepxion' OR `page_sender_mappings`.`host_scope` IS NULL))
  AND `macro_output`.`id` > 2046000 AND `macro_output`.`id` <= 2446051
GROUP BY `macro_output`.`PAGE`;
```
For Likha, `= 'likha'` without `OR … IS NULL`. Their step 3 is the step 3 above with `macro_output` for `mo`, and for
the sender count `PAGE` in place of `ITEM_NAME` and the `page_sender_mappings` test in place of the `itm` one. The live
statements these replace are `OrderPages::scope()` over the whole table (the `OR` of per-order subqueries), so the
before for them is the 2.8–4.5x shape, not the old 0.25 s.

The route test now calls `/jnt/item-types/grouped`, `/jnt/hold/download`, `/jnt/hold/export` and the batch `POST
/jnt/orders/batch` (a page with a J&T account, Queue and Http faked; it must answer "Batch created."). `grouped()`
gets a SQLite `GROUP_CONCAT(item_name, ' | ')` branch so the page renders in the tests; MySQL's SQL is unchanged. Each
GET page is also checked for the other company's item and buyer names: with the old `unmapped()` body (unscoped
`macro_output`) the predicate check stays green, because `itm.host_scope` is in the statement text, but the names check
fails on `likha /jnt/item-types/grouped`.

## Collation check (`LOWER(status)`)

`from_jnts.status` is `varchar(255) utf8mb4_unicode_ci` (case-insensitive), so `LOWER()` was dropped. PostgreSQL keeps `ILIKE`.

## Tests

| Case | Test | Red line before the fix |
|---|---|---|
| S-380.1 | `RemittanceCompanyTest::test_S_380_1_…` | likha totals `[2, 350.0, 3, 112.0, 1]` instead of `[1, 100.0, 1, 36.0, 0]` |
| S-380.2 | `RemittanceCompanyTest::test_S_380_2_…` | green before and after (e53f4590's numbers: 2 delivered, COD 1,200, 3 pickups, SF 109, remittance 1,064.12) |
| S-380.3 | `RemittanceCompanyTest::test_S_380_3_…` | `420.0` instead of `170.0` |
| S-380.4 | `RemittanceCompanyTest::test_S_380_4_…` | green before and after (the same rows as `DATE()`) |
| S-380.5 | `AdPageListTest::test_S_380_5_…` (A4) | likha list `Shop B, Shop I, Shop I2, Shop L` |
| | `LikhaOrdersListTest` (A6) | `Buyer L, Buyer I, Buyer I2` |
| | `ItemTypeListsTest` (A7, 2 tests) | `Soap I, Soap I2, Soap L` for likha, on both screens |
| | `SupplyAdSpendTest` (A2) | the ad spend statement has no `host_scope` |
| | `OrderChannelGateTest` (A3, 2 tests) | gate `[2, 1, false]` instead of `[1, 0, true]` |
| S-380.6 | `RemittanceCompanyTest::test_S_380_6_…` | `SCAN from_jnts \| USE TEMP B-TREE FOR GROUP BY` |
| S-380.7 | `HoldSpeedTest` (2 tests) | numbers (with an unparseable `TIMESTAMP` row): green before and after; plan: `SCAN mo \| SEARCH fj …` |
| S-380.8 | `AnalystRtsCompanyTest` (3), `AdPageListTest::test_S_380_8_…`, `AdsPageIndexMigrationTest` (2) | likha keys `shop s, shop i`; daily est `50` instead of `12.5`; the active read has no key prefix; the page list SQL had no inner `DISTINCT host_scope, page_name` |
| S-380.9 | moved to the follow-up spec (Story changes) | |
| S-380.10 | `TwoCompanyRoutesTest` | on the e53f4590 app code, 18 statements without a company predicate: remittance ×3 per company, `/item`, `/likha_order/view` ×3, the item-type inline list, `/jnt/supply`. Since the review it also calls grouped, the hold download and export and the batch POST, and checks each page for the other company's names: red on the old `unmapped()` body |

The one-company SQL fixtures of 368i and 368m were re-recorded (`3b2de5ab`). The diff is only the 380 statements (the
analyst key prefixes and the ad page list); every other recorded statement and cache key is unchanged.

## Head and tests

| Run | Tests | Assertions | Failing | Skipped |
|---|---|---|---|---|
| Full suite on `0751d5aa` (`likha-prun.sh`, 396 units, 12 at a time) | 10,344 | 270,294 | 16 tests in 8 units | 28 |
| Full suite on `e964d5f1` (the final code; `likha-prun.sh`, 396 units, 12 at a time) | 10,363 | 270,600 | 12 tests in 10 units | 28 |
| After the skeptic review fix (`6ce25409`): `tests/Feature/Company/380`, then the ItemType, Badge, Sender, JntAccount, OrderPages and Channel tests by filter | 41 + 93 | 252 + 782 | 0 | 0 + 1 |

**Final run, on `e964d5f1`** (the head adds only this file): no new failure. Each failing test, rerun:
- **The 3 known ones:** `ExampleTest`, `ItemTableFitScriptTest`, `SharedPagesBasePinTest` `/owner/private`.
- **Timing under load (known):** Chatblast `BigBroadcastTest` S_167_1, `SequencePoolThroughputTest` BP_2_H, and
  NightRun `AstraAddressRulesTest` S_26_18.
- **Parallel collisions, all pass alone:**
  - `AdPagesUploadTest` ×2 and MetaAds `AdsManagerUploadCharacterizationTest` / `AdsReportPageVideoColumnsTest` (the
    shared upload file); rerun: `tests/Feature/Company/368c` OK (121), both MetaAds files OK (1, 4);
  - `Slice368dC\OneCompanySqlTest` C3 (a 404 on a faked-storage download; rerun: `tests/Feature/Company/368d` OK,
    118 tests);
  - Chatblast `ChatbotTestTabTest` S_091_1 (rerun: OK, 6 tests).

The 380 folder: OK (40 tests, 249 assertions).

**Earlier run, on `0751d5aa`:** no new failure. Each failing test, rerun:
- **The 3 known ones** (372 result): `ExampleTest`, `ItemTableFitScriptTest`, `SharedPagesBasePinTest` `/owner/private`.
- **Chatblast speed (2):** `BigBroadcastTest` S_167_1 and `SequencePoolThroughputTest` BP_2_H, timing under load.
  `BigBroadcastTest` fails alone too, and the same way with the e53f4590 app code checked out (3,720 of 5,000). No
  Chatblast file is changed by this branch.
- **Parallel collisions (11), all pass when rerun:**
  - `AdPagesUploadTest` ×4 and the MetaAds upload tests ×3 hit "Permission denied" on the shared test-disk file
    `uploads/ads_manager_reports/t.xlsx`, which two units wrote at once. Rerun: `tests/Feature/Company/368c` OK (121
    tests), `tests/Feature/MetaAds` OK (372 tests).
  - `AstraAddressRulesTest` S_26_18 is a timing bound (30.6 s against 25 s); `AstraReplayCommandTest` S_31_3 also
    failed in the parallel run. Both files pass alone (100 and 19 tests).

After the review items (`b37bea95` … `7f2ced52`): `tests/Feature/Company/380` OK (22 tests, 181 assertions); 368i OK
(14), 368m OK (23), `CompanyScanTest` OK (4); `--filter '/ItemType|Supply|Hold|JntOrder|Batch/'` over `tests/Feature`: 1,002
tests, 6 errors, all `Chatblast\PagesScreenFixesTest` on `tempnam()`: Herd's temp folder holds 65,553 `scr*` files that
test leaves behind, past Windows' 65,535 names per prefix. With `-d sys_temp_dir=<an empty folder>` the file passes
(28 tests). Not this branch (it changes no Chatblast file); the folder needs clearing on this machine. After the folder
was cleared and the unmapped rework: `tests/Feature/Company/380` OK (23 tests, 185 assertions), 368i, 368m and
`CompanyScanTest` OK, `Chatblast\PagesScreenFixesTest` OK (28 tests).

Every PHP file the branch changes passes `php -l`. The new tests (`tests/Feature/Company/380/`, 21 tests) pass, and so do
`CompanyScanTest` and the re-recorded one-company SQL fixtures.

## Accepted findings

- **Known scan gap:** a row scope on one table of a statement covers the other tables of the same statement (a join, a
  `whereExists` subquery). For example, `ItemTypeMappingController::grouped` read `macro_output` beside a scoped
  `item_type_mappings` subquery (fixed here anyway), and the hold page's `from_jnts` join rides on the orders' scope.
- **S-380.10 can't see A3:** `where PAGE = ?` counts as a page predicate, so the shared-channel case is tested in
  `OrderChannelGateTest`.
- **`rts:daily-estimate` runs once, as the server's default company.** It is not in the per-company schedule loop, and its
  projection rows are the current company's, so the second company gets no daily Mira RTS estimate. This was already
  so before this branch; with this branch, its reads of the analyst rows are that same company's, consistent with its
  projection. The follow-up spec covers it.
- **`/jnt/item-types/grouped` reads all of `macro_output`** for distinct item names (no date range). Slow but not in this
  spec. Follow-up; the list is now one grouped pass decided per page, cached per company for 10
  minutes (see "`/jnt/item-types/grouped`").
- **The item-summary `macro_output` aggregate** (5.6–7.8 s) goes to the follow-up (reviewer's answer 5).

## Follow-up notes (from the review)

For the follow-up spec; nothing here changes this branch.

- **Minors from the skeptic review** (release accepted with them):
  - a page settings change (a page's company row, an order channel list) does not clear the 10-minute caches of the
    item-type list and the three slow badges; they catch up within 10 minutes;
  - `clearOwner()` reads names with `Company::pageKey()` (inner whitespace collapsed), where SQL `TRIM` only trims
    spaces at the ends, so an odd spelling can be decided differently in step 2 than `Company::scope` would;
  - the PHP dedupe ignores case and trailing spaces but not accents, where the `utf8mb4_unicode_ci` `DISTINCT` also
    folds accents; two spellings that differ only by an accent count twice;
  - the cache fill is not locked: two first loads at once both run the read;
  - the new tests' labels `S_380_8_*` sit under S-380.8 (index / page list) though they cover A7 and the badges.
- **The nav badges** `unmappedItems()` and `unmappedPagesForSender()` ran the per-order scope over the whole table
  (live since 368b/368h); fixed in this branch (see "`/jnt/item-types/grouped`"). `unmappedPagesForJntAccount()` too.
- **`Company::scopeHost` and `JntRows::owns` disagree on `''`.** `owns()` trims and lower-cases the stored value and
  gives `''` (and spaces only) to the server's default company. `scopeHost()` compares the column as stored: the
  default company reads `col = co OR col IS NULL`, another company `col = co`, so a row with `host_scope = ''` is no
  company's once two companies are active (with one company there is no clause and it shows). The SQL side already
  ignores case and trailing spaces (`utf8mb4_unicode_ci`, PAD SPACE); `''` is the real gap. A follow-up would count
  `''` rows per company table (id-bounded) and then either make writes store NULL or add `OR col = ''` to the default
  company's branch, keeping `scopeHost` and `owns` the same rule.
- **Orders with no `macro_output_pages` row use the old page-name rule.** `OrderPages::scope` gives an order with a row
  to its row's company and an order with no row to `Company::scope` on its `PAGE`. So an order made before 368c-5 on a
  page name that later passed to the other company, without a move, would follow the page's current owner. Low risk:
  - every order saved since 368c-5 gets its row in the same transaction (`OrderPages::record()`);
  - every order a company move copies gets its row with the moved company (`CompanyMove\Copier::orderRows`,
    `OrderRows`), and before a page name changes hands the target's own orders under it are pinned with a row naming
    the target's company (`AssignedPages::pin`); `company:tag-own` writes rows for a server's own orders;
  - the orders older than 368c-5 were all made while each server had one company, so the page-name rule and the
    server's company agree for them unless a page name was reassigned by hand since.

  A follow-up could backfill rows (NULL = the server's company) for the old orders on the page names both companies
  keep, so no read depends on the page-name fallback.
- **The route test's predicate check reads the SQL text only.** It passes a statement when `host_scope`, a
  `macro_output_pages` subquery or a page predicate appears anywhere in it; it does not check that the predicate
  applies to the company table read, nor its bindings. A3 is the example: `where PAGE = ?` counts as a page predicate,
  so the shared order channel is tested in `OrderChannelGateTest`; and the old `unmapped()` passed because
  `itm.host_scope` is in its text. Since the review the route test also checks each GET page for the other company's
  names, which catches the second case. A statement-level check (which table each predicate is on, as the scan rework
  designed) belongs to the follow-up with S-380.9.

## Merge danger

**Release order: the index first, then the code.** Without the index the new page list statement reads the table
(see "Index migrations"), so the code waits until `SHOW INDEX` shows the index on both sites.

**How it ships: the branch as is, not squashed.** The index sits alone in `677e6d1b` (the migration under `later/` and
its test, nothing else; no later commit touches either file), so it can go to `main` first without any app code. The
branch is based on `e53f4590`.

Runbook (each step on Likha, then the same on Incepxion):
1. **Index file onto `main` alone.** Cherry-pick `677e6d1b` onto `main` and deploy as usual. Nothing runs by itself:
   the file is under `later/`, which a plain `migrate` does not read.
2. **Off-peak, check nothing long holds the table:**
   `SELECT id, time, state, LEFT(info, 120) FROM information_schema.processlist WHERE info LIKE '%ads_manager_reports%' AND time > 5;`
   (expect no rows), and `SHOW INDEX FROM ads_manager_reports WHERE Key_name = 'ads_report_host_page_idx';` (expect none).
3. **Build:**
   `php artisan migrate --path=database/migrations/later/2026_12_15_380000_add_host_scope_page_name_index_to_ads_manager_reports.php`
   It waits at most 5 s for the table's metadata lock, at the start and again at the end of the build. If a long query
   or an upload holds the table, it aborts with "Lock wait timeout exceeded" and changes nothing: wait for that query
   to finish (step 2) and run the same command again. It is skipped when the index already exists, so a rerun is safe.
   Estimate about 1 minute (not measured).
4. **Verify:** `SHOW INDEX FROM ads_manager_reports WHERE Key_name = 'ads_report_host_page_idx';` shows two rows
   (`host_scope` seq 1, `page_name` seq 2). Then the two EXPLAINs under "EXPLAIN before and after". If the default
   company's does not use the loose scan, the `adPageNames` change named there comes before step 5.
5. **Only then the code:** merge the branch into `main` (the cherry-picked index commit has the same content, so the
   merge is clean) and deploy.
6. **After the deploy:** the item-type screen and the three slow nav badges fill their 10-minute caches on first use
   per company; nothing to warm.

- **Index migration** (`677e6d1b`):
  - Door type: two-way.
  - Blast radius: `ads_manager_reports` writes during the build (online, `LOCK=NONE`); more disk for one secondary index
    of two columns over 1.27M rows (not measured; `SHOW TABLE STATUS LIKE 'ads_manager_reports'` gives `Index_length`
    before and after).
  - Revert: `migrate:rollback --path=…` (drops the index online), or leave it; an unused index is harmless.
- **Code** (`fedb7a5a` … the head, everything but `677e6d1b`):
  - Door type: two-way.
  - Blast radius: what the remittance, hold, owner private, item, Likha order, item-type, supply and J&T order pages
    show, and the nav badges on every page (unmapped items, sender pages, J&T account pages). With one company on the
    server every changed statement returns the same rows and nothing new is cached (S-380.2, S-380.4, S-380.7, the
    one-company fixtures). With two companies each page shows only the viewer's company, as intended. The item-type
    unmapped list and those three badges are up to 10 minutes late for new orders. Mapping writes (item types, sender
    names, J&T page mappings) clear them for the writer's company.
  - Revert: `git revert` the commits; no data is written differently (cache keys only). The index can stay.
