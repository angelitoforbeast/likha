# Plan 393: the generic site page read and six order pages (bot spec 096)

Risk: high (a new signed read surface, live tables, two companies). Base aad91c4c.

## The generic read (shared contract)

`GET /api/gateway/site/reads/page/{key}?<params>&site_user=<id>`, behind SiteReadGuard (same signing over the exact
path with the key, same actors row, nonce, company scoping and error envelope). Answer, HTTP 200:

```json
{"key":"pending-rate","built_at":"2026-12-05T10:00:00+08:00","data":{},"meta":{"rows":3,"capped":false}}
```

Errors keep the 357 envelope `{"v":1,"error":code}`; one new code, `not_found` (404), for a key not in the registry.

| Code | Status | When |
|---|---|---|
| filters | 422 | `site_user` missing or malformed, a parameter the key's rules refuse, an unknown parameter |
| actor | 403 | the site user is not an active person of the read's company, their role's site menu hides the page (NavAccess::allows on the role, `navPath()`), or their team (389) leaves them no page |
| not_found | 404 | unknown key |
| too_slow | 503 | the read's time budget (default 4 s, shared by all its statements; MySQL `max_execution_time` set to the time left before each statement) ran out |
| too_large | 503 | a source statement over its cap, or the answer over 1 MiB |

Pieces:
- `config/site_page_reads.php`: `['<key>' => Class::class]`.
- `App\Services\SiteReads\Pages\PageRead` (interface): `key()`, `navPath()`, `rules()`, `read(array $params, User $siteUser)`.
- `App\Services\SiteReads\Pages\PageReadLimits` (optional interface): `maxRows()`, `limitMs()`; defaults 2,000 rows and 4,000 ms.
- `App\Services\SiteReads\Pages\PageReadRefused` (`too_large`, `too_slow`, `filters`).
- `App\Services\SiteReads\Pages\ReadBudget`: the shared time budget (one `beforeExecuting` hook, inactive outside a read).
- `App\Http\Controllers\SitePageReadController@show`: key → class (404), params validated with `rules()` and no extra names (422),
  site user (People::find in the read's company; inactive → 403), NavAccess (403), team pages (TeamPages::visibleTo; `[]` → 403;
  the list goes to read() as `$params['_team_pages']`, null = every page), budget, read, row cap (`meta.capped`, rows cut, totals kept),
  envelope.
- `SiteReadSigning::PATHS['page']` is the prefix; the guard checks the signed path equals the prefix + the route's key.

`data.rows` is the table's row list for `meta.rows` and the cap (address search: `results`).

## Rate limits (S-393.2)

- Calls without `site_user`: unchanged (60 a minute per connection address before the signature, 30 per gateway and actor after).
- Calls whose query names `site_user`: their own address bucket of 1,200 a minute before the signature; after it, 60 a minute
  per gateway, actor and site user, and 1,200 a minute per gateway and actor across all its site users.
- New cache keys keep the `site-read:ip:` / `site-read:actor:` prefixes (rate-limit counters only before the signature).

## Per key (navPath, params, data)

Each read calls a service that the web controller now calls too (the page's own query moved, not copied); a pin test
records the page's view data for made-up rows before the move and passes unchanged after it.

1. `order-summary`, `/encoder/summary` (OrderSummaryReport). Params: `start_date`, `end_date` (both or neither; neither = today;
   start ≤ end; 1 to 60 days, the page's own limit), `page` (exact page name, optional). Data: `start_date`, `end_date`, `page`,
   `rows[]` {date, page, total, proceed, cannot_proceed, odz, blank, downloaded_by, downloaded_at ("Y-m-d H:i"|null),
   scanned_waybills, matched_waybills, no_waybill}, `total` {total, proceed, cannot_proceed, odz, blank, scanned_waybills,
   matched_waybills, no_waybill}. Order: the page's (dates as met, pages A→Z within a date).
2. `pending-rate`, `/encoder/pending-rate` (PendingRateReport). Params: `start_date`, `end_date` (each optional; defaults the
   last 7 days with today; reversed are swapped as the page does; at most 92 days, a cap the page lacks). Data: `start_date`,
   `end_date`, `rows[]` {date, proceed, cannot_proceed, odz, blank, total, pending_rate, total_pending_rate}, `total` {proceed,
   cannot_proceed, odz, blank, total, pending_rate, total_pending_rate}. Rates in percent, unrounded.
3. `encoding-timetable`, `/encoder/timetable` (EncodingTimetable). Params: `date_from`, `date_to` (each optional; default the
   14 order dates to yesterday; reversed swapped; over 62 days the last 62, `notice: "clamped"`, as the page). Data: `from`, `to`,
   `notice`, `max_days`, `late_minutes`, `oldest_day`, `summary[]` {step, label, days, avg (minutes after 00:00 of the next day),
   worst_date, worst_text}, `rows[]` {date, no_record, encoding {start_text, finish_text, orders, finisher}|null, jnt {finish_text,
   runs, done, failed}|null, waybill {finish_text, runs, done, failed, items[] {label, by, finish_text, runs, done, failed}}|null,
   excel {at_text, by}|null, gap_enc_jnt, gap_jnt_waybill, late {encoding, jnt, waybill}, pages[] {page, encoding_finish_text,
   encoding_orders, jnt_finish_text, jnt_runs, jnt_done}}. `*_text` is the page's own clock text (TT::clock).
4. `address-search`, `/jnt/address` (JntAddressSearch). Params: `q` (0 to 200 characters), `limit` (1 to 200, default 50).
   Data: `q`, `results[]` {label, prov, city, brgy}; fewer than 3 characters: none. No database.
5. `purchases`, `/ads_manager/pancake-subscription-checker` (PurchasesReport). Params: `from`, `to` (both or neither; neither =
   today; from ≤ to; at most 31 days). Data: `from`, `to`, `rows[]` {page, purchases, orders, diff_pct}, `total` {purchases, orders}.
   The read adds the indexed `ts_date` range to the orders statement (the page's `TIMESTAMP LIKE` OR-list reads the whole table).
6. `macro-orders`, `/macro/orders` (MacroOrdersReport). Params: `from`, `to` (both or neither; default the 7 days before today;
   reversed swapped; at most 92 days), `q` (0 to 200 characters), `by` (name | name_full | alias | alias_base). Data: `from`, `to`,
   `q`, `by`, `days`, `dates[]`, `months[]` {label, count}, `rows[]` {label, total, avg, active_days, counts[] (aligned with
   `dates`)}, `col_totals[]`, `grand_total`, `grand_avg`. The read adds the indexed `ts_date` range (the page filters on
   STR_TO_DATE(TIMESTAMP), a full scan).

Team scope (389) for a person in a team: the page-keyed rows keep their team's pages only (order summary, pending rate and
macro orders by `PAGE IN (...)` in SQL; purchases by page key; timetable's per-page breakdown and excel line). Address search
has no page. Nothing changes for a person the chart doesn't narrow.

## Tasks
1. (high, backend) Pin tests for the six pages' view data; move each page's query into its service; the controllers call it.
2. (high, backend) Generic read: route, signing path, controller, registry, interface, budget, caps, envelope, refusals.
3. (high, backend) Six read classes + same-numbers tests (page vs read), company and team tests.
4. (high, backend) Rate limits: per-site-user and wide actor buckets; today's limits for calls without `site_user`.
5. Result, qa slice, screenshots of the site pages with the same made-up data.

## Way back
Revert the 393 commits; nothing is migrated or stored. The bot's switch FORBEAST_SITE_PAGES stays off until both are live.
