# 456: Generate fills fixed templates; the house promo style only for Likha and Incepxion

## Why
Staff feedback on page settings "Generate" (specs 421, 450; app/Services/Chatbot/PageGenerate.php, GenerateRoles.php, public/js/chatbot-page-generate.js):
1. Values don't refresh after the first result was used (fixed fields are hidden when unchanged; values saved before 450, edited slightly, or saved >2 h after Generate count as "written by hand" and come back unticked and skipped by Select all).
2. Mainflow 01/02 don't follow the standard: today the AI writes them freely from a short brief, "too selling".
3. Follow-ups: same; the brief even asks later ones for "urgency: limited stocks".
4. No price/offer mode ("₱99 + shipping fee" vs "pure selling"); "99 + shipping fee" is reduced to 99.
5. One uploaded photo is put on Mainflow and every follow-up automatically.
6. Loop 1/2/3 prompts are rewritten whole (role block + facts + AI product guide) instead of a fixed base prompt with only variables replaced.
The staff's standard is their HTML tool: fixed templates (Main Flow, Main Flow 2, Fill-Up Form, Loop 3 Form, Seq 1–20, Loop 1/2/3 prompts) where only variables change and the AI writes only small slots (hooks, benefit bullets, closing/CTA) and never prices. Owner: fix it — but that promo house style (e.g. "70% OFF TODAY ONLY", crossed-out "Price Before", "PANALONG-PANALO") is ONLY for the Likha and Incepxion companies; other companies (sign-up / public server) must get a neutral standard set.

## Decisions already made (don't reopen)
| Decision | Why |
|---|---|
| Two template sets: "house" (extracted from the HTML, wording kept exactly, its variables mapped to ours) and "standard" (same fields, structure and variables, neutral wording: no invented discount %, no "Price Before", no fake scarcity/deadlines, polite Taglish). Mark the standard set's text in the result for the owner to review. | Owner: promo style only for Likha/Incepxion; public needs to be ready |
| Which set a company uses is a company setting (e.g. generate.template_set = house|standard), default standard. Ship with likha and incepxion set to house through an idempotent migration that writes the setting rows only when absent (no schema change). The platform admin can change it per company. | No company literal in code paths; public companies default neutral |
| Template text lives in settings rows (app settings / the reserved _all page rows already used by /platform/page-defaults), seeded from a repo data file; editable by the platform admin on Platform > Default page content (a "Generate templates" section per set) so the standard changes without a release. No new table. | Lean schema; staff can tune the standard |
| Fields with a template: Main Flow (01), Main Flow 2, Fill-Up Form, Loop 3 Form, Seq 1–N (house: the HTML's 20 with each one's own structure; standard: same count and roles), and Loop 1/2/3 prompts. Any other field Generate writes today keeps today's behaviour; list them in the result. | Scope = what the feedback names |
| Variables are filled from the form (product name, prices, quantity, per-piece price, promo/offer name, shipping, payment, warranty/policies, persona, language, and the HTML's placeholders mapped to our names; list the mapping). The AI fills ONLY named slots per template (e.g. hook, product_hook, benefits 4–6, closing; per sequence hook/intro/product_line/bullets/cta) with the HTML's word limits (cut when longer) and its forbidden list (no prices/shipping/qty/markdown in AI text; no FDA/cure/guarantee/certification claims; no "hindi ito gamot"-type disclaimers; no "the image shows"). Product-detail autofill from the photo stays optional. | Same as the staff tool |
| Loop 1/2/3: the base prompt is locked; Generate replaces only variables — nothing added, removed or reworded (no role block, no AI product guide). EXCEPTION to check: the flow roles from 450 need Prompt 2's exit phrase ("Thank you po! Your order is all set") to end the order loop. If the house Loop 2 prompt has no equivalent, keep that one line as a variable-driven line in the template at a fixed place and list it as an exception in the result (the owner must be told); don't silently change anything else. | Staff: variables only; flows must not break |
| Price mode on the form, used consistently in every text, the Loop 3 Form total and the order's COD amount (SHOP DETAILS): Current Setup (per-piece price + minimum quantity), Flexible Offer (item price + quantity + shipping fee → total), Pure Selling (final promo price, FREE SHIPPING, a selling line such as "BUY 1 TAKE 1 for ₱299, FREE SHIPPING po."). Follow the HTML's rules per mode. | Feedback 4 |
| Images: the form lets the user pick which uploaded image (or none) goes with Main Flow and with each sequence; default none. Never auto-assign one photo to everything. | Feedback 5 |
| Refresh: the review dialog lists every templated field even when unchanged, each with its own Regenerate (new AI slots only) and tick; Select all ticks every field; the "written by hand" rule applies only to values actually edited by a person after the last Generate (keep the source='generate' marker idea but don't lose it when a value was saved before 450 or >2 h later — explain the new rule). | Feedback 1 |
| The 451 idea (bare price "₱139" → "1 order = ₱139") is replaced by the price modes. | Superseded |
| Labels, buttons, errors in English; chat texts stay Taglish. | Owner's rule |

## Constraints
- Test-first: per decision, tests that fail before and pass after (set choice per company; house text equals the HTML's template with variables filled; standard text has no "Price Before"/"% OFF"/scarcity words; AI slot limits and forbidden words; loops: generated prompt == template with variables replaced, byte for byte except the documented exception; each price mode's texts, Loop 3 total and COD amount agree; image picks; dialog lists all fields and Regenerate per field; Likha/Incepxion get house, a new company gets standard).
- Existing tests PageGenerate421Test, PageGenerate450Test, PageGenerate450ScriptTest: update only where the spec changes behaviour; list each changed assertion and why.
- No change to pages until a person clicks Save in the dialog (as today). No page is regenerated by this work.
- Out of scope: the bot's copy of Generate (a separate bot spec later), any server or release work, Messenger send changes.

## Done when
- All tests above pass; full suite adds no new failures versus origin/main 8b3bfab6 (run the failing units on a clean copy of base to compare, as before).
- Branch feat/456-generate-templates has the spec, the work and the result committed; nothing pushed.

## Report back (docs/specs/456-generate-templates.result.md)
Files changed; where templates live and how to edit them; the house template list (field → structure summary) and the full standard set text for the owner to review; variable mapping HTML → ours; the Loop 2 exit-phrase finding and any exception; migrations (data-only, idempotent); test totals and failure list; story changes; what the bot copy will need.
