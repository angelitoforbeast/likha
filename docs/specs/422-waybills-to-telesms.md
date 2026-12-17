# 422: Send the J&T waybills to TeleSMS automatically

Weight: bounded-to-medium. Risk tier: medium (sends customer shipment data to the company's own TeleSMS account; read-only on local data).
Shape: change. Base: `ae487ce9`. Branch: `feat/422-waybills-to-telesms`.

## Why

TeleSMS (the company's calling app, separate) gets its telemarketer leads only from a J&T Excel uploaded by hand, every 2–4 weeks, so its telemarketers call old customers. This site already holds the J&T waybill data in `from_jnts` (model `FromJnt`; `host_scope` = the company, spec 368c), updated daily. The owner wants it copied to TeleSMS automatically, new rows included. The site already sends orders to TeleSMS (`App\Jobs\SendOrderToTelesms`, `App\Services\OrderEncode\TelesmsOrders`): same company TeleSMS URL and key (`CompanyConfig::get('services.telesms.url')`, `services.telesms.order_feed_key`), Bearer auth. Reuse that.

## The waybill feed contract (TeleSMS builds the receiver in its own spec)

`POST {telesms url}/api/v1/jnt-waybills`, `Authorization: Bearer <the company's order_feed_key>`, JSON body `{"sent_at": "Y-m-d H:i:s", "rows": [ ... at most 500 ... ]}`. Each row (strings unless stated; null allowed except `waybill_number` and `source_updated_at`): `waybill_number`, `submission_time` (Y-m-d H:i:s, Manila), `receiver`, `receiver_cellphone`, `sender`, `sender_phone`, `item_name`, `item_weight`, `cod` (number), `valuation_fee`, `total_shipping_cost`, `payment_method`, `remarks`, `province`, `city`, `barangay`, `address`, `status`, `signingtime` (Y-m-d H:i:s Manila or null), `rts_reason`, `rider_name`, `rider_phone`, `source_updated_at` (the row's `updated_at`, Y-m-d H:i:s). Responses: `200 {"received","created","updated","unchanged","rejected":[{"waybill_number","reason"}]}`, `401` bad key, `422` bad body (nothing stored), `429`/`5xx`/timeout = try later. Body must stay under 2 MB (send fewer rows if needed).

## Stories

- **S-422.1 (P1) Sends new and changed waybills.** A command (e.g. `telesms:send-waybills`), scheduled every 5 minutes with no overlap, for each company that has a TeleSMS URL and key and has the feed switched on: reads that company's `from_jnts` rows (use the site's existing company scoping for `host_scope`, the same way other company-scoped reads of `from_jnts` do) in order of (`updated_at`, `id`) after the company's stored cursor, sends batches of up to 500 rows per the contract, and advances the cursor only after a `200`. Up to 20 batches per run, so a backlog drains over a few runs.
- **S-422.2 (P1) Failures.** `401`/`422`: stop that company's run, keep the cursor, record the error (time, status, short reason; never the key or phone numbers). `429`/`5xx`/timeout: keep the cursor, try at the next run. Rows listed in `rejected` are recorded (count + first reasons) but don't block the cursor.
- **S-422.3 (P1) Off by default.** A per-company switch "Send J&T waybills to TeleSMS", default OFF, stored the way this site stores other per-company settings (follow the precedent the TeleSMS URL/key settings use), shown on the page where the company's TeleSMS URL and key are set, with: last successful send time, rows sent today, last error. Turning it on the first time starts the cursor at 60 days back (a config value), so recent history is copied.
- **S-422.4 Company isolation.** One company's rows never go to another company's TeleSMS (test with two companies on one database, as spec 368c tests do). A company with no URL/key sends nothing.
- **S-422.5 Load.** The read uses an index that exists (or add one in a separate migration with its expected time on a multi-million-row `from_jnts`); show EXPLAIN on the test DB. The job runs on an existing queue/scheduler without starving the order feed.

## Constraints

- Tests use `Http::fake`; nothing goes to a real TeleSMS. Nothing is run on any server; no deploy.
- Never open or print `.env` or credentials; never log keys or phone numbers.
- Commit messages carry no Co-Authored-By / Claude-Session / "Generated with Claude Code" lines and name no person or assistant ("the owner"). Page labels in English.
- Push the branch when done; do not merge, do not push to main.
- Budget: medium job; at most 2 attempts at any failing step, then stop and report.

## Done when

1. S-422.1..5 each have a passing test; case table in the result.
2. The tests touching the order feed and company settings still pass; no new failures in the tests you ran compared with the base.
3. `docs/specs/422-waybills-to-telesms.result.md` committed: what changed, the switch and where it is, the cursor, migrations (if any) with expected time, EXPLAIN, test commands and outputs, deviations, and what to check live before switching it on.

## Out of scope

The TeleSMS receiver; switching it on; changing `from_jnts` data; deploys.
