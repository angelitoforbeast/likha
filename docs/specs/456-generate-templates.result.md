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
| (last) | this result |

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

## The "written by hand" rule (new)

A field counts as written by hand only when its newest active row:
- was saved after the page's last Generate row (the newest row with `source = 'generate'`), and
- was saved by a person (`created_by` set), not by Generate.

A page that was never generated has no hand values, so every field comes ticked. The old rules (saved before 450, edited slightly, or saved more than 2 h after Generate) are gone. A hand value comes unticked and Use still asks before replacing it, but Select all now ticks every field, hand ones included.

## Tests

Full suite (`likha-prun.sh`, 12 workers): 465 units, **12,070 tests**, 10 units had failures. Every one was checked:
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
- `PageGenerate456Test`: 8 tests.
  - slots with limits and the forbidden list
  - prompts with variables only
  - photo picks
  - `gen_inputs` saved and the details autofill
  - Likha Loop 2 through the API
  - the refusal, and the legacy form's 422
  - template edit and reset
  - the steps and variables sent to the editor
- `PlatformGenerate456Test`: 3 tests. Template edit, refusal and reset on the platform screen; the shipping setting per company; 404 for company users and on likhaaitech.com.
- `PageGenerate450ScriptTest`: 2 new tests. The form starts from the saved form and the company's steps, every field is listed, and Select all ticks every field.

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
- `test_421b_2_own_fields_with_a_value_come_unticked`: a Generate row is made first, then values are saved by a person. A value saved before any Generate comes ticked (the new hand rule).

**PageGenerate450Test**
- The form is new (price mode, `vars.PRODUCT_DESCRIPTION`).
- The fake AI fails on 'CONTENT SLOTS' (was the prompts call).
- S_450_1: Loop 1 starts with the house text "General Instructions for Creative, Variable, and Affectionate Chatbot Responses" and keeps its double-space line (was the role block).
- S_450_2: prompt_2 equals the plain template plus the variables. The exit phrase appears once and hitsExit is true.
- The untrusted-input test is rewritten: the values are cleaned and put on one line inside the locked text, and nothing is added around them.
- S_450_3: the house Loop 3 has "Shipping Fee: ₱80\n𝐓𝐎𝐓𝐀𝐋: ₱579 (COD)". The Loop 3 Form has "✅ Order Confirmed!" with the totals and no `{{`.
- S_450_4: cases per price mode, with a `(TOTAL|𝐓𝐎𝐓𝐀𝐋)` pattern.
- S_450_5:
  - the length check is rewritten (template lengths, not the 900-character instruction);
  - a failed prompts call became a failed slots call.
- S_450_8: rewritten for the new hand rule:
  - seq_2 saved before any Generate is ticked;
  - prompt_1 and seq_1 saved by a person after Generate are hand values;
  - main_flow_2 saved with no user is not a hand value.
- S_450_9: the language style is 'Natural Taglish, mostly Tagalog' (the tool's default).

**PageGenerate450ScriptTest**
- formFrom: a page without a saved form starts in Current Setup with the first amount as the price per piece (was the price-options list).
- Select all: the old `changed().filter(… !f.hand)` code must be gone. Select all ticks every field.

**PageType424Test**
- The form uses a price mode.
- The question's line is 'Price: ₱399 for 1 PC (COD, shipping included)'.
- `test_424_1_a_company_column_named_like_a_generate_input_stays_its_column`: `business_name` with a value now comes **ticked** (was unticked), because the page was never generated.
- `test_424_generate_on_an_appointments_page_…`: `branch_note` with a value now comes **ticked** (was unticked), for the same reason.

**CompanyScanTest (scan-allow.php)**
- Two reasons added: `GenerateTemplates::rows` and `GenerateTemplates::save` read only the reserved `_all` page.

**Org389 / PageSettingsIdentity421Test**
- The form uses a price mode.
- `main_flow` contains PANALONG-PANALO (the house text).
- comment_pm 'Bago {name}'.
- The error check is on `after_order_img_1` (picture is a pick now).

**DefaultFlow441PlatformTest**
- The route list of `/platform/page-defaults` adds `templates` and `templates/reset`.

## Story changes

1. **421 / 450 "Generate writes the page":** On Orders pages, the AI writes only named slots, and the fixed texts come from the house templates. The 450 role block and the AI product guide in the Loop prompts are gone (the Loops are the tool's text).
2. **Price:** one price mode per Generate (Current Setup, Flexible Offer or Pure Selling) replaces the free price options. SHOP DETAILS price is the final pay plus the promo. The 451 idea is superseded.
3. **Photos:** the person picks a photo, or none, for the Main Flow picture and for each follow-up. The default is none. A follow-up with a pick gets that photo without an AI call. With no pick, no picture row is written, so an older picture stays.
4. **The dialog:**
   - It lists every field Generate wrote, including unchanged ones (marked "Same as now"), each with its own Regenerate and tick.
   - Select all ticks every field.
   - The product details the AI filled go back into the form.
5. **Written by hand:** only values a person saved after the last Generate (see the rule above).
6. **The saved form:** Generate saves its form with the page (`gen_inputs`, Generate inputs; editor only, never a grid or Sheets column). The next Generate starts from it.
7. **A legacy form (no price mode)** is refused with 422 "Pick a price mode: Current Setup, Flexible Offer or Pure Selling."

## Open items

- **Own fields lose their 421b-2 protection on never-generated pages.** Under the new hand rule, a value the team typed into a company column (or any field) before the page's first Generate comes ticked. Select all then replaces it, and Use does not ask. This follows spec 456 (values saved before 450 count as not hand), but it is the opposite of amendment 421b-2 for own fields. The owner should confirm. If he wants it, the safer variant is: on a page with no Generate row, an own field with a value comes unticked.
- **The bot copy must go out with this release.** The bot's Generate form has no price mode, so a Generate from incepxionbot would get the 422 above.
- **The house business-rule defaults are the staff tool's own and apply to every company** unless changed on the form: "FREE Lifetime Warranty", "kahit masira, papalitan agad", monthly raffle, "Strictly no refunds and returns.", No Open Policy, assistant "Mae", J&T Express, 3–7 days. The owner should decide whether new sign-up companies get these defaults.
- "Shipping Fee: Shipping Fee: ₱80" in Loop 2 (the tool's own value, kept). To fix it, change the value or the template on the platform screen.
- The Loop 3 Form no longer carries `{{CXD}}` or `{{first_name}}` (the tool's form doesn't).
- In the follow-ups, the fee is stated only where the layout has a price or shipping line.
- When a slot is missing from the AI's answer, or breaks the forbidden list, that slot uses the house fallback. When the slots call fails, the slotted fields show an error and are not offered.

## What the bot copy needs

- The same price-mode form: Current, Flexible and Pure inputs; regular price; the shipping step select (read-only for an `upfront` company); product details with "Let the AI fill the empty details"; business rules; photo picks per message.
- These come from the site's API:
  - `generate_offer` (modes, steps, choices, default step, business and details lists) in the `generate-estimate` response, which the dialog asks for when it opens;
  - `gen_inputs` from the page's values, to start the form from.
- The dialog's list: every field with `new` set and no error, including unchanged ones ("Same as now"); Select all ticks every field; "Written by hand" from the site's `hand`; `details` from the result fill the form; `notes` are shown.
- The bot stores nothing new. It needs no migration and no template copy, because the site renders everything.
- The Generate templates and shipping settings are site platform screens and are not copied to the bot.
