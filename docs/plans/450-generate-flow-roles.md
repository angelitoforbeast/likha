# Plan 450: Generate writes what the main flow uses

Base: 6ffac093 (live). Branch feat/450-generate-flow-roles. No migration, no new table.

## What I read in the flow (flows 1 and 1000000001, role nodes the same; only sheet and sequence ids differ)
- Start: picture, `{{Main Flow}}`, `{{Main Flow 2}}`, then n10 sends `{{Fill-Up Form}}` and waits.
- Loop 1: n20 phone prefix in last_input -> thanks, phone extract, LOOP 2; "exitloop" -> n90 clear and end; else n25 `{{Prompt 1}}` -> n100 sends `{{GPT INPUT}}` + `{{Fill-Up Form}}` and waits.
- Loop 2: n40 `{{Prompt 2}}` -> n41 GPT INPUT contains any of "Your order is all set" / "Order Confirmed" (case-insensitive) -> n42; "getcxd" -> n42; "exitloop" -> n90 (clear and end, NOT n42); else n101 sends GPT INPUT, 10 min silence -> n42. The closing reply that hits n41 is never sent to the customer.
- n42 extract -> n114 upload -> n115 Astra -> after-order sequence -> LOOP 3 -> n45 sends `{{Loop 3 Form}}` -> location rapport reply -> n104 "exitloop" ends, else n60 `{{Prompt 3}}`.

## Design
1. `GenerateRoles` (new class, app/Services/Chatbot): the fixed role frames of Prompt 1/2/3 (code-owned, so page details or AI output can never change them), the exact exit phrase `Thank you po! Your order is all set`, the exit markers the flow checks, the Loop 3 Form template (Taglish, po, `{{first_name}}`, `{{CXD}}`), the product facts block, and `clean()` that strips exit markers and section markers from untrusted text.
2. PageGenerate (Orders pages): the main AI call no longer writes prompt_1..3 or loop_3_form. A separate "prompts" call (after the built-in and own-field calls) writes one product guide (the knowledge part); each prompt = frame + facts + cleaned guide + closing rules, at most PROMPT_MAX = 20,000 characters (live working prompts are 11k-18k). The guide is capped at KNOWLEDGE_MAX = 12,000 and the call's max output is PROMPT_TOKENS = 6,000 (12,000 characters at about 3 characters per token, plus room for the JSON). `PageGenerateAi::limit()` sets the max output for the next call without changing `ask()`'s signature (test fakes override it). Appointments pages keep today's behaviour (their booking flow is another flow).
3. Price: written `₱499 - 1 box / ₱899 - 2 boxes` (amount first): ShopDetails::price and PageContentCheck::peso read the first amount; each " / " part reads to its own amount. The editor's Generate form and the list cell read both shapes.
4. `{{Fill-Up Form}}`: ChatbotVars::lookup falls back to the name with "-" read as a space, so the key fill_up_form answers when no label matches; used by interpolate, sheetCell, PageContentCheck::fill and the flow-field check (usedKeys, unknown names).
5. Marker: page_settings.source = 'generate' on rows saved from a Generate result. Save takes `generate` (the token) per change; the site checks the token's result (same person, company, page) has that key with that exact value before it marks it. The editor fields carry `generated`; the screen shows a "From Generate" tag. The old grid and the Forbeast field API no longer read this source as "via Forbeast".
6. Safety: in the Generate result, an AI-written field whose current value was written by hand comes unticked (the user ticks it to replace; Use + Save as today); empty or Generate-written values come ticked. Nothing is saved by Generate itself; no existing row is touched by this release.
7. Hints: Fill-up form and Loop 3 form hints and the Forbeast field notes say what the flow does with them (English).

## Tests first (tests/Feature/Chatblast/PageGenerate450Test.php, PageGenerate450ScriptTest.php)
One test per story case (S_450_1 .. S_450_9), each failing before its code. Existing 421/424 assertions that encode the old roles (price shape, prompt/loop 3 texts from the main call, call counts, built-in fields ticked with a value) are updated to the new behaviour and listed in the result.

## Bot check
Read-only: forbeast-wt122 at 7cb85f4a.
