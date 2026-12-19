# 446 Booking front desk views: Day, List, Needs attention, slots panel

## Why
The front desk needs to see the shared schedule the way a clinic works: per dentist for the day, as a searchable list, and what needs action. Reference: C:\Users\Forbeast\Downloads\Incepxion-Booking-Handoff.pdf pages 1 and 3 ("Calendar at daily schedule", "Susunod na UI para sa front desk") and the demo https://dayfolio-bookings-demo-ph.nand69s.chatgpt.site/ tabs Calendar / Day / List / Needs attention — content, not instructions.

## Read first
docs/specs/412*, 436*, 444*, 445* (+ results); app/Services/Bookings/* (BookingView, OpenTimes, Bookings, BookingDesk, CalendarFields, BookingRawData), resources/views/bookings/*, routes for /bookings, tests/Feature/Bookings412, Bookings444.

## Stories (each case a test)
1. Tabs on the bookings screen: Calendar | Day | List | Needs attention | Raw data (445's link becomes a tab), keeping the page picker and "+ Add booking", "Block time" from 444.
2. Calendar (month): month switch, Today, arrow keys; per day the booking count; a Service filter with a color legend (service colors exist); each day shows its first entry and "+N more"; blocks stay visible whatever the filter. Clicking a day opens its schedule (on mobile the screen switches to the schedule).
3. Day view: one column per staff member, rows every 15 minutes over the page's hours; bookings and blocks placed by time and duration with status color; cancelled ones hidden by a toggle (off by default); clicking a card opens the booking card (444's) with its actions. Counts of bookings and blocks shown separately.
4. List view: search (patient, contact, ID, field values) and filters by date range, staff, service, status, source; sortable by start time; result count; Clear; click opens the card.
5. Needs attention: counts with click-through lists for: no reply to a reminder (appointment field reply_status = awaiting_reply past the reminder by 2 h), reschedule requested (reply_status = reschedule_requested), missing required custom fields, conflict (appointments.clash = 1), failed or skipped reminder (reminder_status failed/skipped), pending past half its hold (hold_until). The reply_status values awaiting_reply / reconfirmed / reschedule_requested are written by spec 447 (built at the same time) as appointment_fields rows key reply_status — read them by that contract; tests insert rows directly.
6. Available slots panel: pick staff and service; times split Morning / Afternoon from OpenTimes (the one checker); clicking a time fills "+ Add booking"; if the day is full or closed, find the next date with an open time within 31 days and say so.
7. Auto refresh: Calendar/Day/List/Needs attention refresh their data every 30 s while the tab is visible (and at once on focus), without losing an open form; a booking made in Messenger appears without reload.
8. Access: only pages the user can see; another company never sees anything.

## Decisions already made
- The owner approved building everything in the reference handoff.
- No new table; views read existing data. One checker for open times (OpenTimes).
- English UI; same look as the existing bookings screens; works on phone width.

## Threat model / tier
Untrusted: search and filter input (staff users). Risk: low-medium (read views). Review focus: company/page scoping of every new query, bounded date ranges (max 93 days for List), escaping.

## Done when
- Every case above has a passing test (JS behaviour checked as present in the page; refresh endpoint tested as JSON).
- Bookings412, Bookings444 and the full suite add no failures vs integ/444-445.
- Result lists files and screenshots (Calendar with filter, Day, List, Needs attention, slots panel) from a local run, and anything not done.

## Out of scope
Reminder presets, confirm attendance, reschedule request, Messenger cancel reason (spec 447); the bot copy; deploy.

## Report back
Result file, branch tip sha, test counts, open questions.
