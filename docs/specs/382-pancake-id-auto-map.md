# Spec 382: Pancake page id mapping fills itself from the ads catalog; Unmapped list per company

**Shape:** change · **Weight:** bounded · **Risk tier:** medium (one app serves two companies, Likha and Incepxion; a company must never see the other's pages)

## Why

The Pancake ID Mapping page (`PancakePageIdMappingController`, table `pancake_id`: `pancake_page_id` ↔ `pancake_page_name`) is filled by hand. A new Pancake page stays "unmapped" until someone adds it.

Since both companies run on one app, the Unmapped list has two problems:
- It is shown only to the default company (Incepxion, `Company::isDefault()`).
- It lists every unmapped id from `pancake_conversations`, including Likha's.

So Incepxion staff saw a Likha page (Facebook/Pancake page id 1494330353762372, "Isavelle Essentials"), and Likha staff can't see their own unmapped pages at all.

The Pancake page id is the Facebook page id. The ads catalog (`ad_catalog.page_id`, `ad_catalog.page_name`) already holds id → name. A check on live data found:
- 222 of 348 existing mappings match `ad_catalog` exactly;
- 0 conflict;
- 126 ids are not in `ad_catalog` (pages without ads).

## Design (decided)

1. **Auto-map.** A service, for example `PancakeIdAutoMapper`, maps unmapped Pancake page ids from `ad_catalog`:
   - it takes the distinct non-empty `page_name` for that `page_id`;
   - it creates the `pancake_id` row only when that is exactly one name (trimmed, case-insensitive), and that name isn't already in `pancake_id` under another id (the `pancake_page_name` column is unique).
   - Anything else stays unmapped, and its reason is counted in the run's output:
     - not in catalog;
     - several names;
     - name already mapped to another id.
   - It never changes or deletes an existing mapping.
   - It runs:
     - after each Pancake conversations upload is processed (`ProcessPancakeConversationsUpload`), for the page ids in that file only;
     - by an artisan command `pancake:auto-map {--dry-run}` for every currently unmapped id. Dry-run prints counts and the would-be rows (id and page name only) and writes nothing.
   - Bounded queries only: chunk by id, no full-table scans without a bound, no CREATE TABLE AS SELECT.
2. **Unmapped list per company.** The company of an unmapped id is decided in this order:
   - `Company::ofPage(<its ad_catalog name>)` when the catalog has exactly one name;
   - otherwise `Company::ofPageId(<id>)`, the existing helper in `app/Support/Company.php`.
   - The list shows each company only its own ids, for every company, not only the default one.
   - Ids whose company can't be found show to the default company only, as today. Report that count in the result.
   - Never decide a company by the row id range: moved rows have ids ≥ 1e9, and that must not be used to pick a company.
   - Keep the existing `Company::ensurePage` checks on store, update and delete unchanged.
3. With one company configured (`Company` helpers say single-company), behaviour stays as at 8e44fea8 except the auto-map, which also runs there.

## Stories (add under a new slice in `qa/stories.md` if the file exists; each case a test named after its id)

- S-382.A Auto-map.
  - A.1 An unmapped id with one catalog name gets its mapping after an upload.
  - A.2 An id with two catalog names stays unmapped.
  - A.3 A name already mapped to another id stays unmapped, and the existing row is untouched.
  - A.4 An id not in the catalog stays unmapped.
  - A.5 The command's dry-run writes nothing and prints counts.
  - A.6 Running the command twice is idempotent.
  - A.7 Existing mappings are never changed.
- S-382.B Unmapped list per company.
  - B.1 A Likha user sees Likha's unmapped ids and not Incepxion's.
  - B.2 An Incepxion user sees Incepxion's and not Likha's.
  - B.3 An id of unknown company shows to the default company only.
  - B.4 Store, update and delete of another company's page are still 404.
  - B.5 With one company, the page behaves as before.

## Constraints

- Follow the patterns of specs 368b, 380 and 381 in `docs/specs/` for company scoping, and read their result files for how the tests run here. The full suite takes about 7 minutes through `C:\tools\likha-prun.sh`. Run the Pancake and company tests first, then the full suite once.
- Done-when:
  - the new tests pass;
  - the full suite adds no new failures compared with main;
  - `php artisan pancake:auto-map --dry-run` runs on a test database;
  - the result file is committed.
- Out of scope: the Pancake upload format, the ads catalog sync, any other page.
- Budget: medium job. 2 attempts per failing step. If something in the design proves wrong in the code, stop and write it in the result instead of guessing.
