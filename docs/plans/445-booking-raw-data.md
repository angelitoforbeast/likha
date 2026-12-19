# 445 plan: booking raw data, calendar fields and Preview JSON

Base 9394e928. Spec 444 is changing Bookings.php, BookingDesk.php, OpenTimes.php and the booking card of
`bookings/index.blade.php` at the same time, so this spec lives in new files plus small hooks.

## New files
- `app/Services/Bookings/CalendarFields.php` — the mapping of a page (patient name, date, time required; service, staff
  optional; the extra custom fields picked for the card). Rows of `page_settings`, provider `booking_fields`
  (keys `name`, `date`, `time`, `service`, `staff`, `card`), through `PageSettings::set` / `deactivate` (every change keeps
  its history row; Reset deactivates the rows). A source is a field key: the booking's own columns are `customer_name`,
  `date`, `time`, `service`, `staff` (reserved names a custom field key can never take, BookingSetup), every other key is
  a custom field. Defaults = the own columns; no `card` row = every custom field. Checks: required roles mapped, no field
  mapped twice, a picked card field that is also mapped is refused. Also the record checks (no name, bad date, bad time)
  used by Raw data, the calendar and Preview JSON, and the card field filter (picked and not blank).
- `app/Services/Bookings/BookingRawData.php` — the records of a page in a date range (default this month, Manila; at most
  366 days and 2,000 rows), as flat key => value rows (own columns + every appointment_fields key), the column list,
  the flags, and the search (ID and every value, case-insensitive, plain substring, 100 characters at most).
- `app/Services/Bookings/BookingJsonPreview.php` — Preview JSON: 1 MB / 2,000 rows, `json_decode` only (depth 16), an array
  or `{"bookings": [...]}`, flat fields or `custom_fields` as object or list of `{key, value}`; keys made lowercase `a-z0-9_`;
  `booking_id` (or `id`) duplicates and broken JSON are errors; each role is matched to the saved mapping's key when the
  rows have it, else to the first known alias (`patient_name`, `customer_name`, `name`, `contact_name`;
  `appointment_date`, `date`; `appointment_time`, `time`; `service`; `dentist`, `staff`, ...); `entry_type` block rows
  show as blocks (no name needed). Writes nothing.
- `app/Http/Controllers/BookingRawController.php` — GET `/bookings/raw` (tabs Raw data, Calendar fields, Preview JSON),
  POST `/bookings/raw/fields` (Preview / Save / Reset; Save and Reset for the CEO and the Owner, like the setup writes),
  POST `/bookings/raw/preview` (Preview JSON). Rights: `BookingDesk::guard` and `BookingDesk::page(..., booked: true)`
  (the page among the person's pages), inside `Company::as`.
- `resources/views/bookings/raw.blade.php` — server-rendered (Blade `{{ }}` escapes every value), same look (`_style`).
- `resources/views/bookings/_open_booking.blade.php` — on `/bookings?booking=ID&date=...` it highlights and scrolls to
  that card once the day panel draws it (a MutationObserver; no edit to the card code).
- `tests/Feature/Bookings412/BookingRawData445Test.php`.

## Hooks into existing files (small)
- `routes/web.php`: three routes in the `/bookings` group.
- `resources/views/bookings/index.blade.php`: a "Raw data" link in the tools row and one `@include('bookings._open_booking')`.
- `app/Services/Bookings/BookingView.php`: `calendar()` and `day()` drop flagged records
  (`CalendarFields::cardable`), `cards()` passes its fields through `CalendarFields::cardFields` (picked, not blank). The
  card JS already draws `b.fields` only when there are some, so the card code itself is not touched.
- `app/Services/PageSettings.php`: the `booking_fields` rows are written by the Calendar fields screen only (one refusal
  line, like the default flows).

## Tests first (one per story case)
1. Raw data: range default this month, columns (own + every field key), search with count and Clear, valid ID links to
   the calendar date with `booking=`, flagged ID has no link, kind column.
2. Calendar fields: defaults, save as rows (history kept), duplicate mapping refused, required role missing refused,
   Reset, hidden fields keep their values, staff (non-CEO) cannot save, Preview writes nothing.
3. Card: only picked fields with a value; blank hidden; default every field with a value.
4. Flags: no name / bad date / bad time flagged with reason in Raw data and not on the calendar (day and month).
5. Preview JSON: PDF page-4 sample 0 errors and matched; `{"bookings": [...]}` and `{key,value}` list; broken JSON;
   duplicate booking_id; size and row limits; nothing written; output escaped; Return to page data link.
6. Access: a page the person cannot see is 404; another company's records never show (raw, preview of fields).
