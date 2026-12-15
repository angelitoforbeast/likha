# Plan 395: Marketing Summary read keys (site side of bot 098)

1. Pin first (S-395.1): `tests/Feature/OwnerPrivate/Read395PinTest.php` records every GET of /owner/private and its
   sub-pages (index, item-summary, data, page-range-breakdown, breakdown matrix and single page, edit-logs, daily and
   daily/data) for CEO, Marketing - OIC, Marketing and a role without access, on the spec 326 dataset, on the code before
   the move. data and daily/data stop on sqlite, so their SQL statements and bindings are pinned too.
2. Move the read parts of `OwnerPrivateController` (index, data, adDelivery, itemSummary, editLogs, breakdownPage and its
   matrix, pageRangeBreakdown, daily, dailyData, and the helpers only they use) verbatim into
   `App\Services\OwnerPrivate\OwnerPrivateRead`. The controller keeps the writes and calls the service for every read.
   The two HTML reads that the bot needs as data (edit logs, breakdown matrix) are split into a data method and the view.
   Scan allow lists and tests that name the moved methods follow the move. The pin test must pass unchanged.
3. Shared contract read side (only what these keys need; the generic section 393 builds the same names):
   `GET /api/gateway/site/reads/page/{key}` behind `SiteReadGuard` with `site_user` required, registry
   `config/site_page_reads.php`, interface `App\Services\SiteReads\Pages\PageRead`, a controller that checks
   NavAccess for the key's nav path and the 389 team scope, then runs `read()` as the site user under the key's time
   limit and row cap, answering `{key, built_at, data, meta: {rows, capped}}` in the read envelope.
4. Keys (all nav path /owner/private): marketing-summary (the page's table: item-summary), marketing-summary-columns
   (column settings, formats, breakeven %, fees, what index() gives the page), marketing-summary-data (/data),
   marketing-summary-page (page-range-breakdown), marketing-summary-breakdown (the matrix), marketing-summary-daily
   (daily/data, CEO only as on the site), marketing-summary-edit-logs (edit-logs, CEO and Marketing - OIC as on the
   site). Each read also passes the page's own role check, so the API never shows a role more than the site page does.
5. Speed (S-395.3): a throwaway MySQL 8 with production-sized made-up data; time each key; set each key's limit (max
   15 s) and row cap from the numbers; a key that can't meet 15 s is reported with a pre-aggregation proposal.
6. Tests: S-395.1 key = endpoint answer for the same data; S-395.2 roles (NavAccess and the page's check), company,
   team scope; S-395.3 limits and caps. Full suite vs the known list. Independent review of both diffs.
