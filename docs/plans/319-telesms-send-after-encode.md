# Plan: spec 319 — send the order to TeleSMS after the encode result

## What the code does today (read on 15236184)

Two encode-flow paths make a new `macro_output` row and call `TelesmsOrders::queue` at once:

- `LiveOrder::insertRaw` (~L266, "Upload to macro" Insert). The row has **no address at all**: PROVINCE, CITY, BARANGAY and
  ADDRESS are written later by the flow's "Encode order" step (`Runner::uploaded` → `LiveOrder::encodeRow`), then Astra
  (`FlowEncode::afterEncode` → `RunEncodeAstra` → `FlowEncode::afterAstra`) when the row is not PROCEED. This is the
  path behind the ~75%.
- `LiveOrder::create` (~L59, the older Encode order run, `Runner::live`). The row is written after the encode, so it has
  the encode's address, but Astra on the spot (`AddressQuestion::afterEncode` → `RunSpotAstra::finish`) can still
  change it.

The merge paths (`Upload` Update → `LiveOrder::appendRaw`, `Runner::live` linked → `LiveOrder::update`) never queue: the
open row was queued when it was made. (The spec calls ~L266 the "update path"; it is the Upload Insert path.)

There is a single "result final" point per path, and it is already marked in code: every place that calls
`EncodeWait::wake` (spec 315) plus `RunSpotAstra::finish`.

## Design

1. **New state `waiting`** in `macro_output_telesms` (the `state` column is a free string, no migration).
   `TelesmsOrders::queueAfterEncode($row)` = today's `queue()` (same guards: configured, fresh / go-live, page on,
   table ready; same `insertOrIgnore` on the primary key) but writes `waiting` and dispatches only a **backstop** job,
   delayed `telesms.order_feed.backstop_seconds` (default 300) from now. Both LiveOrder paths call it; the imports and
   every other caller keep `queue()` unchanged.
   - The phone is not judged at insert for a waiting row (the encode can still correct it from the chat); the job judges
     it at send time exactly as today (`skipped:invalid_phone`).
2. **`TelesmsOrders::release($rowId)`**: one conditional UPDATE `waiting → queued`; only the caller that wins it
   dispatches the send job (now, retry window = row created + 6 h as today). Every other caller, the backstop
   included, finds no `waiting` row and does nothing. That is the exactly-once guard (S-319.3), on top of the existing
   `queued` guard in `send()`.
3. **Result hook `TelesmsOrders::encoded(OrderEncode $o)`**: releases the row when the encode is finished
   (`OrderVars::state` not queued/running, and no Astra on the spot still queued). Called at:
   `Runner::uploaded` end, `FlowEncode::afterAstra`, `Runner::live` end (after `AddressQuestion::afterEncode`), and
   `RunSpotAstra::finish`. Never throws into the encode.
4. **Backstop** (S-319.2): `SendOrderToTelesms` gets a `backstop` flag; a backstop job only calls `release()`.
   The 5-minute `telesms:orders-resume` also releases any `waiting` row older than backstop + 2 minutes (a lost or
   never-pushed backstop job, a crash), so nothing waits forever.
5. **Page** (S-319.5): stats count `waiting` with queued/paused under "waiting"; `problems()` and Resend treat a
   `waiting` row as stuck only past the same stuck time as `queued` (hours, far past the backstop), and Resend of a stuck
   waiting row releases it.

## Tests (new `tests/Feature/OrderEncode/TelesmsAfterEncodeTest.php`, red first)

A helper runs only the send jobs that are **due** (no delay, or delay ≤ now), which is what a worker does; that is what
makes the symptom reproducible: on base the upload's job is due at once and posts no `province`.

- S-319.1: Upload Insert → Encode order (PROCEED) → exact body with province/city/barangay/address; Upload → Encode
  held → Astra fills PROVINCE → posted only after Astra, with it; the older Encode order run with Astra on the spot.
- S-319.2: no encode ever → nothing due before 300 s, one POST at 300 s with what the row holds; Astra job lost →
  backstop; the backstop job itself lost → `telesms:orders-resume` releases it.
- S-319.3: hook then backstop, backstop then late hook, two hooks → one POST each.
- S-319.4: an order merged into the open row (Upload Update) waits for the merged encode; with no encode → backstop.
- S-319.5: page off, page switched off while waiting, CANNOT PROCEED, invalid phone after the encode, no name, imports
  still immediate, pre-go-live, pause/resume of a released order, retry window, stats/problems for a waiting row.
- S-319.6: encode 3 minutes later; `ordered_at` and `external_id` are the literal values.

Existing 314/316 tests that assert "an upload insert pushes one job, state `queued`" change to the new rule
(state `waiting`, one delayed backstop job, POST after the encode result); each change is listed in the result.

## Rulings to record

- Backstop delay 300 s (`telesms.order_feed.backstop_seconds`, env `TELESMS_ORDER_FEED_BACKSTOP_SECONDS`), from the
  row's creation; the sweep grace is 2 minutes more.
- Encode failure (`Runner::fail`) does not release: the flow may re-encode the row; the backstop sends it.
- No migration.
