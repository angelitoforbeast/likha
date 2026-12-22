# 460: A slow gateway answer is not a page block

Weight: bounded. Risk: high (it decides when a page's follow-ups are held).

## Why

On 2026-12-22 from about 15:00 Manila the gateway answered some sends after more than 10 seconds. The site gives up at 10
seconds and sends the reply on Botcake too (spec 324, "even if it doubles"). Botcake refused some of those copies with
#2022 / "restricted", and the site then recorded "Known page block (Gateway did not answer (timeout)): Meta restricted the
page" and held the page's follow-ups for 30 minutes. 29 such refusals marked pages as blocked, while every one of the 131
timed-out replies checked had in fact reached the customer through the gateway. The page was working: the alarm was false
and the hold stopped follow-ups for nothing.

## Behaviour

When the gateway failure was a no-answer one (class `no_answer`: timeout, connect, http.5xx) and Botcake refuses the copy
with a block (`BLOCK_TEXT`), the site no longer records the block at once. It waits a short time, then decides once:

1. The page's gateway sends are being delivered: this reply, or any bot send of the page through the same gateway since the
   failure, has the gateway's final "sent" (or its echo). Then the page is not blocked: no block, no hold, no alarm.
2. The gateway has a Meta block refusal for the page in that time (`page_block_check` or `page_block` class): the block is
   recorded exactly as today.
3. Neither came in: the block is recorded exactly as today, because nothing shows that the page can send.

## Decisions already made

| Decision | Why |
|---|---|
| Only the no-answer classes change; #2022, 10/1893063 and "held: page_restricted" keep "Botcake decides" | Those are Meta's own words about the page |
| The Botcake copy after a timeout stays | An earlier decision of the owner: a double is better than no reply |
| Wait 60 seconds before the decision, one constant, on the queue that runs the existing Botcake retry | The late answers came within about a minute; the page's normal sends give proof quickly |
| Case 3 falls to the safe side (block, as today) | A page that is really blocked must still hold its follow-ups |
| No migration, no new table, no new screen | |

## Cases (done-when)

Each with a test that fails before the change where the behaviour is new:

1. Timeout, Botcake refuses with #2022, the same reply gets its final "sent" within the wait: no block, no `page_block`
   alert, follow-ups not held.
2. Same, but only another bot send of the page through that gateway was delivered since: same result.
3. Timeout, Botcake refuses, no gateway delivery since: block and alert as today, after the wait.
4. Timeout, Botcake refuses, then the gateway gets Meta #2022 for the page: block and alert as today.
5. A delivery from before the failure is not proof (case 3 applies). A delivery of another page, another gateway, a Botcake
   send, or the site's own fallback copy is not proof.
6. #2022, 10/1893063 and held.page_restricted from the gateway, then a Botcake block refusal: recorded at once, unchanged.
7. Timeout and Botcake sends: unchanged. Timeout and Botcake fails for another reason: unchanged (one retry, then "failed on both").
8. `connect` and `http.5xx` behave like timeout.
9. Many timed-out replies of one page at once: one decision's worth of work per page and window, at most one alert.
10. The page already under a block when the decision runs: nothing changes, no second alert.
11. The decision job runs twice or late: same result, no error; a page that no longer exists: no error.
12. Both paths are covered: the direct send (`attempt`) and the send pool (`fallback` / `finish`).
13. The proof lookup is a bounded, indexed query (page id, and a recent id or time bound). Show its plan or the index it uses.
14. A `page_block` rule saved on the screen for a no-answer class: say what happens today and keep it.

Also done when: the whole suite adds no new failure against the base commit.

## Out of scope

The 10-second limit, the double after a timeout, blocks already recorded, the gateway itself, alert wording for real
blocks, release.

## Constraints

- Base commit f6ee0b45 (live). Work only in this worktree. Conventional Commits.
- The live tables are very large: no unbounded query, no new query on every send.
- No names of people and no decision ids in code, comments, commits, spec or result; say "the owner".
- No Co-Authored-By, Claude-Session or "Generated with" lines.
- Never read or print `.env`, tokens or secrets. No access to live servers or databases.
- Test with this worktree's own code: a linked `vendor/` can load another worktree's classes. Prove the loaded path.
- Budget: small job. Two tries at the same failing step, then stop and report.

## Report back

`docs/specs/460-slow-answer-not-a-block.result.md`: files with line numbers, each case with its test name and output, suite
totals against the base, rulings made on the way, risks and the way back.
