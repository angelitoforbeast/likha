# 424 Page type: Orders or Appointments per page

Owner, 2026-12-18: each page has its own type; the type decides which fields the page fills (custom fields too) and
what Generate writes (a services page needs other fields than a product page). Base: site `cb40a8f2` (421b), bot
`4aa3c74f` (109b); bot spec 112. Bookings screens of the bot are on bot branch `feat/111-bookings-signup` (not merged).

## What to build

1. **Page type.** Each page has a Type: Orders or Appointments (a page setting). Every existing page of an Orders company
   is Orders; a page without a type takes its company's business type. Shown as a list column with a filter, in the
   editor header, and editable on Overview by whoever may edit page settings. Incepxion and Likha stay Orders companies.
2. **Bookings follow the page type**, not the company: the Bookings menu shows when the company has at least one
   Appointments page (an Appointments company counts too); the calendar and Setup page pickers list only Appointments
   pages; the booking APIs (calendar, setup, open times, book, change, the flow APIs) refuse an Orders page (404); a GET of
   setup or calendar with no page takes the first Appointments page the person can see.
3. **Fields follow the type.** Every field is used for Orders, Appointments or Both. Built-ins: main flow, main flow 2,
   comment replies, comment PM, prompts and follow-ups are Both, with Generate instructions by type; fill-up form and loop
   3 form are Both with type-specific content (Orders: name, mobile, address, landmark, quantity; Appointments: name,
   mobile, service, preferred date and time, notes); the After order texts are Orders, and an Appointments page has
   "After booking" texts (confirmation and reminder-style messages). Company "+ Column" fields get a "Used for" choice
   (existing ones: Both). The editor shows only the fields of the page's type; for Appointments the tabs read Services
   (for Product) and After booking (for After order).
4. **Generate follows the type.** The Appointments form asks the business name, the services (filled from the page's
   booking services: name, minutes, price), location, hours, selling points and language, and writes only the fields of
   that type (custom fields used for that type or Both; a custom field that has a value comes unticked, an empty one
   ticked). Orders pages: unchanged.
5. **Bot.** The same five scripts and UI; the bot stores nothing.

Data: a migration only if needed (safe, idempotent, adds only). Tests first: type default; menu, picker and APIs by page
type; fields shown and generated per type; Orders pages unchanged.
