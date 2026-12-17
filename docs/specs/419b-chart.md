# 419b Org chart: networking look, free placement, people panel (site) / 108b (bot)

One change in two repos that look and behave the same: the site (Likha, Laravel + vanilla JS canvas on /org-chart,
branch fix/419b-chart from 4987b481) and the bot (React, front end only: it reads and writes through the site's chart
API). The site is the source of truth; the shared contract below is what both build against.

Design contract (owner approved): the mockup `chart-mock/` (chart-network-1440.png, chart-drag-1440.png,
chart-people-panel-1440.png, chart-network-390.png, mock.html). Page labels in English.

## The owner's request
1. Networking look: person cards with a round avatar (initials, a colour per person; a photo if the app has one), name,
   title, level badge, "N under" count, collapse/expand per branch; vacant = dashed with a grey "+" avatar; orthogonal
   bus lines from the parent's bottom "+" to each child's top.
2. Team members hang as a normal HORIZONTAL branch from the Team Leader's "+" (no vertical side stack), inside a tinted
   team area in the team colour, label "Team 1 · 4 of 6 staff", and a "+ Add member" pill (adds a box under the leader;
   up to 6 staff).
3. Free placement: any box can be dragged anywhere and stays there (positions saved per company in the chart setting,
   version-checked; not logged except Tidy up); dropping ON another box still moves it under that box (same rights
   checks); a "Tidy up" button re-runs the automatic layout (clears saved positions after a confirm). Branch editors can
   only move boxes in their branch.
4. "People not on the chart" side panel (bottom sheet on phone) with search: people of the company not placed in any
   box; drag a person onto a vacant box (fills it) or onto a Team Leader (adds a new member box with them). Same rights
   as Fill.
5. "Not signed in to the bot yet" = a small grey dot on the avatar with a tooltip, replacing the "(not on the bot)" text
   (site: only if the site already knows it).
6. Two team leaders in one team: the 1-2 OIC rule stays. A second leader can be added to an existing team clearly ("Join
   an existing team"), and the team area shows both leaders side by side at the top. Owner: "make sure lang makakaadd din
   ng team leader ... 2 team leader in one team".
7. Remove a box that has a person in it: allowed now, with a confirm. The person is unplaced (not deleted, role
   unchanged); boxes under it move to the boss as today. Owner: it showed "Take the person out first".
8. Bug seen live: a staff box under a Team Leader (title "Marketing Staff") showed a "Make team" button. "Make team" shows
   only on boxes whose level is the team level, that lead no team and are not inside a team; a box added under a leader
   gets the staff level (the level right below its parent's).

Keep: one Save in the box panel, History, branch-editor rules, Team filter, switch OFF behaviour, existing data reads the
same.

## API (shared contract)
Site identity API `/gateway/site/identity/...` (used by the bot) and site web routes `/org-chart/...`.

Every write below uses the same version check and answer as today's chart writes (409 `stale_chart` on a version
mismatch; the answer is the chart as GET chart gives it, with its new version). Rights: as today (ChartEditor):
Owner/CEO/Admin (managesBoxes) any box; a branch editor only boxes strictly below their own box; others 403.

1. Positions (free placement)
   - Stored in the company's org chart setting, org part: `layout: {"<box id>": {"x": int, "y": int}}` (canvas units of
     the box's top-left, integers, clamped to +-100000). GET chart returns it as `org.layout` (object; missing or {} =
     automatic layout for every box). A box without an entry is placed by the automatic layout.
   - `PUT chart/layout` (API) and `PUT /org-chart/layout` (web): body `{"positions": {"<box id>": {"x":..,"y":..} | null}}`
     (null = forget that box's position) plus the usual version field. Unknown box ids: 422. A branch editor may send
     only boxes strictly below their box (else 403, nothing saved).
   - Tidy up: same routes with body `{"reset": true}`: clears every saved position the actor may change (Owner/CEO/
     Admin: all; branch editor: their branch only). The screen asks first: "Tidy up? Every box goes back to the
     automatic layout." (buttons "Tidy up" / "Cancel").
   - History: a position change is NOT logged; a Tidy up writes one row, action `layout_reset`, label "Tidied up the
     layout".
   - Removing a box drops its layout entry.
2. Drop a box ON another box = the existing PATCH box `{save: true, parent_id}` (same checks, same refusals).
3. Add a box with a person: `POST chart/boxes` / `POST /org-chart/boxes` accept optional `user_id` (a person of the
   company; same rights and checks as Fill; a person already in another box moves here, as Fill does). Used by "+ Add
   member" (no person) and by dropping a person from the side panel onto a Team Leader box. The 6-staff cap and every
   existing refusal still apply.
4. Level of a new box: a box added under a parent gets the level right below the parent's level in the company's level
   list (under a Team Leader box: the staff level); under no parent / the parent has no level: as today. "Make team"
   shows only on a box whose level is the team level, that holds no team, and that is not inside a team (no team box
   above it).
5. Remove a box with a person: DELETE box is allowed when a person is in it. The person goes back to "People not on the
   chart" (unplaced; account and role unchanged); boxes under it move up to its boss; its team as today. Confirm text:
   "Remove the box? <name> goes back to People not on the chart; the boxes under it move up to <boss>." (no person:
   "Remove the box? The boxes under it move up to <boss>."; no boss: "... become not connected."). History logs
   box_removed and person_removed.
6. Second Team Leader: the 1-2 leader rule stays. "Join an existing team" is offered clearly on a team-level box in no
   team (the box panel's team section: "Make team" and "Join an existing team" side by side). The team area shows both
   leader cards side by side at its top, members below as one horizontal branch.
7. People not on the chart: `org.unplaced` (id, name) plus `org.people` (id, name, role) as today. Side panel (bottom
   sheet below 768 px) with search; drag a person onto a vacant box = PATCH box `{save: true, user_id}`; onto a Team
   Leader box = POST box `{parent_id: <leader box>, user_id}` (refused when the team is full: the site's text).
8. "Not signed in to the bot yet": a small grey dot on the avatar, tooltip "Not signed in to the bot yet". The bot knows
   this from its own users. The site shows it only if it already has that fact.

## Done when
- The page matches the mockup at 1440 and 390 px (screenshots side by side), every item above works on the site page and
  the identity API, tests first for items 3, 4, 6, 7, 8 (tests/Feature/Chart419b and tests/js/org-chart.test.cjs), and
  the listed folders plus the full suite pass apart from the known failures.

## Amendment 1 (owner, 2026-12-18): join a team as co-leader by dragging

The owner said: "cut the line, then drag it to the team leader". "Join an existing team" stays in the box panel as a
fallback.

- A box dropped on a Team Leader box of a team (`PATCH {save: true, parent_id}`):
  - A box on the team level (its own level, else its person's role's) joins that team as co-leader. It goes beside the
    first leader, under the same boss, and its saved place is dropped.
  - Refusals: "<Team> already has 2 leaders." (this text is now on the join route too), a box with a team of its own,
    or a team below it.
  - Any other box becomes a member (up to 6).
  - Rights: those of a team change; a branch editor only inside their branch.
  - History: `team_joined`, "Joined <Team> as co-leader".
- Delete line sends `position` (the box's drawn top-left) with `parent_id: null`: the box stays where it is.
- Drop hints:
  - "Drop to make <first name or title> a co-leader of <Team>"
  - "Drop to add as a member of <Team> (<n> of 6)"
  - "<Team> already has 2 leaders." or "<Team> has 6 of 6 staff" (no drop)
- The top dot and the end of a box's line start the box drag.
- Team colours: one list shared with the bot, starting with the mockup's teal (see the contract).
- Tests: tests/Feature/Chart419b/CoLeaderDropTest.php and tests/js/org-chart.test.cjs (amendment 1).
## Amendment 419b-2 (review decisions, 2026-12-18)

- B1: Make team also shows on a box with no level whose person's role is on the team level. It stays hidden inside a
  team, with a team below the box, and on staff boxes.
- B2: a co-leader drop by someone without team rights (an Admin, or a box outside the branch) is refused with 403:
  "Only the CEO, Owner or the branch's editor can change teams." The page offers no co-leader drop to them.
- B3: the saved places live in their own app_settings row, `company.<co>.org_chart.layout`, outside the chart's org
  part. A first drag never makes an org part. The answers still give `org.layout`.
- B4: the places don't count toward the chart's 60,000 bytes. A chart can have at most 500 places (one per box); more
  in one PUT is refused with 422.
- B7: with "Page access follows the org chart" on, the remove confirm of a filled box adds "<name> loses the pages this
  box gave."
- Tests: tests/Feature/Chart419b/LayoutStorageTest.php, CoLeaderDropTest B2, FreePlacementTest, and
  tests/js/org-chart.test.cjs (419b-2).