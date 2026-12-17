# 412 Bookings: plan

Spec: `docs/specs/412-bookings.md`, with amendment 412-1 (business type per company, not per page). Branch
`feat/412-bookings` on `130dae54`. This note fixes the design details the spec leaves open.

## Company and page

- Company column: the precedent since spec 368 (368m, 368550, 368630): `host_scope VARCHAR(20) NULL` (NULL = the server's
  own company), written with `Company::hostColumns()`, read with `Company::scopeHost()`; a unique key that must hold per
  company uses `host_key` (virtual `COALESCE(host_scope, '')`). New small tables, plain `Schema::create`, plain `migrate`.
- A page is `page_key` = `Company::pageKey(name)` (lowercase, single spaces), plus `page_name` (the spelling shown). No
  Facebook id needed.
- Amendment 412-1: **Business type** is a company setting, `app_settings` through `CompanySetting` (new key
  `business_type`, per company: `company.<co>.business_type`, the server's company keeps the plain key while it is the
  only company). Values: `orders` (default, also for anything unknown) or `appointments`; the list is a constant so more
  types can be added. No per-page `page_type`. Only an Appointments company gets the Bookings menu, the booking screens,
  the booking APIs and the "Create booking flow" offer; every page of it is bookable.
- Where the CEO/Owner sets it: the site has no single company settings page; the company-level Owner/CEO page is
  `/owner/integrations` (the company's Facebook Pages). A "Business type" box goes there, and the same control is on
  `/bookings/setup` (reachable by CEO/Owner even while the type is Orders, so the switch can be made there too).

## Tables

- `booking_services`: id, host_scope, page_key, page_name, name, duration_min, price (decimal, null), color (palette key),
  active, sort, fields (JSON `[{key, label}]`), created_by, updated_by, timestamps. Index (host_scope, page_key, sort).
- `booking_staff`: id, host_scope, page_key, page_name, name, title, user_id (null), services (JSON ids; [] = all), active,
  sort, timestamps.
- `staff_hours`: id, staff_id, weekday (0 = Sunday .. 6, Carbon's dayOfWeek; null), date (null), start_time, end_time
  (null when off), off, note, timestamps. Rows of a date replace the weekday rows for that date; an `off` date row with no
  times = day off; several rows per day = split ranges.
- `appointments`: the spec's columns, plus host_scope/host_key, page_name, page_id (the Facebook page id when known, for
  the inbox link and the reminder send), clash (bool: outside the staff member's hours after an hours change), and
  `slot_hold` (1 while the booking holds its time, NULL when cancelled). Unique `(host_key, page_key, staff_id, starts_at,
  slot_hold)`: NULLs never collide, so a cancelled booking frees its time and the database itself refuses a double booking.
  starts_at / ends_at are stored as Manila local time (the app timezone is Asia/Manila).
- `appointment_fields`: id, appointment_id, key, value (text); unique (appointment_id, key).
- Page settings (`page_settings`, provider `booking`, the page's rows): `slot_step` (15), `horizon_days` (30),
  `min_notice_min` (120), `reminder_lead_min` (1440), `reminder_text`, `enabled` (on), `auto_confirm` (off: new bookings
  are pending). Missing = default.
- The flow API key: one per company, a secret row of the company's "all pages" page (`Company::allPage()`, provider
  `booking`, key `api_key`, encrypted), set or replaced by the CEO on `/bookings/setup`. One key per company because the
  table sources are per company (one source serves every page).

## Open times (`App\Services\Bookings\OpenTimes`)

For page, date (Manila), service, optional staff: eligible staff (active, offering the service; one named staff only),
each one's ranges that day (date rows, else weekday rows), minus bookings holding time that overlap (any service), minus
times before now + minimum notice, beyond the horizon, or whose end passes the range end; start times stepped by the slot
step from the range start. Without staff: the union, each time with the first free staff member by sort (the one a
booking gets).

## Flow API (`/api/bookings/flow/{open-times|book|change}`)

- Key: header `X-Booking-Key`, compared with `hash_equals` against each active company's key; the matching company is the
  caller's, and the page must be that company's and the company an Appointments one. No key / wrong key: 401 JSON.
- Rate limit per company + page (60 a minute; the open-times read 120).
- Bodies are the shape `TableApi` sends: Get row is `GET ?q={{value}}`; Insert and Update are
  `{action, column, value, fields: {...}}`.
- open-times: `q` = `page | date | service | staff` (staff optional). Answer one object, echoing `lookup` = q (the Get
  row step keeps only the rows whose lookup column equals its value).
- book: fields page, psid, customer_name, phone, service, staff, date, time, notes, plus custom field keys the service
  asks. 201 `{id, date, time, staff, service, status, lookup}`; refusals 409/422 `{error, reason}`.
- change: column `id` or `psid`, fields page, action (`reschedule` / `cancel` / `confirm`), date, time, reason. 404 when no
  booking is found (the step's "No row found").
- `TableApi`: a 4xx answer whose JSON has a string `reason` adds it (one line, at most 120 characters) to the failed note,
  so the flow's failed port can say why. The only change to the table step code.
- Ready-made sources: "Add booking API sources" on `/bookings/setup` creates the three sources (internal, the site's own
  host added to the trusted hosts, the company key as their key) or names what is missing.

## Booking flow template

`App\Services\Bookings\BookingFlow`: a graph built from existing types only (ai, get_row, condition, send with wait,
insert_row, send), checked by `FlowGraph::clean`. "Create booking flow" (per page, Appointments company, page without a
flow): creates the flow (published, named "Booking – <page>"), links it with `ChatbotPage::link`; never replaces a flow.

## Reminder

`bookings:remind` every 5 minutes (withoutOverlapping): per active company, rows with reminder_status `scheduled`,
reminder_at reached, status pending/confirmed; claim each with a conditional UPDATE (scheduled -> sending) so a row is
sent once ever; send through `ChatbotProvider::for(page)->send(..., MessagingProvider::UPDATE)`; `sent` or `failed` with
a short reason. The outbound path has no message tag parameter (RESPONSE/UPDATE only), so CONFIRMED_EVENT_UPDATE is not
sent; recorded as a decision. The sender is a class the tests replace (no network).

## Screens

`/bookings` (calendar + day panel), `/bookings/setup`, JSON endpoints under `/bookings/...` for the page's actions, the
`<x-layout>` frame. Access: `NavAccess::allows(role, '/bookings')` (CEO/Owner always), nav link "Bookings" added by a
migration (CEO visible, others hidden rows); the setup screen and settings writes are CEO/Owner only. Page picker: the
company's pages (page list + pages with booking rows), narrowed by `TeamPages::visibleTo` (spec 389; spec 411 to be wired
when it lands).

## Identity API

Under `/api/gateway/site/identity/bookings/...` (SiteIdentityGuard), same service layer as the web screens, the actor's
company and rights.
