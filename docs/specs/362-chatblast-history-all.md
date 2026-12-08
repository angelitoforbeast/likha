# 362 — Chatblast History answers for "All" pages without a gateway timeout

## Why
On the second site, `/chatblast/history` with Page = All shows "Could not load the list (HTTP 504)". With one page picked it is fast. On 2026-12-08, 12 of 246 calls to `GET /chatblast/list` returned 504 (nginx default `fastcgi_read_timeout` 60 s).

Cause, from a read-only look at production (MySQL 8.4, `botcake_messages` ≈ 1,131,234 rows, 3.12 GB data, 0.81 GB indexes):
- `ChatblastController::list` runs, when not `light`, the **count** query built by `filtered($request, false)` for the History view: `WHERE status IN (HISTORY) AND ((status='sent' AND sent_at BETWEEN ? AND ?) OR (status<>'sent' AND updated_at BETWEEN ? AND ?)) [AND page_name=?] [AND kind=?] GROUP BY status, kind, page_name`.
- EXPLAIN with no page filter: type ALL, no key, ≈ 1.15 M rows, "Using where; Using temporary". It hit a 15 s `max_execution_time` in a test and never finished. The OR over two different date columns, plus `<>`, leaves no usable index.
- With `page_name` set it is a range on `page_name_status_sent_at` (≈ 4.7 k rows), which is why one page is fast.
- The **rows** query (default chip: `status IN ('sent','unknown')`, `ORDER BY sent_at DESC, id DESC LIMIT 100`) returned in under 1 s with no page filter (backward scan of the `sent_at` index). Other chips order by `updated_at DESC, id DESC`; check them too, as they may have the same problem.
- Existing indexes: PRIMARY(id), dedupe_key_unique(dedupe_key), created_at, status_created_at(status, created_at), page_name_created_at, waybill_kind(waybill, kind), page_name_sent_at, page_name_status_sent_at(page_name, status, sent_at), page_name_status_updated_at(page_name, status, updated_at), sent_at, fb_name, campaign_id, broadcast(campaign_id, page_name, status, queued_at). **There is no index on updated_at alone, nor on (status, sent_at) or (status, updated_at).** Several of these were added on the server outside the migrations: check by name in information_schema, never assume.

## Stories and cases
**CH1 (P1).** As staff, I open History with Page = All for today (or any range up to the page's existing 92-day limit, `MAX_DAYS`) and the list and the chip counts load well under 60 s on a table of the production size.
- H: local timing on a seeded `botcake_messages` of at least 1,000,000 rows with a realistic spread (≈ 10–15 k rows per day across ~250 pages, mixed statuses) for: today, 7 days, 31 days, with Page = All and with one page; for each chip (Sent, Failed, Skipped, No PSID, No config). Give EXPLAIN before and after for the count query and the rows query, and the timings.
- E: **identical results**: the counts per status, kind and page_name, the 100 rows and their order, the totals and the paging are the same as the current code for the same data and filters (page, sequence/kind, chip, search). Prove it with a regression test that runs the old and new query side by side on a fixture covering every History status (`sent`, `unknown`, `failed`, `field_mismatch`, `skipped`, `no_psid`, `no_config`), rows whose `sent_at` and `updated_at` fall on different sides of the range edges, NULL `sent_at`, and the range boundaries.

**CH2 (P2).** One page still answers as fast as now (no regression for the filtered case).

## Decisions already made (don't reopen)
| Decision | Reason |
|---|---|
| Split the History filter so each date column gets its own index-friendly branch (e.g. the count as two grouped queries, `status='sent'` on `sent_at` and `status IN (other history statuses)` on `updated_at`, summed in PHP; or UNION ALL), and add the indexes the branches need | The owner approved the fix (2026-12-08); the OR is what forces the full scan |
| Do not raise the nginx or PHP timeouts, and do not cache counts | Raising hides the scan and keeps loading the database; stale counts confuse staff |
| Same change ships to both sites | Same code on both |
| Do not change the "To send" view | It is not affected |

## Constraints
- **Do not change what the page shows.** Same counts, rows, order, chips, totals, paging.
- Replace `<>` 'sent' with the explicit list of the other History statuses where it helps the index; it must select exactly the same rows.
- Index migration safe on a live 1.1 M-row, 3 GB table on MySQL 8.4. Follow the pattern of the existing migration `database/migrations/2026_12_06_357000_add_rts_cover_index_to_from_jnts.php` (spec 357 jnt-rts): `ALTER TABLE ... ADD INDEX ..., ALGORITHM=INPLACE, LOCK=NONE` through `DB::statement`, session `lock_wait_timeout` = 10 s so a step gives up instead of waiting, idempotent by index name via information_schema, a working `down()`, and SQLite/pgsql branches for tests like that file has. Add only the indexes you show are needed (likely `(status, sent_at)` and `(status, updated_at)`, possibly with `id` for the ORDER BY tie-break); check column types in `2026_10_18_300000_create_botcake_messages_table.php` and later, and estimate each index's size.
- In the plan, say whether any existing index becomes redundant; do not drop any.
- Keep the `light=1` poll path cheap; it must not start running the count.
- No `CREATE TABLE ... AS SELECT`, no table locks, no rewrite of `botcake_messages` data, no new table.
- Laravel conventions of this repo; feature tests in `tests/Feature`.
- Known base test failures on main: `ExampleTest`, `ItemTableFitScriptTest`, `SharedPagesBasePinTest`. Confirm them on base 9ac409c6 and add no new failures.
- Commit messages and anything committed name no person, no assistant and no session; no `Co-Authored-By`, `Claude-Session` or "Generated with" lines. Say "the owner" and "the reviewer" if needed.
- Never print customer names, PSIDs or message text in your result; use counts.

## Threat model and risk
- Untrusted: the query params (`from`, `to`, `page`, `kind`, `status`, `q`, `p`); keep the existing validation and the 92-day cap.
- Trusted: logged-in staff with Chatblast access.
- Risk tier: medium. The migration runs on a large live table during deploy.

## Allowed commands
- `composer install`, `php artisan test` (with filters), `vendor/bin/phpunit`, `php artisan route:list`
- a local MySQL for the timing (as the 357 jnt-rts work did; see `docs/specs/357-jnt-rts-fast.result.md` for how it seeded and timed)
- `git add`, `git commit`, `git push -u origin fix/362-chatblast-history-all`

## Done when
1. Feature tests for CH1 (including the old-vs-new identical-results regression test) and CH2 pass; the full suite adds no new failures compared with base 9ac409c6.
2. The migration is online (`ALGORITHM=INPLACE, LOCK=NONE`, 10 s lock wait), idempotent by index name, and has a working `down()`.
3. Local timing on ≥ 1,000,000 seeded rows: EXPLAIN before/after for the count and the rows queries (no "type ALL" for Page = All), and the timings for today / 7 / 31 days, All and one page, each chip.
4. `docs/specs/362-chatblast-history-all.result.md` with what changed, the timings, the full-suite comparison, and a Merge danger section: expected index build time and write impact on a 1.1 M-row table, and how to roll back (drop the indexes, revert the commit).
5. Branch pushed; no PR. Tell the session that started you when it is pushed, with the head sha.

## Out of scope
The "To send" view, the page daily cap, Broadcast, nginx config, any server.

## Budget
Medium job. At most 2 attempts at the same failing step; then stop and report what you tried and what you need.
