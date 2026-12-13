# 368e: two companies on one server, last gaps found in review

## Why

368d closed the gaps found in the 368c review. Its own two-company review found more places where, once two
companies are active on one server, one company can read or change the other's data, or where activation takes
the server company's old orders away. This spec closes them. Until it is live, no second company is activated.

**With one company on a server, nothing may change**: same SQL, cache keys, lock names, schedule and screens,
proved per family by a one-company test (SQL log or schedule list).

## Decisions already made (do not reopen)

As in `docs/specs/368c-company-shared.md`, `docs/specs/368d-company-gaps.md` and their amendments (D1–D12). In short:
the owner (CEO of the server's own company) sees everything; another company's CEO, admins and staff see and change
only their own company; rows with no company are owner-only; an inactive company gets no login and no background
work; orders are never refused; activation must not take anything away from the server's own company.

| # | Decision | Why |
|---|---|---|
| E1 | Everything on a server before a second company is activated belongs to the server's company. `company:tag-own` makes that explicit for orders too. | Reviewer, from D9 and "activation must not take pages or orders away". |
| E2 | A page name that already exists on the server (page settings in any state, or orders) can be tagged to a company only by the owner. | Reviewer, from D9: unowned rows are owner-only. |

## Work, in two slices (parallel; each owns its files; a merge developer joins them)

Line numbers are from the review at `4a256929`; check them at the base.

### Slice E1: orders, activation, page names, macro runs (owns `app/Support/Company*.php`, `OrderPages`, `CompanyOwnTags`, `company:*` commands, `PageSettingController`, `ChatbotController::addPage`, macro import code)
1. `company:tag-own` also writes `macro_output_pages` rows (server company, page id when known from page settings,
   else NULL) for every order that has none, in bounded id-ordered batches (e.g. 2,000 per insert, `INSERT IGNORE`,
   short pause between batches, logged `COMPANY_TAG_OWN kind=orders`), resumable; `--dry-run` counts only.
   It also tags page-settings names in every state (inactive rows too) and the cancel-detector / conversation-tracker
   page names that have no company row. `company:activate` refuses while server-company orders without a
   `macro_output_pages` row remain (count shown). Prove with the review's `ActivationEndToEndTest` scenario: after
   tag-own and activation the server company keeps orders `[1,2,3,4,5]`, and the old TELE order books.
2. Page-name claim (`PageSettingController` ~L67–77, `ChatbotController` ~L777–779, `Company::pageNameTaken` ~L461):
   a non-owner may not tag a name that already exists in `page_settings` (any state) or in orders without a company
   row; refuse with "This page name is used by another company". The owner may.
3. Macro runs (`MacroImportStarter` ~L95–97, `MacroGsheetController` ~L38, ~L96): stamp the run's company
   (`host_scope`, the 368a way; NULL = server company) at start, including night and n8n runs (their company is the
   company they run as); list, status, cancel and the "already running" check scope on it. `NightImport`'s stale
   close runs per company.
4. `Company::senders()` (~L894) and the J&T row company rule (~L616) agree: a mapping row with no stamp belongs to
   the server company. Note in the result what spec 372 must stamp when it moves rows in.

### Slice E2: watchers, tasks, checklists, playbook, security (owns the files named below)
1. `chatbot:forbeast-watch` (`ChatbotForbeastWatch` ~L38): walk pages through `PageCompany::each` / `run`; skip and
   count pages of no company or an inactive company. Check every other command under `app/Console/Commands` that
   loops over pages or tokens for the same gap; fix or list.
2. Tasks (`TaskController` ~L16, ~L28, ~L173, ~L242): lists show only tasks whose owner or creator is in the viewer's
   company (owner sees all); another company's task id is 404.
3. Daily Checklist (`ChecklistController` ~L577 manage, ~L864 update, ~L916 delete), AI follow-ups
   (`ChecklistAiFollowupController` ~L26, ~L62, ~L138: list, approve, send to chat) and Playbook
   (`PlaybookController` ~L40, ~L88, ~L215): scope by the creator's or assignee's company the same way; 404 otherwise.
   The AI follow-up "send to chat" path must never send another company's follow-up.
4. Allowed IPs (`Security/AllowedIpController` ~L11–60) and roles (`RoleController` ~L45–58): with two or more active
   companies, only the owner may list, add, edit or delete; others 404. With one company, unchanged.

## Rules for every slice
- Migrations: nullable columns, INSTANT where allowed else INPLACE/LOCK=NONE, one statement per change,
  `lock_wait_timeout` 5, `DB::getTablePrefix()` in raw SQL, rerun-safe, no backfill of existing rows.
- Only slice E1 edits `app/Support/Company*.php` and `routes/console.php`; E2 lists what it needs.
- Every item: a two-company test that fails before the fix, plus the one-company check. The review's proofs are in
  the folder named in the start prompt; turn them into real tests.
- `php -l` on changed files; `tests/Feature/Company` passes; the full suite adds no new failures (known: ExampleTest,
  ItemTableFitScriptTest, SharedPagesBasePinTest `/owner/private`; parallel flakes in `docs/specs/368c.result.md`).
- Page text in English. No company name in app code. No attribution lines and no person names in commits.

## Done when
- Each item is done or listed in the result with its reason.
- The review's proofs (activation keeps old orders; untagged-name claim; macro night run; forbeast-watch on an
  inactive company; tasks; checklist; playbook; allowed IPs) each fail before and pass after.
- One company: SQL logs and `schedule:list` equal the base.

## Out of scope
The data move (372) and activating a company on a live server; an owner company switcher on order screens; signed
site reads per company secret; `OrderPages::record` filing by page id (D8).
