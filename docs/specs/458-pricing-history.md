# 458: History of a page's Pricing (AI) / Promo (AI) analysis on screen
## Why
The owner wants to see past values of a page's Pricing (AI) analysis (spec 457: Price, SF, Misc fee, Total, first shown, red checks, warnings; stored by spec 377 in page_settings provider analyst key promo_ai, history kept), the same way botfields like Main Flow have a History.
## Decisions
| Decision | Why |
|---|---|
| Reuse the existing botfield History UI/endpoint pattern (same look, newest first, who/when; for this row "who" = the analysis run, plus "Analysed at"). Read-only: no Restore for an analysis row. | Same as Main Flow history |
| Entry point: a "History" link in the Pricing (AI) cell of the Page settings list (/chatbot/pages) and in the page editor where the analysis is shown (if it is), opening the history of that page's analysis; each entry shows the pricing summary lines (Price/SF/Misc/Total/first shown, checks, warnings) as the 457 cell renders them, and the stage quotes on expand. | Visible where the value is |
| Same access as viewing the page (company-scoped, own company only); bounded read (latest 50 entries, id-ordered). No new table, no schema change. Labels in English. | Owner's rules |
| Keep any change to chatbot-pages-list.js minimal and list it: incepxionbot copies that script byte for byte and must also proxy the new history endpoint (list the endpoint and response shape for the bot spec). | Same UI on bot |
## Done when
Tests: history lists entries newest first for a page with 3 analyses; other company's page → 404/403 as the existing history does; no Restore; query bound; the link renders in the list cell. Full suite adds no new failures vs base (known base failures: ExampleTest, ItemTableFitScriptTest, ChatbotDataSpeedTest, CopyValuesScreen S_343_4, CopyValuesServer S_343_3, Read395Pin, MarketingSummaryPerf, AstraReplay parallel-only; load flakes SequencePoolThroughput BP_2_H, Org417 S_417_4). Full suite: `& "C:\Program Files\Git\bin\bash.exe" /c/tools/likha-prun.sh /c/mira/mira/projects/likha-wt458 /c/Users/Forbeast/AppData/Local/Temp/r458 12`, delete r458 after reading totals. Result file docs/specs/458-pricing-history.result.md with files, endpoint + shape for the bot, totals.
