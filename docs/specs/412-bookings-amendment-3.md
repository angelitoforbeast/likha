# 412 Bookings, amendment 3 (owner's answers, 2026-12-17)

Applies to `docs/specs/412-bookings.md` (the spec is not edited). Released together with spec 414 in the 418 release.

## a. Staff may add and change bookings by default

- The permission to see the Booking calendar and to add and change bookings is on for the staff roles out of the box,
  and can be removed per role.
- Setup stays Owner/CEO only: services, staff hours, booking settings, page type and business type.

## b. A booking made late still gets its reminder

- If the start is less than the reminder lead time away when the booking is made or moved, the reminder is sent at once.
- Otherwise the reminder is sent at the lead time, as now.
- Never twice for the same start time.
- A moved booking gets one reminder for its new time.

## c. The booking actions are flow steps

- The booking actions are steps in the existing flow editor, named in English:
  - "Booking: open times";
  - "Booking: book";
  - "Booking: change".
- They read and write the site's own booking tables directly (no outside API).
- Wherever spec 412 calls these "API" sources or similar, the steps replace them.
- The ready booking flow template uses the steps.
- The owner will build his own booking flow with them, so the editor shows, for each step:
  - every input it takes;
  - every output it gives.

## Out of scope

- The Meta/Facebook booking tag (later).
- Any bot (incepxionbot) change.
