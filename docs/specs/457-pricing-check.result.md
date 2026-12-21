# 457: Pricing check per page — result

Branch `feat/457-pricing-check` from origin/main d4f03af9. Nothing pushed, nothing released.

## Commits
- `fa3cf335` docs(specs): 457 pricing check per page (the spec, verbatim)
- `20eb5e43` feat(chatbot): 457 pricing check in the promo analysis answer (price, SF, misc fee, total, first shown, red checks)
- `1b6e2e72` feat(chatbot): 457 Pricing (AI) column in the Page settings list
- `45cdff39` feat(owner-private): 457 Pricing (AI) column on the Page Summary, read once for all rows
- `70fa0138` test(owner-private): 457 re-pin the Marketing Summary answers and shared renders for the Pricing (AI) column
- `fc5813c8` test(company): 457 re-record the one-company SQL fixture for the owner private pricing read
- this file

## Files changed
| File | Change |
|---|---|
| app/Services/Chatbot/PromoAi.php | New answer shape and prompt, `VERSION` p1 → p2, `parse()`, `cleanPricing()`, `firstShown()`, `pricing()` (the view), `checks()`, `pricingByPage()` (one read for /owner/private); per-stage `misc_fee` |
| app/Services/Chatbot/PageSettingsScreen.php | `summaries()` reads the stored `analyst.promo_ai` in its existing single query; each list row gets `pricing` |
| public/js/chatbot-pages-list.js | "Pricing (AI)" column after Product (desktop row, phone card, help text); pure `pricingLines()` exported on `window.CbPagesList` |
| app/Support/OwnerPrivateColumns.php | Column `pricing_ai` ("Pricing (AI)", sort `pricing_ai_checks`) after `promo` |
| app/Http/Controllers/OwnerColumnSettingsController.php | `pricing_ai` in `DEFAULT_VISIBLE['owner_private']` and `PLACED_AFTER_PREVIOUS` |
| app/Services/OwnerPrivate/OwnerPrivateRead.php | `withPricing()`: adds `pricing_ai` and `pricing_ai_checks` to each item-summary row when the answer goes out (next to `withDaysRunning`) |
| resources/views/owner/private.blade.php | The `pricing_ai` cell template, `pricingLines()`, the `cellValueFor` case |
| tests/Feature/Chatblast/PricingCheck457Test.php | New (6 tests): answer shape and prompt, bad/partial answers, FREE and misc, first_shown order, each red check, not analysed yet and the one re-ask |
| tests/Feature/Chatblast/PricingList457Test.php | New (4 tests): list row states, query count, the script in node, company isolation (list and owner read) |
| tests/Feature/OwnerPrivate/PricingColumn457Test.php | New (4 tests): rows carry the check, one read for all rows, catalog/default/per-role/saved order/settings page, the cell and `pricingLines()` in node |
| tests/Feature/Chatblast/PromoAiTest.php, PromoAiCompanyTest.php, tests/Feature/OwnerPrivate/SummaryDaysTestCase.php, SharedPagesBasePinTest.php, fixtures/395/*.json (13), tests/Feature/Company/368m/OneCompanySqlTest.php and its fixture | Changed assertions, listed below |

No new table, no migration, no schema change.

## The AI answer and the prompt
Same single question per page, same model, key, cost log (chatbot_content_answers, kind promo) and "only when the text changed" rule. `PromoAi::VERSION` is now `p2`, which is part of the text hash, so each page is asked once more (see open items).

The prompt now also asks, per stage, for `misc_fee` (every charge other than the item price and the SF — handling, insurance, COD or service fee and the like — added up; 0 when stated free; null when none), and for one `pricing` object for the page. The answer shape:

```json
{"stages": {"main_flow": {"price": 199, "sf": 99, "misc_fee": null, "total": 298, "sf_shown": true, "quote": "..."}, "...": {}},
 "pricing": {"price": {"amount": 199, "quote": "..."}, "sf": {"amount": 99, "quote": "..."},
             "misc_fee": {"amount": null, "quote": ""}, "total": {"amount": 298, "quote": "..."}}}
```

- "FREE" (any case) is 0; text or a negative amount is rejected.
- An answer without a complete `pricing` object (all four keys, each with `amount`) is stored as failed ("Analysis failed", with the error and time).
- A quote that is in no stage text is replaced by the existing "no quote" mark.
- `first_shown` is worked out in code from the same answer: the first of Main flow, Loop 1, Loop 2, Loop 3 whose `sf` or `misc_fee` is not null; else "Not shown".
- The stored result adds `pricing` (four amounts with quotes, plus `first_shown`); each stage gains `misc_fee`.

Red checks (read only, no auto-fix), in this order:
1. `Total X ≠ COD Y`: the stated total (or price + SF + misc when no total is stated) against the page's COD from its PRICE botfield, as the order reads it (`ShopDetails::price`).
2. `Price + SF[ + Misc] = S ≠ Total T`.
3. Different prices or totals stated in different stages (the existing per-stage comparison, now adding the stage's misc fee to a computed total).

A page with no result, or with a result from before 457, shows "Not analysed yet".

## Where the column appears
| Screen | Column | Settings |
|---|---|---|
| Page settings list `/chatbot/pages` (spec 421 list) | "Pricing (AI)" after Product: Price, SF, Misc, Total (hover = the quote), "First shown: …", the red checks, "Analysed …"; also on the phone card | Always shown |
| `/owner/private` Page Summary | "Pricing (AI)" (`pricing_ai`) after Promo, same lines; sorts by the number of red checks | `/owner/column-settings/owner-private`, settings key `owner_private_cols`, id `pricing_ai`: on for the CEO by default, off for the other roles until ticked; a saved order gets it right after Promo |
| `/chatbot/pages/table` Promo (AI) cell | Unchanged, still works (PromoAiTest) | — |

The Marketing Summary site read (spec 395 key `marketing-summary`) returns the item-summary answer, so its rows gain `pricing_ai` and `pricing_ai_checks` too (additive).

## Query counts (sqlite tests)
- `/chatbot/pages-api/list`, 30 pages: 21 queries without any analysis and 21 with every page analysed. The analysis comes in the list's existing page_settings query (an extra `orWhere`), so the count before 457 was the same 21.
- `/owner/private/item-summary`: 1 page 66 queries, 4 pages 50 queries (the second request is warmer); page_settings reads 3 in both, of which the pricing read is 1. Before 457 it is one query fewer (the pricing read), the same for any number of rows.
- No AI call on any page load: the tests fake OpenAI to fail the test if it is called.

## After release
`php artisan chatbot:promo-analyse --queue` once, to fill the new fields for every page.

## What the bot copy needs
- Copy `public/js/chatbot-pages-list.js` byte for byte. `public/js/chatbot-pages-ui.js` is unchanged.
- Contract: request unchanged; the response is additive — each list row (pages-api list, and the identity API rows built by `PageSettingsScreen::summaries`) gains a `pricing` object. No field was removed or renamed.
- Nothing to copy for /owner/private (site only).

## Changed existing assertions
| Test | Change | Why |
|---|---|---|
| PromoAiTest `answer()` fixture | adds `'pricing' => self::PRICING` | the new answer shape requires `pricing`; an answer without it is now failed |
| PromoAiTest `test_S_377_4` | the `clean()` result includes `'misc_fee' => null` | each stage now carries `misc_fee` |
| PromoAiCompanyTest fake answer | adds a `pricing` object | same as the fixture |
| SummaryDaysTestCase `normal()` | leaves out `pricing_ai` and `pricing_ai_checks` | added when the answer goes out from the stored analysis, not from the days; PricingColumn457Test checks them |
| SharedPagesBasePinTest `BASE` | `/owner/private` and `/owner/column-settings/owner-private` re-pinned | the new cell, `pricingLines()`, the `cellValueFor` case and `pricing_ai` in the lists; without those the renders give the old pins |
| Company/368m fixtures/one-company-sql.json | re-recorded | the owner private summary sends one new statement, the pricing read (once with the company rows switch off, once on); nothing else changed |
| fixtures/395: index-ceo, index-ceo-as-marketing, index-moic, index-marketing, items-ceo-30, items-ceo-30-refresh, items-ceo-30-async, items-ceo-30-as-marketing, items-marketing-30, items-moic-7, items-ceo-1, items-ceo-30-partial, items-ceo-rts-save | re-written | compared with the answers on the base code: without the 457 additions every body is the same. data-marketing and daily-ceo fail on the base code too and were left as they were |

## Tests
- New: PricingCheck457Test 6 tests / 69 assertions, PricingList457Test 4 / 42, PricingColumn457Test 4 / 41; all pass.
- Full suite (`C:\tools\likha-prun.sh`, 12 jobs, 469 units): 12,107 tests, 11 failures in 8 units on the first run.
  - 10 are the known base-d4f03af9 failures: ExampleTest, ItemTableFitScriptTest, ChatbotDataSpeedTest S_207_9, CopyValuesScreenTest S_343_4, CopyValuesServerTest S_343_3, Read395PinTest data-marketing and daily-ceo, MarketingSummaryPerfTest (2), AstraReplayCommandTest S_31_3 (parallel only).
  - 1 was caused by 457: Company/368m OneCompanySqlTest pins every statement of the owner private summary and saw the new pricing read. Re-recorded (only that statement added, with the company rows switch off and on); the 368m folder now passes, 23 tests.
- After that fix: no new failures against the base.

## Open items
- Width: the list's minimum widths now add up to about 1200px; the bot's list area is about 1100px, so it may scroll sideways there.
- One column on /owner/private (all five values in one cell), not five separate columns; say if separate columns are wanted.
- `first_shown` is derived from the per-stage amounts of the same answer, not asked separately, so it always follows stage order.
- COD: `ShopDetails::price` takes the first number of the PRICE text, so a multi-option price like "1 box - 499" reads as ₱1 and the Total ≠ COD check turns red there.
- Ad groups are not priced separately; the check is per page.
- The version change makes the next save sweep or daily run ask again for every page that already has a result (about one question per page, the same cost as `--queue`).
- Saved /owner/private snapshots show an empty Pricing (AI) cell (the snapshot view has its own cell list, not changed).
