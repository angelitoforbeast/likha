# Plan 446: booking front desk views

Base: integ/444-445 (3bfea73a). Spec: docs/specs/446-booking-desk-views.md.

## Shape

- No new table, no migration. Every view reads `appointments`, `appointment_fields`, `booking_services`, `booking_staff`,
  `staff_hours` with `Company::scopeHost` on the statement and the page key; the page comes from `BookingDesk::page`
  (the person's pages; a page with bookings counts for reads, an Appointments page for the slots panel).
- New service `app/Services/Bookings/BookingDeskViews.php`: `schedule` (Day view), `list` (List view), `attention`
  (Needs attention), `slots` (Available slots panel). Cards come from `BookingView::cards` (444's card, same shape), so
  a click in any view opens the same card with its actions.
- New controller `BookingDeskViewsController` and four GET routes under `/bookings/data/` (schedule, list, attention,
  slots), same middleware and throttle key as the other desk reads. 447 works in BookingsController and the reminder
  code; a separate controller keeps the merge clean.
- Calendar month: `BookingView::calendar` adds two top-level keys (`firsts`: the first entry of each day under the
  service filter; `blocks`: blocked times per day, never filtered by service). The `days` shape the bot reads is
  unchanged.
- Open times only from `OpenTimes` (through `BookingView::openTimes` with the desk options). The slots panel's "next
  open date" walks at most 31 days, each through the same checker.
- Bounds: List at most 93 days and 2,000 rows read (300 cards returned); Needs attention today to +93 days, 2,000 rows;
  search text 100 characters, matched in PHP (no LIKE, no raw SQL).

## Screen

- `index.blade.php` gets only includes and three one-line hooks: `@include('bookings._tabs')`,
  `@include('bookings._views')`, `@include('bookings._views_script')`; the Raw data link moves into the tabs (same
  `id="bk-raw"`, so 445's page-picker sync keeps working); `window.bkDesk` exposes the existing state and card
  builders; `refresh()` and `drawCal()` dispatch `bk:changed` / `bk:cal`. The booking card code (447's area) is not
  touched.
- `_tabs.blade.php`: Calendar | Day | List | Needs attention (count) | Raw data, plus + Add booking / Block time when the
  day panel is hidden, and the phone "Back to month" button.
- `_views.blade.php`: Day, List and Needs attention panels, the Available slots panel, the card dialog, their styles.
- `_views_script.blade.php`: drawing (text only, `textContent`), calendar first entry / "+N more" / count / blocks,
  arrow keys, phone switch to the schedule, slots prefill of + Add booking, auto refresh every 30 s while visible and at
  once on focus, skipped while a form dialog is open.

## Tests (tests/Feature/Bookings446, base Desk444TestCase)

TabsTest (1), CalendarMonthTest (2), DayViewTest (3), ListViewTest (4), NeedsAttentionTest (5), SlotsPanelTest (6),
AutoRefreshTest (7), AccessTest (8). Then Bookings412, Bookings444, CompanyScanTest, full suite vs the base run.
