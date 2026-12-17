# 419 Org chart made easy, page access by role (site): result

Branch `feat/419-chart-easy` from ae487ce9. Nothing pushed, merged to main or deployed. The bot side is spec 108
(incepxionbot, `feat/108-chart-easy`, docs/specs/108-chart-easy.result.md there). Amendments 419-1 to 419-4 included.

## Commits (oldest first)

f2dc2fdc spec; 0369f6fc, 729ad099 scope (chat inbox, chats, customers, macro orders by team); e738461e amendment 2;
3ee03aaa "Sees all pages" per role + unconnected box sees none; 7cc0f761, 25919e2b, 9f7aa986 role list (Marketing ->
Marketing Staff 1); faf427ed, 8ccd1f95, b40ea39c, 478d2d75, a22819dd Team filter; 7e22b570 amendment 3; bb076e78 one
Save, remove a box with boxes under it, branch editors, history; 6922e831, 3c528495 Assign roles (branch editors,
department and rank, one Save, history, identity API); f0ab5bea amendment 4 (revert of the one /chatbot/pages line);
2e148937 history table in the company move catalog; 226f7f93, 6e8ab710 the /org-chart screen; 73ea6a14 route guard test.
Plus the merge commits of the worker branches and this result.

## Storage choices

| What | Where | Why |
|---|---|---|
| Chart, teams, levels | unchanged: app_settings `company.<co>.org_chart` (+ version row) | Members = the boxes under the Team Leader box was already the 417 storage; no data move. |
| "Sees all pages" per role | one app_settings row per company `company.<co>.org_chart.roles_see_all` = JSON {role name: bool} (`App\Support\OrgChart\RolePageAccess`) | The `roles` table is shared by every company on a server; the setting is per company. No new table. A role the row doesn't name takes its default (off for the marketing roles, on for the rest). Owner/CEO fixed on. |
| Department and rank of a role | two nullable columns on the global `roles` table: `department` (string 40), `rank` (small int; higher = more senior) | "Stored with the role". `access_level` was not reused: a free number (default 1) the Roles screen shows and saves, read by no code. |
| History | new append-only table `org_change_logs` (company, actor_id, actor_name, kind, action, box_id, user_id, subject, before, after, path, created_at; index company+id) | No existing log table fits (the others are per feature). `path` = ids of the boxes above the changed box, so a branch editor sees only their branch. In the company move catalog as `copy`, insert only. |

## Marketing roles ("Sees all pages" OFF by default)

Marketing - OIC, Marketing Staff 1 (was "Marketing"), Marketing Staff 2, Marketing Staff 3, Senior Marketing, Marketing
Manager (`RolePageAccess::DEFAULT_OFF` also keeps the old spelling "Marketing"). ON: CEO, Owner (fixed), Admin, Marketing
Assistant 1/2/3, Marketing Assistant - OIC, Data Encoder, Data Encoder 2, Senior Data Encoder, Data Encoder - OIC, QA,
Senior QA, QA - OIC (`App\Support\OrgChart\RoleList`).

## Page access rule (TeamPages::resolve, switch ON)

CEO/Owner every page; a role with "Sees all pages" every page (pages only: it never opens a route or a nav item,
amendment 419-1, tested); not in a box none; a box on the top level (its level, else its role's) every page; a box
with no box above it that is not on the top level (a deleted line or never connected) none; else its team and the teams
below it. Switch OFF: unchanged. Live data: both live companies have the switch OFF, so nothing changes on release
until it is turned on.

The one helper for spec 421 (amendment 419-4): `App\Support\OrgChart\TeamScope::byChart()` — the signed-in user's
visible page names, `null` = every page (switch off, CEO/Owner, "Sees all pages"), `[]` = none; `TeamScope::byChartIds()`
for Facebook page ids; with the Team filter: `TeamScope::picked(TeamScope::byChart())`. Underneath:
`TeamPages::visibleTo($userId, $co)`.

## Screens scoped by team (switch ON; switch OFF unchanged)

Already before 419: CPP, Marketing Summary, bookings, bot read APIs (always); Chatblast, sequences, order-encode final.
Added: chat inbox `/chatbot/inbox` and every per-page call (conversations, field-keys, thread, panel, send, pause,
sequence; 404 outside the team); chats `/chatblast/chats`, `/chatbot/chats`, `/chats/customer`; customers
`/chatblast/page-settings/customers`; checker 1 `/encoder/checker_1` (list, count chips, page dropdown, validate1,
validated-summary, download, validate-items, validate, update-field, bulk update; writes outside 404); pancake-more;
`/encoder/summary`, `/encoder/page-name`, `/macro/orders`, `/encoder/pending-rate`; AI checker count/start/run-row/
row-state/logs.
Left, with why: AI checker answers/access and night-run routes (CEO only); `/encoder/timetable`, checker_1 summary and
idle-summary (encoder reports by date, not page data); `/psid-coverage`, `/orders/tally`, `/pancake/*`,
`/conversation/tracker/*`, `/conversation/cancel-detector/*`, `/jnt/orders` (tools/shipping, not marketing lists);
`/chatbot/pages` (amendment 419-4: spec 421). Small gaps: the checker_1 night-run banner counts all pages; pancake-more's
name-only fallback (no PSID, no page match) can still match another page's chat (in PancakeChat, as before).

Amendment 419-4: the role rename had changed one line of `ChatbotController` (SETUP_ROLES gained "Marketing Staff 1");
it was reverted (f0ab5bea). The 419-5 addendum (419 released on its own) put that one line back (51c00c8a:
SETUP_ROLES = Marketing - OIC, Marketing, Marketing Staff 1; test tests/Feature/Roles4195/ChatbotSetupRoleTest.php);
nothing else of ChatbotController or /chatbot/pages is touched. Spec 421 makes the same one-line change.

## Team filter (amendment 419-2)

`App\Support\OrgChart\TeamFilter` + `resources/views/components/team-filter.blade.php`. Shown to users who reach 2+
teams (only while the identity switch is on); "All teams" default; picks narrow only (visible ∩ picked; unknown or
unreached ids ignored). Request: `teams[]=<team box id>` (page loads, GET forms) or header `X-Team-Filter: id,id`
(fetch/XHR); remembered in localStorage `team-filter:<user id>:<screen key>`. On: CPP, CPP timeline, Marketing Summary
(+ breakdown), chat inbox, chats, checker 1, order summary, macro orders, page name, pending rate, AI checker logs,
Chatblast messages and sequences, sequences and subscribers, order-encode final, bookings. Writes and single-page
permission checks keep the unfiltered scope.

## Org chart (/org-chart and the identity API)

- PATCH box with `save: true` and any of title, parent_id, level, user_id: one write, all or nothing (a person in
  another box moves here; someone else here is taken out first).
- Make team = Team Leader + pages (`{team: {name, pages}}`); members are the boxes under it; 7th box refused (adding,
  moving in, or making a team on a box with 7+ under); a third Team Leader can't join ("A team can have at most 2
  Marketing OICs."). "Remove team" keeps the boxes.
- Lines: draw = parent_id; delete line = parent_id null (box shown "Not connected"; `org.unconnected`).
- DELETE a box with boxes under it: they move up to its boss (or become not connected); its team is removed (or stays
  with a second Team Leader box); a box with a person is still refused.
- Branch editors (amendment 3): a Manager, or anyone whose box has boxes under it, edits only strictly below their box
  (add/remove boxes, people, lines; deleting a line inside is allowed; never their own team's pages).
- `PUT /org-chart/roles` and `PUT chart/roles` take `see_all`; `GET /org-chart/history`, `GET chart/history`.
- Old single-key PATCH and the 417 roster body still work (old bot clients during a release).
- Screen: full width, canvas fills the screen height, panel overlays; one Save + unsaved-changes ask; leader + pages
  team form; boxes in team colour; clickable lines + "Delete line"; remove-box confirm per the contract; Levels and roles
  with "Sees all pages"; History; "Assign roles" link for Owner/CEO and branch editors (the bot has it as a Users tab).

## Assign roles (amendment 3)

`/assign-roles`: Owner/CEO unchanged; branch editors see the people strictly below their box and give only roles of
their own department ranked below theirs (Marketing - OIC: Marketing Staff 1-3, Senior Marketing; Marketing Manager:
also Marketing - OIC); never Owner/CEO/Admin or another department. One "Save (n)" (POST /assign-roles/save, all or
nothing), "Undo changes", leave-page ask, History panel. Identity API: `GET roles/assignable`, `POST users/roles`; the
existing `PATCH users/{id}` role change follows the same rule (a Marketing - OIC can no longer give Data Encoder roles;
an OIC with no boxes under can no longer change roles). Every role change writes one history row. /roles/index shows
Department, Rank and "Sees all pages".
What a new role can open by default: nothing the menu controls (no nav rows are copied; it is refused on menu-guarded
pages until ticked in Nav Settings). Since 419-5 the hard-coded role checks follow the role's department (below).

## Amendment 419-5 (review rulings)

- Item 2, one rule for fixed role lists (e0e559ff): `App\Support\Roles` (`accessAs`, `isMarketing`, `isMarketingOic`,
  `isEncoding`, `isEncodingOic`, `isEncodingStaff`, `departmentOf`). A role gets the access of the pre-419 role of its
  department: Marketing - OIC (also Marketing Manager and any Marketing "- OIC"), Marketing Staff 1 (old "Marketing",
  Staff 2/3, Senior Marketing, any Marketing role), Data Encoder - OIC (also Marketing Assistant - OIC), Data Encoder
  (Marketing Assistant 1-3, Data Encoder 2, Senior Data Encoder); none for Owner/CEO/Admin/QA roles. The code's roles
  take their department from RoleList (no SQL); only a name outside that list reads `roles.department` once per process.
  Changed: the role normalizers of OwnerPrivateRead/Playbook/Item (covers OwnerPrivateController, column settings),
  OrderEncode, OrderEncodeFinal, MetaAds, ChatbotOwners, AiCheckerAccess, CPPController, Jnt sync/upload, Barcode,
  PromptGenerator, PhoneWhitelist, ValidationList, MacroOutput (+ its view), /cpp route, Checklist, AiFollowups,
  Checker1Access, CampaignAssignment (now filtered in PHP; its two routes left route-allow-381 and ceo-allow-385),
  ChecklistBadge, the OIC-only routes (task create/team tasks, queue manager, JntUploadV2, AdsManagerCampaigns, download
  all, summary flag, allowed IPs). Left on purpose: account management (creatableBy/mayActOn, MARKETING_OIC_TARGETS:
  Marketing Manager gets no account powers without a decision), nav rows, per-role data/config lists, display labels,
  the generic "OIC" checklist checks (new "- OIC" roles already match), ChatbotController SETUP_ROLES (addendum above).
  Tests: tests/Feature/Roles4195 (RolesTest, FixedListScreensTest 26 checks). OIC choice: Marketing Manager and the
  "- OIC" roles of a department get its OIC checks; no staff role gets OIC rights. Flag: Marketing Manager and
  Marketing Assistant - OIC can now add allowed IPs (OIC route); one line to revert if too wide.
- Item 3 (1a9a3478): ChatbotInboxController::target() uses TeamScope::byChart() for one-conversation calls (thread,
  panel, send, pause, sequence); the Team filter narrows only the lists (test TeamFilter419/InboxActionsIgnoreFilterTest).
- Item 4, behaviour changes:
  - An OIC outside the chart (no box, or no boxes under it) can no longer change anyone's role through PATCH users/{id}
    (bot) — 403 forbidden. The site's Users page (/owner/users, OwnerUsersController::update) calls the same
    People::update, so it refuses the same way; but that page still offers the role select to such an OIC (its options
    follow the pre-419 creatableBy/mayActOn), so the refusal shows only on save. Name and email edits are unchanged.
    Not changed here: say if the page should hide the role select for them.
  - A Marketing - OIC can no longer move people to Data Encoder roles through the API (another department).
  - `roles.department` and `roles.rank` are global: the `roles` table is shared by both companies on a server, so a
    change on /roles/index applies to Likha and Incepxion alike ("Sees all pages" stays per company).

## Migrations (plain, all idempotent; nothing in migrations/later)

1. `2026_12_17_419200_rename_marketing_role_and_add_role_list.php`: "Marketing" -> "Marketing Staff 1" in roles,
   employee_profiles.role, user_roles.role_name, nav_link_role_visibility.role, app_settings (chatbot.reply_roles,
   column-settings visible_by_role, org chart role maps, roles_see_all keys); adds 13 roles (no permissions, no nav
   rows); seeds "Sees all pages" per active company (a company's earlier choice kept).
2. `2026_12_17_419300_create_org_change_logs_table.php`.
3. `2026_12_17_419400_add_department_and_rank_to_roles.php`: columns + values for the 419-2 list (fills only empty rows).
Run order on release: push, then `migrate` right away (the chart also reads an old "Marketing" key in its role map, so a
gap between push and migrate doesn't make it unreadable).

## Existing data

Live shapes (Likha 10 boxes with a team on the Team Leader box, Incepxion 1 box) read and write back byte-identical;
no data move (test S_419_7). The rename migration bumps a chart's version only where its role map names "Marketing".

## Tests

New: tests/Feature/Chart419 (ChartEasyTest 7, ChartEasyPageTest), Scope419 (15), TeamFilter419 (25), Roles419 (11),
AssignRoles419 (11), tests/js/org-chart.test.cjs (28). Changed to the new rules: Org389 ManagerEditTest (C_1, C_2),
ChartApiOrgTest (two new org keys), Org413 (refusal text, gap), Org417 MakeTeam/TeamCard (remove moves up, 7th box),
SiteIdentity ChartApiTest/IdentityContractTest/ReviewRound4Test, CompanyMove CatalogTest (216 tables), Company/381
RouteGuard (the history table's `company` column), and role spellings/pins (9f7aa986).

Full suite (C:/tools/likha-prun.sh, 12 processes; base = a clean worktree at ae487ce9 with the same vendor):

| | Base ae487ce9 | Head |
|---|---|---|
| Units / tests | 425 units, 11,311 tests | 430 units, 11,396 tests |
| Failing units | ExampleTest, Item (ItemTableFitScriptTest), OwnerPrivate (Read395PinTest, MarketingSummaryPerfTest), NightRun (AstraAddressRulesTest, timing), Company/368c (46 errors: its temp folder vanished mid-run; passes at head) | ExampleTest, Item, OwnerPrivate (same tests as base); Chatblast/BigBroadcastTest (timing under load; passes alone, 10/10); Company/368i, 368l, CompanyScanTest (fixed after the run, below) |

Fixed after the head run: CompanyScanTest (three reviewed "by row" reasons in scan-allow.php for the team-narrowing reads
on macro orders and the AI checker, 0c68ca11); 368i/368l one-company SQL re-pinned (413dfbef): exactly one added
statement, site_identity.enabled, on the CPP and Marketing Summary pages (the Team filter checks whether the chart's
teams count); nothing else changed. OwnerRouteWalkTest fixed in 73ea6a14. Re-run alone after the fixes: CompanyScanTest,
368i, 368l, OwnerRouteWalkTest, BigBroadcastTest all OK.

After amendment 419-5 (head 51c00c8a, 10 processes): 431 units, 11,452 tests; failing units: ExampleTest, Item,
OwnerPrivate (the same tests as base), NightRun/AstraReplayCommandTest and Chatblast/SequencePoolThroughputTest (load;
both pass alone, 19/19 and 18/18). Every other unit, including Roles4195, Roles419, Scope419, TeamFilter419, Chart419,
AssignRoles419, Company/368i, 368l, 381, CompanyScanTest, Owner385, passes. JS: tests/js/org-chart.test.cjs 28/28. 
pm run build passes.

## Screenshots

`C:/Users/Forbeast/AppData/Local/Temp/claude/2e760ef270dbe960/2fb52c53-4be0-43eb-aa8a-499578a21e95/scratchpad/shots419/`
site-* and bot-* at 1440 and 390: chart-full, box-panel-save, make-team, line-selected, remove-box-confirm,
levels-roles, history, team-filter-cpp, team-filter-inbox, assign-roles, assign-roles-history; site-roles (Roles screen).
Side-by-side pairs (site left, bot right): `shots419/pairs/pair-<name>-<w>.png`. Made-up data, scratch SQLite, other
hosts blocked.

Visible differences: the site's own frame (sidebar, storage banner of this computer's disk); level names are the site's
("Marketing Staff"); the site's Person list offers only people in boxes the user may change; Assign roles is its own
page on the site and a Users tab on the bot; date format comma ("Dec 17, 2026 7:24 PM" vs "Dec 17, 2026, 10:12 AM").

## Open decisions

1. Access mode "enforce": a branch editor whose role has no nav row for /assign-roles or /org-chart is blocked before
   the page; tick those rows in Nav Settings, or add them to the open list in config/access.php.
2. /owner/users still offers the role select to an OIC whose role changes are now refused (item 4 above).
3. The site's read APIs don't take `teams[]`, so the bot's CPP timeline and Macro Orders have no Team filter yet, and
   the bot's CPP filter drops team pages without a Facebook id.
4. Admin sees the whole history (it manages every box); the spec named only CEO/Owner for "all".
5. A box removed while it holds a person is still refused (only boxes under it were asked for).
6. Marketing Manager and Marketing Assistant - OIC now pass the OIC-only allowed-IPs route (419-5 item 2); revert if
   that is too wide. Marketing Manager has no account-management powers (creatableBy/mayActOn unchanged).

## Amendment 419-6 (merge with 421, live c37e8ce1)

- Allowed IPs reverted to the pre-419 roles exactly (CEO/Owner, Data Encoder - OIC, Marketing - OIC; no new role), test
  in Company/368e/M/AllowedIpsCompanyTest (b3678be3).
- Merged feat/421-page-settings (1fde4770). Conflicts: ChatbotController SETUP_ROLES (421's public list kept: Marketing -
  OIC, Marketing, Marketing Staff 1); ChatbotOwnersController (419's App\Support\Roles check kept, 421's unused MARKETING
  list dropped). 421's set-up checks on the Table view (ChatbotPagesController, PageSettingsScreen) keep SETUP_ROLES: the
  helper would also give set-up to the new marketing roles and to case variants, so not identical.
- PageSettings4214Test: Marketing Staff 2 now opens /chatbot/owners (ruling 419-5 item 2); set-up rights unchanged (e46f98f8).
- Site full suite on the merged head: 435 units. Failing: ExampleTest, Item, OwnerPrivate, NightRun/AstraReplay (as
  before), and Chatblast ChatbotDataSpeedTest (61 queries, limit 60), CopyValuesServerTest, CopyValuesScreenTest, which
  fail the same at 421's live c37e8ce1 (not from the merge; 421's to fix). SequencePoolThroughput passes alone (18/18).

## Amendment 419-7 (merge with 422, live 0afdf335)

Merged 0afdf335 (4ab46ae8, no conflicts; 0afdf335 is an ancestor). 422's folders pass (Telesms/Waybills 24, CompanyMove
147). Full suite, 435 units: failing ExampleTest, Item, OwnerPrivate, the three 421 tests (CopyValuesServer S_343_3,
CopyValuesScreen S_343_4, ChatbotDataSpeed S_207_9), and timing tests: BigBroadcast and AstraReplay pass alone;
SequencePoolThroughput BP_2_H fails alone too (7.92-7.96 against 8.0 sends/s) and fails the same at 421's live c37e8ce1
on this machine tonight (it passed alone earlier): machine speed, not 419. The bot is not touched by 422.
