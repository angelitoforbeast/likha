# 443 Booking loop flow: one-loop Messenger booking

## Why
The owner designed the Messenger booking conversation as one loop instead of a chain of fixed questions: the
customer can ask, look at open times, book, change or cancel in any order, in any message. Each turn the AI only
decides what the message is, the flow does the booking work with the existing booking steps, and a second AI writes
the reply. No phone number is ever asked.

## Design
One turn: Turn start (clear the last result) -> AI "Booking decide" (one word into `booking_intent`: SAGOT,
TINGNAN_ORAS, BOOK_NA, CANCEL, PALIT_ORAS) -> Condition on `booking_intent` -> the extraction AI steps (date, service,
staff, time) and the booking step of that word (`booking_open_times`, `booking_book`, `booking_change`,
`booking_fields`) -> a Set step writes what the booking step did into `booking_result` -> AI "Booking reply" (the
reply, sent) -> a Send step with nothing to send that waits for the next message -> back to Turn start. No match
(SAGOT) goes straight to the reply.

- Built only from the existing flow-editor step types; no app code change.
- The graph is published as a flow-editor flow (a `chatbot_flows` row with a version), not shipped as app code. Creating
  it never links a page and never changes another flow; running the creation again changes nothing.
- No AI step reads the chat history (specs 440, 442); only the reply step sends. The reply step keeps spec 442's
  OPEN_RULE and says never to ask for a mobile or phone number.
- A pending custom-field question takes the next message as its answer (no decide step for that turn); custom fields
  are asked one per turn.

## Stories (tests in tests/Feature/Bookings443/)
1. The flow JSON is the builder graph exactly as the editor saves it, passes the editor's publish check, and uses only
   the existing step types; every node has its own place in the editor.
2. One loop answers, looks up open times, books, retries a taken time, moves and cancels a booking.
3. Day words from the date step (today, tomorrow, a weekday, "next monday") look up the coming day; NONE keeps the
   saved day; the service step's NONE keeps the saved service.
4. Custom fields: one question per turn, the next message is the answer, nothing pending once booked.
5. A booking without a time shows the open times; a closed day asks no custom field.
6. A replay of the live test of 2026-12-20 04:24 Manila books Tuesday Dec 22 at 10:30 with the Concern answer.

## Out of scope
Linking the flow to a page as its default; the bot (incepxionbot) copy; app code changes.
