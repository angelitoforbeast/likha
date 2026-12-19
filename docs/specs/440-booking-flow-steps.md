# 440 — Booking flow: the AI steps that read a value answer with the value only; Taglish texts

## The bug

A Messenger test of a page's booking flow made by "Create booking flow" (`app/Services/Bookings/BookingFlow.php`
`graph()`) failed at the last step. The AI step that picks the time (save_to `booking_time`, prompt "The open times are:
{{booking_times}}. Answer with the one time the customer pic…", gpt-4o-mini, max_tokens 60, history 10) was sent the
chat's old order conversation (history 10) and answered like the chatbot ("Salamat po! Nakapag-book na ako ng check-up
para sa inyo. Narito ang detalye: … Oras: 9:00 AM …", cut at 60 tokens). That paragraph was saved as `booking_time`;
"Booking: book" got it as the time; `OpenTimes::time()` (regex `^(\d{1,2})(?::(\d{2}))? ?(am|pm)?$`) refused it; the
customer got "Sorry, I couldn't book that: Time: a time like 9:00 AM." The date, service and staff AI steps have the same
settings and the same risk. Field names with spaces are fine (`ChatbotVars::norm`).

## Stories

- **440-1** The AI steps that read a value (date, service, staff, the time pick, and the retry pick) use history 0 (the
  reply is `{{last_input}}` and the lists are in the prompt) and end their prompt with an instruction to answer with the
  value only (e.g. "Answer with the time only, like 9:00 AM, nothing else." / "NONE" when unclear — keep each step's
  existing none/unclear handling). The steps that write to the customer (the offer, the retry message) keep history.
- **440-2** Defensive parse: the book/open-times inputs take the value when the AI still adds words: `OpenTimes::time`
  accepts a reply that contains exactly ONE time (e.g. "9:00 AM po", "Oras: 9:00 AM") and refuses when it has none or
  more than one different time; same idea for the date only if the date parser has an equally simple fix (else leave it
  and say so). Never pick between two times.
- **440-3** The flow's customer-facing texts in the template are Taglish by default (e.g. "Pakibigay po ng mobile number
  ninyo para ma-contact namin kayo tungkol sa appointment.", "Ano po ang concern ninyo?" (per custom field: "Pakisagot
  po: <label>"), "Pasensya na po, walang bakanteng oras para sa {{booking_service}} sa {{booking_day}}. Pumili po ng
  ibang araw.", "Booked na po kayo: {{booking_service}} sa {{booking_day}}, {{booking_time}} …", "Pasensya na po, hindi
  po namin na-book: {{booking_error}} …"); the AI offer step tells the model to answer in Taglish unless the customer
  writes in another language. They stay editable per page in the flow editor (each page's flow is its own copy): the
  owner's set texts win (nothing overwrites an existing flow).
- **440-4** A way to update an EXISTING booking flow made from the template: an artisan command
  `bookings:refresh-flow {page} --company= [--dry-run]` that rebuilds the page's linked flow graph from the current
  template + the page's current services/staff/fields, ONLY if the flow is still a booking-template flow (named
  "Booking – <page>" and its booking steps present) AND the owner hasn't edited it since it was made (compare to its
  first version row; if edited, refuse and say so). It publishes a new version (version row with note), keeps the same
  flow id and link. Dry-run prints the old vs new step list.
- **440-5** Tests: the template's value steps have history 0 and the value-only instruction; Taglish texts;
  `OpenTimes::time` accepts "9:00 AM po"/"Oras: 9:00 AM", refuses "9:00 or 10:00", ""; a full flow-engine test where the
  AI fake returns a chatty answer containing one time books successfully; refresh-flow refuses an edited flow, updates an
  unedited one (same id, new version), dry-run writes nothing.

## Done when

- Tests fail before / pass after where new; Bookings412 (FlowTemplateTest etc.), BookingSetup436, PageType438 tests pass;
  the full suite has no new failures.
- Result in `docs/specs/440-booking-flow-steps.result.md`: file:line, evidence, suite, and the exact refresh command to
  run for the page "Tech Flask Ph" of company likha.
- No migrations.
