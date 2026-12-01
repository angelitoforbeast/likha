# Result: spec 340, a deleted Condition row keeps every other answer on its own wire

**Status:** built and tested on Likha's code. Nothing is pushed, merged or released. The full test suite wasn't run (the spec says not to).
**Branch:** `fix/340-condition-wires`, from `01a273fd` (spec 338 release 1 with its review fixes). The final recheck of 338 was still running when this was built.
**Needs a decision:** rule 5 says to stop and report any server path that deletes rows. There is one (path 1 below). The editor can't cause it, so the editor fix doesn't depend on it, and no server code was changed. Someone needs to decide whether it becomes its own spec.

## How rows are matched

When the step's form opens, it makes a copy of the rows, and each row in that copy is its own object. Removing a row takes its object out of the list, adding a row puts in a new object, and typing changes the same object. `had` keeps the objects in the order shown on the card. On Done:

1. `editing.exit('row_N')` finds the object that was row N and looks up its place in the list now. It returns the new `row_N`, or `null` if that row was deleted. `no` stays `no`. Row text and position are never used to match.
2. Wires with a `null` exit are removed and named, using the row text that was on the card. That includes any wire on a number that had no row.
3. All the other wires of the step get their new numbers in one pass, and each new wire is worked out from its old number. Two rows never share a place in the list, so two wires can't end up on the same exit. The wires also keep their order in the list.
4. The rows and wires change before `changed()` is called, so they're one Undo step and one save.

`had` and `exit` belong to the open form (`editing`), not to the rows, the step or the flow. They can't be saved, sent, copied or duplicated, and they're gone when the form closes.

**If the flow is replaced while a Condition's form is open** (Undo can still be reached with the keyboard, and Discard's answer can come late), the form is for a step that is no longer in the flow. Done then closes the form and changes nothing. Before this fix, Done removed wires of the new flow in that case, and the first red run showed it. The changes in the form are lost, as they were before.

Only `editor.blade.php` changed. `chatbot-buttons.js` didn't, so an old copy of that script in a browser isn't a new problem. 338's row tracking and its warning are gone.

**A change in the message:** 338 named a removed Condition wire by step and target only, because the wire might not have been the deleted row's. Now it always is. So Conditions use the same message as other steps: `Removed wire: n2 "color is red" → n3`, then "Its exit is gone. Undo brings it back."

## Rules: before and after

`tests/Feature/Chatblast/ConditionWiresEditorTest.php` has 48 tests. They run the page's own script in node, and use the real save, publish, restore, discard and duplicate routes and the real engine. **On the code before the fix, 37 failed and 11 passed. Now all 48 pass.**

| Rule | Before the fix | Now |
|---|---|---|
| 1. Other rows keep their wires | 20 of 24 tests failed. For example, deleting "red" gave `blue n3, green n4`. The 4 that passed delete the last row or all rows, add and delete one new row, or have only `no` connected | 24 pass |
| 2. Only the deleted row's wire is removed, and it's named | 1 of 1 failed (9 cases inside it) | passes |
| 3. A new or copied row never gets another row's wire | 6 of 6 failed. **Checked first: after deleting the last row and adding "new", "new" got green's `n5`.** It also happened when the new row had the same text | 6 pass |
| 4. Cancel, Undo, Redo, save, versions, copies | 5 of 5 failed. In the Cancel test, Cancel itself was already right, and only the next edit was wrong | 5 pass |
| 5. The saved format | 5 of 6 passed (the 5 requests that must stay the same). The request after a deleted first row failed | 6 pass |
| 6. Wires that are already wrong aren't repaired | Passed. A test for a wire on a number with no row failed: a new row got that wire | 2 pass |
| 7. The warning is gone | failed | passes |
| The real engine | 2 of 2 failed. A customer saying "blue" got "The red answer", and "yellow" (new) got "The green answer" | 2 pass |
| Condition + Set field | passed (guard) | passes |

**The engine:** a flow saved by the editor's own request and published by the real route was run by the real `FlowEngine`. "blue" got only the blue answer, and "green" only the green one. The deleted "red" went to `no`, and the new "yellow" sent nothing.

**The 338 tests changed for rule 7:** 12_4 (renamed: it checks the new message and that the warning is gone), 12_4_b (it now deletes the last row, the only deleted row whose request doesn't change), 12_5 (it checks the whole message) and 12_8 (its flow now gives the same message twice). One expected result in `browser338.mjs` also changed. **That script wasn't run again**, because it uses port 8338, which belongs to another worker. `browser340.mjs` checks the same case.

## Every path that removes, adds, replaces or reorders rows, or uses `row_` exits

Line numbers are in this branch's final code. "E" is `resources/views/chatbot/editor.blade.php`.

| # | Path | Can it put a wire on the wrong row? |
|---|---|---|
| 1 | **Server:** `FlowGraph::cleanConfig` (`FlowGraph.php:177`), used by Save, Publish and Restore (`ChatbotFlowController.php:211`, `:233`, `:285`) | **Yes, but not from the editor. Not fixed.** A row that isn't an object, such as plain text, is dropped. The rows below it move up, but the wires don't. Checked with made-up data: rows red, plain text and green, with wires on rows 1 and 2, are saved as red and green, so **green gets the dropped row's wire**. Only a hand-made request or hand-edited data can do this, because the editor always makes objects. A wire on row 3 is refused ("has no port"), and an empty object keeps its place. Rows after the 20th are also cut, but nothing moves up, and a wire on a cut row is refused |
| 2 | **Dragging a wire while the rows change** (E:455 to 462: it uses the exit number from when the drag began) | **Yes, but it's rare. Not fixed.** A throwaway node check, using calls to the page's own script, showed both cases. After "red" was deleted, a drag began from "blue" and Undo was pressed before the drop, so the new wire went to **"red"**. In the other case, a drag began from "blue", Done deleted "red", and the new wire went to **"green"**. Someone would have to hold the pointer on an exit while using the keyboard. A late answer to Discard during a drag uses the same code, but I didn't test that. Real input in Chrome wasn't tried. The drag code is the same as at the starting point |
| 3 | `rowsEditor` (E:607 to 624): Remove and + Row. Rows can't be dragged, sorted, pasted or imported. Condition (E:653) | Yes, before. **Fixed** in Done |
| 4 | `rowsEditor` for Condition + Set field (E:681), messages (E:800), Set field (E:820) and Clear AI (E:838) | No. Their exits have ids or don't depend on rows. Condition + Set field is tested |
| 5 | Done (E:1097) | Yes, before. **Fixed.** For **other** step types, if the flow was replaced while the form was open, Done can still remove wires of the new flow, as before. It doesn't put them on wrong rows. Not fixed |
| 6 | Cancel, ✕ and Escape (`closeForm`); opening a form (a new copy each time) | No |
| 7 | Duplicate a step (E:1113): it copies the saved rows and no wires. Delete a step: its wires go too. Add a step: it has no wires | No |
| 8 | Undo and Redo (`jump`, E:1138): the whole flow. Discard, Restore and first load (`replaceGraph`, E:1195): the server's whole flow | No, except path 2, and path 5 for other steps |
| 9 | Autosave, Save draft, Publish, and Overwrite after a conflict: the whole flow is sent | No, except path 1 |
| 10 | `ports` (E:232), `portLabel` (E:246), the dots, and Arrange (E:524: it only sorts the layout) | No, they only read |
| 11 | Server: `FlowGraph::ports` (`:59`), and duplicating a flow (`ChatbotFlowController.php:110`: it copies both graphs as they are) | No |
| 12 | Engine: `condition` and `firstMatch` (`FlowEngine.php:226`, `:246`), wires (`:48`) and events (`:86`). The Test tab (`ChatbotTabsController.php:215`, `:250`) uses the same engine | No, they only read. A wait never starts at a Condition, so a paused run never resumes from a `row_` exit |
| 13 | Records: "Condition n2 → row 2" (`ChatbotEvents.php:94`) | It doesn't change wires. But row numbers in old records are from the version that ran then, so after a delete, "row 2" may be another row |
| 14 | Results (`ChatbotResults`, `ChatbotTags`), the Page check (`ChatbotPageCheck`), Problems (`ProblemsPanel.php:593`, only the `failed` exit), sequences (`ChatbotSequences.php:635`, only targets) and `BotcakeSendQueue.php:415` (only step types) | No, they don't use `row_` exits |
| 15 | Template codes (`GatewayPageValuesController.php:140`) and page import (`PageTransfers.php:259`) | No. They only choose a flow, and never write its graph |
| 16 | Commands, jobs, migrations and scripts | None writes a flow's graph. The migration of 2026-10-24 only sets `published_at` |

## Saved requests

- **Byte for byte the same** (5 tests that also passed on the code before the fix): Done without a change and then another wire moved; Cancel after a delete and then another wire moved; a changed text; an added row; and a deleted last row. In these tests, the wires are in an unusual order.
- Opening a flow, or pressing Done without a change, sends nothing.
- **In Chrome**, `browser340.mjs --requests` recorded 6 requests with the editor of `01a273fd`, and then with this one. Everything else was this branch's code. The first 5 (the same 5 changes as above) had the same bytes (compared by SHA-256). Only the 6th, a deleted first row, was different, as it should be.
- After a deleted first row and a new row, only the rows and exit numbers differ. The test checks every key in the request: rows have only `variable`, `rule` and `value`, and wires have only `from`, `port` and `to`. Nothing used for tracking is sent.

## Chrome

`tests/perf/browser340.mjs` runs the real editor in the installed headless Chrome, with a local server (port 8340), a throwaway SQLite database and made-up flows. **All 31 checks passed on the final editor code**, at 1400 × 1000 and 390 × 844. At both sizes, the mouse and the keyboard (Enter, Tab, Ctrl+Z, Ctrl+Y) were used. Touch was used on the phone size. Each wire is checked in the saved flow and where it's drawn (from the row's own dot to its step), and again after a reload, for the main edits. It also covers Cancel, ✕ and Escape; Undo reached with Shift+Tab while the form was open, then Done; Publish, Discard and Restore; and a duplicated step. All hosts except 127.0.0.1 are blocked. The only outside host the page asked for was the Tailwind CDN. A small stand-in style answered that request locally, so colors and spacing are only close to the real site. There were no script errors. All six screenshots were saved by the final run. I looked at all six.

| Screenshot | What it shows (made-up flows) |
|---|---|
| `340-1-form.png` | The form before a delete |
| `340-2-first-row-deleted.png` | "red" deleted: "blue" and "green" still go to their own answers, and only the wire to n3 is removed and named |
| `340-3-new-row-no-wire.png` | "green" deleted and "yellow" added: "yellow" has no wire |
| `340-4-phone-form.png`, `340-5-phone-first-row-deleted.png`, `340-6-phone-new-row-no-wire.png` | The same at 390 × 844 |

## Each part removed, one at a time

Each of these was a one-line change on `f5279cc0`, which has the final editor code. The 48 tests ran, and then the editor was put back. After the last one, it was compared and was the same as the commit. **The tests caught all 14.**

| Change | Tests that failed |
|---|---|
| Rows matched by position, with no tracking | 34 |
| Rows matched by their text | 7 |
| An exit matched by the start of its number (`row_12` read as `row_1`) | 1 (the 20-row test) |
| Wires don't get their new numbers | 27 |
| Keep every exit number that still exists | 35 |
| `no` isn't kept | 39 |
| No check that the step is still in the flow | 1 (S-340.4.4) |
| A moved wire gets an extra value that is saved | 8 |
| An extra key on each row that is saved | 8 |
| Wires are sent in another order | 6 |
| The wires change after the Undo step is made | 5 |
| The removed wire is named with the new rows | 1 (S-340.2.1) |
| The removed wire isn't listed | 1 (S-340.2.1) |
| The old warning is back | 2 |

I ran 15 changes in total. One isn't in the table, because it passed all 48 tests. It was my first try at mixing up exit numbers, and it did nothing: `find` still picked the exact match first. The `row_12` change replaced it.

## Other test files

The 42 flow, condition, engine and editor test files ran one at a time on the final code (Herd PHP 8.4, `-d memory_limit=2G`, PHPUnit directly). **All 42 exited with 0: of 541 tests, 540 passed and 1 was skipped.** The skipped one only runs on MySQL: `SequenceReRunTest::test_14_mysql_only_a_job_started_in_the_same_second_as_its_claim_runs`. It has nothing to do with this change, and MySQL was not allowed here. Nine files had only PHPUnit deprecation notices. Node was found, so no editor test was skipped. The first run, before the Done line was put back, had 1 failing file (see the mistakes below).

## Finding flows that may already be wrong (described only, not run or built)

**What to compare:** `chatbot_flow_versions` has a snapshot of each Publish (the last 50 per flow). For each flow, compare each pair of versions next to each other, in `id` order. Then compare the newest version with the live graph and the draft. This can be done by a one-time read-only script that someone approves first. It wouldn't be a command, schedule or migration.

1. **Limits for each run:** a first and last flow id, both required, at most 50 flows. Use one read-only connection, with `SET SESSION TRANSACTION READ ONLY` and `SET SESSION MAX_EXECUTION_TIME = 15000` (on MariaDB, `max_statement_time = 15`). Stop the whole run after 2 minutes and print the last finished flow id, so the next run can start there. If one query reaches its limit, stop. Don't retry.
2. **Queries:** plain `SELECT`s only, with no temporary tables:
   - `SELECT id, name FROM chatbot_flows WHERE id BETWEEN ? AND ? ORDER BY id LIMIT 50`
   - `SELECT id, created_at, graph FROM chatbot_flow_versions WHERE flow_id = ? AND id > ? ORDER BY id LIMIT 10`, in small pages (it uses the `(flow_id, id)` index)
   - `SELECT graph, draft_graph, updated_at FROM chatbot_flows WHERE id = ?`
3. **Compare in memory:** look at each `condition` step with the same step id in both versions. Compare whole rows (variable, rule and value together). Use hashes that are kept only in memory. List a possible case when at least one row is gone, the remaining rows are in the same order, and either:
   - **a moved row:** a row that was number *a* is now number *b* (lower), the exit `row_b` still has the same target as before, and that target isn't the row's old target. This also covers a row that had no wire before and now has one; or
   - **a new row:** a row that wasn't in the older version has the number and target of a row that is gone.
4. Then check whether that row still has that target in the newest version, the live graph and the draft, because it may have been fixed since.
5. **Output:** only the flow id and name, the step id, both version times, the old and new row positions, the old and new targets, and whether it's still that way now. It never prints row text, hashes, notes, people's names or customer data. If the same row appears twice in a step, mark that case "unclear".

Each case needs a person to open the flow and check it. Nothing should be changed automatically.

**What it can't find:**
- Deletes in drafts that were never published, flows that were never published, and deletes before the oldest saved version. Versions began on 2026-10-24, and only the last 50 are kept.
- A delete in the same Publish as a changed text, reordered rows or another edit that hides the match. Several deletes between two versions can look like one, or like none if rows were added too. If a delete and a later wire change were published together, it can't separate them.
- A wrong wire in a duplicated flow, because the copy starts with no versions. Also a deleted row where every moved row had the same target as before.
- Steps that were deleted or got a new id.

**What could be a false alarm:**
- Staff who deleted a row and chose the new targets on purpose, or changed the wires on purpose before the delete.
- Texts changed on several rows, then the last row deleted. That looks the same as deleting an earlier row.
- Targets that were changed and happen to match the old pattern, a row deleted and typed again on purpose, or a step number used again for another Condition.
- A wrong wire that was later fixed is still listed unless step 4 shows it's different now.

## Incepxion (only read: `likha-incx-rel-b9`, `e8d6ab00`)

**Incepxion has the same bug.** Its editor uses the same exit numbers (`:214`), the same `rowsEditor` (`:558`), the same Condition form (`:596`) and the same Done (`:984` to `:990`). `FlowGraph`'s Condition code, `firstMatch` and the rest of the engine's Condition code are the same. `ChatbotFlowController` is also the same, so path 1 is there too. `tests/js/flow-editor.cjs` is the same as at this branch's starting point. `FlowGraph` and `FlowEngine` differ only in Encode order waiting (spec 315) and order variables.

**A separate build from its own live code needs:**
- `had` and `editing.exit` in the Condition form. In Done: the check that the step is still in the flow, `keep`, and the wires' new numbers. Also the `cancel()` helper in `flow-editor.cjs`, and the tests.
- **Spec 338 release 1 isn't on Incepxion:** there's no message box, `droppedWires` or `unpick()`. So it can't name the removed wire (rule 2) unless 338 release 1 goes first, which is what I'd suggest. If 340 goes first there, the wires would be right but nothing would be named, so S-340.2.1 and the checks of the message must be left out. The line that clears the selected wire would also be missing, so a selected wire could become another one after Done, as it can now.
- There's no 338 warning to remove, and no 338 tests to change.
- Run the Incepxion tests and Chrome checks on that code. Nothing was built or tested there.

## Release and going back

- **Release order:** 338 release 1 first, or both together, because this branch starts from it. If the 338 recheck changes the editor again, rebase this branch and run the tests again.
- There's no table, migration, setting, package or queue worker change. It's one page template, so normal deploy steps clear the cached views.
- **A tab that's already open keeps the old code until it's reloaded.** A row deleted in it can still leave wrong wires. Ask staff to reload the editor after the release and before deleting Condition rows.
- **Going back:** put the old `editor.blade.php` back (338's warning comes back too) and clear the cached views. Flows saved with the fix stay right, because the saved format is the same. Row deletes after going back will have the bug again. Going back doesn't change any flow.
- **The release doesn't fix flows that are already wrong.** Use the check above, then fix the flows by hand.

## Denials, mistakes and clean-up

- **No permission check, classifier or hook denied anything.** One command wasn't run because it was too long for Windows: "Claude Code did not run this command: together with what Claude Code puts around it, it is too long to hand to the shell on Windows. A shorter command may fit." That is a length limit, not a denial. I wrote the same files with the file tools.
- **My mistakes:** Python isn't installed here, so one small test edit didn't happen the first time. Three tests first failed because of a mistake in my test: they tried to read a save request when there was nothing to save. I fixed that before the red run above. My first version of Done also changed a line that `ChatbotButtonPortsEditorTest` checks, and that test caught it. I put the line back and moved the renumbering to its own line. My first try at mixing up exit numbers did nothing, so I replaced it (see above). The first watch on the removals also ended too early, because its pattern matched a test name. I checked the real state, and changed or committed nothing in the editor until the run ended. While the checks ran, the session's working folder changed to another worker's (`image-host-wt008`). I used full paths to my own folder and changed nothing in that one.
- **Clean-up:** the Chrome checks delete their own server, database and browser profile (`storage/framework/testing/340`) and stop only the processes they started. Ports 8340 and 9340 were free afterwards. My scripts, logs and temporary files in `scratchpad\w340\` were deleted by full path. PHP's and Chrome's temporary folders (`TEMP` and `TMP`) were set to a folder inside it. I made nothing else outside this worktree. The worktree stays for the review. I only read the folders of other workers and of Incepxion.

## Not verified

- The full test suite, Incepxion, any server, live site or real flow, and the real Tailwind style. No live flow has been checked for wrong wires.
- `browser338.mjs` with its changed result.
- Browsers other than the installed Chrome, real phones, screen readers, and two people editing the same flow at the same time.
