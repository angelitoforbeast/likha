# 400 result: J&T page mapping saves again

Branch `fix/400-mapping-save`, built on `1d777893` (live). Not pushed, merged or deployed.

Commits, oldest first:
- `967b5942` docs(specs): the spec;
- `6b153df3` fix(jnt): the save skips refused pages instead of 404, accounts checked first, the tests (S-400.1-5);
- `583555b2` fix(jnt): amendment 400-1, a page tagged to another company is never listed or saved (S-400.6);
- this result file and slice 400 in `qa/stories.md`.

## Cause

`mapping()` lists the pages of the company's orders (`OrderPages::scope`: an order is the company's by its
`macro_output_pages` row, whatever its page name), and the form posts `mappings[page]` for every listed page.
`saveMapping()` checked each page with `OrderPages::ensurePageName()`, which accepts only a page name of the company
or one of its order channels, so any listed page failing that check made the whole form answer 404.

The spec named "RID KILIKILI FIED SPRAY" as the page; production data showed it is an order channel (prefix "rid") and
passes. The real cause (amendment 400-1): 25 pages whose name is tagged to likha but which have a few old orders tagged
incepxion (2025-12-01..03, e.g. 84 of 18,647). They were listed on incepxion's mapping page and refused by the save.

## Amendment 400-1 (decision from production data, after the first build)

Saved in the main checkout as `handoff/400-mapping-save/AMENDMENT-1.md`.

| Change | Why |
|---|---|
| A page whose name is tagged to another company is never listed on the mapping page and never saved by this company, even if this company has old orders with that name. | The page belongs to the company its name is tagged to. |
| A page whose name is tagged to no company and is not a channel: listed and saved only if the company has orders with that page name. | Unchanged from the spec. |
| saveMapping skips (does not 404) any page it refuses; the rest saves; the message says how many were skipped. | Unchanged. |
| `mapping()` filters the `scope()` list with the same rule. | One rule for list and save. |

New story S-400.6.

## What changed (`app/Http/Controllers/JntAccountController.php`)

| Step | What |
|---|---|
| List (`mapping()`) | With two companies, the `scope()` page list drops pages whose name is tagged to another company (`Company::ofPage`, the cached company map: no SQL). One company: not run, the list is today's. |
| Accounts | Checked first, all at once: with two companies every posted account id must be one of the company's J&T accounts (`JntAccount` is a company model), else 404 before anything is saved. Before, the check ran per page inside the loop, so the pages before a foreign account were already saved. One company: no query, as before. |
| Pages (`mayMapPage`) | 1. `OrderPages::isOwnPageName()` (the company's page by name, or a name of no company that is one of its order channels; no SQL): yes. 2. Name tagged to another company: no (400-1). 3. Name of no company: yes if `OrderPages::scope(macro_output)->where('PAGE', $page)->exists()` (the `(PAGE, fb_name)` index; only for pages that fail 1 and 2). A refused page is skipped (no write, no delete) and the loop goes on. |
| Message | "Page mappings saved." as before; with skips it adds "1 page was skipped (not this company's)." / "N pages were skipped (not this company's).". |
| Writes | Unchanged: `PageJntMapping` is a company model, so a save or clear touches only the company's own row (its host_scope). Another company's mapping is never written or deleted. |

A digit-only page name (an integer array key in PHP) is cast back to a string before the checks and the write.

Behaviour change to note: another company's page posted by hand used to be a 404 for the whole form; it is now skipped
with the note. `JntMappingScreensTest` (368b slice D) line 82 is updated to that.

One company on the server: `Company::ofPage` always gives the default company, so `isOwnPageName()` is true, the order
lookup and the list filter never run, and the SQL is today's (S-400.4 checks no statement names `macro_output` or
`host_scope`).

## Tests

- `tests/Feature/Company/400/MappingSaveTest.php` (new, on `JntCompanyTestCase`): 6 tests, one per story, 41 assertions,
  OK. The untagged fixture page is "Old Spray Page" (a name of no company and no channel). Against the controller
  before 400, S-400.1, .2, .3 and .5 fail (404, or the page before the foreign account already saved); against
  `6b153df3` (before 400-1), S-400.6 fails (the tagged page listed). S-400.4 passes on all, as it should.
- `tests/Feature/Company/368b/D/JntMappingScreensTest.php`: the foreign-page post now expects a redirect (skip), and
  still checks the other company's mapping is untouched and a foreign account is a 404.
- After 400-1: `tests/Feature/Company/368b` 215 OK, `tests/Feature/Company/368d` 118 OK (AmendmentC1Test: channel
  mappings per company), `tests/Feature/Company/380` 41 OK (NavBadgeSpeedTest posts the mapping), `tests/Feature/Jnt`
  159 OK (5 skipped), `CompanyScanTest` 6 OK, `ControllerSmokeTest` 37 OK, `381/EveryGetRouteTest` 1 OK.
- Full suite on `6b153df3` (parallel runner, 409 units, 10,817 tests): 5 failures, none in J&T or company code:
  `BigBroadcastTest`, `ChatbotSetupSpeedTest` and `NightRun/AstraReplayCommandTest` pass when re-run alone (load in the
  parallel run); `ExampleTest` (`/` redirects to login, 302) and `Item/ItemTableFitScriptTest::…catalog_column_id…`
  (reads `OwnerColumnSettingsController.php` by regex) do not touch the files changed here. The full suite was not
  re-run after 400-1 (one controller method and its list; the folders above cover it).
