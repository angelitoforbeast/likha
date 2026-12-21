# 457: Pricing check per page (Price, SF, Misc fee, Total, where they first show) on Page settings and Owner Private

## Why
The owner wants to see at once, per page, what the customer is told about money and when: Price, SF (shipping fee), Miscellaneous fee, Total, and the stage where the SF (and misc fee) is first disclosed — Main Flow, Loop 1, Loop 2 or Loop 3. Spec 377's "Promo (AI)" already reads every stage of a page (PromoStages: Ad, Main flow, Fill-up form, Loop 1/2/3 prompts as the published graph runs them, Loop 3 Form) with one cheap AI question per page (PromoAi, stored in page_settings provider analyst key promo_ai; daily run + 2-minute save sweep; chatbot:promo-analyse), but it only shows "SF first shown", the promo text and per-stage marks, and only in the old grid (/chatbot/pages/table). The owner couldn't find it in the new Page settings list (spec 421, /chatbot/pages) and wants it on /owner/private too, with its columns picked in /owner/column-settings/owner-private.

## Decisions already made (don't reopen)
| Decision | Why |
|---|---|
| Extend PromoAi's answer (same single question per page, same model/key/cost log, same "only when text changed" rule) with amounts: price (item price as stated), sf, misc_fee, total — each a number or null with the quote it came from — and first_shown (the earliest stage among Main Flow, Loop 1, Loop 2, Loop 3 where the SF or the misc fee amount is stated; one value for both). "Miscellaneous fee" = every charge other than the item price and the SF (handling, insurance, COD/service fee…); "FREE" = 0. A page analysed before 457 shows "Not analysed yet" for the new fields until its next run; after release, one queued run (`chatbot:promo-analyse --queue`) fills them. | Owner: misc fee is disclosed together with the SF for now |
| Checks shown in red: Total ≠ the page's COD (ShopDetails::price, the all-in amount); price + sf + misc_fee ≠ total; different prices/totals stated in different stages. No auto-fix, read-only. | Spot wrong pricing fast |
| Show it as a "Pricing (AI)" column (Price / SF / Misc / Total / First shown, plus the red check line and the "Analysed …" time; hover shows the quote) in: (a) the new Page settings list (/chatbot/pages, spec 421 list) so it is visible right away; (b) /owner/private, as columns selectable in /owner/column-settings/owner-private (follow how existing owner-private columns are declared and ordered; default visible for the Owner/CEO view). Keep the existing Promo (AI) cell in the table view working (it may show the new fields too). | Owner: "isama din yung column … para makita agad"; also in owner private |
| Reads stay cheap: the list/owner pages read the stored promo_ai JSON with the rows they already read (batch, no per-row query, never an AI call on page load); check query counts with a test like the existing page-load budget tests. | Pages must stay fast |
| Company isolation as every page-settings read (the viewer's own company only). Labels, buttons, errors in English. No new table, no schema change. | Owner's rules |

## Constraints
- Test-first per decision (AI answer parsing incl. bad/partial JSON → "analysis failed" state; misc_fee/FREE handling; first_shown order; each red check; the new column in the list and in owner private with the column-settings toggle; query budget; company isolation).
- The page-settings list's script is also served by the bot (incepxionbot copies the site's page-settings scripts byte for byte): keep the change inside the site's existing list script/files, and list in the result exactly which files the bot must copy and whether its request/response contract changed.
- Existing tests: change only where this spec changes behaviour; list each changed assertion and why.

## Done when
- All new tests pass; the full suite adds no new failures versus origin/main d4f03af9 (rerun any failing unit on a clean base copy to compare).
- Branch feat/457-pricing-check has the spec, the work and docs/specs/457-pricing-check.result.md; nothing pushed.

## Report back (result file)
Files changed; the new AI answer shape and prompt change; where each column appears (screens + column-settings key); query counts before/after on /chatbot/pages and /owner/private; the post-release command; what the bot copy needs (files, contract); test totals and failures.
