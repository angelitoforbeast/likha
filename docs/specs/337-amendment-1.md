# Amendment 337-1: fixes after two independent reviews

Both reviews checked `1da8ae582b42339eee6bad5ef4dc058cb954cef6`. This text changes spec 337 only where it says so. Everything else in the spec, and all of `speed-rules.md`, still holds: no table, column, index, migration, setting, scheduled or queued job, package or permission; no live server, no push to main, no release. Work in the same worktree and branch (`fix/337-pages-list-fast`). `prints()` stays unchanged and S-337.5 stays stopped.

Write the failing test first for each fix marked **test first**, and show it red on `1da8ae58`. Those tests must run the page's **real** code (`fillCheck`, `paintCheck`, `repaintCheck`, `render`, `startEdit`, `save`, the select-all and paste handlers), not stubs of it. A small fake DOM in Node is fine. If a finding turns out to be wrong, don't "fix" it: report why, with evidence.

## A. Must fix (page: `resources/views/chatbot/index.blade.php`)

1. **A failed Check crashes painting (critical; also in base). Test first.** A failed Check is stored as `{error: …}` with no `status`, so `c.reasons.map` throws in `fillCheck`. Proven effects:
   - at base and now: a later save of any value throws in `render()` before its POST, so **0 requests are sent and the edit isn't saved**
   - now only: search no longer hides rows; Retry for Check sends nothing and stays on `wait`; New ads and the missing-Check queue can fail to start

   Fix: treat a Check without a `status` as having no result (`!c?.status` in place of `!c`), show its error text, and offer `Check again` for it. Test: the error shows; a save on another row sends its POST; search hides rows; Retry sends its request; and New ads and the queue start.
2. **A failed Check must not block a later good one (do this with A1). Test first.** After a person's Check fails in the current load, take the page out of `mine`, so a good saved Check or the queue can fill it. A person's Check that's still running, or that succeeded, keeps its priority.
3. **A late Check leaves a dead text box, and what's typed there is lost (major). Test first.** `startEdit` sets `sig = null` so that the next render rebuilds the row. `paintCheck()` then overwrites that `null`. Only update the signature when `entry.sig !== null`. Test: open the image-link editor while Check says Calculating, let `checks` arrive, and press Escape. The cell must go back to normal, and a new edit must send its save. Do the same with Enter and with leaving the box (blur) without a change.
4. **With a Check filter on, a reload widens what Select all and paste include (major). Test first.** Today's rule becomes:
   - In `loadList`, before `checks.clear()`, remember each page's last known Check kind. While `checks` isn't `ok`, use it **only to filter**. Never show it as a value, and never use it to skip a Check.
   - A page with no known kind stays visible and counted, as now.
   - While a Check filter is on, Select all skips pages whose kind isn't known.
   - If rows enter or leave the list because of a late part or a reload, clear a selected **cell range** that would otherwise cover different pages. Keep the pages a person ticked themselves, exactly as base does when a filter changes.
   - Test the reviewer's case: A and F match and B to E don't. Reload, hold `checks`, use Select all, then paste into A–F. Only A and F may be selected, and only their 2 cells may change. Repeat with `checks` failing. Also test a first load with no known kinds.
5. **Parts that hang or are slow.** Changes to the spec's rule:
   - New ads starts once stats and checks have both had their first answer (good or failed) **or after 15 s**, whichever comes first. The slow part keeps loading. New ads still has only one request at a time, and starts once per load.
   - Stats and checks stop waiting in the browser after **120 s**. They then show `Unavailable` with Retry. A timeout is **never** retried automatically.
   - Automatic retry of stats or checks happens only if the failed answer came back **within 10 s**. After that, only a person's Retry starts it again, because PHP may still be working on the first request. This also covers a proxy's 502 or 504 after a long wait.
   - Give each New ads request a 60 s limit in the browser. A request that runs out counts as a failed answer under the existing rules, so each page is retried once, alone.
   - The missing-Check queue still needs a good `checks` and the end of New ads.
   - Test first with a fake clock: each rule, and a new load ending an old limit.
6. **Shorter waits for `pending` pages. Test first.** The waits become **1, 2, 4, 8 and 12 s** (27 s in all), still with 6 tries. Their sum must stay above the 25 s page lock. Put the numbers beside the lock constant's explanation, with a test that fails if their sum is 25 s or less. Also:
   - **Shuffle** pages within each visibility group (on screen, then in the filtered list, then the rest), in a fixed order per load, so that people who open the list together don't all ask for the same pages. On-screen pages stay first. Keep the rule that the most-asked pages go first **inside** a batch.
   - A `pending` page doesn't use up a try if the same answer finished at least one other page (`ok` or `not_ad`), because the server ran out of its 3 s instead of meeting a lock. Prove that it always ends.
   - The automatic retry of a failed page stays at 5 s.

## B. Also fix (small, same file)

7. **A good answer must look right.** If the list has rows, accept `stats` or `checks` only when the answer has at least one listed page as its own key (a `null` Check is valid). Anything else is a failed part, with Retry. A page missing from an otherwise good `stats` answer still shows `Unavailable`, and the stats Retry line must show. **Test first** with `{"message":"maintenance"}`.
8. **No automatic Checks after New ads gets a 401, 403 or 419.** A 429 also holds them until a person's New ads Retry has finished.
9. **A New ads answer is used only for the same job it was sent for** (compare the job object, not just the page name). Test Ad → Page → Ad during one request, and cover `want` and `drop`.
10. **A lost connection during a reload shows a notice** saying that the list couldn't be loaded and that the values on screen may be old. It must not replace a more useful message from the caller, and a late error from an older load shows nothing.
11. **Retry keeps focus in the parts box.** Keep a focusable line there ("Check: Calculating...") until the answer comes. Don't move focus to Search. While a new list is loading, Retry must not look usable and then do nothing: disable it, with text that says why.
12. **The Check cell:** say `Calculating...`, not "Checking…", for a page whose Check hasn't started yet. Repainting keeps the closed-by-Escape state and returns focus to the same control.
13. **The focus-out re-filter** waits until the pointer is released, so a click never lands on a different row or misses.
14. **Route URL:** build the extra URL from `route('chatbot.data')` plus `/extra`, so an old route cache can't turn the whole `/chatbot/pages` screen into a 500. Test that this URL equals `route('chatbot.data.extra')`.

## C. Server fixes (small)

15. **`PagesListTimer::part()`:** move the `array_count_values()` work inside `quiet()`, and run it only for `new_ads`. **Test first** with a non-text status: the answer must still come back.
16. **`newAdsPart()`:** a failure in `preload()` marks the requested pages `failed` instead of giving a 500, and nothing is calculated without its lock. Report only the class, as elsewhere. Test it **through the route**.
17. **`newAdsPages()`:** Laravel trims invisible characters from the ends of input, so a listed page whose name has them now always gets 422. Match both sides on `pageKey(Str::trim($name))`. If two listed pages then match, return 422 instead of guessing. Test it through the route.
18. **Missing proof:** add tests for `once()` in a rolled-back transaction, for a caller without a limit still treating a timeout as it does now, and for `{}` against `[]` in the first answer (compare raw JSON).

## D. Result and stories (required)

- **Correct the release steps, for release and revert.** The result says the worker restart isn't needed for this to work. That's wrong. New `ChatbotFields` calls `PageSettings::once()`, which old `PageSettings` doesn't have. A long-running process that holds one old class and loads the other new one throws `Call to undefined method`. In `RunChatbotContentCheck`, that error is caught for each page, so every content check can be skipped while the job counts as successful. So these are **required after all files are in place, both on release and on revert**:
  - rebuild the route cache if the site uses one, and run `view:clear`
  - reload PHP-FPM, subject to the owner's approval for that action (it isn't approved yet)
  - restart every queue worker and Horizon, using that site's own release procedure
  - restart the sequence senders and any long-running scheduler or other PHP process

  Name the short mix of old and new files during the swap as a remaining risk. Don't name commands for a live server that its procedure doesn't have; say what must be restarted.
- **Record these known limits:** the page list, `preload()` and the settings read in `adBased()` have no 10 s limit; a `seen:v3` entry can be built from a `page_id` as old as the request and last up to 120 s; `checks` has no lock, and reloads aborted in the browser keep running in PHP; `withBudget()` resets to DEFAULT and is checked only by the manual MySQL script; nested limits aren't restored.
- **Correct the claims:** 3.5 and 3.6 passed only against stubs, and the five-person numbers came from a separate copy of the request loop. List the one-line changes the review made that no test caught. Add tests for those that change something staff can see, and say why each other one doesn't: an older list's lost connection marking a newer load as failed; a replaced Check run still being used; an old load's queue still starting Checks; the queue including a person's page; the queue's once-per-load limit; the delayed start of an old load; two pumps in one run; a page called `constructor`; a late answer for a page made Page-based; and a page missing from `stats` keeping its old number.
- Update slice 337 in `qa/stories.md` to match. Save this amendment word for word as `docs/specs/337-amendment-1.md` (it has no names in it) and add an "Amendment 1" section to the result. Don't change the original spec.

## E. Measure again (after all the fixes)

Use the same made-up data, MySQL 8.0.42 on your own port, warm PHP processes and the speed rules. **Run the page's real `ListParts` and its real ordering**, not a copy.
- **One person:** 20 loads each for cold, expired and repeat, for the base, the first list and every value shown.
- **Five people together:** 20 loads each for cold **and** expired, for the same three. Also test five people with stats or checks held for 20 s.
- **Slow pages:** New ads calculations of 1.5 s and 4 s a page, for one person and for five.
- **A leftover 25 s lock** on two pages: both must recover without Retry.
- **Report:** average, maximum and the counts over 10/30/60 s (never a median); `pending` answers; pages that became `Unavailable` (the goal is 0); the most requests by one user in any 60 s, against the 240 limit, including five people on one login; the most requests and database connections at once; and pages calculated twice at the same time (the goal is 0).
- **Target:** with five people on a cold list, every value shows no later on average than at the base in the same runs. This is a local target, not a promise for production. If it isn't met, report the real numbers and the cause. Don't loosen a limit to reach it.
- Rerun `pages337.php limits` and the browser checks. Add three browser checks: a dialog and an image-link editor open while `checks` arrives; a failed Check followed by a save that must send its request; and Select all during a reload with a Check filter on.

## F. Before you report

- Run the new tests, `tests/Feature/PageSettings`, `PagesListTimerTest`, `ChatbotDataSpeedTest` and all of Chatblast **one file at a time**. Say which product commit they ran on. Don't run the full suite in one process; that's done separately.
- Stop and report if a fix needs something the spec forbids, or if a test can't show the failure first. Try each step at most twice. This is a large job: stop and report after about 5 hours of work.
- Never repeat, reword or reroute a denied action. Report it word for word.
- Clean up as before: stop your own processes, confirm your MySQL data folder before shutting down, leave no extra worktrees, and end with a clean tree and a push to `fix/337-pages-list-fast` only. Never use the MySQL on 3306.
- No `Co-Authored-By`, `Claude-Session` or "Generated with" lines in commits.
- Report the final commit, what changed for each numbered item, red and green results, all the numbers above, anything you didn't fix and why, blocks, mistakes, clean-up, and what isn't verified.
