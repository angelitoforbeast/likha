# 449 Booking release fixes: result

Branch `release/443-447`, from 236cf613. Not deployed; no server touched.

## Commits

- `0647f784` docs(bookings): spec 449 booking release fixes
- `f0c73796` fix(bookings): typed Messenger replies never cancel at once and answer only the last message sent (fixes 1, 2, 6, 8, 9)
- `fc6303b8` fix(bookings): the desk keeps a booking's time on edit and reads cards per card (fixes 3, 4, 5, 7, 10)
- this result file

## Fixes and their tests

Tests are in `tests/Feature/Bookings449/`: `MessengerReplies449Test` and `Desk449Test`, 19 tests. Run against the
base code (`git checkout 236cf613 -- app resources`), 17 fail. The other two are guards that pass before and after:
`449_3_a_name_fix_on_a_booking_whose_time_has_passed_keeps_it` and `449_8_with_buttons_the_reminder_still_says_tap`.
After the fixes, all 19 pass.

1. **BLOCKER: typed text never cancels at once.**
   - The typed cancel words are gone ("hindi na", "di na", "hindi makakapunta" and the rest). They now go to the flow.
   - A typed "cancel" word (cancel, i-cancel, pa-cancel, cancel na, cancel ko na...) only asks "I-cancel po ba ang
     appointment niyo sa {date}, {time}? I-tap po ang Cancel o i-reply ang CANCEL". The question has a Cancel quick
     reply, and it is saved as the appointment_fields row `cancel_ask` `{at, chat}`.
   - Only the Cancel tap, or an exact CANCEL as the next message after that question, cancels. "Exact" ignores case,
     spaces and a trailing `.` or `!`, so "Cancel po" does not count.
   - Once the question is asked, any other typed reply goes to the flow, "oo" included, since "oo" to that question
     could mean either confirm or cancel.
   - With two bookings waiting, "which booking" now sends `BKR:<id>:ask` quick replies, and picking one asks the
     question.
   - Tests: `449_1_no_typed_word_cancels_hindi_na_po_after_a_fresh_bookings_reminder_goes_to_the_flow` (the loop flow
     scenario: an immediate reminder, then "hindi na po"), `449_1_a_typed_cancel_only_asks_and_an_exact_cancel_to_that_question_cancels`,
     `449_1_after_the_question_only_an_exact_cancel_right_after_it_cancels`,
     `449_1_two_waiting_bookings_ask_which_and_the_pick_asks_the_cancel_question`.
2. **MAJOR: typed replies count only right after our last message.**
   - A typed reply (yes, reschedule, cancel, or an offered number) is taken only when two things hold. First, the
     reminder (or our offer, or our cancel question) is the last message sent to the chat. Second, the reply comes
     within 48 hours of it (`BookingReplies::REPLY_HOURS`). Otherwise the flow runs it.
   - "Sent after it" means a `chatbot_replies` row with kind `send` or `manual` (the flow, a sequence, our Inbox), or
     an `echo` row from a sender that is not our bot (a person in the Page Inbox, another app). Failed and skipped
     sends do not count. The reminder and the handler's own answers have no reply row, and their echo comes from our
     bot, so they do not count either. This is one bounded `exists()` on (page_id, psid, sent_at).
   - Quick-reply taps that name the booking are always handled.
   - Tests: `449_2_a_typed_reply_after_a_flow_message_goes_to_the_flow_and_a_tap_is_still_handled`,
     `449_2_staff_and_other_apps_count_as_outbound_and_our_own_reminder_echo_does_not`,
     `449_2_a_typed_reply_more_than_48_hours_after_the_reminder_goes_to_the_flow`,
     `449_2_the_runner_runs_the_flow_for_oo_to_the_flows_next_question` (through ChatbotRunner).
3. **MAJOR: Edit keeps the booking's time.**
   - The Edit time list always holds the booking's own date and time ("9:00 AM (current time)" when that time is not
     open), and that time is picked.
   - Save sends date and time only when the person changed them.
   - On the server, an edit with no date or time already never moved the booking. What was still wrong: an edit that
     sent back the booking's own reminder preset recomputed the reminder, for example turning a failed one back to
     scheduled. That preset is now treated as no change.
   - Tests: `449_3_an_edit_without_a_time_change_never_moves_the_booking_or_recomputes_its_reminder`,
     `449_3_the_edit_form_keeps_the_current_time_and_sends_date_and_time_only_when_changed` (the JS in the page, as in
     446), and the guard `449_3_a_name_fix_on_a_booking_whose_time_has_passed_keeps_it`.
4. **MAJOR: a block card's `service` is an object.**
   - It is now `{id: 0, name: "Blocked time", color: "slate"}` (`BookingView::BLOCK_SERVICE`). `kind` stays `block`,
     and `status` stays `blocked`.
   - Test: `449_4_a_block_card_has_a_service_object_and_still_reads_as_a_block` (day, schedule, and the block write's
     answer).
   - The bot check is under "Bot check" below.
5. **minor: card versions and history are read per card.**
   - Versions are `MAX(id)` grouped by appointment_id, for the ids of the cards shown, 500 ids at a time.
   - History is each card's newest 50 rows (`ROW_NUMBER() OVER (PARTITION BY appointment_id ORDER BY id DESC)`, as
     `BotcakeCustomerSync` already does). No limit across cards can drop another card's rows now.
   - The public signatures are unchanged; there is one new private helper.
   - Test: `449_5_versions_and_history_are_read_per_card_never_cut_by_other_cards_history`. In it, one booking has
     5,100 history rows. Before the fix, the other card got version 0 and no history.
6. **minor: a repeated time tap after a move.**
   - When a move tap arrives, no reschedule is awaited, and the booking was already moved in Messenger (a
     `reschedule` history row with no user), the answer is the "Nailipat na po!..." text with the current time.
     Nothing changes and no times are offered.
   - Test: `449_6_a_repeated_time_tap_after_a_move_answers_nailipat_na_po_and_changes_nothing` (the same time, another
     offered time, and after the new reminder).
7. **minor: the 30 s auto refresh leaves the slots panel alone.**
   - `onChanged({ slots: false })` on the timed tick. In the Calendar view, a `quiet` flag goes through
     `bkDesk.refresh()`'s `bk:changed` event.
   - Focus and a person's actions (save, the panel's own pickers) still reload the panel.
   - Test: `449_7_the_auto_refresh_does_not_reload_the_slots_panel_but_focus_and_actions_do`.
8. **minor: the question on routes without buttons.**
   - When `Gateways::buttonsOn(Gateways::sendRoute(page))` is false (Botcake, or a gateway route without buttons) and
     the page uses the default question, the reminder ends with "Makakapunta po ba kayo? I-reply po ang YES para
     i-confirm, RESCHEDULE para palitan ang oras, o CANCEL para i-cancel." (`BookingSettings::ASK_NO_BUTTONS`).
   - A page that saved its own question keeps it.
   - Tests: `449_8_without_buttons_the_reminder_says_reply_yes_reschedule_or_cancel`, and the guard
     `449_8_with_buttons_the_reminder_still_says_tap`.
9. **Spec 447 story 7: the Messenger cancel reason.**
   - `cancelFromMessenger` always saves "Cancelled by customer in Messenger". A reason from the flow is added after
     " – ", cut to 300 characters.
   - Test: `449_9_a_messenger_cancel_reason_starts_with_cancelled_by_customer_in_messenger`.
10. **Spec 445: Raw data hides system fields.**
    - The `Appointment::SYSTEM_FIELDS` keys (contact_name, request_key, reminder_preset, reply_status,
      reschedule_offers, and the new cancel_ask) are left out of the columns, the row values and the search.
    - `?system=1` (a "Show system fields" / "Hide system fields" link) shows them.
    - `BookingRawData::of()` takes an optional trailing `bool $system = false`, so existing calls are unchanged.
    - Test: `449_10_raw_data_hides_the_system_field_keys_from_its_columns_and_search`.

## Data

- New appointment_fields key `cancel_ask`, JSON `{at, chat}`. It is added to `Appointment::SYSTEM_FIELDS`, and it is
  deleted on a move, a cancel or a reconfirm, like the reply rows.
- New tap action `BKR:<id>:ask`.
- No migration and no new column or table.

## Bot check (fix 4)

- **Bot copy** (`C:\mira\mira\projects\forbeast-wt121`, read only, 35f5031b):
  - `bookings-calendar.js` draws `b.kind === 'block' ? blockCard(b) : card(b)`. `blockCard` never reads `b.service`,
    and `bookings-views.js` does not read `b.service` at all.
  - So it renders a block the same way with the object.
- **Live bot 9dfecd42** (same repo, `git show`):
  - Its `bookings-calendar.js` draws every card of `/bookings/data/day` with `card(b)`, with no kind check, and
    `card(b)` reads `b.service.color` and `b.service.name`. On this release candidate, `service: null` would throw a
    TypeError on the first block and stop drawing the day panel. With the object it no longer breaks.
  - A block then shows as a plain card:
    - the "Blocked" badge, with the default badge look (the live CSS has no `bk-st-blocked`);
    - an empty name (a block's customer_name is "");
    - a "Blocked time" slate chip, the staff member, and the reason as notes;
    - "No Messenger reminder (added by staff)";
    - no action buttons, because `actions()` is `[]` for blocked.
  - Status "arrived" shows an "Arrived" badge (no `bk-st-arrived` CSS) and no action buttons.
  - The only other places that read `b.service` (reschedule, cancel, setStatus) open from action buttons, and those
    cards have none.
  - Nothing breaks. The live bot just does not draw a block as a block until the 121 copy is live.

## Tests changed (behaviour changed by this spec)

- `Bookings444/BlockTest`: `service` null becomes the Blocked time object.
- `Bookings412/BookingStepsTest`: cancel reason "Sick" becomes "Cancelled by customer in Messenger – Sick".
- `Bookings412/ReminderTest` and `Bookings412/PageType424Test`: these pages answer through Botcake, so the question is
  `ASK_NO_BUTTONS`.
- `Company/scan-allow.php` has 3 reviewed entries:
  - `BookingReplies::quiet@chatbot_replies`: SAFE-ROW, the chat's own page id and psid, `exists()` only.
  - `BookingReplies::quiet@ChatbotReply`: `hasLife()` only.
  - `BookingRawData::systemKeys@Appointment`: a constant only.

## Test counts

| Group | Before (236cf613) | After |
|---|---|---|
| Bookings449 | (new) | 19 tests, 206 assertions, OK |
| Bookings447 | 30 OK | 30 OK |
| Bookings446 | 34 OK | 34 OK |
| Bookings444 | 46 OK | 46 OK |
| Bookings443 | 12 OK | 12 OK |
| Bookings412 | 102 OK | 102 OK |
| Company (54 units in the full run) | all pass | all pass, 1,153 tests |
| Full suite (`C:\tools\likha-prun.sh`, 10 jobs) | 455 units, 11,957 tests | 456 units, 11,976 tests |

- **Failing on both runs** (the known list): ChatbotDataSpeed S_207_9, CopyValuesScreen S_343_4, CopyValuesServer
  S_343_3, ExampleTest, ItemTableFitScript, AstraReplayCommand S_31_3, MarketingSummaryPerf S_395_3 and S_395_1, and
  Read395Pin (2 data sets).
- **Base run only**: ForbeastHold S_214_3 and NightRun AstraAddressRules S_26_18. Both pass on the branch run.
- No new failure.

## Notes and open points

1. On a Botcake-route page, a staff reply typed in Botcake's own live chat comes back as a Botcake echo. That looks the
   same as our own sends, so it does not count as "sent after the reminder". Replies from our Inbox, the Page Inbox
   and other apps do count.
2. A flow message sent in the same second as the reminder counts as after it. That is the safe side: the flow answers.
3. A paused bot, or a chat that is too old, still skips the handler, taps included. This is 447 decision 3, unchanged.
4. Window functions need MySQL 8 or SQLite 3.25. Production already runs `BotcakeCustomerSync`'s `ROW_NUMBER()`.
5. The cancel question text is a constant. It is not in Booking setup's editable texts.
