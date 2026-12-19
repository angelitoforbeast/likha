# 446 Booking front desk views: result

Branch `feat/446-booking-desk-views`, built on `3bfea73a` (integ/444-445). No deploy and no server work.

## What was built

- **Tabs** on /bookings: Calendar | Day | List | Needs attention | Raw data. The 445 Raw data link is now a tab. The page picker, the service filter, Setup, "+ Add booking" and "Block time" stay. The view is kept in the address as `?view=day|list|attention`. The Needs attention tab shows a count badge, and the badge is hidden when the count is 0.
- **Calendar (month)**: the 444 month switch and Today, plus arrow keys on the grid (left/right = day, up/down = week, PgUp/PgDn = month, Home = today). Each day shows its booking count, its first entry (time and patient, in the service color) and "+N more", all under the service filter. Blocks show as a separate "Blocked" marker whatever the filter. The color legend comes from 444. A click on a day opens its schedule. At 900 px or less the screen switches to that day's schedule, and "‹ Back to month" returns to the month.
- **Day**: one column per staff member, holding the active staff plus any inactive staff member who has entries that day, and a "No staff member" column when an entry has no staff. Each column header shows the staff member's hours. Rows are every 15 minutes over the hours of the staff ranges. Bookings and blocks are placed by time and duration, colored by status, and blocks are striped. "Show cancelled" is off by default. Counts are shown apart: "5 bookings", "1 block", "1 cancelled". A click on a card opens the 444 booking card in a dialog with its actions (status, Edit, Cancel, history). Date arrows, Today and a date input change the day.
- **List**: a search box (patient, contact/phone, ID, and every custom field value) plus filters for From/To (93 days at most), staff, service, status and source. Sort is by start time, earliest or latest first, from the dropdown or the column head. A result count with the range, Clear, and a click on a row opens the card. The default range is today to +30 days.
- **Needs attention**: six tiles with counts, each opening its list. The groups are:
  - no reply to the reminder (reply_status `awaiting_reply` and the reminder went out 2 h or more ago);
  - reschedule requested (reply_status `reschedule_requested`);
  - missing required custom fields;
  - conflict (`clash = 1`);
  - reminder failed or skipped;
  - pending past half its hold.
  Each row says why it is listed, for example "Reminder sent Dec 15, 7:30 AM, no reply yet". A click opens the card.
- **Available slots panel** (under Calendar and Day; it follows the selected day): service, staff (any or one) and date. Times are split into Morning (before 12:00) and Afternoon, from OpenTimes. A click on a time opens "+ Add booking" with the service, staff, date and time filled in. On a full or closed day the panel says so and shows the next date with an open time within 31 days, for example "No open times on Fri, Dec 18. Next open date: Mon, Dec 21 (12 open times)."
- **Auto refresh**: the calendar, Day, List and Needs attention (and the slots panel when shown) reload every 30 s while the tab is visible, and at once on focus or when the tab becomes visible. A tick is skipped while the Add/Edit booking form is open or while focus is in the card's actions. A booking made in Messenger therefore appears without a reload. After any change made through the 444 page (its `refresh()`), the open view reloads too.
- **Access**: every new endpoint goes through `BookingDesk::guard`/`page()`, the same check the 444 screen uses (the permission map plus team pages). A page the user cannot see returns 403. A page of another company is never found (404) and returns no rows.

## Files

New:
- `app/Services/Bookings/BookingDeskViews.php`: schedule (Day), list, attention and slots.
- `app/Http/Controllers/BookingDeskViewsController.php`.
- `resources/views/bookings/_tabs.blade.php`, `_views.blade.php` (markup and styles), `_views_script.blade.php` (the views' JS).
- `tests/Feature/Bookings446/*`: Views446TestCase plus 8 test files.
- `docs/specs/446-booking-desk-views.md`, `docs/plans/446-booking-desk-views.md`, this file, and `docs/specs/446-screens/*.jpg`.

Changed:
- `app/Services/Bookings/BookingView.php`: `calendar()` also returns `firsts` (each day's first entry and the "+N more" count, under the service filter) and `blocks` (blocks per day, never filtered). The `days` shape is unchanged, so the bot reads the same.
- `routes/web.php`: a new group `GET /bookings/data/{schedule,list,attention,slots}` with auth, allowed_ip and `throttle:240,1,bookings-read`, the same as the 444 reads.
- `resources/views/bookings/index.blade.php`: small hooks only. They remove the old Raw data link from the tools bar (the tab replaces it), include `_tabs` / `_views` / `_views_script`, fire a `bk:changed` event in `refresh()` and a `bk:cal` event at the end of `drawCal`, and expose `window.bkDesk = { st, api, el, toast, color, card, blockCard, refresh, addBooking, blockTime }`. The card's reminder part is not touched.
- `tests/Feature/Company/scan-allow.php`: one entry, `BookingDeskViews.php::list@Appointment`. It covers the constants `Appointment::STATUSES` / `SOURCES`, which are used to check filter values. That statement reads no rows. The rows are read with `Company::scopeHost` on their own statement.

No migration and no new table or column.

## Threat model check

- Every new query has `Company::scopeHost(..., 'host_scope', $co)` on its own statement plus `page_id = <guarded page>`. CompanyScanTest passes.
- Date ranges are bounded. For List, To minus From is at most 93 days ("Dates: at most 93 days at a time."), To before From is refused, and a bad date returns 422. Needs attention reads today to +93 days. The slots search reads at most 31 days. The Day view reads one day. Each read is capped at 2,000 rows. List shows at most 300 rows and says when it was capped.
- Filter values are checked: staff and service must be digit ids, and status and source must be keys of `Appointment::STATUSES` / `SOURCES`. Anything else returns 422 with "X: pick one from the list." Search is cut to 100 characters and matched in PHP (`mb_stripos`). It never enters SQL.
- Output is escaped. The new JS builds everything with `textContent` and has no `innerHTML` (ListViewTest checks this). Blade output uses `{{ }}`.

## Tests

- New: `tests/Feature/Bookings446`, **34 tests, 419 assertions, all pass**. The files are TabsTest (2), CalendarMonthTest (4), DayViewTest (4), ListViewTest (7), NeedsAttentionTest (7), SlotsPanelTest (5), AutoRefreshTest (2) and AccessTest (3). The JSON endpoints are tested as JSON. JS behavior is checked as present in the page, as the spec allows.
- Bookings412: 102 tests, 1594 assertions, OK. Bookings444: 46 tests, 483 assertions, OK. CompanyScanTest: OK.
- Full suite (C:\tools\likha-prun.sh, 12 jobs): see "Full suite" below.

## Screenshots (local run)

`docs/specs/446-screens/`:
1. `1-calendar-service-filter.jpg`: Calendar with the service filter set to Filling (count, first entry, "Blocked" marker still on Dec 16 and 18).
2. `2-day-view-cancelled-shown.jpg`: Day view, two dentist columns, statuses colored, a striped block, "Show cancelled" on, and the counts 5 bookings / 1 block / 1 cancelled.
3. `3-day-view-card-opened.jpg`: a click on a Day card opens the 444 card with its actions.
4. `4-list.jpg`: List with the default range, filters and sort, including the "Whole day" block.
5. `5-list-search.jpg`: List search "cruz", 1 result.
6. `6-needs-attention.jpg`: the six tiles and the no-reply list with its reason.
7. `7-slots-panel.jpg`: slots panel, Cleaning 45 min, any staff, Morning / Afternoon.
8. `8-slot-fills-add-booking.jpg`: a click on 10:30 AM opens "+ Add booking" filled with Cleaning, Dec 16, 10:30 AM, Dr. Carlo Lim.
9. `9-slots-next-open-date.jpg`: Dr. Sofia Reyes on Fri, Dec 18 (whole-day leave) shows the next open date, Mon, Dec 21.
10. `10-phone-month.jpg` and `11-phone-day-opened.jpg`: phone width (375 px). The month view, and a tap on Dec 17 switches the screen to that day's schedule.

How they were made: a scratch feature test (not committed) seeded Luna Dental in the test database, with now = 2026-12-15 10:00 Manila. It rendered `/bookings` through the real app and called the real `/bookings/data/*` endpoints. It saved the HTML with the JSON answers embedded and a small fetch stand-in that replays them. A local static server served that page, and the Claude Browser pane took the shots at 1440×1000 and 375×812. Reads and clicks run the real page JS. Saving a booking from the screenshots was not exercised, because the replay has no write endpoint. Writes are the 444 flows and are covered by Bookings444.

Fixed while taking the shots (commit `ba14d33a`):
- the views did not decorate a calendar that 444 had drawn before the views script loaded;
- the empty badge showed a red dot;
- whole-day blocks read "12:00 AM – 12:00 AM";
- day rows were tight;
- the first entry was cut to one line;
- the phone count sat on the clash badge.

## Decisions I made (please check)

1. **Needs attention window**: active bookings (pending or confirmed, not blocks) from today to +93 days. Past bookings are not listed, so a past no-reply drops off.
2. **"No reply" clock**: it runs from `reminder_sent_at` when set, else from `reminder_at`. A reminder that was due but never marked sent still counts after 2 h.
3. **"Pending past half its hold"**: `created_at + (hold_until − created_at) / 2 <= now`, pending only.
4. **List default**: today to +30 days, sorted earliest first. It includes cancelled bookings and active blocks (status filter "Blocked" / source "Blocked time"), which can be filtered out.
5. **Search** matches in PHP over the rows in range (at most 2,000), not in SQL. That keeps field values searchable without a join or LIKE on untrusted input. When the cap is hit, the count says so.
6. **Day grid hours**: from the earliest to the latest hour of the staff ranges and that day's bookings. A booking outside hours stretches the grid; a block never does. When no hours are set it shows 9 AM–5 PM.
7. **Arrow keys** act only when focus is on the month grid or the page body, never while typing in a field.
8. The **old Raw data link** in the tools bar was removed because the tab replaces it.

## Open questions

1. **`skipped` reminder status**: nothing writes it today; `Appointment::REMINDER` has scheduled/sending/sent/failed/off. The check reads `failed` or `skipped`, so it works if 447 adds `skipped`. Should 447 add it?
2. **reply_status contract with 447**: this reads `appointment_fields` rows with key `reply_status` and the values `awaiting_reply` / `reschedule_requested`, as the spec says. Tests insert the rows directly. When 447 lands, a joint run of Bookings446 and 447's tests should confirm the shape. In particular: is it one row per appointment, and is `reminder_sent_at` set when the reminder goes out?
3. **Merge with 447**: both specs touch `resources/views/bookings/index.blade.php`. 446 adds six small hook lines and changes no card or reminder code, so conflicts should be small. Whoever merges second should run Bookings412/444/446/447 together.
4. **Bot copy**: the same views on incepxionbot are out of scope here. The same-UI rule means a bot spec is needed before release.

## Not done

- The bot copy and the deploy (out of scope).
- Saving a booking from inside the screenshot replay (see above). The save path is 444's and is tested there.

## Full suite

Run with `C:\tools\likha-prun.sh`, 12 jobs, on `dd5a1ebb`. The later commit `ba14d33a` changes only the two view partials, and Bookings412/444/446 were rerun on it.

| | integ/444-445 base (3bfea73a) | this branch |
|---|---|---|
| units | 452 | 453 (+ Bookings446) |
| tests | 11,881 | 11,915 (+34) |
| units with failures | 7 | 8 |

The same known failures appear on both: ChatbotDataSpeedTest S_207_9, CopyValuesScreenTest S_343_4, CopyValuesServerTest S_343_3, ExampleTest, ItemTableFitScriptTest, AstraReplayCommandTest S_31_3, MarketingSummaryPerfTest S_395_3 / S_395_1 (mysql), and Read395PinTest data-marketing / daily-ceo.

There was one extra this run: `SiteReadLimitsTest::test_357_12_the_limits_hold_when_requests_arrive_together`. The test got the right counts (30 × 200, 10 × 429) but in a different key order (429 first) under the 12-job load. Rerun alone, `tests/Feature/SiteRead` passes: OK (323 tests, 11185 assertions). That makes it a timing flake, like PageSettings4214Script, and 446 does not touch site reads or throttles. **446 adds no failures.**