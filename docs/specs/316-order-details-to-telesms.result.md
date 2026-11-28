# Result: spec 316 Send the order's place and details to TeleSMS; fix the page switch that does not read back

**Status:** in progress (nothing deployed)
**Date:** 2026-11-28
**Branch / PR:** `feat/316-order-details-to-telesms` (cut from origin/main 2ed68f27) / PR: not yet
**Preview or run link:** none (nothing is deployed in this job; TeleSMS is faked in every test)

## Summary

To be filled in.

## Progress

- Stage 0 (spec and result committed): done, e8954af3.
- Stage 0b (plan): done, 7503683e. The reviewer answered "go" with the five rulings below (the message to the reviewer was held; the reviewer read the plan from git).
- Part B Phase 1 (Supply Corner, investigate): done, 17360761, cause below. result updated: Supply Corner cause. Waiting for the OK before any fix. (The message to the reviewer was held and expired; the cause is in git.)
- Part A (body): done, 4da049a2 and 8e3724a0. Red, watched before the code: `TelesmsDetailsTest` on 2ed68f27 code — 12 tests, 1 error (`Call to undefined method App\Services\OrderEncode\TelesmsOrders::details()`), 9 failures, each "Failed asserting that two arrays are identical" with the missing `province` / `city` / `barangay` / `address` / `details` lines in the diff. Two tests were green before the code, as expected: `test_s_316_2_3_no_details_key_when_there_is_no_whitelisted_line` (the 314 body is unchanged when there is nothing to add) and `test_s_316_3_2_...` (314's `fields()` already keeps `details.quantity` and `province`). The four path tests (S-316.3.3) were watched red with `TelesmsOrders.php` set back to 2ed68f27: 4 failures, the place and `details` keys missing; then green. Green: `TelesmsDetailsTest` 12 passed (206 assertions); every TeleSMS test (`--filter Telesms`) 62 passed (577 assertions).
- result updated: Part A body.

## Supply Corner: the cause (Phase 1)

**Cause, from the code:** `PageSettings` finds a page's rows in SQL but caches them under a PHP key, and the two compare names differently. When the page's first recorded `page_name` is spelled differently from the name passed to `get()` in a way SQL ignores but the PHP key keeps, a write clears the cache under the wrong key. The reader then gets the old cached map without `telesms.order_calls` for up to 10 minutes (`CACHE_TTL` 600 s) after each write.

- `pageQuery($page)` (`app/Services/PageSettings.php:93`) matches `LOWER(TRIM(page_name)) = pageKey($page)`. On MySQL this runs in the column's collation (`utf8mb4_unicode_ci`, `config/database.php:55`): case- and accent-insensitive, trailing spaces ignored (PAD SPACE), NBSP the same as a space, zero-width characters ignored.
- The cache key is `'page-settings:v2:' . sha1(pageKey($page))` (`:274`). `pageKey` is PHP: `trim` first, then every `\s+` (Unicode) to one space, then `mb_strtolower` (`:83-91`). `trim` does not remove an NBSP, so `"Supply Corner\u{00A0}"` becomes `"supply corner "` (with a trailing space), and its key differs from that of `"Supply Corner"`.
- `set()` finds the current rows with `pageQuery` (SQL), so `set('Supply Corner', …)` matches the rows of the other spelling. If the value is the same, it answers `unchanged`. A new row is written under the first recorded spelling (`:181`, `pageQuery(...)->orderBy('id')->value('page_name')`), not the given name.
- The only cache clear is the model's `saved`/`deleted` event, `PageSettings::forget($row->page_name)` (`app/Models/PageSetting.php:41-42`). That clears the recorded spelling's key, never the key `get('Supply Corner')` reads. A busy page has that other key warm, because every bot read fills it.

**Evidence:** `tests/Feature/PageSettings/SupplyCornerReadBackTest.php`, 3 passed (22 assertions):
- `test_S_316_4_1_supply_corner_on_a_fresh_db_reads_back_on_after_set_and_again_after_unchanged`: with one plain spelling, the name itself is not the cause. Warm cache, `set` gives `created` and then `on`; a second `set` gives `unchanged` and then `on`.
- `test_S_316_4_1_no_key_rule_or_page_rule_touches_telesms_order_calls_or_supply_corner`: `isSystemKey`, `isDetailKey` and `keyLike` are false; `validate` passes; `pageKey('Supply Corner')` = `supply corner`. A grep of `app/` finds no rule matching `Supply` or `Corner` in a page name. A grep finds no write to `page_settings` that skips the model (query-builder `update`/`insert`/`delete`), so the "cache never cleared by a bypassing write" hypothesis is out.
- `test_S_316_4_1_repro_a_first_spelling_that_sql_matches_but_the_cache_key_does_not_reads_back_null`: the test seeds an older row with `page_name` `"Supply Corner\u{00A0}"`. SQLite compares bytes, so this test swaps SQLite's `LOWER` for one that treats NBSP and trailing spaces as MySQL's collation does. The page is then read, as a bot would read it. `set('Supply Corner','telesms','order_calls','on', source: 'office')` gives `created` under `"Supply Corner\u{00A0}"`, with two different cache keys. The second `set` gives `unchanged`, and there is one active row. Output:
  ```
  S-316.4.1 repro: get('Supply Corner', telesms, order_calls) right after the set = NULL
  S-316.4.1 repro: the same get() 601 s later = 'on'
  ```
  This is exactly the reported state: `unchanged`, an active row, `get()` null.

**Not proven yet:** that the real incepxion row has such a spelling. The reviewer's read-only `HEX(page_name)` settles it. If `get()` now (more than 10 minutes after the last write) reads `on`, that matches this cause. If it still reads null, the cause is something else, and I go back to Phase 1.

**Other page names that can hit the same rule:** any page whose recorded `page_name` (first row by id) and the spelling the code reads with (Botcake page map, `macro_output.PAGE`, a typed name) differ only by something MySQL's collation ignores but `pageKey` keeps:
- a leading or trailing NBSP or other Unicode space (U+00A0, U+2000–U+200A, U+202F, U+205F, U+3000), which `trim` leaves and the collapse turns into an edge space;
- a zero-width character (U+200B–U+200D, U+2060, U+FEFF);
- an accent or a compatibility form (`é` vs `e`, full-width letters).
Pure-ASCII names cannot hit it: for them `pageKey` and the SQL compare agree. Read-only query to list candidates on each site: `SELECT DISTINCT page_name, HEX(page_name) FROM page_settings WHERE CHAR_LENGTH(page_name) <> LENGTH(page_name)` (any non-ASCII name), and the same on `macro_output.PAGE`.

**Fix options for Phase 2 (after the OK):**
- A, recommended as the smallest: `set()` and `deactivate()` also clear the cache key of the name they were given and of every recorded spelling that `pageQuery` matches, after commit. This is a few lines inside `PageSettings`, and no key changes for any page. It covers the office case (writer and reader use the same name) and readers that use any recorded spelling. A reader with a third, never-recorded spelling is still stale for up to 10 minutes.
- B: `normPage` collapses Unicode whitespace before `trim` and drops zero-width characters, so these spellings share one cache key. It covers the whitespace and zero-width cases fully, but not accents. It changes `pageKey` (197 call sites), though only for names with such characters.

## Case table

| Case | Test | Result |
|---|---|---|

## Story changes

None yet.

## Done-when checklist

- [ ] S-316.1–S-316.4 pass with tests; red lines watched; the Phase 1 cause is reported before the fix.
- [ ] The full suite adds no new failures vs 2ed68f27.
- [ ] Stories slice filled in.
- [ ] Result with the column whitelist and the cause of the "Supply Corner" bug.

## How to run

To be filled in.

## Rulings
(Ruling: <decision> — <why> — <cost if wrong>)

Accepted with the plan:
- Ruling: `details` = the `ITEM`, `PRICE` and `QUANTITY` lines of `SHOP DETAILS` (else `shop_details`), keyed by the line label; `ITEM` is kept — it is the JNT dashboard name and can differ from `ITEM_NAME`, which helps on the TeleSMS orders page — cost: none to the call; one more line on the page.
- Ruling: empty values are left out; `null` is never sent — `null` adds nothing — cost: none.
- Ruling: a non-numeric `COD` stays out of the body, as in 314 — `cod_amount` is the contract field — cost: such orders show no amount.
- Ruling: the "Supply Corner" read-only rows come from the reviewer; the work goes ahead from the code (Part B Phase 1, then Part A), and the cause is reported before any fix — cost: none.
- Ruling: the TeleSMS 077 contract is exactly as the spec states, and 077 answers 422 naming `details` when `details` breaks the rules, so Likha cuts on its side; 077 raises its body limit to 128 KB — cost: none.

## Deferred minors

None yet.

## Merge danger

To be filled in.

## Conflicts with CLAUDE.md

To be checked.

## Tests

To be filled in.

## Open questions

See the plan, `docs/plans/316-order-details-to-telesms.md`.

## Process suggestions

None yet.

## Proposed tasks

None yet.

## Suggested next steps

To be filled in.
