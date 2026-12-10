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
6. **Bounded reads.** The source reads stop at 15 s. Two reads may need smaller windows if the rehearsal hits that cap:
   - the page-name scan in `--plan` reads each table in id windows of 1,000,000;
   - the recent scans read in windows of 50,000.
   The target side has no cap.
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
