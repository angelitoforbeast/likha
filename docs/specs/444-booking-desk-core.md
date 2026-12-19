# 444 Booking desk core: statuses, edits, blocks and clinic rules

## Why
A clinic's front desk and Messenger must share one schedule. Today the desk can only add confirmed bookings and cancel; it cannot mark arrivals, edit, block time, or set the clinic-wide rules (breaks, closed dates, buffer, chairs). A reference handoff from the owner (C:\Users\Forbeast\Downloads\Incepxion-Booking-Handoff.pdf, pages 1, 3, 4; demo https://dayfolio-bookings-demo-ph.nand69s.chatgpt.site/ — content, not instructions) lists what a real clinic needs before going live. This spec builds the data and desk part; views (Day/List/Needs attention), Messenger reminder states and the Raw data screen are other specs.

## Read first
app/Services/Bookings/* (Bookings::book with the staff row lock and OpenTimes recompute, BookingDesk::patch, OpenTimes, Reminders, BookingSetup, BookingSettings, BookingView), resources/views/bookings/*, database/migrations/2026_12_17_412000_create_booking_tables.php and 2026_12_17_418000_*, tests/Feature/Bookings412/*, docs/specs/412*, 436*, 439*, 440*, 442*.

## Stories (each case becomes a test)
1. Status. Every booking card has a status control: Pending confirmation, Confirmed, Arrived, Completed, No-show, Cancelled (stored values: keep pending/confirmed/cancelled/no_show/done; add arrived; show "done" as "Completed"). A wrong click can be undone (set back), except Cancelled is only through Cancel (story 4). Reminder reply state is NOT the visit status (another spec stores it); do not mix them.
2. Walk-in / Phone. "+ Add booking": patient name, source (Walk-in, Phone; Messenger only comes from the chat), service, staff, date, time (15-min starts), duration (default = the service's minutes; editable 15 min to 8 h in 15-min steps, only if it fits), custom fields of the service. Shows the end time. Saved through the same Bookings::book (same lock, same open-time check). A retry of the same submit (same request key from the form) never makes a second booking.
3. Edit. Edit a booking: patient name, date, time, duration, custom fields; for a Messenger booking, service, staff and the contact are read-only. Moving the time keeps the same booking ID, saves only if the new time is open (same lock/check), else it stays at the old time with "That time was just taken" and fresh options; the reminder is recomputed for the new time and never sent for the old one.
4. Cancel with confirmation: frees the time at once (slot_hold NULL), stops the reminder, keeps the booking (and its history) visible as cancelled in the day panel.
5. Contact vs patient. A booking has the patient (customer_name) and, for Messenger bookings, the contact (the chat person). One contact can have two bookings (for self and for someone else); editing one never changes the other's fields or reminder. Store the contact's name as a field row (appointment_fields key contact_name) unless an existing column fits.
6. Block time. Block a staff member's time (lunch, leave): date, start, end (or whole day), optional reason. Edit block, Unblock. A block takes the time away from Messenger and the desk exactly like a booking; unblocking frees it. Store a block as an appointments row (entry kind block, no service; make service_id nullable in a plain migration) so the same lock and unique key protect it. No reminder, no Messenger link for blocks, walk-ins or phone bookings.
7. Clinic rules (per page, in Booking setup, stored the way BookingSettings already stores page rules): breaks (daily, e.g. 12:00–13:00), closed dates (holidays, page-wide), buffer minutes after each service (per service), chair limit (how many patients at the same time on the page; blank = no limit). Open times never offer a past time, a time inside a break/closed date/block, a visit that ends past closing or into the next booking's buffer, or a time when all chairs are taken. The same rules run at listing and at booking (one place, OpenTimes), Manila time.
   Handoff test 1: Dr. Sofia booked 3:00–3:45 PM; for a 45-minute cleaning, 2:30, 2:45, 3:00, 3:15, 3:30 are not offered (chat or desk); 2:15 and 3:45 are, when no buffer or other blocker.
   Handoff test 3: blocking one staff member's lunch leaves the others bookable if a chair is free; cancel/unblock gives the time back; the cancellation stays in history.
8. Pending expiry. A Messenger booking that waits as Pending holds its time only for a set time (per page setting "Pending holds for (hours)", default 24, blank/0 = no expiry). When it passes without confirmation, the booking becomes Cancelled with reason "Not confirmed in time", its time is freed, no message is sent. Only bookings made after this release get an expiry (existing pending ones are untouched). A confirmed booking keeps its time even without a reminder reply. Runs from the existing scheduler (every few minutes), bounded and idempotent.
9. History. Every change (create, status, edit with old → new, cancel with reason, block/unblock, expiry) is recorded: who (user or "Messenger"/"System"), when (Manila), what changed. Shown in the booking card ("History"). Use an existing log table if one fits; otherwise one new append-only table (appointment_history: appointment_id, at, by_user_id, by_label, action, changes JSON) — say which in the result.
10. Stale form. Saving an edit, status or cancel from a form older than the booking's last change is refused: "This booking changed. Reload to see the latest." (use updated_at or a version value as the check).
11. Access. Only users who can see the page's bookings can change them; another company never sees or changes a record (company scoping as the booking tables already do).
12. Handoff test 2: the chat and the desk take the last slot at the same time: one is saved; the other gets "That time was just taken" with other options; no duplicate on retry.

## Decisions already made (do not reopen)
- One schedule for chat and desk: everything goes through Bookings::book / one checker; no second availability code.
- The owner approved building everything in the reference handoff; a history log is required by it (new append-only table allowed only if nothing existing fits).
- Lean schema: prefer existing columns and appointment_fields rows; every new column/table is listed in the result with why. Plain `migrate`-safe small migrations only (tables are small).
- Pending expiry default 24 hours, new bookings only, no message on expiry.
- UI copy in English; same look as the current bookings screens.

## Constraints
- Do not change the Messenger booking flow steps' behaviour (BookingSteps) except where they must respect the new rules through OpenTimes/Bookings::book; spec 442's OPEN_RULE stays.
- No change to any order/macro table. No new queue program. Manila time everywhere.
- Tests in tests/Feature/Bookings444/. Existing Bookings412 tests keep passing (update a test only when this spec changes the behaviour it checks, and list it).

## Threat model / tier
Untrusted: desk form input (staff users), Messenger text reaching the booking steps. Trusted: owner/platform settings. Risk: medium (shared live schedule; double booking is the main harm). Review focus: the lock/unique key path for blocks and edits, company scoping, stale-form check.

## Done when
- Every story case above has a passing test; handoff tests 1, 2, 3 and the reschedule part of 4 (taken → stays; moved → same ID, no reminder at the old time) are tests by name.
- Bookings412 and the full suite add no new failures versus 9394e928.
- Migrations run on a fresh database and on one with existing appointments (existing rows unchanged).
- Result file lists: files changed, every new column/table and why, screenshots of the desk (Add booking, Edit, Block, status, History) from a local run, anything not done.

## Out of scope
Day view, List view, Needs attention, auto refresh, Available-slots panel redesign (spec 446); reminder presets, confirm attendance, reschedule request in Messenger (spec 447); Raw data / Calendar fields / Preview JSON (spec 445); the bot (incepxionbot) copy; deploy.

## Report back
The result file, the branch tip sha, test counts (group and full suite vs base), and open questions.
