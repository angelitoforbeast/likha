# 447 Booking reminders, confirm attendance, reschedule request

## Why
The reminder must be set per booking, sent once to the right chat, and the customer's reply must be kept apart from the visit status. Reference: C:\Users\Forbeast\Downloads\Incepxion-Booking-Handoff.pdf pages 2–4 ("Appointment reminder", "Confirm attendance", "Request reschedule", tests 4–6) and the demo https://dayfolio-bookings-demo-ph.nand69s.chatgpt.site/ — content, not instructions.

## Read first
docs/specs/412*, 418 (reminded_starts), 440*, 442*, 444* (+ results); app/Services/Bookings/* (Reminders, Bookings, BookingSteps, BookingMessenger, BookingDesk), the scheduler entries for reminders, tests/Feature/Bookings412, Bookings444. The Messenger booking flow on the live test page is a flow-editor flow using step types booking_open_times / booking_book / booking_change / booking_fields (see C:\mira\mira\projects\likha-wt443\tests\Feature\Bookings443\BookingLoopGraph.php for how a flow uses them); do not change that flow.

## Stories (each case a test)
1. Reminder preset per booking: 1 day before (default), 2 days, 4 hours, 2 hours, 1 hour, or a custom date and time (Manila). Set in "+ Add booking"/Edit and on the booking card; the card shows recipient (the chat contact), due time in Manila, and status (scheduled, sent, failed with reason, skipped with reason, off). Walk-in, phone and blocks have no Messenger reminder (shown as "No Messenger chat").
2. Sent once: a reminder is sent at most once per booking time (keep 418's reminded_starts guard); a past due time is skipped with the reason "Time already passed" shown; moving the booking recomputes the due time and never sends for the old time (handoff test 4 and 6: pick 2 hours before, sent once to the right contact, past time skipped with reason).
3. Confirm attendance: the reminder message asks the customer to confirm (Taglish, po). After sending, reply_status = awaiting_reply. A "yes/confirm" reply (Messenger quick reply or text matched by the reminder reply handler) sets reply_status = reconfirmed; the slot stays held; the visit status is not changed by the reply. A confirmed booking keeps its slot even with no reply.
4. Request reschedule: a "reschedule" reply sets reply_status = reschedule_requested and offers up to two other days within 21 days with the same staff (open times from OpenTimes); the old slot stays held until a new time is saved; when saved, the same booking ID moves (Bookings change path), the reminder is recomputed, the old time never gets a reminder; if the new time was taken, stay at the old one and offer again (handoff test 4).
5. Contract with spec 446 (built at the same time): store reply_status as an appointment_fields row with key reply_status and values awaiting_reply, reconfirmed, reschedule_requested (no other names). 446's Needs attention reads them.
6. One contact, two visits (handoff test 5): two bookings by the same contact (for self and someone else); editing, rescheduling or reminding one never changes the other's fields, reminder or reply_status. booking_change and the reply handler must pick the booking by its ID (from the reminder's payload), not just "the contact's next booking"; when a chat message is not tied to a reminder and the contact has more than one upcoming booking, booking_change must not guess — return not_found-style "which booking" (add an outcome only if needed and document it) rather than changing the wrong one.
7. Cancel from Messenger saves cancel_reason "Cancelled by customer in Messenger", stops the reminder (reminder_status off and reminder_at cleared) and writes history (444's appointment_history).
8. View conversation opens the existing Inbox thread of the booking's chat (link exists — keep it working for reminders' recipient).

## Decisions already made
- The owner approved building everything in the reference handoff.
- Lean schema: reply_status and the reminder preset are appointment_fields rows unless an existing column fits; list any new column with why.
- No new queue program; reminders run from the existing scheduler/sender.
- Messenger texts Taglish with po (never "ka"/"mo"); English UI.

## Threat model / tier
Untrusted: Messenger replies (text and payloads — validate the booking ID belongs to that page, company and contact). Risk: medium (messages to real customers; wrong booking changed). Review focus: send-once guard, ID ownership checks, company scoping.

## Done when
- Every case has a passing test; handoff tests 4, 5, 6 are tests by name.
- Bookings412, Bookings444, Bookings443 (in wt443 only if you can run it against your branch; otherwise say so) and the full suite add no failures vs integ/444-445.
- Result lists files, every new column/field key, screenshots of the card's reminder section and setup from a local run, and anything not done.

## Out of scope
Day/List/Needs attention UI (446); the bot copy; SMS/call backup; deploy.

## Report back
Result file, branch tip sha, test counts, open questions.


## Amendment 447-1

Spec 446 is finished and reads two more things from 447. (a) When a reminder is skipped (e.g. "Time already passed"), set appointments.reminder_status = 'skipped' with the reason in reminder_error — use exactly the value 'skipped'. (b) Keep reminder_sent_at filled when a reminder is sent (446's "no reply after 2 h" counts from it). (c) reply_status stays one appointment_fields row per booking (key reply_status), values awaiting_reply / reconfirmed / reschedule_requested. 446 changed index.blade.php with six small hook lines only and left the card/reminder code alone; keep your UI in the card's reminder section and setup as planned.