# 421b Page settings fixes (owner feedback on the live page settings)

Base: site `4987b481` (contains 421, 419, 422); bot `93f53aee` (bot spec 109b). Branches `fix/421b-page-settings` (site)
and `fix/109b-page-settings` (bot).

## Spec

1. **List uses the full window.** `/chatbot/pages` has no max-width container; the table and the toolbar fill the
   window. Flow name and product show in full or wrap to two lines; the page ID stays on one line.
2. **Bot type column.** The list shows what answers for each page (Forbeast/Incepxionbot through the gateway, or
   Botcake), the same value the bulk "Replies via" uses, with a filter. The editor header shows it next to Ready/Team.
3. **Text boxes grow with their text.** Follow-ups, After order and every long text field in the editor: auto-height,
   no inner scrollbar, at least 3 lines, also on load and on a phone. The "Add step" buttons ("+ Add step",
   "+ Add step N", "+ Insert step here") are removed from Follow-ups and After order; Delete, Regenerate, drag and the
   "n of 20 used" text stay.
4. **Bug: Overview dropdowns.** Clicking a dropdown on Overview opened "Generate page content". Find the cause, fix
   every control, and test that each control on each tab opens only its own thing.
5. **Bot.** The bot copies the five scripts; same UI.

## Amendment 1

- A. The column is labelled **Bot type** (values as in 2). "Replies via" stays only in the bulk bar.
- B. **Column filters.** Each column header has a filter: Bot on/off, Bot type, Flow (pick), Status (Ready / problem
  kinds), Product (text), Team (pick), Chats today (min/max), Last edited (by person / since). They combine with search
  and the chips, show as removable chips under the toolbar, stay in the address (`f_<name>=`), and are applied by the
  site on the list's own rows (no page values are loaded to filter). Same on the bot.
- C. **Generate fills the company's own fields.** Every company-added text field (not built-in, not a Generate input,
  never a system key) is written from its name, with Was/New and its own tick. A field whose name says it is a picture
  (img, image, photo, picture, pic) or whose value is a picture link gets a template picture. The cost note stays
  measured.

## Amendment 2 (code review)

1. The company's own fields are not in the built-in call: call 1 writes the built-in fields; own fields follow in calls
   of at most 15 fields, each with the same time and token caps; the cost is the sum. A failed own-field call marks only
   its fields with the error; everything else still applies.
2. An own field (text or picture) that already has a value comes back with Was/New but unticked; an empty one ticked.
3. Auto-height never shrinks the box to measure it (it is measured in a hidden copy), so the page does not jump and the
   caret stays in view while typing in the middle of a 14,000-character Prompt 1. No inner scroll.
4. A broken `%` code in the address drops that filter; the list still opens.
5. The list ignores an older answer that arrives after a newer request.
6. The unused Add step code is removed.
7. This file and its result file are committed.
