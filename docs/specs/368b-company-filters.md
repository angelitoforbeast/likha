# 368b: Every screen, report and task reads only its company's rows

## Why
Spec 368 (368a, branch feat/368-company-key) gave every page, user, setting, key and small table a company,
and a scan test (`tests/Feature/Company/CompanyScanTest.php` with `tests/Feature/Company/scan-allow.php`)
that lists every method still reading a company table without the Company helpers. 368b converts those
methods so that, once one database holds several companies, a user sees, counts, exports and changes only
their own company's rows, and background work touches only the company it runs for. The work is split into
five slices by area (A chatbot/chatblast, B orders/encode/macro, C ads/Meta, D J&T, E items/stock/finance/
owner/jobs/rest); each slice has its own list of methods.

## Decisions (already made, don't reopen)
| Decision | Reason |
|---|---|
| Use only the existing 368a helpers (`App\Support\Company`, its query scopes, `CompanySetting`, `CompanyConfig`, `BelongsToCompany`); do not edit `app/Support/Company*.php`, `config/company.php`, `database/companies.php` or migrations | Five slices run in parallel; shared files must not change. If a helper is missing, stop that item and report it |
| Big tables are filtered through the company's pages (page_name / page_id), never a new column | 0 shared pages; no backfill |
| With one company on a server (today), every query and result must be exactly as before (no extra SQL when `single()`) | Nothing may change on today's servers |
| A method that only reads rows by an id or a page already checked, or reads shared rows (flows, sequences, chatblast_messages, address_notes, nav_links, roles), may stay on the allow list with the reason `by row` or `shared`, never `waiting on 368b` | Keeps the list honest |
| Each slice removes only its own entries from `scan-allow.php` | Merge stays simple |

## Stories
- **S-368b.1 Lists and counts.** A user of company X sees only X's rows in every list, search, count, badge,
  total, chart and export of the slice. Case per screen family: a two-company test database, X's user sees
  X's rows and totals only.
- **S-368b.2 Direct access.** Opening, editing or deleting another company's row by id or URL returns 404 (or
  the screen's usual "not found"), never the row. Case per editable screen family.
- **S-368b.3 Background work.** Commands, jobs and services of the slice that run across pages handle only the
  company they run for (`Company::as`, the job's company, or the row's page company). Case: two companies,
  a run for X never reads or writes Y's rows.
- **S-368b.4 No change today.** With one company and no company rows, every existing test of the slice passes
  unchanged and the SQL is the same.

## Done when
1. Every method on the slice's list is converted (or stays with a true `by row` / `shared` reason); the slice's
   `waiting on 368b` entries are gone from `scan-allow.php`; `CompanyScanTest` passes.
2. S-368b.1–4 cases for the slice pass on a two-company test database.
3. `php -l` passes on every changed PHP file.
4. The slice's existing test groups and `tests/Feature/Company` pass; full suite has no new failures versus
   ab532e9b (known: ExampleTest, ItemTableFitScriptTest, SharedPagesBasePinTest; parallel flakes must pass
   alone).
5. Result `docs/specs/368b-<slice>.result.md`: methods converted, methods kept with reasons, any missing
   helper or shared-file change needed (not made), test counts.

## Out of scope
Changing the Company helpers or migrations, moving data, deploying, editing any .env, other slices' files.
