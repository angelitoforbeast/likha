# 372 result – company data move (build)

Branch `feat/372-company-data-move`, cut from `ab532e9b`; main `10a240ed` (spec 371, live) merged in. Plan: `docs/plans/372-company-data-move.md` (sections 1–9 as
reviewed, answers under section 9, and section 10 "Phases and switch" for the owner's change of 2026-12-11: no long
write freeze; the pages switch early and history is backfilled while both servers are live).

## Commands

All writes need the live guard: `--target-is-copy` (and app_settings `company_move.is_copy = 1` on the target) on a
copy, or `--confirm-live=<token>` on the live target (the token `--plan` prints: both databases, the company, the
offset and the day). The source is the `source` connection (`SOURCE_DB_*` in the target's env; its session is set
read-only with `max_execution_time` 15 s on MySQL).

| Command | What |
|---|---|
| `php artisan company:move --from=likha --plan [--days=60] [--offset=N]` | read-only: every table with phase, strategy, source rows, recent rows, the target's own max id, the new AUTO_INCREMENT, and the blockers; prints the token |
| `… --phase=setup` | what the bot, encode and screens need from minute one; writes `company.likha.active = '0'` only when that row is missing (never `'1'`) |
| `… --phase=recent [--days=60]` | orders of the last N days and their children, open waits and sequence runs, botfields and PSIDs touched in N days, the address notes |
| `php artisan company:activate likha` (spec 368c, not this branch) | turns the company on at the switch |
| `… --phase=history [--max-rows-per-second=N] [--table=…]` | everything else, all ids, resumable; rows already there are left alone |
| `… --phase=resync --since="Y-m-d H:i:s"` | rows changed or deleted on the source since then, and new rows; the target's own later changes win |
| `… --stop` | the running copy ends after its current batch (rerun the same command to resume) |
| `… --verify [--table=…]` | read-only: per table expected, found, missing, extra, differ (columns), kept |
| `… --skip-undecryptable` (with --plan or a phase) | values an older source key encrypted: a note instead of a blocker, copied unchanged, counted per table and column |
| `… --target-is-copy --hold-encrypted` (rehearsal on a copy only) | without the source key: encrypted values held (NULL, or empty where NOT NULL; encrypted app_settings not written), counted, not refused; see below |

`--offset` defaults to `config('company_move.offset')` = `COMPANY_MOVE_OFFSET`, 1,000,000,000.

## Rehearsal run order (two copies, before the live run)

1. Restore a copy of Likha's database (source) and of Incepxion's (target); `php artisan migrate` on the target copy
   (the 372 migration widens `night_run_steps`); add `company_move.is_copy = 1` to the target copy; put the 371 key
   file in place.
2. `--plan` until it has no blockers. Expected blockers on today's data: `chatblast_campaigns has a unique key on
   (kind) without the company` until 368b is on the target; any differing app_settings key not in
   `database/company_move/settings.php` (the owner marks each `company` or `target` once); a shared e-mail address
   (renamed by hand first); a page id in the chat tables without a `botcake/page_id` row.
3. `--phase=setup`, then `--phase=recent`, timing each (the output prints rows and seconds per table).
4. `company:activate likha` on the copy (368c); check the screens below.
5. `--phase=history --max-rows-per-second=N` (try the rate that keeps the live slow query log quiet; stop it once with
   `--stop` and resume, to see the resume on real sizes).
6. Change a few rows on the source copy, then `--phase=resync --since=<step 5 start>`.
7. `--verify`: every table OK (kept rows are fine; they are rows the target made itself after the switch).

Live: the same steps with `--confirm-live=<token>` (a new token each day), with the switch (incepxionbot, DNS,
`company:activate`) between recent and history.

## Timing estimate method

`--plan` gives per table the source row estimate (MySQL `TABLE_ROWS`, no scan) and, for the recent tables, the rows
from the first recent id (binary search on the id, about 30 point reads). The rehearsal's progress rows
(`app_settings company_move.likha.<table>`: `rows`, `secs`) give the rows per second per table; time per phase = rows
÷ that rate (history: at most rows ÷ `--max-rows-per-second`). Setup is about 90 small tables; recent is bounded by N
days of orders and chats. The scanned recent tables (chatbot_customer_values, botcake_psids, chatbot_waits,
chatbot_sequence_subscriptions) read every id window once; their time is what the rehearsal shows.

## What to check after each phase

- After setup: `company.likha.active` = 0; Likha's users exist with `company.user.<id>` = likha; Likha's pages have
  `site/company = likha`; their flows (` (Likha)` on a name clash) are linked. With 368c: no sign-in, bot reply,
  schedule entry or sequence send for Likha yet (`php artisan schedule:list` shows no `--company=likha` lines).
- After recent: the last N days of orders under ids `1,000,000,000 + old id`; open waits and sequence runs present;
  `ForbeastOrders::ref` of a moved order is still `likha-mo-<old id>`.
- After the switch: `company:activate likha`, then `schedule:list` shows the `--company=likha` entries; a Likha user can
  sign in; a test message on a Likha page gets the bot's reply on the target.
- After history and resync: `--verify` clean; the `kept` counts are rows the target's bot wrote after the switch.

## Built

- `app/Support/CompanyMove/`: Catalog (209 tables: 139 copy, 39 host, 6 map, 13 special, 12 skip), Context, Maps,
  Mapper, Rows, JsonRemaps, Settings, Specials, Writer (the one guarded writer: moved id ranges and listed setting keys
  only), Reservation, Copier (setup/history/recent/resync, throttle, lock-wait backoff, stop flag, unique keys held by
  the target's own rows), Phases, Planner, Verifier, Compare, SourceAppKey, StopRequested.
- `app/Console/Commands/CompanyMove.php` (`company:move`).
- `App\Support\CompanyMove\MovedOrders`: the moved order ranges (`company.<slug>.moved.macro_output` =
  {"offset", "top"}, written when macro_output is first touched), kept 30 s, no read on a one-company server.
- `config/company_move.php`, the `source` connection in `config/database.php`, `database/company_move/settings.php`
  (the reviewed marking of differing settings: today only the keys 368 made per company, all `company`).
- Migration `2026_12_11_372100_add_host_scope_to_night_run_steps`: host_scope + index + host_key, unique
  `(night_date, kind, host_key)` in one MySQL statement, lock_wait_timeout 5 s, rerun-safe (the 368200 pattern);
  `NightRunStep` uses `BelongsToCompany`.
- `ForbeastOrders::ref` keeps `likha-mo-<old id>` for moved orders; `ForbeastOrders::rowIdOfRef` is the reverse lookup.
  No read on a one-company server.
- `NotesBuilder::mergeObservations` and `NotesBuilder::answerHash` (public wrappers of the builder's own merge and
  hash) for the address-note merge.

### Changes outside the move tool

`app/Support/Company*.php`, `routes/console.php` and the bot, sign-in and AI-usage code are unchanged from main
(368c owns the inactive company). Files outside `app/Support/CompanyMove/` that this branch changes:

| File | Change |
|---|---|
| `app/Services/OrderEncode/ForbeastOrders.php` | old refs (`MovedOrders::of`) and `rowIdOfRef` |
| `app/Services/OrderEncode/NotesBuilder.php` | two public wrappers, no behaviour change |
| `app/Models/NightRunStep.php` | `BelongsToCompany` |
| `config/database.php` | the `source` connection |

### What 372 needs from 368c (I built these first, then took them out of this branch)

1. **Schedule.** A company with `active = 0` gets no schedule entries and no background work. That covers the
   per-company loop in `routes/console.php` and the per-company AI usage send in `ChatbotAiUsage::send`. Both loop over
   `Company::served()`, so 368c's "served() = active only" covers them.
2. **No bot on its pages.** `ChatbotPage::flow()` and `ChatbotSequences::pageOn()` return off for a page whose company
   is inactive. Copied waits and sequence runs must not fire before activation.
3. **No sign-in.** The login refuses a user whose company is inactive. My version showed "Your company is not active on
   this server yet." after `Auth::attempt`.
4. **`company:activate` / `company:deactivate`.**
5. **Refs of an inactive company's moved orders.** `MovedOrders` reads nothing when `Company::single()`. If 368c makes
   `single()` true while Likha is inactive, then before activation a moved order's ref is `<site>-mo-<new id>`, not
   `likha-mo-<old id>`. That is harmless because nothing is sent for Likha then, but screens show it. If 368c keeps a
   "has other companies at all" test, `MovedOrders::ranges()` should use it instead.

## For spec 371: the source key

- 371 is merged in (main `10a240ed`). The tool reads the key only through
  `App\Support\CompanyTransfer\SourceAppKey::for($slug)` (file `storage/app/company-transfer/source-app-key-<slug>`).
  The temporary stub this branch carried for a while was removed before the merge.
- `App\Support\CompanyMove\SourceAppKey::encrypter($co)` / `problem($co)` turn that value into an encrypter. On Linux it
  also refuses the file when group or others can read it. The key is never printed or logged.
- Its `flush()` clears only the in-memory encrypter. It never calls 371's `forget()`, which deletes the file.
- **Older source keys.** `--plan` counts, per table and column (app_settings.value and every `enc` column), the
  encrypted values the source key cannot decrypt, and refuses while there are any:
  `page_settings.value: 1 of 2 encrypted values do not decrypt with the source key (an older key?)`.
  With `--skip-undecryptable` they are a note, and the phases copy those values unchanged. They stay readable only with
  the older key. The phase prints and logs (`COMPANY_MOVE_UNDECRYPTABLE`) only counts per table and column. Without the
  flag, a phase that meets such a value refuses.

## Tests

See "Head and tests" at the end.

## Open points

1. **Activation is by hand at the switch (368c).** Waits and sequence runs copied by recent resume only after
   `company:activate`. Webhooks reach the target only after the switch, so activate in the same step as the switch.
2. **Unique-key hits after the switch: the target's row wins.** Example: a botfield or a page setting the bot saved
   on the target. The older source row is left out and counted as `kept`. A hit on a moved row stops the table.
3. **Resync conflicts: the target wins.** A moved row changed on both sides after `--since` keeps the target's
   version. It is counted, not listed row by row.
4. **`chatblast_campaigns.kind`** is still unique per server until 368b. `--plan` and every phase refuse until then.
5. **Astra's dry-run tools have raw reads on `night_run_steps`.** These are `AstraDryRun` and
   `AstraReplayAddressRules`, which check `kind = 'astra'` without the company. With two companies on a server, one
   company's running Astra step blocks the other's dry run. This is harmless, and it belongs to the 368b list filters.
6. **Bounded reads.** The source reads stop at 15 s. Done: see "Read windows" (the rehearsal hit the cap on a cold
   RDS copy, 2026-12-13). The target side has no cap.
7. **Files on Likha's disk** (uploads, images) are not in this tool. They are part of the cutover.

## Head and tests

`php -l` passes on every PHP file this branch adds or changes. The targeted suite is
`tests/Feature/CompanyMove`: 27 tests, 1,253 assertions, all passing. It runs on two sqlite test databases, both built
from every migration.

| Group | Tests | What they cover |
|---|---|---|
| CatalogTest | 4 | the catalog against the schema |
| SetupPhaseTest | 8 | S-372.A, D, F; setup; the active row |
| PhasesTest | 5 | S-372.B, E, F: recent, history, stop and resume, throttle, kept rows, resync, verify |
| RemapsTest | 6 | S-372.C, D; encrypted values and older keys; read API |
| OldRefsAndNightStepsTest | 4 | old refs, the reverse lookup, the 372 migration |

**Full suite.** It ran in 37 directory groups, 6 at a time. The head run was on `0e444c21`; the one fix after it is
in `Specials` plus its test, and `tests/Feature/CompanyMove` and `tests/Feature/SiteRead` were rerun after that fix.
The base was `ab532e9b`, run the same way.

| Run | Tests | Assertions | Failing | Skipped |
|---|---|---|---|---|
| base `ab532e9b` | 9,253 | 288,825 | 206 | 27 |
| head `0e444c21` (with 371 merged) | 9,317 | 290,418 | 212 | 28 |

- **The 206 base failures** fail on both runs. 199 are `tests/Feature/Chatblast` screen and speed tests (for example
  CopyValuesScreenTest 87 and PagesScreenPartsTest 37). The rest are the known ones (`ExampleTest`, OwnerPrivate,
  NightRun, Item). None of them is in code this branch touches.
- **New on head (9):**
  - `SiteReadAccessTest` test_357_1, 2 data sets. This was a real failure: the move tool named the `site_read.actors`
    key literally. It is fixed in `1ddec330`, which also makes the move never add that row on a server where the read
    API is off. SiteRead now passes, 168 tests.
  - 7 parallel flakes that pass alone: MetaAds 4 (the whole group passes, 326 tests), `JntLabelsAheadTest` 2 and
    `VoiceTest` 1.
- **3 base failures pass on head:** `VoiceTest` 2 and `ChatbotButtonsGraphTest` 1, both parallel flakes.

## Rehearsal prep (2026-12-13)

### Merges

| Commit | What |
|---|---|
| `611b57b0` | main `aa30903f` (live: 368b–368h, 370, 368i, 373, 373b) merged. Two conflicts: `NightRunStep` takes main's docblock (368c-s3 carries the same `372100` migration byte for byte); `ForbeastOrders` keeps 372's `rowIdOfRef` next to 368c's `companyOfRow` (macro_output_pages first). |
| `e6118b24` | `feat/368j` (`1cf3aba9`, reviewed, next release) merged, no conflict. 368j has no migration; its company-count mark is a cache key (the `cache` table is skipped). |
| `90bb564b` | the move follows the company code of 368c–368j (table below). |
| `37eeec4c` | `--plan` lists the per-company keys the moved company would read from the target. |

The branch's own files outside `app/Support/CompanyMove/` are now: `ForbeastOrders` (old refs), `config/database.php`
(`source`), `NightRunStep` (main's). `NotesBuilder` is back to main (the shared-note merge is gone, see below).

### Catalog changes (210 tables: 112 copy, 68 host, 5 map, 13 special, 12 skip)

From `git diff 10a240ed aa30903f -- database/migrations` (17 files) and 368j (none):

| Migration | Table(s) | Was | Now | Rule |
|---|---|---|---|---|
| 368210 | chatblast_campaigns | host | host | unique `(kind, host_key)`: the old blocker "kind unique per server" is gone once the target is migrated |
| 368310 | address_notes | special (merge into the target's note) | **host**, recent (all) | 368c-s3 D4: one note per written place per company, unique `(written_key, host_key)`. Likha's notes are copied as its own with `order_ids` and `ledger` + offset; the target's notes are not touched. Replaces plan 4.4 / Q4 (the merge would put Likha's evidence into Incepxion's notes). |
| 368310 | card_statements, downloaded_macro_output_logs | copy | host, history | stamped `likha` |
| 368320 | **macro_output_pages** (new) | – | special, with macro_output | every moved order gets its row in the same transaction as the order batch (`OrderRows`): `macro_output_id` + offset, `page_id` = the source's row, else the source's botcake page id of the PAGE name (active first, then the newest inactive, as tag-own), else NULL; `host_scope = likha` always; `created_at` = the source row's, else NULL. Deleted with its order on resync; `--verify` checks every moved order has a `likha` row. Never copied on its own. |
| 368330, 368540 | app_settings `company.<co>.orders.channel_prefixes` | – | own key | Likha's server seeded `company.likha.orders.channel_prefixes`; it is copied as Likha's own row. If the owner already saved Likha's channels on the target with another value, setup refuses (blocker). |
| 369410 | sender_addresses, campaign_assignments | copy (setup) | host, setup | stamped `likha` |
| 369410 | upload_logs, gpt_prompts, gpt_ad_generations, campaign_assignments_log, page_item_settings_log | copy (history) | host, history | stamped `likha` |
| 369410 | gpt_video_analyses | map by `file_sha256` | host, setup | unique `(file_sha256, host_key)`: Likha keeps its own row even when the target has the same video; `gpt_ad_generations.video_analysis_id` + offset |
| 369420 | jnt_track_sync_runs.kind (VARCHAR 40) | copy | copy + `Rows::trackSyncKind` | 368b: another company's runs are `auto@likha` / `manual@likha`; Likha's `auto` → `auto@likha`, NULL → `manual@likha` |
| 369430 | from_jnts (recent), from_jnts_2 (history) | copy | host | stamped `likha`; `skip_on waybill_number` kept (from_jnts_2 is unique per server): a waybill the target already holds stays the target's |
| 369430 | from_jnts_2_staging, from_jnts_2_winners | skip | skip | work tables |
| 369450 | ads_manager_reports, ad_campaign_creatives, ad_catalog | copy | host, history | stamped `likha`; new `page_id` is a Facebook id (copied as is). Unique keys on `ad_id` stay per server (see blockers) |
| 368440 | gsheet_groups, checker_2_settings, botcake_psid_settings, jnt_chatblast_gsheet_settings, cancel_detector_settings, conversation_tracker_settings | copy (setup) | host, setup | stamped `likha` |
| 368440 | gsheet_deletion_runs, cancel_detector_runs, conversation_tracker_runs | copy (history) | host, history | stamped `likha` |
| 368530 | jnt_return_scanned | copy | host, history | stamped `likha`; `skip_on waybill_number` kept |
| 368550 | page_sender_mappings, page_jnt_mappings | copy (setup) | host, setup | stamped `likha`; `page_jnt_mappings` unique `(page, host_key)`, so both companies may map the same channel name |
| 368610 | macro_import_runs | copy | host, history | stamped `likha` |
| 368620, 368630 | allowed_ips | skip | skip | still never written (owner's rule). `--plan` now prints the moved company's IPs the target does not list for it (note line); the owner adds them with the company picker of the allowed-IP screen, which appears once two companies are active (after `company:activate likha`) |
| 372100 | night_run_steps | host | host | now on main (368c-s3); the old blocker is gone once the target is migrated |
| later/369440 | from_jnts, from_jnts_2 index `(host_scope, submission_time)` | – | – | not in a plain `migrate`; run it on the target before activation |

Other rule changes:
- **Page company rows** are claimed only from tables whose company follows the page name. Host tables (the J&T mappings,
  ad rows, item logs, download log) carry the company in `host_scope`, so a name there (a channel such as `TELE` in
  `page_jnt_mappings`) is not written as a Likha page and no longer blocks.
- `Phases`: every table keeps the phase it had; a host table listed in `RECENT` (from_jnts, address_notes) is recent.
- `database/company_move/settings.php`: the 15 keys made per company since the first marking (`chatblast.paused`, the 8
  `order_encode_*` keys of 368d, the 6 `ai_followups.*` keys of 368e) are marked `company`. A new test keeps the file equal
  to `CompanySetting::KEYS` and `PREFIXES`. Per-company keys are written as `company.likha.<key>` whatever the marking.
- Checked and unchanged: Likha Chat (368f) needs no stamp, a conversation is its creator's company's, so the moved users'
  `company.user.<id>` rows are enough. 370, 373 and 373b add no table, column or setting with our ids. 368i/368j
  (`CompanyView`, `/owner/private` day entries) keep their state in the cache.
- New guard test: every table with a `host_scope` column is a host table (except skipped ones and `macro_output_pages`),
  so a later migration that adds `host_scope` fails `CatalogTest` until the catalog follows (368l will trip it, as intended).

### New blockers on today's code

1. **Shared order page names (channels).** Likha's orders use channel names (`TELE …`, `4RO`, `TCP`, `RID`, `FF`, `manual`,
   368c-6 / 368d D11). The move writes a `site/company = likha` row for every page name in Likha's non-host page columns
   (macro_output.PAGE included), and `--plan` refuses any name the target's own company uses ("page X already has rows of
   the target's own company", or "belongs to incepxion" after tag-own). `company:activate likha` refuses on the same names
   (368g G3, `CompanyOwnTags::sharedOrderPages`, the owner decides). Page-keyed unique tables without the company
   (`daily_page_primary_item`, `page_day_*`, `cpp_snapshots`, `supply_excluded_pages`, `conversation_flow_contents`,
   `pancake_id`) would also collide on such a name. **Settled** by the owner's ruling (option 1, see "Owner's rulings"
   below): a channel name of both companies no longer refuses; any other name both use still does.
2. **tag-own before the move.** `company:activate` refuses until every target page, user and order has a company row.
   Run `company:tag-own` on the target before setup (Incepxion's rows stamped before Likha's arrive) and again just
   before activation. Every moved order already has its `likha` row, so tag-own never takes one.
3. **Ad and payment rows unique per server.** `ad_catalog.ad_id`, `ad_campaign_creatives.ad_id`,
   `ads_manager_reports (day, campaign_id, ad_set_id, ad_id)`, `payment_activity_ads_manager (transaction_id, ad_account)`
   and `campaign_assignments.campaign_id` have no company in the key. If both servers synced the same ad account, history
   (live) leaves Likha's row out and counts it as `kept`; `campaign_assignments` (setup) stops. Check `meta_ads.accounts` of
   both copies, and `--verify` must show `kept 0` on these tables.
4. **Per-company keys the source never saved** (`chatblast.paused`, `night_*`, `order_encode_*`, …): Likha reads the
   target's plain value (`CompanySetting::readKey` falls back to it). `--plan` lists them as notes. The owner ruled that
   Likha must keep its code default; not built yet, a mechanism is needed (open question 1).
5. **`company.likha.orders.channel_prefixes`** must not be saved on the target before setup with another value (setup
   refuses on a differing `company.likha.*` row).
6. **After setup the target is no longer `Company::single()`** (rows name an inactive company, 368c): every company scope
   adds its SQL from then on, before activation. Watch the slow query log after setup on the rehearsal.
7. Gone on today's code (target migrated): `chatblast_campaigns.kind` and `night_run_steps (night_date, kind)` unique per
   server. The rest of the earlier list stands: a shared e-mail (Ai1, renamed by hand), differing unmarked settings,
   page ids without a `botcake/page_id` row, values an older source key encrypted (`--skip-undecryptable`).

### What 368k and 368l will still change (read from their branches)

- **368k** (`f547c301`, on 368j): no migration, no setting. With two or more companies `/owner/private` reads each view's
  own roster from its orders (by order id, `SummaryDays` part `roster`, cache) instead of `daily_page_primary_item`. The
  move's copy of `daily_page_primary_item` is unchanged (setup); its shared-name collisions (blocker 1) stay.
- **368l** (`533c69e2`, wip): `page_item_settings.host_scope` (migration `368710`). When 368l is merged here,
  `page_item_settings` becomes a host table (setup; its `pages` column then stops claiming names); `CatalogTest` fails until
  it is. `ViewerRows`: the owner sees only his own company on tasks, checklists, playbooks, AI follow-ups and users (no data
  change). `AllowedIpController` keeps the owner's view of every company's IPs.

### Rehearsal run order (today's code: main `aa30903f` + 368j + this branch; superseded by the 372i run order below)

1. Restore the two copies (snapshots taken close together; MySQL 8, a server like the live target). Source copy: a
   SELECT-only user. Target copy env: `APP_COMPANY=incepxion`, `APP_COMPANY_ROWS=true`, outbound calls off, `SOURCE_DB_*`
   to the source copy.
2. Target copy: `php artisan migrate` (both copies are on the same code, so nothing new on the source); add
   `company_move.is_copy = 1`; put the 371 key file `storage/app/company-transfer/source-app-key-likha` in place
   (mode 600).
   2a. The shared e-mail (owner, 2026-12-13): one single-row UPDATE by id on each side, the id read first with a
   SELECT on that side. Source (Likha): `UPDATE users SET email = 'aiautomationking+likha@gmail.com' WHERE id = <likha id>
   AND email = 'aiautomationking@gmail.com';`. Target (Incepxion): `UPDATE users SET email =
   'aiautomationking+incepxion@gmail.com' WHERE id = <incepxion id> AND email = 'aiautomationking@gmail.com';`. Each
   must report 1 row. On the rehearsal on both copies; live on both production databases before the live `--plan`. A
   data step, not code.
3. Target copy: `php artisan company:tag-own --dry-run`, then `company:tag-own`. With this branch it no longer gives the
   names in `database/company_move/pages.php` the target's company (setup retags any it gave before).
4. `php artisan company:move --from=likha --plan` until it has no blockers (blockers 1, 3–5 above and the old ones). Save the
   notes: the allowed IPs to add, the inherited per-company keys, the shared channel names, and the rows left out per
   table (waybills the target holds; page-level rows on shared channel names), the assigned page names with the
   target's orders that stay the target's, the stress-test rows left out, and the Unknown ad note.
5. `--phase=setup --target-is-copy`, then `--phase=recent --days=60 --target-is-copy`, timing each. Check: users have
   `company.user.<id> = likha`; Likha pages have `site/company = likha` (the 25 assigned names too); the target's
   older orders under those names have `macro_output_pages.host_scope = incepxion` (2,424 on the rehearsal); `company.likha.active = 0`;
   `--verify --table=macro_output --table=macro_output_pages` OK; a moved order's ref is `likha-mo-<old id>`.
   Boardroom: Likha's `br_credentials` rows are on the target after setup (owner, 2026-12-13): 4 on the rehearsal,
   held with `--hold-encrypted` (`br_credentials.secret_encrypted: 4 … held` in the setup output); on the real move
   each secret decrypts with the target's key.
   5a. Site read actors (spec 378): setup writes `company.likha.site_read.actors` = Likha's `site_read.actors` row,
       unchanged (gateway account ids, not user ids). Check it matches the source row, and that the target's plain
       `site_read.actors` (Incepxion's own) is unchanged. No source row: no row is written and Likha's reads stay off.
       A different `company.likha.site_read.actors` already on the target refuses in `--plan`.
6. Before activation: `php artisan migrate --path=database/migrations/later/2026_12_11_369440_add_host_scope_index_to_jnt_waybill_tables.php`;
   `company:tag-own` again; `company:sender-check`.
7. `php artisan company:activate likha` (refuses while blocker 2 is open, or on a shared name that is not a channel of both;
   it lists the shared channel names it accepted). Then the owner adds Likha's IPs from
   the `--plan` note with the company picker set to Likha. Check: `schedule:list` shows the `--company=likha` lines; a
   Likha user signs in; a test message on a Likha page gets the bot's reply; `/owner/private` per company.
8. `--phase=history --max-rows-per-second=N --target-is-copy`; `--stop` once and run it again to see the resume.
9. Change rows on the source copy, then `--phase=resync --since=<step 8 start> --target-is-copy`.
10. `--verify`: every table OK; `kept` only on tables the target's bot writes after the switch, and 0 on the ad tables.
    The waybill tables and the page-level tables also print their left-out counts; they must equal the `--plan` notes.

Live: the same order with `--confirm-live=<token>`. The switch (incepxionbot, DNS) goes with step 7.

### Tests (Herd PHP 8, sqlite)

The output of each run is kept outside the repository (scratchpad folder `372b-out`).

| Run | Result |
|---|---|
| `tests/Feature/CompanyMove` on `37eeec4c` | OK, 33 tests, 1,334 assertions (27 before; new: the host_scope guard, the settings marking, address notes per company, order company rows, stamped host tables, track-sync kinds, the plan notes) |
| `tests/Feature/Company` (in the full run) | OK, 807 tests, 7,163 assertions, 1 skipped |
| Full suite on `90bb564b`, 37 groups, 6 at a time | 10,004 tests, 300,458 assertions, 6 failing, 28 skipped |

The 6 failures:
- the 3 known ones: `ExampleTest`, `ItemTableFitScriptTest`, `SharedPagesBasePinTest` `/owner/private`;
- 3 parallel flakes that pass alone: `ItemEditLogTest` (6 tests OK), `QuotePhotoTest` (5 OK) and `AstraReplayCommandTest`
  (19 OK). The two Item tests list files on the shared fake disk that another group wrote at the same time
  (`supply_receipts/test-receipt.png`).

No new failure. Every PHP file the branch changes passes `php -l`.

Note: 368j went live on 2026-12-13 15:38 as `970bb220` on main. Merged into this branch as `8ebf4bb7` (see
"Owner's rulings" below).

### Owner's rulings (2026-12-13) and what was built on them

Merged main `970bb220` (368j live) into this branch: `8ebf4bb7`, no conflict and no file change (the branch already had
`aa30903f` and 368j's `1cf3aba9`).

**Channel names (option 1, no renaming).** Both companies keep the same channel names (TELE, 4RO, FF, …); the company
recorded on each order (`macro_output_pages.host_scope`) decides who sees it.
- A source page name is a **shared channel** when the target uses it too (its own rows, or another company's page
  company row) and it matches **both** companies' channel lists: the source's `company.likha.orders.channel_prefixes` and
  the target's `company.incepxion.orders.channel_prefixes` (368c-6 `OrderChannels`). New class `SharedChannels`.
- `--plan` no longer refuses a shared channel; it prints them in one note. Any other name both use still refuses. A name
  that is a channel of one company only gets a hint in its blocker ("a channel of likha but not in incepxion's channel
  list"): adding the prefix to the other list is the owner's choice.
- The move writes no `site/company = likha` row for a shared channel (the target's own row stays the only one); Likha's
  orders of that name get their `likha` row as before (`OrderRows`).
- `company:activate` (368g G3, `CompanyOwnTags::sharedOrderPages`): a name used by both companies' orders is accepted
  when it is a channel in the list of every company that uses it **and** every order of the name has its
  `macro_output_pages` row; the accepted names are printed after activation. Anything else refuses as before (the
  existing 368g test, where incepxion has no channel list, still refuses `TELE 1`).

**Page-keyed tables.** The smallest safe option: the source rows on a shared channel name are left out of the
page-level tables that have no company column (new catalog option `shared_pages`), so the target's rows keep their
meaning for Incepxion. The left-out rows are counted by `--plan` (note per table) and `--verify` ("left out: shared
channel names N"). 368k does not cover it: it changes only `/owner/private`'s reads, and 368k is not on this branch.

| Table | Unique key | What the move does on a shared channel name |
|---|---|---|
| daily_page_primary_item | (ts_date, page_key) | left out; the target's row stays. It is a roster of every company's orders (368i M2): a recompute on the target (`supply:refresh-primary-items` over the moved days) would fold Likha's orders in. Not run by the move (question 2). |
| page_day_actions, page_day_ceo_actions, page_day_claude_actions | (page_key, ts_date) | left out; the target's notes stay |
| page_day_action_logs, page_day_ceo_action_logs, page_day_claude_action_logs | none | left out with their actions |
| cpp_snapshots | (snapshot_date, snapshot_bucket, page_name) | left out; the target's snapshots stay |
| supply_excluded_pages | (page_name) | left out (a Likha exclusion would hide the name from Incepxion's supply too) |
| conversation_flow_contents | (page_name, flow_name) | left out |
| pancake_id | (pancake_page_name), (pancake_page_id) | left out |
| page_settings | none on the page | left out, Likha's `site/company` row included (it would give the name a second company) |
| page_item_settings | none | left out (Likha's item prices on the name would apply to Incepxion's). 368l makes it a host table; then the option goes. |
| page_jnt_mappings | (page, host_key) | host: copied, stamped `likha` (already per company) |
| macro_output, order_encodes, ai_checker_logs, jnt_checker_run_items, jnt_orderquery_runs, likha_orders, cancel_detectors, conversation_trackers, botcake_* chat tables, ads_managers | none | copied as before: each row belongs to an order, run or chat, not to the page |

Consequence for Likha: on the target its view of a shared channel's page-level data (item prices, supply exclusion,
page-day notes, CPP snapshots, the roster's primary item) is the target's. The left-out counts in `--plan` show how
much that is.

**Q2 (per-company keys Likha never saved).** Second ruling: option (a). Setup writes `company.likha.settings.own_only = 1`
(`absent` mode: never overwritten), and `CompanySetting::readKey` no longer falls back to the plain key for a company
with that row: Likha reads its own saved row or, without one, the code default, exactly as on its own server, for
every per-company key (the "no row" ones included). The server's own company never reads the row (the check runs only
for another company, after its company row was not found), so a one-company server and Incepxion run the same queries
as before. `--plan` still lists each key Likha never saved ("likha reads its code default, not the target's value").
Tests: `CompanySettingTest::test_a_company_with_the_own_only_row_never_falls_back_to_the_plain_key` and
`SetupPhaseTest::test_setup_writes_the_own_only_row_so_likha_reads_its_code_default` fail before, pass after.
After it: `tests/Feature/CompanyMove` OK, 37 tests, 1,386 assertions; `tests/Feature/Company` OK, 809 tests, 7,186 assertions,
1 skipped (full suite not run for this step, as asked).

**Q3 (address notes).** Built as ruled: Likha's notes start as its own, separate library on the target, under the
owner's "own company only" rule. This replaces the plan's merge (plan 4.4 / Q4).

**Q4 (allowed IPs).** Stay out of the tool; the owner adds them himself. `--plan` lists Likha's IPs as a note.

**Q5 (waybills on both servers).** The target's row stays. `--plan` prints per `skip_on` table how many source rows the
target already holds (`from_jnts`, `from_jnts_2`, `jnt_latest_scans`, `jnt_return_scanned`, `chatbot_content_answers`),
and `--verify` prints "left out: held by the target N" on those tables.

**Tests** (each new test fails on the code before this change, and passes after):
- `SharedChannelsTest` (CompanyMove): TELE in both companies → tag-own, `--plan` has no blockers, the phases run, no
  Likha page company row, the target's page-level rows stay, `--verify` OK with the counts, `company:activate likha` OK,
  Likha sees only its 2 TELE orders and Incepxion only its 1; a non-channel name, and a name in one channel list only,
  still refuse; the waybill counts in `--plan` and `--verify`.
- `SharedOrderNamesActivationTest` (368g): G3 accepts a channel of both once every order has its row, and refuses a name
  in one list only until the owner adds it.

| Run | Result |
|---|---|
| new tests before the change (app code reverted) | 4 of 7 fail (the 4 new ones) |
| new tests after | OK, 7 tests, 76 assertions |
### Second rulings (2026-12-13)

1. Q2: option (a), built (above).
2. The roster row of a shared channel (`daily_page_primary_item`): the target's row stays, as built. With two companies
   368k/368l compute each company's roster from its orders.
3. Channel lists: the coordinator checks them on the rehearsal copies.

### Report: where a Likha viewer would meet Incepxion's row on a shared channel name (no build)

After the move a shared channel name (e.g. `TELE Ana`) has Incepxion's `site/company` row on the target (tag-own), and
the page-level tables hold only Incepxion's rows for it. Read on this branch (`main 970bb220` + 372); 368l (`feat/368l`,
`bada524a`) touches none of these reads (its diff only shows them as context), so none is scoped by 368l.

**Shown to a Likha viewer (leaks):**

| Table | Read | What Likha sees |
|---|---|---|
| page_day_actions | `OwnerPrivateController::itemSummary` (`app/Http/Controllers/OwnerPrivateController.php:2465`) | Incepxion's end-date action note on the TELE row of Likha's `/owner/private` (unscoped `where ts_date`; the row shows because Likha has its own TELE orders) |
| page_day_actions | `OwnerPrivateController::pageRangeBreakdown` (`:4627`) | Incepxion's per-date notes for TELE (no `ensurePage` in this method) |
| page_day_claude_actions | `claudeNotesFor` → `PageDayClaudeActionService::forDate` (`OwnerPrivateController.php:1794`, `app/Services/PageDayClaudeActionService.php:132`) | Incepxion's Claude action/reason for TELE (CEO, or a role the CEO ticked) |
| page_day_claude_actions | `pageRangeBreakdown` → `forPage` (`OwnerPrivateController.php:4647`, `PageDayClaudeActionService.php:157`) | the same, per date |
| page_day_ceo_actions | `itemSummary` → `PageDayCeoActionService::forDate` (`OwnerPrivateController.php:2486`) and `pageRangeBreakdown` → `forPage` (`:4651`); the service extends `PageDayClaudeActionService` | Incepxion's CEO action for TELE |
| supply_excluded_pages | `SupplyExcludedPage::excludedSet()` (unscoped model) in `JntSupplyController::index` (`app/Http/Controllers/JntSupplyController.php:410`), `OwnerPrivateController::itemSummary` (`:1924`), `renderBreakdownMatrix` (`:3812`), `dailyDataImpl` (`:5382`) | not a row on screen, but Incepxion's exclusion of TELE is applied to Likha's Proj Profit% |
| pancake_id | `PancakeChat::pageId` (`app/Services/PancakeChat.php:71`) via `MacroOutputController.php:68` (an order's chat lookup) | Incepxion's Pancake page id for the name (a channel has no Pancake page in practice) |
| pancake_id | `PancakeConversationIndexController.php:68` (page dropdown) | every company's Pancake page names, not only shared ones (an older 368 gap) |
| page_settings | every read by page name: `PageSettings::get` / `all` / `allWithIds` (`app/Services/PageSettings.php:399`, `:410`, `:419`) | any setting Incepxion keeps on the TELE name |

**Hidden from Likha instead (no leak, but Likha loses its own view of the name):** the `site/company = incepxion` row
makes `Company::ofPage(TELE)` Incepxion's, so the page-tag scopes leave TELE out for Likha and `Company::ensurePage`
(36 call sites) answers 404:
- `cpp_snapshots`: `CPPController.php:667`, `:1086`, `HourlyTimeline.php:64` (`Company::scope` on `page_name`);
- `conversation_flow_contents`: `BelongsToCompanyPage` global scope (`ConversationTrackerImportController.php:440`, `:660`), `flowsSave` 404 (`:691`);
- `supply_excluded_pages` list `JntSupplyController.php:1452` (scoped), store/destroy 404 (`:1487`, `:1499`);
- `pancake_id` mapping screen `PancakePageIdMappingController.php:16` (scoped);
- writes: `saveAction` / `actionLogs` 404 (`OwnerPrivateController.php:4861`, `:4943`), Claude/CEO notes refused by
  `PageDayClaudeActionService::pageKeyKnown` (`:176`, the current company's roster keys).
Order reads through `OrderPages::scope` (by each order's row) do show Likha its own TELE orders.

**Size of a fix (host_scope, the 368l way).** An additive `host_scope` + `host_key` with the unique keys widened to
`host_key` on 11 tables (`page_day_actions`, `page_day_ceo_actions`, `page_day_claude_actions`, their 3 logs,
`cpp_snapshots`, `supply_excluded_pages`, `conversation_flow_contents`, `pancake_id`; one migration), reads through
`Company::scopeHost` and writes stamped with the company at about 25 sites in 9 files (`OwnerPrivateController`,
`PageDayClaudeActionService`, `SupplyExcludedPage`, `JntSupplyController`, `CPPController`, `HourlySpend`,
`HourlyTimeline`, `PancakeChat`, `PancakeConversationIndexController`, plus `ConversationFlowContent` from the page-tag
trait to host), one-company SQL pinned byte-identical as 368l did, and in 372 those tables become `host` (stamped
`likha`) instead of `shared_pages`. About the size of 368l (roughly 1,000 to 1,500 lines with tests). `page_settings`
is not in that estimate: it is the page registry itself (`site/company` decides `ofPage`, `ensurePage`, every page-tag
scope), so a per-company row there is a separate 368 design: for example, treat a channel name of both companies as
"each company's" in `Company::ofPage`/`ensurePage` and let `OrderPages` decide per order. Larger than the host_scope
part.

### Read windows (2026-12-13)

The rehearsal `--plan` on a fresh RDS copy (cold disk) stopped twice after about 25 minutes with MySQL 3024 (the 15 s
read cap) on `select distinct page_id from chatbot_replies where id between 1 and 1000000`, then on the next window.

Every windowed read of the move now goes through one helper, `App\Support\CompanyMove\Windows`:
- it starts at the old window, and a read that gets 3024 (only that error) is read again from the same id with half the
  window;
- the floor is 5,000 ids. A read that still gets 3024 at the floor stops the move with the table, the column and the
  range (`Stopped: chatbot_replies.page_id: the read of ids 1..5000 ran past the source read cap ...`);
- after 3 reads in a row that finish, the window doubles again, never above the start;
- only the read is retried. The writes and counts of a window run once, after its read.
- The cap itself is unchanged (`company_move.source_read_ms`, 15,000).

| Read | Start window |
|---|---|
| `Specials::distinct` (page names and page ids in `--plan`, the target's own names, page company rows) | 1,000,000 ids |
| `Planner::leftOut` (skip_on and shared channel counts in `--plan`) | 5,000 ids |
| `Planner::encryptedCounts` (was `chunkById(2000)` with `whereNotNull`; now id windows) | 50,000 ids |
| `Copier::copyRows` (setup and history batches, a row limit) | `company_move.batch` rows (5,000) |
| `Copier::copyRecent` (recent) | 50,000 ids (scan) or the batch |
| `Copier::resync` | 10,000 ids |
| `Verifier::verify` and the `macro_output_pages` check | 5,000 ids |

`--plan` prints one line per windowed read, with the time since the plan started:
`[<since plan start> s] chatbot_replies.page_id: ids <min>..<max> in <n> reads, window now <w> (start 1,000,000, smallest <s>), <this read> s`
(the format only; no rehearsal numbers yet),
and a `still reading` line every 60 s while one read runs longer.

`max()`/`min()`: every one on the source is on the primary key (`id`, or `macro_output_id` on `macro_output_telesms` and
`macro_output_pages`, both their primary key). One is not a plain primary-key read: `Planner::plan` reads the
target's highest own id as `$ctx->own($table)->max($pk)`, which is `max(id) where (id < offset + 1 or id > top)`. MySQL
does not answer a MAX with an OR from the index end, so it walks the target's whole primary key per table. It is on the
target (no cap), so it does not stop the plan, but on the live target's big tables it is a long read. Fixed:
`Context::ownMax` reads `max(id) where id > top` and, when that is empty, `max(id) where id < offset + 1` (two reads
from the end of the key). No `min` used that pattern. Test: `ReadWindowsTest`, ids only above top, only below the
offset, both, none, and no ` or ` in the max reads.

Test: `tests/Feature/CompanyMove/ReadWindowsTest.php` makes the source answer 3024 to every `chatbot_replies` window
above 20,000 ids (and, in a second test, above 3,000). It fails on `0e5647e8` with the rehearsal's error and passes now.

Runs (Herd PHP 8.4, sqlite): `tests/Feature/CompanyMove` OK, 44 tests, 1,457 assertions (7 new); `tests/Feature/Company`
OK, 809 tests, 7,186 assertions, 1 skipped.

### First rehearsal `--plan` refusals (2026-12-13, on `15a08343`)

The plan finished in about 20 minutes with no read-cap error and 54 refusals: 2 schema, 4 source key, 1 setting,
1 e-mail, 20 page ids and 26 page names.

| Refusal | Cause | Done here / step | Owner |
|---|---|---|---|
| `roles.access_level` missing on the target | Added on Likha by two migrations of 2025-07-06 that were deleted from the code two days later (`9bdf91c4`); Incepxion was built after that. The Roles screen still writes the column (`RoleController`), so adding or editing a role fails on Incepxion today. | Migration `2026_12_13_372200_restore_access_level_on_roles` (nullable, default 1, nothing when the column is there). | Release, as part of 372 |
| `from_jnts_2` lacks `address`, `sender_phone`, `item_weight`, `valuation_fee`, `payment_method` | The first version of `2026_09_25_100000` (`b969282b`) added them to four tables and Likha ran it; `0d8d2545` took them back to `from_jnts` only, so a later migrate never touches them. No code reads them on `from_jnts_2`. | Catalog `drop_empty`: left out while every source value is NULL (`--plan` counts them in id windows); a value refuses. | Only if the next plan counts values |
| Source key missing (4) | Spec 371's key file is not on the target copy yet. | Put the file in place (mode 600, the app user's), run `--plan` again; values an older key encrypted are then counted (`--skip-undecryptable`). | No |
| `nav.299_chat_before` | The 299 migration's undo note: this database's `nav_links` ids. | Marked `target`; a `target` key is now never copied, even when the target lacks it. | No |
| `aiautomationking@gmail.com` on both | The code refuses; the spec's decision (Facts) is to rename it by hand on both sides (+likha / +incepxion). | Data step before the move. | Confirm the rename |
| 20 page ids `990000000000001`–`020` | Ids of the fake Botcake stress-test pages (`botcake:stress-page`, prefix 99). Its `--cleanup` deletes the page's settings but not its `chatbot_reply_tags`, `chatbot_comment_events` or `botcake_send_requests` rows; most likely those rows are left (the next `--plan` names the table). | `--plan` now names the table.column of each id and marks 99… test ids. | Skip rule |
| 26 page names | A page name is the key of page-level data; the target already has these names for Incepxion. | `--plan` now shows each side's Facebook page id (same page, or two pages with one name, active or not). | Per name |

Tests: `RehearsalRefusalsTest` (7; 6 fail on `15a08343`). Runs: `tests/Feature/CompanyMove` OK, 51 tests, 1,474
assertions; `tests/Feature/Company` OK, 809 tests, 7,186 assertions, 1 skipped.

### Owner's rulings after the first rehearsal (2026-12-13, "oo lahat") and what was built

1. **25 page names belong to Likha** (Alexa Angeles … Xia Alvarez). They are active Likha pages. Incepxion holds 2,424
   older copies of their orders (Sep to Dec 3, 2025, each matching a Likha order on TIMESTAMP, PAGE and fb_name, none
   with a waybill) and nothing else under them.
   - The input is the reviewed file `database/company_move/pages.php` (config `company_move.pages_file`): company =>
     names. Read by `App\Support\CompanyMove\AssignedPages`.
   - `--plan`: such a name is not refused. A note per name gives the target's orders that stay the target's and how many
     get their row in setup, and that setup moves the company row from incepxion to likha. It still refuses when the
     target uses the name for anything else (another page-column table, or a page setting other than its company
     row), when the target's company row names a third company, or when a target order under it has another company's row.
   - Setup: per name, in one transaction, first every own order of the target under it gets a `macro_output_pages`
     row with `host_scope = incepxion` (a missing row is written, a NULL one set; they are not deleted or otherwise
     changed), then the name's `site/company` row is set to likha (also over the row tag-own wrote). Likha's orders move
     as usual with their `likha` rows. Incepxion sees exactly the orders it saw; Likha sees its own.
   - `company:tag-own` never gives these names the target's company, and an own order under one with no row gets a row
     naming the target. `company:activate likha` accepts them once every order under them has its row, and lists them.
2. **"Unknown ad"** (`HourlySpend::UNKNOWN_PAGE`, the ad spend with no page; only the server's own company writes it,
   368b): no longer refused. Likha's rows under it are left out like a shared channel's (`cpp_snapshots`, counted in
   `--plan` and `--verify`), and it gets no page company row, so it stays Incepxion's.
3. **Stress-test page ids** 990000000000001 to 990000000000099 (`botcake:stress-page`, config
   `company_move.stress_page_ids`): rows with such a page id in any `page_ids` column are never copied (setup, recent,
   history, resync); `--plan` counts them per table (`left out (stress test, …)`, one grouped pass with the unmapped
   page id check) and `--verify` prints `stress test N`. Other unmapped page ids still refuse. Rehearsal: 115,902
   `chatbot_reply_tags` rows.
4. **The shared e-mail**: the rename is a data step (run order step 2a), not code.

Tests: `AssignedPagesTest` (6). Runs: `tests/Feature/CompanyMove` OK, 57 tests, 1,518 assertions; `tests/Feature/Company`
808 of 809 pass, 1 skipped; the one failure, `Review2MinorsTest::test_r2_the_followup_command_fails_when_a_company_s_pass_failed_and_still_runs_the_others`,
fails the same way on `9eb85e30`: it depends on the clock (AiFollowups::LATEST_MINUTES, 21:00; run after 21:00). Not from this change.

### Rehearsal without the source key: `--hold-encrypted` (2026-12-13)

A rehearsal box must not get Likha's APP_KEY, and spec 371's sealed transfer would write on Likha production for a
throwaway box. So a rehearsal can run without the key file:

- `--hold-encrypted` is refused unless `--target-is-copy` is given too and the target's app_settings
  `company_move.is_copy` is `1` (checked before anything, for `--plan` and `--verify` as well as the phases).
- With the key file missing (or unusable), the plan and the phases do not refuse on encrypted values. Every value the
  move would encrypt again (`Context::reencrypt`: the Catalog `enc` columns and app_settings values) is held: written
  as NULL, or empty where the column takes no NULL (`br_credentials.secret_encrypted`); an encrypted app_settings value
  is not written at all (its key stays absent on the target). `--plan` prints one note per column
  (`… N encrypted value(s) held (no source key, rehearsal)`), the phases and `--verify` print the counts.
  The rehearsal's four columns: app_settings.value (1), users.password_plain (3), page_settings.value (865),
  br_credentials.secret_encrypted (4).
- Everything else runs as in a real move (same reads, windows, writes), so the timings hold.
- `--verify`: a held value (source encrypted, target NULL or empty) is not a difference; it is counted as held.
- With the key in place the flag changes nothing. Without the flag the missing key refuses exactly as before.

Rehearsal run order: add `--hold-encrypted` to every `company:move` line (with `--target-is-copy`); skip step 1's key file.
Tests: `HoldEncryptedTest` (3). Runs: `tests/Feature/CompanyMove` OK, 60 tests, 1,563 assertions; `tests/Feature/Company` 807
of 809 pass, 1 skipped, 1 failure: the clock-dependent `Review2MinorsTest` (after 21:00), pinned on `feat/368i` (`a2377ca5`).

### Rehearsal setup failure: the reservation ran inside a transaction (2026-12-13, on `ae83e966`)

Setup stopped twice with `There is no active transaction` right after creating a table's progress. Cause:
`Copier::start` ran the id reservation (`Writer::reserve`: on MySQL `ALTER TABLE … AUTO_INCREMENT`) inside the
transaction that saves the progress. MySQL commits the open transaction on any DDL, so the progress was saved in
autocommit and Laravel's own commit then threw (a `PDOException`, printed without the table or a trace).
`ReservationDdlTest` reproduces it on SQLite by doing what MySQL does there (a reservation inside a transaction commits
it): on `ae83e966` every phase stops with `roles: PDOException: There is no active transaction`.

- **Fix**: the reservation runs on its own, before the transaction that saves the progress; `Writer::reserve` refuses
  inside a transaction on every driver. A run stopped between the two finds no progress and does both again (the moved
  range is checked empty first, the top is the same or higher), so the progress never says reserved when the target is
  not. Progress written by the old code (the ALTER ran, then the progress) counts as reserved.
- **Empty source table** (0 rows, e.g. `permissions`): no reservation; the progress says `reserved: false`, and the
  reservation is made (outside a transaction) before its first row, in any phase.
- **Other phases**: recent, history and resync reach the reservation only through `Copier::start` (now also the late
  one before a first row); no other DDL runs during a phase (the `SET SESSION` lines are not DDL). Tested: setup,
  recent, history and resync with the MySQL-like check, nothing inside a transaction.
- **Errors**: a failed phase prints `<table>: <exception class>: <message>` and logs `COMPANY_MOVE_FAILED` with the
  company, phase, table and the whole exception (trace) to laravel.log.
- **Speed**: a phase still runs the plan's checks before its first write, but the per-table source scans (drop_empty
  values, encrypted values, page ids) cover only the tables this run writes, and the left-out counts (notes only) are
  not read. On setup and history, a table already copied to its end with no source row past its watermark is left out
  (a retry does not scan it again); one with a new row is scanned. Printed as `Checks: the per-table source scans cover
  the N table(s) this run writes, not the M finished with nothing new.` Global checks (settings, users' e-mails, page
  names, ids and columns) always run. Reusing the saved `--plan` result instead is not safe: Likha keeps writing, and
  some checks (drop_empty values, page names) have nothing behind them at write time.

Tests: `ReservationDdlTest` (5). Runs (with `a2377ca5` picked in, the clock pin of `Review2MinorsTest`):
`tests/Feature/CompanyMove` OK, 65 tests, 1,593 assertions; `tests/Feature/Company` OK, 809 tests, 1 skipped.

### Site read actors per company (spec 378, 2026-12-13)

378 reads the site read actor list per company: `company.<co>.site_read.actors` of the signing company. The server's
default company keeps the plain row, and any other company reads only its own row (no row = off).

- Before: the move merged Likha's pairs into the target's plain `site_read.actors` row (a list key, with the user
  id offset added), and only when the target had that row. Under 378 that would have let Likha's actors read as
  Incepxion. The offset was also wrong there: the pairs are gateway account ids, not this site's user ids.
- Now (`Specials::settingsPlan`): the source's `site_read.actors` row is written as `company.likha.site_read.actors`
  with the value unchanged. The target's plain row is never made or changed. No source row: nothing is written (Likha's
  reads stay off). A different `company.likha.site_read.actors` already on the target is a `--plan` blocker; the same
  value is left alone.
- Run order step 5a. Tests: `RemapsTest` (the moved row; no source row writes nothing; a different target row refuses).
  `tests/Feature/SiteRead` still passes (168; only `SiteReadActors` names the key in `app/`).

### `br_credentials` after the rehearsal's setup (2026-12-13, on `38d49816`): not a bug

The plan counted 4 `br_credentials.secret_encrypted` values, and after setup and recent the target had none of
Likha's rows and printed no held line. `br_credentials` is a history table (`Phases::of`: a plain copy table not in
`SETUP_COPY`; the boardroom tables in setup are `br_agents`, `br_groups` and `br_group_agents`). Setup and recent
never read it, so the 4 rows were not skipped or dropped: they are not written yet. `--plan` lists every table's
encrypted values, whatever its phase.

- `--hold-encrypted` (rehearsal): `--phase=history` writes the 4 rows with `secret_encrypted` = '' (the column takes
  no NULL), the other columns as they are, and prints `br_credentials.secret_encrypted: 4 encrypted value(s) held`;
  `--verify` counts them as held, not as a difference. A row of an agent the move shares with the target (same
  handle and fields) meets the target's (agent_id, provider) key and is kept as the target's, as in a real move.
- Real move (371 key in place): history re-encrypts each secret with the target's key.
- **Owner's ruling (2026-12-13): `br_credentials` is setup** (`Phases::SETUP_COPY`), so Likha's boardroom agents work
  right after activation, not after history. Setup now writes its rows: held under `--hold-encrypted` (the 4 rehearsal
  rows with '' and the held line in the setup output), re-encrypted with the 371 key on the real move. The lines above
  about history describe the code before this ruling.
- Tests (`HoldEncryptedTest`): setup writes the row and prints its held line under `--hold-encrypted`; with the key,
  setup writes the secret encrypted with the target's key, under the target's agent of the same handle.

### Final review fixes (372i, 2026-12-14): the switch is a freeze plus a catchup

The review found that a change made on Likha after a row was copied was lost: setup and recent copy while Likha is
live, and nothing brought later changes before activation. The switch is now: warm copy, freeze, catchup, verify,
activate, repoint. History stays in the background after activation.

#### Run order (supersedes "Rehearsal run order" above; rehearsal on the copies, then live)

1. Restore the two copies (rehearsal only). Target env `APP_COMPANY=incepxion`, `APP_COMPANY_ROWS=true`, outbound calls
   off, `SOURCE_DB_*` to the source with a SELECT-only user.
2. Target: `php artisan migrate`; rehearsal only: `company_move.is_copy = 1`. The 371 key file
   `storage/app/company-transfer/source-app-key-likha` in place (mode 600), or `--hold-encrypted` on the rehearsal.
   2a. **The e-mail rename** (owner, 2026-12-13), before the first `--plan`: one single-row UPDATE by id on each side,
   the id read first with a SELECT on that side. Source (Likha): `UPDATE users SET email =
   'aiautomationking+likha@gmail.com' WHERE id = <likha id> AND email = 'aiautomationking@gmail.com';`. Target
   (Incepxion): `UPDATE users SET email = 'aiautomationking+incepxion@gmail.com' WHERE id = <incepxion id> AND email =
   'aiautomationking@gmail.com';`. Each must report 1 row. Live: on both production databases.
3. Target: `company:tag-own --dry-run`, then `company:tag-own`.
4. `company:move --from=likha --plan` until no blockers. New blockers in 372i: a `br_credentials` row of an agent the
   target shares (item 2), and a plain `app_settings` key only the source has (item 8: mark it `company` or `target` in
   `database/company_move/settings.php`). Save the notes as before.
5. **Warm copy, Likha live:** `--phase=setup`, then `--phase=recent --days=60` (live: `--confirm-live=<token>`). Same
   checks as before (step 5 and 5a of the old order). This is the long part (rehearsal: setup 500 s, recent 2,068 s) and
   runs while Likha works normally.
6. Right before the freeze: `--plan` again (warm, it runs every per-table source scan; catchup skips them to keep the
   freeze short), and `--phase=catchup` once warm (optional: it brings what changed so far, so the frozen catchup
   writes less; it does not shorten the compare, which reads every row anyway).
7. **Freeze Likha** (Likha's server, by the deployer): `php artisan down` (maintenance: Forbeast and Botcake calls get
   503 and retry), stop its scheduler (cron line or `schedule:work`), stop the supervisor workers (`supervisorctl stop all` for Likha's programs) and check `ps` shows no artisan process
   left (queued jobs are not cleared; they stay in Likha's database, which is frozen). Nothing may write to Likha's
   database from here on.
8. Target: `company:move --from=likha --freeze-mark` (records `company_move.likha.frozen_at` = now).
9. `--phase=catchup` (live: `--confirm-live=<token> --max-rows-per-second=N`; batches of 1,000). For every setup and
   recent table it inserts the source rows missing on the target, updates moved rows that differ from the source, and
   deletes moved rows whose source row is gone. Only a run without `--table` that starts after the freeze mark and
   finishes counts (`company_move.likha.catchup`).
10. `--verify --table=<each setup and recent table>`. Must be OK: the source no longer changes.
11. `company:tag-own` again; `company:sender-check`; `company:activate likha`. Activation now refuses unless step 8 and
    a finished step 9 after it exist (item 1c). It also refuses an order with no company row (step 11's tag-own gives
    the target's own orders theirs).
12. Repoint: the switch (incepxionbot, DNS, Forbeast and Botcake webhooks to Incepxion). The owner adds Likha's IPs from
    the `--plan` note. Likha's site stays down for good.
13. Background, after activation: `--phase=history --max-rows-per-second=N` (live: with `--confirm-live`; it now covers
    only the tables that are not in setup, and recent tables only below their recent start). Then a last
    `--phase=resync --since=<freeze mark>`: on a frozen source it must report nothing to write; anything it finds is a
    process error to look at. Then the full `--verify` (rows the target changed after the freeze are counted as
    `changed on the target after the freeze`, not as differences).

#### 1d: history rows cannot change after the freeze

History covers the tables not in setup and, for the recent tables, the ids below their recent start. After step 7
Likha's database has no writer: the site is in maintenance, the scheduler, queues and supervisor workers are stopped,
and Forbeast and Botcake reach Incepxion after step 12. Likha is not started again, so no history row can change on
the source after the freeze; the step-13 resync is the check that this held.

#### What each review item became

| # | Fix | Test |
|---|---|---|
| 1a | `--phase=catchup` (`Copier::catchup`): setup tables whole, recent tables from their recent start (`p['recent']`, saved by recent even when no row is recent), insert-only tables only above their copied top. **Full-row compare** in id windows of 5,000 (adaptive read, throttled), not `updated_at`: `macro_output` gets raw UPDATEs that do not touch it (BotcakeCustomerMatcher sets `botcake_psid`), so `updated_at` would miss changes | `FreezeCatchupTest::test_1a_*` (raw waybill UPDATE, dispatched wait, deleted wait, new order with its company row, renamed user) |
| 1b | Run order above; catchup and verify of the setup and recent tables before activation | `test_1a_*` (verify OK before history) |
| 1c | `--freeze-mark`; `company:activate` refuses without a full catchup that started after the mark and finished | `test_1c_*` |
| 1d | History = all tables minus setup | `test_1d_*` |
| 2 | `br_credentials`: `keep_moved => agent_id`, `refuse_unmoved`: `--plan` (and every phase) refuses a credential whose agent is a shared target agent | `test_2_*`; `HoldEncryptedTest` now uses a Likha-only agent and checks `agent_id = offset + id` |
| 3 | `Copier::retrying` catches `DeadlockException` (1205/1213 in a nested transaction) and backs off | `test_3_*` |
| 4 | Resync skips updates on tables without `updated_at` (new rows and deletes only) and lists them | `test_4_7_*` |
| 5 | `SharedChannels::scan` runs under `Context::cappedTarget` (target `max_execution_time` = the source's cap); its result is saved in `company_move.likha.scan.shared_channels`; reused for 60 min before the freeze (`scan_cache_minutes`), after it only a scan made after the mark | `test_5_*` |
| 6 | `ALTER TABLE … AUTO_INCREMENT = N, ALGORITHM=INPLACE, LOCK=NONE` with `lock_wait_timeout = 5`, 4 tries (1, 2, 4 s) | `MysqlSessionTest::test_6_*` (recording MySQL connection) |
| 7 | Resync windows: target pk and `updated_at` only; full rows only for the changed ids; throttled | `test_4_7_*` (no `select *` on the target table) |
| 8 | `company.<other>.*` never written (note); a plain key only the source has is a `--plan` blocker | `test_8_*` |
| 9 | A database error prints and logs only the SQLSTATE, the driver code and the table (trace without arguments) | `test_9_*` |
| 10 | History and catchup on the live target need `--max-rows-per-second`; live batches at most 1,000 | `test_10_*` |
| 11 | A user's company row in the same transaction as its user batch | `test_11_*` |
| 12 | One run per company: `GET_LOCK('company_move.likha', 0)` on the target | `test_12_*` |
| 13 | The source's read-only and `max_execution_time` settings are set again on every new PDO (reconnect) | `MysqlSessionTest::test_13_*` |
| 14 | `information_schema_stats_expiry = 0` before reading AUTO_INCREMENT | `MysqlSessionTest::test_14_*` |
| 15 | `--table` refuses a table whose parent is neither given nor copied | `test_15_*` |
| 16 | `--verify` after the freeze skips target rows with `updated_at` after the mark and counts them | `test_16_*` |
| 17 | `AssignedPages::pin` checks existing rows instead of INSERT IGNORE; activation refuses a target order with no company row under an assigned name | `AssignedPagesTest::test_an_order_the_target_makes_*`, `test_pin_adds_rows_*` |
| 18 | The spec now says +1,000,000,000, as the config | docs |

`ReservationDdlTest`'s empty-table case now uses catchup (history no longer covers setup tables).

#### Freeze-to-activate estimate (from the rehearsal: setup 500 s, recent 2,068 s)

Catchup reads every row of the setup tables and of the recent tables from their recent start on both sides and writes
only the differences; verify reads the same rows again. A read pass costs about 0.6 to 1.0 of the warm copy time
(the copy also wrote every row; the compare reads twice but writes little):

| Step | Estimate |
|---|---|
| Freeze (down, scheduler, workers) and `--freeze-mark` | 2–3 min |
| Catchup of setup and recent (about 0.6–1.0 × 2,568 s) | 26–43 min |
| Verify of the setup and recent tables (same reads) | 26–43 min |
| tag-own, sender-check, activate | 3–5 min |
| **Total, freeze to activate** | **about 1 to 1.5 hours** |

To shorten it: verify during the freeze only the tables that decide who sees what (`users`, `macro_output`,
`macro_output_pages`, `page_settings`, `app_settings`) and run the full verify right after activation (item 16 makes
that valid): about 30–50 minutes. The next rehearsal measures it: catchup and verify print seconds per table.

### Window checksums: a shorter freeze (372j, 2026-12-14)

A freeze of 1 to 1.5 hours was too long for Likha staff. Catchup and verify now skip the id blocks nothing changed in.

**How.** Each window (5,000 ids) is split into blocks of 1,000 source ids (`company_move.checksum_block`). For each
block, one aggregate per side is read on the database server: `COUNT(*)`, `BIT_XOR(CRC32(row))` and `SUM(CRC32(row))`.
Here `row` is every column, sorted by name, as `CONCAT('v', value)`, or `'N'` for NULL (so NULL and `''` differ), joined
with `|`. On the target the blocks are numbered by `id - offset`, so both sides use the same block numbers.

**Each side is compared with itself, not with the other side.** A block is skipped when both its source checksum and
its target checksum are still the ones recorded when this step last left the block level (catchup, after its writes)
or found it clean (verify). Then nothing changed on either side since, so the block is still level. Every other block
(no record yet, a changed checksum on either side, new ids, different window edges) is read and compared row by row,
as before. Records are kept in one file per company, table and step under `storage/app/company-move/`, with a
fingerprint of what the mapping depends on outside the rows: offset, block size, shared channel names, stress page ids
and assigned names. A different fingerprint drops the records.

Why not a source-against-target checksum: the move's remaps can't be written in SQL. They include rows mapped to the
target's own rows (roles, nav links, agents), JSON ids, suffixed names, `host_scope`, and secrets encrypted again with
another key. Such a checksum would have to leave out so many columns that changes there would be missed. With each
side checked against itself, **no column is left out**. A changed id, user id, page id or encrypted value changes its
side's checksum like any other column, and the block is then compared with the full remap, as catchup did before.

Not skipped (read whole every time, as before): small tables (size S), and tables whose mapped row depends on other
target rows that a block checksum cannot see (`skip_on`, suffixed names, `insert_only`, the tables Specials writes).

The caps stay. The source session keeps `max_execution_time` 15 s with adaptive windows (Windows). The whole catchup and
verify walk runs under `Context::cappedTarget`, so target SELECTs are capped the same way (writes are not affected by
`max_execution_time`).

Verify keeps its own records, separate from catchup's. Its skip rests on its own earlier finding, so a catchup bug
cannot hide behind a skipped block. Blocks catchup wrote have a new target checksum and are compared again.
`--verify --full` reads every block, for the independent check after activation.

**Output.** Catchup prints `blocks_read`, `blocks_skipped` and `seconds` per table. Verify prints `blocks read`,
`skipped` and `seconds` per table.

#### Run order changes (on top of the 372i order above)

- Step 6, Likha still live: `--phase=catchup` (the first run reads every block and records it), then
  `--verify --freeze-set` (records the clean blocks). Repeat both right before the freeze. Each repeat reads only the
  blocks that changed since, so the last one shows how long the frozen run will take.
- Step 9, in the freeze: `--phase=catchup` reads the blocks changed since the last warm run.
- Step 10, in the freeze: `--verify --freeze-set`. It checks `users`, `page_settings`, `macro_output` and
  `macro_output_pages`, then the company rows: every moved user has its `company.user.<id>` row, every source page name
  has the moved company's row (shared channel names: none), the 25 assigned names are the moved company's and none of
  the target's orders under them lacks a row, and `app_settings` holds what setup writes. Every check must be clean.
- Step 13, after both history workers, the final history run (without `--table`) and the resync have finished (372p:
  verify is refused while a history worker runs): `--verify --full` over every table. Rows the target changed after the
  freeze are counted as `changed on the target after the freeze`.

#### Tests (`WindowChecksumsTest`, blocks of 2 ids in the tests)

- Equal checksums: the second catchup and verify read no row of `macro_output` (`blocks_read 0, blocks_skipped 7`).
- One changed row (a raw UPDATE on the source): catchup reads and fixes only its block (ids 8..9 on each side), and
  verify reads only that block.
- A remapped column (`page_settings.created_by`, a user id + offset) changed on the source is caught and fixed. Changed
  on the target, verify reports it.
- NULL and `''` give different checksums, and so does a value moved to the next column. A NULL that became `''` makes
  catchup read the block.
- `--verify --freeze-set` checks only those tables plus the company rows, and fails on a missing user company row.

Also on this branch: `c3e2e091` from `fix/378b-repoint-safety` (the 368i SQL test pins its fee date), cherry-picked.

#### Freeze-to-activate estimate (372j)

The frozen catchup still runs the checksum aggregate over every block of the setup and recent tables, on both sides.
But it reads no rows where nothing changed, and the warm passes have just read the same rows, so they are in the
buffer pool. From the rehearsal's warm copy (setup 500 s + recent 2,068 s), assuming the checksum pass costs 15–25% of
that copy:

| Step | Estimate |
|---|---|
| Freeze (down, scheduler, workers) and `--freeze-mark` | 2–3 min |
| Catchup: checksum pass over setup and recent | 6–11 min |
| Catchup: the blocks changed since the last warm run (a few minutes of Likha's work) | 1–2 min |
| `--verify --freeze-set` (checksums, the blocks catchup wrote, company rows) | 3–6 min |
| tag-own, sender-check, activate | 3–5 min |
| **Total, freeze to activate** | **about 15 to 30 minutes** |

The 15–25% is an assumption. The next rehearsal measures it: the last warm catchup and `--verify --freeze-set` before
the freeze print seconds and blocks per table, and their time is the frozen run's time.

### Re-review at 69b6e1ac (372k, 2026-12-14)

| # | Fix | Test |
|---|---|---|
| A | `--phase=catchup` (and `Copier::catchup`) refuses once `company.<co>.active` is on: after activation the target's rows are the company's own. | `FreezeSentinelTest::test_A_*` |
| B | On the live target, `--phase=history` refuses until `--freeze-mark`. Before it the source still changes rows history copies, and catchup (setup and recent) and resync would not bring those changes. A copy target is not affected. | `test_B_*` |
| C | `--freeze-mark` records a sentinel: the source's `@@GLOBAL.gtid_executed` (any user may read it) and, per moved table, max(primary key) plus max(`updated_at`) where it is cheap (size S/M, or an index starting on `updated_at`). The end of a full catchup and `company:activate` read it again and refuse when anything moved ("the freeze of likha leaked … macro_output: max id 12, now 13"). A read past the 15 s cap is no evidence either way. Activation also needs a clean `--verify --freeze-set` after the last catchup. Way out of a leak: stop the writer, `--freeze-mark` again, catchup, verify. | `test_C_*` (3), `FreezeCatchupTest::test_1c_*` |
| D | Row hash = MD5 over every column as `<byte length>:<bytes>` (NULL: `N`; MySQL `CAST(… AS BINARY)`, so collations never clash). Per block: COUNT, `BIT_XOR` of the first 64 bits, `SUM` (DECIMAL) of the last 64 bits. Checksum version 2, so the old records are dropped. | `test_D_*` (a value running into the next column, equal bit flips in two rows, the MySQL SQL) |
| E | Catchup and verify windows halve in whole blocks down to one block (1,000 ids) after a 3024, instead of stopping at 5,000. | `test_E_*` |
| minor | The records' fingerprint also covers the git commit, the Catalog, the settings marking, the maps of the shared tables and both sides' column lists. Columns are read again at each table's start. | `test_the_checksum_records_are_dropped_*` |
| minor | Reservation ALTER: `lock_wait_timeout` 1 s, 8 tries, 0.5 s apart. | `MysqlSessionTest::test_6_*` |
| minor | The run lock is checked per batch (`IS_USED_LOCK` = `CONNECTION_ID()`), taken again after a reconnect when free; the run stops when another session holds it. | `MysqlSessionTest::test_the_run_lock_*` |
| minor | Laravel's retry after a lost connection skips `beforeExecuting`, so the source connection's reconnector is wrapped too: the new session gets read-only and the 15 s cap before the query runs again. | `MysqlSessionTest::test_13_the_retry_*` |

**Boardroom (owner, 2026-12-14, "1 muna", option a).** After 368 the boardroom is global: no `br_*` table has a company or `host_scope` column, and nothing in app/Boardroom filters by company (only `EnsureCeo` gates the screens). Likha's CEO, CTO, COO and REVIEWER map onto Incepxion's as the plan says. Their 4 `br_credentials` rows are **left out**: `report_unmoved` replaces `refuse_unmoved`, and `keep_moved` stays, so a credential never attaches to a shared agent. `--plan` notes and setup prints `br_credentials: 4 left out (agent shared with incepxion)`. Those rows are not counted as held and are not a blocker. Incepxion's agents and keys serve both companies. A per-company boardroom is its own spec later. Test: `HoldEncryptedTest::test_a_credential_of_a_shared_agent_*`, `FreezeCatchupTest::test_2_*`.

**Old-order callbacks (not built; reported).** No inbound endpoint looks up an order today. J&T status is pulled (`jnt:track-sync-auto`, the sync jobs). Forbeast and TeleSMS orders are only sent out, and their failed sends are retried by our own jobs. `ForbeastOrders::rowIdOfRef` is called only by tests. The Botcake chat and gateway events key on page and psid, never on an order. If the order-core tables were moved whole in the warm phases, using the rehearsal's rows and rates:

| Table | Source rows (plan) | Recent copied | Extra | Warm rate | Extra warm |
|---|---|---|---|---|---|
| macro_output | 1,125,491 | 156,628 | ~968,900 | 2,290/s | ~7.1 min |
| jnt_shipments | 458,023 | 150,423 | ~307,600 | 2,796/s | ~1.8 min |
| from_jnts | 936,919 | 143,477 | ~793,400 | 4,348/s | ~3.0 min |
| order_encodes | 94,615 (estimate) | 147,299 (from id 1) | 0 | | 0 |
| macro_output_telesms | 41,372 | 41,391 | ~0 | | 0 |
| macro_output_pages | written with each order | | | | |

That is about 12 more minutes warm. Frozen, it would add about 4.5 to 8 minutes:
- macro_output checksums, in catchup and in `--freeze-set`: 2 × 1–1.8 min.
- jnt_shipments checksums: 0.3–0.5 min.
- from_jnts, which has `skip_on`, so no checksum skip: a full compare, 1.5–3 min.
- macro_output_pages over every moved order: 0.5–1 min.

That is over the 5 minutes, so it is reported before building.

### Re-review at 9b63b33c and the rehearsal (372l, 2026-12-14)

The rehearsal source has Likha's RDS parameters: `gtid_mode` OFF_PERMISSIVE (`gtid_executed` empty), `performance_schema` 0, and `likha_app` gets 1142 on performance_schema. Turning it on needs a reboot of production, which we won't do. So the freeze is **enforced**, not detected: the admin revokes the writes, and the move checks that they are gone.

| # | Fix | Test |
|---|---|---|
| S1 | `--freeze-mark` refuses while the source user can write to its schema. It reads `SHOW GRANTS FOR CURRENT_USER()` and refuses on INSERT, UPDATE or DELETE (or ALL) on `*.*` (less a partial REVOKE on the schema), on the schema (a LIKE pattern: `%`, `_`, `\_`), on one of its tables, or on a column. It then runs three probes, each preceded by `SET TRANSACTION READ WRITE` so the privilege answers, not the session's READ ONLY: `UPDATE users SET id = id WHERE 1 = 0`, `INSERT INTO users (id) SELECT id FROM users WHERE 1 = 0`, `DELETE FROM users WHERE 1 = 0`. Each changes no row even when allowed, and each must answer 1142. A probe that goes through refuses. Any other answer (1792 read-only, 1290 read_only) is "cannot confirm" and refuses. The same check runs again at the end of a full catchup and at `company:activate`. A mark from 372k (taken without the check) refuses: mark again. GTID is a warning only, and only when `gtid_mode` is ON. The performance_schema counter of the first 372l draft is dropped. | `FreezeLockTest` (4, on a MySQL connection that answers by query), `FreezeSentinelTest::test_S1_*` (3) |
| S2 | A read past the 15 s cap of a table's max id or max `updated_at` refuses ("cannot confirm the freeze"), both at the mark (nothing is marked) and at the second reading (catchup's end, activate). Per-table max id and `updated_at` stay as a second signal. | `test_S2_*` |
| M1 | `--phase=setup` and `--phase=recent` refuse once the company is active, or once a full catchup that started after the freeze mark has finished. After activation a setup would put the company's `company.likha.*` settings back to the source's. | `test_M1_*`, `SetupPhaseTest::test_setup_writes_the_active_row_*`, `AssignedPagesTest::test_setup_pins_*` |
| bug | **JSON compared as text** (rehearsal: users `nav_pins` DIFF for 1000000001; 81,053 `order_encodes` updated by a warm catchup on a clean copy). Setup, recent, catchup and verify all use one remap (`Mapper` → `JsonRemaps::navPins` / `forbeastRow`); the target value was right (`[8, 49, 9, 3, 17, 52]`). But MySQL hands a JSON column back in its own form (`[8, 49]`, `{"a": 1}`, its own key order) while a remap that changed an id writes compact JSON (`[8,49]`), and `Compare` compared the two as text. So every row whose JSON a remap changed counted as different: users with a remapped nav pin, `order_encodes` whose `forbeast` has a `row`. Catchup then "updated" them with the same content, and MySQL stored the same document again, so the next run counted them again. Fix: `Compare` compares a JSON column (typed json on the target, or a Catalog `json` remap column) by content: spaces and an object's key order do not count, a list's order does. Other text still compares byte for byte. **The copy needs no repair**: catchup wrote the source row as expected (the same values recent wrote, with the source's `updated_at`), and the JSON document is identical. Other JSON id lists: all of them (`flowGraph`, `eventDetail`, `orderIds`, `ledger`, `forbeastRow`, `stepMessages`, `reactionKeys`, `navPins`, `userIdList`, `astraAttachments`, `agentIds`, `agentsSnapshot`, `jntFilters`) go through `Mapper`, so all phases share them. The one JSON value outside it, the `ai_checker_allowed_user_ids` setting, is an app_settings text value that Specials compares itself. | `CatchupInvariantTest` (setup, recent, then a catchup with no source change: inserted 0, updated 0, deleted 0 on every table, `--verify` clean, both sides' JSON in MySQL's form; and the comparison itself) |
| minor | A 3024 in catchup's write step (the target reads: keys, the checksum after the writes) reads the window again, halved. The window is leveled from a fresh read, so what was already written is found level. At one block it is tried 3 more times, 0.5 s apart, then the run stops and names the range. The cap never changes. | `test_a_3024_in_the_write_step_*` |
| minor | The fingerprint's commit falls back, without a .git, to `files:<sha256>` of app/Support/CompanyMove/*.php, CompanyMove.php and CompanyActivate.php. It is never empty. | `test_the_checksum_records_are_dropped_*` |
| minor | `--verify` prints the `report_unmoved` line (`br_credentials: 4 left out (agent shared with incepxion)`). A credential whose agent does not exist on the source is counted apart: `1 left out (orphan agent_id: no such br_agents row)`. | `HoldEncryptedTest::test_a_credential_of_a_shared_agent_*` |

**The freeze step in the run order (372l; replaced by the 372m step below).** Replace `<db>` with Likha's schema, and run it for each user the listing below shows.

1. Stop Likha's scheduler, queues and workers, and put the site in maintenance (as before).
2. List who can write to the schema:

   ```sql
   -- global writes (the admin and rdsadmin show here too; leave those)
   SELECT User, Host FROM mysql.user WHERE Insert_priv = 'Y' OR Update_priv = 'Y' OR Delete_priv = 'Y';
   -- schema writes (Db is a LIKE pattern)
   SELECT User, Host, Db FROM mysql.db WHERE '<db>' LIKE Db AND (Insert_priv = 'Y' OR Update_priv = 'Y' OR Delete_priv = 'Y');
   -- table and column writes
   SELECT User, Host, Table_name, Table_priv FROM mysql.tables_priv WHERE Db = '<db>' AND (FIND_IN_SET('Insert', Table_priv) OR FIND_IN_SET('Update', Table_priv) OR FIND_IN_SET('Delete', Table_priv));
   SELECT User, Host, Table_name, Column_name, Column_priv FROM mysql.columns_priv WHERE Db = '<db>' AND (FIND_IN_SET('Insert', Column_priv) OR FIND_IN_SET('Update', Column_priv));
   -- the same through information_schema (as the admin it shows every grantee)
   SELECT GRANTEE, PRIVILEGE_TYPE FROM information_schema.SCHEMA_PRIVILEGES WHERE TABLE_SCHEMA = '<db>' AND PRIVILEGE_TYPE IN ('INSERT', 'UPDATE', 'DELETE');
   ```

   Also check `SHOW GRANTS FOR 'likha_app'@'%';` for roles (`GRANT <role> TO ...`). If a role carries the writes, revoke them from the role. The move's probe catches an active role either way.
3. Revoke, per user and host found:

   ```sql
   REVOKE INSERT, UPDATE, DELETE ON `<db>`.* FROM 'likha_app'@'%';
   ```

   If a user has them as `ALL PRIVILEGES ON <db>.*`, the same REVOKE removes the three and leaves the rest. If a user has them on `*.*` (not the app user), revoke them there, or leave that user out of every client during the freeze.
4. `php artisan company:move --from=likha --freeze-mark`. It refuses until the source user can no longer write, then catchup, `--verify --freeze-set` and activate as before. Both catchup and activate check it again.
5. Restore, only if the move is called off (after activation Likha's old site stays frozen):

   ```sql
   GRANT INSERT, UPDATE, DELETE ON `<db>`.* TO 'likha_app'@'%';
   ```

   Restore exactly what step 2 listed (table or column grants with their own `ON <db>.<table>` / column lists).

**The source user's privileges.** Nothing new: SELECT on the Likha schema (it has it). `SHOW GRANTS FOR CURRENT_USER()`, `DATABASE()`, `@@GLOBAL.gtid_mode` and `@@GLOBAL.gtid_executed` need no privilege. The probes need no privilege either: their answer, 1142, is the point. performance_schema is not used.

### Re-review at ab1c5906 (372m, 2026-12-14)

MySQL checks schema privileges when a session starts or runs `USE`, so a REVOKE does not reach a session that is already open. Such a session can keep writing through the freeze.

| # | Fix | Test |
|---|---|---|
| F1 | The write-access check (at `--freeze-mark`, at the end of a full catchup, and at activate) refuses while another session of the move's account is open. It reads `SELECT ID, HOST, COMMAND FROM information_schema.PROCESSLIST WHERE USER = SUBSTRING_INDEX(CURRENT_USER(), '@', 1) AND ID <> CONNECTION_ID()` and prints the id, host and command, never the SQL text. The run order kills those sessions. | `FreezeLockTest::test_F1_F3_F5_*` |
| F3 | Refuses when `information_schema.ROUTINES` shows a `SQL SECURITY DEFINER` routine in the schema, or `information_schema.EVENTS` shows an ENABLED event. Both write with their definer's rights. The run order disables events. | same |
| F4 | The checked privileges are INSERT, UPDATE, DELETE, DROP, ALTER, CREATE, INDEX, CREATE VIEW and EXECUTE (or ALL). The REVOKE removes all of them, and the way back restores exactly the saved `SHOW GRANTS`. | `FreezeLockTest::test_grants_that_still_write_refuse` |
| F5 | Refuses when a GRANT line does not match the parser (a role grant, an unknown form), or when `CURRENT_ROLE()` is not NONE. | `FreezeLockTest::test_F1_F3_F5_*` |
| F6 | JSON compare: decoded with objects kept as objects, keys sorted recursively, `{}` and `[]` distinct, value types strict (1 ≠ "1" ≠ 1.0), and no number-as-text shortcut. The remaps keep an empty object (and one keyed 0, 1, 2…) an object when they write it back, so `{"meta": {}}` is not turned into `{"meta":[]}`. | `CatchupInvariantTest` (both tests) |
| F8 | Once the write access is confirmed (it is checked before the per-table readings), a per-table max id / `updated_at` reading past the 15 s cap is a warning ("…ran past the source read cap at the freeze mark / now; not compared"), at the mark and on the second reading. The other tables are still compared. | `FreezeSentinelTest::test_F8_*`, `test_S1_gtid_*` |
| test | `CatchupInvariantTest` builds its fixture from `Catalog::tables()`: a row (id 5000) in each of the 26 tables with a `json`, `rows`, `enc` or `differ` option. JSON samples hold the fixture ids and an empty object, encrypted values use the source key, and the rewrite inputs are set (direct_key, dedupe_key, kind, a page's flow_id). Setup, recent and history run, and each fixture row must exist on the target. Then only json-typed columns (read from the migrations) on both sides are put in MySQL's form. Catchup must print inserted 0, updated 0, deleted 0 for every table it runs, and `--verify` must be clean. | |

**The freeze step in the run order (372m; replaced by the 372n step below).** Replace `<db>` with Likha's schema. Every listing below is saved to a file before anything changes (`mysql … -e "…" > freeze-<step>.txt`); the way back uses those files.

1. Stop Likha's scheduler, queues and workers, and put the site in maintenance (as before).
2. **Save who can write, and how (required).**

   ```sql
   -- every account row of the app user (one per host) and every other writer
   SELECT User, Host FROM mysql.user WHERE User = 'likha_app';
   SELECT User, Host FROM mysql.user WHERE Insert_priv = 'Y' OR Update_priv = 'Y' OR Delete_priv = 'Y' OR Drop_priv = 'Y' OR Alter_priv = 'Y' OR Create_priv = 'Y' OR Execute_priv = 'Y';
   SELECT User, Host, Db FROM mysql.db WHERE '<db>' LIKE Db AND (Insert_priv = 'Y' OR Update_priv = 'Y' OR Delete_priv = 'Y' OR Drop_priv = 'Y' OR Alter_priv = 'Y' OR Create_priv = 'Y' OR Index_priv = 'Y' OR Create_view_priv = 'Y' OR Execute_priv = 'Y');
   SELECT User, Host, Table_name, Table_priv FROM mysql.tables_priv WHERE Db = '<db>';
   SELECT User, Host, Table_name, Column_name, Column_priv FROM mysql.columns_priv WHERE Db = '<db>';
   SELECT GRANTEE, PRIVILEGE_TYPE FROM information_schema.SCHEMA_PRIVILEGES WHERE TABLE_SCHEMA = '<db>';
   -- what runs with its definer's rights
   SELECT ROUTINE_NAME, ROUTINE_TYPE, DEFINER, SECURITY_TYPE FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = '<db>';
   SELECT EVENT_NAME, DEFINER, STATUS FROM information_schema.EVENTS WHERE EVENT_SCHEMA = '<db>';
   ```

   Then, for every `user@host` found (every host row of `likha_app` included), save `SHOW GRANTS FOR '<user>'@'<host>';`. Those files are the way back.
3. **Revoke**, for every host row of `likha_app` and every other writer:

   ```sql
   REVOKE INSERT, UPDATE, DELETE, DROP, ALTER, CREATE, INDEX, CREATE VIEW, EXECUTE ON `<db>`.* FROM 'likha_app'@'<host>';
   ```

   A table or column grant from step 2 is revoked with its own `ON `<db>`.`<table>`` (and column list). A writer with them on `*.*` (not the admin and not rdsadmin) is locked in step 4 instead.
4. **Lock** every writer account except the move's own (the move reads as `likha_app`, so that one stays open and read-only):

   ```sql
   ALTER USER '<user>'@'<host>' ACCOUNT LOCK;
   ```

5. **Disable events** and note the routines. Do this for each ENABLED event from step 2:

   ```sql
   ALTER EVENT `<db>`.`<event>` DISABLE;
   ```

   The move refuses while a `SQL SECURITY DEFINER` routine is in the schema. If one is listed, tell the owner before going on; changing it is not part of this step. The move sees only the routines and events `likha_app` can see, and step 2 lists them all.
6. **Kill every session opened before the REVOKE**, for each writer account, `likha_app` included:

   ```sql
   SELECT ID, USER, HOST, COMMAND, TIME FROM information_schema.PROCESSLIST WHERE USER IN ('likha_app' /*, every writer from step 2 */);
   CALL mysql.rds_kill(<id>);   -- each id
   ```

7. `php artisan company:move --from=likha --freeze-mark`. It refuses on any of these, and prints the reason:
   - a write privilege still in the grants;
   - a grant line it cannot read, or an active role;
   - another session of `likha_app` (ids, host, command);
   - a definer routine or an enabled event;
   - a probe that is not denied with 1142.

   Then catchup, `--verify --freeze-set` and activate as before. Catchup and activate check all of it again.
8. **Way back, only if the move is called off** (after activation Likha's old site stays frozen):

   ```sql
   -- the exact lines saved in step 2, per user@host, e.g.
   GRANT SELECT, INSERT, UPDATE, DELETE, DROP, ALTER, CREATE, INDEX, CREATE VIEW, EXECUTE ON `<db>`.* TO 'likha_app'@'<host>';
   ALTER USER '<user>'@'<host>' ACCOUNT UNLOCK;      -- each account locked in step 4
   ALTER EVENT `<db>`.`<event>` ENABLE;              -- each event disabled in step 5
   ```

   Compare `SHOW GRANTS` for each account with its saved file afterwards; they must match line for line.

**The source user's privileges: nothing new.** SELECT on the Likha schema. Its own rows in `information_schema.PROCESSLIST`, and the `ROUTINES`/`EVENTS` it can see, need no extra privilege.

### Before the freeze (372n, 2026-12-14; re-review at 4ef65eff: release)

| # | Change | Test |
|---|---|---|
| N2 | The write-access check (mark, end of catchup, activate) also refuses unless `@@global.event_scheduler` is OFF. DISABLED is accepted too: it cannot be turned on without a restart. An event in any schema runs with its definer's rights, and the admin's rights reach `likha`. | `FreezeLockTest::test_F1_F3_F5_N2_*` |
| N5 | The JSON walkers (flow graphs, id lists, lists of objects, `jnt_batch_runs.filters.ids`) also go into objects keyed 0, 1, 2…, and keep them objects. An unchanged value is still returned byte for byte. | `RemapsTest::test_N5_*` (`{"0":{"sequence_id":5}}` and the others) |
| N6 | The refusal points to the run order's freeze step instead of naming privileges: "…Follow the freeze step of the run order (docs/specs/372-company-data-move.result.md, the latest "freeze step"), then mark again." The reasons before it still say what was found. | `FreezeSentinelTest::test_S1_a_writable_source_*` |
| prod | Likha's `likha_app` has `ALL PRIVILEGES ON likha.*`. The checked set now also covers what a 9-privilege revoke would leave behind: TRIGGER, EVENT, CREATE ROUTINE, ALTER ROUTINE, LOCK TABLES, CREATE TEMPORARY TABLES. SELECT and SHOW VIEW (the freeze's grant) read only and pass. | `FreezeLockTest::test_grants_that_still_write_refuse` |

**Likha's production RDS (read-only, 2026-12-14).**
- Instance and parameters:
  - `likha-db84`, MySQL 8.4.13, custom parameter group `likha-mysql84`.
  - `event_scheduler` ON, `partial_revokes` 0, gtid OFF_PERMISSIVE, `performance_schema` 0.
- App user:
  - one account row, `likha_app@%`.
  - grants: `GRANT USAGE ON *.*` and `GRANT ALL PRIVILEGES ON likha.*`.
  - no role, `CURRENT_ROLE()` NONE.
  - 56 sessions open, all from the app server.
- Schema `likha`:
  - no routines and no events.
  - two triggers on `macro_output`, `trg_macro_output_set_ts_date_ins` and `trg_macro_output_set_ts_date_upd`, DEFINER `admin@%`. They fire only on a write to `macro_output`, which the freeze denies, so they need no step.

**The freeze step in the run order (372n; owner step, done by the deployer with his yes, as the RDS admin).** Save every listing to a file before anything changes (`mysql … -e "…" > freeze-<n>-<what>.txt`). The way back uses only those files.

1. **Stop the app.** Stop Likha's scheduler, queue workers and the web app (maintenance), so no `likha_app` session opens again except the move's.
2. **Save (required).**

   ```sql
   SELECT User, Host, account_locked FROM mysql.user;                       -- N1: who was locked before
   SELECT FROM_USER, FROM_HOST, TO_USER, TO_HOST FROM mysql.role_edges;      -- N4: roles and who holds them
   -- writers: the same 15 privilege columns in both filters (N4)
   SELECT User, Host FROM mysql.user WHERE 'Y' IN (Insert_priv, Update_priv, Delete_priv, Drop_priv, Alter_priv, Create_priv, Index_priv,
       Create_view_priv, Execute_priv, Trigger_priv, Event_priv, Create_routine_priv, Alter_routine_priv, Lock_tables_priv, Create_tmp_table_priv);
   SELECT User, Host, Db FROM mysql.db WHERE 'likha' LIKE Db AND 'Y' IN (Insert_priv, Update_priv, Delete_priv, Drop_priv, Alter_priv, Create_priv,
       Index_priv, Create_view_priv, Execute_priv, Trigger_priv, Event_priv, Create_routine_priv, Alter_routine_priv, Lock_tables_priv, Create_tmp_table_priv);
   SELECT User, Host, Table_name, Table_priv FROM mysql.tables_priv WHERE Db = 'likha';
   SELECT User, Host, Table_name, Column_name, Column_priv FROM mysql.columns_priv WHERE Db = 'likha';
   SELECT ROUTINE_NAME, ROUTINE_TYPE, DEFINER, SECURITY_TYPE FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = 'likha';
   SELECT EVENT_SCHEMA, EVENT_NAME, DEFINER, STATUS FROM information_schema.EVENTS;
   SELECT TRIGGER_NAME, EVENT_OBJECT_TABLE, DEFINER FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = 'likha';
   SELECT @@global.event_scheduler;
   SHOW GRANTS FOR 'likha_app'@'%';
   SHOW CREATE USER 'likha_app'@'%';
   ```

   - A user who holds (in `role_edges`) a role with any of those privileges is a writer too.
   - For every other writer `user@host` found (not `admin`, not `rdsadmin`), save `SHOW GRANTS FOR` and `SHOW CREATE USER` as well.
   - Expected on Likha: `likha_app@%` with `ALL PRIVILEGES ON likha.*`, scheduler ON, no events, the two admin triggers.
3. **Event scheduler OFF.** The parameter is dynamic in the custom group, so no reboot is needed:

   ```
   aws rds modify-db-parameter-group --db-parameter-group-name likha-mysql84 --parameters ParameterName=event_scheduler,ParameterValue=OFF,ApplyMethod=immediate
   ```

   Then `SELECT @@global.event_scheduler;` must say OFF (it can take a minute).
   - If an instance used a default parameter group (it cannot be changed; not Likha's case), the mark stays refused while the scheduler is ON.
     - What can be done there: disable each enabled event of every schema (`ALTER EVENT <schema>.<event> DISABLE;`) after saving `SHOW CREATE EVENT <schema>.<event>;`.
     - The way back is `ALTER DEFINER = <saved definer> EVENT <schema>.<event> ENABLE;`. A definer other than the admin needs SET_USER_ID.
     - Accepting a scheduler that is ON with every event disabled would be a change to the tool, for the owner to decide.
4. **Revoke.** Everything on the schema, then read only:

   ```sql
   REVOKE ALL PRIVILEGES ON `likha`.* FROM 'likha_app'@'%';
   GRANT SELECT, SHOW VIEW ON `likha`.* TO 'likha_app'@'%';
   ```

   Do the same for every other writer found in step 2, on its own grant level: schema, table or column.
5. **Lock** every writer account except `likha_app` (the move reads as it), `admin` and `rdsadmin`. Skip accounts whose saved `account_locked` is Y, and skip roles (a `FROM_USER` in `role_edges`):

   ```sql
   ALTER USER '<user>'@'<host>' ACCOUNT LOCK;
   ```

   Expected on Likha: none.
6. **Kill every session opened before the revoke.** On Likha that is the 56 `likha_app` sessions from the app server, now idle with the app stopped:

   ```sql
   SELECT CONCAT('CALL mysql.rds_kill(', ID, ');') FROM information_schema.PROCESSLIST WHERE USER = 'likha_app';  -- run each line it prints
   SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE USER = 'likha_app';                                  -- 0
   ```

   Do the same for every writer account from step 2.
7. **Triggers:** no step. The two `macro_output` triggers (DEFINER `admin@%`) fire only on a write to `macro_output`, which `likha_app` can no longer make.
8. `php artisan company:move --from=likha --freeze-mark`. It refuses, and prints the reason, while any of these holds:
   - a privilege of the checked set remains;
   - a grant line it cannot read, or an active role;
   - another `likha_app` session is open;
   - a definer routine or an enabled event exists;
   - the scheduler is not OFF;
   - a probe is not denied with 1142.

   Then catchup, `--verify --freeze-set` and activate as before. Catchup and activate check all of it again.
9. **Way back, only if the move is called off** (after activation Likha's old site stays frozen):

   ```sql
   REVOKE SELECT, SHOW VIEW ON `likha`.* FROM 'likha_app'@'%';
   -- then each line of the saved SHOW GRANTS FOR 'likha_app'@'%', verbatim, one by one (and the same for every other writer)
   ALTER USER '<user>'@'<host>' ACCOUNT UNLOCK;   -- only the accounts step 5 locked (their saved account_locked was N)
   ```

   ```
   aws rds modify-db-parameter-group --db-parameter-group-name likha-mysql84 --parameters ParameterName=event_scheduler,ParameterValue=ON,ApplyMethod=immediate
   ```

   - Then run `SHOW GRANTS` and `SHOW CREATE USER` for each account, and compare them with the saved files. They must match line for line.
   - Start the app again.

**The source user's privileges for the move: SELECT and SHOW VIEW on `likha`** (the freeze's grant). Nothing else is needed: its own rows in PROCESSLIST, `@@global.event_scheduler`, `SHOW GRANTS FOR CURRENT_USER()` and the probes' 1142 need no privilege.

### Release merge with live main (372o, 2026-12-14)

Merging into `91b81fe7` brought in 368l and 368m. They put `host_scope` on page-level tables: `page_settings`, `supply_excluded_pages`, `conversation_flow_contents`, `page_item_settings`, `cpp_snapshots`, and the six `page_day_*` action and log tables. The Catalog copies them (`copy` or `special`). The Mapper set `host_scope` only for `host` tables, or when the source row already named a company. On Likha its own rows say NULL, so a moved row stayed NULL on Incepxion, where NULL means Incepxion's own.

Fix: the Mapper stamps the moved company on every table whose target has `host_scope`, whatever its strategy, and still leaves another company's rows behind. Tests: `CatalogTest::test_every_table_with_host_scope_gets_the_moved_company_on_a_moved_row` (every such Catalog table, through the Mapper) and `RemapsTest::test_the_tables_that_got_host_scope_*` (`page_item_settings`, `page_day_actions`, end to end). Both fail before the fix.

A copy made before this fix has those tables' moved rows with `host_scope` NULL:
- `page_settings`, `supply_excluded_pages`, `conversation_flow_contents` and `page_item_settings` are setup tables, so catchup on 372o sets them right.
- `cpp_snapshots` and the `page_day_*` tables are history tables. History only adds missing rows, so on the rehearsal copy reload them, or set the moved range:

  ```sql
  UPDATE <table> SET host_scope = 'likha' WHERE id > 1000000000 AND host_scope IS NULL;
  ```

  This is on the copy only; production has no moved rows yet.

### History speed (372p, 2026-12-14)

A rehearsal history run (`--phase=history --target-is-copy --hold-encrypted`, no throttle) copied `chatbot_replies` at about
433 rows/s: more than a day for 11.9M `chatbot_replies` and 47.5M `chatbot_events` rows. The source session sat idle; the
target session was busy on one core, mostly on the existence check `select id from chatbot_replies where id in (<5,000 ids>)`
(1 to 4 s). EXPLAIN on the rehearsal target: an IN list of 5,000 or 10,000 ids raises warning 3170
(`range_optimizer_max_mem_size`, 8 MB), and MySQL then scans the whole `chatbot_replies_sent_at_index` (about 67M entries,
about 10.4 s per batch); `BETWEEN min AND max` is a PRIMARY range (0.001 to 0.004 s); lists of 2,500 ids or fewer stayed
under the limit (0.006 s at 1,000, 0.015 s at 2,500).

| # | Change | Test |
|---|---|---|
| 1 | `Copier::prepare`: the existence check is `whereBetween(pk, [min, max])->pluck(pk)` of the batch's moved ids (ints), not `whereIn(pk, <every id>)`. Callers only use `has()`, so extra ids inside the span do no harm; the moved range holds moved rows only, so the span reads at most the source rows of the same span. The check stays (recent, catchup, resync and a reset range need it). | `HistorySpeedTest::test_the_existence_check_on_the_target_is_a_range_with_at_most_two_bindings` (DB::listen: every check has 2 bindings, `between`), `test_a_resumed_run_with_moved_ids_already_inside_the_batch_span_inserts_only_the_missing_rows`, `test_a_recent_scan_table_with_gaps_in_its_ids_still_adds_only_the_missing_rows` |
| 2 | Timing per batch in `copyRows`: read (source), prepare (map and existence check), insert (the batch transaction) and sleep (the throttle's pause). The table line always ends with the totals `read_s, prepare_s, insert_s, sleep_s`; with `-v` one line per batch: `<table> batch <n>: rows, written, read, prepare, insert, sleep` (counts and seconds only: no id, value or SQL). | `test_each_batch_is_timed_verbose_per_batch_and_per_table_always_without_values` |
| 3 | Parallel history workers, one process per table. `--phase=history --table=…` takes a lock per table, `company_move.<co>.t.<table>` (names over 64 characters end in a hash), then refuses while the company lock is in use. Every other run (history without `--table`, setup, recent, catchup, resync, and now `--verify`) takes the company lock, then refuses while any table lock is in use (MySQL: one `IS_FREE_LOCK` query over every Catalog table). Each run takes its own lock(s) before it checks the other side, so of two racing runs at least one sees the other; a refused run releases what it took. The refusal names the lock in use. `keepLock()` (per batch) checks every name it holds; after a reconnect it takes them again when free and then checks the other side again. The SQLite path (tests) does the same in-process. | `test_two_table_workers_on_different_tables_both_get_their_locks_and_the_same_table_twice_is_refused`, `test_a_table_worker_runs_beside_another_and_every_other_run_is_refused_while_a_table_lock_is_held` (history, catchup, verify, resync refused), `MysqlSessionTest::test_372p_*` and the updated `test_the_run_lock_is_checked_per_batch_and_taken_again_after_a_reconnect` |
| 3 | Stop flag: `--stop` writes the time (`Y-m-d H:i:s.u`) to `company_move.<co>.stop`; a run stops only when that time is later than its own start. The reset to `'0'` at the start of a run is gone (a worker started after a `--stop` would have cancelled it for the others). Old values `'0'`/`'1'` ask nothing. | `test_stop_stops_both_workers_and_a_worker_started_after_it_is_not_stopped`; `PhasesTest::test_history_is_throttled_*` writes a time now |
| 3 | The first progress row of a table (`Copier::start`) is written through `retrying()` (lock-wait backoff), like a batch. | `test_the_progress_row_of_a_first_touch_is_written_through_the_lock_wait_retry` |
| 3 | Found by the two-worker test: in `copyRows` the batch closure got the progress by value (an arrow function), so `rows`, `skipped`, `kept` and `secs` were saved per batch, not summed, and the last save wrote `rows 0, secs 0`. The rows per second that the timing estimate reads from the progress rows were wrong. The batch now builds its progress on a copy and the run takes it over after the commit (a retried batch starts again from the committed progress). | `test_progress_and_verify_are_clean_after_two_interleaved_workers_finish` (progress `rows` = the table's rows, `done`, then a full history and `--verify` clean) |

**IN lists in the move code (coordinator's addition).** Every `whereIn`/`whereNotIn` in `app/Support/CompanyMove` and the `company:*` commands whose list grows with a batch or window:

| Site | List | Now |
|---|---|---|
| `Copier::prepare` | every moved id of the batch (5,000) | range (change 1) |
| `Copier::userRows` | the users batch's ids | chunks of 1,000 (`Copier::IN_CHUNK`) |
| `OrderRows::for` (macro_output batch: target `macro_output`, target and source `macro_output_pages`) | the batch's order ids (5,000) | chunks of 1,000 |
| `Planner::unmovedLine` | agent ids left out | chunks of 1,000 |
| `CompanyOwnTags` order walks (`walkOrders`, the order-name scan; `company:tag-own`) | `ORDER_BATCH` = 2,000 order ids | chunks of 1,000 (`IN_CHUNK`) |
| `Copier::resync` (full target rows), `Copier::expected` and `Planner` skip_on, `Writer::delete`, `AssignedPages` (three), `Verifier::companyRows`, `Planner` e-mails, `CompanyOwnTags` users | already chunks of 500 (users: `BATCH` 200) | unchanged |
| `Copier::recentFilter` `in` | the fixed status list (`active`, `paused`) | unchanged |
| catchup and verify windows, `Checksums`, `Maps`, `uniqueHolder`, resync id windows | ranges or whole small tables, no IN list | unchanged |

Test: `test_a_history_batch_of_2500_orders_sends_no_read_with_more_than_1000_ids` (batch 2,500; every non-insert query on both connections has at most 1,000 bindings; failed on `OrderRows` before).

**Runbook: history with 2 workers (replaces step 13's single history run on the live target).**
- `--max-rows-per-second=N` applies per process. With 2 workers the target gets up to 2 × N: give each worker N ÷ 2 of the rate that keeps the live slow query log quiet.
- Worker A, the biggest table:

  ```
  php artisan company:move --from=likha --phase=history --table=chatbot_events --confirm-live=<token> --max-rows-per-second=<N/2>
  ```

- Worker B, every other history table (a few seconds after A has printed its first line: both write their first progress rows at the start). The list:

  ```
  php artisan tinker --execute="echo implode(' ', array_map(fn (\$t) => '--table=' . \$t, array_values(array_diff(App\Support\CompanyMove\Phases::all(), App\Support\CompanyMove\Phases::setup(), ['chatbot_events']))));"
  php artisan company:move --from=likha --phase=history <that list> --confirm-live=<token> --max-rows-per-second=<N/2>
  ```

- A history run without `--table` (and catchup, resync, verify) is refused while a worker runs; that is the lock, not an error.
- `--stop` stops both workers after their current batch; rerun each worker's own command to resume. A worker started after a `--stop` is not stopped by it.
- With `-v` each worker prints one line per batch (read, prepare, insert, sleep seconds): use it on the next rehearsal to see where the time goes.
- When both are done: `--phase=history` once without `--table` (it finds nothing left), then the last resync and the full `--verify` as in step 13.

Tests (Herd PHP 8.4, sqlite): `php artisan test tests/Feature/CompanyMove` 127 passed (115 before + 10 `HistorySpeedTest` + 2 `MysqlSessionTest`), `tests/Feature/Company/378` 54 passed.

#### Review fixes (372p, the reviewer's verdict: release)

| # | Fix | Test |
|---|---|---|
| S1 | The 372j run order line "Step 13, right after activation: `--verify --full`" now says: after both history workers, the final history run and the resync have finished (verify is refused while a worker runs). | (doc) |
| C1 | `keepLock()` was checked only at the start of a batch. A silent reconnect on a read outside the transaction (prepare's existence check: Laravel retries a lost connection) gave a session without the lock, and the batch committed on it. `keepLock()` is now the first statement inside the batch transaction: a lock that is free is taken again on the new session; one another run holds rolls the batch back and stops the run. | `HistorySpeedTest::test_C1_a_batch_whose_session_lost_the_run_lock_mid_batch_does_not_commit` (the lock taken by another run during the existence check: no row, progress unchanged; only lost: taken again, the batch commits). Fails without the fix. |
| C2 | A stop time later than now (a host clock ahead, or set by hand) would stop every new run. At its start a run that finds one warns ("The stop time … is in the future … this run ignores it") and ignores that value; a `--stop` written later with a real time still stops it. | `test_C2_a_stop_time_in_the_future_is_ignored_with_a_warning_and_a_later_stop_still_stops` |
| C3 | The table line's `seconds` was the table's total over every run, beside this run's `inserted` and timings. Now `seconds` is this run's time, and `table_secs` is the table's total (the progress row's `secs`). | `test_C3_seconds_is_this_runs_time_and_table_secs_the_tables_total` |

Tests: `php artisan test tests/Feature/CompanyMove` 130 passed (127 + 3).

### Zero dates (372q, 2026-12-14)

**Rehearsal of 372p (two workers on `043f106e`).** Worker A moved `chatbot_events` (47.5M rows) in 82 min, about 8,000 to
12,000 rows/s. `chatbot_replies` ran at about 4,000 to 5,000 rows/s (433 before). Worker B stopped at
`ad_campaign_creatives` with SQLSTATE 22007 / 1292: 493 of its 5,231 source rows (ids 67 to 2393) have
`updated_at = '0000-00-00 00:00:00'`, and both servers run strict mode with `NO_ZERO_DATE`. Nothing of that table was
written. Worker B did not get past it, so other tables may hold zero dates too.

The owner's rule: data moves exactly. A zero date stays a zero date (never NULL).

| # | Change | Test |
|---|---|---|
| 1 | The phases that write (`runPhase`: setup, recent, catchup, history, resync) call `Context::allowZeroDates()`. On the move's target session only, it reads `@@SESSION.sql_mode` and sets `SET SESSION sql_mode = ?` to that mode minus `NO_ZERO_DATE` and `NO_ZERO_IN_DATE`. `STRICT_*` and every other mode stay. It is set on every target session of the run: before every query (a new PDO is set up once, as the source's read-only settings are) and right after a reconnect (the reconnector is wrapped). It is never `SET GLOBAL`. `--plan`, `--verify`, `--zero-dates` and the other `company:*` commands leave the session as it is. | `MysqlSessionTest::test_372q_the_move_target_session_allows_zero_dates_keeps_strict_and_gets_it_again_after_a_reconnect` (the fake connection: the mode read, the SET with the two modes removed and STRICT kept, once per session, again after a reconnect, nothing set when neither mode is there) |
| 1 | The source only reads. Strict mode and `NO_ZERO_DATE` govern writes, not reads, and PDO returns a zero date as the string `'0000-00-00 00:00:00'` (the move uses the query builder with no casts). No change. | (the rehearsal read those 493 rows; the failure was the insert) |
| 2 | The PHP path, checked for the string `'0000-00-00 00:00:00'`. There is no Carbon or date parsing on the move's rows: Mapper, Rows and JsonRemaps pass dates through; Writer inserts and updates them as they are; `Compare::same` compares them as strings; the checksums hash `CAST(col AS BINARY)`, the same bytes on both sides. Catchup compares whole rows, so a zero row that is level is not updated again. The `updated_at` tests (resync `updated_at >= --since`, `changedOnTarget`, verify's "changed on the target after the freeze", `Phases::firstIdSince` against the cutoff) are string comparisons where a zero date sorts first. It counts as old: it is never resynced (the source is frozen) and never flagged as changed on the target. | `ZeroDatesTest::test_zero_dates_copy_exactly_verify_clean_and_catchup_does_not_loop_on_them` (`ad_campaign_creatives` with zero `created_at` and `updated_at` copies byte for byte; a recent `macro_output` row with a zero `updated_at`: warm catchup, then after the freeze two catchups with `updated 0`; `--verify` and `--verify --full` clean with nothing "changed on the target after the freeze") |
| 3 | `company:move --from=likha --zero-dates [--table=…]`, read only (no guard, no lock, no write). Per date, datetime and timestamp column of the history tables (or `--table`) it counts the source's zero dates (`MONTH(col) = 0 OR DAYOFMONTH(col) = 0`, so `'0000-00-00 …'` and a zero month or day). Each count is one statement under the source session's read cap (`company_move.source_read_ms`, 15 s). A count that runs past it (3024) is skipped and listed as "not counted". It prints a line per column with zero dates, then the skipped ones, then a total. It is a separate check, not a `--plan` line, so the `--plan` right before the freeze does not get longer. | `ZeroDatesTest::test_zero_dates_check_counts_per_column_read_only_and_reports_a_count_past_the_cap` |

**Runbook.** Before the history workers run (rehearsal and live), run `php artisan company:move --from=likha --zero-dates`
and save its output with the run's notes. The columns it lists are copied as they are. A column "not counted" is a big
table: its zero dates still move as they are. Then start the workers as in 372p. A worker that stopped on 1292 before this
change is resumed by rerunning its command: nothing of the failed batch was written.

Tests: `php artisan test tests/Feature/CompanyMove` 133 passed (130 + 2 `ZeroDatesTest` + 1 `MysqlSessionTest`).

#### Review fixes (372q, the reviewer's verdict: release)

- **Null PDO:** `prepareSource` and `prepareTarget` return when the connection has no PDO (after `disconnect()`, before the reconnect, which the wrapped reconnector sets up). Before, `WeakMap[null]` threw a TypeError. Test: `MysqlSessionTest::test_372q_a_disconnected_connection_without_a_pdo_is_left_for_its_reconnect`.
- **Write session:** the target's `@@SESSION.sql_mode` is read on the write PDO (`selectOne(…, [], false)`), the session the SET changes.
- **`--zero-dates` scope:** by default every moved table (`Phases::all()`), setup and recent tables too, not only the history tables.
- **`--zero-dates` cost:** a table whose `information_schema` row estimate is above 2M is not scanned: its columns are listed as "not counted (large: about N rows)". The 15 s cap per count stays.
- Tests: `ZeroDatesTest` covers a setup table (`users.email_verified_at`) and the large skip. `tests/Feature/CompanyMove` 134 passed.

## 372r: four more settings per company (2026-12-14)

The first production `company:move --from=likha --plan` refused on four `app_settings` keys that only the source has:
`breakdown_cols`, `breakdown_col_format`, `astra_encoder_api_key`, `order_encode_model_extract`. The owner's ruling: all
four are per company, so the moved company keeps exactly its own values and nothing changes for it after the move.

What changed:

- `App\Support\CompanySetting::KEYS` lists the four keys (comment "spec 372r"), and `database/company_move/settings.php`
  marks each `company` (CatalogTest keeps the two lists equal).
- `App\Services\AstraEncoder` read, deleted and upserted `astra_encoder_api_key` with raw `app_settings` queries. All three
  now go through `CompanySetting::readKey()` (`apiKeyInfo`) and `writeKey()` (`storeApiKey`, delete and upsert).
- Already scoped, no change: `OwnerColumnSettingsController` reads and writes `breakdown_cols` / `breakdown_col_format`
  (through `keyFor()` / `colFormatKey()`, also the `_default` snapshot and reset) with `readKey()` / `writeKey()`;
  `OrderEncode\Settings::modelExtract()` reads through `AppSetting::get`. No view, job, command, seeder or migration reads
  the four keys directly (the chatbot editor only names `order_encode_model_extract` in its help text and gets the model
  from `Settings::modelExtract()`).
- The move: `Specials::settingsPlan()` already writes a per-company key as `company.<co>.<key>`, and `appSettings()` passes
  every non-union value through `Context::reencrypt()`, so the Astra key is decrypted with the source key and encrypted
  again with the target's key. No change to the move code; covered by the new test below.
- The server's own company keeps reading and writing the plain key (one company: always; with more companies: unless its
  own `company.<co>.<key>` row exists, as for every per-company key since 368).

Files touched: `app/Support/CompanySetting.php`, `database/company_move/settings.php`, `app/Services/AstraEncoder.php`,
`tests/Feature/Company/PerCompanySettings372rTest.php` (new), `tests/Feature/CompanyMove/PerCompanySettings372rTest.php`
(new), this file.

Tests added:

- `Tests\Feature\Company\PerCompanySettings372rTest` (5): the four keys are scoped; a one-company server reads and writes
  the plain keys (no `company.*` row, Astra key clear deletes the plain row); the server company with two companies keeps
  the plain keys; a second company writes and reads `company.<co>.<key>` for all four (controller `loadConfig` /
  `loadColFormat`, `AstraEncoder::storeApiKey` / `resolveApiKey`, `Settings::modelExtract`) while the server company still
  reads its plain values, and clearing its Astra key deletes only its own row; a moved-in company (own-only row) without
  its own rows sees none of the server company's values (catalog default, no key, `Settings::DEFAULT_EXTRACT`).
- `Tests\Feature\CompanyMove\PerCompanySettings372rTest` (3): the plan has no blocker for the four source-only keys and
  writes them only as `company.likha.<key>`; an unmarked source-only key still refuses; setup writes Likha's values under
  `company.likha.<key>`, the Astra key re-encrypted (stored value differs from the source's, decrypts with this server's
  key to the same plain text), the plain keys untouched (Incepxion's model stays), Likha reads exactly its values and
  Incepxion reads as before, and a second setup writes nothing new.

Tests run: `tests/Feature/CompanyMove` 137 passed (134 + 3); `tests/Feature/Company` 922 passed (1 skipped, as before);
`tests/Feature/NightRun` 574, `tests/Feature/OrderEncode` 1561, `tests/Feature/OwnerPrivate` column settings and Claude
action tests 214, `tests/Feature/PancakePsid` 42, all passed.

## 372v: recent and catchup replace stale moved rows on a re-inserted unique key (2026-12-14)

Production: `company:move --from=likha --phase=recent --table=chatbot_customer_values` stopped twice on 1062
`(page_id, psid, key)`. The source is live: `CustomerFields::clear`/`forgetUnsent`, `CustomerReach` and `PageTransfers`
delete a row and a later upsert inserts the same key under a new id, while the target still holds the moved row of the
old id. Recent skipped by primary key only and did a plain insert.

Fix in `Copier`, for every table with a non-primary unique key (read from the target schema, cached per table):

- `replaceStale()` runs before every batch insert, in the batch's transaction (`insertLive`, so recent, catchup's
  `copyRows` and level step, history, resync and setup all get it). It looks up the target rows that hold a unique key
  of the batch by the batch's own key tuples (at most 1,000 bound values per query: `whereIn` for one column, OR of
  tuples for several; `host_key` as `coalesce(host_scope, '')`), never by a scan.
- A holder in the moved range whose source row (holder id - offset, read by id in chunks of 1,000) is gone is stale:
  deleted, counted as `replaced`. A moved holder whose source row still exists stops the table ("Stopped: <table>: N
  moved rows hold a unique key of rows being copied while their source rows still exist (first: moved id X, source id
  Y) ..."); nothing of the batch is written. A holder the target made itself is left to `insertLive`: the source row is
  left out and counted as `kept`. Recent now uses this too (it was a plain insert).
- Shared (mapped) tables are not touched by it (their moved id is not source id + offset).
- Summary lines: recent `inserted, skipped, kept, replaced, seconds, from`; catchup `inserted, updated, deleted, kept,
  replaced, seconds`; history/setup add `replaced` at the end of the line (after the timings, so existing lines keep
  their order). Counts only.

Tests: `tests/Feature/CompanyMove/StaleUniqueKeyTest.php` (new, 4): a rerun of recent after a delete and re-insert
replaces the stale moved row (`replaced 1`, the target holds exactly the new row; a third run changes nothing); the same
through catchup after history (copyRows, insertLive; verify OK after); recent keeps a target-made holder (`kept 1`, the
target's value stays); a moved holder whose source row still exists is refused and nothing is written. All four fail on
the previous copier. `tests/Feature/CompanyMove` 141 passed (137 + 4).

Open: recent does not update moved rows, so a source row whose unique key was changed by an UPDATE while a new row took
its old key still stops the table with the message above: recent always (it never updates), catchup when the table was
copied whole (its new rows go in through copyRows before the level step updates); a recent-scope catchup updates first.

## 372w: `--plan` gives a token after activation (2026-12-15)

Production: after `company:activate likha`, `company:move --from=likha --plan` refused with "page Sunshine Lopez is
assigned to likha but 1 of the target's own orders under it have another company's row", so it gave no token for
`--confirm-live` and history could not run. After activation likha's new orders are made on the target with target-own
ids and a `likha` company row, which is correct and trips that setup-era check.

Fix in `Planner::plan`: when the moving company is active on the target (`Company::isActive`, as `company:activate`
and the M1 refusals of setup, recent and catchup read it), the page checks of the shared-pages block (belongs to
another company / already has rows of the target's own company) and of the assigned-pages block (belongs to another
company / own orders with another company's row / used in other tables) are notes prefixed `after activation, not a
blocker: `. They guard setup's decisions, and setup and recent refuse once the company is active (M1). Every other
blocker stays (`uniqueRefusals`, columns, emails, page ids, encrypted values, settings); the token is made as before.
Before activation nothing changes. The phase runs read the same plan, so history's own blocker check follows too.

Tests: `tests/Feature/CompanyMove/AssignedPagesTest.php` (3 new, `test_372w_*`): active, with a target-own order under
an assigned name carrying likha's row: a note, exit 0 and a token; the same data inactive: the same blocker text as
before, no token; active with the old `chatblast_campaigns (kind)` unique key: still refused, no token.
