# 389 Teams in the org chart: levels, one team per Team Leader, pages tied to the team

## Why
Today every marketer sees every page of their company. The owner wants the company's org to decide who sees which pages: CEO > Manager > Team Leader > Marketing Staff. One Team Leader = one team; pages are tied to the team; staff see their team's pages; a Manager sees all teams under them; the CEO (and Owner) see everything. The CEO edits the levels; the CEO and Managers create and edit teams, but a Manager only under themselves. For now the role "Marketing - OIC" is a Team Leader and "Marketing" is Marketing Staff, and this mapping must be changeable. Likha starts as one team that holds all its pages. The bot (incepxionbot) reads the chart through the identity API (spec 379) and the page scope of its reads (spec 360), so whatever this spec decides must be readable there.

## Read first
docs/specs/379-site-accounts-api.md (+ result: OrgChart, OrgChartStore, /org-chart page, identity API `/chart`), 360-site-read-page-scope.md (+ result), 357, 385-owner-role (+ result: AccountRoles, Owner), 381/368* (company scoping); app/Support/AccountRoles.php, app/Http/Controllers/RoleController.php (roles + access_level), NavSettingsController, OrgChartPageController, OrgChartStore, OrgChart, SiteRead page scope code, App\Support\Company, the pages list of a company (find how pages belong to a company: OrderPages / Company::ofPage).

## Decisions already made
| Decision | Why |
|---|---|
| Levels are per company, an ordered, editable list (default: CEO, Manager, Team Leader, Marketing Staff). Only CEO/Owner add, rename, reorder or remove levels (a level in use can't be removed). Owner sits above all levels. | The owner: levels/roles editable by the CEO. |
| Each account role maps to a level, editable by CEO/Owner (default: CEO→CEO, "Marketing - OIC"→Team Leader, "Marketing"→Marketing Staff, others unmapped = no team rule, behaviour unchanged). Don't rename existing roles; ~150 access checks use their names. | "Marketing OIC = team leader for now, changeable". |
| Stay inside the existing org chart (spec 379: one JSON per company in app_settings + version row, OrgChartStore with locking and 409 stale). A box gains: its level, and — for a Team Leader box — a team: name + list of the company's pages, or "all pages" (includes pages added later). Staff boxes under a Team Leader box are that team. No new table unless the plan shows it's needed; prefer app_settings rows like 379. | Lean; one source of truth the bot already reads. |
| A page belongs to at most one team. Assigning a page already in another team asks to move it (the UI says from which team). | "1 team leader 1 team, dyan nakatie yung page". |
| Who edits: CEO/Owner anything in their company. A Manager only boxes in their own subtree: create/rename/remove teams, place Team Leader and staff, set a team's pages (from the company's pages not held by a team outside their subtree). Nobody edits another company's chart. Team Leaders and staff can't edit. | "pwede magcreate ng team yung manager at ceo, pero yung under niya lang". |
| Visibility helper (one place, e.g. TeamPages::visibleTo(user)): Owner/CEO → all company pages; Manager → union of the teams in their subtree; Team Leader and staff → their team's pages; a person not placed in the chart or whose role maps to no level → today's behaviour (all company pages) until placed. A page in no team: Owner/CEO and Managers above where it was last held see it; staff don't. | Safe rollout: nobody loses access until the CEO places them. |
| Where it applies in this spec: (a) the site-read page scope (Replies/Results/CPP for the bot, spec 360/388) uses the helper for the signed actor; (b) the identity API /chart answer includes levels, box level and team pages so the bot can show and edit them (keep the contract backward compatible; add fields, don't change existing ones); (c) the /org-chart page shows and edits levels, teams and team pages. The site's own ~300 pages are NOT filtered in this spec (a later spec), and nothing changes for Likha users until a CEO edits the chart. | Do the core once, then roll out page by page. |
| Likha seed: a one-time command `org:seed-one-team --company=likha [--dry-run]` creates (if missing) one Team Leader box "Likha" with "all pages" under the CEO box(es), and places every active Marketing - OIC and Marketing person of Likha in it (OICs as Team Leader... since one team has one Team Leader, put the first OIC as the Team Leader box person and the other OICs and Marketing as staff of that team; print the plan). Idempotent. Nothing runs automatically on deploy. | "1 team muna ang likha". |

## Stories (cases become tests)
- S-389.A.1 CEO adds a level "Supervisor" between Manager and Team Leader, renames it, reorders; a level used by a box can't be removed (clear error).
- S-389.A.2 CEO maps "Marketing - OIC" to Manager instead of Team Leader; the helper's answers change accordingly.
- S-389.B.1 CEO creates a Manager box and two Team Leader boxes under it; assigns pages P1,P2 to team A and P3 to team B; staff S1 in team A sees P1,P2 only; Manager sees P1,P2,P3; CEO and Owner see all.
- S-389.B.2 Assigning P1 (held by team A) to team B moves it after confirmation; team A no longer sees it.
- S-389.B.3 A team with "all pages" sees a page added later.
- S-389.C.1 Manager M1 creates a team under themselves: allowed. M1 edits a box under Manager M2: refused (403-style error, nothing saved). M1 assigns a page held by M2's team: refused.
- S-389.C.2 A Team Leader or staff tries any edit: refused. Another company's CEO: 404 as today.
- S-389.C.3 Two editors save at once: one gets 409 stale (as 379).
- S-389.D.1 Person not in the chart / role with no level → sees all company pages (unchanged).
- S-389.D.2 Site-read page scope for a signed actor in team A returns only team A pages (Replies/Results/CPP); an actor not placed → as today.
- S-389.D.3 Identity API /chart includes levels, box level and team pages; the old fields are unchanged (existing 379 contract tests pass unchanged).
- S-389.E.1 `org:seed-one-team --company=likha --dry-run` prints the plan and writes nothing; the real run creates one team with all pages and places the OICs/marketers; a second run says nothing to do. Never touches the other company.
- S-389.E.2 /org-chart page (CEO, desktop and phone): levels editor, team boxes with their page list (search + multi-select of the company's pages, with which team holds each), move confirmation, errors shown in place.

## Done when
- Stories pass as tests; existing 379/360/357/388/385 tests pass unchanged (or each change explained).
- Full suite adds no new failures vs the known list.
- Result lists: data shape, API additions (sample JSON), release steps (deploy; no automatic data change; then on the owner's word run the Likha seed with dry-run first), and the way back.

## Out of scope
Filtering the site's own pages by team; the bot's screens for editing teams (a bot spec will follow using the API fields); any change for people not placed in the chart.

## Threat model and risk
Untrusted: all form/API input (box ids, page ids, level names). Risks: a Manager editing outside their subtree, a page id of another company, cross-company chart access, losing access for unplaced people, stale overwrites. Risk: high. Separate Spec and Correctness review notes in the result.
