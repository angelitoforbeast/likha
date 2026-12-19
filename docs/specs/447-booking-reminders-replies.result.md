# 447 Booking reminders, confirm attendance and reschedule request: result

Branch `feat/447-booking-reminders-replies`, from `3bfea73a` (integ/444-445). Not deployed; no server touched.

## What it does

- **Preset per booking.** A reminder can be 1 day, 2 days, 4 hours, 2 hours or 1 hour before, or a custom date and
  time (Manila). You set it on the card (Edit reminder) or in Edit booking. A booking with no preset follows the page's
  reminder from Booking setup, which is 1 day before by default; 4 hours was added to the page choices too.
- **The card's reminder section.** It shows:
  - the recipient (the chat contact, or the patient when nobody else booked);
  - the preset;
  - the due time, or the sent time, in Manila;
  - the status: Scheduled, Sending, Sent, Failed with its reason, Skipped with its reason, or Off;
  - the customer's reply: Awaiting reply, Reconfirmed or Reschedule requested.

  Walk-in, phone and block cards show "No Messenger chat". Add booking says a walk-in or phone booking gets no
  Messenger reminder.
- **Send once.** 418's `reminded_starts` is kept. A preset whose time has already passed is skipped with "Time
  already passed". A reminder still due when its booking time has passed is also skipped with that reason (it used to
  be failed). A move recomputes the due time, and the old time never gets a reminder.
- **Confirm attendance.** After the reminder, the message asks in Taglish (with po) whether the customer can come. It
  has three quick replies: Confirm, Reschedule and Cancel. Once sent, `reply_status` = `awaiting_reply`.
  - A Confirm tap, or a typed yes / oo / opo / confirm / sige..., sets `reconfirmed`. The slot stays held, the visit
    status does not change, and a pending hold ends.
  - A confirmed booking keeps its slot even with no reply.
- **Reschedule request.** It sets `reschedule_requested` and offers times on up to two other days within 21 days, with
  the same staff member. OpenTimes picks them under Messenger rules; on each day you get the first morning time, the
  first from noon and the first from 3 PM. They are sent as numbered lines plus one quick reply per time.
  - The customer taps a time or types its number. The same booking ID moves through `Bookings::reschedule` and its
    reminder is recomputed.
  - If the time was taken meanwhile, the booking stays where it was and new times are offered.
  - Only an offered time is ever taken.
  - With no open time, the customer is told so, and the request stays for the desk.
- **Cancel from Messenger.** This is the reminder's Cancel, or the flow's "Booking: change" cancel. It saves
  `cancel_reason` as "Cancelled by customer in Messenger" (or the step's own reason). It also sets `reminder_status`
  off, clears `reminder_at`, drops the reply rows and writes 444 history by Messenger.
- **One contact, two visits.** Every reminder payload carries the booking ID, and the handler acts only on that
  booking.
  - A typed reply while two bookings are waiting asks "Para po saan ang sagot ninyo?" and gives one quick reply per
    booking. Nothing is changed.
  - "Booking: change" with "next upcoming" no longer guesses when the customer has more than one upcoming booking. It
    returns `not_found` with "This customer has 2 upcoming bookings on this page; which booking? Use "By booking number"
    with one of: #1 (...), #2 (...)." A reminder tap naming one of them picks that one.
- **View conversation** still opens the existing Inbox thread (unchanged and tested).
- **Ownership (threat model).** A tap is acted on only when its booking ID belongs to the chat's own page, company and
  customer (psid), is still active and has not started.
  - Anything else (another customer, another page, another company, a cancelled booking, a broken payload) gets one
    plain line: "hindi na po aktibo ang booking na iyan". That line reveals nothing about any booking.
  - Non-BKR taps go to the flow as before. Typed text is matched only when it is short, and only as the customer's
    first message after the reminder (or, for a number, after the offer).
- **Runner.** ChatbotRunner hands each chat to the reply handler before the flow. It skips this when a person answers
  the chat (bot paused) or the chat is too old. A handled chat does not run the flow, and an error in the handler lets
  the flow run as before. The flow-editor graph is not changed.
- **Booking setup.** A new "Messenger replies" section holds the question after the reminder and six answer texts. They
  are Taglish with po and can be edited; `{options}` is allowed only in the answers.

## Data (no migration)

| Where | Key / value | Meaning |
|---|---|---|
| appointment_fields | `reminder_preset` | `1d`, `2d`, `4h`, `2h`, `1h`, `custom`. No row = the page's reminder |
| appointment_fields | `reply_status` | `awaiting_reply`, `reconfirmed`, `reschedule_requested` only (the contract with 446). Deleted when the booking moves or is cancelled |
| appointment_fields | `reschedule_offers` | JSON `{at, chat, times: ["Y-m-d H:i", ...]}`: the times offered and the chat that asked. Deleted on reconfirm, move or cancel |
| appointments.reminder_status | new value `skipped` | Fits the VARCHAR(12). The reason is in `reminder_error` ("Time already passed", or "The custom time is not before the booking. Pick a new one.") |
| appointments.reminder_at | custom time | The custom preset's time lives in the existing column |
| page_settings (provider booking) | `reminder_ask_text`, `reply_confirm_text`, `reply_offer_text`, `reply_taken_text`, `reply_none_text`, `reply_moved_text`, `reply_cancel_text` | Taglish defaults; editable in Booking setup and the Page settings grid |
| history (444) | action `reply` ("Messenger reply"), field `reply_status` ("Reply") | By Messenger |

The quick reply payloads are `BKR:<booking id>:yes|resched|cancel` and `BKR:<booking id>:move:<YmdHi>`. The handler
writes one `booking_reply` row in chatbot_events for each answer (the result, the send status and the booking ID).

The default reminder text is now Taglish: "Hi! Paalala lang po: {name} – {service} kay {staff} sa {date} at {time}
(Manila time)." A page that saved its own text keeps it. `{contact}` is a new placeholder.

## Files

- New:
  - `app/Services/Bookings/BookingReplies.php`
  - `resources/views/bookings/_reminder.blade.php`
  - `resources/views/bookings/_reminder_style.blade.php`
  - `tests/Feature/Bookings447/*` (9 files)
  - `docs/plans/447-booking-reminders-replies.md`
  - `docs/specs/447-screens/*.png`
- Changed:
  - `app/Models/Appointment.php`
  - `app/Services/Bookings/{Bookings, Reminders, BookingSettings, BookingMessenger, BookingView, BookingDesk, BookingSteps}.php`
  - `app/Services/Chatbot/ChatbotRunner.php`
  - `resources/views/bookings/index.blade.php`
  - `resources/views/bookings/setup.blade.php`
- UI hooks in `index.blade.php` are kept small:
  - the card's reminder block is now one `reminderBox(b)` line;
  - one line on block cards;
  - the old `editReminder` is replaced by `@include('bookings._reminder')`;
  - a preset picker in Edit booking;
  - a hint in Add booking;
  - the style include.

  No Day/List/Needs-attention code was touched.
- Scan allow lists: `tests/Feature/Company/scan-allow.php` (5 reviewed 447 entries) and `scan-allow-381.php` (2 moved entries removed).
- Old tests changed (the reminder message now ends with the question to confirm):
  - `Bookings412/ReminderTest` exact text;
  - `Bookings412/PageType424Test` exact text;
  - `Bookings412/BookingTestCase`: the fake messenger also records quick replies and the send type. The `$sent`
    shape is unchanged.

## Tests

- **Bookings447: 30 tests, 423 assertions, all pass.**
  - Handoff tests by name:
    - `test_447_handoff_4_a_picked_time_moves_the_same_booking_and_its_reminder_never_the_old_time`
    - `test_447_handoff_4_a_time_taken_meanwhile_stays_at_the_old_one_and_offers_again`
    - `test_447_handoff_4_a_moved_booking_gets_its_reminder_again_and_never_one_for_the_old_time`
    - `test_447_handoff_5_one_contact_two_visits_never_changes_the_other`
    - `test_447_handoff_6_two_hours_before_is_sent_once_to_the_right_contact_and_a_past_time_is_skipped_with_the_reason`
  - Amendment 447-1 has its own file, `Amendment4471Test`:
    - an exact `skipped` with "Time already passed";
    - `reminder_sent_at` is kept after the send and after replies;
    - there is one `reply_status` row going awaiting_reply, then reschedule_requested, then reconfirmed.
- **Bookings412: 102 tests, Bookings444: 46 tests, all pass.** Two exact-text assertions were updated (listed under
  Files).
- **Bookings443** is not on main. Its two test files from `feat/443-booking-loop-flow` (268302c0) were copied in
  temporarily, run, and removed (they are not committed).
  - Result: 12 tests, 10 pass, 2 fail. Both failures are the extra `contact_name` field row (expected
    `['preferred_branch' => ...]` / `['concern' => ...]` only). That row is written by 444 (`Bookings::book`,
    already on the integ/444-445 base); 447 does not touch it.
  - So these two fail on integ/444-445 as well. 443 needs its expectations updated when it is rebased onto 444.
  - The 443 `booking_change` cancel and reschedule cases (a single upcoming booking) pass.
- **Full suite** (`C:\tools\likha-prun.sh`, 8 workers). Base integ/444-445: 452 units, 11,881 tests. Branch: 453
  units, 11,909 tests.
  - Failing on both: ChatbotDataSpeed S_207_9, CopyValuesScreen S_343_4, CopyValuesServer S_343_3, ExampleTest,
    ItemTableFitScript, AstraReplayCommand S_31_3, MarketingSummaryPerf (S_395_3, S_395_1), Read395Pin (2 data sets).
  - Branch-only in that run, now handled:
    - CompanyScan "no new unfiltered read". 447's new reads were added to `scan-allow.php` with reviewed reasons
      (the chat's own page/psid; the service and staff of an already scoped booking; constant-only references). The
      two `Reminders::one` entries, whose code moved to `Reminders::values`, were removed from
      `scan-allow-381.php`. Company tests pass.
    - GatewaySendStalls S_383_A_4 (a 50 ms timing test). It passes when run alone (14/14).
    - PageSettings4214Script 421_4_5 (the known timing flake).
  - Base-only: AccessReport (passed on the branch).

## Screenshots

These are in `docs/specs/447-screens/`:
1. The day with reminder cards.
2. Every card state on Thursday:
   - Sent + Reschedule requested;
   - Scheduled 2 hours before, with the contact as recipient for another patient;
   - a walk-in with No Messenger chat;
   - Sent + Reconfirmed;
   - a Custom time.
3. Skipped, "Time already passed".
4. Edit reminder with its presets.
5. Edit reminder, custom date and time.
6. Edit booking with its Reminder picker.
7. Booking setup's Messenger replies.

How they were made: this is the 444 method.
- A scratch test (not committed) seeded Luna Dental through the real routes and the real reminder/reply code, then
  saved the real `/bookings` and `/bookings/setup` HTML and the JSON answers.
- Headless Chrome replayed them from files, with other hosts blocked.
- The dialogs were opened by clicking the real buttons, and nothing was submitted.

## Decisions taken (safest option) and open questions

1. **412-3(b) versus "Time already passed".** A booking with no preset still follows the page reminder: when booked
   inside the lead it is reminded at once, as 412-3(b) says. An explicitly picked preset whose time has passed is
   skipped with "Time already passed" and never sent late. Should the page default also skip, instead of sending at
   once?
2. **Botcake sends no quick replies.** On the Botcake route, the reminder and the offers still list the choices as
   text, and the customer types YES / RESCHEDULE / CANCEL or a number. "Which booking" is answerable only by quick
   reply, so on Botcake a customer with two waiting bookings cannot pick by typing; staff answer in the Inbox.
3. **Bot paused or the chat too old.** The reply handler does not run when a person is answering the chat (bot paused)
   or the chat is too old. A reply then waits for staff, as other chats do.
4. **Reconfirm on a pending booking** clears its pending hold, so it is not expired. Its status stays Pending
   confirmation; staff still confirm it.
5. **Offers** skip the booking's own day and count days from today. Each day offers at most 3 times (morning, from
   noon, from 3 PM). This gives at most 6 options, which keeps them under Messenger's quick reply limit.
6. **The default reminder text changed to Taglish.** Pages that saved their own text keep it, and the question to
   confirm is appended to every reminder.
7. **Not in this spec:** the bot copy of this screen, SMS/call backup, and Day/List/Needs-attention (446).

## Amendment 447-1 (saved in the spec)

- (a) A skipped reminder stores exactly `skipped` in `appointments.reminder_status`, with its reason in
  `reminder_error`.
- (b) `reminder_sent_at` is set when the reminder is sent. Nothing clears it (not a reply, not a move).
- (c) `reply_status` is one appointment_fields row per booking, with the three values only.

The UI stays in the card's reminder section and setup. Tested in `Amendment4471Test`.

## Not done

- Nothing in scope is left open. The bot copy, SMS/call backup, the 446 views and deploy are out of scope.
- Merging with 446: a dry run (`git merge-tree`) of this branch with `feat/446-booking-desk-views` at 5649b61c
  reports no conflicts. The merged tree's tests were not run.
