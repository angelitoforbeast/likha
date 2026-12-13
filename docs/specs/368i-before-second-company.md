# 368i: last fixes before a second company is activated

## Why

The review of 368h (live as `f71686dc`) left three things that must be fixed before a second company is activated
on a server, plus one doc note. With one company on a server, nothing may change: same SQL, cache keys, screens
and permissions (prove with one-company SQL-log tests as in `tests/Feature/Company/368f/OneCompanyChatSqlTest`).

## Decisions already made (do not reopen)

As in `docs/specs/368c…368h` and their amendments.

| # | Decision | Why |
|---|---|---|
| I1 | `/owner/private` (`OwnerPrivateController`): the owner sees ALL companies in every part of the screen: `data()`, the day parts, the "Delivered / RTS%" expand, the ad spend. A company CEO (and staff with access) sees only their own company in every part. One rule, decided once per request, used by every part. Cache keys include the viewer's scope (as 368h did). | 368h review: `data()` shows the owner all companies but the day parts and the Delivered/RTS% expand show only the server company. The owner sees all (368e D12). |
| I2 | Ad spend on `/owner/private` (`ads_manager_reports`) is scoped per company the same way (its company columns, `AdPages::host` / host_scope; no row = the server company), never all pages for a CEO. | 368h review: another company's CEO would see every page's ad spend. |
| I3 | `SummaryOverallController` (~line 335 on `f71686dc`): the order ids for the chosen range are no longer loaded into PHP in one `DB::select`. Read them in id batches (`AND mo.id > ? ORDER BY mo.id LIMIT 2000`) and insert each batch into the work table as it is read. | 368h review: a CEO picking a range years back turns hundreds of thousands of rows into PHP objects (out of memory). |
| I4 | `app/Support/CompanyOwnTags.php` `foreignRowUpTo` / `company:tag-own --from-id`: doc comment and command help say to run it off-peak on large tables. No code change. | 368h review. |
| I5 | Likha Chat: a CEO sees every conversation of their company, DMs included (a DM belongs to its creator's company). This is already how 368g works; do not change it. | The owner, 2026-12-13: "Okay lang makita ng CEO lahat, as in lahat … company wide yan eh." |

## Rules
- Reuse `OrderPages`, `UserCompanies`, `ViewerRows`, `Company` helpers; do not edit `app/Support/Company.php`, `CompanySetting` or `routes/console.php` unless unavoidable (say why).
- Every item: a two-company test that fails before and passes after, plus a one-company check (same SQL as the base). For I3 a test that the batch loop covers more than one batch and gives the same totals as before.
- Queries on `macro_output` stay index-friendly; no CREATE TABLE AS SELECT; batched reads.
- `php -l`; `tests/Feature/Company` (all subfolders), Chat, OrderEncode, Orders, Checklist, Chatblast folders pass; full suite adds no new failures (known on base: ExampleTest, ItemTableFitScriptTest, SharedPagesBasePinTest `/owner/private` — if your I1 work fixes or changes that one, say so; flakes: Chatblast speed files, AstraReplayCommandTest, 368f/OneCompanyChatSqlTest).
- PHP: `/c/Users/Forbeast/.config/herd/bin/php.bat -d sys_temp_dir=<a folder under C:/Users/Forbeast/AppData/Local/Temp/claude/2e760ef270dbe960/2fb52c53-4be0-43eb-aa8a-499578a21e95/scratchpad/368i-tmp>`; vendor in this worktree is a real copy.
- Page text in English. No company names in app code. No migrations.
- Commits: no attribution lines (no Co-Authored-By, no "Generated with"), no person or assistant names. Never open `.env`; never touch a server.

## Done when
- Two companies: on `/owner/private` the owner sees all companies in every part; a CEO sees only their own in every part, ad spend included.
- SummaryOverall never holds the whole range's ids in PHP.
- The tag-own off-peak note is in the code comment and the command description.
- One company: SQL logs equal the base for every changed screen.
- `docs/specs/368i-before-second-company.md` (this text) and `docs/specs/368i.result.md` committed on branch `feat/368i`.

## Out of scope
The Meta ads page-id fix (spec 373, built separately), the data move (372), the key transfer (371), chats.

## Report back
`docs/specs/368i.result.md`: each change (file:line), tests failed before / pass after, the one-company proof, full-suite counts, open questions for the reviewer.
