# Plan 447: booking reminders, confirm attendance, reschedule request

Base: integ/444-445 (3bfea73a). Branch feat/447-booking-reminders-replies. No migration planned: every new value is an
`appointment_fields` row or a `page_settings` row (provider booking).

## Data
- `appointment_fields.reminder_preset`: `1d`, `2d`, `4h`, `2h`, `1h`, `custom`. No row = the page's default reminder
  (Booking setup "Reminder", 1 day before by default; amendment 412-3 (b) still applies to it: a start nearer than the
  lead is reminded at once). A picked preset whose due time has passed is `skipped` with "Time already passed".
  `custom` keeps its time in the existing `reminder_at` column.
- `appointment_fields.reply_status`: `awaiting_reply` (set when the reminder is sent), `reconfirmed`,
  `reschedule_requested`. Removed when the booking moves (the new time gets its own reminder and question) or is
  cancelled. Contract with 446.
- `appointment_fields.reschedule_offers`: JSON `{at, times[]}` of the times last offered in Messenger (a picked time
  must be one of them).
- `appointments.reminder_status` gains the value `skipped` (fits the existing VARCHAR(12)).
- All three keys join `Appointment::SYSTEM_FIELDS` (never a service's custom field, never shown as one).
- `page_settings` (booking): `reminder_ask_text`, `reply_confirm_text`, `reply_offer_text`, `reply_none_text`,
  `reply_moved_text`, `reply_taken_text`, `reply_cancel_text` (Taglish with po; editable in Booking setup). The default
  `reminder_text` becomes Taglish. Booking setup "Reminder" gains "4 hours before".

## Code
- `Bookings`: `schedule()` reads the preset; `setReminder()` takes a preset (or custom time, or off); `edit()` takes
  `reminder_preset` / `reminder_custom_at`; a move or cancel clears reply_status/offers; `cancelFromMessenger()`
  (reason "Cancelled by customer in Messenger", reminder off, reminder_at NULL, history by Messenger);
  `upcomingOf()` (every upcoming active booking of a contact on a page).
- `Reminders`: the reminder message = reminder text + the confirm question, with quick replies Confirm / Reschedule /
  Cancel whose payloads carry the booking ID (`BKR:<id>:yes|resched|cancel`); after the send, reply_status =
  awaiting_reply; a start already passed is `skipped` "Time already passed" (was failed).
- `BookingMessenger::message()` (text, quick replies, messaging type); `send()` stays for old callers.
- New `BookingReplies` (the reminder reply handler), called by `ChatbotRunner::handle` before the flow for each chat
  (not when the bot is paused or the chat is too old): a `BKR:` tap (ID checked against the chat's page, company and
  psid), or a short text that matches the yes / reschedule / cancel words (or an offered number) when it is the
  customer's first message after the reminder (or the offer) and the contact has exactly one booking waiting for that
  reply; two waiting = a "which booking" question with one quick reply per booking. Consumed chats do not run the flow.
- `BookingSteps::change`: find "next" with more than one upcoming booking and no reminder tap = not_found "which
  booking" (no new exit); cancel = `cancelFromMessenger` (the step's reason, else the default reason).
- `BookingView::reminder`: recipient (contact), due label, preset, presets, reply status, "No Messenger chat".
- UI: `resources/views/bookings/_reminder.blade.php` (card reminder section, Edit reminder dialog, preset field in
  Edit; included inside the index script), small hooks in `index.blade.php`; a "Messenger replies" section in
  `setup.blade.php`.

## Tests (tests/Feature/Bookings447)
Preset per story 1, send-once and skip (handoff test 6), move recompute (handoff test 4), confirm, reschedule offer /
pick / taken (handoff test 4), contract values, one contact two visits (handoff test 5), cancel from Messenger,
view conversation, ownership of payload IDs (other page, other contact, other company), runner integration.
