# 432 — Result

Branch `feat/432-cpp-snapshot-cod`, from origin/main `25180970`. Spec `docs/specs/432-cpp-snapshot-cod.md`, stories
Slice 432 in `qa/stories.md`.

## Change
- **Migration** `database/migrations/2026_12_19_432000_add_cods_to_cpp_snapshots.php`: `cpp_snapshots.cods` TEXT NULL, no
  default, appended last (no `after()`), skipped when present; `down()` drops it. No row is written.
- **Save** (`CPPController::saveSnapshot`): each page's row also stores `cods = implode(', ', $cell['cods'])`, the cell's
  unique CODs from buildData, as item_names is stored. A page with no orders saves `''`.
- **Popup data** (`CPPController::timelineDetail` + new `withDayCods()`): selects `cods`; after the company rows
  (PageRows) and the Team scope have kept the rows, a row with `cods` NULL gets that day's CODs for its page from **one**
  `buildData($date, $date)` (only when at least one row lacks them, only for a `Y-m-d` date). Every row now carries
  `cods` (string) and `cods_from_orders` (bool). Totals unchanged (no COD total).
- **Page** (`resources/views/ads_manager/cpp_timeline.blade.php`):
  - Snapshot popup: a "COD" column after "Item Names"; empty shows "—"; a filled value is `text-gray-400` with the title
    "Not saved with this snapshot — the day's CODs from orders"; the empty-table row is `colspan="10"`; the TOTAL row has a
    blank COD cell. 📋 Copy is unchanged code: it copies every th/td of the table, so COD is in the copied text.
  - "← Back to CPP" link-button as the first item of the bar above every view (Buckets / Hourly / Hourly totals), above
    the filters, with /cpp's "📈 View Timeline" classes plus `whitespace-nowrap shrink-0` (one line on a phone). The
    legend's "/cpp" link stays.
- The bot's read (`cpp_timeline`, CppTimelineRead) is unchanged: it does not read the detail endpoint.

## Rulings (mine, inside the decisions)
1. **Column check per request.** saveSnapshot and timelineDetail check `Schema::hasColumn('cpp_snapshots', 'cods')` once
   per request (the controller already does this for `macro_output.ts_date`). Without the column the save works as
   before and the popup fills every COD from the orders. This makes the release safe if code lands before `migrate`, and
   keeps the many tests that build cpp_snapshots from the create migration alone working. Cost: one schema lookup per
   save/popup.
2. **COD sort id 9.** The COD header sits second but sorts with id 9 (`modalSortFields` gets `'cods'` appended), so the
   existing headers keep ids 0–8 and the 236 sort tests stay unchanged.
3. **Saved `''` vs NULL.** `''` means "saved, the page had no orders" and shows "—" unmarked; NULL means "saved before
   the column" and is filled and marked. A filled page with no orders that day shows "—" marked (gray, with the title).
4. **Matching.** A row is matched to the day's matrix by the page name with spaces removed and lower-cased (the
   normalisation buildData and saveSnapshot's page_key use).
5. **A bad date** (not `Y-m-d`) never calls buildData; it answers no rows as before. Hourly buckets stay 422.
6. **Old Tagalog text in the popup** ("Walang rows sa snapshot na ito.", the 0-adspent hint) and the legend sentence were
   left as they are: the decision covers the new text, all of which is English. Say if they should be translated too.

## Tests
New: `tests/Feature/CPP/Slice432/SnapshotCodTest.php` (13) and `CompanyTest.php` (1), one per story case S-432-1..14.
- Red first: with no migration file, `Tests: 14, Assertions: 1, Errors: 14` (setUp cannot migrate); with only the
  migration added, `Tests: 14, Assertions: 48, Errors: 1, Failures: 11` (S-432-12 and -13 pass: they guard behaviour that
  was already right and the migration itself).
- Green: `OK (14 tests, 95 assertions)`.
- Related folders after the change: tests/Feature/CPP `OK (160 tests, 1467 assertions)`; Company/368b/C `OK (23)`;
  SiteRead/Pages `OK (108)`; TeamFilter419 `OK (27)`; MetaAds `OK (372)`; Company/368m `OK (23)` after the re-pin below.

**Re-pinned fixture** (own commit 75f858e1): `tests/Feature/Company/368m/fixtures/one-company-sql.json`, recorded with
`S368M_RECORD_FIXTURE=1`. The diff is only the cpp_snapshot insert/update (one more column, `cods`, value "100") and the
cpp_detail select (one more column), in both runs (company rows off and on). Nothing else in the 30 steps changed.

**Full suite** (12 parallel jobs, this worktree's own classes via the APP_BASE_PATH bootstrap, on 53950ff3): 445 units,
11708 tests (429's base run: 11694; +14 = the new tests). Failures:
- the known base failures listed in 429's result: ChatbotDataSpeed S_207_9, CopyValues S_343_3 and S_343_4,
  ExampleTest, ItemTableFitScript widths, AstraReplayCommand S_31_3, Read395Pin S_395_1 (data-marketing, daily-ceo),
  MarketingSummaryPerf S_395_1/3 (MySQL-only, failing/risky on sqlite as on base).
- two more, both timing/load flakes outside CPP, passing when run again on this branch:
  SequencePoolThroughput BP_2_H ("7.94 steps/s", needs 8 under 12 parallel jobs; alone `OK (1 test)`) and
  Org389 TeamPages S_389_B_1 (a page id came back as int instead of string in the busy run; the Org389 folder alone
  `OK (20 tests)` on this branch and `OK (20 tests)` on 25180970).
- **No new failures** from this change.

## Screenshots (`docs/specs/432-assets/`)
- `timeline-top-1440.png`, `timeline-top-390.png`: the top of /ads_manager/cpp/timeline with "← Back to CPP".
- `snapshot-popup-cod-1440.png`, `snapshot-popup-cod-390.png`: the Dec 18, 2026 · 3PM Snapshot popup with the COD column:
  Shop Alpha "499, 599" and Shop Bravo "899" saved (black); Shop Charlie "349, 449" and Shop Delta "1299" filled from the
  day's orders (gray); Shop Foxtrot "—" (no orders that day); Shop Echo hidden (0 adspent, "Show 0-adspent (1)").
- `snapshot-popup-sorted-by-cod-1440.png`: after clicking COD (A→Z: 349, 449 · 499, 599 · 899 · 1299 · —).

Rendered live from this worktree's code by `php -S` on 127.0.0.1 with a scratch SQLite database (every migration that runs
on sqlite, sqlite stand-ins for MySQL's HOUR/STR_TO_DATE), a made-up CEO and invented pages, ads, orders and snapshots;
headless Chrome at 1440×900 and 390×844. Checked in the same run: the COD cells' class and title, and the text 📋 Copy
builds (copyDetail's own mapping), which has the COD column (`Shop Alpha\tItem Alpha\t499, 599\t1,100.00…`, TOTAL row
COD blank). The red "Server storage" banner is the local machine's disk, not part of this change. No live server or
database was used.

## Merge danger
- **Migration on a live table.** `ALTER TABLE cpp_snapshots ADD cods TEXT NULL` (last, no default). MySQL 8.0.12+ does
  this as ALGORITHM=INSTANT (metadata only, no copy, no long lock). Row-count risk: cpp_snapshots holds the bucket rows
  (≤4 a page a day) and the hourly H00..H23 rows (meta-ads:hourly), so it grows every hour; an estimate is a few hundred
  thousand rows (about 27 rows × pages × days since May). It was not measured: I have no access to the live database.
  If MySQL refuses INSTANT (e.g. the table hit the 64 instant-column row-version limit, or a compressed row format),
  it falls back to an INPLACE rebuild, which still allows reads and writes but takes time on that row count. Check
  `SELECT COUNT(*) FROM cpp_snapshots WHERE id > 0` (bounded) and the MySQL version before running it.
- **Order of deploy vs migrate.** Safe either way (ruling 1). Until the migration runs, saves do not store CODs and the
  popup fills them from the orders.
- **Same app, both companies.** One migration serves likhaaitech.com and incepxion.pro; rows stay company-scoped.

## Blast radius
- /ads_manager/cpp Copy Table (the snapshot save): one more column written.
- /ads_manager/cpp/timeline: the Back button, and the Snapshot popup (detail endpoint): one more column and, for a popup
  with old rows, one buildData read of that single day's ads and orders (the same read /cpp does for one day).
- Nothing else reads `cods`. The bot's reads, /cpp's own table, the Hourly and Hourly totals views are unchanged.

## Revert
`git revert db19ae35 75f858e1 db7502a6` (the code, view, tests and fixture; the docs commits can stay). The column can stay: with it
present and unused nothing breaks. To drop it, roll back the migration
(`php artisan migrate:rollback --path=database/migrations/2026_12_19_432000_add_cods_to_cpp_snapshots.php`), which loses
the saved CODs only.

## Not done
- No deploy, push or live check (not in scope).
- Old snapshot rows are not back-filled in the database; they are filled at read time.
