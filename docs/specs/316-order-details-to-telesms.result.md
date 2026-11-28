# Result: spec 316 Send the order's place and details to TeleSMS; fix the page switch that does not read back

**Status:** done (pending the reviewer's check; nothing deployed)
**Date:** 2026-11-28
**Branch / PR:** `feat/316-order-details-to-telesms` (cut from origin/main 2ed68f27, pushed) / PR: not opened (the reviewer asked for none)
**Preview or run link:** none (nothing is deployed in this job; TeleSMS is faked in every test)

## Summary

Each order body that Likha sends to TeleSMS (spec 314) now also carries the place of the order: `province`, `city`, `barangay` (≤ 120) and `address` (≤ 255), from the row's columns, trimmed and scrubbed to UTF-8, with blanks left out. It also carries a `details` object: the `ITEM`, `PRICE` and `QUANTITY` lines of `SHOP DETAILS` (else `shop_details`), keyed by the line label, values ≤ 500, at most 40 entries, keys in the TeleSMS 077 charset. No other column is ever sent (the whitelist is below). A row with nothing new sends exactly the 314 body. TeleSMS before 077 still accepts it, and a 422 naming `details` or a place field is `failed:422:<fields>`, as in 314.

The "Supply Corner" bug was a race, not a name rule. A read of the page that queried `page_settings` before the office's `set()` committed put its old map into the cache after `set()` had cleared it, so `get()` read null for up to 600 s. The `unchanged` retry wrote nothing, so it cleared nothing. Fixed in `PageSettings`: a per-page generation in the cache entry, bumped after every write and on every `set()` (`unchanged` included); a map is accepted only at the current generation; no cache put from inside an open transaction; and the given name's key is cleared too. This also closes a latent spelling rule. A normal read still costs one cache round trip and no DB query between writes.

## Progress

- Stage 0 (spec and result committed): done, e8954af3.
- Stage 0b (plan): done, 7503683e. The reviewer answered "go" with the five rulings below (the message to the reviewer was held; the reviewer read the plan from git).
- Part B Phase 1 (Supply Corner, investigate): first report 17360761 (a second spelling), ruled out by the reviewer's incepxion data (one spelling, `get()` now `on`). Second report 0f9c54c4: the read/write race below. result updated: Supply Corner cause (race). The reviewer accepted it and chose option A.
- Part A (body): done, 4da049a2 and 8e3724a0. Red, watched before the code: `TelesmsDetailsTest` on 2ed68f27 code — 12 tests, 1 error (`Call to undefined method App\Services\OrderEncode\TelesmsOrders::details()`), 9 failures, each "Failed asserting that two arrays are identical" with the missing `province` / `city` / `barangay` / `address` / `details` lines in the diff. Two tests were green before the code, as expected: `test_s_316_2_3_no_details_key_when_there_is_no_whitelisted_line` (the 314 body is unchanged when there is nothing to add) and `test_s_316_3_2_...` (314's `fields()` already keeps `details.quantity` and `province`). The four path tests (S-316.3.3) were watched red with `TelesmsOrders.php` set back to 2ed68f27: 4 failures, the place and `details` keys missing; then green. Green: `TelesmsDetailsTest` 12 passed (206 assertions); every TeleSMS test (`--filter Telesms`) 62 passed (577 assertions).
- result updated: Part A body.
- Part B Phase 2 (fix, after the reviewer's OK on the race cause, option A): done, 6fd1623a. Red, watched with `PageSettings.php` set back to 2ed68f27: `SupplyCornerReadBackTest` 9 tests, 5 failures — the race, the unchanged heal, `preload()` and the spelling case each "Failed asserting that null is identical to 'on'"; the transaction case "Failed asserting that true is false" (the map was cached inside the transaction). The output line on base was `S-316.4.2 race: get() in the next request = NULL`. `…_a_normal_read_stays_cached_between_writes` passed on base too, as expected: it guards the read cost and is not a regression line. Green: 9 passed (53 assertions), with `S-316.4.2 race: get() in the next request = 'on'`; `tests/Feature/PageSettings` 158 passed (1274 assertions).
- Stage final (stories, full suite, result): done. Full suite on base 2ed68f27 and on the branch tip 6fd1623a: the same 3 pre-existing failures on both, no new ones (numbers and names under Tests). result updated: suite.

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

Each test is named after its case. The Result column is from the branch's full suite run (Tests, below).

| Case | Test | Result |
|---|---|---|
| S-316.1.1 | `TelesmsDetailsTest::test_s_316_1_1_the_place_fields_are_sent_trimmed` | pass |
| S-316.1.2 | `TelesmsDetailsTest::test_s_316_1_2_blank_place_values_are_left_out_long_ones_cut_and_invalid_utf8_scrubbed`, `…_multibyte_place_values_are_cut_by_character_and_trimmed_after_the_cut` | pass |
| S-316.1.3 | `TelesmsDetailsTest::test_s_316_1_3_the_job_sends_the_address_that_encode_order_wrote_before_it_ran` | pass |
| S-316.2.1 | `TelesmsDetailsTest::test_s_316_2_1_details_carries_the_item_price_and_quantity_lines_of_shop_details` | pass |
| S-316.2.2 | `TelesmsDetailsTest::test_s_316_2_2_no_internal_ai_diagnostic_chat_or_secret_column_is_ever_sent` | pass |
| S-316.2.3 | `TelesmsDetailsTest::test_s_316_2_3_a_long_value_is_cut_to_500_blank_and_duplicate_lines_and_other_labels_are_left_out`, `…_shop_details_is_read_when_shop_details_column_with_spaces_is_empty`, `…_no_details_key_when_there_is_no_whitelisted_line` | pass |
| S-316.2.4 | `TelesmsDetailsTest::test_s_316_2_4_keys_are_mapped_to_the_allowed_charset_and_cut_to_40_and_at_most_40_entries_are_kept` | pass |
| S-316.3.1 | `TelesmsDetailsTest::test_s_316_3_1_a_telesms_before_077_that_ignores_the_new_fields_still_accepts_and_the_order_is_sent`; every 314 `Telesms*` test unchanged | pass |
| S-316.3.2 | `TelesmsDetailsTest::test_s_316_3_2_a_422_naming_details_or_a_place_field_is_failed_with_the_field_names` | pass |
| S-316.3.3 | `TelesmsOrdersTest::test_s_316_3_3_an_upload_to_macro_row_has_no_place_fields_yet_and_sends_the_shop_details_lines`, `…_an_encode_order_row_sends_all_four_place_fields_and_the_shop_details_lines`; `TelesmsImportsTest::test_s_316_3_3_a_likha_import_row_has_no_place_columns_and_sends_its_shop_details_lines`, `…_a_macro_import_row_sends_all_four_place_fields_and_its_shop_details_lines` | pass |
| S-316.4.1 | `SupplyCornerReadBackTest::test_S_316_4_1_supply_corner_on_a_fresh_db_reads_back_on_after_set_and_again_after_unchanged`, `…_the_same_process_memo_and_the_saved_event_are_not_the_cause`, `…_no_key_rule_or_page_rule_touches_telesms_order_calls_or_supply_corner` | pass |
| S-316.4.2 | `SupplyCornerReadBackTest::test_S_316_4_2_a_read_that_queried_before_the_set_committed_no_longer_caches_the_old_map`, `…_an_unchanged_set_clears_a_stale_cached_map`, `…_a_normal_read_stays_cached_between_writes`, `…_a_read_inside_an_open_transaction_is_not_cached`, `…_preload_takes_only_a_map_of_the_current_generation`, `…_a_first_spelling_that_sql_matches_but_the_cache_key_does_not_reads_back_on` | pass |

## The column whitelist

Every `macro_output` column, and whether it is sent, is in the plan (`docs/plans/316-order-details-to-telesms.md`, "Every `macro_output` column, send or not"), as accepted by the reviewer:
- **Sent as top-level fields:** `PROVINCE` → `province`, `CITY` → `city`, `BARANGAY` → `barangay` (each ≤ 120), `ADDRESS` → `address` (≤ 255). These are new. As in 314, `FULL NAME`/`fb_name`, `PHONE NUMBER`, `ITEM_NAME`, `COD`, `PAGE` and `TIMESTAMP` go out as the existing contract fields.
- **Sent as `details`:** only the `ITEM`, `PRICE` and `QUANTITY` lines of `SHOP DETAILS` (or of `shop_details` when `SHOP DETAILS` is blank). Code: `TelesmsOrders::DETAIL_LINES` and `TelesmsOrders::details()`.
- **Never sent:** `all_user_input`, `CXD`, `extracted_details` (chat text); `AI ANALYZE`, `APP SCRIPT CHECKER` (AI and checker); `STATUS`, `RESERVE COLUMN`, `HISTORICAL LOGS`, `status_logs`, all `edited_*` flags, `item_checker`, `validate_1`, `validate_2` (internal); `botcake_psid`, `botcake_ad_id` (ids); `waybill`; `ts_date`; `id`; `created_at`, `updated_at`; and any `SHOP DETAILS` line other than the three (`PAGE`, hand-typed notes).

## Story changes

`qa/stories.md` has a new slice, `## Slice 316 - Order details to TeleSMS`: S-316.1.1 to S-316.4.2, with the test column and "Last run" filled. No 314 story changed. The 314 body is unchanged for a row with no place values and no whitelisted shop line.

## Done-when checklist

- [x] S-316.1–S-316.4 pass with tests (Case table). Every red line was watched (Progress). The Phase 1 cause was reported twice before the fix: first 17360761, then 0f9c54c4 after the incepxion data. The reviewer accepted it and chose option A before 6fd1623a.
- [x] The full suite adds no new failures vs 2ed68f27 (Tests).
- [x] Stories slice filled in (`qa/stories.md`, slice 316).
- [x] This result has the column whitelist (above) and the cause of the "Supply Corner" bug ("Supply Corner: the cause").

## How to run

Tests: `php artisan config:clear`, then `php -d memory_limit=4G vendor/bin/phpunit` (Herd `php.bat`). For this spec only: `vendor/bin/phpunit tests/Feature/OrderEncode/TelesmsDetailsTest.php tests/Feature/PageSettings/SupplyCornerReadBackTest.php`, plus `--filter Telesms tests/Feature` and `tests/Feature/PageSettings`.

There are no set-up steps: no migration, no env, no config. Once deployed, every order already being sent (314) carries the new fields. Restart the workers as usual at deploy (`queue:restart`, `horizon:terminate`) so no worker keeps the old `PageSettings` (see Merge danger).

## Rulings
(Ruling: <decision> — <why> — <cost if wrong>)

Accepted with the plan:
- Ruling: `details` = the `ITEM`, `PRICE` and `QUANTITY` lines of `SHOP DETAILS` (else `shop_details`), keyed by the line label; `ITEM` is kept — it is the JNT dashboard name and can differ from `ITEM_NAME`, which helps on the TeleSMS orders page — cost: none to the call; one more line on the page.
- Ruling: empty values are left out; `null` is never sent — `null` adds nothing — cost: none.
- Ruling: a non-numeric `COD` stays out of the body, as in 314 — `cod_amount` is the contract field — cost: such orders show no amount.
- Ruling: the "Supply Corner" read-only rows come from the reviewer; the work goes ahead from the code (Part B Phase 1, then Part A), and the cause is reported before any fix — cost: none.
- Ruling: the TeleSMS 077 contract is exactly as the spec states, and 077 answers 422 naming `details` when `details` breaks the rules, so Likha cuts on its side; 077 raises its body limit to 128 KB — cost: none.

Made in the work:
- Ruling: the new body keys sit after `cod_amount` and before `ordered_at` (`province`, `city`, `barangay`, `address`, `details`) — key order does not matter to JSON, and this keeps the 314 head intact — cost: none.
- Ruling: `SHOP DETAILS` labels match case-insensitively (as `Parse::itemPrice` reads them), and the key sent is the whitelist's spelling (`ITEM`, `PRICE`, `QUANTITY`) — sheets write `item:` too — cost: none.

After Phase 1 (the reviewer's OK, option A):
- Ruling: the page-settings cache entry is `{g: generation, m: map}` under `page-settings:v3:<sha1(pageKey)>`. The per-page generation (`page-settings:gen:<sha1>`, 1-day TTL) is bumped by every write (`forget()`: inside the transaction and again after commit) and by every `set()`, `unchanged` included, for the name it was given. A reader reads the map and the generation in one `Cache::many`, accepts the map only when the generations match, and puts a new map under the generation it read before its query. There is no put from inside an open DB transaction (memo only). `preload()` follows the same rule in its single `Cache::many` — this closes the race behind the "Supply Corner" null and the latent spelling rule, with no extra cache round trip on reads — cost: about 12 cache operations per written `set()` instead of 2, and the old `v2` entries are simply never read again (they expire within 10 minutes).

## Deferred minors

None.

## Merge danger

- **Door type:** two-way. No migration, no env, no new route. A revert is a code revert.
- **Blast radius, Part A:** only the body of the 314 TeleSMS send (`TelesmsOrders::payload()` and the columns the job reads). TeleSMS before 077 ignores the new keys (S-316.3.1). A 422 from 077 shows as `failed:422:<fields>` on `/order-encode/telesms`, resendable, as in 314. The body grows by at most 4 place fields plus 3 details of ≤ 500 characters, far below 077's 128 KB.
- **Blast radius, Part B:** `PageSettings` sits on the hot path of every bot reply and every page read. Reads still make one cache round trip (now two keys in one `Cache::many`) and no extra DB query between writes (S-316.4.2 "normal read" test). Reads inside an open transaction are no longer cached; they still use the 2-second memo, and the next read outside a transaction caches as before. A written `set()` now does about 12 cache operations instead of 2: `add`, `increment` and `forget`, inside the transaction and after commit, for the recorded spelling and again for the given name. These happen on writes only, which are rare next to reads.
- **During the deploy:** the cache key moves from `v2` to `v3`. Until every PHP process runs the new code, an old worker's write clears only `v2`, so a new process can serve a `v3` map from before that write for up to 10 minutes. Restart the queue workers and Horizon at deploy, as usual. The first read of each page after the deploy is one query (a cold cache).
- **Both sites:** same code, no per-site step.
- **Revert:** revert 6fd1623a for Part B alone, or 4da049a2 for the body alone; nothing else needs undoing.

## Conflicts with CLAUDE.md

There is no `CLAUDE.md` in the repo root of this worktree.

## Tests

- New: `tests/Feature/OrderEncode/TelesmsDetailsTest.php` (12), `tests/Feature/PageSettings/SupplyCornerReadBackTest.php` (9). Added to: `TelesmsOrdersTest.php` (2), `TelesmsImportsTest.php` (2). No 314 test was changed.
- Spec-scoped runs on the branch: `TelesmsDetailsTest` 12 passed; `tests/Feature/PageSettings` 158 passed (1274 assertions); `--filter Telesms tests/Feature` green.
- Full suite, base vs branch (`php artisan config:clear`, then `php -d memory_limit=4G vendor/bin/phpunit`, 2026-11-28):
  - **Base** origin/main 2ed68f27, in a separate worktree `../likha-wt316-base` with a copied vendor: 6757 tests, 110099 assertions, 0 errors, 3 failures, 15 skipped.
  - **Branch tip** 6fd1623a (the last code commit; the commit after it changes only this result and `qa/stories.md`): 6782 tests (+25, the new ones), 110371 assertions, 0 errors, 3 failures, 15 skipped.
  - **The same 3 tests fail on both, with the same messages.** All are pre-existing and outside this spec:
    - `Tests\Feature\ExampleTest::test_the_application_returns_a_successful_response`: "Expected response status code [200] but received 302."
    - `Tests\Feature\Item\ItemTableFitScriptTest::test_every_catalog_column_id_has_a_minimum_width_and_a_place_in_the_drop_order`: "Failed asserting that actual size 0 matches expected size 45."
    - `Tests\Feature\OwnerPrivate\SharedPagesBasePinTest::test_S_42_4_the_shared_owner_pages_render_byte_for_byte_as_at_the_base` with data set "/owner/private": "nagbago ang render ng /owner/private"
  - **No new failures.** The 111 PHPUnit deprecations are the same count on both.
- The `.env` warning (`file_get_contents(...\.env): Failed to open stream`) shows on every test in this worktree, base included; the worktree has no `.env` on purpose.

## Open questions

None open. The plan's five questions were answered with the "go" (Rulings).

## Process suggestions

- Messages to the reviewer session were held and expired every time (the two sessions run in different permission modes). The reviewer read everything from git, which worked; "result updated: <topic>" lines in Progress mark each report.

## Proposed tasks

- Optional: one cleanup of page names with a non-ASCII space, zero-width character or accent in `page_settings` (read-only list in "Supply Corner: the cause"). After 6fd1623a they no longer break the cache, but they still split the grid and the reports by spelling.

## Suggested next steps

- The reviewer's deploy on each site, with the usual worker restart. Then check one order on `/order-encode/telesms` and on the TeleSMS orders page: the place fields and the `ITEM`/`PRICE`/`QUANTITY` details, and the delivery estimate spoken from the province.
