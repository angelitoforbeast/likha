# Plan: spec 316 Send the order's place and details to TeleSMS; fix the page switch that does not read back

Branch `feat/316-order-details-to-telesms` off `origin/main` 2ed68f27. Two independent parts: the body change in
`TelesmsOrders::payload()` (S-316.1 to S-316.3), and the `PageSettings` read-back bug (S-316.4), which is investigated first
and fixed only after the reviewer's OK on the cause.

## Part A: the body (S-316.1, S-316.2, S-316.3)

| Piece | File | What |
|---|---|---|
| Columns read | `TelesmsOrders::COLUMNS` | add `ADDRESS`, `PROVINCE`, `CITY`, `BARANGAY`, `SHOP DETAILS`, `shop_details` (the job reads the row when it runs, so an address that Encode order wrote before the job runs is sent) |
| Place fields | `TelesmsOrders::payload()` | `province`, `city`, `barangay` (cut to 120), `address` (cut to 255): `mb_scrub` to UTF-8, trim, cut, trim again; empty = key left out. Placed after `cod_amount`, before `ordered_at` |
| Details | new `TelesmsOrders::details(MacroOutput $row): array` | the whitelist below; left out of the body when empty |
| 422 | none | `fields()` already keeps `[a-z0-9_.]`, so `details.QUANTITY` becomes `details.quantity` and `province` stays `province`. One test proves it |

No migration, no new config, no change to the job, the states or the four create paths.

### Every `macro_output` column, send or not

The columns in production, from the migrations (`2025_07_11_112508` and the later `Schema::table('macro_output')` ones).
"Filled by" is which of the four create paths writes it: U = Upload to macro (`LiveOrder::insertRaw`), E = Encode order
(`LiveOrder::create`), L = Likha sheet import, M = Macro sheet import.

| Column | Filled by | Send? | Why |
|---|---|---|---|
| `id` | all | no | internal; `external_id` already carries the ref |
| `TIMESTAMP` | all | no | already `ordered_at` |
| `FULL NAME` | all | no | already `customer_name` |
| `PHONE NUMBER` | all | no | already `customer_phone` |
| `ADDRESS` | E, M | yes, top level `address` | S-316.1 |
| `PROVINCE` | E, M | yes, top level `province` | S-316.1 |
| `CITY` | E, M | yes, top level `city` | S-316.1 |
| `BARANGAY` | E, M | yes, top level `barangay` | S-316.1 |
| `ITEM_NAME` | all | no | already `item` (it holds "2 x Slim Tea") |
| `COD` | all | no | already `cod_amount` (question 3) |
| `PAGE` | all | no | already `shop_name` |
| `SHOP DETAILS` | U, E, M | yes, as `details` lines (question 1) | the shop's order lines `ITEM:`, `PRICE:`, `QUANTITY:` (built by `Chatbot\ShopDetails`); the customer chose these |
| `shop_details` | U, E, L | yes, only when `SHOP DETAILS` is empty | same text; the Likha import writes only this one |
| `all_user_input` | U, E, L, M | no | raw chat text |
| `CXD` | U, E, M | no | the bot's extracted customer reply (raw chat; its name, phone and address are already sent from their own columns) |
| `extracted_details` | U, E, L | no | same as `CXD` |
| `AI ANALYZE` | E, L, M | no | AI remark |
| `APP SCRIPT CHECKER` | E, M | no | internal checker result |
| `RESERVE COLUMN` | none | no | internal, unused |
| `STATUS` | E, M | no | internal workflow state (PROCEED, CANNOT PROCEED) |
| `HISTORICAL LOGS` | none at create | no | staff audit trail |
| `status_logs` | none at create | no | internal |
| `edited_address`, `edited_province`, `edited_city`, `edited_barangay`, `edited_full_name`, `edited_phone_number`, `edited_cod`, `edited_item_name` | none at create | no | internal flags |
| `fb_name` | all | no | the Facebook name; already the `customer_name` fallback |
| `waybill` | none at create | no | shipping internal, empty when the order is new |
| `botcake_psid` | U, E | no | PSID |
| `botcake_ad_id` | U, E | no | ad, internal |
| `ts_date` | all | no | derived from `TIMESTAMP` |
| `item_checker`, `validate_1`, `validate_2` | none at create | no | internal flags |
| `created_at`, `updated_at` | all | no | internal |

`macro_output` has no quantity, variant or payment column. Quantity and the unit price live only as lines in `SHOP DETAILS`
(`PAGE:`, `ITEM:`, `PRICE:`, `QUANTITY:`), and every order is COD (`cod_amount`).

### Proposed `details` (question 1)

From `SHOP DETAILS` (else `shop_details`), one entry per line `LABEL: value` whose label is in the whitelist `ITEM`, `PRICE`,
`QUANTITY` (the three parts of `ShopDetails::PARTS`). The `PAGE:` line is left out (it is `shop_name`). Any other line,
including old hand-typed shop details, is left out. Example: `"PAGE: Glow Shop\nITEM: GLOW SERUM\nQUANTITY: 2\nPRICE: ₱998"`
gives `"details": {"ITEM": "GLOW SERUM", "PRICE": "₱998", "QUANTITY": "2"}` (whitelist order).

Rules for every entry, as in TeleSMS 077: key mapped to `[A-Za-z0-9 _.-]` (any other character becomes a space, spaces
collapsed, trimmed, cut to 40; empty key = entry left out; first one wins on a duplicate), value scrubbed to UTF-8, trimmed,
cut to 500 and trimmed again; empty value = entry left out (no `null` sent, question 2); at most 40 entries; no entries = no
`details` key at all, so the body is byte-for-byte the 314 body.

### Cases (written as tests first, expected bodies by hand)

| Case | Kind | Given / then |
|---|---|---|
| S-316.1.1 | happy | An order row with PROVINCE `Metro Manila`, CITY `Quezon City`, BARANGAY `Bungad`, ADDRESS `Blk 5 Lot 3` (with spaces around) → the exact body is the 314 body plus the four trimmed fields |
| S-316.1.2 | edge | Place values that are blank, only spaces, 130 / 300 characters long, or invalid UTF-8 → blank ones left out, long ones cut to 120 / 255, invalid bytes scrubbed; exact body |
| S-316.1.3 | edge | An Upload to macro row (no address yet) → no place keys; when Encode order wrote the address before the job ran, they are sent |
| S-316.2.1 | happy | `SHOP DETAILS` `PAGE/ITEM/QUANTITY/PRICE` → `details` with `ITEM`, `PRICE`, `QUANTITY`; exact body |
| S-316.2.2 | negative | A row with every "no" column above filled (CXD, AI ANALYZE, all_user_input, botcake_psid, botcake_ad_id, HISTORICAL LOGS, STATUS, …) and secret-looking text → none of it in the body; exact body |
| S-316.2.3 | edge | A 600-character QUANTITY line → cut to 500; empty SHOP DETAILS and shop_details → no `details` key; only `shop_details` filled (Likha import) → read from it; other labels (`NOTE:`, `PAGE:`) left out |
| S-316.2.4 | edge | Key mapping: the 40-character cap, the charset, the 40-entry cap (unit test of `details()` with a whitelist override, since the real whitelist has 3 entries) |
| S-316.3.1 | happy | TeleSMS before 077 answers `202 accepted` to the larger body → `sent`; every 314 test unchanged and green |
| S-316.3.2 | negative | `422 {"errors": {"details.QUANTITY": [...], "province": [...]}}` → `failed:422:details.quantity,province` |
| S-316.3.3 | happy | Each of the four create paths: one test per path that the sent body carries the place fields its path fills (U none, E all four, L none, M all four) |
| S-316.4.1 | bug | Phase 1 repro, then Phase 2 regression (below) |

Red lines: each case is run against the 2ed68f27 code first (the body tests fail on the missing keys), and the red message
goes into the result.

## Part B: "Supply Corner" reads back null (S-316.4)

What the code does (all in `app/Services/PageSettings.php`):
- `get($page)` reads `map($page)`: a 2-second memo, then `Cache::remember('page-settings:v2:' . sha1(pageKey($page)), 600 s)`,
  then one query `pageQuery($page)`. `pageKey` is PHP: `trim`, every `\s+` (Unicode, `/u`) to one space, `mb_strtolower`.
- `pageQuery($page)` is SQL: `LOWER(TRIM(page_name)) = pageKey($page)`. On MySQL that compare runs in the column's collation
  (`utf8mb4_unicode_ci` by config): case- and accent-insensitive, trailing spaces ignored, some characters ignorable.
- `set()` finds the current row with `pageQuery`, so it matches by SQL. It writes the new row under `$name`, the **first
  recorded spelling** of the page (`pageQuery(...)->orderBy('id')->value('page_name')`), not under the name it was given.
- The cache is cleared only by the model's `saved` event: `PageSettings::forget($row->page_name)`, which is the cache key of
  the **recorded** spelling.

Hypotheses, in the order I will test them:
1. **Spelling split between the SQL match and the PHP cache key.** If the page's first recorded `page_name` differs from
   `Supply Corner` in a way SQL ignores but `pageKey` keeps (a trailing NBSP, which `trim` leaves and `\s+` turns into a
   trailing space; a zero-width character; an accent), then `set('Supply Corner')` matches the row (so `unchanged`), but
   clears the cache key of the other spelling. `get('Supply Corner')` then reads the old cached map under its own key
   (no `telesms.order_calls`) until it expires. A busy page keeps that key warm.
2. **A cached map that was never cleared for that key** for another reason (a write that bypassed the model, e.g. a query
   builder `update`, so no `saved` event).
3. **A key rule**: `isSystemKey`, `DETAIL_PATTERN`, `keyLike`, `_all` and `AdGroups` do not match `telesms.order_calls` or
   the page name on reading, and nothing in `app/` matches `Supply` or `Corner` in a page name (checked with grep). I will
   prove this with a test rather than assume it.

Phase 1: a test that sets `Supply Corner` on a fresh database and reads it back, then the same with each condition above
(the first recorded spelling different, the cache warm before the set, a write that bypasses the model). The test suite runs
on SQLite, whose compare is not MySQL's collation, so for hypothesis 1 the test seeds the recorded spelling that SQLite
also matches, or binds an SQL function that behaves like MySQL's compare; I will say which in the report. The cause goes
to you with the test output before any fix. Phase 2 (after your OK): the smallest fix, likely that `forget()` clears both
the given name's key and the recorded spelling's key on every write, with the regression test. I will also list which
page names can hit the same rule (any page whose recorded spelling differs from the spelling the code reads with).

## Order of work

1. Part B Phase 1 (test, report the cause, wait).
2. Part A while waiting: tests for S-316.1 to S-316.3, then the code, one commit per passing case group.
3. Part B Phase 2 after the OK.
4. Stories slice `## Slice 316 - Order details to TeleSMS` in `qa/stories.md`, full suite on base 2ed68f27 and on the branch
   (`php -d memory_limit=4G vendor/bin/phpunit`), result.

## Questions

1. `details`: is the proposal right (`ITEM`, `PRICE`, `QUANTITY` from the `SHOP DETAILS` lines, keyed by the line label)?
   The spec says "keys are the column names", but no column holds quantity or variant, so the only other way is one entry
   `"SHOP DETAILS": "<the whole text>"`, which also carries the `PAGE:` line and any hand-typed text. My pick is the lines.
   Should `ITEM` (the JNT dashboard name) be left out, since `item` already carries `ITEM_NAME`?
2. Empty values: leave the entry out (my pick) or send `null`? TeleSMS 077 allows `null`; I do not see what `null` would add.
3. `COD`: when it is not a number (e.g. `998 + SF`), `cod_amount` is left out today. Send the raw text as `details.COD` in
   that case only, or keep it out (my pick: keep it out, as in 314)?
4. Part B: can you run, read-only on incepxion, `SELECT id, page_name, HEX(page_name), provider, `key`, active, created_at
   FROM page_settings WHERE LOWER(TRIM(page_name)) = 'supply corner' ORDER BY id LIMIT 20`, and `get()` again now? The first
   row's `HEX` confirms or rules out hypothesis 1, and a `get()` that now reads `on` would mean the null was the stale cache.
   I will go ahead from the code either way.
5. Is the TeleSMS 077 contract exactly as the spec states it (place fields optional, `details` ≤ 40 entries, keys
   `^[A-Za-z0-9 _.-]{1,40}$`, values string ≤ 500 or null), and does 077 422 a body whose `details` breaks those rules (so a
   cut on our side is required) rather than dropping the bad entry?
