# Result: spec 338, release 1 only (show)

**Status:** release 1 is built and tested on Likha's code. Nothing is pushed, merged or released. The reviewer still has to run the full test suite.
**Not built:** 2a and 2b. No code or tests for them exist. **A button with Wait off still has no exit, and every tap works as it did before.** R2 is only partly done (the buttons show, but have no exits), R3 is only done for the editor's removed-wire message, and R4 to R8 aren't started.
**Branch:** `feat/338-buttons-without-wait`, from `1c935051`. Release 1 starts after the plan commit `c43c8e48`.

## What staff see

| | Before | After release 1 |
|---|---|---|
| Add a button or quick reply, or change a link to a postback | Wait turned on by itself, with a note | Wait doesn't change, and the note is gone. The existing limits are the same |
| Card with Wait off | Only `continue`. Buttons weren't on the card | `continue`, then every button, quick reply and link in form order, as left-aligned labels with their kind and no dot. If something can be tapped, a line says: "A tap answers a question the customer's main flow is waiting on, or starts that flow (their ad group's flow, if it has one)." |
| Card with Wait on | `reply`, the button exits and `skipped`. No links | The same exits in the same order. Links show as labels in form order |
| Empty title | "(no title)" on Wait-on exits. A title with only spaces looked blank | "(no title)" for both, with Wait on or off |
| Form, Wait off | Nothing once Wait was turned off again | "Wait is off: the flow goes on right away. A tap answers a question the customer's main flow is waiting on, or starts that flow (their ad group's flow, if it has one). It's the same in a sequence." With quick replies, it also says: "Quick replies can disappear when the next message arrives. If this step goes on right away, use buttons so the customer can still tap them." |
| Form, Wait on | No note | "In a sequence, this step doesn't wait: a tap goes to the customer's main flow (their ad group's flow, if it has one), not to this step's exits." |
| Button type | "Postback (a tap is a reply)" | "Postback (sends a tap)" |
| Done removes a wire | No message | For example: `Removed wire: n2 "Order na" → n4`, using the title that was on the card, then "Its exit is gone. Undo brings it back." The message stays until the flow next changes or Dismiss is pressed, and then never comes back. Save draft, autosave and Publish don't clear it |
| Done after a Condition row above others is deleted | No message | "Rows moved up after a row was deleted. Check every exit's wire." If a wire was removed too, it's named like this: `Removed wire: n2 → n5`. It never says that an exit is gone |
| A new page that gets the old script | The cards didn't draw, but the flow could still be saved | "The editor was updated. Reload this page to continue." The flow isn't loaded, so it can't be edited or saved |

A wire can't start from a button label, or be dropped on one. The rest of the card still accepts a wire. Dragging a label moves the card, and clicking or tapping it opens the step.

## Fixes after the independent review of `600f4f77`

This is the last round for release 1. The only product file it changed is `editor.blade.php`. The sections below this one describe earlier versions. Where they differ from this one, this one is right.

**Red on `600f4f77`'s product files:** 14 failed and 22 passed (36 tests, 311 assertions). **Green:** 36 passed, 331 assertions, none skipped. 11 tests are new: 8 of them failed, and 3 are guards that passed. The other 6 failures are older tests of this slice whose expected results changed with items 1 and 2: 2_1, 2_1_c, 2_1_d, 2_4, 3_3 and 3_3_b. The renamed option (item 6) failed one test in `ChatbotButtonsEditorTest`.

| # | Problem | Red on `600f4f77` | Fix |
|---|---|---|---|
| 1 | The removed-wire message came back when it was false | 7 of the 8 cases failed (below) | The message belongs to one Done. Every change to the flow (also Undo, Redo, Discard and Restore) clears it for good, and so does Dismiss. So while it shows, the first Undo always brings the wire back. The list of old wires is gone |
| 2 | The notes left out ad groups with their own flow | The new texts weren't there. With the real runner, a tap from a customer in such a group starts **that group's** flow, and the next tap answers its question. A group without its own flow, and no group, use the page's flow | All three notes now say so |
| 3 | For a Condition, it said that an exit still on the card was gone | 5 of the 7 cases failed. Three of those had no message at all | Condition wires are named by step and target only. The new message shows when a row moved up into the place of a row that was on the card |
| 4 | Another wire became selected | Failed for **Done, connecting a wire and deleting a step**. In all three, Remove wire then removed a different wire. In Chrome, Delete removed Start's own wire | All three now clear the selection. Adding, duplicating, moving and Arrange don't change the list of wires. Undo, Redo, Discard and Restore already cleared it |
| 5 | The message about removed buttons disappeared at once | It wasn't there | The choice now runs once. It's one condition on the same line |
| 6 | "Postback (a tap is a reply)" | The new text wasn't there | Now "Postback (sends a tap)". The server's Publish notice is the same |
| 7 | Screen readers got every redraw | The box was written to 5 times; expected 2 | It's written only when its text changes |
| 8 | A new page with an old script could save | **3 or 4 save requests**, and no message, for each kind of missing part: `cardRows`, `droppedWires` or the whole script | It's checked before anything else. The page shows the message, turns off every button and field in the editor, and stops before it loads the flow. Template code is also off, because it's inside the editor |

**The 8 message cases:** two Undos (Undo is then off); Undo, then removing the wire; Undo, then dragging it to another step; Wait off again and reconnected elsewhere; a button added, connected and deleted, then Undos; 101 later changes; a deleted step's number used again; Discard, then Undo. **The last one doesn't happen on `600f4f77`:** Discard already cleared the message there, and Undo didn't bring it back. I kept that case as a guard and didn't change any code just for it. Another test shows that each kind of next change clears the message: move, connect, add, edit, duplicate, delete a step, Arrange, Undo, Discard and Restore. Another shows that Save draft, Publish and a Done without a change don't clear it. The earlier test 3_6 does the same for autosave.

**Condition + Set field doesn't have the Condition problem.** Its exits have ids. After its first row was deleted, the other wires stayed with their own rows. It shows the usual message about the removed wire, and says nothing about rows moving. That test (12_5) is a guard: it also passed on `600f4f77`.

**Each fix removed with a one-line change:** all 19 were caught, and the file was restored byte for byte. They were 4 for item 1, 2 for item 2, 3 for item 3, 3 for item 4, 4 for item 8, and 1 each for items 5, 6 and 7.

**The saved requests are byte for byte the same** on the base (`1c935051`), `600f4f77` and the fixes. I recorded all 8 in Chrome: the same small edit in each of the 7 made-up flows (one was saved before buttons had ids), then a deleted Condition row. Opening a flow without a change sends nothing, so each flow needed that one edit to record a request. New random ids were made predictable for this check. A node test also checks the Condition request, and it passed on both versions.

**Chrome:** **90 passed, 0 failed** (80 earlier checks, 10 new). One earlier check changed for item 1: Ctrl+Y no longer shows the message again. On `600f4f77`, 81 passed and 8 failed: that check, 6 new ones, and the old-script part, which stopped there because the message isn't on that page. Some new checks there run after an earlier failure, so the node tests are the separate proof for each item.

**Related files, one at a time:** 27 passed, 326 tests, none skipped. They are this slice, all 6 button files (editor, graph, send, tap, AI and Test tab), all 4 button exit files, the flow editor, graph, publish, variables, sheet, AI memory, template code, encode, Webhook and Upload files, and `AdGroupRunTest`. I didn't rerun the sequence files: that code hasn't changed.

**Changed expected results:**
- `ChatbotButtonsEditorTest` (S-229.1.1): `'Postback (a tap is a reply)'` → `'Postback (sends a tap)'`. Nothing else changed in that file.
- This slice's own tests: the three tap texts. After Redo, 3_3 expects no message. 3_3_b expects only the last Done's wires, and has a new name.

**Screenshots:** all 7 are new, because they show the new tap text, the new option text or a new saved time. 8 and 9 are new screens. I looked at all 9.

### Known limits (left out of this round on purpose)

- **An older and serious bug: Condition wires.** Condition exits are numbered by row position. When a row is deleted, the rows below it move up, but the wires stay on their old numbers. In `338-8-condition-rows.png`, "green" now goes where "red" went. Once that flow is published, customers can be sent down the wrong path. Release 1 warns staff but **doesn't change how those wires are saved**. This bug is older than spec 338, and the owner will be asked about it. There's also no message when the last row is deleted and a new row is added before Done, because no row moved up. By reading the code, the new row gets the old row's wire.
- Taller cards can overlap steps placed close below them. Staff move them.
- A wire dropped on a button label isn't connected. Drop it on another part of the card.
- In a sequence, Wait-on exits can be connected but aren't used. The form says so, and 2b handles it.
- A double-click is two clicks, and the second one can land on something that has moved.
- The tap notes describe the usual case. If the waiting question wasn't delivered, a tap makes the bot ask it again. If the page is Off or the bot is paused, a tap starts nothing. The server's Publish notice still says that a tap starts the flow from Start.

## The first click always works (added after the review of `57642e9c`)

**Cause.** There were two, and the base before spec 338 has the same code:
1. Leaving a title, payload, link or message text field fires `change`, and that redrew all of that message's button controls. Pressing the mouse moves the focus, so this happened between the press and the release. The pressed button was replaced, so Chrome sent no click. With the keyboard, Tab lost its place for the same reason, and on the base Space could replace a title with a blank.
2. The red notes also changed when a field was left. That moved everything below them, so a click there could miss. For example, after making a title empty, a click on the next message's `+ Quick reply` or `Remove` was lost.

**Fix (only in `editor.blade.php`).** The notes, the limits and which buttons are off now update **in place while the person types**. Leaving a field no longer changes the page. I chose this over holding back the redraw until the click is done. Holding it back wouldn't have kept the limits current, and it would need separate handling for mouse, touch and keys. There's no timer, so no click can be delayed, lost or repeated by one.

| Control | Same problem? | Now |
|---|---|---|
| `+ Button`, `+ Quick reply` | Yes | The same buttons stay. Each click checks the limits again, adds one, and moves the focus to the new title |
| `Remove button`, `Remove quick reply` | Yes | They stay while someone types. A click removes exactly that item, and a second event on one that's gone does nothing. The focus moves to the group around the buttons, so holding Enter can't press or type anything else |
| Button Type list | Yes. The list was also replaced when its value changed, so it lost the focus | Only the payload or link field next to it is swapped. The list keeps the focus |
| Message text | Yes, its `change` also redrew the controls | It updates the limits and notes on `input`, including when a variable is inserted |
| The second message's `Remove` | Only because it moved | Nothing moves when a field is left |
| `Done` | Not in the case checked (after making a title empty): it passed on both versions | No change |
| The message's own Text/Image list, `+ Message`, Wait | Not by reading the code: typing doesn't replace them. Cause 2 could have moved them, and that's fixed. I didn't test them with real clicks | No change |

The payload still follows the title by the same rule. It's read again when a field is left, without changing the page. **What staff will notice:** red notes now appear and go away while they type. For example, a link shows its note until it's a valid https:// link. After adding something, they can type its title right away. On a phone, that may also open the keyboard.

**Red on `57642e9c`'s product files:** 8 of the 8 tests written first failed, and the other 16 passed (24 tests, 143 assertions). **Green:** 25 passed, 204 assertions, none skipped. The 25th, 11_4_b, is a guard for the payload rule that was added with the fix. It also passed on the old file.

| Case | Red result |
|---|---|
| S-338.11.1, 11.2 | The first click after typing was lost |
| S-338.11.3 | The click on Remove was lost |
| S-338.11.4 | The pressed Type list had been replaced |
| S-338.11.5 | Two events on one Remove removed two buttons, and two on the last quick reply crashed |
| S-338.11.6 | At 641 characters, `+ Button` was still on, with no reason shown |
| S-338.11.7 | The focus didn't go to the new title |
| S-338.11.8 | The notes didn't change until the field was left |

**Breaking the fix on purpose:** all 8 breaks failed their tests, and the file was restored byte for byte. They were: a gone Remove that still acts; no limit check at the click; not reading the payload rule again; text that doesn't update the limit; notes that wait until the field is left; no focus on the new title; no focus move after Remove; and redrawing again when a field is left.

**Chrome, with real input straight after typing** (mouse press and release, touch, or Tab then Enter or Space, with nothing in between):

| Code | Result of the full browser check (80 checks) |
|---|---|
| `57642e9c`'s editor file | **36 passed, 44 failed.** The 32 earlier checks passed. The other 4 that passed were `Done` and "nothing saved, no script error", each by mouse and touch. All the other new checks failed |
| The fix | **80 passed, 0 failed** |

With the keyboard, every add and remove was also tried with Enter held down (5 repeats): each happened once, and nothing was typed into the message. At 641 characters, `+ Button` is off, shows why, and adds nothing. At 640, the first click adds one.

**Not fixed, on purpose:** a double-click is two clicks. If staff click a spot twice, the second click can land on whatever has moved there, as before.

**Related tests on the fix:** this slice, both button editor files and the flow editor, graph, publish, Webhook, Upload and encode builder files, run one at a time: 17 files passed, 158 tests, none skipped. I didn't rerun the send, tap and sequence files. Their code hasn't changed since the 44-file run below.

**Screenshots:** 5 of the 7 are byte for byte the same. I looked at the new versions of 3 and 7, and the only difference I saw was the "Draft saved" time. So the files didn't change.

## What changed

- `resources/views/chatbot/editor.blade.php`: the card rows, notes, removed-wire message, drop check and styles. Wait no longer turns on by itself. The click fix described above is also here.
- `public/js/chatbot-buttons.js`: `cardRows` (the order of exits and labels) and `droppedWires`. `tapPorts` now treats a title of only spaces as empty. `needsWait` is still there, but only decides whether to show the notes.
- **No other product file changed.** `ports()` and the saved flow format are the same. Nothing changed in `FlowGraph`, `FlowEngine`, sending, taps or Publish. Wire positions use the existing code, which measures each card after it's drawn, so the taller cards work.
- Test tools (not product code): `tests/perf/Seed338Test.php`, `serve338.php` and `browser338.mjs`. The seeder isn't in a test suite, and only runs on its own new, empty SQLite file.

## Tests

### New tests: red, then green

This section and the browser section below are about release 1 at `57642e9c`, before the click fix above. Final test file then, old product files: **16 tests, 13 failed, 3 passed** (the guards). With the change: **16 passed, 111 assertions, none skipped**. After that red run, the test helper changed in one way (how it looks for Node, explained under "Mistakes"). No test or expected result changed. They run the real page's script and the real `chatbot-buttons.js` in node, with a small stand-in for the browser's page.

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

Related test files, run one at a time on the code at `57642e9c`: **44 files passed and none failed: 491 tests, 490 passed and 1 skipped.** The skipped test is `SequenceReRunTest::test_14_mysql_only…`. It only runs on MySQL, and its file hasn't changed. The run covers this slice, all the button and tap files, the flow editor, graph, publish, wait, Upload, Webhook and encode builder files, and every Chatblast file with "Sequence" in its name. PHPUnit's deprecation notices didn't fail any file. I didn't check whether the old code gives the same notices.

## Browser check

At `57642e9c`: **32 checks passed and 0 failed.** With the click fix: **80 passed and 0 failed**. Final code: **90 passed and 0 failed**, and the screenshots are now from that run (both above).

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
| `338-8-condition-rows.png` | A deleted Condition row: the removed wire, and the message that rows moved up. "Green" and "blue" now have the old wires of "red" and "green" |
| `338-9-old-script.png` | The new page with an old script: the message, an empty canvas, and all buttons off |

**The styles aren't exactly the same as on the real site.** The real site loads Tailwind from its CDN. Tailwind isn't installed here, so I used a small stand-in. Colors, spacing, fonts and how toolbars wrap may differ. The canvas, cards, labels and message position use the page's real styles. In the form screenshots, some of the app's header is visible behind the form.

## The reviewer's six points

1. **Adding never turns Wait on: true.** The limits haven't changed. **The first click on `+ Button` and `+ Quick reply` now also works right after typing.** I found this problem at `57642e9c`, and the base has it too. It's fixed, as described above.
2. **Everything is always on the card: true**, with one limit. A very wide title on a **Wait-on exit** is still shortened with "…", as before. The complete title is in the form. Labels without exits wrap instead.
3. **Nothing can be connected that doesn't work: true for Wait off.** **It isn't fully true for Wait on in a sequence.** Those exits can still be connected, as before, but a tap there goes to the main flow. The form now says so, but the card doesn't: it can't tell whether the flow is in a sequence, and finding out would need another product file. The notes describe what happens when the bot runs. If the page is Off or the bot is paused, a tap starts nothing. Also, the Publish message about taps starting from Start hasn't changed. With Wait off, it leaves out that a tap may answer a waiting question. Fixing that needs `FlowGraph`, which had to stay the same.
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
- **Conflicts:** a `git merge-file` check, with its output in a temporary folder, had **none in either product file**. The editor merge adds exactly Likha's lines, and none of Likha's `encodeWait`, `wait_result` or `timeout`. I ran it again with the click fix and with the review fixes, writing only to my own folder, and the result was the same each time. The first version had one conflict: `TAP_NOTE` was right below the different `PORT_LABEL` line (189). That's why I moved it.
- **A cherry-pick will conflict in `qa/stories.md`.** Slice 338 is at the end of that file, and the two sites' slices are different. Add slice 338 and the S-229.4.5 change by hand. The other files are new, or are the same there.
- **Cherry-pick the release 1 commits only,** in order, starting with the red tests. Read the whole diff, and check for the three encode terms above. This check doesn't prove a full cherry-pick, or that Incepxion works.
- **Test there,** on its own vendor: the red tests on its code before the change, then all 36 tests with **none skipped**. Also run the button, tap, editor, draft/publish, Upload and Webhook tests, plus its own encode builder tests. Then run the browser check on its page. Look especially at the encode step's `next` and `failed` exits, the Arrange order, wires on taller cards, and the removed-wire message for an encode step. `EncodeWaitBuilderTest` covers code that only Likha has, so don't copy it.

## Merge danger

- **Low.** Two editor files changed, and nothing in saved data, the server, sending or taps. There's no migration, setting, queue or worker restart.
- **Release order: the script before the page.** Release `chatbot-buttons.js` first, then `editor.blade.php`, then clear the compiled views. Then ask staff to reload any editor that's open: it keeps its old code until then, so it can still turn Wait on, and Done won't name removed wires. This order is safe because the old page works with the new script. I checked that in Chrome: the same 8 save requests as the base, byte for byte. The new script also still has every function that the old one has.
- **If one deploy puts both files in place,** they aren't replaced at the same moment. During that short time, staff who open the editor can get:
  - **the old page and the new script:** it works like the old editor;
  - **the new page and the old script:** they see "The editor was updated. Reload this page to continue.", and nothing can be edited or saved. Reloading fixes it once both files are in place;
  - **a script that's only partly written:** it can't run. The new page shows that same message. The old page doesn't have this check, so its editor won't work until it's reloaded. With no script, the old page's own edits could be saved, as on any page before this release.

  Git may write `public/` before `resources/`, but **don't rely on it**: I haven't checked the order on the servers. Cached views can also keep the old page for longer, which is safe with the new script. The script's address has a hash of the file, so a new version gets a new address. If a browser saved a bad copy under the new address, a normal reload may not be enough, so staff need a hard reload.
- **Going back: the page before the script.** Put the old `editor.blade.php` back and clear the compiled views. Then put the old script back and ask staff to reload open editors. In between, the old page works with the new script. In the other order, the new page gets the old script and only shows the message. If one deploy does both, the same things can happen as above. Flows don't need to be changed, because release 1 saves the same format. A Wait-off step with buttons stays as it is and its buttons disappear from the card again. The old editor turns Wait on when staff add another button, or change the button type while the step still has something to tap. No customer message or tap changes.
- **2a and 2b:** releasing this doesn't approve them. D1 to D4 in the plan are still open.

## Mistakes

1. **I emptied a file that wasn't mine:** `C:\Users\Forbeast\AppData\Local\Temp\x`. A leftover `cat > "$TMPDIR/x"` in one of my commands overwrote it at 14:13:13 on 2026-12-01. It was created on 2026-11-27 at 20:54:28, before this work. **I don't know what was in it, how big it was or who uses it, and I can't get it back.** I left the 0-byte file as it is. It's outside the worktree, so its owner needs to know. After that, I used full scratchpad paths for temporary files.
2. That command also waited for input until I stopped it. It didn't change the worktree.
3. My first related-test run was still going after I stopped its task: only the outer shell had ended. I checked that PID 130496's full command line was exactly my script, then stopped only that process and its children. `taskkill` couldn't stop one child, but it had ended when I checked. I didn't count that run.
4. In that run, **3 of the 16 new tests were skipped** because the helper couldn't find Node. I couldn't reproduce it: three more checks found Node. I don't know why it happened. The helper now checks for Node once, with up to three tries. After it finds Node, a later failure fails the test instead of skipping it. Runs that count had no skips in the new tests.
5. Some tests and browser steps needed fixes before their results counted. Two red tests crashed first, one read a value that the test page doesn't have, and the test flow wasn't published. In the browser check, I had to leave the title field before clicking `+ Button` (that was the lost click, now fixed and checked without leaving the field), put a covered card back, and scroll to the map. A command that was too long for Windows never ran, so I wrote the file another way. Some small edit scripts stopped because of a backslash, so I changed how I made those edits.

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
