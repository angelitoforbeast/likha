# 424 Page type: result

Site branch `feat/424-page-type` (from `cb40a8f2`, 421b; release/421b `fe0eceaf` merged in as `fec61453`); bot branch `feat/112-page-type` (from `4aa3c74f`, 109b; release/109b-108b `a912779b` merged in as `6ef895e7`).

## What was built

- `App\Support\PageType`: the page setting `chatbot.page_type` (orders / appointments). A page without it takes its
  company's business type, so every existing page of Likha and Incepxion reads Orders and nothing is rewritten.
  `page_type` is a reserved key: never a grid column, never copied.
- Bookings follow the page type: `BookingDesk::guard` takes a company with an Appointments page (or an Appointments
  company); the pickers (`BookingPages::forUser`, `ofCompanyPage`) list Appointments pages only, so every booking API and
  the booking flow steps answer 404 / off for an Orders page; GET calendar and setup with no page open the first
  Appointments page the person sees; the Bookings link (`BusinessType::anyAppointments`, `ChatblastNav`) shows for a
  company with one Appointments page; `BookingFlow::create` checks the page's type; reminders run for such companies.
- Fields: each field has `used_for` (orders, appointments, both). Orders only: price, quantity, item name in J&T, shop
  details, product name, who buys, promo. Appointments only: business name, services, location, hours (new editor
  fields, `ChatbotFields::APPOINTMENT_INPUTS`, never grid columns). Everything else: both. "+ Column" has a Used for
  choice (app setting `chatbot.columns_used_for`; absent = both); adding a name again changes it.
- Editor: Type in the header, a Type picker on Overview (applied with Save, any person who may save), only the fields
  of the page's type; on Appointments pages the tabs read Services and After booking, with booking hints and labels.
- List: Type column and filter (`f_page_type`).
- Generate: an Appointments page's form asks the business name, services (filled from the booking setup when the field
  is empty), location, hours, selling points and language; its question writes booking texts (booking form, After
  booking confirmation and reminders) and only the custom fields used for appointments or both. Orders pages: unchanged.
- Bot 112: the same five scripts, byte for byte; nothing stored.

## Data

No migration. New keys only: page_settings rows `chatbot.page_type` (written when someone picks a type) and the app
setting `chatbot.columns_used_for`. Backup note for the release: none needed beyond the usual; a roll back leaves those
rows unused.

## Exceptions to flag

- A page without a type takes its company's type (so a future Appointments company's pages start as Appointments).
- The After booking texts reuse the after_order keys (no new keys); nothing sends them on a booking yet.
- The old /chatbot grid (`PageSettingsGrid`) still shows its booking columns by the company's type.
- The list's Product cell of an Appointments page reads "Not set" (it shows the product fields).
## Bookings on the bot (111, not merged here)

With 424 the site picks the first Appointments page when no page is asked, and the page pickers come from the site, so
the bot's `BookingsController::first()` (feat/111-bookings-signup) can make one call with the asked page or none,
instead of trying up to 5 pages. Merge 111 after 112, then simplify `first()`.

## Checks

- New: `tests/Feature/Bookings412/PageType424Test.php` (4), `tests/Feature/Chatblast/PageType424Test.php` (5),
  `tests/Feature/Chatblast/PageType424ScriptTest.php` (2); bot `test_112_the_page_type_and_a_columns_used_for_reach_the_site`.
- Bookings412 folder and the page-settings tests: pass (CopyValues S_343_3 / S_343_4 fail at the base too).
- Browser checks long-text and controls (421b) pass on the site and on the bot rigs.
- Scan allow list: three reviewed entries (the word "appointments" is the page type, not the table; the server switch).- Site full suite on `fec61453` (likha-prun, 440 groups): all pass except groups that fail the same at the release base
  `fe0eceaf` or pass alone: ChatbotDataSpeed (61 queries at the base too), CopyValues S_343_3/4, ExampleTest,
  ItemTableFitScript, OwnerPrivate Read395Pin (base too); PaymentActivity, SequencePoolThroughput and NightRun pass alone.
- Bot on `6ef895e7`: PHPUnit 6735 tests OK (32 skipped), test:builder 465/465, check:manifest, build and tsc pass;
  the five scripts are byte for byte the site's.
## Amendment 424-1

- Used for is each company's own: the row `company.<co>.chatbot.columns_used_for` (never a server-wide row). "+ Column"
  sets it for a new column only; a name typed again is left as it is (the answer says `exists`). The set-up roles
  (canSetUp: CEO, Owner and the chatbot set-up roles) change an existing column with the dialog's "Change Used for"
  (`column` with `change: true`); others get 403.
- The Appointments Generate inputs are `gen_business_name`, `gen_business_services`, `gen_business_location`,
  `gen_business_hours`; "+ Column" refuses any `gen_` name. A company column is never hidden by a name match (a company's
  own "Promo" or "Business Name" is Both unless the company says otherwise).
- The type has the flow's conflict check (`page_type_was`, 409 with "Take theirs" / "Save mine anyway").
- A page switched back to Orders keeps its bookings: calendar, day, change, cancel and moving (open times with
  `booking`) work for a page with bookings; a new booking, its open times and the setup take Appointments pages only. A
  company with bookings keeps its Bookings link.
- scan-allow: the three entries stay, guarded by `tests/Feature/Company/ScanAllow424Test.php` (each method reads only
  its own tables).
## Amendment 424-2

- Reminders follow the bookings, not the company's type: an Appointments page of an Orders company gets them as 412
  defines (the late-booking rule too), and a booking of a page switched back to Orders is still reminded while it is
  booked. The run reads first one company-scoped exists on the reminder index (status scheduled or sending) and stops
  when there is nothing to send or finish; then the 412 queries (company-scoped, BATCH 200). The 412 test "an Orders
  company gets no reminders" now says the booking is still reminded.
- Used for stays with canSetUp (the roles that do Setup today).