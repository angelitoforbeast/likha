# Spec 386 result: an Adspent (1D) column on the Page Summary (/owner/private)

Branch `feat/386-adspent-1d` from origin/main 76110f28. No migrations. Not pushed, merged or deployed.

## What changed

- `app/Http/Controllers/OwnerPrivateController.php` (`itemSummary`): a new row field `adspent_last_day`.
  - Without `?partial_date=`: summed in the same unconditional 1D loop as `orders_last_day`, from the 1D slice's
    `adspent` (`$includedDatesArr[$loadEnd]['adspent']`), the same value PROF(1D) subtracts as `$adsDay`.
  - With `?partial_date=`: the override sets it to `$pdAdspent`, the value PROF(1D), Prof 1D (Mira) and PROF(1D)-M
    subtract; when the partial date has no slice for the page's item, it is reset to 0 together with `orders_last_day`.
  - Nothing is computed a second way. Note: the spec named `$dayAdspent`; that variable lives in `pageRangeBreakdown`
    (the per-date breakdown), not in the Page Summary. The Page Summary's 1D spend is the slice value above, so that is
    what is reused.
- `app/Support/OwnerPrivateColumns.php`: `adspent_1d`, label `Adspent (1D)`, sort `adspent_last_day`, center, minw 90,
  right after `adspent`.
- `app/Http/Controllers/OwnerColumnSettingsController.php`: `adspent_1d` in `DEFAULT_VISIBLE['owner_private']` (on for
  CEO when nothing is saved) and in `PLACED_AFTER_PREVIOUS`, so a saved order gets it right after `adspent`. Roles get it
  only when ticked: a role sees only the ids in its saved `visible_by_role` list, so no code was needed for that.
  The settings page, conditional formatting (value and reference) and save validation all read the catalog, so it is
  there without other changes.
- `resources/views/owner/private.blade.php`: the cell (`money(row.adspent_last_day)`, same style as Adspent), the TOTAL
  cell (sum of the visible rows' `adspent_last_day`), the totals exclusion list, and `cellValueFor` (conditional formatting
  value and reference).
- `resources/views/owner/private-snapshot-show.blade.php`: the cell and total, so a snapshot saved with the column shows
  it. Snapshots saved before this change have no `adspent_last_day` and show ₱0.00 in that column if it is in their
  saved columns (they cannot be, as they were saved before the column existed).

## Caches (design 5)

Nothing to refresh. Since spec 326 the item-summary payload itself is not cached; SummaryDays keeps only the per-day
raw parts (orders, ads per day and page, J&T, projection, roster), and `adspent_last_day` is computed from the ads part
on every request, like `adspent`. `owner-private:warm` warms those same parts and needs no change. Snapshots store the
rows the page had, so new snapshots carry the field.

## Tests

- New: `tests/Feature/OwnerPrivate/AdspentOneDayTest.php` (S-386.A.1 to A.5, 6 tests) and
  `tests/Feature/Company/386/AdspentOneDayCompanyTest.php` (S-386.A.6). All pass.
  - A.1 and A.2 check the value against PROF(1D) using spec 024's brief values (PROF(1D) + Adspent (1D) = the 1D profit
    before ads).
  - A.3 runs the rendered page's own `sortedRows()` in Node (precedent: `AdGroupPagesTest`) on three pages whose range
    spend and last-day spend order differently.
- Slice 386 added to `qa/stories.md`.
- Existing tests updated for the new column (expected, no behaviour change otherwise):
  - `SharedPagesBasePinTest`: re-pinned both pages; the render diff against 76110f28 is only the new cell, total,
    exclusion-list entry, `adspent_1d` in order/catalog/default-visible JSON, `cellValueFor` and the `defaultCols` line.
  - `ClaudeActionColumnSettingsTest` (older saved orders) and `SuppliersGroupTest` (the order sent to /item): the
    owner_private order now has `adspent_1d` after `adspent`. /item does not know the id and drops it, as before for
    unknown ids.
  - `SummaryDaysTestCase::normal()` drops `adspent_last_day` before comparing with the spec 326 fixtures, as it does for
    `rts_basis` (a field newer than the fixtures).
- Full suite (`C:\tools\likha-prun.sh`, 12 jobs): 402 units, 10,649 tests. After the updates above the failures are
  - `ExampleTest` and `ItemTableFitScriptTest::test_every_catalog_column_id_has_a_minimum_width_and_a_place_in_the_drop_order`:
    fail on main too (the latter also with main's controller and column files restored);
  - `SequencePoolThroughputTest` and `AstraReplayCommandTest`: failed in the parallel run, pass alone.
  No new failures.

## Evidence

`docs/specs/386-adspent-1d-sorted.jpg`: the real `/owner/private` page rendered by the app (CEO, range Oct 8–9) with
the A.3 test's three pages, its item-summary JSON served by a local stub, after a click on the `ADSPENT (1D)` header:

| Page | Adspent | Adspent (1D) |
|------|---------|--------------|
| Pahina Two | ₱2,510.00 | ₱2,500.00 |
| Pahina Three | ₱750.00 | ₱700.00 |
| Pahina One | ₱9,100.00 | ₱100.00 |
| TOTAL | ₱12,360.00 | ₱3,300.00 |

Rows sorted descending by Adspent (1D), the column right after Adspent. `SPEC386_EVIDENCE=<dir>` on the A.3 test writes
the rendered page and its JSON again.

## Not decided by the spec

- The `/item` page has its own column list and does not get the column (out of scope: other tables).
- With no spend on the 1D day the cell shows ₱0.00, as Adspent does for none (the spec said "blank/0 as Adspent
  shows none").
- The TOTAL row sums the visible rows' Adspent (1D), as it does for Adspent.

## Release steps

1. Merge `feat/386-adspent-1d` into main; deploy to both sites (Likha and Incepxion) the usual way. No migration,
   no cache clear, no artisan command.
2. After deploy, as CEO on `/owner/private`: the `Adspent (1D)` column is right after `Adspent` (live configs are saved
   orders, so this exercises `PLACED_AFTER_PREVIOUS`); Marketing / Marketing - OIC do not see it until ticked at
   `/owner/column-settings/owner-private`.
3. Spot check one page: Adspent (1D) for a one-day range equals Adspent; with a 1D Date set it equals that date's spend.
