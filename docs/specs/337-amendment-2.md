# Amendment 337-2: the last fixes after the recheck

The recheck covered `a1f0679aab9e02141704501cf2603cd4f1ccbbf1`. This is a short, closed list. Fix only these items, don't refactor, and don't add features. Spec 337 and Amendment 1 still hold unless this text changes them. `prints()` stays unchanged, S-337.5 stays stopped, and nothing is released.

For each item marked **test first**, show the test red on `a1f0679a`. Run the real code: the whole page script for the page, and the real classes for the server. If a finding isn't real, report why with evidence instead of changing the code.

## Must fix

1. **Server, C6. Test first.** `PagesNewAds::of()`: if `preload()` takes 3 s or more, no page starts. Six tries finished 0 pages and repeated the slow read 6 times. Always let the first page in a request start:
   `$this->clock() - $start >= self::START_SECONDS && $out !== [] ? pending : page`
   - Keep the clock call first, because the manual `limits` script counts clock calls.
   - Test with a 3 s `preload()` and two pages: the first gets an answer and the second is `pending`. Also test repeated requests with a slow `preload()`: unless a page is locked or failed, each request finishes at least one page.
   - Update the class comment, the C16 row and the rulings: this is an exception to "starts no new page after 3 s".
2. **Server test, C7.** The "no lock is taken" check in the C16 test can't fail, because the store changes a copy of `$locks`. Capture it by reference. Show that the corrected test fails if the code carries on after the error and takes a lock.
3. **Page, N1 (major). Test first.** If a list arrives while someone is typing in an image-link box, before its autosave, the focused box's `blur` starts a second `render()` inside the first. The first one throws `NotFoundError`, and the parts never start: Check and New ads stay on `Calculating...` with no Retry. Schedule the start of the parts (the `requestAnimationFrame(…)` line) **before** `render()`, so an error there can't stop them. It must still run after the frame and keep its check of the load number. Test: paste → Save → pencil → type a link → the list arrives. The edit's POST, `stats` and `checks` are all sent, and Check, New ads and the automatic Checks finish. Also check whether anything else after `render()` in `loadList` (such as `paintParts` or `firstPages.clear()`) must still happen when `render()` throws, and protect it the same way. Don't change how the nested render itself works. Add this case to the browser checks in **real Chrome**, and record what happens there.
4. **Page, N2 and N3. Test first.** Give each automatic Check queue its own number. Before each automatic Check, require the same load, the newest queue, no hold, and that the page is in neither `mine` nor `checking`. When a hold starts, set `run.queued = false`, so a released 429 hold can start one new queue. Test: an automatic Check never replaces a person's good result. After a New ads 401, 403, 419 or 429 during a running queue, no new automatic Check starts. A good Retry after a 429 starts them again, and each page is checked at most once. The other three stay held.
5. **Page, N4. Test first.** `drop()`: when no New ads page is waiting or failed, clear the `again` marker. If a `retry` hold has no pages left, release it and call the queue. Then repaint New ads. Test: after a failed page is made Page-based, the Retry line goes away, and after a 429 the missing Checks start. In `lost()`, also mark Ad-based rows with no `ad_new` as failed. Test: a page made Ad-based during a reload that then fails shows `Unavailable` with a working Retry.
6. **Page, N5. Test first.** When a repaint removes a focused control and the same control can't take focus, focus the toggle, then the cell. Keep the popup open if it was open only because of that focus, so `Check again` keeps its focus. **Make the test setup stricter:** an element inside a hidden, inert or `display:none` parent can't take focus, including the closed popup. Check that the old B11 and B12 tests still pass, and add this case to the browser checks in real Chrome.

## Also fix (small)

7. **Page, N6. Test first.** After a touch `pointerup`, re-filter after the click, or after 350 ms if there's no click. Also release the wait on `dragend`, and on a `pointermove` with no button pressed. Model a delayed touch click in the test setup.
8. **Page, N7 and N8. Test first.** Use the list answer only if `rows` and `columns` are arrays. Check that inside the `try`, before any state changes. Anything else goes down the normal failure path, and Retry is enabled again. An answer that arrives but can't be read says "The list could not be loaded", not "no connection"; keep "no connection" for network errors. Test that a save after a wrong answer still sends its POST.
9. **Page, N9.** When a selected cell range is cleared because the rows changed, show "Selection cleared because the list changed." in the same place as other notices, without replacing a more useful one. Test it.

## Result and stories

10. **Release and revert steps.** Keep the order, and add these points. Don't write server commands:
    - **Approvals first:** before any file changes, have the owner's yes for the release and the PHP-FPM reload, and for the revert conditions and their reload.
    - **Never** clear Redis or run `cache:clear` or `optimize:clear`. `optimize:clear` can't replace `view:clear`.
    - **Never** force-stop a sender, pool, worker or job. Let current work finish. Don't start a second copy beside a process that's still stopping, and don't change the number of sequence senders.
    - **Check first, read-only, on each site, using that site's own names:** the exact live, release and rollback commits, and any release since then (if there is one, use a reviewed revert); every PHP process with its start time, how it restarts, its stop time and its number of copies (including the `default` worker, reply, send and AI pools, encode workers, Horizon, sequence senders and scheduler); running content checks, sends, waybill printing and encoding; PHP-FPM's time limit for current requests, OPcache settings and free processes; whether the file swap is atomic, whether routes are cached, and whether Composer's class map is authoritative (if so, the new classes need it rebuilt); and the proxy timeout, free database connections, and any rule that could block `/chatbot/data/extra`.
    - **Check afterwards:** every listed process started after the swap, with the right number of copies. List any long job that's still running, and check it again later. Sender heartbeats are live and Horizon is running. Since the swap, the log has no `Call to undefined method` or class-not-found errors, **including the class-only New ads report**, because a 200 answer doesn't rule them out. Open the list once and check that all three parts finish. After a revert, check that the full list opens.
    - **Update the list of commits to revert.**
11. **Record these limits:**
    - The list request has no time limit.
    - N1's nested `NotFoundError` is still there, as at base.
    - On touch, the 350 ms wait could be too short if the click comes later.
    - The speed numbers leave out Laravel startup, middleware, the web server and the network. New code needs more steps one after another, so roughly 160 to 225 ms of overhead for each extra step could cancel the five-person cold result, and 150 to 205 ms the expired one. **A faster total time on production isn't shown.**
    - The 20 loads are 4 runs of 5 people. Everyone starts at the same time, with 6 rows on screen, and the cache and locks are files.
    - The slow runs only sleep. They don't load the database or test a slow `preload()`.
    - The leftover-lock run doesn't test the 2 s margin, because the lock was set before the page opened.
12. Update the S-337.7 stories. Save this text word for word as `docs/specs/337-amendment-2.md`, and add an "Amendment 2" section to the result. Don't change the spec or Amendment 1.

## Check and measure

- Run the new tests, all of `tests/Feature/PageSettings` and all of Chatblast **one file at a time**, on the final product commit. Make a one-line change that removes each fix (items 1 to 9), and show that a test catches it. Restore the file yourself after each change, and don't run that script under a time limit that can stop it partway. Before every commit, check that `git status` shows only what you mean to commit.
- Rerun the browser checks, including the new ones, and `pages337.php limits`.
- **Measure, briefly.** Use the same data, MySQL 8.0.42 on your own port, and base and new taking turns: 20 loads each for one person cold, five people cold and five people expired. **Also measure one slow `preload()` case:** add 3.5 s to each uncached `preload()` in a New ads request, for one person (2 loads) and five people (2 runs). Report finished and `Unavailable` pages, requests, and the most requests per user in any 60 s. This case can be slow. The goals are that every page finishes, no page is calculated twice at once, and no user goes over 240 requests in a minute. Report average, maximum and the counts over 10/30/60 s, never a median. If the slow-preload case misses a goal, report it and don't work around it.
- Before any timing run, check that the last line of `C:\Users\Forbeast\AppData\Local\Temp\claude\2e760ef270dbe960\a4a4c79e-cc36-40fa-9909-6277e4ca57f2\scratchpad\suite-incx-337b.txt` starts with `exit=`. Full suites are running in `likha-rel-b9` and then `likha-incx-rel-b9`. Don't touch those folders, and don't wait by polling in a loop: do the fixes first.

## Report

- This is a medium job. Try each step at most twice, and stop and report after about 3 hours of work. If an item needs something spec 337 doesn't allow, stop on that item.
- Never repeat, reword or reroute a denied action. Report it word for word.
- Clean up as before, with a clean tree and a push to `fix/337-pages-list-fast` only. Never use the MySQL on 3306, and never touch a server. Commits must have no `Co-Authored-By`, `Claude-Session` or "Generated with" lines.
- Report the final commit, each item with its red and green results, the results of removing each fix, the browser results (what real Chrome did for items 3 and 6), all the numbers, blocks, mistakes, clean-up, and what isn't verified.
