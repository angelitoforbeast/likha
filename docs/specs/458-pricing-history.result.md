# 458 result: History of a page's Pricing (AI) analysis on screen

Base: origin/main aca791f8 (spec 457-1). Branch feat/458-pricing-history. Not pushed.

## Step 0 (was it already there?)
No. The analysis rows (page_settings analyst.promo_ai, one row per run, the old ones inactive) had no screen:
- /chatbot/pages-api/history and /chatbot/history (botfield History) read provider `chatbot` only.
- /chatbot/changes (Page settings > ⋯ > History) reads provider `chatbot` and the Botcake/Forbeast setup keys only.
- The old grid (/chatblast/page-settings) leaves the analyst provider out of its rows; its /history JSON would return the
  raw inactive JSON if called by hand, but no screen links to it.
- The page editor (/chatbot/pages/{page}, chatbot-page-editor.js) does not show the analysis, so the link is on the list only.

## What was built
- `PromoAi::history($page)`: the latest 50 runs (HISTORY_LIMIT), id order newest first; each run's pricing lines are
  `PromoAi::pricing()` checked against the PRICE botfield of that run's time (the newest PRICE version written before the
  run and not replaced or cleared before it; at most 200 PRICE versions read). Two bounded reads, no AI call, no write.
- `PageSettingsApi` action `pricing-history` (GET), through `withPage` (the viewer's listed pages: company, and team with the
  org chart switch on). Another company's page, by name or page ID: 404 "This page is not on your list." as `page`/`values`/`row`.
- List cell: a "History" link under the Pricing (AI) cell (desktop row and phone card) of a page with a stored analysis
  (`pricing.at`); it opens "Pricing (AI) history": per run "Analysed <at>", Current badge, "Analysis run · saved <time> · <model>",
  the 457 cell's lines (red checks, amber warnings), the failed error, and "Stage quotes" in a `<details>`. No Restore.
  The botfield Restore (/chatbot/restore) already refuses an analyst row (422); tested.
- No new table, no schema change; labels in English.

## Files
- app/Services/Chatbot/PromoAi.php (HISTORY_LIMIT, HISTORY_PRICES, history())
- app/Services/Chatbot/PageSettingsApi.php (action `pricing-history`)
- public/js/chatbot-pages-ui.js (CbUi.pricingHistoryLink, pricingHistoryHtml, pricingHistoryDialog)
- public/js/chatbot-pages-list.js (3 small changes, below)
- tests/Feature/Chatblast/PricingHistory458Test.php (5 tests)

### chatbot-pages-list.js changes (the bot copies this file byte for byte)
1. Desktop row: `pricingCell(p.pricing)` -> `pricingCell(p.pricing) + U.pricingHistoryLink(p)`.
2. Phone card: the Pricing (AI) block moved out of the card's `<a>` (a button inside a link) to its own
   `<div class="mt-2.5 min-w-0">` after it, with `+ U.pricingHistoryLink(p)`.
3. Click handler: `[data-pricing-history]` -> `e.preventDefault(); U.pricingHistoryDialog(api, byName(...), pricingLines)`.
The bot also needs the new chatbot-pages-ui.js (the three CbUi functions).

## For the bot spec
- Proxy one more action of the identity API: `GET /api/gateway/site/identity/page-settings/pricing-history?page=<page name or page ID>`
  (PageSettingsIdentityController already dispatches every PageSettingsApi action; the answer is `{status, body}` as for the others).
  On the site's own screen: `GET /chatbot/pages-api/pricing-history?page=...`.
- Body shape (status 200):
```json
{"page": "Page Uno", "limit": 50, "entries": [
  {"id": 5, "current": true, "analysed_at": "2026-12-22 03:10", "saved_at": "2026-12-22 03:11", "by": "Analysis run", "model": "gpt-x",
   "pricing": {"status": "ok", "price": {"label": "Price", "amount": 199, "text": "199", "quote": "Only 199!"},
               "sf": {...}, "misc_fee": {...}, "total": {...}, "first_shown": "loop_1", "first_shown_label": "Loop 1",
               "cod": 299, "checks": ["Total 318 ≠ COD 299"], "warnings": [], "at": "2026-12-22 03:10"},
   "stages": [{"key": "loop_1", "label": "Loop 1", "mark": "sf", "quote": "…", "source": "…", "price": 199, "sf": 99, "misc_fee": 20, "total": 318}]},
  {"id": 3, "current": false, "analysed_at": "2026-12-21 03:10", "saved_at": "…", "by": "Analysis run", "model": null,
   "pricing": {"status": "failed", "text": "Analysis failed", "error": "The AI did not answer.", "at": "2026-12-21 03:10"}, "stages": []}
]}
```
  `pricing` is exactly the list row's `pricing` (PromoAi::pricing). Errors: 404 `{error}` (page not on the list), 403 (no
  /chatblast right), 405 (not GET).

## Tests
- PricingHistory458Test: 5 tests pass (newest first for 3 runs with the COD of each run's time; no Restore and the
  botfield Restore refuses the row; another company's page 404 by name and ID; bounded: 11 queries for 3 runs and for 60
  runs, 50 entries shown; the link renders in the cell, the dialog draws each run, the list wires it).
- Also passing: PricingList457Test, PricingCheck457Test, PromoAiTest, PageSettings4214Script, PageSettings421bScript,
  PageType424Script, ReplaceImageLink433Script (54 tests).
- Full suite (likha-prun.sh, 12 jobs, at a5f0aa2d once C: had 3.2 GB free): 470 units, 12,114 tests, 667,943 assertions,
  30 skipped. Failing: 11 tests in 8 units, all known base failures: ExampleTest, ItemTableFitScriptTest,
  ChatbotDataSpeedTest S_207_9, CopyValuesScreen S_343_4, CopyValuesServer S_343_3, Read395Pin S_395_1 (2 data sets),
  MarketingSummaryPerf (2), AstraReplay S_31_3 (parallel only), SequencePoolThroughput BP_2_H (load flake).
  AstraReplayCommandTest (19 OK) and SequencePoolThroughput BP_2_H (OK) pass when run alone. No new failures.

## Bot copy
- public/js/chatbot-pages-ui.js blob fbf031b775edf8e2bd4dfa3799ddd846ee575fba (base aca791f8: 619a0336)
- public/js/chatbot-pages-list.js blob 1edcda196a56aaddfb3ec7fae11095bf9a53ae12 (base aca791f8: 3b5e46b6)
