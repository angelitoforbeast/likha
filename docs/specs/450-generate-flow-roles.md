# 450 Page settings Generate writes what the flow uses

## Why
Generate on Page settings fills the page's texts (Prompt 1/2/3, Fill-Up Form, Loop 3 Form, prices, etc.). The main flow uses those texts in specific roles, but Generate writes them for different roles, so a page set up only with Generate may never finish an order. Live pages work only because their prompts were written by hand.

## How the main flow uses each text (flows 1 / 1000000001)
- Loop 1 (n109/n20): `{{Prompt 1}}` AI (n25, history 100) answers and leads the customer to send their order details; each reply is sent with GPT INPUT + `{{Fill-Up Form}}` (n100). Leaves Loop 1 when the customer's phone number appears in last_input, or on "exitloop".
- Loop 2 (n40): `{{Prompt 2}}` AI is the ORDER CLOSER (confirms items, price, address, totals). Leaves when the AI's reply contains "Your order is all set" or "Order Confirmed", or last_input "exitloop"/"getcxd", or 10 min of silence → n42 order extract → n114 upload_macro → n115 Astra.
- Loop 3 (n45): sends `{{Loop 3 Form}}` = the "Order Confirmed" message; then `{{Prompt 3}}` (n60) is the AFTER-ORDER chat (questions about the placed order, delivery, follow-ups). Leaves only on a typed "exitloop".

## Gaps today (PageGenerate.php at 6ffac093; lines approximate)
1. Generate never tells the AI the exit phrase; Prompt 2 is described as Q&A (~L44).
2. Prompt 3 is written as objection handling (~L45); Loop 3 Form as a resend form (~L38).
3. Prices are written "Label - 499 / …" (~L404) which ShopDetails::price reads as ₱1 or empty.
4. Each text is capped at ~900 characters (~L339); live working prompts are 11k–18k.
5. `{{Fill-Up Form}}` resolves only through its label.
6. Nothing records that a value was written by Generate.

## Stories (each case a test)
1. Prompt 1 generated = Loop 1 role: answer product questions from the page's details and guide the customer to send the Fill-Up Form details; never confirms an order.
2. Prompt 2 generated = order closer: walks through items, quantity, price from the page's prices, address and total, and when everything is complete ends its reply with exactly "Thank you po! Your order is all set" (the flow's exit phrase, kept as one exact constant shared with a test that checks the flow's Loop 2 condition still matches it). Negative: it must not use the phrase before the order is complete.
3. Prompt 3 generated = after-order chat; Loop 3 Form generated = the order-confirmed message (summary placeholders as the flow supports, Taglish, polite po).
4. Prices are written in the exact shape ShopDetails::price reads; a round-trip test: generated price text → ShopDetails::price gives the intended amounts for single and multiple items/promos.
5. Length: generated prompts may be long enough to carry the full role (cap raised to a value you justify from the live prompt lengths, e.g. 20,000 characters); the AI call's max output is set to match; a test with a long generated value saves and reads back whole.
6. `{{Fill-Up Form}}` resolves by its key, not only its label; renaming the label does not break it.
7. Each value Generate writes is marked as written by Generate (row-based, in the existing page_settings rows or their existing note/source column — no new table, no migration unless unavoidable; if unavoidable, stop and report). The Page settings screen shows which values came from Generate.
8. Safety: Generate never overwrites a value the user wrote by hand unless the user explicitly chooses to replace it (same click/confirm the screen has today, or add one); existing pages are unchanged until someone runs Generate on them.
9. Wording: page labels, buttons and errors in English; generated chat texts in Taglish with "po".

## Decisions already made
- The owner: "Generate is yung inaayos natin sa page settings … ayusin na" (fix it).
- Lean schema: no new table.
- Same UI on bot and pro: check read-only whether incepxionbot (C:\mira\mira\projects\forbeast-wt122, branch at live bot 7cb85f4a) has a Page settings Generate screen or copy of these texts; report if the bot needs a copy spec. Do not change the bot.

## Threat model / tier
Untrusted: page details typed by users (fed to the AI), AI output. Risk: medium (affects live order flows when Generate is run). Review focus: no overwrite of hand-written values, exit phrase exact, price parsing, prompt injection from page details does not change the role instructions.

## Done when
- Every case has a passing test written first; full suite adds no failures vs 6ffac093.
- Result shows one sample Generate output per field from a fixed sample page (AI stubbed or recorded), and states the bot check.

## Out of scope
Changing the flows; regenerating any live page; deploy.
