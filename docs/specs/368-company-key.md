# 368: Company key (one app, one database, two companies)

## Why
Likha and Incepxion.pro run the same code (`main`) on two servers with two databases. The owner wants
both companies in one database on Incepxion.pro, used exactly as today: the same pages, replies, orders and
screens per company. Today the code tells the companies apart only by which server it runs on (request
host, `APP_URL`, per-server env). This spec gives every row and every request a company, so one server can
serve both. It changes nothing for users while each server still has only its own company's data.

Later specs, not this one: the data move (Likha rows into Incepxion's DB, ids + 205,000,000, rehearsal
on a copy); the cutover (likhaaitech.com to the Incepxion server, incepxionbot routes).

## Facts (read-only checks, 2026-12-10)
- No Facebook page is shared: 0 of Likha's 100 and Incepxion's 245 pages overlap (page ids and names).
- Same schema both sides; since 367 both servers run the same commit.
- About 45 places pick the site from the request host or `APP_URL`; about 25 background tasks run across
  all pages; at least 7 actions empty a whole table (starting points below).
- Precedents for a company key without a new table: `host_scope` columns (fee_settings, phone_whitelist,
  the blacklists, finance_*), `page_settings` rows (Page | Provider | Key | Value), app_settings rows per
  user (`supply.access.user.<id>`).

## Decisions
| Decision | Reason |
|---|---|
| Company tokens are `likha` and `incepxion` (the existing `host_scope` values) | Already used everywhere |
| No new table. A page's company is a page_settings row `(page_name, provider 'site', key 'company')`; a user's company is app_settings `company.user.<id>` = `likha` or `incepxion`; small tables without a page get a `host_scope` column (same name as today) | Owner's rule: rows and existing columns first |
| Every user belongs to exactly one company, the owner and CEO accounts included. No company switcher, no "all companies" view | Owner, 2026-12-10: every user is one company only |
| Each server keeps a default company `APP_COMPANY` (Likha server `likha`, Incepxion `incepxion`); a page or user with no row uses it | Nothing changes before the data move |
| Data with a page is filtered by the company's pages, never by a new column on the big tables | 0 shared pages; no 63M-row backfill |
| Shared by both companies: chatbot_flows (+versions), chatbot_sequences (+steps), chatblast_messages, address_notes, nav_links, roles, AI model settings (app_settings keys whose values are the same today) | Owner, 2026-12-10: one flow library for all companies, inside Incepxion.pro only |
| Per company: everything with a page; products, items, item categories, prices, COGS and stock (item_stock, Nexus stock); app_settings keys whose values differ (list below) as `company.<co>.<key>` read before the plain key; Meta Ads accounts and schedule; J&T accounts, sender and the two 367 settings; TeleSMS; Forbeast/incepxionbot site key and secret; finance; supply finance; validation lists; chatblast_campaigns; the `_all` page_settings rows | They differ today. Owner, 2026-12-10: COGS is separate per company |
| Credentials per company come from env with the company in the name (`FORBEAST_SITE_KEY_LIKHA`, …), falling back to today's names for `APP_COMPANY` | Secrets stay out of the database; no change on today's servers |
| A "delete all" action deletes only the signed-in company's rows | In one database it would delete both |

## Stories
- **S-368.A Page company.** Every page has a company: its `site/company` row, else `APP_COMPANY`. Cases: row
  likha → likha; no row → APP_COMPANY; the row can't be edited in the page-settings grid (system key);
  page_id tables map through the existing page_id ↔ page_name map.
- **S-368.B User company.** Login unchanged. A user sees only pages, orders, ads, J&T rows, products, COGS,
  settings and reports of their own company, whatever their role. Cases: likha staff never see an
  incepxion page anywhere (lists, search, direct URL → 404); a likha CEO account never sees incepxion data
  (the CEO bypass in AccessRule/NavAccess/AllowedIp stays inside the company); nav badges count only the
  user's company; a user with no row uses APP_COMPANY.
- **S-368.C Host checks replaced.** Every site check uses the page's company (row work: Astra, checker
  flags, encode, order refs, J&T fee, duplicates) or the user's company (screens), never the request host
  or `APP_URL`. Cases: one server, two companies in one test DB → each row gets its own company's
  blacklist, fee rate and order ref prefix.
- **S-368.D Per-company settings.** `company.<co>.<key>` wins over `<key>` for the listed keys; saving from a
  screen writes the company key. Cases for meta_ads.accounts, rts_projection_rates, jnt_pickup_days_offset.
- **S-368.E Per-company products and COGS.** Items, categories, prices, COGS and stock are per company.
  Cases: the same item name in both companies stays two items with their own COGS; a likha order's COGS and
  profit use Likha's item cost; stock moves only the order's company stock.
- **S-368.F Per-company credentials.** Forbeast/incepxionbot site key, TeleSMS key, J&T secret/ids, Meta
  app: chosen by the page's company. Cases: an order of a likha page goes out with Likha's key; AI usage is
  billed under the page's company.
- **S-368.G Background work by company.** Tasks that run across all pages run once per company (or by each
  row's page company) and write per-company results (holds snapshot, rts rates, night runs, warm caches with
  the company in the key).
- **S-368.H Safe deletes.** Every delete-all action deletes only the current company's rows. Case: two
  companies' macro_output rows, Likha deletes all → Incepxion rows remain.
- **S-368.I No change today.** On each server as it is now (one company, no rows), every existing test
  passes unchanged and pages render the same.

## Starting points (the plan builds the full lists)
- Site checks: FeeSetting::getRate/forHost, PhoneWhitelist, FinanceCategory, MacroOutputController (~428,
  ~658), MacroChecker (~1155), OwnerPrivateController (many), ForbeastSite::self(), SiteIdentity::HOSTS,
  ForbeastOrders (~74), TelesmsOrders (~567), ChatbotConnections (~434), MetaAds\Connections (~44),
  ItemStockService; AccessRule, NavAccess, AllowedIp (CEO bypass).
- Delete-all: `MacroOutput::truncate` in MacroGsheetController::deleteAll and ClearLikhaOrders, plus the
  other importers that empty a table.
- Ids stored inside settings that a later data move must remap (list them in the result, change nothing):
  meta_ads.connection.<uid>, ai_checker_allowed_user_ids, STAFF_FEED_BOT_USER_IDS, flow_id rows,
  sequence_id inside flow graphs, address_notes.order_ids, order refs `<site>-mo-<id>`.
- Differing app_settings keys: campaigns_cols, daily_summary_cols, owner_private_cols,
  owner_private_col_format, encoder_checker_1_shift_times, item_stock_start, jnt_pickup_days_offset,
  jnt_sender_default_columns, meta_ads.{accounts, schedule, interval_minutes, account_health, data_health,
  first_seen}, nav.299_chat_before, rts_projection_rates, plus Likha-only night_*, nexus_stock_*,
  hold_snapshot_time and Incepxion-only meta_ads.app.*.

## Threat model and tier
Untrusted: the request host, query strings, any company value sent by the browser (never accepted: the
company comes from the user's row or the page's row). Trusted: page_settings/app_settings rows written by
CEO screens, env. Tier: high (data of one company must never show to or be deleted by the other). Every
list query on a page table goes through one company filter helper; a scan test fails if a controller reads
macro_output, chatbot_*, ads or item tables without it.

## Done when
1. S-368.A–I cases pass, including a two-company test database for C, E, G and H.
2. `git grep -nP "getHost\(\)|str_contains\([^)]*incepxion|APP_URL" -- app` shows only the Company
   helper and infrastructure lines listed in the result.
3. Full suite: no new failures versus 0dedd97c (known: ExampleTest, ItemTableFitScriptTest,
   SharedPagesBasePinTest; parallel flakes must pass alone).
4. With no company rows and `APP_COMPANY` set, both servers behave exactly as today (result lists how this
   was checked).
5. Result `docs/specs/368-company-key.result.md`: rows and env lines to add per server before deploy, what
   the data move must remap, and the merge dangers.

## Out of scope
Moving data, id offsets, renaming the 25 same-name flows, custom fields becoming columns (own spec),
DNS/domain, incepxionbot changes, deploying, editing any .env.
