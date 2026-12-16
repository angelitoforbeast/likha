# 397 / 100 Section 5: Shipping read pages in the bot

## Scope
Read classes + bot screens, same columns, filters, totals and order as the site page, for:
1. RTS (/jnt_rts, FromJntController@rtsView; from_jnts aggregates).
2. Hold (/jnt/hold, JntHoldController + JntHoldDownloadController — read + export).
3. Supply — VIEW ONLY (/jnt/supply, JntSupplyController; ~27 grouped/raw clauses, macro_output reads). Its 11 write methods (settings, class rules, table state, colour rules) are out of scope: show those controls disabled with "Edit on the site".
Exports (Hold): a signed download streamed from the site through the bot (no file kept in the bot), or a short-lived signed site URL if streaming isn't possible within the read cap — pick one and explain.
Speed: measure each key on made-up data sized like production where practical; per-key time limit (≤15 s) and row cap; report any key that can't meet it and propose pre-aggregation (don't build it).

## Stories (cases become tests)
- S-397.1 Each key returns the same rows/totals as the site page for the same made-up data and filters (pin test per page); site page answers unchanged; role whose site menu hides the page → refused; other company's data never returned; caps and time limits enforced; timing table in the result.
- S-397.2 Hold export: same file content as the site's export for the same filters; no file stored in the bot.
- S-100.1 Screens match the site (screenshots side by side); Supply's edit controls disabled with "Edit on the site"; linked users whose role may see the page only; switch off → 404.
- S-100.2 Site error/timeout → error state.
