# Result 444: booking desk core

Branch `feat/444-booking-desk-core`, based on 9394e928. Not deployed; no server touched.

## Tests

- `tests/Feature/Bookings444`: 46 tests, all pass (Status 4, AddBooking 7, Edit 6, CancelAndContact 3, Block 4,
  ClinicRules 9, PendingExpiry 5, HistoryAndStale 2, AccessAndHandoff2 2, Migrations 2, DeskScreens 2).
  Handoff tests: 1 and 3 in ClinicRulesTest, 2 in AccessAndHandoff2Test, the reschedule handoff in EditTest.
- `tests/Feature/Bookings412`: 81 tests, all pass.
- Full suite (C:\tools\likha-prun.sh, 8 jobs) at bc208ce0: 452 units, 7 failing units, 11860 tests (46 more than the base).
  Every failing test also fails on the base. None added.
  Base 9394e928 on likha-rel8: 451 units, 8 failing units, 11814 tests.
  Failing on the base: ChatbotDataSpeedTest S_207_9, CopyValuesScreenTest S_343_4, CopyValuesServerTest S_343_3,
  ExampleTest, ItemTableFitScriptTest, CreativePerAdTest (2), AstraReplayCommandTest S_31_3, MarketingSummaryPerfTest
  (S_395_3, S_395_1 on mysql), Read395PinTest (data-marketing, daily-ceo).
  An earlier run on the branch (before bc208ce0) showed two more: CompanyScanTest (fixed, below) and PageSettings4214ScriptTest 421_4_5 (a timing
  check, 589 ms against 590; passes alone and is not touched by this work). CreativePerAdTest passed on the branch.
- CompanyScanTest: three new reads now carry `Company::scopeHost` on the statement (the staff member kept on an edit,
  the expiry's row lock, the service buffers in OpenTimes::busy). The rest are constants or reads by the id of a
  company-scoped booking: 11 reviewed entries added to `tests/Feature/Company/scan-allow.php`; the old
  `Bookings.php::openStaff@BookingStaff` entry removed from `scan-allow-381.php` (that lock moved into the scoped
  page lock).

### Existing tests updated (and why)

- `Bookings412/BookingTestCase.php`: migrates the three 444 migrations.
- `Bookings412/IdentityBookingsTest.php`: the card's key list gains the new keys at the end (the old keys are unchanged).
- `Bookings412/BookingStepsTest.php`, `GenericBookingFlow441Test.php`: the custom-field assertions leave out the new
  system rows (`contact_name`); BookingStepsTest also checks the contact is the chat person.
- `Bookings412/ReminderTest.php`, `Amendment3Test.php`, `PageType424Test.php`: these pending Messenger bookings wait
  more than a day for their reminder, so the page's pending hold is set to none there (the new 24-hour default would
  otherwise cancel them first; the hold itself is tested in Bookings444).
- `CompanyMove/CatalogTest.php`: 217 tables and copy 116 (+ appointment_history).
- `Company/scan-allow.php`, `scan-allow-381.php`: see CompanyScanTest above.

## Files changed

- New: `database/migrations/2026_12_20_444000_add_block_and_hold_to_appointments.php`, `..._444100_add_buffer_to_booking_services.php`,
  `..._444200_create_appointment_history_table.php`; `app/Models/AppointmentHistory.php`; `tests/Feature/Bookings444/*` (12 files);
  `docs/specs/444-booking-desk-core.md`, this result, `docs/specs/444-screens/*.jpg`; `docs/plans/444-booking-desk-core.md`.
- Changed: `app/Models/Appointment.php`, `BookingService.php`; `app/Services/Bookings/Bookings.php`, `OpenTimes.php`,
  `BookingDesk.php`, `BookingView.php`, `BookingSettings.php`, `BookingSetup.php`, `BookingSteps.php` (passes the chat
  person as `contact_name` only), `Reminders.php`, `BookingError.php`; `app/Console/Commands/BookingsRemind.php`;
  `app/Http/Controllers/BookingsController.php`; `routes/web.php` (POST /bookings/blocks);
  `app/Support/CompanyMove/Catalog.php`; `resources/views/bookings/index.blade.php`, `setup.blade.php`, `_style.blade.php`;
  the tests listed above.

## Schema: new columns and table

| What | Why |
| --- | --- |
| `appointments.service_id` nullable (444000) | A blocked time is an appointments row with no service (story 6), so the same lock and unique key protect it. |
| `appointments.hold_until` DATETIME NULL + index `appointments_hold_until_idx` (444000) | When a pending Messenger booking made after this release stops holding its time (story 8). Read every minute by the existing `bookings:remind`, so an indexed column rather than a field row. Older rows keep NULL and are never expired. |
| `booking_services.buffer_min` SMALLINT UNSIGNED default 0 (444100) | The buffer after a service (story 7); a per-service value lives on the service row like `duration_min`. |
| `appointment_history` table (444200): id, appointment_id, at, by_user_id, by_label, action, changes (JSON text), index (appointment_id, id) | Story 9. No existing log table fits (`org_change_logs` is the org chart's; the others are order/item logs). Append-only; added to the company-move catalog (copy, insert only). |

No other column. Kept in existing stores:
- Entry kind = `appointments.source`: messenger, manual (as before), walk_in, phone, block. A block holds its time with
  status `blocked`; Unblock sets it `cancelled` with `slot_hold` NULL.
- `appointment_fields` rows `contact_name` (the chat person of a Messenger booking, story 5) and `request_key` (the
  Add booking form's key, story 2). Both names are reserved: a service custom field cannot use them, and the card's
  custom fields leave them out.
- `page_settings` (provider booking): `breaks`, `closed_dates`, `chairs`, `pending_hold_hours` (default 24).

## What was built

- One checker (`OpenTimes::times`) for Messenger and the desk: closed dates, staff hours (a visit ends by closing),
  breaks, bookings with their service buffer (both ways), blocks, and the page's chair limit. Desk mode
  (`OpenTimes::desk`): 15-minute starts, the duration asked, no minimum notice (never in the past).
- Every write that takes a time locks the page's staff rows first (`FOR UPDATE`), so the reads after it see committed
  rows under REPEATABLE READ and the chair limit holds page-wide; the unique key still backs it.
- `Bookings`: book (walk_in / phone, duration 15 min to 8 h in 15-min steps, request key returns the first booking on
  a retry), edit (same ID; taken -> stays with fresh `options`), setStatus (pending, confirmed, arrived, Completed,
  no-show, set back either way; Cancelled only through Cancel), block / editBlock / unblock, expirePending (200 a run,
  rechecked under a row lock, idempotent, "Not confirmed in time", no message), and a history row for each change.
- Stale form: the card carries `version` (the last history id); a write sent with an older one gets 409
  "This booking changed. Reload to see the latest." A write without `version` (the bot's) is not checked.
- Reminders: the claim also requires `reminder_at <= now`, so a booking moved after it was read is never reminded for
  its old time. `bookings:remind` expires pending holds first, then sends reminders (no new program).
- Desk (`/bookings`): Block time next to + Add booking; card status control, Edit, Cancel, History; block cards with
  Edit block / Unblock; source badge (Walk-in / Phone); "Booked in Messenger by ..." when the contact differs.
  Setup (`/bookings/setup`): Buffer column; Clinic rules section (breaks, closed dates, chair limit, pending hold).

## Screenshots

`docs/specs/444-screens/`: 1 desk with the status control, 2 History, 3 Add booking, 4 Edit, 5 Edit refused with
"That time was just taken" and fresh times, 6 Block time, 7 cancelled booking and a block card, 8 setup Buffer,
9 Clinic rules.

How they were taken: a scratch test (not committed) seeded Luna Dental through the real desk routes (a Messenger
booking for another patient, a walk-in edited, a phone booking, a cancelled one, a block), saved the real rendered
`/bookings` and `/bookings/setup` HTML and the real JSON answers (calendar, day, open times, setup, and the real 409
of an edit to a taken time), and a local static server replayed them in the browser. The pages and data are the
code's own; the dialogs were not submitted to a live database. A full local server was not set up (the app needs
its MySQL schema, company hosts and a sign-in).

## Decisions taken (safest option) and open questions

1. Minimum notice does not apply at the desk (a walk-in is now); past times are never offered. Book-ahead days still apply.
2. A block over an existing booking or block of that staff member is refused ("Move or cancel it first"), never overlapping.
3. Blocks do not take a chair; chairs count visits only (not the buffer).
4. Buffer is per service (booking_services column), checked both ways between bookings; not against breaks or blocks.
5. Pending hold: `hold_until` = booked time + hours even when that is after the visit starts; a booking a staff member
   sets back to Pending gets no new hold. Question: should the hold end at the start time at the latest?
6. A Messenger booking's service and staff are read-only at the desk (story 3); a desk booking can change both.
7. The bot sends no `version`, so its writes are not stale-checked (the bot copy is out of scope).
8. The card's `actions` key is kept exactly as before for the bot; the desk uses the new keys.

## Not done

- Views (446), Messenger reminder states (447), raw data screen (445), the bot copy, deploy: out of scope.
- No server touched. The migrations ran only on the tests' SQLite; `service_id->nullable()->change()` and the new index
  were not run on MySQL here. Before the release, run them once on a copy of the MySQL schema.
