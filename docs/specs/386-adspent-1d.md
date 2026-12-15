# Spec 386: an Adspent (1D) column on the Page Summary (/owner/private)

**Shape:** change · **Weight:** small · **Risk tier:** low-medium (owner money figures; wrong numbers mislead decisions)

## Why

The owner asked for an "Adspent 1D" column on the Page Summary table (`/owner/private`, columns set at `/owner/column-settings/owner-private`). Today the table has `Adspent` (the whole chosen range) and `Orders (1D)` (the last day of the range), but no last-day ad spend. `OwnerPrivateController` already computes the last day's spend (`$dayAdspent`, and `$pdAdspent` for the partial-date 1D override) for PROF(1D); it is just not shown.

## Design (decided)

1. New column `adspent_1d`, label `Adspent (1D)`, in `App\Support\OwnerPrivateColumns::COLUMNS` placed right after `adspent`, same alignment and width style as `adspent`, sortable (row field for example `adspent_last_day`).
2. Its value is exactly the ad spend of the 1D day the table already uses for `Orders (1D)` and PROF(1D): the range's end date, or the partial date when `?partial_date=` is set (the 1D override). It must equal the spend that PROF(1D) uses for the same row; reuse that value, do not compute a second way. Same formatting as `Adspent` (currency, blanks for none).
3. Totals/summary rows (if the table has any for `adspent`) get the same treatment for `adspent_1d`.
4. Settings: the column appears in `/owner/column-settings/owner-private` with the per-role checkboxes and in conditional formatting (as a value and as a reference), like other columns. Defaults: visible for CEO (and Owner, if that role exists by then; it doesn't on this base), hidden for the other roles until ticked; follow how existing saved column orders get a new column (see `PLACED_AFTER_PREVIOUS` / `CEO_COLUMNS` handling and spec 339) so that a saved order shows it right after `adspent`, not at the end.
5. Any cached or warmed copy of the table (`OwnerPrivateWarm`, snapshots, `SummaryDays`) carries the new field, so it appears without waiting for a cache to expire, or say in the result what refreshes it.
6. Company scoping unchanged (an owner sees only their company's pages).

## Stories (add slice 386 to `qa/stories.md`; each case a test named after its id)

- S-386.A
  - A.1 For a page with spend on the end date, `Adspent (1D)` equals that date's spend; with spend only on other days of the range, it is blank/0 as `Adspent` shows none.
  - A.2 With `?partial_date=`, `Adspent (1D)` equals the partial date's spend and matches what PROF(1D) used.
  - A.3 Sorting by the column orders rows by last-day spend.
  - A.4 The column is in the settings catalog, its CEO default is on, other roles off until ticked; a saved order gets it right after `adspent`.
  - A.5 A conditional-format rule can reference `adspent_1d`.
  - A.6 A Likha user never sees Incepxion pages in it (existing scoping tests stay green).

## Constraints

- Read spec 024 (prof-1d-m), 258, 339 and their results for how columns and 1D values work here.
- Full suite: about 7 minutes through `C:\tools\likha-prun.sh` (read it first). Done-when: new tests pass; the full suite adds no new failures compared with main (3 known failures; shared-file tests can fail in parallel and pass alone); result committed.
- No migrations. Out of scope: other tables (campaigns, daily summary, breakdown), any other column.
- Budget: small job; 2 attempts per failing step. If the design proves wrong in the code, stop and write it in the result.
