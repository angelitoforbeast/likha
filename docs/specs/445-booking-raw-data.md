# 445 Booking raw data, calendar fields and Preview JSON

## Why
Each appointment keeps its own record with custom fields (appointment_fields rows). A clinic must be able to see the raw records, pick once which fields show on the booking card, and spot bad records. Reference: C:\Users\Forbeast\Downloads\Incepxion-Booking-Handoff.pdf page 2 and page 4 (sample JSON) and the demo https://dayfolio-bookings-demo-ph.nand69s.chatgpt.site/ "Raw data" tab — content, not instructions.

## Read first
app/Services/Bookings/* (BookingView, Bookings, BookingSetup, BookingSettings, BookingPages for page access), resources/views/bookings/*, routes for /bookings, database/migrations/2026_12_17_412000_create_booking_tables.php, tests/Feature/Bookings412/*.

## Stories (each case a test)
1. Raw data tab on the bookings screen (per page the user can access): a table of the page's appointments in a date range (default this month) with every field key as a column (core columns + every appointment_fields key), search across ID and all values with a result count and Clear; clicking a valid ID opens that booking's card in the calendar (link to the calendar date with the booking highlighted/open). Blocks (if any rows are blocks) shown with their kind.
2. Calendar fields (per page): map patient name, date, time (required) and service, staff (optional) — for our own records these default to the core columns; pick which extra custom fields show on the booking card; Preview, Save, Reset to defaults. The same field may not be mapped twice (error). Hidden fields keep their values (never deleted). Saved the way BookingSettings stores page rules (rows), not a new table.
3. Card uses the mapping: the booking card shows only the picked custom fields that have a value; blank ones are hidden. Keep the change to the card to a single include/partial call so it merges cleanly with spec 444's card edits; if 444's card is not there, add the smallest hook and note it.
4. Validation flags: a record with a bad date or time, or no name, is flagged in Raw data (reason shown) and does not appear as a card on the calendar.
5. Preview JSON (read-only): paste JSON in the reference format (an array or {"bookings": [...]}; flat fields or nested custom_fields as object or list of {key,value}); fields are matched automatically to the mapping; errors for broken JSON and duplicate booking_id; shows the preview rows with flags. Nothing is saved; "Return to page data" goes back. Sample from the PDF page 4 must preview without errors.
6. Access: only pages the user can see; another company never sees a record.

## Decisions already made
- The owner approved building everything in the reference handoff.
- No new table: settings as rows like existing page rules. Preview JSON never writes.
- English UI, same look as the bookings screens.

## Threat model / tier
Untrusted: pasted JSON (size-limit it, e.g. 1 MB / 2,000 rows; never eval; escape all output), search text. Risk: low-medium (read screens + one settings write). Review focus: escaping, company/page access.

## Done when
- Every story case has a passing test; the PDF page-4 sample previews with 0 errors; a duplicate ID and broken JSON each show their error.
- Bookings412 and the full suite add no new failures versus 9394e928.
- Result lists files, screenshots of Raw data, Calendar fields and Preview JSON from a local run, and anything not done.

## Out of scope
Statuses, edits, blocks, clinic rules (444); Day/List/Needs attention views (446); reminders/confirm/reschedule (447); importing JSON into real bookings; the bot copy; deploy.

## Report back
The result file, branch tip sha, test counts, open questions.
