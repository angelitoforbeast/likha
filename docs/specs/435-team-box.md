# 435 — Team box: one box with slots for 2 Team Leaders and 6 members

## Why
Today a team is a Team Leader box plus the boxes under it, and a second leader is a separate box joined with "Join an existing team". On the chart this shows the "Team 1" header twice and the members' lines go to one leader only, so a team with two leaders looks wrong and is hard to build. The owner wants different kinds of box: a Team box that looks like today's team card but holds slots for up to 2 Team Leaders and up to 6 members, all inside one box.

## Decisions already made (do not reopen)
| Decision | Reason |
|---|---|
| "Add a box" asks for the kind first: Person (today's box, unchanged) or Team (new). | The owner: different kinds of box, e.g. team. |
| A Team box shows one header (team name + Pages chip, as today's team card), a "Team Leaders · n of 2" row with 2 slots and a "Members · n of 6" area with 6 slots; an empty slot shows "+ Add leader" / "+ Add member". | The owner approved this mockup. |
| Clicking a slot opens the right-side panel to pick (or change/remove) the person for that slot, like the Person box's Person field; the header's panel has the team's Title/Under/Pages/Edit team/Remove team as today. | Same place to edit as today. |
| Who is in the team, team Pages, page access, team filters/scope, commission lines and the people/teams API must give the same answers for a Team box as for the same people in today's old-style team. | Nothing that depends on teams may break. |
| Old-style teams keep working as they are. A one-time command converts them into Team boxes: `org:team-boxes --company=<slug> [--dry-run]`; dry-run prints, per team, what would become the Team box (leaders, members) and anything that cannot fit (more than 2 leaders, more than 6 members, boxes under a member box: those stay as boxes under the new Team box, listed). Without --dry-run it converts and logs to the chart History. The command is NOT run by this spec. | Converting live data needs the owner's yes; nobody is lost. |
| Storage: no new table. Prefer the chart's existing storage (box meta / chart JSON / existing columns). If a column or migration is really needed, stop and report before adding it. | The owner's rule: lean schema. |
| Page labels, buttons and errors in English. | The owner's rule for the site. |

## Stories
- 435-1: Add a box → choice Person / Team. Person = today's flow unchanged. Team = a new Team box under the chosen box, name defaults "Team <n>" (editable), Pages default as today's Make team.
- 435-2: Team box renders as one card: header (name, Pages chip), 2 leader slots, 6 member slots, counts "n of 2" / "n of 6"; one line from the parent into the card; boxes under the Team box hang below it.
- 435-3: Fill a leader slot: pick a person in the panel, Save → shows in the slot; that person is a Team Leader of the team for every rule (page access, scope, commission, API). Same for member slots as members.
- 435-4: Limits: a 3rd leader or 7th member is impossible (no slot); the server refuses it too with a clear message. A person already in a slot of any team, or holding a Person box that is in a team, is refused or warned the same way today's rules refuse a person in two places (follow the existing rule; say which).
- 435-5: Empty a slot (Remove from team) and Remove team / Remove the box work; History records each change like other chart changes.
- 435-6: Old-style teams render and behave exactly as before (existing tests pass unchanged unless a test pinned exact HTML that legitimately changed; list each).
- 435-7: `org:team-boxes --dry-run` lists what it would do and changes nothing; without --dry-run it converts an old-style team into a Team box with the same leaders, members, name and Pages, and the team rules give identical answers before and after (test: compare page access / roster / API output before vs after).
- 435-8: The org chart API the bot reads returns the box kind and the slots so the bot can draw the same card (document the exact JSON shape in the result for the bot copy). Old fields stay for old-style teams.
- 435-9: Rights: same as today's team editing (who may make/edit a team); others see the card read-only.
- 435-10: Each company has its own chart: a Team box in one company never appears in another.

## Done when
- Tests for 435-1..435-10 (PHP feature tests + JS tests in tests/js style), failing before where behaviour is new, passing after.
- All Org* tests pass; full suite no new failures vs 5dd926e2.
- `git diff 5dd926e2 --stat` lists only needed files.
- A screenshot is not required, but describe the rendered card exactly (classes/texts) in the result.

## Out of scope
The bot's copy (built after this, from this result), removing the old Make team / Join flow, running the conversion on production, other screens.

## Constraints
Conventional Commits; no Co-Authored-By / Generated-with lines; no names or decision ids in code, commits or docs ("the owner"). Comments give reasons in the file's style. Write and commit docs/specs/435-team-box.result.md: file:line changes, tests with fail-before/pass-after, suite totals, story changes, the exact API JSON shape and UI texts for the bot copy, and the dry-run output format.
