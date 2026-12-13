# 368c: companies on one server, the shared parts

## Why

368a gave every row a company and 368b made each screen, command and job read only the current company's rows.
What is left is everything a single slice could not change: the shared company helper, tables that still have
no company key, server-wide switches and schedules, and the background work that runs without a user (bot pools,
gateway events, site reads). Until these are done, a server cannot serve a second company. The next step after
this spec is moving the Likha company onto the Incepxion server while both keep working, so the second company
on a server has to work from the first minute.

Today each live server serves one company. **With one company on a server, nothing may change**: same SQL, same
cache keys and lock names, same schedule, same screens. Every family keeps a test that proves it.

## Decisions already made (do not reopen)

| # | Decision | Who, why |
|---|---|---|
| D1 | Every user belongs to one company; no company switcher. | Owner: "Lahat ng user is one company only." |
| D2 | Products, items and COGS are separate per company. | Owner: "Hiwalay yung cogs ng bawat kumpanya." |
| D3 | Companies are rows in the database (N companies), never code or env per company. | Owner: "hindi dalawang company lang ... multiple company." |
| D4 | Address notes are per company: built from and read by that company only. | Owner: "hiwalay na din address notes." |
| D5 | Queue clear buttons may clear the shared queue, but every use is logged (who, company, action, rows, time). | Owner (368a). |
| D6 | A company can exist on a server but be inactive: no schedule entries, no background work, no logins for it until activated. | Reviewer, for the data move (spec 372). |
| D7 | Scheduled per-company work runs from one loop over the active companies the server serves, never from one hand-written entry per company. | Reviewer, follows D3. |
| D8 | Reason kinds `by row`, `shared`, `no read`, `company model`, `model scope`, `company setting` are accepted in `scan-allow.php`. | Reviewer. |
| D9 | Rows with no owner (a Pancake conversation whose page id is not mapped to a company, a J&T row whose sender has no mapping) are visible to the owner only, never to any company's staff, and should not exist: the owner gets a "No company" list (each unmapped page id or sender, its row count and last seen time) so it can be linked. On a server with one active company nothing changes. | Owner: "ako lang muna, or wala dapat." |
| D10 | The sender-mapping shop-name check looks only within the saving user's company; other companies' mappings are neither checked nor shown. | Owner: "same company lang." |

## Work, in four slices (parallel; each slice owns its files)

Each item names the open item number from `docs/specs/368b.result.md` ("Open items for the follow-up spec").

### Slice 1: helper, activation, scan (owns `app/Support/Company*.php`, `CompanySetting`, the scan test)
- (#1) `Company::scope` keeps rows with a NULL or empty company column for the default company only.
- (#2) Page matching ignores case and surrounding spaces (`TRIM`/collation), with one test per spelling.
- (#3, D9) Rows with no owner follow D9: when two or more companies are active they are hidden from every
  company's staff and shown to the owner; an owner-only "No company" screen lists unmapped Pancake page ids and
  J&T senders (row count, last seen; bounded queries). The code paths in 368b slices A and D that fall back to the
  default company use this rule. Slice 1 owns the rule and the screen; slices 2 and 4 call it.
- D6: `company.<slug>.active` row (missing = active for the server default, inactive for any other company);
  `Company::active()` and `Company::served()` return only active companies; `company:activate <slug>` and
  `company:deactivate <slug>` (logged); login refused for a user of an inactive company with "Your company is
  not active on this site yet."
- (#16) `chatblast.paused` and the chatblast build lock and run/slot keys become per company (add to
  `CompanySetting::KEYS`; for the default company the key names stay exactly as today).
- (#23) Scan: stop skipping methods named `list`; add `BotcakeMessage`, `ChatblastBroadcast` and the
  `BelongsToCompany` models to its model list; remove the allow-list entries that become unnecessary.
- (#24) "+ Page" writes the adding user's company row for the new page.
- A per-company run helper for jobs and commands: `Company::runAs($slug, fn)` that sets the current company and
  its config for the callback and restores it after, also on exception.

### Slice 2: chatbot runtime (owns chatbot, Botcake, Pancake, gateway, chatblast sender code)
- (#21) `HandleGatewayEvent`, the Botcake send pool and the AI pool run each ticket/event as its page's company
  (`Company::runAs`), so each company uses its own Botcake, Meta and AI keys. One pool process serves all active
  companies; no extra processes.
- (#21) `ResponseSpeed::refusedOff`, `MetaReplySpeed::todayAverage`, the health problem cache: per company.
- (#22) Page pickers on health, speed, live, results and missed replies list only the user's company's pages;
  `ChatbotAdGroupController::page()` checks the page belongs to the user's company (404 otherwise).
- (#4) `chatblast_campaigns.kind` unique per company (migration widening the index the 368a way: one ALTER,
  `lock_wait_timeout` 5 s, rerun-safe).
- (#15) `botcake:psid-page-id-backfill`, `botcake:chats-normalize`, `page-settings:import-botcake` and the
  send-pool upkeep get `--company` (default: the server's company, same as today).
- (#26) Signed site reads enter the site's company in `SiteReadGuard`.

### Slice 3: orders, encode, night run, TeleSMS (owns order-encode, macro, night run, TeleSMS, card code)
- D4/(#17): `address_notes` gets the company column; unique key becomes (company, written_key); builder,
  encoder rules and the notes review screen per company; existing rows belong to the server's company.
- (#6) `night_run_steps` unique per (company, night_date, kind).
- (#5) `card_statements` gets the company column; card reconcile screens filtered.
- (#13) `order-encode:compare`, `compare-final`, `forbeast-resume`, `order-encode:notes-build` run per active
  company from the schedule loop (D7).
- (#14, #18) TeleSMS recheck gets `--company`; TeleSMS stats per company.
- (#25) `LiveOrder::afterImport` recomputes as the order's page company.
- (#28) The timetable download log stores the user's company.

### Slice 4: J&T and ads (owns J&T, sender, ads, Meta, GPT, campaign assignment code)
- (#10) `sender_addresses` gets the company column; each company books with its own latest sender address;
  `SenderAddressController`, `CreateJntOrder`, `ProcessJntCreateOrdersBatch` follow.
- (#11) `jnt_track_sync_runs.kind` widened to `string(40)`.
- (#13) `jnt:track-sync-auto` runs per active company from the schedule loop and from `AutoChatblast`.
- (#19) J&T v2 pipeline: Run phase 1/2 and the upload writers process only the pressing user's company's uploads;
  `persistChunk` never writes another company's waybill rows.
- (#20, D10) The sender-mapping shop-name check follows D10.
- (#7, #8, #9, #12) Company column on `upload_logs`, `gpt_ad_generations`, `gpt_video_analyses`, `gpt_prompts`,
  `campaign_assignments` (and its log), `page_item_settings_log`; their screens and the video analysis cache per
  company; employee dropdowns per company.

### Found by the 368b release review (for two companies; add to the slice that owns the file)
- Slice 4: `JntUploadController:135` and `JntUploadV2Controller::madeByCompany` build a PHP `whereIn` of every
  default-company user id: use `whereNotIn` of the other companies' user ids (or a join).
- Slice 4: `JntShipmentController::index` adds `whereIn(macro_output_id, SELECT id FROM macro_output …)` with no
  bound: join `macro_output` and filter by page, bounded by id or date.
- Slice 4: `AutoChatblast` starts `jnt:track-sync-auto` outside the per-company loop (same as #13).
- Slice 1: `DailyPrimaryItemService::scopeKeys` builds `page_key` differently from `Company::pageKey` (repeated
  spaces, non-ASCII lower-casing): use one function for both.
- Slice 2: `ResponseSpeed::warmDefault` and `ChatEchoes::warm` run once per company with no shared time limit:
  share one limit across companies, like `ChatbotResults::warm`, and make sure each company gets a turn.
- Slice 1: the sender filter `LOWER(TRIM(COALESCE(sender,''))) NOT IN (...)` cannot use an index; on `from_jnts`
  (SalesDeclaration, MacroExport, chatblast `jntStatuses`) it becomes a full scan with two companies: store a
  normalised sender key (or company) on the row, indexed, and filter on it.
- Slice 1: a guard so `Company::single()` cannot flip by accident: tagging a user or page with a company that is
  not active on this server is refused (with D6, inactive companies never count as served).

## Shared interface (slice 1 builds it first; slices 2–4 code against it)
Slice 1 commits these methods first, as its first commit, with tests, before anything else; the reviewer then
tells slices 2–4 the commit to merge. Until then slices 2–4 work on the parts that do not need them (migrations,
columns, screens). Slices 2–4 never edit `app/Support/Company*.php`, `CompanySetting` or `routes/console.php`.
- `Company::active(): array` — slugs of the companies active on this server (D6); `Company::served()` equals it.
- `Company::isActive(string $slug): bool`.
- `Company::runAs(string $slug, callable $fn): mixed` — current company and its config for the callback, restored
  after, also on exception; nestable.
- `Company::forEachActive(callable $fn): void` — calls `$fn($slug)` inside `runAs` for each active company, one
  failure logged and the loop continuing.
- `Company::hidesUnowned(): bool` — true when two or more companies are active (D9); then rows with no owner are
  excluded from staff queries and shown only to the owner.
- `Company::ofPage(...)` / `ofPageId(...)` return null for an unmapped page (callers apply D9), never the default
  company, when `hidesUnowned()` is true; with one active company they behave exactly as today.

## Rules for every slice
- Migrations: add nullable columns; widen unique indexes with one ALTER statement; `lock_wait_timeout` 5 s;
  rerun-safe; existing rows get the server's company in a bounded batch update (id ranges of 5,000).
- Default company keeps today's key names, cache keys, lock names, `kind` values and schedule entries.
- `routes/console.php` is edited only by slice 1 (the loop); slices 3 and 4 list the commands they add to it and
  slice 1 wires them (or the merge does).
- Tests on a two-company database for every item; a one-company "nothing changes" test per family (SQL log).
- `php -l` on every changed PHP file; `tests/Feature/Company` passes; the full suite adds no new failures
  (known: ExampleTest, ItemTableFitScriptTest, SharedPagesBasePinTest `/owner/private`; parallel-only flakes
  listed in `docs/specs/368b.result.md`).
- Page text in English. No company name in app code (the scan test fails on it). No attribution lines and no
  person names in commits.

## Done when
- Every open item 1–28 is done or listed in the result with the reason it was left.
- `scan-allow.php` has no `waiting on` entries.
- A test boots one server with two active companies and shows: each company's staff see only their rows on every
  screen family; the bot pool sends with each page's company keys; the schedule loop runs each per-company command
  once per active company; an inactive company gets no schedule run and no login.
- With one company, the SQL logs of the family tests equal the base.

## Out of scope
The data move itself (spec 372), routing incepxionbot or DNS, copying files between servers, the custom-field
columns spec.
