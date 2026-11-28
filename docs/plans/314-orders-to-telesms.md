# Plan: spec 314 New orders are sent to TeleSMS

> Superseded in part by amendment 314-1: the send state is in a new table `macro_output_telesms` (primary key
> `macro_output_id`, `state`, `sent_at`, `ts_date`, timestamps), not in two columns on `macro_output`; the guard against a
> second job is the insert on that primary key; there is no DDL on `macro_output`. The rest of this plan stands. See the
> result's Rulings for what changed.

Branch `feat/314-orders-to-telesms` off `origin/main` 90250bd9. Mirrors the Forbeast order sender (`ForbeastOrders`,
`SendOrderToForbeast`, `order-encode:forbeast-resume`, `/order-encode/forbeast`), but the state lives on the
`macro_output` row instead of `order_encodes`, because two of the four paths (sheet imports) have no `order_encodes` row.

## Pieces

| Piece | File | What |
|---|---|---|
| Config | `config/services.php` (`telesms.url`, `telesms.order_feed_key`), new `config/telesms.php` (`order_feed.since`, `queue` = `default`, `retry_hours` = 6, `max_age_hours` = 24, `pause_minutes` = 15) | env `TELESMS_URL`, `TELESMS_ORDER_FEED_KEY`, `TELESMS_ORDER_FEED_SINCE`; the first two blank in `phpunit.xml` |
| Migration | `database/migrations/2026_11_28_100000_add_telesms_to_macro_output.php` | `telesms_state` varchar(191) null, `telesms_sent_at` timestamp null; no index (see Queries). MySQL/MariaDB: raw `ALTER TABLE ... ADD COLUMN ..., ALGORITHM=INSTANT` (fails instead of copying the table on a server that can't do it instantly); pgsql: `SET lock_timeout = '5s'` then plain `ADD COLUMN` (metadata only, no rewrite, since PG 11); sqlite (tests): Schema builder. Skips columns that exist; `down()` drops both. |
| Service | `app/Services/OrderEncode/TelesmsOrders.php` | `queue(MacroOutput $row): bool`, `send(int $rowId, bool $probe): array`, `gaveUp()`, `again()`, `probe()`, `payload()`, `stats()` |
| Job | `app/Jobs/SendOrderToTelesms.php` | database connection, `default` queue, `backoff` [30, 60, 120, 300, 600, 900, 1800], `retryUntil` = row `created_at` + 6 h (passed in the constructor), `release()` on retry, `failed()` -> `gave_up` |
| Command | `app/Console/Commands/TelesmsOrdersResume.php` `telesms:orders-resume`, every 5 min in `routes/console.php` | probe after a pause, resume paused rows, paused rows past 6 h -> `gave_up` |
| Hooks | `LiveOrder::create` (after `MacroOutput::create`), `LiveOrder::insertRaw`, `ImportLikhaFromGoogleSheet::importRow` insert branch, `ImportMacroFromGoogleSheet` insert branch | one line each: `app(TelesmsOrders::class)->queue($made)`; never in the update branches |
| Page setting | `PageSettings::validate` (`telesms` provider takes only `order_calls`, value `on`/`off`), `PageSettingsGrid::KNOWN` (`telesms.order_calls` => `TeleSMS order calls`) | the grid's existing history gives who/when |
| Admin page | `OrderEncodeTelesmsController`, `resources/views/order-encode/telesms.blade.php`, routes `GET /order-encode/telesms`, `POST /order-encode/telesms/{row}/resend` | CEO only like `/order-encode/forbeast`; per day (order day, last 14 days): sent, skipped by reason, failed by code, gave up, queued/paused now; a list of failed and gave-up rows with Resend. Sticky top bar, filter row and table header; English |

## Flow

1. `queue($row)` (inside the create path's transaction; wrapped in try/catch, `report()` only, returns false on any error):
   - off unless: URL and key set, `since` set and `row.created_at >= since`, `TIMESTAMP` parses (`H:i d-m-Y`, Manila) and is
     at most 24 h old, the page's `telesms.order_calls` is `on`, and the columns exist (static `Schema::hasColumn` cache
     per process). Any miss = nothing sent, **no state written**.
   - phone: `OrderPhone::website(PHONE NUMBER)` (normalises the macro import's raw phone; the row is not changed).
     Invalid -> state `skipped:invalid_phone`, no job.
   - otherwise a conditional `UPDATE macro_output SET telesms_state='queued' WHERE id=? AND telesms_state IS NULL`
     through the query builder (`toBase()` / `DB::table`, so `updated_at` is never set); 1 row changed -> dispatch
     `SendOrderToTelesms` in `DB::afterCommit` (a failed push is reported, never thrown). 0 rows -> already queued,
     no second job (S-314.1.5).
2. Job `send($rowId)`: row gone -> nothing; state not `queued` -> nothing (second dispatch); site paused (cache key
   `telesms-orders:paused`) and not a probe -> state `paused`, job ends. `STATUS` = `CANNOT PROCEED` ->
   `skipped:cannot_proceed`. Page switched off meanwhile -> `skipped:page_off`. Config blank now -> left `queued`, job ends
   (visible as stuck on the page). Then POST.
3. Answers (contract): 2xx `accepted`/`duplicate` (or any other 2xx) -> `sent` + `telesms_sent_at`; 2xx `ignored` ->
   `skipped:telesms_<reason>` (`skipped:telesms_disabled`); 401/403 -> pause key for 15 min, state `paused`;
   408/429/5xx/404/timeout -> `release()` with backoff; 413/422 -> `failed:<code>` plus the field names from the answer
   (`failed:422:customer_phone,ordered_at`, names cleaned to `[a-z0-9_.]`, max 8, whole state cut to 191); other 4xx ->
   `failed:<code>`. Every state write is conditional on the current state (`queued`), via the query builder.
4. `failed()` (past `retryUntil`) -> `gave_up` if still `queued`.
5. Resume command: if no pause key and paused rows exist in the window (`ts_date >= today - 1`, uses the existing
   `ts_date` index, filtered by `telesms_state = 'paused'`), the oldest is re-queued as a probe; a 2xx clears the pause
   and re-queues the rest (batch 500). Paused rows whose `created_at` is past 6 h -> `gave_up`.
6. Resend (admin): `failed:*` or `gave_up` -> `queued` + a new job with a fresh 6 h window; skips the 24 h / go-live
   checks (a deliberate admin action on one order) but not the config, page switch, phone or `CANNOT PROCEED` checks.

## Body

`external_id` `ForbeastOrders::ref($id)`; `source` = `ForbeastOrders::site()` when it is `likha`/`incepxion`, else
`ForbeastSite::self()`; `shop_name` `PAGE` (cut 120); `customer_name` `FULL NAME`, else `fb_name` (cut 120; both empty ->
`skipped:no_name`); `customer_phone` the 10-digit form; `item` `ITEM_NAME` (cut 255, omitted when empty); `cod_amount`
`COD` without `,`/`₱`/spaces when it is a number >= 0 with up to 2 decimals (sent as a JSON number), else omitted;
`ordered_at` `TIMESTAMP` in Asia/Manila as `Y-m-d\TH:i:sP`. Text is scrubbed to valid UTF-8 before cutting.

## Queries on the large table (no new index)

All reads filter on the existing `ts_date` index first: the stats page (`ts_date` in the last 14 days, `telesms_state IS
NOT NULL`, grouped by `ts_date, telesms_state`), the paused/stuck lists and the resume command (`ts_date >= yesterday`).
Writes are by primary key. So no index build on `macro_output` is needed.

## Stages (one commit per passing test or task; red line in the result before each piece of code)

1. Config, migration (up/down test), `qa/stories.md` slice.
2. `TelesmsOrders::queue` + job + body: S-314.1.1 (one path first: insertRaw), 1.2, 1.5, 2.1–2.5, 3.5.
3. The other three paths: S-314.1.1 per path, 1.3 (macro import phone), 1.4 (re-read rows), 2.3 at every path, 2.6 (flow test run), 3.4 (TeleSMS down / dispatch throws: order still created, timing not waited on).
4. Failures: 3.1 (retry, backoff, gave_up at 6 h), 3.2 (pause, probe, resume), 3.3 (422 fields).
5. Page setting 4.1; admin page 4.2 (counts by day/reason, resend).
6. Full suite vs base, done-when evidence, result, PR.

Test files: `tests/Feature/OrderEncode/TelesmsOrdersTest.php` (service, job, live paths, failures, page),
`tests/Feature/OrderEncode/TelesmsImportsTest.php` (two sheet imports). Each test named after its case id
(`test_s_314_1_1_...`). The Likha import is tested through `importRow` by reflection, as `ImportShadowTest` does. The
macro import builds its Google client inline in `handle()`, so the only refactor outside the four hook lines: move those
five lines into `protected function sheets(): Google\Service\Sheets` (same calls, same order), so the test overrides it
with a fake sheet and runs the real `handle()` (matching, insert vs update branch).

## Checks before the migration (what reads `macro_output`)

Surveyed `app/`, `routes/`, `config/`, `database/`, `resources/` (read only):

- The only output that changes: `/macro/gsheet/index` (`MacroGsheetController.php:255`, view `macro/gsheet/index.blade.php:41,49`) builds its header from the first row's attributes, so it will show two more columns. It is an admin raw view; accepted as is (see Rulings).
- Unchanged: `/macro/export` (whitelisted columns), `/macro_output/download` (explicit select), checker index and `rowState` JSON (fixed fields + `updated_at_ms`, which these writes never touch), J&T create (`CreateJntOrder` merges the full row but `JntPayloadBuilder` reads named keys only), `JntCheckerMatcher` (explicit select), `Schema::getColumnListing` users (look up fixed names only). No `toArray`/`toJson`/`array_values($row)` on macro rows; no sheet write of whole rows.
- No positional INSERT anywhere; all four create paths insert named columns.
- `?since=`: nothing in this repo serves `macro_output` by `updated_at`; the `BackfillJntAddressFromMacro` note is about `from_jnts`. The TeleSMS reader is outside this repo; the writes still never touch `updated_at` (precedent: `OrdersPhoneTenDigits`).
- Model: `$guarded = []`, timestamps on, no observers or events; Eloquent `save()` writes dirty attributes only, so a stale model saved later never overwrites `telesms_state`.
- MySQL has a `BEFORE UPDATE` trigger recomputing `ts_date` from `TIMESTAMP` (`2025_12_19_235532`); it fires on the state writes too and is idempotent.
- Pre-existing: `MacroOutputController::updateField` and `bulkUpdate` accept any column name from checker users, so they could also write the new columns. Not changed here (out of scope; listed as a proposed task).
- Tests: sqlite in memory, tables hand-built per test base (`UploadEncodeTestCase`); the new tests run the new migration by path, as `ForbeastOrdersTest` does, so the migration skips a missing table and existing columns.
- Instant DDL precedent: `2026_11_17_100000_add_route_to_chatbot_replies.php` (`ALGORITHM=INSTANT`).

## Rulings proposed (see the result)

See `docs/specs/314-orders-to-telesms.result.md`, Rulings.
