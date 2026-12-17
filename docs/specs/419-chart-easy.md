# 419 Org chart made easy, and page access by role (site) / 108 (bot)

One change in two repos so they look and behave the same: the site (pro, Laravel + vanilla JS org chart canvas, branch
feat/419-chart-easy from ae487ce9) and the bot (incepxionbot, Laravel + React, branch feat/108-chart-easy from
e4f36104). The bot is front end only: it stores no data; its org chart reads and writes through the site's org chart API.

## Why
The owner finds the org chart hard to use: every field in a box saves on its own button (Rename, Move under, Set level,
Fill), the team form asks for too much, the chart area is small, and a box with boxes under it cannot be deleted. He also
wants page access to work for real once the chart is set: marketing people see only their team's pages, while encoders,
QA and other departments see every page.

## How it works today (read the code, these are pointers)
- Chart storage: one app_settings JSON row `company.<co>.org_chart` (+ version row); boxes {id,title,parent_id,user_id};
  a team lives on its first OIC's box as `team = {name, pages}`; staff are the boxes under that box (site
  app/Support/OrgChart/OrgChartStore.php, OrgChart.php, TeamRoster.php; bot app/Chart/OrgChart.php).
- Box panel with one save button per field: bot resources/js/components/org-chart/box-panel.tsx; site
  resources/views/org-chart/index.blade.php.
- Team form: bot team-editor.tsx (name, pages, 1-2 OICs, up to 6 staff, commission off).
- Remove refusal "Remove or move the boxes under it first." site OrgChart.php:44/:210, bot app/Chart/OrgChart.php:39/:305.
- Canvas: `h-[calc(100svh-12rem)]` inside `max-w-7xl` (bot org-canvas.tsx:392, site-frame.tsx:406, lib/site-nav.ts:132
  full-width list; site index.blade.php:26 and components/layout.blade.php:347-386).
- Page access: site app/Support/OrgChart/TeamPages.php (rule ~:234-255), TeamScope.php; company switch
  `company.<co>.org_chart.page_access_by_chart` (OFF today on both live companies). Scoped by team today: CPP, Marketing
  Summary, bookings, bot read APIs (always); Chatblast, sequences, order-encode final (switch on only). NOT scoped: the
  site's chat inbox(es) and macro orders screens. Bot: app/Chart/SitePageAccess.php applies its own copy of the rule from
  the site's chart API.

## Decisions already made (do not reopen)
| Decision | Why |
|---|---|
| Box panel: ONE "Save" button for all of the box's fields (title, under, level, person). It shows only when something changed; closing the panel with unsaved changes asks first. Team, Add box under, Remove stay their own actions. | Owner, 2026-12-17: "ang panget lang is yung pagsave nung box, isa isa sinesave" / "oo ayusin". |
| Make team: only the Team Leader (the box it is made on) and the team's Pages are set. Team name defaults to the leader's name (editable). Team members are the boxes placed under the leader's box (all levels below), not picked in the form. A second OIC joins with the existing "Join an existing team". Limits stay: 1-2 OICs, up to 6 staff (a 7th box under a team is refused with a clear message). This replaces the one-card form of spec 417 amendment 1: members show as boxes under the leader in the team colour; the leader box shows the team name and its pages. Pages stay with the team (a roster change keeps them). | Owner: "yung create team is team leader lang maiiset, pati page sana, ilalagay sa baba yung team member"; limits kept (reviewer's recommendation, owner said fix all). |
| Lines: a box connects UP to exactly one box (its boss) and DOWN to many. Drag from a box's bottom dot to another box to connect it under (its old line up is replaced). Click a line to select it, then "Delete line": the lower box becomes unconnected. | Owner: "node sa baba pwedeng iconnect sa madami, pero node sa taas isa lang"; "naddelete din dapat yung line". |
| An unconnected box (deleted line or never connected) must NEVER gain all-page access. Only the real top (CEO/Owner, or the top level as defined today) sees all by position. If today's rule gives "top level / no parent" all pages, change it so an unconnected non-CEO box counts as not placed. Test this. | Safety: deleting a line must not open every page. |
| Delete a box even when boxes are under it: the boxes under it move up to the deleted box's boss (or become unconnected if it had none). If the box holds a team, the confirm dialog says the team is removed and its pages become unassigned. | Owner: "pwede sana magdelete ng box, di makadelete pag meron sa ilalim"; reviewer's recommendation. |
| Maximize the chart area: on /org-chart the page is full width (no max-w-7xl), the canvas takes the rest of the screen height, the side panel overlays and closes. | Owner: "maximize mo din yung area". |
| Page access by role: each role gets a setting "Sees all pages" (stored with the role, reuse the roles storage or app_settings rows; no new table if avoidable; say what you chose). When the company switch is ON: a user whose role has "Sees all pages" sees every page of their company everywhere; marketing roles (no tick) see only their team's pages; not placed = none. Defaults: ticked for every existing role except the marketing roles (Marketing OIC / Team Leader and Marketing Staff; list the exact role names you treated as marketing). Editable by Owner/CEO where roles are edited (/roles/index on the site; the matching bot screen if roles are edited there). | Owner: "sa marketing lang, yung mga encoder dapat kita lahat; may department din na need kita lahat, example QA". Row-based rule, not names in code. |
| Add a "QA" role in each active company if missing, with "Sees all pages" ticked (idempotent migration or seeder run by migrate; say which). HELD by amendment 419-1. | Owner: "QA (need na iadd na role to)". |
| When the switch is ON, also limit by team: the site's chat inbox(es) and macro orders screens, and any other screen that lists chats/orders/customers per page and is not yet scoped. List every screen you scoped and any you left with why. Switch OFF = unchanged behaviour everywhere. | Owner: "kelangan to diba? ... ifully fix na natin lahat". |
| The bot follows the same rule: the site's chart API exposes what the bot needs (per-user or per-role "sees all"), and bot SitePageAccess honours it. Same UI on both apps. | Owner rule: any screen on the bot also on pro, same UI; bot stores no data. |

## Done when
1. On both apps: one Save in the box panel (with the unsaved-changes ask); Make team with leader + pages only; members =
   boxes under; draw and delete lines with the one-up/many-down rule; delete a box with boxes under it (they move up);
   full-width chart. Tests on both sides plus the site API tests.
2. Access tests on the site (and the bot's SitePageAccess): switch ON — role with "Sees all pages" sees all; marketing
   role in a team sees team pages only on CPP, Marketing Summary, Chatblast, sequences, order-encode final, chat inbox,
   macro orders; not placed sees none; an unconnected non-CEO box sees none; CEO/Owner see all. Switch OFF — same results
   as base for each screen.
3. Existing chart data (live shapes: likha 10 boxes with a team; incepxion 1 box) still reads the same; any data move is
   idempotent and tested. QA role and role defaults migration idempotent; list the migrations (plain migrations only,
   nothing in migrations/later unless it is a big index).
4. Site full suite (likha-prun.sh, 12 workers) and the bot's suites add no new failures versus base; npm run build in
   both.
5. Matching screenshots of both at 1440 and 390 (full chart, box panel with one Save, Make team form, line selected with
   Delete line, delete-box confirm, Roles screen with "Sees all pages") with side-by-side pairs.

## Constraints
Never call real servers, Google or Meta. Do not push, deploy or merge. Commit messages: Conventional Commits, no
attribution lines, no personal names; spec numbers allowed. Never bare git stash. Page labels in English. Results in
docs/specs/419-chart-easy.result.md and 108-chart-easy.result.md beside the specs.

## Amendment 419-1 (owner, 2026-12-17)
| Change | Why |
|---|---|
| "Sees all pages" covers only which Facebook Pages' data a user sees (chats, orders, CPP rows, etc.). It never opens routes or nav items: what screens a role can open stays exactly as today (Nav Settings / role permissions unchanged). Test that a role with "Sees all pages" still gets 403/hidden nav on screens its role cannot open. | Owner: "lahat ng page a, pero di lahat ng route. as is pa din yung mga viewable". |
| HOLD the QA role seeding and any new roles: do not add roles in a migration yet. The owner is choosing a role list (marketing, encoding, QA levels); it will come in amendment 419-2. Build the "Sees all pages" setting and its defaults for existing roles as specified; keep the role-seeding code path ready to take a list. | Owner asked for a role recommendation first. |

## Amendment 419-2 (owner, 2026-12-17): role list and a team filter
| Change | Why |
|---|---|
| Roles (global `roles` table, shared by both companies). Rename "Marketing" to "Marketing Staff 1" and update every employee_profiles.role that holds it (3 profiles live) and every code/nav-setting reference to the old name, in one idempotent migration. Add if missing: "Marketing Staff 2", "Marketing Staff 3", "Senior Marketing", "Marketing Manager" (keep "Marketing - OIC"). These marketing roles: "Sees all pages" OFF (team pages only). | Owner: "marketing Staff nor marketing"; "yes gamitin mo" to the ladder Marketing, 2, 3, Senior, OIC, Manager. |
| Add "Marketing Assistant 1", "Marketing Assistant 2", "Marketing Assistant 3", "Marketing Assistant - OIC": these are the encoding department under the term Marketing Assistant, "Sees all pages" ON. Keep "Data Encoder" and "Data Encoder - OIC" as they are (10 profiles hold the OIC); also add "Senior Data Encoder" and "Data Encoder 2", "Sees all pages" ON. | Owner: "iadd mo din marketing assistant, sa encoding din to, pero marketing assistant na term, marketing assistant 1 to 3, tsaka oic". |
| Add "QA", "Senior QA", "QA - OIC" with "Sees all pages" ON. CEO and Admin ON. | Owner yes to the list. |
| New roles get no screen access by default beyond what the role-permission system gives a new role today (Nav Settings decide); do not copy permissions. Say in the result what a new role can open by default. | Amendment 419-1: routes as is. |
| Team filter: on every screen scoped by team (CPP, Marketing Summary, chat inbox, macro orders, Chatblast, sequences, order-encode final, bookings) a user whose visible pages span more than one team (Manager over two teams, CEO, sees-all roles) gets a "Team" filter: "All teams" (default, together) or pick one or more teams to see them separately. It only narrows what the user can already see. Same on the bot screens that show these. Remember the choice per user per screen in the browser (no new table). | Owner: "may team na dalawa under ako, may filter din ako para maview ko as team ... makita ko ng hiwalay, pero pwede ding magkasama". |

Done-when additions: tests for the rename (profiles keep their role, nav settings still match), the seeded roles
(idempotent), and the team filter (narrows only, never widens); screenshots of the Team filter on CPP and the chat inbox,
both apps.

## Amendment 419-3 (owner, 2026-12-17): who may change people and roles, logs, and one Save on Assign roles
| Change | Why |
|---|---|
| Who edits: the CEO/Owner edits everything (as now). Anyone who has boxes under them in the chart (Manager, OIC/Team Leader) may edit only their own branch: place/move/remove people in the boxes under them, add/remove boxes under them, lines inside their branch. Team pages stay set by higher-ups only (an OIC cannot change their own team's pages; a Manager can for teams under them). Same rule on the bot. | Owner: "ceo, tapos ... yung under na team niya, pwede yun galawin diba?" |
| Assign roles (/assign-roles, today CEO/Owner only, each change saves at once, no log): also open it to people with boxes under them, listing only the people in their branch; they may give only roles of their own department ranked below their own (e.g. a Marketing - OIC gives Marketing Staff 1-3 / Senior Marketing; a Marketing Manager may also give Marketing - OIC). Never CEO, Admin, Owner or another department's roles. Store each role's department and rank with the role (reuse the roles table: columns or the existing access_level; say what you chose), filled for the 419-2 list. CEO/Owner unchanged. | Same; reviewer's safety rule: nobody raises someone to their own rank or above. |
| One "Save" on Assign roles: changes are collected on the page and saved together; leaving with unsaved changes asks first. | Owner: "may save button sana". |
| Logs: every org chart change (box add/remove/move, person placed/removed, line drawn/deleted, team made/changed/removed, pages changed, switch on/off) and every role change records who, when, the company, what, before -> after. Reuse an existing log table if one fits, else one small append-only table (say why). A "History" view on /org-chart and on Assign roles: CEO/Owner see all; others see their branch. Same History on the bot (read from the site). | Owner: "basta may logs dapat". |

Done-when additions: tests that a branch editor cannot edit outside their branch or give a role at/above their rank or
of another department; the batch Save; every listed change writes one log row; History visibility. Screenshots of Assign
roles with Save and the History view, both apps.

## Amendment 419-4 (reviewer's ruling, 2026-12-17)
Do NOT change the site's /chatbot/pages screen or its endpoints (ChatbotController index/data/extra/cell/cells,
resources/views/chatbot/index.blade.php, ChatbotFields columns). A separate spec (421) redesigns that screen and applies
team page access there, built in parallel on the same base; touching it would collide. If you already changed those
files, revert those parts and say so in the result. Everything else in 419 stands (chat inbox, macro orders, Chatblast,
etc.). Expose the page-access decision through one helper (e.g. TeamScope/TeamPages method taking the signed-in user)
that 421 can call; name it in the result.
