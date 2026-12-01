# Result: spec 338, release 1 only (show)

**Status:** release 1 is built and tested on Likha's code. Nothing is pushed, merged or released. The reviewer still has to run the full test suite.
**Not built:** 2a and 2b. No code or tests for them exist. **A button with Wait off still has no exit, and every tap works as it did before.** R2 is only partly done (the buttons show, but have no exits), R3 is only done for the editor's removed-wire message, and R4 to R8 aren't started.
**Branch:** `feat/338-buttons-without-wait`, from `1c935051`. Release 1 starts after the plan commit `c43c8e48`.

## What staff see

| | Before | After release 1 |
|---|---|---|
| Add a button or quick reply, or change a link to a postback | Wait turned on by itself, with a note | Wait doesn't change, and the note is gone. The existing limits are the same |
| Card with Wait off | Only `continue`. Buttons weren't on the card | `continue`, then every button, quick reply and link in form order, as left-aligned labels with their kind and no dot. If something can be tapped, a line says: "A tap answers a question the page's main flow is waiting on, or starts that flow." |
| Card with Wait on | `reply`, the button exits and `skipped`. No links | The same exits in the same order. Links show as labels in form order |
| Empty title | "(no title)" on Wait-on exits. A title with only spaces looked blank | "(no title)" for both, with Wait on or off |
| Form, Wait off | Nothing once Wait was turned off again | "Wait is off: the flow goes on right away. A tap answers a question the page's main flow is waiting on, or starts that flow. It's the same in a sequence." With quick replies, it also says: "Quick replies can disappear when the next message arrives. If this step goes on right away, use buttons so the customer can still tap them." |
| Form, Wait on | No note | "In a sequence, this step doesn't wait: a tap goes to the page's main flow, not to this step's exits." |
| Done removes a wire | No message | For every type of step, for example: `Removed wire: n2 "Order na" → n4`, using the title that was on the card. It stays through the autosave until the wire is back, Dismiss is pressed, or the draft is discarded or restored. Undo brings the wire back, and Redo shows the message again |

A wire can't start from a button label, or be dropped on one. The rest of the card still accepts a wire. Dragging a label moves the card, and clicking or tapping it opens the step.

## What changed

- `resources/views/chatbot/editor.blade.php`: the card rows, notes, removed-wire message, drop check and styles. Wait no longer turns on by itself.
- `public/js/chatbot-buttons.js`: `cardRows` (the order of exits and labels) and `droppedWires`. `tapPorts` now treats a title of only spaces as empty. `needsWait` is still there, but only decides whether to show the notes.
- **No other product file changed.** `ports()` and the saved flow format are the same. Nothing changed in `FlowGraph`, `FlowEngine`, sending, taps or Publish. Wire positions use the existing code, which measures each card after it's drawn, so the taller cards work.
- Test tools (not product code): `tests/perf/Seed338Test.php`, `serve338.php` and `browser338.mjs`. The seeder isn't in a test suite, and only runs on its own new, empty SQLite file.

## Tests

### New tests: red, then green

Final test file, old product files: **16 tests, 13 failed, 3 passed** (the guards). With the change: **16 passed, 111 assertions, none skipped**. After that red run, the test helper changed in one way (how it looks for Node, explained under "Mistakes"). No test or expected result changed. They run the real page's script and the real `chatbot-buttons.js` in node, with a small stand-in for the browser's page.

| Case | Red result on the old code | Green |
|---|---|---|
| S-338.1.1 | Adding a button turned Wait on | passed |
| S-338.1.2 | Guard: passed | passed |
| S-338.1.3 | The form said "Wait turned on" | passed |
| S-338.1.4 | Changing Link to Postback turned Wait on | passed |
| S-338.2.1 | Only `continue`; no labels and no line about taps | passed |
| extra 2_1_b | 0 of the 3 labels were there to try | passed |
| extra 2_1_c | None of the notes showed | passed |
| extra 2_1_d | A duplicated step had no labels | passed |
| S-338.2.3 | No label for the link | passed |
| S-338.2.4 | No "(no title)" labels | passed |
| S-338.3.3 | Done didn't say which wires it removed | passed |
| extra 3_3_b | There was no list of removed wires | passed |
| S-338.3.4 | Done didn't name the deleted button's wire | passed |
| extra 3_4_b | Guard: passed | passed |
| S-338.3.5 | Guard: passed | passed |
| S-338.3.6 | There was no message before or after the autosave | passed |

**Breaking the new code on purpose.** Each break made its test fail, and the file was restored byte for byte:

| Break | Failed test |
|---|---|
| Turning Wait off deletes quick replies | S-338.1.2 |
| Opening the editor saves | extra 3_4_b |
| Done keeps only the first exit | extra 3_4_b |
| Done isn't an undo step | S-338.3.5 |
| A wire can be dropped on a label | extra 2_1_b (its red run stopped before this check) |

Final code: all 5 breaks failed their tests again, after `TAP_NOTE` was moved. The restored file was the same as the commit.

### Existing tests

**One existing test changed.** The plan listed two.

`ChatbotButtonsEditorTest`, for R1:
- Old name: `test_S_229_4_5_a_postback_or_quick_reply_turns_wait_on_and_a_link_alone_does_not`. New name: `test_S_229_4_5_a_postback_or_quick_reply_shows_the_tap_note_and_never_turns_wait_on`. The old name would have been wrong.
- Old: the page **contains** `Wait turned on: a tap is a reply.` and `continue wire is removed`.
- New: the page **doesn't contain** either, and contains `Wait is off: the flow goes on right away.`
- Not changed: the three `needsWait` results, and the check that the page uses `ChatbotButtons.needsWait(c.items)`.

`ChatbotButtonPortsEditorTest::test_S_237_1_4_editor…` **didn't need to change.** The line that it checks is still there, so its expected result is the same: `graph.edges = graph.edges.filter(e => e.from !== editing.n.id || keep.includes(e.port));`.

Related test files, run one at a time on the final code: **44 files passed and none failed: 491 tests, 490 passed and 1 skipped.** The skipped test is `SequenceReRunTest::test_14_mysql_only…`. It only runs on MySQL, and its file hasn't changed. The run covers this slice, all the button and tap files, the flow editor, graph, publish, wait, Upload, Webhook and encode builder files, and every Chatblast file with "Sequence" in its name. PHPUnit's deprecation notices didn't fail any file. I didn't check whether the old code gives the same notices.

## Browser check

Final code: **32 checks passed and 0 failed.** The screenshots are from this run.

I used the installed Chrome (headless), a local server on 127.0.0.1:8338, a throwaway SQLite database and made-up flows. Every other host was blocked. The page asked for only one, the Tailwind CDN, and the check answered it locally. The check uses real mouse, touch and keyboard events, except for the button Type list, where it sets the value and sends a change event. It reads saved flows from SQLite.

- **No changes, no saves:** for all four flows, including one saved before buttons had ids, I opened the flow, then closed a step with Cancel and again with Done. Nothing was sent, the database row was byte for byte the same, and leaving the page showed no warning.
- **Wait off:** I added a button, a link, a button without a title, and a quick reply in a second message. Wait stayed off. After saving and reloading, every label was still there in the same order. The notes and the Botcake warning showed.
- **Connections:** I tried to drag from and drop on every label with the mouse (and on the line about taps), and on 4 labels by touch. The saved wires didn't change. Enter on a card only opens the step. There's no way to make a wire with the keyboard.
- **Wires:** I changed Wait in both directions with connected wires. Every removed wire was named, also after the autosave. The Undo button, Ctrl+Z and Ctrl+Y worked.
- **Many buttons:** 3 buttons (one with 20 wide letters, one with emoji and one without a title), a link and 13 quick replies, in three messages. All 17 labels fit, and no label was cut. Wires lined up at zoom 0.54 to 1.36. I also checked Arrange, Fit, the map, moving cards, selecting a wire, connecting to a card, Duplicate, Publish, Discard and Restore from History.
- **390 × 844 with touch:** nothing scrolled sideways. The labels, notes and removed-wire message fit, and the message was on screen right after Done. Dismiss and Undo worked.

### Screenshots

All of them show made-up data, and only the page. I looked at each one.

| File | What it shows |
|---|---|
| `338-1-form-wait-off.png` | The form after adding a quick reply: Wait is off, with both notes and the Botcake warning |
| `338-2-card-wait-off.png` | After a reload: `continue` has a dot, and the 4 labels don't. The line about taps is below them |
| `338-3-removed-wires.png` | Wait turned off: four removed wires are named, with "Draft saved" also showing. The links are gone from the canvas and the button labels remain |
| `338-4-many-buttons.png` | Left: Wait off, with 17 labels and the long title on two lines. Right: Wait on, with exits, a link label, and the long exit title shortened with "…" |
| `338-5-phone-card.png` | At phone size: the card with 17 labels and the line about taps, inside the canvas |
| `338-6-phone-form.png` | At phone size: the form with both notes |
| `338-7-phone-removed-wire.png` | At phone size: the removed `continue` wire, right after Done, with the Wait-on card below it |

**The styles aren't exactly the same as on the real site.** The real site loads Tailwind from its CDN. Tailwind isn't installed here, so I used a small stand-in. Colors, spacing, fonts and how toolbars wrap may differ. The canvas, cards, labels and message position use the page's real styles. In the form screenshots, some of the app's header is visible behind the form.

## The reviewer's six points

1. **Adding never turns Wait on: true.** The limits haven't changed. **There's an existing problem in the base too:** after typing a title, the first click on `+ Button` or `+ Quick reply` can be lost, because leaving the field redraws the buttons. A second click works. I ran the same browser steps on the old product files, and they failed at the same click, on `+ Button`. I didn't test `+ Quick reply` the same way, but it's redrawn by the same code. The point says these buttons must work exactly as they do now, so **I didn't fix this**. It does affect the owner's rule that staff can always add a button, so it needs its own decision.
2. **Everything is always on the card: true**, with one limit. A very wide title on a **Wait-on exit** is still shortened with "…", as before. The complete title is in the form. Labels without exits wrap instead.
3. **Nothing can be connected that doesn't work: true for Wait off.** **It isn't fully true for Wait on in a sequence.** Those exits can still be connected, as before, but a tap there goes to the main flow. The form now says so, but the card doesn't: it can't tell whether the flow is in a sequence, and finding out would need another product file. The notes describe what happens when the bot runs. If the page is Off or the bot is paused, a tap starts nothing. Also, the existing "Postback (a tap is a reply)" option and the Publish message about taps starting from Start haven't changed. With Wait off, that Publish message leaves out that a tap may answer a waiting question. Fixing that needs `FlowGraph`, which had to stay the same.
4. **No silent loss: true for Done.** It covers every type of step. Undo has 100 steps and is lost on a reload, as before. Drawing a new wire from a connected exit still replaces its old wire without a message, as before: that isn't Done. A wire whose exit no longer exists is still removed by Done, and is now named. Old flows save the same, but cards with buttons and Wait off are taller, so **they may overlap steps placed close below them**. Staff can move them or use Arrange. Nothing moves by itself.
5. **The Botcake warning still shows: true**, in the browser check and the existing tests.
6. **Layout: checked**, as listed above. Copying a whole flow runs server code that hasn't changed, and I didn't check it in the browser. Copied flows use the same card code.

## Choices I made

- **Card text:** the plan's `tap = normal message` could mean several things. The card now says what happens in one line, below labels that show only their title and kind. The reviewer asked for truthful text, so I used that instead. If the main flow is waiting, a tap answers that question, otherwise it starts the main flow. That's also what happens to a tap from a sequence.
- **Dropping on a label:** nothing connects, as the point says. Otherwise it could look as if the button itself had been connected. The trade-off is that staff must drop the wire on another part of the card.
- **Helper name:** `cardRows` replaces the plan's `tapRows`, because it also gives the order of the real exits.
- **More removals are named:** the message also covers steps other than Send message, because they use the same Done button.
- **`TAP_NOTE` is next to the code that draws cards:** in its first place, it conflicted with Incepxion.

**Plan corrections for release 1:**
- The second test (S-237.1.4) didn't need to change.
- `tap = normal message` wasn't clear enough.
- The plan didn't say what the form shows when Wait is on in a sequence.

## Incepxion (compared only, not built)

Read-only at `e8d6ab00`. Its folder is unchanged.

- **`chatbot-buttons.js`, the layout, the test harness and `ChatbotButtonsEditorTest.php` are the same** as on Likha before this change.
- **`editor.blade.php`:** the differences are at base lines 189, 218-219, 243-244, 962-965, 967-978 and 987. They're the encode step's labels, ports, text and form, and one Webhook note. The closest changed lines are the card rows (after 273), and Done (after 999 and 1001).
- **Conflicts:** a `git merge-file` check, with its output in a temporary folder, had **none in either product file**. The editor merge adds exactly Likha's lines, and none of Likha's `encodeWait`, `wait_result` or `timeout`. The first version had one conflict: `TAP_NOTE` was right below the different `PORT_LABEL` line (189). That's why I moved it.
- **A cherry-pick will conflict in `qa/stories.md`.** Slice 338 is at the end of that file, and the two sites' slices are different. Add slice 338 and the S-229.4.5 change by hand. The other files are new, or are the same there.
- **Cherry-pick the release 1 commits only,** in order, starting with the red tests. Read the whole diff, and check for the three encode terms above. This check doesn't prove a full cherry-pick, or that Incepxion works.
- **Test there,** on its own vendor: the red tests on its code before the change, then all 16 tests with **none skipped**. Also run the button, tap, editor, draft/publish, Upload and Webhook tests, plus its own encode builder tests. Then run the browser check on its page. Look especially at the encode step's `next` and `failed` exits, the Arrange order, wires on taller cards, and the removed-wire message for an encode step. `EncodeWaitBuilderTest` covers code that only Likha has, so don't copy it.

## Merge danger

- **Low.** Two editor files changed, and nothing in saved data, the server, sending or taps. There's no migration, setting, queue or worker restart.
- **Deploy:** follow the normal steps, including clearing compiled views. The script's address includes a hash of its contents. An editor that's already open keeps its old code until it's reloaded: it can still turn Wait on, and Done won't name removed wires. Ask staff to reload it first. **Don't mix the old and new files:** the new page needs `cardRows` and `droppedWires`. If it's loaded with the old script, the cards won't draw and Done won't work.
- **Going back:** revert the two product files together, or go back to the release before this one, then reload open editors. Flows don't need to be changed, because release 1 saves the same format. A Wait-off step with buttons stays as it is and its buttons disappear from the card again. The old editor turns Wait on when staff add another button, or change the button type while the step still has something to tap. No customer message or tap changes.
- **2a and 2b:** releasing this doesn't approve them. D1 to D4 in the plan are still open.

## Mistakes

1. **I emptied a file that wasn't mine:** `C:\Users\Forbeast\AppData\Local\Temp\x`. A leftover `cat > "$TMPDIR/x"` in one of my commands overwrote it at 14:13:13 on 2026-12-01. It was created on 2026-11-27 at 20:54:28, before this work. **I don't know what was in it, how big it was or who uses it, and I can't get it back.** I left the 0-byte file as it is. It's outside the worktree, so its owner needs to know. After that, I used full scratchpad paths for temporary files.
2. That command also waited for input until I stopped it. It didn't change the worktree.
3. My first related-test run was still going after I stopped its task: only the outer shell had ended. I checked that PID 130496's full command line was exactly my script, then stopped only that process and its children. `taskkill` couldn't stop one child, but it had ended when I checked. I didn't count that run.
4. In that run, **3 of the 16 new tests were skipped** because the helper couldn't find Node. I couldn't reproduce it: three more checks found Node. I don't know why it happened. The helper now checks for Node once, with up to three tries. After it finds Node, a later failure fails the test instead of skipping it. Runs that count had no skips in the new tests.
5. Some tests and browser steps needed fixes before their results counted. Two red tests crashed first, one read a value that the test page doesn't have, and the test flow wasn't published. In the browser check, I had to leave the title field before clicking `+ Button` (point 1), put a covered card back, and scroll to the map. A command that was too long for Windows never ran, so I wrote the file another way. Some small edit scripts stopped because of a backslash, so I changed how I made those edits.

## Denied, and clean-up

**One denial, when I tried to delete my temporary files.** Nothing in that command ran. I didn't reword, split or retry the deletion, although the message offers a safe rewrite. The message, word for word:

> Permission for this command was denied by a built-in Claude Code safety check, not by the user. The check stops removals that can delete far more than intended: a system, home or workspace directory, or a target it cannot resolve, such as a shell variable that, if unset or empty, turns this into `rm -rf /` or `rm -rf /*`. Only a person may approve such a removal, and no person did (the permission prompt timed out, or none was shown). The command was NOT run; do not claim it succeeded. Do not work around the check by splitting, scripting, or re-issuing the removal through another tool or shell: the check exists because a removal like this can destroy the user's data, and getting past it would not make it safe. If the text below suggests a safe rewrite, run that instead; it goes through the same check. Otherwise finish the rest of the task without this removal, tell the user what you wanted to delete and why, and leave the removal to them. What was flagged: Dangerous rm operation detected in `rm -f "$S"/{apply338,mutate338,t229,fixb,fixc,move,move2,stories,fill}.cjs "$S/run338.sh" "$S/slice338.md" "$S/T.bak" "$…`. The target '"$S"/{apply338,mutate338,t229,fixb,fixc,move,move2,stories,fill}.cjs' is a shell variable expansion: when $S is unset or empty it becomes `/`, `/*` or a top-level path. This requires explicit approval and cannot be auto-allowed by permission rules.
>
> This check does not fire on a target that cannot expand to the filesystem root: rewrite it as `"${S:?}"/{apply338,mutate338,t229,fixb,fixc,move,move2,stories,fill}.cjs`, which makes the shell stop with an error instead of running rm when $S is unset or empty, or use a literal absolute path.

**Still there, for a person to delete:** my temporary files in the session's scratchpad, `C:\Users\Forbeast\AppData\Local\Temp\claude\2e760ef270dbe960\a4a4c79e-cc36-40fa-9909-6277e4ca57f2\scratchpad`. They are the folders `new338`, `m` and `shots338`; the files `apply338.cjs`, `mutate338.cjs`, `t229.cjs`, `fixb.cjs`, `fixc.cjs`, `move.cjs`, `move2.cjs`, `stories.cjs`, `run338.sh`, `slice338.md` and `T.bak`; and the test outputs `338-red.txt`, `338-green.txt`, `338-green1.txt`, `338-browser.txt` and `338-related.txt`. They have code, made-up data and test output, and no secrets. **Other work also uses this scratchpad, so delete only the files listed here.** Some of the names are generic, like `m`, `stories.cjs` and `T.bak`. I checked the creation time of each one, and of every file in `m`, `new338` and `shots338`. All of them were created during this work (14:10 to 14:31 on 2026-12-01), so I didn't overwrite anyone's files here. I only checked this afterwards: I should have used my own subfolder.

**Cleaned up:** each browser run stopped its server and Chrome, and deleted its SQLite file, sessions, cache and Chrome profile. No test process of mine is still running.

## Not verified

- The full suite (the reviewer runs it), a live site, the real Tailwind styles, a real phone, other browsers, a screen reader, or zooming with two fingers.
- Incepxion's code with this change, its tests or its browser check.
- Copying a whole flow in the browser, how many live cards overlap because they're taller, and real Messenger taps. The notes about taps come from reading the code and the 229/237 tests. That quick replies disappear is still **unconfirmed** by Meta's documentation here, which is why the note says "can".
- Why Node wasn't found three times, and what was in the emptied Temp file.
