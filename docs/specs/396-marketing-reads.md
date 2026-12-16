# 396 / 099 Section 4: Marketing read pages in the bot

## Scope
Read classes + bot screens, same columns, filters, totals, charts and order as the site page, for:
1. Ads Daily Output (/ads_manager/daily-output, AdsDailyOutputController — "pure SELECT"; D, D-1 and 14-day reads over ads_manager_reports).
2. CPP timeline and hourly totals (/ads_manager/cpp timeline view cpp_timeline.blade.php and the hourly totals; reuse the existing CppRead from spec 388 — its bounds: 31 days, 4 s, 200k rows). The bot's CPP screen exists (bot spec 091): add the timeline/hourly parts to it.
3. Retrieve (/pancake/retrieve2, PancakeRetrieve2Controller — read + export). The export: a signed download streamed from the site through the bot (no file kept in the bot), or, if streaming through the shared read endpoint is not possible within its 1 MB cap, a short-lived signed site URL — pick one and explain.

## Stories (cases become tests)
- S-396.1 Each key returns the same rows/totals as the site page for the same made-up data and filters (pin test per page); site page answers unchanged; role whose site menu hides the page → refused; other company's data never returned; caps and time limits enforced.
- S-396.2 Retrieve export: same file content as the site's export for the same filters; no file stored in the bot.
- S-099.1 Screens match the site (screenshots side by side); linked users whose role may see the page only; switch off → 404.
- S-099.2 Site error/timeout → error state.
