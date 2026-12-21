# 456 result: Generate fills fixed templates

Branch `feat/456-generate-templates` (base `origin/main` 8b3bfab6). Nothing has been pushed or released, and no page was regenerated.

## Commits

| Commit | Part |
|---|---|
| 793dc8ae | docs(specs): 456 spec |
| 77192f6c | the template engine and the house templates data file |
| 4e1bf318 | the price modes and where the shipping fee first shows (amendments 456-1..3), and the data-only migration |
| fb156cfc | Generate fills the house templates on Orders pages: AI slots, locked Loop prompts, photo picks, the saved form |
| 58ab8256 | the new "written by hand" rule and the new Generate form and dialog |
| 87351b65 | Platform: the Generate templates editor and the shipping fee setting per company |
| 78e0d820 | full-suite fixes: the company's steps come with the estimate; scan reasons; the 424 hand-rule assertions |
| 6a3442a0 | docs(specs): 456 result |
| 37b529f4 | 456-4 parts 1–4: the team's own values kept, own business rules for public companies, the customer's name and details in the Loop 3 Form, one "Shipping Fee:" label |
| 9448182a | 456-4 part 5: texts read naturally (real discount, whole-phrase cuts, "2 PCS", the split sentence) and the sample file |
| 760e7ab6 | this result, updated for 456-4 |
| 85b52cae | 456-5: the % OFF rounded to the nearest 10, its test, and this result |
| 4e1e4c59 | 456-6: the fee step on opening is the saved one or the company's default, its test, and this result |
| eb3824bd | 456-7: Pure Selling amount and quantity, the held-back fee kept out of the AI's texts, the wider forbidden list, a 0 fee is free, template bytes, bulk skip, the setting read once |
| a0dc5778 | this result, updated for 456-7 |
| bedeb918 | 456-8: the all-in page price is a hint, never the item price; the COD before and after in the review |
| (last) | this result, updated for 456-8 (finding 8 corrected) |

## Amendments (verbatim, part of the spec)

Amendment 456-1 (owner, 2026-12-21; save verbatim beside the spec as handoff text in your result, and treat it as part of the spec). It replaces the "Two template sets" and "Which set a company uses" decisions.

| Change | Who / why |
|---|---|
| ONE template set for every company: the house templates extracted from the HTML, wording kept (no separate neutral "standard" set). | Owner: the promo wording is not what is company-specific |
| What is company-specific is how the shipping fee shows. A company setting (e.g. generate.shipping_display = upfront \| later), default upfront. "later" = today's house behaviour: in the paid-shipping layouts the Main Flow and sequences don't print the fee amount (e.g. "🚚 Plus Express Delivery") and the fee appears only later (Loop 3 Form "+ ₱X Shipping Fee", TOTAL). "upfront" = the Main Flow (and every templated text that shows a price) shows the shipping fee amount right away next to the price (e.g. "₱X + ₱Y shipping fee"), and the Loop 1 price answers say the fee too. | Owner: public companies keep "+ shipping", but no hidden shipping: it must show at once in the Main Flow |
| Ship with likha and incepxion set to "later" via an idempotent data-only migration (writes the setting rows only when absent); every other company, including new sign-ups and the public server, gets "upfront". The platform admin can change it per company. Pure Selling (free shipping) and per-piece + minimum quantity stay available to every company. | Same |
| Tests: a new company's Main Flow in Flexible/Current Setup with a fee shows the fee amount; Likha/Incepxion's doesn't until the Loop 3 Form; totals and COD agree in both. | Proof |

Continue with everything else as specified.

Amendment 456-2 (owner, 2026-12-21; part of the spec, record it in the result). Refines 456-1.

| Change | Who / why |
|---|---|
| Where the shipping fee amount first shows is chosen PER GENERATE on the form (saved with the page's generate inputs), with three choices: "Main Flow" (shown at once, next to the price), "Loop 1" (Main Flow and sequences don't print the amount; the Loop 1 prompt's price/shipping answers state it), "Order confirmation" (amount only in the Loop 3 Form "+ ₱X Shipping Fee" and TOTAL, today's house behaviour). | Owner: "minsan sa first loop ko to gusto mailagay" — sometimes he wants the fee to appear in Loop 1 |
| The company setting from 456-1 now decides which choices a company may pick: Likha and Incepxion (set by the data-only migration) may pick any of the three, default "Order confirmation"; every other company (new sign-ups, public server) gets only "Main Flow" (the choice is fixed and shown read-only). Server-side validation refuses a hidden choice for a company that isn't allowed it. | Public companies: no hidden shipping |
| Tests: each of the three choices for Likha (where the amount appears and doesn't); a non-allowed company posting "Loop 1" or "Order confirmation" is refused and its Main Flow shows the fee; totals and COD agree in all cases. | Proof |

Amendment 456-3 (owner, 2026-12-21: "settable kung saang loop magsasabi" — settable in which loop the fee is said). Refines 456-2: the per-Generate choice of where the shipping fee amount FIRST shows has four values: Main Flow, Loop 1, Loop 2, Loop 3 (Loop 3 includes the Loop 3 Form "+ ₱X Shipping Fee"/TOTAL; today's default). From the chosen point on, every later part states it (e.g. Loop 2 chosen → Main Flow, sequences and Loop 1 don't print the amount; Loop 2 and Loop 3 prompts and the Loop 3 Form do). The Loop 3 Form TOTAL always shows the fee whatever the choice. Likha/Incepxion may pick any of the four (default Loop 3); other companies are fixed to Main Flow. Tests: one per value for Likha; refusal for a non-allowed company. Record it in the result.

**How it was built.**
- The company setting is the app_settings row `company.<co>.generate.shipping_display`. Its values are `upfront` (the default, fixed to Main Flow, read-only on the form) and `later` (may pick Main Flow, Loop 1, Loop 2 or Loop 3; the default is Loop 3).
- The choice for each Generate is `shipping_show` on the form, and it is saved in `gen_inputs`.
- The site refuses a later step for an `upfront` company with "This company shows the shipping fee in the Main Flow: the fee cannot be held back to a later step." The test company is `acme`.
- Before the chosen step:
  - the messages print no fee amount (the paid layouts show "🚚 Plus Express Delivery");
  - in Loop 1 and Loop 2, `DELIVERY_FEE_MESSAGE` stands in for the fee, and in Loop 2 `Shipping_Fee` is replaced by it.
- From the chosen step on, `DELIVERY_FEE_MESSAGE` becomes "Plus ₱X shipping fee po.".
- The Loop 3 prompt and the Loop 3 Form always state the fee and the TOTAL.
- The "standard" set and its review text are gone (456-1).

Amendment 456-4 (owner, 2026-12-21: "basta ayusin mo na maganda yung pagkakagenerate" — he left these to the reviewer's judgment; record them in the result as reviewer decisions). Same worktree/branch, test-first, no push.

| Change | Why |
|---|---|
| 1. Hand rule: on a page never generated (no generate marker), a value already saved that differs from the new one stays UNTICKED with "Written by hand: tick to replace", and Select all skips it — as amendment 421b-2. Keep the new rule only for values that were generated before and then edited. Update tests. | Don't overwrite the team's own text without asking |
| 2. Business-rule defaults from the staff tool (FREE Lifetime Warranty, monthly raffle, "Strictly no refunds and returns.", assistant "Mae", any other policy/persona default): defaults only for companies whose shipping setting allows hidden shipping (Likha, Incepxion). For every other company these fields start empty and are required where the template needs them (clear English field error), so no invented warranty/raffle/policy reaches a public company's customers. | Public pages must not claim policies they didn't set |
| 3. Loop 3 Form keeps the customer's name and details: add `{{first_name}}` and `{{CXD}}` back as variables at the natural place in the confirmation (e.g. greeting by name, then the details block before the price lines), for every company. List it as the one exception to "same as the staff tool" in the result. | The customer must see the details they confirm |
| 4. Double label: Loop 2 "Shipping Fee: Shipping Fee: ₱80" → one label (fix the template/variable so the label appears once). | Clean output |
| 5. Quality sample: add docs/specs/456-generate-samples.md with the full generated texts (Main Flow, Main Flow 2, Fill-Up Form, Loop 3 Form, Seq 1–20, and the price/shipping lines of Loop 1/2) for one realistic product ("Rechargeable Mini Fan", ₱299 -> e.g. 2 pcs) in three cases: Likha + Current Setup + fee first shown at Loop 3; Likha + Pure Selling; a new company + Flexible Offer (fee upfront). AI slots: write plausible Taglish slot texts by hand in a test fixture (no live AI call) that obey the limits and forbidden list. Check the texts read naturally: no doubled lines/labels, no empty bullets, no leftover {{placeholders}}, prices/totals consistent; fix the templates/engine where they don't. | Owner wants the output to look good |

Then rerun the Generate tests and the affected units, and the full suite once at the end (compare with base 8b3bfab6 as before). Reply with commits, totals and the sample file path.

**Reviewer decisions (456-4).**

1. **Hand rule, per field.** See "The written by hand rule" below. A field Generate never wrote, whose saved value differs from the new one, is the team's own: it comes unticked with "Written by hand: tick to replace" (`hand` and `keep` set), and Select all skips it. A field Generate wrote and a person then edited is a hand value as in 456 (unticked, but Select all still ticks it). The rule is decided per field, not per page, so one Generate of one field no longer makes the page's other own fields replaceable.
2. **Business rules for public companies.**
   - The house defaults apply only to a company whose `generate.shipping_display` is `later` (Likha, Incepxion). For every other company these fields start empty, show "(needed)" and are required: `DELIVERY_TIMEFRAME`, `DELIVERY_COVERAGE`, `DELIVERY_AREA_RESPONSE`, `COURIER_NAME`, `WARRANTY_OFFER`, `WARRANTY_CLAIM`, `WARRANTY_RESPONSE`, `REFUND_RETURN_POLICY`, `OPEN_POLICY_NAME`, `OPEN_BEFORE_PAYMENT_RULE`, `OPEN_BEFORE_PAYMENT_POLICY`, `PREORDER_OPTION`, `LEGITIMACY_RESPONSE`, `LOYALTY_REWARD_RESPONSE`, `SPECIAL_OFFER_RESPONSE`, `STOCK_URGENCY`, `ASSISTANT_NAME` (`GenerateOffer::HOUSE_ONLY`). Each appears in at least one Loop prompt.
   - An empty one is refused with 422 on `vars.<KEY>`: "Fill in <label>: this company has no default for it." The editor gets `default: ''` and `required: true` for them.
   - Three house words were literal text in the tool's locked Loop prompts, not variables: "You are Mae," and "Ako po si Mae," (Loop 3), and "Confirm the discounted promo price and raffle entry." (Loop 1). They are now `{{ASSISTANT_NAME}}` and `{{RAFFLE_ENTRY_POINT}}`. `RAFFLE_ENTRY_POINT` is " and raffle entry" only when the loyalty answer mentions a raffle. For Likha and Incepxion both render the tool's exact words; the byte-for-byte test maps them back.
3. **Loop 3 Form: the one exception to "same as the staff tool".** Both layouts greet by name and list the details before the price lines: "Salamat po, {{first_name}}!" / "Salamat po sa inyong order, {{first_name}}! 🎉", then "Order Details 📦" / "📦 𝐎𝐑𝐃𝐄𝐑 𝐃𝐄𝐓𝐀𝐈𝐋𝐒" followed by `{{CXD}}` and a blank line, then "Promo Price:". These two are the flow's own placeholders, filled when the message is sent, and they are the only `{{…}}` left in any generated text.
4. **One "Shipping Fee:" label.** Loop 2 had "Shipping Fee: {{Shipping_Fee}}" and the tool's value "Shipping Fee: ₱80". `GenerateOffer::prompt()` renders every Loop prompt and replaces "Shipping Fee: {{Shipping_Fee}}" with the label once (a leading "Shipping Fee:" in the value is dropped), so the output is "Shipping Fee: ₱80". The house value is unchanged, so other places that use it keep reading well.
5. **Samples and what was fixed after reading them.** `docs/specs/456-generate-samples.md` is the output of `PageGenerate456SamplesTest`, from the hand-written slots in `tests/Fixtures/456/sample_slots.json`. The test fails when the file is out of date (`WRITE_456_SAMPLES=1` writes it again). Fixes made after reading the texts:
   - **The Main Flow's discount.** The tool always printed "🔥 70% OFF TODAY ONLY 🔥", also with no regular price. It now shows the real percent (rounded to the nearest 10 since 456-5) (`GenerateOffer::discount`, regular price against the offer, rounded) and the crossed-out price, both only when the regular price is above the offer; otherwise neither line. Same words as the tool when the discount is 70%.
   - **Cut slot lines.** A line slot over its word limit was cut by the template in the middle of a phrase ("… KAHIT NASA LOOB NG"). The slot is now cut at the same word count when it is cleaned, and words that cannot end a line ("ng", "sa", "na", "at", "and", "the", …) and a trailing comma are dropped (`GenerateSlots::words`).
   - Main Flow 2: "minimum 2 PCS" (the tool had "2PCS"). Loop 3 Form (paid): "…being processed. Hintayin lang…" (the tool ran the two sentences together).
   - The fixture's follow-ups now match each one's role and fixed heading (the first draft was one step off).
   - Checked by the test on every text of the three cases: no `{{` except the two above, no doubled line or label, no empty bullet, no double space, no line ending in ":" outside the Fill-Up Form, every amount is one of the case's amounts, free shipping never says "Plus Express Delivery" or a fee, the COD price starts with the total, and the Main Flow shows the fee only when it is upfront.

Amendment 456-5 (owner, 2026-12-21: real percent, but "kahit almost tugma, ex 41 or 39% → 40%"). Record it in the result. Same branch, test-first, no push.

| Change | Why |
|---|---|
| The "% OFF" line, for every company: compute the real discount from Price Before and the current price, then round to the NEAREST 10 (39→40, 41→40, 67→70, 72→70, 24→20, 26→30; exact x5 rounds up, e.g. 25→30). Shown only when Price Before is set and higher than the price and the rounded value is at least 10; otherwise no % line and no crossed-out price (as now). | Clean numbers that still match the real discount |
| Tests for the examples above, plus the no-discount case. Refresh the samples file (WRITE_456_SAMPLES=1) and its test. | Proof |

Then rerun the Generate tests and the samples test (not the full suite unless something outside Generate changes). Reply with the commit and totals.

**How it was built (456-5).** `GenerateOffer::discount` rounds the real percent, `(1 − price / Price Before) × 100`, to the nearest 10, with an exact 5 rounding up. It rounds the real value as it is, not a whole number first, so 24.6% gives 20 and 25.0% gives 30. Under 10 after rounding (below 5% off), there is no % line and no crossed-out price. The test `test_S_456_5_the_discount_is_rounded_to_the_nearest_ten` covers every example above, plus 35→40, 85→90, 5→10, 4%→none, the same price, Price Before under the price, and no Price Before, and checks the Main Flow lines for 39% and 4%. The samples file did not change: its cases are 40.08% and 50.08%, so they show 40 and 50.

Amendment 456-6 (reviewer's decision, bug found by the bot copy; record it in the result). Same branch, test-first, no push.

| Change | Why |
|---|---|
| In public/js/chatbot-page-generate.js the form is painted before the estimate answer with the company's allowed shipping steps arrives; the shipping-step select is then read-only with only "Main Flow", and when the answer arrives the script reads the form back (formFrom) and Main Flow sticks. Result: Likha/Incepxion open on Main Flow instead of their default Loop 3, and a page's saved step (e.g. Loop 2 in gen_inputs) is lost. Fix: the first read after the steps arrive must not take the shipping step from the placeholder select; use the saved step if allowed, else the company default (Loop 3 for "later" companies, Main Flow otherwise). The server must also not default a missing/invalid step to Main Flow for a "later" company without the form having sent it — check and state. | Owner wants Likha/Incepxion to hide the fee by default; a silent Main Flow shows it |
| Tests (JS/script test the 450/456 way, and a feature test if the server side changes): Likha opens on Loop 3; a saved Loop 2 stays Loop 2; a fixed-Main-Flow company stays Main Flow. Rerun the Generate tests. | Proof |

**How it was built (456-6).**
- `public/js/chatbot-page-generate.js` (`chatbot-page-editor.js` is unchanged):
  - New `arrivedShow(saved, offer)`, exported on `CbGenerate`: the saved step if it is in the company's `choices`, else `default_show`.
  - When the estimate brings `generate_offer`, the handler keeps `form.shipping_show` from before `read()` (the saved step from `gen_inputs`, or '' when there is none) and then sets `form.shipping_show = arrivedShow(show, offer)`. The old check, which kept any allowed value including the placeholder's `main_flow`, is gone.
  - `read()` skips the fee step select while the company's steps are unknown, so a Generate pressed before the estimate arrives sends the saved step or nothing (and the site picks the default), never the placeholder's Main Flow.
- **Server: no change needed (checked).** `GenerateOffer::of()` uses `shipping_show ?: defaultShow($co)`, so a missing or empty step is Loop 3 for a `later` company and Main Flow otherwise. `GenerateOffer::errors()` refuses an unknown step and a held-back step for an `upfront` company with a 422; it never turns either into Main Flow. Already covered by `PageGenerate456OfferTest` (Likha with no step → `loop_3`; `loop_9` → 422).
- Test: `PageGenerate450ScriptTest::test_S_456_6_the_fee_step_on_arrival_is_the_saved_one_or_the_companys_default` (node):
  - Likha with no saved step opens on Loop 3;
  - a saved Loop 2 stays Loop 2, and a saved Main Flow stays Main Flow;
  - a company fixed to the Main Flow stays Main Flow, whatever was saved;
  - an unknown step falls back to the company's default;
  - source checks for the handler's order and for `read()` skipping the placeholder.

Amendment 456-7 (reviewer's decisions after an independent review of 8b3bfab6..4e1e4c59; record in the result). Same branch, test-first, no push. Fix each with a test that fails before:

| # | Change | Why |
|---|---|---|
| 1 | Pure Selling promo price: require a clean amount field (digits, optional ₱ and commas) separate from the free-text selling line; `price` saved for SHOP DETAILS must always parse with ShopDetails::price; discount() uses that amount, never a digit inside free text (GenerateOffer.php ~200, 258). | "Buy 1 Take 1 ₱299" gave an empty COD and "100% OFF" |
| 2 | Pure quantity: don't take the first digit of the bundle text (GenerateOffer ~267, 290); use an explicit quantity field (default 1, required ≥1), shown as "PC"/"PCS" correctly. | "BUY 1 TAKE 1" saved quantity 1 |
| 3 | Hidden fee leaking: when the fee first shows after Main Flow (Loop 1/2/3), nothing written before that point may state the fee or a fee-included total — including comment_reply_* and comment_pm and any other field the main AI call still writes. Give those calls the price without the fee and add the fee-free check to their output. | Owner: Likha/Incepxion hide the fee until the chosen loop |
| 4 | AI slot forbidden list: also catch "P299"/"Php 299", bare amounts next to price words ("299 lang", "299 na lang"), and shipping phrases ("libreng padala", "free delivery", "shipping"); apply the same to the details filter (GenerateSlots.php:28, 158). Drop/regenerate a slot that fails, as for other forbidden words. | No prices in AI text |
| 5 | Zero fee: a shipping fee of 0 in Current/Flexible is treated as free shipping (free layouts), never "+ ₱0". | Clean output |
| 6 | Bulk Generate on pages without gen_inputs: don't fire a request that is sure to 422; skip those pages with a clear English reason in the bulk list ("Open Generate on this page once to set its price mode"), or prefill from gen_inputs when present. State which. | No silent bulk failures |
| 7 | Template size: validate by bytes (≤ 60,000 bytes UTF-8) with a clear error, not chars, so a save never hits "data too long". | No 500 |
| 8 | Check (no change unless broken): what `quantity` and `promo` held before 456 for a typical page vs now ("2", "2 PCS PROMO"), and every downstream reader (order encode / J&T / macro / ShopDetails / sheets). If any reader changes behaviour, keep the old shape for that column and list it. | Order flow must not change |
| 9 | Perf: memoize GenerateOffer::display() per request/company; companies.blade.php must not query per row (one read for all companies). | Public server scale |

Then rerun all Generate tests, the script tests, the order-encode/ShopDetails tests touched, and the full suite once (compare with base 8b3bfab6). Reply with commits, totals, whether chatbot-page-generate.js / chatbot-page-editor.js changed, and finding 8's answer.

**How it was built (456-7, commit eb3824bd).** Every item has a test that failed before the fix: `PageGenerate456ReviewTest` (8 tests), two new tests in `PageGenerate450ScriptTest`, and one in `PlatformGenerate456Test`.
1. **Pure Selling promo price.** `GenerateOffer::errors()` accepts only an amount: digits with an optional ₱, thousands commas and up to 2 decimals, above 0 (`pureAmount`). Anything else is refused with "Type the promo price as an amount, e.g. 299 or ₱1,299 (what the customer pays; the offer goes in its own field)." The offer, bundle and selling line stay free text in their own fields. The saved `price` is `₱<amount> - <offer>` and always parses with `ShopDetails::price`; the test checks this for every accepted shape. `discount()` gets that amount. The form's label is "Promo price, an amount (what the customer pays)", and the form's `hasPrice` uses the same rule.
2. **Pure Selling quantity.** There is a new field, `pure.quantity`: "Quantity per order", default 1. When it is typed it must be a whole number of at least 1, or the form gets "Type the quantity per order: a whole number of at least 1." `Quantity` and the basics read it, never a digit of the bundle, so "BUY 1 TAKE 1" with quantity 2 gives `2` and "2 PCS". It is saved in `gen_inputs`. A saved form from before 456-7 has no quantity, so it gives 1 until the field is filled.
3. **Held-back fee.** When the fee first shows after the Main Flow, the main and own-field AI calls get "Price: <price without the fee> for <qty> (COD; the shipping fee is added later: never state a shipping fee amount or a total with it)".
   - Each text they write (not the templated ones; the after-order texts come after the order, so they are not checked) goes through `GenerateOffer::leaksFee`. That check reads every amount after ₱, P or PHP, the total with the fee as a bare number, and the fee as a bare number next to a shipping word.
   - A text that states either is not offered: "The AI stated the shipping fee before Loop N: Regenerate it." A picture's words that state it are replaced by the product name.
   - From the Main Flow on, nothing changes: the total and the fee are allowed.
4. **Forbidden list.** The new `GenerateSlots::PRICES` covers:
   - ₱, P or PHP with an amount ("P299", "P 299", "Php 299", "php299"), and amounts in pesos;
   - a bare amount of 2 or more digits before "lang" or "na lang", or after "only", "for", "presyo", "price" or "halaga";
   - "shipping", "SF", "COD", "cash on delivery", "libreng padala/delivery/shipping/hatid", "free delivery/padala" and "delivery fee".
   The slots' forbidden list and the details filter both use it. A slot or detail that fails is dropped, so the slot gets the template's fallback and the detail stays empty. Phrases like "Isang pindot lang" and "24 oras na presko" still pass.
5. **Zero fee.** A shipping fee of 0 in Current Setup or Flexible Offer sets the free wording ("FREE SHIPPING", "FREE SHIPPING po."), so every layout is the free one: "🚚 FREE SHIPPING FEE NA!", "Shipping Fee: FREE", no "Plus Express Delivery", never "₱0". The COD is the price alone ("₱118 - 2 PCS PROMO").
6. **Bulk Generate: both.** A page with a saved Generate form (`gen_inputs`) starts from it. That was already the case, because `formFrom` reads it; the test now checks it. A page without one is skipped before any request, with "Open Generate on this page once to set its price mode." The check is the new `bulkSkip` (exported, tested in node).
7. **Template size.** `GenerateTemplates::MAX` is now 60,000 bytes (UTF-8), checked with `strlen`; it was 50,000 characters. The error is "At most 60,000 bytes (bold letters and emoji count as 4): this text has N." The `page_settings.value` column is TEXT (65,535 bytes).
8. **Finding (no change).** See "Finding 8" below.
9. **Scale.** `GenerateOffer::display()` keeps each company's value for the current request. The cache is tied to the request object, so a new request, or `forget()`, reads again; `setDisplay()` updates it. The new `displays($slugs)` reads many companies in one query. `companies.blade.php` calls it once before the rows, and each row reads from it; the test checks for one query covering every company, and that each row still shows its own value.

**Finding 8: `quantity`, `promo` and `price` before and after 456.**

| Key | Before 456 (8b3bfab6) | Now (Current ₱299 × min 2, fee ₱80, offer "2 PCS PROMO") |
|---|---|---|
| `price` | The typed price options (several joined by " / "), no shipping field. **On live pages it is the all-in total** (item + shipping = Loop 3 TOTAL = the order's COD), e.g. `₱139` = ₱99 + ₱40 fee (checked read-only on 15 Likha and 15 Incepxion pages, 2026-12-22) | `₱678 - 2 PCS PROMO` (item total + fee, the same all-in shape) |
| `quantity` | The form's free text as typed (`2`, `2 pcs`) | `2` |
| `promo` | The form's free text as typed | `2 PCS PROMO` |

The readers:
- `ShopDetails::price`/`part`; order encode (`LiveOrder`, `Parse::itemPrice`, `Encoder`); the J&T payload; the macro check (`MacroOutputController`, `MacroChecker`); the Likha sheet import; Telesms; Forbeast order PUT; `PageContentCheck`; and the flow placeholders `{{PRICE}}`, `{{QUANTITY}}` and `{{promo}}`.
- Every one still parses all three values. The bare `2` reads better than `2 pcs` did: the macro's `QUANTITY:\s*(\d+)$` now matches, but it isn't used there.
- **No column needs its old shape.** Two points, after the live check:
  - **The COD amount: no change on live pages** (corrected after the live check). An earlier version of this table showed a "before ₱598" for the example; that came from a test fixture, not a live page. Live pages already save the all-in total, which is what 456 saves (item total + fee), so the order's COD, the J&T COD and `PageContentCheck`'s PRICE keep their meaning. The risk was the form's prefill: see 456-8.
  - **Pure Selling's quantity.** It came from a digit of the bundle text, so "BUY 1 TAKE 1" gave 1. Item 2 fixes that with its own field.
Amendment 456-8 (live data check, read-only, 2026-12-22: on every page checked, 15 Likha and 15 Incepxion, the saved `price` is the ALL-IN total = Loop 3 TOTAL = item + shipping = order COD, e.g. ₱139 = ₱99 + ₱40 fee; ₱199 = ₱99 + ₱100). Correct finding 8 (its "before ₱598" was a fixture, not live). Test-first:

> On a page without gen_inputs (all live pages today), when Generate opens, what does the form prefill as the item price / promo price from the saved `price`, `quantity`, `promo` values? If it prefills the all-in ₱139 as the item price and then adds the ₱40 fee, the new COD becomes ₱179 (double shipping). Required: never prefill the item price from the saved all-in `price` for pages without gen_inputs — leave the price fields empty (required) with a hint showing the current saved price ("Current price on this page: ₱139 (all-in, used as COD)"), so staff type the item price and fee themselves; and the review dialog must show the old vs new COD/price row clearly so a change is visible before Save. Test: page with price "₱139 - 1 pc" and no gen_inputs → form price fields empty, hint shown; after entering ₱99 + ₱40 fee → saved price ₱139.

**What it was and how it was fixed (456-8).**
- **The risk was real.** Without `gen_inputs`, `formFrom` set Current Setup's price per piece to the first amount of the saved `price` (₱139), with an empty fee field. Typing the ₱40 fee would have saved ₱179. Quantity came from the first digit of `quantity` (a count, not a price), and Pure Selling's offer from `promo` (words, not a price). Neither of those could double the fee.
- **The form (`public/js/chatbot-page-generate.js`):**
  - Without a saved form, every price field starts empty: per piece, shipping fee, Flexible's item price, and the Pure Selling promo price. They are required (`hasPrice`).
  - The page's current price is shown above the price fields: "Current price on this page: ₱139 (all-in, used as COD). Type the item price and the shipping fee: the COD becomes their total." The new `codOf` reads it the way SHOP DETAILS does.
  - A page with a saved form still starts from its saved amounts.
- **The review:** a line above the rows (`codChange`) shows the COD before and after. When it is the same it reads "COD stays ₱139." in green. When it changes it reads "The COD changes from ₱139 to ₱179. Check the price before you Save." in amber. The price row itself is still in its group.
- **The server was already right:** a page priced "₱139 - 1 pc" with ₱99 + ₱40 typed saves "₱139 - 1 PC PROMO", the same ₱139 COD. It is now tested (`PageGenerate456ReviewTest::test_S_456_8_…`).
- **Tests:** `PageGenerate450ScriptTest::test_S_456_8_the_all_in_price_is_a_hint_never_the_item_price`. It checks that the fields are empty and the hint holds ₱139, that a saved form keeps ₱99, and the COD before and after for both cases. It failed before the fix. `test_S_450_4` changed its assertion: the per-piece price was '499' from the saved price and is now '' with `page_price` '₱499'.

## Where the templates live and how to edit them

- **Data file:** `resources/generate/house.json` (40 entries plus `loop_keys` and `source_hashes`). It was built from the staff tool's own text. `tests/Fixtures/456/loop_templates.json` keeps the tool's Loop prompts, and they are checked against the tool's SHA-256.
- **Edits:** page_settings rows on the platform's reserved page `_all` (`Company::ALL_PAGE`), provider `generate_template`, key `house.<entry>`. A price-mode prompt is written as `house.prompt_1.mode.pure`. An edit overrides the file's text for every company.
- **Screen:** Platform > Default flow (`/platform/page-defaults`), section "Generate templates". It is for platform admins only, on the platform host only (404 on likhaaitech.com).
  - Pick an entry, edit it and Save. Reset goes back to the file's text, and the old row stays as history (inactive, with `replaced_at` set).
  - Saving the file's own text, or an empty text, is also a reset.
  - A message template that does not parse is refused with "The template cannot be read: …". The Loop prompts and AI questions are plain text and are not parsed.
- **Shipping setting per company:** Platform > Companies (`/platform/companies`), column "Shipping fee in Generate", choices "Main Flow only (the fee shows at once)" (`upfront`) or "Any step (Main Flow, Loop 1, Loop 2 or Loop 3)" (`later`).
- **Code:**
  - `GenerateTemplates` is the store.
  - `GenerateTemplate` is the engine:
    - `{{var|filters}}`
    - `{{#if a&&!b}}…{{#else}}…{{/if}}`
    - `{{#f filters}}…{{/f}}`
    - `{{>part}}`
    - filters: upper, bold_sans, bold_serif, strike, punch:N, emoji_prefix:X, bang, take:N, emoji, strip:CHARS, dot, pad:a;b;c
  - `GenerateOffer` holds the price modes, the variables and the shipping rule.
  - `GenerateSlots` holds the AI slots, the word limits and the forbidden list.
- Pages change only when someone clicks Generate in a page's editor and then Save. Editing a template changes no page.

## House template list (field → structure)

| Entry | Structure |
|---|---|
| main_flow (01) | Bold 😱 headline from the hook slot (10 words). Crossed-out regular price, if given. Price block per mode: per-piece and minimum quantity, or offer total; shipping "🚚 Plus Express Delivery", or "+ ₱Y shipping fee" when the fee shows from the Main Flow, or FREE SHIPPING. Promo name. Bold product hook (9 words). 4–6 benefit bullets (slot). Bold closing (8 words). Order prompt. |
| main_flow_2 | Short body slot (at most 700 characters) with the price line and promo (the same shipping rule). |
| fill_up_form | The tool's Fill-Up form ("Paki-fill out nalang po nito…": name, number, address, quantity). No variables except the item. |
| loop_3_form | "✅ Order Confirmed!" summary: item, quantity, promo, subtotal, "+ ₱X Shipping Fee" or FREE SHIPPING, bold TOTAL (COD). The total always includes the fee. |
| seq_1 … seq_20 | Each of the tool's 20 follow-ups with its own layout. They are built from the parts hook, product, price, promo, ship and cta plus the intro and bullets slots, as in the tool. A follow-up past 20 uses the 20 again in turn. |
| part.hook / part.product / part.price / part.promo / part.ship / part.cta | The shared lines of the follow-ups (bold, uppercase and emoji filters as the tool). |
| default.seq_cta | The tool's fallback closing lines, used when the AI gave no cta. |
| prompt_1, prompt_1@flexible, prompt_1@pure | The Loop 1 prompt per price mode (the tool's text). |
| prompt_2 | The Loop 2 prompt (one text for all modes, as in the tool). |
| prompt_3, prompt_3@flexible, prompt_3@pure | The Loop 3 prompt per price mode. |
| ai.slots, ai.details | Our questions to the AI: the slots with limits and the forbidden list, and the product-detail autofill. Both are editable like the rest. |

The rendered texts were compared with a PHP port of the tool's builders: 3 offers × 3 slot sets, 180 renders, all equal (`PageGenerate456TemplateTest`). Every literal of the tool's JS appears in the templates. The only new wording is the fee lines that 456-1..3 need: " SHIPPING FEE, ", "🚚 TOTAL: ", "🚚 + ".

**Fields Generate writes that keep today's behaviour (no template).**
- comment_reply_1..3 and comment_pm.
- after_order_1..4 and their pictures after_order_img_1..4 (the AI's choice of photo, as before).
- The company's own fields (421b).
- The Appointments page type is unchanged: its fields are still written freely, as in 424.

## Variable mapping (HTML → ours)

The Loop prompts use the tool's own `{{NAME}}` keys. Each one is filled from the Generate form:

| Tool key | Ours (form) |
|---|---|
| Item_Name | Product name |
| PRICING, F_PRICING, LowerPrice, PRICE_PER_PIECE, Quantity, BUNDLE_QTY, CF_BUNDLE, Upload_Price, Shipping_Fee | Price mode amounts (the tool's `values()` per mode). Current: per piece × minimum quantity, + shipping. Flexible: item price, quantity, shipping. Pure: promo price, offer, bundle, per piece. |
| PURE_SELLING_LINE, PURE_QTY_RULE | Pure Selling: selling line (default "<offer> for ₱X FREE SHIPPING po.") and quantity rule. They are new keys: the tool builds them in `pureConfig()`. |
| PRODUCT_DESCRIPTION, PRODUCT_USES, PRODUCT_BENEFITS, PRODUCT_BENEFITS_RESPONSE, PRODUCT_FEATURE, PRODUCT_FEATURE_RESPONSE, PRODUCT_SPECS, PRODUCT_VALUE_RESPONSE, EFFECTIVENESS_RESPONSE, EFFECTIVENESS_DURABILITY_RESPONSE, PERSONAL_RECOMMENDATION_RESPONSE, FEEDBACK_RESPONSE, VARIANT_TYPE, QUALITY_AUTHENTICITY_ASSURANCE, QUALITY_AUTHENTICITY_ASSURANCE_TAGALOG | Product details (15 fields). With "Let the AI fill the empty details" ticked, the empty ones are written by one AI call from the photo and name. PRODUCT_BENEFITS falls back to the page's Selling points. |
| ORDER_CHANNEL, DELIVERY_ADDRESS_TYPE, REQUIRED_CONTACT_FIELD, PAYMENT_METHOD, PAYMENT_METHOD_SHORT, PAYMENT_METHOD_MESSAGE, DELIVERY_FEE_MESSAGE, DELIVERY_TIMEFRAME, DELIVERY_COVERAGE, DELIVERY_AREA_RESPONSE, COURIER_NAME, WARRANTY_OFFER, WARRANTY_CLAIM, WARRANTY_RESPONSE, REFUND_RETURN_POLICY, OPEN_POLICY_NAME, OPEN_BEFORE_PAYMENT_RULE, OPEN_BEFORE_PAYMENT_POLICY, PREORDER_OPTION, LEGITIMACY_RESPONSE, LOYALTY_REWARD_RESPONSE, SPECIAL_OFFER_RESPONSE, PROMO_LIMITATION, STOCK_URGENCY, ASSISTANT_NAME, ASSISTANT_ROLE, LANGUAGE_STYLE, PRIMARY_LANGUAGE, MAX_REPLY_WORDS, SHORT_REPLY_WORDS | Business rules (30 fields, defaults from the tool). DELIVERY_FEE_MESSAGE is changed by the shipping rule above. |

The message templates use our names, taken from the tool's `deriveExcelBasics()`:

| Ours | Source |
|---|---|
| item, qty, qty_label, promo, promo_subtotal, final_pay, per_piece | Item_Name, BUNDLE_QTY/Quantity, CF_BUNDLE, F_PRICING/PRICING, Upload_Price, LowerPrice/PRICE_PER_PIECE |
| shipping, shipping_fee, free, paid | Shipping_Fee/DELIVERY_FEE_MESSAGE |
| fee_shown | The fee shows from the Main Flow (456-1..3) |
| regular_price | Regular price (optional, shown crossed out) |
| slot.* | The AI's slots |

The order's COD amount (SHOP DETAILS `price`) is written as "₱579 - 1 BOX PROMO": the final pay and the promo. Quantity and promo come from the same offer, so the texts, the Loop 3 total and the COD amount agree.

All values are cleaned before they go into a prompt (`GenerateRoles::clean`). Every value except the product details is collapsed to one line, so a form value cannot add a line or instruction of its own.

## Loop 2 exit phrase

The house Loop 2 prompt already contains “Thank you po! Your order is all set…”, exactly once. Loops 1 and 3 contain no exit marker. The flow roles from 450 work unchanged (the S_450_2 test checks this), so **no exception was needed**: every Loop prompt is the tool's text with only variables replaced, byte for byte.

**Exceptions to "variables only" to tell the owner.**
- The fee wording follows the owner's 456-1..3 rule. It changes only variable values, not the prompt text: `DELIVERY_FEE_MESSAGE`, and `Shipping_Fee` in Loop 2 before the chosen step.
- A value is collapsed to one line, as described above.

**Kept as the tool has them (to review).**
- The tool's value of Shipping_Fee is "Shipping Fee: ₱80". In Loop 2 the line "Shipping Fee: {{Shipping_Fee}}" therefore reads "Shipping Fee: Shipping Fee: ₱80". The staff tool does the same.
- Loop 1 has a double space in "and  ({{LANGUAGE_STYLE}})".
- The pure Loop 3 prompt keeps a sample line "𝐓𝐎𝐓𝐀𝐋: {{Upload_Price}}".

## Migrations

- `2026_12_21_456000_seed_generate_shipping_display.php` is data only and idempotent. It writes `company.likha.generate.shipping_display = later` and `company.incepxion.generate.shipping_display = later` only when each row is absent. Its `down()` deletes only rows whose value is still `later`.
- No schema change and no new table.

## The "written by hand" rule (456, refined by 456-4)

Decided per field (`PageSettingsScreen::handInfo`):
- **A field Generate never wrote** (no row with `source = 'generate'` for that key): when its saved value is not empty and differs from the new one, it is the team's own. It comes unticked with "Written by hand: tick to replace" (`hand` and `keep`), Use asks before replacing it, and Select all skips it (as 421b-2).
- **A field Generate wrote:** it is a hand value when its newest active row was saved after that field's last Generate row, by a person (`created_by` set), not by Generate. It comes unticked and Use asks, but Select all ticks it.
- Anything else comes ticked. A value equal to the new one is "Same as now".

The old rules (saved before 450, edited slightly, or saved more than 2 h after Generate) are gone.

## Tests

**After 456-7 (final run, on eb3824bd):** full suite (`likha-prun.sh`, 12 workers): 467 units, **12,091 tests**. The same 7 units fail as after 456-4: ChatbotDataSpeedTest S_207_9, CopyValuesScreenTest S_343_4, CopyValuesServerTest S_343_3, ExampleTest, ItemTableFitScriptTest and OwnerPrivate (× 4) fail the same way on base 8b3bfab6; NightRun/AstraReplayCommandTest fails only in the parallel run (alone: 19 tests OK). No failure is caused by 456. Also run green for 456-7: every Generate test file, the script tests, PlatformGenerate456Test (4) and the 78 order-encode and ShopDetails files (1,589 tests; only the PHPUnit deprecation notices they already had).

**After 456-4 (final run, on 9448182a):** full suite (`likha-prun.sh`, 12 workers): 466 units, **12,078 tests**, 7 units with failures, all known: ChatbotDataSpeedTest S_207_9, CopyValuesScreenTest S_343_4, CopyValuesServerTest S_343_3, ExampleTest, ItemTableFitScriptTest, OwnerPrivate (MarketingSummaryPerfTest × 2, Read395PinTest × 2), which fail the same way on base 8b3bfab6; and NightRun/AstraReplayCommandTest, parallel only (alone: 19 tests OK). No failure is caused by 456. Before that, these were run green one by one: PageGenerate456Test (12), PageGenerate456OfferTest (10), PageGenerate456TemplateTest (5), PageGenerate456SamplesTest (4), PageGenerate421Test (9), PageGenerate450Test (13), PageGenerate450ScriptTest (5), PageType424Test (9), PageType424ScriptTest (2), PageSettings4214Test (6), PageSettings4214ScriptTest (4), PageSettings421Test (9), PageSettingsIdentity421Test (4), CompanyScanTest (6), PlatformGenerate456Test (3), DefaultFlow441Test (8), DefaultFlow441PlatformTest (6), ImportBotcakeDefaultFlow441Test (1), BookingSetup436Test (10).

First run, before 456-4: full suite (`likha-prun.sh`, 12 workers): 465 units, **12,070 tests**, 10 units had failures. Every one was checked:
- **Also fail on a clean copy of base 8b3bfab6, with the same assertion (not caused by 456):** 9 tests.
  - ChatbotDataSpeedTest S_207_9 (61 queries on base too)
  - CopyValuesServerTest S_343_3
  - CopyValuesScreenTest S_343_4
  - Item/ItemTableFitScriptTest
  - ExampleTest
  - OwnerPrivate: Read395PinTest × 2, MarketingSummaryPerfTest × 2
- **NightRun/AstraReplayCommandTest:** failed only under the parallel run ("changes no file"). It passes alone (19 tests OK) and on base.
- **Caused by 456, fixed and rerun green:**
  - PageType424Test: the hand rule (see the changed assertions).
  - PageSettings4214Test: the editor's `page` call went over its 45-query budget, so `generate_offer` was moved to the `generate-estimate` call the dialog makes when it opens. The budget is unchanged.
  - CompanyScanTest: GenerateTemplates reads only the reserved `_all` page. Two reviewed reasons were added to `scan-allow.php`, as for DefaultFlows (441).

After the fixes, these were rerun green: PageType424Test (9), PageSettings4214Test (6), CompanyScanTest (6), PageGenerate456Test (8), PageGenerate450ScriptTest (5), PageGenerate421Test (9), PageGenerate450Test (13), PlatformGenerate456Test (3) and DefaultFlow441PlatformTest (6). The full suite was not run a second time.

New tests:
- `PageGenerate456TemplateTest`: 5 tests. The templates against the tool's builders over 180 renders, the filters, the Loop prompts byte for byte, and the Loop 2 exit phrase.
- `PageGenerate456OfferTest`: 10 tests.
  - the three modes' math and errors
  - one test per fee step for Likha (Main Flow, Loop 1, Loop 2, Loop 3), plus a refusal for a fixed company
  - the migration (idempotent, rows written only when absent)
- `PageGenerate456Test`: 12 tests (4 for 456-4: the hand rule per field; a public company's own rules, the 422 and no house words in its prompts, Likha's defaults; the Loop 3 Form's name and details; one "Shipping Fee:" label).
  - slots with limits and the forbidden list
  - prompts with variables only
  - photo picks
  - `gen_inputs` saved and the details autofill
  - Likha Loop 2 through the API
  - the refusal, and the legacy form's 422
  - template edit and reset
  - the steps and variables sent to the editor
- `PageGenerate456SamplesTest` (456-4): 4 tests. The three sample cases through `PageGenerate::fill` with the fixture's slots and every check listed under decision 5; the sample file is the current output; whole-phrase slot cuts; the computed discount.
- `PlatformGenerate456Test`: 3 tests. Template edit, refusal and reset on the platform screen; the shipping setting per company; 404 for company users and on likhaaitech.com.
- `PageGenerate450ScriptTest`: 5 new tests (the third for 456-6; the fourth and fifth for 456-7: the bulk skip, and Pure Selling's amount and quantity).
- `PageGenerate456ReviewTest` (456-7): 8 tests, one or more per item (1, 2, 3 ×2, 4, 5, 7, 9).
- `PlatformGenerate456Test`: a fourth test (456-7): one read of the shipping settings for the companies screen. The form starts from the saved form and the company's steps, every field is listed, and Select all ticks every field.

### Changed assertions (behaviour changed by this spec)

**PageGenerate421Test**
- `form()`: the Price options list became a Current Setup form (per piece ₱499, minimum 1, shipping ₱80, offer "1 BOX PROMO"). The price options are gone (price modes).
- `setUp`: it runs the `source` column migration, which is live since 2026-11-12, because the hand rule reads it.
- Test 1:
  - The AI is asked only for after_order and the comments. The templated fields are checked against the templates.
  - SHOP DETAILS price is "₱579 - 1 BOX PROMO" (was the AI's or the bare price).
  - `picture` and `seq_img_1` are the picked photos (was: one photo everywhere). There are 4 uploads.
  - The question has the price line.
- No-key test: it checks `after_order_img_1`. With no pick there is no `picture` row (was: the photo on the picture).
- Regenerate:
  - `after_order_img_3` gives one upload.
  - `seq_img_3` with a pick makes no AI call and no upload (the pick is the photo).
- 422 test: the refused key is `per_piece` (was the price options).
- Own-field calls:
  - the asked index is 2 and the call counts are [0,0,15,2] (one slots call replaces the prompts call);
  - `comment_pm` is checked instead of `main_flow` (main_flow is a template now);
  - `seq_1` has a null error.
- `form()` adds the house business rules as the company's own (the test company is `upfront`, so they are required, 456-4).
- `test_421b_2_own_fields_with_a_value_come_unticked` (456-4): `seq_1`, saved before any Generate, comes unticked with `keep`; `comment_pm`, which Generate wrote, comes ticked.

**PageGenerate450Test**
- The form is new (price mode, `vars.PRODUCT_DESCRIPTION`).
- The fake AI fails on 'CONTENT SLOTS' (was the prompts call).
- S_450_1: Loop 1 starts with the house text "General Instructions for Creative, Variable, and Affectionate Chatbot Responses" and keeps its double-space line (was the role block).
- S_450_2: prompt_2 equals the plain template plus the variables. The exit phrase appears once and hitsExit is true.
- The untrusted-input test is rewritten: the values are cleaned and put on one line inside the locked text, and nothing is added around them.
- `form()` adds the house business rules as the company's own (456-4).
- S_450_2 compares with `GenerateOffer::prompt()` (456-4).
- S_450_3: the house Loop 3 has "Shipping Fee: ₱80\n𝐓𝐎𝐓𝐀𝐋: ₱579 (COD)". The Loop 3 Form has "✅ Order Confirmed!" with the totals and no `{{` other than `{{first_name}}` and `{{CXD}}` (456-4).
- S_450_4: cases per price mode, with a `(TOTAL|𝐓𝐎𝐓𝐀𝐋)` pattern.
- S_450_5:
  - the length check is rewritten (template lengths, not the 900-character instruction);
  - a failed prompts call became a failed slots call.
- S_450_8: rewritten for the per-field hand rule (456-4):
  - seq_2 and seq_1, typed before Generate ever wrote them, are unticked with `hand` and `keep`;
  - prompt_1, generated and then edited by a person, is a hand value without `keep`;
  - main_flow_2, generated and then saved with no user, is ticked and not a hand value;
  - price and product_name saved by a person are unticked.
- S_450_9: the language style is 'Natural Taglish, mostly Tagalog' (the tool's default).

**PageGenerate450ScriptTest**
- formFrom: a page without a saved form starts in Current Setup with the first amount as the price per piece (was the price-options list).
- Select all: the old `changed().filter(… !f.hand)` code must be gone. Select all is `shown().filter(function (f) { return !f.keep; })`: every field but the team's own (456-4; the test is now `…select_all_ticks_all_but_the_teams_own`).

**PageType424Test**
- `test_424_an_orders_page_generates_as_before` (456-7): its form has a shipping fee of 0, so the question says 'Price: ₱399 for 1 PC (COD, free shipping)' (was 'shipping included').
- The form uses a price mode.
- The question's line is 'Price: ₱399 for 1 PC (COD, shipping included)'.
- `test_424_1_a_company_column_named_like_a_generate_input_stays_its_column` and `test_424_generate_on_an_appointments_page_…`: back to the original assertion (`business_name` and `branch_note` with a value come **unticked**), by the 456-4 hand rule.
- The Orders form adds the house business rules as the company's own (456-4).

**CompanyScanTest (scan-allow.php)**
- Two reasons added: `GenerateTemplates::rows` and `GenerateTemplates::save` read only the reserved `_all` page.

**Org389 / PageSettingsIdentity421Test**
- The form uses a price mode.
- `main_flow` contains PANALONG-PANALO (the house text).
- comment_pm 'Bago {name}'.
- The error check is on `after_order_img_1` (picture is a pick now).
- The form adds the house business rules as the company's own (456-4).

**PageGenerate456OfferTest / PageGenerate456TemplateTest (456-4)**
- Offer: the form adds the house business rules; the Loop texts come from `GenerateOffer::prompt()`; the leftover-variable check allows `{{first_name}}` and `{{CXD}}`.
- Template: `HOUSE_CHANGES` maps `{{ASSISTANT_NAME}}` and `{{RAFFLE_ENTRY_POINT}}` back to the tool's words for the byte-for-byte check; the loop key lists add the two keys; `withCustomer()` adds the Loop 3 Form's name and details to the tool's builder output; the builders show the computed discount (both lines only when there is one), "2 PCS" and the split Loop 3 Form sentence.

**DefaultFlow441PlatformTest**
- The route list of `/platform/page-defaults` adds `templates` and `templates/reset`.

## Story changes

1. **421 / 450 "Generate writes the page":** On Orders pages, the AI writes only named slots, and the fixed texts come from the house templates. The 450 role block and the AI product guide in the Loop prompts are gone (the Loops are the tool's text).
2. **Price:** one price mode per Generate (Current Setup, Flexible Offer or Pure Selling) replaces the free price options. SHOP DETAILS price is the final pay plus the promo. The 451 idea is superseded.
3. **Photos:** the person picks a photo, or none, for the Main Flow picture and for each follow-up. The default is none. A follow-up with a pick gets that photo without an AI call. With no pick, no picture row is written, so an older picture stays.
4. **The dialog:**
   - It lists every field Generate wrote, including unchanged ones (marked "Same as now"), each with its own Regenerate and tick.
   - Select all ticks every field but the team's own (456-4).
   - The product details the AI filled go back into the form.
5. **Written by hand:** a value the team saved in a field Generate never wrote (kept, as 421b-2), or one a person edited after Generate wrote it (see the rule above).
6. **The saved form:** Generate saves its form with the page (`gen_inputs`, Generate inputs; editor only, never a grid or Sheets column). The next Generate starts from it.
7. **A legacy form (no price mode)** is refused with 422 "Pick a price mode: Current Setup, Flexible Offer or Pure Selling."
8. **Business rules (456-4):** a company without hidden shipping types its own warranty, policies, courier, assistant name and the other rules; nothing from Likha's defaults reaches its customers.

## Open items

- **The bot copy must go out with this release.** The bot's Generate form has no price mode, so a Generate from incepxionbot would get the 422 above.
- **Existing Likha/Incepxion pages keep the tool's business rules** (Mae, the raffle, no refunds…) as defaults. Any other company that uses Generate today must fill its own rules before its next Generate (the 422 names each field).
- **The discount is now computed** (456-5: rounded to the nearest 10). A Likha page whose regular price is only a little above the offer shows the rounded real percent (e.g. "20% OFF"), not the tool's fixed "70% OFF". With no regular price, or under 5% off, there is no "% OFF" line.
- **Pure Selling pages saved before 456-7** have no quantity in `gen_inputs`, so they count 1 until the field is filled. A Pure Selling promo price saved as free text (e.g. "Buy 1 Take 1 ₱299") is now refused; the person types the amount once.
- **The page field values are still capped by characters** (`ChatbotFields::MAX_VALUE`, 50,000), not bytes. 456-7 (7) is about templates only. A generated value that is mostly bold letters is far below that.
- In the follow-ups, the fee is stated only where the layout has a price or shipping line.
- When a slot is missing from the AI's answer, or breaks the forbidden list, that slot uses the house fallback. When the slots call fails, the slotted fields show an error and are not offered.

## What the bot copy needs

- The same price-mode form: Current, Flexible and Pure inputs; regular price; the shipping step select (read-only for an `upfront` company); product details with "Let the AI fill the empty details"; business rules; photo picks per message.
- These come from the site's API:
  - `generate_offer` (modes, steps, choices, default step, business and details lists) in the `generate-estimate` response, which the dialog asks for when it opens;
  - `gen_inputs` from the page's values, to start the form from.
- The dialog's list: every field with `new` set and no error, including unchanged ones ("Same as now"); Select all ticks every field without `keep`; "Written by hand" from the site's `hand`; `details` from the result fill the form; `notes` are shown.
- The business rules: `required` entries start empty, show "(needed)" and must be filled (the site's 422 names the field).
- 456-6 and 456-7: `public/js/chatbot-page-generate.js` changed (`arrivedShow`, `bulkSkip`, the Pure Selling amount and quantity fields), so the bot needs it copied again. `chatbot-page-editor.js` is unchanged.
- The bot stores nothing new. It needs no migration and no template copy, because the site renders everything.
- The Generate templates and shipping settings are site platform screens and are not copied to the bot.
