# 382 result

Branch `fix/382-pancake-id-auto-map`, from live main `8e44fea8`. Nothing was pushed, merged or deployed. The head SHA is
the commit that adds this file (`git log -1`).

| Commit | What |
|---|---|
| `4db81f19` | the spec, verbatim |
| `e1715a26` | auto-map: service, `pancake:auto-map`, the upload hook, tests S-382.A |
| `56d2f8e8` | Unmapped list per company, tests S-382.B, stories slice |

## What changed

- **`app/Services/PancakeIdAutoMapper.php` (new).**
  - `map($ids, $dryRun)` handles the given ids that have no `pancake_id` row. It takes the distinct non-empty
    `ad_catalog.page_name` of each id, trimmed and compared case-insensitively.
  - It writes a row only when there is exactly one name and that name isn't mapped to another id. The spelling kept is
    the newest catalog row's, trimmed.
  - Everything else is counted by reason: not in catalog, several names, name already mapped to another id.
  - It never updates or deletes. It inserts with `insertOrIgnore`, so a row written at the same moment by someone else
    wins.
  - `companyOf($id, $names)` gives the company of an id: `Company::ofPage(name)` when the catalog has exactly one
    name. Otherwise, or when that gives no company, it uses `Company::ofPageId(id)`. Null means no company.
  - `listedFor($owner, $co)` decides who sees an id. Own ids are shown to their company. Ids with no company are shown
    to the default company only.
  - Bounded reads only:
    - `pancake_id`: `chunkById(1000)`.
    - `ad_catalog`: `chunkById(5000)` on the primary key, with the page id matched in PHP. `ad_catalog.page_id` has no
      index, so a SQL filter there would turn one read into a scan until a page filled. The keyset pages also handle id
      gaps (moved rows with ids from 1e9).
    - `pancake_conversations` distinct ids: keyset pages of 500 on its `pancake_page_id` index (`> last ORDER BY LIMIT
      500`).
    - No CREATE TABLE AS SELECT.
  - The catalog read is named `allCompaniesCatalogNames` (the 381 naming for global-by-design reads). A page id has one
    name whoever owns the page, and `pancake_id` has no company key.
- **`ProcessPancakeConversationsUpload`.**
  - Collects the page ids of the file's rows.
  - After processing, and before the log says `done`, it runs `map()` on those ids only.
  - A failure in the auto-map is logged as a warning and never fails the upload.
- **`php artisan pancake:auto-map {--dry-run}` (new).**
  - Maps every unmapped id of `pancake_conversations`.
  - Prints the count per reason and the rows written (with `--dry-run`, the rows it would write: id and page name
    only).
  - Prints one more line, "Still unmapped, by company", which gives the unknown-company count the spec asks for (see
    below).
  - `--dry-run` writes nothing.
- **`PancakePageIdMappingController::index`.**
  - One company (`Company::single()`): the code and SQL are as at `8e44fea8`, and the default company sees every
    unmapped id.
  - Several companies: the same unmapped query, then a filter in PHP by `companyOf` / `listedFor`, for every company,
    not only the default one.
  - The row id is never used.
  - `ensurePage` on store, update and delete is unchanged.
- **Guards.**
  - `scan-allow-381.php` has a new reviewed entry: `PancakeIdAutoMapper.php::allCompaniesCatalogNames@ad_catalog`
    (global by design).
  - The reason of the existing unmapped-query entry in `route-allow-381.php` is updated: the list is now per company.
    The pattern is unchanged.

## Departures from the spec, and choices it left open

1. **Fourth reason, "name shared by several unmapped ids".** The design didn't cover two unmapped ids in one run with
   the same single catalog name. Only one of them can have the name (the column is unique), and picking one would be a
   guess, so neither is mapped. They are counted under this fourth reason.
   - Across runs it is first come: a later id with the same name is counted as "name already mapped to another id".
2. **Fallback when `ofPage` gives no company.** When the catalog has one name but `Company::ofPage` returns null (with
   two active companies: a name with no company row), the code falls back to `Company::ofPageId`. I read "in this
   order" in the spec as a fallback chain.
3. **Upload ids.** "The page ids in that file" means every row with a page id, including rows skipped for having no
   phone number. Mapping an id that has no saved conversation does no harm.
4. **Ids of unknown company: the count.** I have no access to the live data (server reads go through the agents), so
   the count isn't measured here. On each server, `php artisan pancake:auto-map --dry-run` prints it on the line "Still
   unmapped, by company: … no company N" after the would-be mapping. On a one-company server, every id is the default
   company's.

## Stories

New slice "382" in `qa/stories.md`: S-382.A.1–A.7 and S-382.B.1–B.5, one test each named after its id. There are also 3
edge tests:
- the reads are bounded;
- catalog rows with ids from 1e9 are read;
- a failing auto-map never fails the upload.

No existing story changed. `L28PancakeTest` and `368b PancakeCompanyTest` pass unchanged: their unmapped ids have no
catalog row and no page id, so they are of no company and stay with the default company.

## Tests

Red first, checked against the old code:
- Without the upload hook, A.1 fails (2 tests: no row written).
- With the controller as at `8e44fea8`, B.1 fails (likha listed `2001`, `5102`, `5111` of incepxion) and B.2 fails
  (incepxion listed nothing).

| Run | Tests | Assertions | Failures |
|---|---|---|---|
| `tests/Feature/Company/382` | 16 | 90 | 0 |
| `tests/Feature/PancakePsid` | 42 | 251 | 0 |
| `Company/381/L28PancakeTest` | 2 | 13 | 0 |
| `Company/368b/A` | 116 | 524 | 0 |
| `Company/NoCompanyScreenTest` | 4 | 16 | 0 |
| `Company/CompanyScanTest` (Guard 2) | 6 | 8 | 0 |
| `Company/381/EveryGetRouteTest` (Guard 1) | 1 | 3 | 0 |
| `Company/368m` (one-company SQL pins) | 23 | 459 | 0 |
| `Chatblast/QueuedJobPayloadTest` | 2 | 223 | 0 |
| Full suite on `56d2f8e8` (`likha-prun.sh`, 399 units, 12 at a time) | 10,617 | — | 9 tests in 5 units; 28 skipped |

**Full suite: no new failure.**
- The 3 known ones: `ExampleTest`, `ItemTableFitScriptTest`, `SharedPagesBasePinTest` `/owner/private`.
- Parallel collisions on the shared ads upload file (known from 380 and 381). Each passes alone:
  - `368c/S4/AdPagesUploadTest` ×4: OK (16 tests, 737 assertions);
  - `MetaAds/AdsDataHealthAfterUploadTest` S_253_2: OK (4 tests, 18 assertions);
  - `MetaAds/AdsDataRefusalTest` S_178_3 "equal": OK (6 tests, 24 assertions). This one is new on the flake list. It
    uses the same upload file and never touches Pancake.

**`php artisan pancake:auto-map --dry-run` on a test database.**
- Setup: a SQLite file with the real `pancake_id` (both unique indexes), `pancake_conversations` and `ad_catalog`
  migrations. Seeded with one mapped id (6000) and six unmapped ones, one of each case.
- Dry run: exit 0. It printed "Unmapped Pancake page ids: 6", "would be mapped: 1", "not in catalog: 1", "several
  names: 1", "name already mapped to another id: 1", "name shared by several unmapped ids: 2", and the row `8001 | Fresh
  Page`. `pancake_id` still had 1 row afterwards.
- Real run: mapped 1.
- Second run: 5 unmapped, mapped 0, no row changed.

## Left open

- **Release.** Nothing to migrate. After the deploy, the owner may run `php artisan pancake:auto-map --dry-run` and then
  `php artisan pancake:auto-map` on each server: Likha and Incepxion, same setup. That maps today's unmapped ids. The
  upload hook only covers new uploads.
- **Page cost with two companies.** The Unmapped list reads `ad_catalog` in 5,000-row primary-key pages on each view,
  but only when unmapped ids exist. The size of `ad_catalog` on production wasn't measured here.
  - If the page is slow, an online index on `ad_catalog.page_id` (its own migration, as 369450 says) would turn this
    into one indexed read. That is out of this spec's scope.
- **Existing unmapped-list query.** It is still the pre-382 GROUP BY over `pancake_conversations` with a left join,
  kept as it was. It is now also run for non-default companies.
