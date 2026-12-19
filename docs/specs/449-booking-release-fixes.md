# 449 Booking release fixes (443-447 release candidate)

## Why
The review of the 443-447 release candidate (f91ed4ac) found one blocker, three majors and six minors. They are fixed
here before production, on `release/443-447` (base 236cf613).

## Fixes (each with a test that fails before and passes after)
1. BLOCKER. Typed text never cancels at once. The typed cancel words ("hindi na", "di na", "hindi makakapunta"...) are
   gone. A typed "cancel" / "i-cancel" only asks "I-cancel po ba ang appointment niyo sa <day, time>? I-tap po ang Cancel
   o i-reply ang CANCEL". The booking is cancelled only by the Cancel tap, or by an exact CANCEL reply to that question.
   Scenario: the loop flow asks "May iba pa po ba?" right after a fresh booking's immediate reminder, and the customer's
   "hindi na po" cancelled the booking.
2. MAJOR. The reminder reply hook takes a typed reply only when the reminder is the last outbound message to that chat
   (no bot, flow or staff message after it) and the reply comes within 48 h. Otherwise the message goes to the flow.
   Quick-reply taps that name the booking are always handled. Scenario: "oo" to the flow's next question got
   "Confirmed na po...".
3. MAJOR. Edit always includes and selects the booking's current date and time, even when that time is not open. Save
   sends date and time only when the user changed them. On the server, an edit without a time change never moves the
   booking or recomputes the reminder. Scenario: fixing a name on a 9:00 booking at 10:00 moved it to 10:15.
4. MAJOR. A block card's `service` is an object, not null: `{id: 0, name: "Blocked time", color: "slate"}` (`kind` and
   the status still say it is a block). Check the bot copy (read only) still renders it, and that the live bot would not
   break on the status values "blocked" / "arrived" in /bookings/data/day.
5. minor. Card versions come from max(id) per appointment_id for the cards shown (bounded by those ids). The history is
   read per card, never under a global limit that drops the newest rows.
6. minor. A repeated tap on a time after a successful move answers "Nailipat na po..." and changes nothing.
7. minor. The 30 s auto refresh does not reload the Available slots panel (only a user action or focus does).
8. minor. On routes without buttons (Botcake), the reminder's question says "I-reply po ang YES para i-confirm,
   RESCHEDULE para palitan ang oras, o CANCEL para i-cancel" instead of "I-tap po".
9. Spec 447 story 7: a Messenger cancel always saves a cancel_reason that starts with "Cancelled by customer in
   Messenger"; a reason given by the flow follows after " – ".
10. Spec 445: Raw data hides the system field keys (Appointment::SYSTEM_FIELDS: contact_name, request_key,
    reminder_preset, reply_status, reschedule_offers, and any new one) from its columns and search by default.

## Constraints
- Keep the public methods and signatures of BookingView, BookingDeskViews and BookingRawData (another branch adds bot
  API routes on 236cf613). Optional trailing parameters only.
- No migration; lean schema (appointment_fields rows for any new booking state, listed in the result).
- Messenger texts Taglish with po; English UI.

## Done when
- Each fix has its test (fails on 236cf613, passes after).
- Bookings412, 443, 444, 446, 447, the Company folder and the full suite add no failures against 236cf613.
- The result file lists the commits, each fix with its test, the bot check for fix 4 and the test counts.
