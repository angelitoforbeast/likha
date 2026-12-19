# Result 443: booking loop flow

## Live state
- The flow is published as flow-editor flow 1000010036 on the Tech Flask Ph page, version 6.
- The reply step runs on gpt-4.1-mini; the other AI steps stay on gpt-4o-mini.
- A real-AI dry-run harness (the live AI steps, no message sent) passed its 6 scripts twice.
- The flow itself is data in `chatbot_flows`, not app code: this release ships only its tests.

## Tests
- `tests/Feature/Bookings443/BookingLoop443Test.php` and `BookingLoopGraph.php` (the builder): 12 tests.
- The tests read `flow.json` and `create.php` from `BOOKING_LOOP_DIR` (default: the build session's scratch folder).
  Without those files the group cannot run.
- Release 443-447: two assertions on the saved custom fields (the custom-fields-per-turn case and the live-replay case)
  now leave out the system field rows (`Appointment::SYSTEM_FIELDS`), because spec 444 stores the chat person as a
  `contact_name` row on every Messenger booking; both cases also check that `contact_name` is the chat person. The flow
  is unchanged and still passes the editor's publish check.

## Not done
- No page default link; no bot copy.
