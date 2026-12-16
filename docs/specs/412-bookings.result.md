# 412 Bookings: result

Branch `feat/412-bookings`, from 130dae54. Site repo only. Not pushed, not deployed, not merged. Code head: see the end
of this file.

## What was built, per part

**Tables and business type (830997f8)**
- Migration `2026_12_17_412000_create_booking_tables.php` (plain `migrate`):
  - `booking_services`: per page; name, minutes, price, color, active, custom `fields` (JSON `{key,label,required}`);
  - `booking_staff`: title, name, services, active, optional user;
  - `booking_hours`: weekly ranges and per-date overrides (day off or other hours, note);
  - `appointments`: company (`host_scope`), page, service, staff, customer, start and end in Manila local time, status,
    source, reminder columns, `clash`;
  - `appointment_fields`: the custom field answers.
- One booking per staff member and start is a unique index (`slot_hold` is null once cancelled, so a cancelled time is
  free again).
- Nothing changes in `macro_output` or any order table.
- Migration `2026_12_17_412100_add_bookings_nav_link.php` adds the `/bookings` nav link. It is hidden for every role
  until the CEO turns it on in the permission map; the CEO and the Owner always see it.
- Amendment 412-1: `BusinessType` (`app/Support/BusinessType.php`), the company setting `business_type`, is `orders`
  (the default) or `appointments`. It is in `CompanySetting::KEYS`, and the list is a constant, so more values can be
  added.
- Booking services (`app/Services/Bookings/*`):
  - `OpenTimes`: hours minus bookings, slot step, minimum notice and horizon;
  - `Bookings`: book, reschedule, cancel, status, reminder;
  - `BookingSetup`, `BookingSettings` (page settings provider `booking`), `BookingPages`, `BookingView`, and
    `BookingDesk` (the rights; shared by the web screens and the identity API).

**Flow API, reminders, refusal reason (b7a137ed)**
- `BookingFlowApiController` serves `/api/bookings/flow/{open-times,book,change}`. Each call needs the company's
  booking key (`X-Booking-Key` or Bearer).
  - Calls are limited per page: 60 a minute, 120 for open-times.
  - Refused keys are limited per address: 30 a minute, then 429.
- Reminders: the `bookings:remind` command runs every 5 minutes (`withoutOverlapping`).
  - A reminder is claimed scheduled → sending with a conditional update, so it is sent once.
  - A claim stuck "sending" over 30 minutes becomes failed, never resent.
  - A failure is recorded on the booking.
  - Nothing is sent while chatbot replies are off.
  - Orders companies are skipped.
  - Moving a booking moves its reminder; cancelling it turns the reminder off.
- `TableApi::reason()`: a 4xx answer from an API source now shows `: reason` in the step's error, so the flow log says
  why a booking was refused.

**Identity API for the bot (19db9e72)**: `/api/gateway/site/identity/bookings`, shapes below.

**API sources and the flow template (bbd64d2e, 08faf7e5)**
- `BookingFlow`.
- `BookingsController` and the `/bookings` web routes (`auth`, `allowed_ip`).

**Amendment 412-2: Page settings grid (5adbfdeb)**: see "Amendment changes" below.

**Screens (553d0335, 21eb24a0)**
- `/bookings`, the calendar, styled after the reference:
  - month grid with service chips and "+N more", a legend, prev/Today/next;
  - page and service pickers;
  - a pill showing bookings outside hours;
  - the day panel with cards: time, duration, status, name, service, staff, phone, custom fields, the Messenger
    reminder box with "Edit reminder", "View conversation";
  - actions: confirm, reschedule, cancel, no-show, done;
  - "Add booking" dialog;
  - `?date=YYYY-MM-DD` opens a day;
  - phone layout under 900 px (dots instead of chips).
- `/bookings/setup` (CEO/Owner only):
  - business type;
  - page picker;
  - services with custom fields;
  - staff;
  - hours: weekly ranges and dates. A change that leaves bookings outside the hours lists them first, with "Save
    anyway";
  - booking settings;
  - Messenger flow box: booking key status, "New booking key" (shown once), "Add booking API sources", "Create booking
    flow".
- Business type box on `/owner/integrations`, the company settings page (CEO/Owner).
- The Bookings menu link (under Chat) shows only for Appointments companies. Two parts:
  - The link row is active only while some company of the server is an Appointments company. `BusinessType::set`
    switches it on and off (`syncNav`); the migration and the nav reset follow the same rule.
  - When the link is active, `ChatblastNav::mainLinks` hides it for an Orders company. It reads the business type only
    when the link is in the list.

  So today's servers (Orders companies only) read nothing more for any menu. The bot's menu (`SiteMenu`) runs the same
  code.
- Customer names, phones and field values are untrusted text:
  - they never go into the page HTML;
  - the page fills them in with `textContent` from JSON;
  - they are never logged.

## Identity API (for the bot), exact shapes

The routes use the same signing and guard as every identity route (`SiteIdentityGuard`, canonical sorted query). The
actor is re-read on each call (`Actor::of`) and works in their own company only. Rights are those of the site
(`BookingDesk`):
- calendar and day: `NavAccess` `/bookings` (the CEO and the Owner always);
- setup writes: CEO/Owner only.

Errors are `{error, message}`:
- `not_found` 404: an Orders company, or a page or booking the actor can't see;
- `forbidden` 403;
- `invalid` 422;
- `taken` or `outside_hours` 409;
- `clashes` 409, with `clashes: [{id, day, time}]`;
- `unavailable` 503.

| Method and path | Request | Answer |
|---|---|---|
| GET `/calendar` | `?page=&month=YYYY-MM&service=<id>` | `{page, month, label, today, total, days_with_bookings, subtitle, days: [{date, count, chips: [{service_id, name, color}], more, clashes}], services: [{id, name, duration_min, price, color, active, fields}], staff: [{id, name, title, label, active}], clashes, colors, timezone, pages}` |
| GET `/day` | `?page=&date=YYYY-MM-DD` | `{page, date, heading, month_short, day_number, count, messenger, summary, cards: [card]}` |
| GET `/open-times` | `?page=&date=&service=<name or id>&staff=` | `{date, day, service, count, times: [{time, value, staff_id, staff}]}` |
| GET `/setup` | `?page=` | `{services, staff (each with hours: {weekly: [0..6 => [{start, end}]], dates: [{date, off, ranges, note}]}), settings, colors, steps, leads, placeholders, business_type, business_types, can_edit, pages}` |
| PUT `/setup/services` | `{page, services: [{id?, name, duration_min, price, color, active, fields: [{key?, label, required}]}]}` | the setup answer |
| PUT `/setup/staff` | `{page, staff: [{id?, title, name, services: [ids], active, user_id}]}` | the setup answer |
| PUT `/setup/staff/{id}/hours` | `{page, weekly: {0..6: [{start, end}]}, dates: [{date, off, ranges, note}], confirm?}` | `{hours, clashes_marked, clashes}`; without `confirm`, a change that leaves bookings outside answers 409 `clashes` |
| PUT `/setup/settings` | `{page, enabled, auto_confirm, slot_step, horizon_days, min_notice_min, reminder_lead_min, reminder_text}` | the setup answer |
| POST `/` | `{page, service, staff?, date, time, customer_name, phone?, notes?, <custom keys>}` | `{booking: card}` (source manual, no reminder) |
| PATCH `/{id}` | `{action: confirm \| cancel \| no_show \| done \| reschedule \| reminder, reason?, date?, time?, staff?, reminder_at?, reminder_off?}` | `{booking: card, clashes}` |

A card is: `{id, date, time, starts_at, ends_at, duration_min, status, status_label, source, source_label,
customer_name, phone, psid, notes, cancel_reason, service: {id, name, color}, staff: {id, name, label},
fields: [{key, label, value}], reminder: {status, status_label, at, at_label, lead_label, to, sent_at, note}, clash,
conversation_url, actions}`.

## The three flow API sources and an example flow

"Add booking API sources" (or "Create booking flow") makes or refreshes three internal API sources in Table steps:
- they are on the company's own site address;
- the address is added to `TableSettings::apiHosts`;
- each carries the company booking key in `X-Booking-Key`, stored as a secret;
- a source that is already there is updated, never doubled.

| Source | Request | Fields |
|---|---|---|
| Bookings: open times | GET `/api/bookings/flow/open-times?q={{value}}`, lookup only. q = `{{page_name}} \| {{booking_date}} \| {{booking_service}} \| {{booking_staff}}` (staff optional, "any" = anyone) | lookup, date, date_label, day, service, staff, times ("9:00 AM, 9:15 AM, ..."), count, first |
| Bookings: book | POST `/api/bookings/flow/book` `{action, column, value, fields: {...}}` → 201 `result: inserted` | page, psid, customer_name, phone, service, staff, date, time, notes, id, status, plus every custom field key of the company's services |
| Bookings: change | POST/PUT/PATCH `/api/bookings/flow/change` `{column: id \| psid, value, fields: {page, action: reschedule \| cancel \| confirm, date, time, staff, reason}}` → 200 `result: updated`, 404 when no booking | id, psid, page, action, date, time, staff, reason, status |

Refusals are `{error, reason}`:
- 401 `unauthorized`: wrong key;
- 422 `invalid`: a missing or wrong field, or an unknown service;
- 422 `off`;
- 409 `taken` or `outside_hours`;
- 429 too many refused keys;
- 503 `unavailable`.

Example flow ("Create booking flow" on Luna Dental, which has Cleaning, Filling asking "Preferred branch", and two
doctors). It is made from the existing step types, published, and linked to the page; a page that already has a flow
keeps it:
1. Start.
2. AI step: the date the customer wants → `booking_date` and `booking_day`.
3. AI step: the service, from the page's list → `booking_service`.
4. AI step: the staff member, from the list, or "any" → `booking_staff`.
5. Send and wait: "your mobile number?" → `customer_phone`.
6. Per custom field: send and wait → `booking_<key>`. When only some services have the field, this step is behind a
   condition on `booking_service`.
7. Get row from "Bookings: open times" (the lookup above) → `booking_times`, `booking_count`, `booking_first`.
8. Condition: count is 0 → send "no open times that day". Otherwise:
   - AI step offers the times;
   - send and wait → `booking_answer`;
   - AI step picks the time → `booking_time`.
9. Insert row into "Bookings: book". It carries page, psid, `{{full_name}}`, `{{customer_phone}}`, service, staff,
   date, time and `{{booking_<key>}}`.
   - Success → send "You're booked ...".
   - Failure (taken, outside hours) → open times are read again, an AI step tells the customer, and send-and-wait goes
     back to step 8's pick.
10. Not found or failed → send "Sorry, we couldn't check the times".

## Screenshots

These are in `C:/Users/Forbeast/AppData/Local/Temp/claude/2e760ef270dbe960/2fb52c53-4be0-43eb-aa8a-499578a21e95/scratchpad/shots412/`:

| File | What it shows |
|---|---|
| `bookings-1440.png` | `/bookings`, Dec 10 selected: 3 bookings, one with 3 custom fields, reminders sent, one manual with no reminder, one clash on Dec 24 |
| `bookings-390.png` | the same at 390 px |
| `setup-1440.png` | `/bookings/setup`: 4 services, 2 doctors, Mon-Sat hours, a Christmas Eve day off, settings, flow box |
| `setup-390.png` | the same at 390 px |

How they were made:
- Seeded scratch data (made-up names) in a local SQLite copy.
- Served by `php -S 127.0.0.1:8412`.
- Headless Chrome through the DevTools protocol, with device emulation at 390.
- Every host but 127.0.0.1 is blocked (`--host-resolver-rules`). The layout's CDN Tailwind was swapped for the local
  Vite build's CSS, for the screenshots only. Font Awesome icons (CDN) are missing, so the sidebar's menu button shows
  empty.
- The red storage banner is this computer's own disk.
- Taken on 21eb24a0. c2c1a213 changes nothing these screens draw.

## Tests

`tests/Feature/Bookings412`: 36 tests, all passing:
- OpenTimes 6;
- FlowApi 6;
- Reminder 5;
- TableApiReason 1;
- IdentityBookings 6;
- FlowTemplate 4;
- PageSettingsGrid 3;
- BookingScreens 5.

Every Messenger send is faked and `Http::preventStrayRequests()` is on.

What the spec's "done when" items are covered by:
- Open times.
- Book: ok, taken, outside hours, missing field, wrong key.
- Change: reschedule, cancel frees the time, confirm.
- Reminder: sent once, moved on reschedule, off on cancel, failure recorded.
- Identity: rights per role, company scope.
- The team-pages filter on the picker.
- The Orders company: no menu, no screens or APIs.
- The grid for Appointments vs Orders.
- The flow's customer fields.

Full suite (`C:/tools/likha-prun.sh`, 12 workers; another session's suite was running on the same machine during both
runs):

| | Base 130dae54 (+ spec doc) | Head c2c1a213 |
|---|---|---|
| Units (folders or files) | 418 | 419 (+ `Bookings412`) |
| Units not passing | 4 | 4 |
| Tests | 11,151 | 11,187 (+36) |
| `ExampleTest` | fail | fail |
| `ItemTableFitScriptTest` (catalog column widths) | fail | fail |
| `MarketingSummaryPerfTest` S_395_1, S_395_3 | fail | fail |
| `Read395PinTest` S_395_1 daily-ceo | fail | fail |
| `NightRun\AstraReplayCommandTest` S_31_3 | fail | pass |
| `Chatblast\BigBroadcastTest` S_167_1 (timing: 4,429 of 5,000 handed out in the window under load) | pass | fail in the suite, **pass run alone** (10/10) |

No new failure from 412. The first head run, before c2c1a213, had 19 units failing. Every one was a list or recorded
fixture that 412 had to update (above), or a timing test under load (`GatewaySendStalls`, `SequencePoolThroughput`,
`BigBroadcast`, `AstraAddressRules`), and each of those passed when run alone.

`npm run build`: passes (vite, built in 13 s).

Existing tests and fixtures changed (c2c1a213), each because 412 adds something they list or record:
- `CompanyMove/CatalogTest`: 215 tables; counts copy 114 and host 71. `CompanyMove/Catalog` lists the five booking
  tables, with ids remapped; `booking_staff.services` goes through the new `JsonRemaps::bookingServiceIds`.
  `CatchupInvariantTest` has a sample for it, and `database/company_move/settings.php` marks `business_type` company.
- `SiteIdentity/IdentityContractTest::ROUTES`: the 10 booking routes. The same test also checks the 404 when the
  switch is off and the 401 when unsigned.
- `Nav`:
  - `NavLink::defaultData` has `bookings` (CEO, section Chat).
  - `ChatResetTest` leaves out links added after its 308 snapshot (`LATER = ['bookings']`).
- `Company/scan-allow-381.php`: reviewed reasons for the booking reads, either by row of a company-scoped booking or
  through `Company::scopeHost`, and for answer fields named `business_type`.
- Re-recorded fixtures, as spec 409 did:
  - `368d/M`: the nav-settings id list now includes the new link id;
  - `368e/M`: the Page settings grid reads the company's business type once (one key lookup, CEO screen);
  - `schedule-one-company.json`: `bookings:remind` every 5 minutes.
- `PageSettingsCountsTest` and `PageSettingsGridTest` (054) pass unchanged: an Orders company's grid data and view
  text are as before.

## Not done, or needs a decision

1. **No message tag for reminders.** Reminders go through the chatbot's Messenger send (`ChatbotProvider`, UPDATE).
   Meta's `CONFIRMED_EVENT_UPDATE` tag is not sendable through the current provider. A reminder sent more than 24 h
   after the customer's last message can fail, and is then recorded as failed on the booking. Decide: add the tag to
   the provider, or keep reminders inside the 24 h window.
2. **One booking key per company**, not per page. "New booking key" replaces it, and the sources are updated with it.
3. **The business type is on `/owner/integrations`**, the company settings page the CEO/Owner already uses, and on
   `/bookings/setup`. Say if it belongs on another page.
4. **Who sees the calendar** is the `/bookings` nav permission, and seeing it lets the person add and change bookings.
   Setup is CEO/Owner only. Say if staff should be view-only.
5. **Spec 411 (org chart API)**: page visibility uses spec 389's `TeamPages` through one function,
   `BookingPages::visibleTo($userId, $co)`. When 411 lands, change that function only.
6. **No reminder when booked inside the reminder time** (for example, booked 3 hours ahead with a 1-day reminder). The
   card says "booked inside the reminder time". It is also off when there is no Messenger customer, or the lead is 0.
7. **An unknown service is 422 `invalid`** (not 404), so the flow's failure path asks the customer again.
8. **In the Page settings grid, `booking.*` keys are hidden for Orders companies.** They are never shown as "other"
   columns.
9. The `bookings:remind` schedule runs on the server's scheduler. Nothing to set up beyond the deploy.
10. Migrations: a plain `migrate`. The nav link migration leaves the link hidden for every role except the CEO (the
    CEO turns it on per role). It is inactive until a company of the server is set to Appointments.
11. **The Page settings grid reads the business type on every load**: one key lookup, on the CEO screen only. The menu
    avoids that read by the link switch above. A company moved in by the data move with `business_type =
    appointments` gets its link turned on at the next type save; the move does not call `syncNav`.

## Amendment changes

**412-1, Business type**
- `BusinessType` is the company setting `business_type`: `orders` (default) or `appointments`.
- It is set on `/owner/integrations` and on `/bookings/setup`, by the CEO/Owner only.
- For Orders companies, all of these answer 404 `not_found`, and the menu link is hidden:
  - `/bookings` and its data routes;
  - the flow API;
  - the identity booking routes;
  - "Create booking flow";
  - reminders.
- `/bookings/setup` still opens for an Orders company's CEO, so the type can be switched.
- In an Appointments company every page of the company is bookable, within the person's team pages.

**412-2, Page settings grid** (`PageSettingsGrid`, `page_settings/index.blade.php`). The grid of an Orders company is
unchanged (tested).

Hidden for an Appointments company, because each one only works on orders (shipping, delivery, J&T or order encoding):

| Hidden | Why |
|---|---|
| `botcake.flow.shipping`, `flow.on_delivery`, `flow.in_transit` | Chatblast flows sent on order shipping and delivery events |
| `template.shipping`, `field.message` | the shipping message template and its field |
| `test_psid`, `test_ok` | the Chatblast shipping-flow test send |
| providers `order_encode`, `telesms` | order encoding and TeleSMS order texts |
| chatbot fields `price`, `quantity`, `item_name_in_jnt_dashboard`, `shop_details`, `fill_up_form`, `loop_3_form`, `after_order_(img_)N` | the order-taking fields of the shop flow |

The view's "Chatblast flow" group and the detail row's Chatblast flow and Shipping template sections are hidden too.
The Orders-only check column shows "—".

Kept (shared): page, flow, AI, replies and tokens.

Added per page (group "Booking"), edited in the cell and checked by `BookingSettings::cell`:
- Booking on/off;
- slot step;
- horizon (days);
- minimum notice (minutes);
- reminder lead (minutes);
- a "Services and staff ›" link to `/bookings/setup?page=`.

**Chatbot custom fields the booking flow uses.** "Create booking flow" makes them through the steps' `save_to`, the
existing mechanism. Names are normalized by `ChatbotVars::norm`:

| Field (as stored) | From |
|---|---|
| booking date, booking day | AI date step |
| booking service | AI service step |
| booking staff | AI staff step |
| customer phone | send and wait |
| booking times, booking count, booking first | the open-times row |
| booking answer, booking reply, booking time | the time offer, the reply, the picked time |
| booking `<key>` (for example "booking preferred branch") | one per custom field of the page's services (at most 20) |

Amendment files (not committed): `C:/mira/mira/projects/likha/handoff/412-bookings/AMENDMENT-1.md` and `AMENDMENT-2.md`.

## Commits

```
c2c1a213 fix(bookings): 412 keep one-company reads, registries and fixtures in step
21eb24a0 feat(bookings): 412 calendar opens the day given in the address
553d0335 feat(bookings): 412 calendar and setup screens, menu link and business type box
08faf7e5 feat(bookings): 412-2 booking flow saves staff, phone and the service fields
5adbfdeb feat(bookings): 412-2 page settings grid for appointments companies
bbd64d2e feat(bookings): 412 ready-made API sources and the booking flow template
19db9e72 feat(bookings): 412 identity API routes for the bot
b7a137ed feat(bookings): 412 flow API, reminders and the refusal reason on table steps
830997f8 feat(bookings): 412 tables, business type, open times and booking services
795b0f57 docs(plans): 412 bookings plan
df1670c6 docs(specs): 412 bookings spec
```
