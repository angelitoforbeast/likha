# Spec 381: Company leaks found by the full sweep

**Project:** Likha / Incepxion site (one Laravel app, one database, companies `likha` and `incepxion`)
**Stack:** Laravel 11, PHP 8.4, MySQL 8.4, Blade + Alpine, PHPUnit (`bash /c/tools/likha-prun.sh` for the full suite)
**Shape:** bug · **Weight:** architectural · **Risk tier:** high (customer chats, money and supplier payments visible across companies)

> Committed with the work as `docs/specs/381-company-leaks-sweep.md`. Names no people and no decision ids.

---

## Why

The owner's rule: **every screen shows only the viewer's company. The chatbot flow library (the flows themselves, the flows chosen in page settings) is the only thing shared by every company.** Customers, chats, orders, totals, ads, J&T, supplier payments, page settings and users stay per company. A shared flow must not reveal which other company's pages use it, or their customers.

Spec 380 fixed the remittance page and seven other mixed reads. A statement-level scan then flagged 733 reads with no company filter on their own statement. All 733 were triaged by reading the code (results: `docs/specs/381-triage/part1.tsv`, `part2.tsv`, `part3.tsv`, copied in by the first commit). Most are safe: by-id reads from scoped sources, writes, schema checks, and models with a global company scope. The rest are below.

## The leaks to fix

| # | Where | Who sees what | Sev |
|---|---|---|---|
| L1 | `ChatbotPage::pagesUsing` (`ChatbotPage.php:74`), and through it `ChatbotSheetController::customers/pageIds/preview` (:75, :87, :105), `GET /chatbot/flows/{id}/graph` pages, and the delete-flow error | A shared flow lists the other company's pages. The sheet-customers screen lists their customers (name, page, PSID), and sheet-preview opens their customer chat and fields from a typed `chat_id`. | H |
| L2 | `MacroCheckerController::answers` (:239), `::logs` (:308, :333, :346) | `/encoder/checker_1/ai-checker/answers` and `/logs`: every company's AI checker answers, user names, pages and cost totals. The 90-day prune at :304 stays global. | H |
| L3 | `SupplyFinanceController::transactions` (:286, :308) | `/finance/supply`: another company's supplier payments (amounts, receipts). Orders are already scoped; payments are not. | H |
| L4 | `SummaryDays::jntQuery` (:497) | Owner-private J&T counts per page (total, RTS, delivered, in transit) mix when both companies use one sender name. Not the owner's ALL view. | H |
| L5 | `ChatbotFlowController::index` (:72) | `/chatbot` flow list, "used by" column: other company's page names | M |
| L6 | `ChatbotResults::settingInfo` (:674, :922) | `/chatbot/results` botfield compare: any `page_settings` id shows another company's label, date and value | M |
| L7 | `ForbeastSendHealth::forbeastPages` (:113) via `panel()` | `/chatbot/health` Forbeast panel lists every company's pages, send lag and queue. The alarm jobs stay global. | M |
| L8 | `ButtonPages::textOnly` (:25) | Flow editor and publish notice name other companies' pages on a shared flow | M |
| L9 | `PageSettingsGrid::build` (:63), `::changes` (:158, :170), `::readCustomerGroups` (:429) | Page Settings grid, its poll and `/customer-counts`: every company's pages, values, sync plans and customer counts | M |
| L10 | `ChatblastSetupCheck::problems` (:246) | Red setup banner on Chatbot/Chatblast lists every company's pages; its cache key is shared | M |
| L11 | `Chatblast::usersOf` (:188) | "Still used by …" errors name other companies' sequences | M |
| L12 | `ExportJntStatusToGsheet::handle` (:78, :87) | Page column of the J&T status sheet export takes `MAX(PAGE)` across companies | M |
| L13 | `JntStatusController::index` (:66) | `/jnt/status` page column, same shape as L12 | L |
| L14 | `ChatbotConnections::saveBotcake` (:154) | Error names another company's page for a used Botcake ID. Keep the global one-ID-one-page check; say "another company's page". | L |
| L15 | `ChatbotProblemAckController::store` (:39) | Acknowledging or clearing another company's problem line (a write). The whole-site line stays. | L |
| L16 | `PageSettings::pagesWith` (:760), callers `ChatbotController::pages` (:1155), `BotcakeCustomerSync::pages` (:76), `RunPromoAnalysis` (:99), `CPPController::adBasedPages` (:637) | Page lists without a company filter. Add an optional company filter; scope each caller that shows or acts per company. | M |
| L17 | `BackfillCreativesPerAd::handle` (:80) | Inserts creative rows without `host_scope`; a run for the second company files them under the default | L |
| L18 | `ChatbotShopDetailsDiff::handle` (:22) | Operator CLI builds every company's pages with the current company's settings. Run per page's company (`PageCompany::each`). | L |
| L19 | `NightAstraRun::importCondition` (:112) | A Likha import of either company holds back the other company's night Astra run. Check the run's own company. | L |
| L20 | `rts:daily-estimate` | Runs only for the server's default company, so the second company gets no daily RTS estimate. Run it per active company. | M |
| D1 | `app/Http/Controllers/MacroImportController.php` (stale copy declaring `MacroGsheetController`, no route) and `SenderMappingService` (no callers) | Delete both. Confirm with a grep that nothing references them. | — |
| H1 | `ChatbotFields::columns` (:144) | `/chatbot/data` columns come from every company's custom field names. **Held:** the owner is deciding whether tag and field definitions are shared like flows. Don't change it unless an amendment says how. | L |

Small follow-ups also to do here:
- `Company::scopeHost` treats `''` differently from `JntRows::owns`. Make both treat `''` as the default company, and add a test.
- The two matches by page name without `host_scope` in `BotHealth::botOfPages` and `flowSpans`: scope them to the page's company.

## The guard (from spec 380's deferred S-380.9)

1. **Every GET route, both companies.** Extend `tests/Feature/Company/380/TwoCompanyRoutesTest.php` into a test that walks every GET route in `routes/web.php` reachable by a CEO. Routes needing ids get them from seeded rows of the viewer's company. Each route is called as a Likha CEO and as an Incepxion CEO with `DB::listen`. Every statement on a Catalog company table must carry that company's predicate: a `host_scope`, page or page-id filter **bound to the viewer's company values**, not just present as text. Routes that are global by design go in one allow list with a reason each. A new route fails the test until it passes or is listed.
2. **Statement scan.** Adopt the statement-level scan from `scan-380-wip.patch`. Seed its allow list from the triage: every SAFE row becomes a `file::method@table` entry with the triage reason. Every LEAK row above must leave the scan's flagged list because it was fixed, not allow-listed. The test fails on any new unlisted site.

## Stories

Add `## Slice 381 – Company leaks sweep` to `qa/stories.md`.

| Case | Type | Given / When / Then |
|---|---|---|
| S-381.1 | negative | For each of L1–L19, two companies with data: the viewer sees and acts on only their own company's rows. One test per item, named after it. |
| S-381.2 | negative | L1: a shared flow used by a page of each company. Sheet-customers lists only the viewer's customers; sheet-preview with the other company's `chat_id` gives 404; the graph and the delete error show only own pages. A flow used by the other company still can't be deleted, and the error doesn't name their pages. |
| S-381.3 | happy | With one company's data only, every fixed screen shows exactly what e53f4590 showed (same rows, same totals) |
| S-381.4 | happy | L20: the daily RTS estimate runs for each active company and writes each company's own rows |
| S-381.5 | negative | Guard 1 fails on e53f4590 for at least the remittance route and L2, L3 and L9; it passes on this branch |
| S-381.6 | negative | Guard 2: a new method with `Company::current()` and an unscoped `DB::table('from_jnts')` read is flagged; the allow list has no entry without a reason |

## Constraints

**Decisions already made** (settled with the owner; don't reopen them unless something is actually broken):

| Topic | Decision |
|---|---|
| What is shared | Only the chatbot flow library and what a flow needs to run. Everything else is per company. |
| Shared-flow safety | A flow used by another company stays undeletable, but the error never names their pages |
| Tags and field definitions | Held (H1) until the owner answers |
| Speed | The ~55 index-defeating filters (`DATE(day)`, `whereDate`, `LOWER(TRIM(PAGE))` in `Company::scope`) are a separate speed spec, not this one. Don't change `Company::scope`'s matching here. |

**Threat model.**
- **Untrusted:** every request parameter, especially ids, `chat_id`, page names and flow ids.
- **Trusted:** repo, config.
- **High risk:** customer chats, supplier payments and money totals across companies.

**Rules**
- Don't start other Claude Code sessions; use subagents inside this session.
- Talk only to the reviewer. Plan first, then build.
- No `Co-Authored-By`, `Claude-Session` or "Generated with Claude Code" lines. Comments, commits and branch names name no people or decision ids.
- Bug shape: for each item, a failing two-company test first (shown red), then the fix.
- Use the existing helpers (`Company::scope`, `Company::scopeHost`, `Company::table`, `JntRows::scope`, `OrderPages::scope`, `PageRows`, `Company::ofPage`, `Company::ofPageId`); no new scoping style.
- No schema changes, and no statement that scans a big table where it didn't before. If a fix needs an index, stop and report.
- Base: branch `fix/381-company-leaks-sweep` from `973528ce`. Before reporting, rebase onto the final tip of `fix/380-company-leaks-slow-pages`, which the reviewer will name. Another branch (379) changes `AccountRoles`, `OwnerUsersController`, `SiteIdentity` and `scan-allow.php`; don't touch the first three.

## Budget
- Attempts: at most 2 tries at the same step; then stop and report.
- Size: large. If Guard 1 finds more than about 15 real leaks beyond this list, stop and report them before fixing.

## Done when
- [ ] S-381.1–S-381.6 pass, each with a test named after its id; a red line per fix in the result.
- [ ] Full suite: no new failures beyond the known list in `docs/specs/380-company-leaks-slow-pages.result.md`.
- [ ] The result lists every route in Guard 1's allow list with its reason, and any leak Guard 1 found beyond this list.
- [ ] `qa/stories.md` is updated; the result is filled in.

## Out of scope
- The speed spec (index-defeating filters).
- H1, until an amendment.
- HR attendance tables (empty, unused here).
- Deploying.

## Report back
Fill in `docs/specs/381-company-leaks-sweep.result.md`, commit it with the work, and message the reviewer. No push.

The result carries:
- the green output;
- accepted findings;
- **Merge danger**: door type, blast radius, how to revert.
