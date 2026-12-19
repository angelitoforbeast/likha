# 439 — Title of a Team box slot

## Why
A person in a Team box slot shows the slot box's title as the second line (from 435: the old box title, e.g. one
leader shows "k", a typo). The slot panel has no Title field, so nobody can change it.

## Stories
- 439-1 The slot panel of a filled slot has a Title field (max as box titles today) with Save; it shows the current
  title; saving changes only that slot box's title (a chart version bump + a History row like any box title change);
  the card's second line shows it after reload.
- 439-2 Empty title = the second line falls back to the role (as 435 cardView), not blank.
- 439-3 Who may: whoever may edit that box's title today (CEO, Owner, branch editors / organize rights). A Team Leader
  of that team may set the titles of the MEMBER slots of their own team (consistent with 435 rights: TL adds/removes
  members) but not leader slots — refused with 403 "A Team Leader can only change the titles of members." Anyone else:
  read-only (field disabled), refusals 403.
- 439-4 The same through the identity API the bot uses (the bot copy, spec 120, will send title on the slot PATCH or a
  box PATCH — expose it on the endpoint the bot already calls for slots, and document the request/response in the
  result).
- 439-5 Stale version refused as today (409/the existing message).
- 439-6 Nothing else changes (team id, people, pages, rights).

## Done when
Tests for each story (fail before where new); Team435 and org chart JS tests pass; tests/js/org-chart.test.cjs
extended; full suite no new failures; result docs/specs/439-slot-title.result.md with file:line, evidence, the API
contract for the bot, a "What the bot copy must change" section. English labels. No migrations (stop and report if
needed).

## Constraints
Conventional Commits, no Co-Authored-By / Generated-with lines, no names or decision ids.
