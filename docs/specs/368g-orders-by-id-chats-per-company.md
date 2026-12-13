# 368g: orders by order id in every report, chats per company

## Why

Before a second company is activated on a server, two gaps remain:

1. Many reports, counts and checks over orders (`macro_output`) still decide an order's company by its page
   name (`Company::scope(..., 'name')` on `PAGE`). Channel names (FF, TELE, TCP, RID, 4RO, MANUAL) and some page
   names can be used by the orders of both companies, so on activation one company's orders would show in the
   other's reports, or disappear from both. Since 368c every new order has its company by order id in
   `macro_output_pages` (`App\Services\OrderEncode\OrderPages`); an order with no row is the server company's
   (368e decision E1).
2. In Likha Chat, a conversation whose members span companies counts as the owner's
   (`ChatAccess::companyOf` / `spans()`, from 368e review 2). So when the owner joins, or is added to, another
   company's group, that company's CEO loses oversight of their own group.

**With one company on a server, nothing may change**: same SQL, cache keys, screens and permissions, proved by
one-company SQL-log tests as in 368f (`tests/Feature/Company/368f/OneCompanyChatSqlTest`).

## Decisions already made (do not reopen)

As in `docs/specs/368c-company-shared.md`, `368d-company-gaps.md`, `368e-company-last-gaps.md`,
`368f-chat-per-company.md` and their amendments.

| # | Decision | Why |
|---|---|---|
| G1 | A conversation belongs to the company of the user who created it (an AI conversation: its person's; none: the server company). Members never move it: the owner joining or being added, or people the owner adds from another company, leave it the creator's company. A company's CEO oversees every conversation of their company; the owner oversees all. Remove the "spans companies = the owner's" rule. | The owner, 2026-12-12: "Per company lang. ex ceo ako, kita ko buong convo ng company namin". |
| G2 | An order's company is decided by its order id (`macro_output_pages.host_scope`; no row = the server company), never by its page name, wherever orders are counted, listed, summed or checked per company. | The owner, 2026-12-11: orders are attached per company by order id; page id, not page name, is the identity. |
| G3 | `company:activate` refuses while any page name (`PAGE`) is used by orders of the activating company and by orders of another company, and lists those names with order counts per company. The owner then decides. | Reviewer: other tables (ads, Botcake chats, RTS) still key on page name; a silent mix is worse than a refusal. |
| G4 | `company:tag-own --from-id` never tags a page name that orders of another company already use; it lists such names and skips them. | 368e review 3. |

## Work

1. Find every read of `macro_output` (Eloquent `MacroOutput`, `DB::table('macro_output')`, raw SQL, views,
   commands, jobs, exports, nav badges, cached counts) that limits or groups orders by company through the page
   name. Known so far, not complete: ItemCogs, SummaryOverall, NavBadge, DailyPrimaryItem, HourlyTimeline,
   PsidCoverage, Chatblast (around line 970 of its controller), PageExpectedItem, ProblemsPanel,
   BotcakePsidMatcher, ChatbotResults. List every one in the result with file:line and what changed.
2. Move each to `OrderPages::scope()` (order id), or to an equivalent join on `macro_output_pages`, keeping the
   page-name rule only where the read is not about orders (ads, chats, page settings) and saying so in the result.
   With one company the SQL must be exactly the base's (OrderPages already does this).
3. G1 in `app/Services/Chat/ChatAccess.php` (`companyOf`, `spans`, `scopeAll`, `outside`) and any caller: remove
   the spans rule; keep 368f's item 2–4 behaviour otherwise. Update the 368f tests that asserted the spans rule.
4. G3 in `company:activate` (`app/Console/Commands/CompanyActivate.php`): a bounded read (id-ranged batches, no
   full scan without an index; see Rules) of page names shared between companies' orders; refuse and list.
5. G4 in `company:tag-own`.

## Rules
- Do not edit `app/Support/Company.php`, `CompanySetting` or `routes/console.php` unless unavoidable; if you must,
  say why in the result. Reuse `OrderPages`, `UserCompanies`, `ViewerRows`, `ChatAccess` helpers.
- Every item: a two-company test that fails before the fix, plus a one-company check (same SQL as the base).
- Queries on `macro_output` stay index-friendly; no CREATE TABLE AS SELECT; batched reads in commands.
- `php -l`; `tests/Feature/Company` (all subfolders), the Chat, OrderEncode, Orders, Checklist and Chatblast test
  folders pass; the full suite adds no new failures (known on the base: ExampleTest, ItemTableFitScriptTest,
  SharedPagesBasePinTest `/owner/private`; flakes: the Chatblast speed files, AstraReplayCommandTest,
  368f/OneCompanyChatSqlTest on a second boundary: freeze time in that test while you are in it).
- Page text in English. No company name in app code. No migrations unless a read needs an index; then INSTANT or
  online only, and say so.
- Commits: no attribution lines (no Co-Authored-By, no "Generated with"), no person names, no assistant names.

## Done when
- With two companies, every report and count listed in item 1 shows each company only its own orders by order id,
  including orders whose page or channel name the other company also uses; the owner sees all.
- The owner joining or being added to another company's group leaves it that company's; its CEO still lists,
  opens and manages it.
- `company:activate` refuses and lists shared page names; `tag-own --from-id` skips them.
- One company: SQL logs equal the base for every changed screen and command.
- `docs/specs/368g-orders-by-id-chats-per-company.md` (this text) and `docs/specs/368g.result.md` committed.

## Out of scope
The data move (372), the key transfer (371), ads/Botcake/RTS tables keyed on page name, the staff feed.

## Report back
`docs/specs/368g.result.md`: every read found (file:line, before → after or "kept, why"), the tests (failed
before / pass after), the one-company proof, full-suite counts, open questions for the reviewer.
