# Plan 397: shipping read pages for the bot (bot spec 100)

Risk: high (new signed read keys over macro_output and from_jnts, two companies, personal data in the Hold list and
export). Base aad91c4c.

## Shared contract (read side, as named in the rebuild brief and site plan 393)

`GET /api/gateway/site/reads/page/{key}` behind SiteReadGuard, `site_user` required. Registry
`config/site_page_reads.php`; classes implement `App\Services\SiteReads\Pages\PageRead`. 200 answer
`{"key","built_at","data","meta":{"rows","capped"}}`; errors keep `{"v":1,"error"}` plus `not_found` (404). Pieces made
here only as far as these keys need (PageRead, PageReadLimits, PageReadRefused, ReadBudget, SitePageReadController);
the merge with 393 keeps one copy.

New here (not in the contract): the export.
`GET /api/gateway/site/reads/export/{key}` behind the same guard and the same checks (site user, NavAccess, team, time
limit, row cap), registry `config/site_page_exports.php`, classes implement `PageExport`. Success is the site's own file
(`text/csv`, the site's file name in Content-Disposition, `Cache-Control: no-store`); errors are the JSON envelope, plus
`empty` (409) when nothing matches (the site page says "No HOLD orders found for the selected filters.").

Choice: **stream through the bot**, not a signed site URL. The export is capped at 20,000 rows (about 5 MB), which the
bot passes on chunk by chunk without writing it anywhere. A signed URL would let whoever holds it download names, phone
numbers and addresses without a session for its lifetime, and the browser would need to reach the site.

## Keys

| Key | navPath | Site source (moved into a service the page also calls) | Limit | Row cap |
|---|---|---|---|---|
| `rts` | `/jnt_rts` | `App\Services\Jnt\RtsReport` (from FromJntController@rtsFiltered) | 8 s | 5,000 groups |
| `hold` | `/jnt/hold` | `App\Services\Jnt\HoldReport` (from JntHoldController@index) | 8 s | 3,000 labels |
| `hold-download` | `/jnt/hold` (it opens under the Hold link; no menu link of its own) | `App\Services\Jnt\HoldDownloadReport` | 8 s | 100 a page (the page's own) |
| `supply` | `/jnt/supply` | `App\Services\Jnt\SupplyReport` (from JntSupplyController@index) | 15 s | 3,000 items |
| export `hold-download` | `/jnt/hold` | HoldDownloadReport::csv (the page's export) | 15 s | 20,000 rows |

Bounds the pages lack, added on the read only: Hold and Hold download need a date range of at most 93 days (no range
on the page reads every hold order); neither date given = the Hold page's own default (1st of last month to today).
RTS keeps the page's 93-day rule and notice.

Team scope (389): a person whose team leaves them no page is refused (403 `actor`). The shipping pages have no page id
column the team list maps to (J&T rows carry a sender, Hold groups by page name, Supply by item), and the site page
shows the whole company to every role that may open it, so the rows are not narrowed further: same as the site.

Supply: view only. Its editors (class/lifecycle overrides, Running checkbox, Columns, Reset layout, Config) come back
disabled with "Edit on the site". `debug_item` is not a read parameter. The read also sends the saved table state's
sort, column order and visibility (ui_supply_table_state) so the bot opens in the site's order.

## Tasks
1. Pin tests: the four pages' view data (and the export file) on made-up rows, recorded before the move.
2. Move each page's work into its service; controllers call it; pins and the existing tests pass.
3. Generic read and export (route, guard path check, controller, registries, budget, caps, refusals).
4. Read classes + tests: same rows as the page, refusals (role, inactive, team, unknown key/params), company, caps, time.
5. Timing on a throwaway MySQL 8.4 sized like production; result, qa slice, screenshots.

## Way back
Revert the 397 commits: the services return exactly what the controllers computed, nothing is migrated or stored.
The bot's FORBEAST_SITE_PAGES stays off until both sides are live.
