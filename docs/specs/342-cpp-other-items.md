SPEC 342: CPP can also show a page's other items

Goal: on /ads_manager/cpp, a checkbox also shows the other item names a page had orders for in the selected dates. Now the main table shows only each day's top item and price.

What the owner asked for, reworded: show the extra items of that page, because only one shows now, as long as they were ordered on the selected date. Probably a checkbox. Show the items only: no ad spend split and no changes to the numbers.

Read in the code: the browser already has every item and price pair with orders (item_pairs) for each page, ad group and date. dayModePairs() and dailyModeLines() pick the top pair of each day. Ad spend and the other numbers are for the whole row.

Stories
S-342.1 A checkbox labelled "Show other items" sits by the Item Name filter. It's off by default, and off looks and works exactly as it does today, including the HTML of every table cell.
S-342.2 When it's on, each page row in the main table and each ad group row shows its other item names in the Item Names cell, under the main item lines, in a clearly lighter style. "Other" means any item name with at least one order (n > 0) in item_pairs on any selected date, unless that name already shows as a main item in that row. Each name shows once, names with the most orders over those dates first, then by name. Don't merge aliases or different spellings. A row with no other items gets nothing extra. An ad group uses only its own pairs.
S-342.3 Names only: no counts, prices, CPP or spend beside them. Main lines, tie marks and the Item Price lines stay as they are and stay lined up. Every other number, the TOTAL row, the charts, the one-page view (it already lists its items), the item filter's choices and results, and the snapshot and timeline don't change.
S-342.4 Sorting by Item Names gives the same order with the checkbox on or off. Copy Table and Copy with ad groups copy exactly the same text either way. They still save the snapshot as they do now.
S-342.5 Turning it on or off redraws from the data already in the page, with no new request, and keeps the filters and the current sort. The choice is remembered in this browser, and still applies after a date change or reload. If storage is blocked, the checkbox still works for that visit.
S-342.6 Item names can come from order data, so treat them as untrusted: new text is always escaped. Long names wrap and don't make the page scroll sideways any more than it does today.

Decisions: view and its script only, with no server, route, query, table, setting or package change. Risk: low. Don't fix today's unescaped page or main item text here; list it as a follow-up.
Done when: tests that run the real page script (in the style the repo already uses for its script tests) fail on the base and pass after, and cover one day, several days, ties, an item that's main on one day and not on another, the same item at two prices, blank names, ad groups, an empty page, escaping, sort, both Copy buttons, saved and blocked storage, and off being the same as the base. All tests in tests/Feature/CPP show no new failures compared with the base. Check it in a local browser at desktop and phone widths, with made-up data, if a browser is already installed and no live service is needed. Otherwise, say it wasn't checked.
Out of scope: ad spend by item, order counts by item, changing how the main item is chosen, other pages, and releasing.
