# 417 Make team (site) / 107 Make team (bot)

One feature in two repos so they look and behave the same: the site (pro, Laravel + vanilla JS org chart canvas,
branch feat/417-make-team) and the bot (incepxionbot, branch feat/107-make-team). The bot is front end only: it stores
no data; its org chart reads and writes through the site's org chart API.

## Why
The owner finds org setup too hard. Today a team is set inside a box's panel, only once the box is at the "team level"
(set levels first), and people pick pages there. He wants it simple.

## Decisions already made (do not reopen)
| Decision | Why |
|---|---|
| The chart stays boxes: a box is a position, with the person in it (or Vacant). | Owner, 2026-12-17: "box pa din"; the box is the position, a person is placed in it. |
| A team is made on a Team Leader's box with one action, "Make team": a small form with team name and the team's pages (checkbox list; a page in another team shows "in team X" and asks to move it, as today). One save. | Owner: "yung team is magccompose ng team leader"; "Oo tama to" to this flow. |
| Every box under that TL box (all levels below) is a member automatically. Moving a box under a TL box puts it in that team; moving it out removes it. No picking members one by one. | Same. |
| Two TL boxes can hold the same team (pick "Join an existing team" in the same form); the TL share is split between them. | Owner: "pag 2 tl, hati sa 2.5". |
| A team's boxes (TL and below) share one colour on the canvas, with the team name on the TL box. "Remove team" on the TL box. | Keep it obvious. |
| Commission is prepared, not active: the team stores its rule with an effective-from date (default rule: team 5% of Prof.Profit summed over the team's pages; TLs 2.5% split equally among the TL boxes; each member 2.5%/6, fixed divisor 6 whatever the member count). Show it read-only in the team form as "Commission (off)". No payout, no computation screen. Changing it later keeps history by effective date. | Owner: "per team 5%, net before opex (Prof.Profit), 2.5 sa TL, hati pag 2 TL, members 2.5%/6 fixed; iready mo lang". |
| One team per person follows from the tree (a box has one parent). | Tree. |
| Page access and the team page lists keep working from these teams exactly as now (spec 389/411 rules; "Page access follows the org chart" switch unchanged). | No behaviour change beyond setup. |
| Same UI on both apps; the people come from the site (spec 104b). | Owner rule: any screen on the bot also on pro, same UI. |

Before designing storage, read how teams are stored today on the site (spec 389/411/413 code: the org chart's teams,
team pages, team level) and reuse it; no new table if the existing org storage (app_settings rows / org JSON) holds it,
and say what you chose. Existing teams must keep working: a team that today sits on a box becomes that box's team;
report how existing data maps.

## Done when
1. On both apps: a TL box has "Make team"; saving name + pages creates the team; boxes under it show the team colour;
   moving a box in/out changes membership; "Join an existing team" on a second TL box; "Remove team". Tests on both
   sides, plus the site API tests.
2. Existing team data on the site still reads the same (migration-free if possible; if a data move is needed, it is
   idempotent and tested).
3. Site full suite (likha-prun.sh, 12 workers) and the bot's suites add no new failures; npm run build in both.
4. Matching screenshots of both at 1440 and 390 (canvas with two teams, Make team form, Join existing team) with
   side-by-side pairs.

## Constraints
Never call real servers, Google or Meta. Do not push, deploy or merge. Commit messages: Conventional Commits, no
attribution lines, no personal names; spec numbers allowed. Never bare git stash. Page labels in English.

## Amendment 1 (owner, 2026-12-17 ~03:50): one card per team
The owner's picture "Marketing teams and Facebook Pages" (saved beside this spec as `417-owner-team-cards.png`) replaces "each box
under the Team Leader box is a member, shown as boxes".

- Above the teams: plain position boxes (CEO, Manager). Each team is ONE card under its Manager: a coloured header
  with the team's name; "Marketing OICs" (1 or 2 names); "Marketing staff" (names, up to 6); a tinted panel
  "Facebook Pages assigned to <team>" listing its pages.
- Rules: 1 or 2 OICs; up to 6 staff (a 7th is refused with a clear message); pages belong to the team, not a person
  (replacing an OIC or staff member keeps the pages); moving one page to another team moves only that page.
- Setup is one form ("Make team" / "Edit team"): name, OICs (pick 1 or 2 of the site's people), staff (up to 6),
  pages (checkboxes; "in team X" asks to move it). Saving draws the card. Remove team returns its people to
  "Not in a box".
- Commission stays prepared but off (team 5% of Prof. Profit; OICs 2.5% split; each staff member 2.5% / 6).
- Existing teams stay readable: each existing team (Team Leader box and the boxes under it) is shown as a card.
- Same on site and bot; screenshots of both next to the owner's picture.
