# 395 / 098 Section 3: Marketing Summary in the bot (read only)

## Scope
1. Site: Marketing Summary is /owner/private (OwnerPrivateController, ~5,620 lines; view owner/private.blade.php ~3,691 lines with ~11 AJAX calls). Extract the READ parts into a service (e.g. App\Services\OwnerPrivate\OwnerPrivateRead) that the web controller now calls, with pin tests proving every existing AJAX/data answer is byte-for-byte unchanged for made-up data. Register read keys for: the main data table, daily, breakdown, item summary, edit logs, and the column settings that shape it (OwnerColumnSettingsController) — read only. Net profit stays the existing formula (OwnerPrivateController ~1294: gross − adspent − shipping_fee − cod_fee_actual − cod_fee_vat − cogs).
2. Speed: the page runs heavy grouped queries over ads_manager_reports × macro_output × daily_page_primary_item; measure each key on made-up data sized like production where practical; give each key its own time limit (may exceed 4 s if needed, max 15 s) and a row cap; if a key cannot meet 15 s, report it and propose pre-aggregation (don't build it).
3. Bot: the Marketing Summary screen matching the site's matrix: same columns (from column settings), date filters, expand rows, totals, colours; read only (writes — item settings, actions, snapshots — come in a later section; show them disabled with "Edit on the site" opening the site page).

## Stories (cases become tests)
- S-395.1 Every read key returns exactly what the site page's own endpoints return for the same made-up data and filters; the site page's answers are unchanged after the extraction (pin tests).
- S-395.2 Only roles whose site menu shows Marketing Summary (check NavLink/NavAccess for /owner/private) may read; other company's data never returned; 389 team scope applied for team members.
- S-395.3 Per-key time limit and row cap enforced; timing table in the result.
- S-098.1 The bot screen shows the same matrix, columns, totals and expand rows as the site for made-up data (screenshots side by side).
- S-098.2 Edit controls are disabled with "Edit on the site"; site error/timeout → error state.
