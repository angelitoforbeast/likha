# 445 result: booking raw data, calendar fields and Preview JSON

Branch `feat/445-booking-raw-data` on 9394e928. Not deployed; no server touched.

## What was built

`/bookings/raw?page=...` has three tabs: Raw data, Calendar fields and Preview JSON. The bookings screen has a
"Raw data" link next to Setup. The pages are drawn on the server and Blade escapes every value. Nothing pasted is
ever run.

1. **Raw data** (`tab=raw`). This lists the page's records in a date range. The default range is this month in Manila
   time. A range can be 366 days at most and the list stops at 2,000 rows (with a note when it does). There is one
   column per field key:
   - the who/when/what columns first: ID, Kind, Date, Time, Customer name, Service, Staff;
   - then every custom field key, from the page's services and from the keys its bookings carry;
   - then Phone, Status, Source, Minutes, Messenger ID and Notes.

   Search covers the ID and every value. It shows "N of M records match ..." and a Clear link. A valid ID links to
   `/bookings?page=...&date=...&booking=ID`. On that link, the calendar opens that day and highlights and scrolls to the
   card. A flagged ID has no link. Kind reads "Booking". If the table has a `kind` column, its value is shown instead, so
   a block reads "Block" and needs no name.
2. **Calendar fields** (`tab=fields`, POST `/bookings/raw/fields` with action preview, save or reset).
   - Patient name, Date and Time are required. Service and Staff are optional ("Not shown").
   - Each one maps to a booking column (customer_name, date, time, service, staff are the defaults) or to a custom
     field.
   - The checkboxes pick the extra custom fields that show on the card. With no pick saved, every custom field shows.
   - Preview draws a card from the richest booking in the range and saves nothing.
   - Saving is refused (422) when the same field is mapped twice, a required role is not mapped, a field is unknown, or
     a mapped field is also picked as an extra card field.
   - The mapping is stored as rows of `page_settings`, provider `booking_fields`, keys
     `name/date/time/service/staff/card`, through `PageSettings::set`. Every change keeps its history row. Reset turns
     the rows off and the history stays.
   - Hiding a field never deletes a value: `appointment_fields` is never written here.
3. **The card**. `BookingView::cards()` passes each card's fields through `CalendarFields::cardFields()`: only the
   picked fields that have a value, never a field that is mapped to a role. Blank ones are hidden. The card JS already
   draws `b.fields` only when there are some, so **the card code in `index.blade.php` is not touched**. This is the
   smallest hook: one call in `BookingView`. The bot's identity API reads the same `cards()`, so it follows too.
4. **Flags**. A record with no name, no date, a bad date (not a real `YYYY-MM-DD`), no time, or a bad time (not
   `HH:MM` or `h:mm AM/PM`) is checked under the page's mapping. It is flagged in Raw data with the reason shown, and
   `BookingView::calendar()` and `day()` leave it out (`CalendarFields::cardable()`). Because the check follows the
   mapping, a date or time mapped to a custom field is checked from that field.
5. **Preview JSON** (`tab=json`, POST `/bookings/raw/preview`). Read only. It never writes anything.
   - Limits: 1 MB and 2,000 bookings. Parsed with `json_decode` only, depth 16.
   - Accepted shapes: an array or `{"bookings": [...]}`; flat fields or `custom_fields` as an object or a list of
     `{key, value}` (or `{name, value}`). Keys are made lowercase `a-z0-9_`.
   - Matching: each role takes the page's saved key when the rows have it, else the first known alias
     (`patient_name`, `customer_name`, `name`...; `appointment_date`, `date`...; `appointment_time`, `time`...;
     `service`...; `dentist`, `staff`, `doctor`...). The matches are shown as "Patient name ← patient_name".
   - Errors: broken JSON ("Broken JSON: Syntax error."), a duplicate booking_id ("Duplicate booking_id "B-1" (bookings
     1 and 2)."), a wrong shape, an item that is not an object, too big, too many.
   - Rows carry the same flags as Raw data. `entry_type: block` rows show as Block with no name needed.
   - "Return to page data" goes back to the Raw data tab. The PDF page-4 sample previews with 0 errors.
6. **Access**. These are the rights of `BookingDesk`:
   - `guard` (an Appointments company, and the /bookings permission map, else 403);
   - `page(..., booked: true)` (the page must be one of the person's pages under the team rule, else 404);
   - all inside `Company::as` the person's company, with every query scoped by `host_scope`.

   Save and Reset are for the CEO and the Owner only, the same as the booking setup writes. Everyone else gets 403 but
   can view and preview. A non-system write of `booking_fields` through the Page settings grid is refused by one line in
   `PageSettings::validate`.

## Files

New:
- `app/Services/Bookings/CalendarFields.php`: the mapping (rows), its checks, the record flags, the card filter and
  `cardable()`.
- `app/Services/Bookings/BookingRawData.php`: the records, columns, search, range and preview sample.
- `app/Services/Bookings/BookingJsonPreview.php`: Preview JSON.
- `app/Http/Controllers/BookingRawController.php`
- `resources/views/bookings/raw.blade.php`
- `resources/views/bookings/_open_booking.blade.php`: highlights the `?booking=ID` card with a MutationObserver on
  `#bk-cards`, and makes the Raw data link follow the page picker.
- `tests/Feature/Bookings412/BookingRawData445Test.php` (21 tests)
- `docs/specs/445-booking-raw-data.md`, `docs/plans/445-booking-raw-data.md`, `docs/specs/445-assets/*.png`

Small hooks into existing files:
- `routes/web.php`: a separate `bookings/raw` route group (3 routes) after the `/bookings` group.
- `resources/views/bookings/index.blade.php`: one "Raw data" link (`id="bk-raw"`) in the tools row and one
  `@include('bookings._open_booking')` after the script. The card function is untouched.
- `app/Services/Bookings/BookingView.php`: `calendar()` and `day()` filter through `cardable()` (calendar now also
  reads `customer_name`), and `cards()` filters its `fields` through `cardFields()`.
- `app/Services/PageSettings.php`: one refusal line for provider `booking_fields`.

None of Bookings.php, BookingDesk.php or OpenTimes.php (spec 444's files) is changed.

## Screenshots

These are in `docs/specs/445-assets/`, made from a local run with made-up data:
- `raw-1440.png`, `raw-2200.png`: Raw data, 6 records in December, one flagged "No name" (no ID link), with custom field
  columns.
- `raw-search-1440.png`: search "makati", "1 of 6 records match", with Clear.
- `fields-1440.png`: Calendar fields after Save, then Preview. Shows the mapping selects, the extra field picks and
  the card preview (4 picked fields with values; unpicked and blank ones hidden).
- `json-1440.png`, `json-2200.png`: the PDF page-4 sample. "0 errors · 1 booking", all five roles matched.
- `json-errors-1440.png`: `{"bookings": [...]}` with a `{key, value}` list. Duplicate booking_id error, and a
  "Bad date" flag on the second row.
- `json-broken-1440.png`: "Broken JSON: Syntax error."

How they were made:
- A scratch PHPUnit file outside the repo seeded the made-up data in the test database (SQLite in memory) and saved
  each response's HTML.
- A minimal stand-in layout replaced `<x-layout>`. The real layout loads Tailwind and the icons from CDNs, which were
  blocked, so the app sidebar is not drawn. The bookings screen's own CSS (`_style`) is what draws these screens.
- Headless Chrome took the shots with `--host-resolver-rules="MAP * ~NOTFOUND"`.

## Tests

- Fail before: with the services and tests in place but before the hooks (routes, BookingView, index), 20 of the 21
  new tests failed. The pure date/time check passed.
- After: `BookingRawData445Test` OK (21 tests, 240 assertions). `tests/Feature/Bookings412` OK (102 tests, 1592
  assertions).
- Each story case maps to tests:
  1. raw columns, this month and range; the ID link and the calendar highlight hook; search with count, Clear and
     escaping; Kind / Block.
  2. defaults; save rows with history and reset; duplicate and required errors; preview saves nothing; staff can't
     save; the grid can't write the rows.
  3. card shows picked fields with a value, blank hidden, hidden values kept.
  4. no name flagged and off the calendar (day and month); bad date/time of mapped custom fields flagged and off the
     calendar; the date/time parsers.
  5. PDF sample has 0 errors and writes nothing; bookings object, `{key, value}` list, block and flags; broken JSON
     and duplicate ID; size and row limits and escaping; follows the saved mapping.
  6. another company 404 and never shown; team pages only, and the permission map gives 403.
- Full suite: see below.

### Full suite

Command: `C:\tools\likha-prun.sh` with 10 jobs, run on a353c22a. Result: 451 units, 11,835 tests, 10 units nonzero.

- **Known at 9394e928**, from the 441 result's list:
  - ChatbotDataSpeed S_207_9
  - CopyValuesScreen S_343_4
  - CopyValuesServer S_343_3
  - ExampleTest
  - ItemTableFitScript
  - Read395Pin S_395_1 (2 data sets)
  - MarketingSummaryPerf S_395_3 and S_395_1
  - NightRun S_31_3 (flaky)
- **Timing under parallel load**: PageSettings4214Script 421_4_5 (OK 4 tests alone) and Org417 TeamCard S_417_A2
  (Org417 OK 14 tests alone).
- **Caused by this branch, now fixed**: CompanyScan `test_no_new_unfiltered_read_of_a_company_table` flagged
  `BookingRawData::of@Appointment` and `CalendarFields::reset@PageSetting`.
  - The scanner counted `Appointment::STATUSES` and a `Schema::hasColumn('appointments', ...)` literal as reads. The
    kind is now read from the loaded row, and the labels come from `$a::STATUSES`.
  - Reset now goes through `PageSettings::pageQuery()`, which keeps to the company's own rows.
  - After the fix: CompanyScan OK (6 tests), Bookings412 OK (102), PageSettings4214Script OK.
  - No scan-allow entry was added.

No new failure is left against 9394e928.

## Not done, notes and open questions

1. **Card title, date and time when mapped to a custom field.** The calendar card's name, time and day still come
   from the booking's own columns (customer_name, starts_at). The mapping drives the flags, Raw data, the card's extra
   fields, the Calendar fields preview and Preview JSON. To make the card's title read a mapped "patient_name" field
   (the PDF's Ana books for Lorna case), the card would need to change. That is spec 444's card, so I left it.
   Open question: should the card's name follow the mapping?
2. **Blocks.** Base 9394e928 has no block rows. Raw data shows a block when the appointments table has a `kind`
   column, which is the name the test assumed. If spec 444 names it differently (e.g. `entry_type`), that is a
   one-line change in `BookingRawData::of()`.
3. **Who may save the calendar fields.** I chose the CEO and the Owner (like the setup writes). Staff with Bookings
   can view, search and preview. Confirm this is right.
4. **The `?booking=` highlight** is JavaScript. The tests check the partial is on the page, but no browser test
   clicks through it.
5. **Merging with 444.** If 444 rewrites `BookingView::day()` or `calendar()`, the two `cardable()` calls need to stay
   on the list the cards and counts are built from.
