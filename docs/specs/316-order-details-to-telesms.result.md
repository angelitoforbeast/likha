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
- Part B Phase 1 (Supply Corner, investigate): first report 17360761 (a second spelling), ruled out by the reviewer's incepxion data (one spelling, `get()` now `on`). Second report: the read/write race below. result updated: Supply Corner cause (race). Waiting for the OK before any fix.
- Part A (body): done, 4da049a2 and 8e3724a0. Red, watched before the code: `TelesmsDetailsTest` on 2ed68f27 code — 12 tests, 1 error (`Call to undefined method App\Services\OrderEncode\TelesmsOrders::details()`), 9 failures, each "Failed asserting that two arrays are identical" with the missing `province` / `city` / `barangay` / `address` / `details` lines in the diff. Two tests were green before the code, as expected: `test_s_316_2_3_no_details_key_when_there_is_no_whitelisted_line` (the 314 body is unchanged when there is nothing to add) and `test_s_316_3_2_...` (314's `fields()` already keeps `details.quantity` and `province`). The four path tests (S-316.3.3) were watched red with `TelesmsOrders.php` set back to 2ed68f27: 4 failures, the place and `details` keys missing; then green. Green: `TelesmsDetailsTest` 12 passed (206 assertions); every TeleSMS test (`--filter Telesms`) 62 passed (577 assertions).
- result updated: Part A body.

## Supply Corner: the cause (Phase 1)

**Data from incepxion (the reviewer, read-only, well over 10 minutes after the set at 13:26:15 UTC):** there is one spelling only, `Supply Corner` (hex `537570706C7920436F726E6572`). The page's first rows are ids 33130–33149, created 2026-11-10. The telesms row 339773 is active (source office). `get('Supply Corner','telesms','order_calls')` now returns `'on'`. So the first hypothesis below (a second spelling) is **ruled out for this incident**, and the null was a stale cached map that expired on its own within `CACHE_TTL` (600 s).

**Cause, from the code: a read that runs at the same moment as the write caches the old map after the write has cleared it.**
- `map()` (`app/Services/PageSettings.php`, `Cache::remember(cacheKey, 600, query)`) works in three steps: cache miss, then the `page_settings` query, then a cache put.
- `set()` clears the cache only through the model's `saved` event, `PageSettings::forget()`. It runs once inside the transaction and once more in `DB::afterCommit`.
- Suppose another process reads the page (the bot, Upload to macro, any job; Supply Corner is a busy page). Its query runs **before** the set commits, so it sees no `telesms.order_calls`. If its put lands **after** the set's forgets, nothing clears the cache again. The old map is then served for 600 s to every reader on the site, whatever its process.
- A second `set()` with the same value returns `unchanged` and writes nothing (`:172-174`), so there is no `saved` event and no forget. Retrying the set cannot heal it. That is exactly the reported state: `unchanged`, the row active, `get()` null, then `on` after the TTL.
- The window is short (one query plus building the map), so it hits rarely and only on pages being read while they are written. That is why only one of the pages turned on reads back null.
- A reader inside a database transaction (InnoDB REPEATABLE READ) can widen the window: its snapshot can be older than the write's commit while its cache put comes after it.

**Evidence:** `tests/Feature/PageSettings/SupplyCornerReadBackTest.php`, 5 passed (32 assertions):
- `test_S_316_4_1_repro_a_read_that_queried_before_the_set_committed_caches_the_old_map_after_the_forget`: plain `Supply Corner` on a fresh DB. The test runs the steps in a fixed order in one process: the reader's `SELECT` runs (`DB::listen`, rows already fetched); then the office's `set()` runs and commits; then the reader's put. Output:
  ```
  S-316.4.1 race: the office's set() between the reader's query and its cache put = created
  S-316.4.1 race: get() in the next request, after the unchanged set = NULL
  S-316.4.1 race: the same get() 601 s later = 'on'
  ```
- `test_S_316_4_1_the_same_process_memo_and_the_saved_event_are_not_the_cause` (the reviewer's first two leads):
  - In one process with the memo and the cache warm, `set()` clears the reader's cache key (`saved` fires), and `get()` right after it reads `on`.
  - A grep of `app/` finds no write to `page_settings` that skips the model, so `saved` always fires. The only exception is `BotcakeStressPage`'s delete of a stress page.
- `test_S_316_4_1_supply_corner_on_a_fresh_db_reads_back_on_after_set_and_again_after_unchanged`: without a concurrent reader, the name reads back `on`, including after an `unchanged` set.
- `test_S_316_4_1_no_key_rule_or_page_rule_touches_telesms_order_calls_or_supply_corner`: no system-key, detail-key, key-like or page rule applies. A grep of `app/` finds no rule matching `Supply` or `Corner`.
- `test_S_316_4_1_repro_a_first_spelling_that_sql_matches_but_the_cache_key_does_not_reads_back_null`: the first hypothesis. Not this incident (the data rules it out), but a real, latent rule. The SQL match (MySQL `utf8mb4_unicode_ci`) is looser than the PHP cache key (`pageKey`). A page whose first recorded `page_name` differs only by a trailing NBSP, a zero-width character or an accent is written under that spelling and cleared under its key, never the reader's. Kept as a test and fixed with the same change.

**Other page names that can hit the rule:** the race is not about the name. Any page whose settings are read while they are written can hit it, and busy pages are the most likely. The latent spelling rule can hit only a page whose recorded `page_name` has a non-ASCII space, a zero-width character or an accent. Read-only list: `SELECT DISTINCT page_name, HEX(page_name) FROM page_settings WHERE CHAR_LENGTH(page_name) <> LENGTH(page_name)`.

**Fix options for Phase 2 (after the OK), all inside `PageSettings`:**
- **A, recommended.** It closes the race and the latent rule:
  - A generation number per page, kept in the cache and bumped by every write after it commits (in `forget()`), is part of the cache key.
  - A reader reads the generation before its query and puts its map under that generation. A put from before a write then lands under the old generation, and no reader looks there again.
  - An `unchanged` set also bumps it, so a retry always heals.
  - No cache put from inside an open database transaction (memo only).
  - `set()` also clears the given name's key as well as the recorded spelling's key.
  - Cost: one more cache read on each memo miss (`Cache::many` of the generation and the map), and `preload()` reads the generations too. About 20 lines.
- **B, smaller, not race-free.** An `unchanged` set also clears the cache, so the office's retry would have healed it; and `CACHE_TTL` goes from 600 s to 60 s. This bounds a stale read to 1 minute, but the race stays.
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
