# Plan 444: booking desk core

Base: 9394e928 (release/441). Branch feat/444-booking-desk-core. Tests first in tests/Feature/Bookings444/.

## Schema (three small plain migrations)
- 444000 appointments: `service_id` nullable (a block has no service); `hold_until` DATETIME NULL + index
  (the pending-expiry time of a Messenger booking made after this release; read every minute by the scheduler,
  so a column with an index rather than a field row).
- 444100 booking_services: `buffer_min` SMALLINT UNSIGNED default 0 (minutes after the service; a per-service value
  lives on the service row like duration_min and price).
- 444200 appointment_history (no existing log table fits: org_change_logs is the org chart's, the others are
  order/item logs): id, appointment_id, at, by_user_id, by_label, action, changes (JSON text). Append-only.
- No other column. Kind of entry = `source` (messenger, manual, walk_in, phone, block). A block is status `blocked`
  while it holds its time and `cancelled` (slot_hold NULL) once unblocked. Contact name and the desk request key are
  appointment_fields rows (`contact_name`, `request_key`), reserved so a service custom field cannot use them.
- Page rules (page_settings, provider booking, as BookingSettings stores them): `breaks`, `closed_dates`, `chairs`,
  `pending_hold_hours`.

## One checker (OpenTimes)
- `times()` gains options: duration (desk custom length), step (desk 15), desk (no minimum notice; never past).
- Rules in one place: past/notice, horizon, closed date, staff ranges (visit ends by closing), breaks, holding rows
  of the staff (bookings with their service buffer both ways; blocks plain), chair limit (page-wide concurrent
  bookings, blocks not counted).
- `Bookings` writes lock every staff row of the page FOR UPDATE as the first statement of the transaction (so the
  reads after it see committed rows under REPEATABLE READ, and the chair limit is page-wide), then run times().

## Writes (Bookings)
- book: sources messenger | manual | walk_in | phone; duration_min (desk; 15..480 step 15 or the service's own);
  request_key (desk retry returns the first booking); contact_name row for Messenger; hold_until for a pending
  Messenger booking when the page holds pending bookings (default 24 h).
- edit: name, date, time, duration, custom fields, notes, phone; service/staff for desk bookings only. Same lock
  and check, ignoring itself; same ID; reminder recomputed (claim in Reminders also checks reminder_at <= now).
- setStatus: pending/confirmed/arrived/done/no_show set back and forth; cancelled only through cancel.
- block / editBlock / unblock: staff, date, start-end or whole day, reason; refused over a booking or another block.
- expirePending: bounded (200 a run), per row under a lock, idempotent; run by bookings:remind before reminders.
- History row for every change; version = the booking's last history id; a form's `version` older than it is
  refused (stale, 409).

## Desk (BookingDesk / controller / views)
- POST /bookings/blocks; PATCH actions status, edit, unblock, block_edit (+ old ones); `version` checked when sent.
- taken / not open on create and edit return fresh `options` (open times of the day).
- Card: kind, ends_time, start_value, end_value, contact_name, version, statuses (status control), can_edit,
  can_cancel, history (appended after the existing keys).
  Existing keys and `actions` stay as they are (the bot reads them).
- index.blade.php: status select, Edit, Cancel, History, Block time, Add booking with source/duration/end time.
- setup.blade.php: Buffer column on services; Clinic rules (breaks, closed dates, chair limit, pending hold).

## Tests (Bookings444)
Status, AddBooking, Edit (incl. handoff reschedule part), Cancel, Contact, Block, ClinicRules (handoff 1 and 3),
PendingExpiry, History, StaleForm, Access, Handoff2, Migrations. Then Bookings412 and the full suite vs base.
