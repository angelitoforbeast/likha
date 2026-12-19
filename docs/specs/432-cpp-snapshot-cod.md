# 432 — CPP Snapshot shows the COD, and the timeline has a way back to CPP

## Why
On /ads_manager/cpp/timeline, clicking a cell ("Dec 18, 2026 · 3PM Snapshot") opens the Snapshot popup: it has no COD
column, and the page has no button back to /cpp. Cause: CPPController::saveSnapshot() stores item_names but drops the
cell's `cods` (buildData has them); cpp_snapshots has no column for them. The only way back is a small "/cpp" text link
inside the legend sentence of resources/views/ads_manager/cpp_timeline.blade.php.

## Decisions (settled 2026-12-19)
1. A nullable `cods` text column on cpp_snapshots (additive migration only; nullable, no default, appended last, so MySQL 8
   adds it with ALGORITHM=INSTANT). saveSnapshot stores `implode(', ', $cell['cods'])`, the same way item_names is stored
   (unique values, as /cpp's data has them).
2. The Snapshot popup (GET /ads_manager/cpp/timeline/detail) gets a "COD" column right after "Item Names": sortable like the
   others, included in 📋 Copy, colspans updated; the TOTAL row leaves it blank.
3. Old snapshots (cods NULL): each row's COD is filled from that day's orders for that page (buildData for that one date,
   the cell's `cods`, the data /cpp uses) and marked "from the day's orders" (gray, title "Not saved with this snapshot —
   the day's CODs from orders"). Saved values show normally. One buildData call per detail request, only when at least one
   row lacks cods; the Team scope is respected exactly as the rows are.
4. A "← Back to CPP" button at the top of /ads_manager/cpp/timeline (in the bar with the view buttons, visible without
   scrolling, styled like /cpp's "📈 View Timeline"), linking to route('ads_manager.cpp'). The legend link stays.
5. Page text in English. The bot's site read (cpp_timeline, CppTimelineRead) is unchanged: the bot has no Snapshot popup.

## Stories
Slice 432 in qa/stories.md (S-432-1 .. S-432-13).

## Change
- database/migrations/2026_12_19_432000_add_cods_to_cpp_snapshots.php: `cods` TEXT NULL, last.
- app/Http/Controllers/CPPController.php: saveSnapshot stores `cods`; timelineDetail selects `cods`, fills the missing
  ones from one buildData($date, $date) and returns `cods_from_orders` per row. Both check the column once per request
  (Schema::hasColumn, as buildData does for macro_output.ts_date), so the code is safe before the migration has run.
- resources/views/ads_manager/cpp_timeline.blade.php: the COD column, the marked values, colspans, the Back button.

## Done when
- Each case has a named passing test; no new suite failures against 25180970.
- Screenshots (1440 and 390) of the timeline top with the Back button and of the Snapshot popup with the COD column in
  docs/specs/432-assets/.
- This spec and docs/specs/432-cpp-snapshot-cod.result.md (rulings, merge danger, blast radius, revert) committed.

## Out of scope
The bot's reads, /cpp itself, the hourly views, any back-fill of old rows in the database.
