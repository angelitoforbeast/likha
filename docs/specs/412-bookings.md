# 412 Bookings: appointments, services, staff hours and the Booking calendar

Base: `130dae54` (spec 410). Work branch: `feat/412-bookings`.
Save this text as `docs/specs/412-bookings.md` in your first commit; fill `docs/specs/412-bookings.result.md` at the end.

## Why

Some businesses on the site take appointments (a dental clinic first), not orders. `macro_output` is for orders only. Customers book through the chatbot in Messenger: the AI step reads the date the customer asks for, the flow asks the site for open times, the AI answers, and the flow books the chosen time. Staff see and manage the bookings on a **Booking calendar** page. The bot (incepxionbot) shows the same screens later by reading and writing this site (spec 106 on the bot), so the site holds all the data and the API.

## Decisions already made (do not reopen)

| Decision | Why |
|---|---|
| No pre-made slot rows. Each staff member has a default weekly schedule; they add day-offs or different hours per date. Open times = the day's hours minus day-offs minus existing bookings, computed when asked. | Owner: pre-made slots are too complex; "per dentist, may default araw nila, sila na lang maglalagay pag dayoff". |
| Custom fields of a booking are rows (`appointment_id`, `key`, `value`), not columns. | Owner's rule: a new kind of value is a new row, never a new column. |
| A page is named by its key (`Company::pageKey`), one column; works for pages without a Facebook id. | Owner: one column, pages without a Facebook id must work. |
| The flow uses the existing table steps through the existing **API source** kind (`TableSources` kind `api`, internal, trusted host): Get row = open times, Insert row = book, Update row = change. No new flow step type. | Owner: "ang need lang naman is get row, insert, update". |
| One booking per page + staff + start time (unique index); a taken time fails the book call with a clear answer. | No double booking. |
| Times are Manila time (Asia/Manila) everywhere on screen. | Business is in the Philippines. |
| Setting a day-off or shorter hours on a date that already has bookings is allowed, but first shows the bookings it clashes with ("3 bookings on Dec 24 fall outside your hours"); after saving, those bookings are marked as clashing (a badge on the calendar and the card, and a count in the page header) until they are rescheduled, moved to another staff member or cancelled. | Owner: "may makikita silang problem/notif pag may salungat, ex: may appointment pala nun, pero maiiset niya na di siya available nun". |
| Everything here is **per page and per company**: page type, services, staff, hours, settings and bookings belong to one company's page (company + page key); the same page name in another company is a different page and shares nothing. | Owner: "per page, per company pala dapat". |
| Each page has a **Page type**: Orders or Appointments. Every existing page is Orders by default; only Appointments pages show in the booking screens' page picker and can be booked. An Appointments page gets a ready booking flow (see Flow template). | Owner: "maseset ba yung page kung anong type ng page; existing pages default as orders; meron naman appointment, para rekta yun na yung flow na magagamit". |

## What to build

### Data (migrations; company scoped like the tables added since spec 368: check how recent tables carry the company and follow that)

- `booking_services`: id, company, page_key, name, duration_min, price (nullable), color (one of a fixed palette), active, sort, `fields` (JSON list of custom field keys this service asks, with labels), timestamps.
- `booking_staff`: id, company, page_key, name, user_id (nullable, a site user), title (e.g. "Dr."), services (JSON list of service ids; empty = all), active, sort, timestamps.
- `staff_hours`: id, staff_id, weekday (0-6, nullable), date (nullable), start_time, end_time (nullable when off), off (bool), note; a row has a weekday or a date. A day may have more than one range (e.g. 9-12 and 13-17). Date rows replace the weekday rows for that date.
- `appointments`: id, company, page_key, service_id, staff_id (nullable), psid (nullable), conversation link data the inbox needs, customer_name, phone (nullable), starts_at, ends_at, duration_min (copied from the service), status (`pending`, `confirmed`, `cancelled`, `no_show`, `done`), source (`messenger`, `manual`), notes, cancel_reason, reminder_at, reminder_status (`scheduled`, `sent`, `failed`, `off`), reminder_sent_at, created_by, updated_by, timestamps; unique (page_key, staff_id, starts_at) for active statuses (design so a cancelled booking frees its time).
- `appointment_fields`: id, appointment_id, key, value; unique (appointment_id, key).
- Page settings rows (the existing per-page settings store, not a new table): slot step in minutes (default 15), how far ahead customers may book (default 30 days), minimum notice (default 2 hours), reminder lead (default 1 day before), reminder text (with placeholders for name, service, staff, date, time), booking on/off.

### Open times

`OpenTimes` service: for a page, a date, a service (duration) and optionally a staff member: each eligible staff member's ranges for that date, minus bookings that overlap, minus past and minimum-notice times, stepped by the slot step, within the booking horizon. Without a staff member: the union of times any eligible staff member is free (booking then assigns the first free one by staff sort). Unit-tested with day-offs, date overrides, split ranges, overlaps, durations that don't fit at the end of a range.

### API for the flow (internal API source)

Under the site's API routes, authenticated the way internal API sources already call the site (read `App\Services\Chatbot\TableApi` and the trusted internal hosts; use a key the CEO sets in the page settings, never a hard-coded one), rows shaped as `TableApi` reads them:
- `open-times` (Get row): input page, date (any format the AI gives that `Carbon` parses in Manila time, e.g. "2026-12-18", "Dec 18"), service name or id, staff (optional) → one row `{date, day, times: "9:00 AM, 9:45 AM, 1:30 PM", count, staff}`; no times → `count 0`, `times ""`.
- `book` (Insert row): page, psid, customer_name, phone, service, staff (optional), date, time, and any custom field keys → creates the appointment (`source messenger`, status `pending` or `confirmed` per a page setting) and its field rows in one transaction, reminder scheduled; answers the row (id, date, time, staff, status). Time taken or outside open times → a failure the step's "failed" port gets, with a short reason.
- `change` (Update row): by appointment id or the customer's next active booking on that page (psid): reschedule (date, time), cancel (reason), confirm.
Add these three as ready-made API sources the CEO can pick (or document exactly how to add them on the table sources screen), and an example flow fragment in the result.

### Page type and flow template

- A per-page setting `page_type` (`orders` default when unset, or `appointments`) in the existing per-page settings store, shown where the site edits a page's settings (and on `/bookings/setup`); English labels "Orders" / "Appointments". Nothing changes for Orders pages.
- A ready **booking flow** for Appointments pages, built from existing step types only: AI step saves the asked date to a custom field → Get row (open-times source) → AI step answers with the times → AI saves the chosen time → Insert row (book source) → send confirmation; failed port → AI says the time was taken and offers the next times. When a page is set to Appointments and has no booking flow yet, offer "Create booking flow" (one click creates it from the template for that page; never overwrites an existing flow). Read how the flow builder stores and assigns flows to pages and follow it.

### Reminder

A scheduled command every 5 minutes: appointments with reminder_status `scheduled`, `reminder_at` reached, status `pending` or `confirmed` → send the page's reminder text to the customer in Messenger through the same outbound path the chatbot's sends use (outside the 24-hour window use Meta's `CONFIRMED_EVENT_UPDATE` tag if the path supports tags; read how the site sends tagged messages), then `sent` or `failed` with the reason. A rescheduled or cancelled booking moves or turns off its reminder. One send per booking, ever (a lock and a status check).

### Screens (site look and frame; the design reference is the picture at `C:/Users/Forbeast/AppData/Local/Temp/claude/2e760ef270dbe960/2fb52c53-4be0-43eb-aa8a-499578a21e95/images/11.webp`, open it)

1. **`/bookings` Booking calendar**: title "Booking calendar", subtitle "N bookings across M days this month"; page picker (top right, pages the user may see, team pages filter of the org chart applied); "All services" filter; month grid Mon-Sun with Today and prev/next; each day shows up to one or two service chips (service color) and "+N more"; legend of services; "All times in Manila (GMT+8)". Clicking a day fills the right panel: date header ("Thursday, Dec 10", "3 Messenger bookings"), one card per booking in time order: time, duration, status badge, customer name, service (color dot), staff, collapsible Custom fields (label: value), the Messenger reminder box (when, "1 day before · Manila time", to whom, status badge, Edit reminder), View conversation (the site's inbox for that customer). Card actions: Confirm, Reschedule (picks from open times), Cancel (reason), No-show, Done, Add booking (manual).
2. **`/bookings/setup`**: Services (add, edit, order, active, color, duration, price, custom fields asked), Staff (name, title, linked user, services), each staff member's weekly hours (per weekday ranges) and a month calendar to mark day-offs or set other hours on a date, and the page settings above.
3. Menu link "Bookings" where the site keeps its page menus; access through the site's permission map like other pages (view and use), CEO/Owner always.
4. Phone: the grid becomes a compact month, the right panel goes below.

### Identity API for the bot (spec 106 builds the bot screens against this)

Signed like the other identity API routes, company from the linked account, the person's rights checked here: `GET /bookings/calendar?page=&month=&service=` (days with counts and chips), `GET /bookings/day?page=&date=` (cards), `GET /bookings/open-times?page=&date=&service=&staff=`, `POST /bookings`, `PATCH /bookings/{id}` (status, reschedule, reminder), `GET /bookings/setup?page=`, `PUT /bookings/setup/services`, `PUT /bookings/setup/staff`, `PUT /bookings/setup/staff/{id}/hours`, `PUT /bookings/setup/settings`. Write the exact request and answer shapes into the result; the bot follows them.

## Constraints

- Site repo only. Migrations run with a plain `migrate` (no `later/` needed: new small tables). Nothing changes in `macro_output` or any order table.
- Customer names, phones and custom field values are untrusted text: rendered as text only, never in logs. The open-times and book APIs refuse a caller without the key; rate-limit them per page.
- Page labels, buttons and errors in English.
- Commit messages: no attribution lines, no personal names; the spec number is allowed. Never bare `git stash`. Never open `.env`.
- Risk tier: high (customer data, Messenger sends to customers, public-facing API).

## Done when

1. Feature tests: open times (all cases above), book (ok, taken, outside hours, missing field, wrong key), change (reschedule, cancel frees the time, confirm), reminder (sent once, moved on reschedule, off on cancel, failure recorded), identity API routes (rights per role, company scope), team pages filter on the page picker.
2. Screenshots at 1440 and 390 of `/bookings` (with a day selected, seeded data like the reference) and `/bookings/setup`, into `C:/Users/Forbeast/AppData/Local/Temp/claude/2e760ef270dbe960/2fb52c53-4be0-43eb-aa8a-499578a21e95/scratchpad/shots412/`.
3. The full test suite adds no new failures against 130dae54 (runner: `bash C:/tools/likha-prun.sh <worktree> <outdir> 12`, about 7 minutes; known failures on the base: ExampleTest, ItemTableFitScriptTest, SequencePoolThroughputTest, MarketingSummaryPerfTest S_395_1/S_395_3, GatewaySendStallsTest timing under load).
4. `npm run build` passes.

## Budget

Large job. Two attempts per failing step, then stop and report.
