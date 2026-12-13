# 368k: each company sees its own company only, with its own primary item

Branch `feat/368k` from `1cf3aba9` (368j round 2). Not pushed, merged or deployed. No migration, no new table.

## The owner's rulings

- "sariling orders lang dapat (page id sana basehan if kaya)": on the owner private screens a company's view works out the
  primary item, the price (mode COD), the second item, the tie flag and the end-date anchor from its own orders only, never
  from another company's orders on a shared page name.
- "walang pagpipilian dapat. kung anong company ka, yun dapat makikita": no company picker and no all-companies view.
  Everyone, the owner included, sees only their own company. The owner is a CEO of the server's company, so he sees the
  server's company.

## Rules

- One company on the server: everything byte-identical to `f71686dc` (the same SQL and the same cache keys written).
  `tests/Feature/Company/368i/OneCompanySqlTest.php` and its fixture are not touched and must pass.
- Each item has a two-company test that fails before and passes after. Page text in English. No company names in app code.

## Why the page id is not the key

`daily_page_primary_item` has no page id. An order's page id lives only in `macro_output_pages.page_id` (since 368c-5):
imports and `company:tag-own` fill it from the page settings by page name, live chat orders from the chat. The names two
companies share are channels (TELE 1, FF, …), which have no page id: their orders have `page_id` NULL. So the page id
cannot separate a shared name. The company of each order can: `macro_output_pages.host_scope`, read by order id through
`OrderPages::scope` (no row = the server's company). The roster is therefore per company, by order id, keyed by page name.

## Items

1. **One company per viewer.** `CompanyView::of()` is the viewer's own company (with one company on the server: the current
   company, as before). The all-companies case (`CompanyView::ALL`) is removed everywhere 368i/368j added it: owner private
   (every part, ad spend, the warm's views, the cache-key suffixes) and the campaign screens (data, batchData,
   storedPageNames, creativePreview, index, history, historyData, diag). The warm runs one view per active company.
2. **Own costs, fees and item settings.** Every view is one company and is read as that company (the request's signed-in
   company; the warm under `Company::runAs`), so costs (`cogs` / `cogs_ceo`) and fees (`fee_settings`) are its own.
3. **Own roster (option B).** With two or more companies, every view reads its own roster instead of
   `daily_page_primary_item`:
   - The slice resolver of `DailyPrimaryItemService` (primary item by count, mode COD, second item, the tie rule) is taken
     out as a pure function; the stored table's recompute keeps its SQL and behaviour.
   - The roster of a view is computed from its own orders (by order id) with that resolver, per day, and kept as a
     `SummaryDays` part (`roster`, per view; its entries follow the orders part's tokens, so an order change renews it).
   - Item summary (anchors, range rows), breakdown matrix, page range (anchor, rows), daily Q6 and the anchor streak walk
     read it. The streak walk reads back in 31-day chunks and stops at the first break (at most 400 days, as before).
   - One place decides the company being viewed (`OwnerPrivateController::orderCompany()`, from `view()`), so a picker can be
     added later without touching the roster.
   - One company: the stored table, as before. The stored table and its scheduled recompute are not changed.
