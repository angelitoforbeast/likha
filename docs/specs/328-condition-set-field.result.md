# Result: spec 328 a new flow box, "Condition + Set field"

**Status:** done (pending the reviewer's check; not checked in a browser; nothing deployed)
**Date:** 2026-11-30
**Branch:** `feat/328-condition-set-field` (cut from b2f75ac1)

## Plan

What the code says first:
- `FlowGraph::clean()` does not drop a wire on a port that no longer exists: for every box it refuses the save ("Node n2 has no port …", pinned by S-237.1.4 and S-321.2.4). The editor is what drops such a wire, when Done is pressed. Case 2.2 says "dropped by clean() as for other boxes"; see the ruling: the new box does what the other boxes do (refused by the server, dropped by the editor). It does not change the design, so the build goes on.
- Taps: the server drops an invalid tap id and refuses a duplicate one; only the editor makes new ids (`ChatbotButtons.withIds`). Case 2.1 asks the server to repair missing, invalid and duplicate row ids, so for the new box the server does that too, with an id worked out from the step and the row (the same posted graph always gives the same saved graph: `draftValue()` and Publish compare graphs).
- Two places outside the spec's reading list read the fields or texts of any box: `ChatbotPageCheck::flowPrints()` (the fields any flow saves, so a botfield that uses `{{that field}}` is not "unknown") and `ChatbotPageCheck::names()` (the botfields a flow uses). Both must know the new box.
- `FlowWebhookBuilderTest::test_s_321_6_2` pins the whole `TYPES` list: the new type goes in its exception list.

Build:
1. Base: full suite on b2f75ac1 in this worktree, started before any app change; only new files are written while it runs.
2. Oracle for 2.5: a graph with every existing box type (Condition and Set field included, with input that needs cleaning), cleaned and published by b2f75ac1's code, saved as a fixture (the exact JSON, the ports).
3. Red tests, one per case, named after the case ID, committed before the code: the run (1.1 to 1.7), the graph (2.1 to 2.5), the records (3.1, 3.3, 3.4 and the Page Check), the retry rule (3.2, on the sequence harness), the editor (4.1 to 4.3: the script functions in node, the rendered editor, and the editor's own script run in node on a small DOM).
4. Code:
   - `FlowGraph`: type `condition_set`; `ports()` through a new `exitPorts()` (like `tapPorts()`), `set` only with a Set field row, `no` last; `cleanConfig()` with the Condition row rule shared by both boxes, and `rowIds()` (repair); `publishProblems()` names the step and the row.
   - `FlowEngine`: the loop of `condition()` moves to `firstMatch()` and the "Set" of the Set field box moves to `setField()`, both unchanged; the new `conditionSet()` uses the two. It logs the condition event itself, before the field event (the order of two separate boxes).
   - `BotcakeSendQueue::REPEATABLE`, `ChatbotFlowController::variableGroups()`, `ChatbotPageCheck` (the two places above).
   - `public/js/chatbot-buttons.js`: `withIds()` also covers the rows of the new box (so load, Discard and Restore need nothing new), plus `rowPorts()` and `rowSummary()` (pure, tested in node).
   - `editor.blade.php`: add button, colour, label, ports, exit labels, card summary, defaults and the form (IF left, THEN right on a wide screen, stacked below it; a wider dialog for this box only).
5. A search for every place that uses box types, listed here; the stories; a browser check of the editor if a browser can open a local render; targeted runs, the full suite on the branch, the result, push.

## What shipped

Commits: be656303 (spec, template), e0963a8b (plan), ba508789 (red tests, the fixture from b2f75ac1, the node runner), b583b867 (the code), then this result and the stories.

- **`FlowGraph`**: type `condition_set`, saved as `{"rows": [{id, variable, rule, value, then, field, text}]}`.
  - Ports: `exit_<id>` of each own-exit row in row order (`exitPorts()`), `set` only when a row sets a field (`setRows()`), `no`.
  - Cleaning: the Condition row's closure (`$if`) is now shared by both boxes; `then` is `exit` or else `set`; limits 20 rows, 2000 for value and text, 100 for the variable; the field name through `ChatbotVars::norm`. No `counts_order`.
  - `rowIds()` replaces a missing, invalid or duplicate id. The first owner keeps its id, a new id never takes another row's id, and the same input always gives the same ids (from the step id and the row position, not random).
  - Publish: `Condition + Set field step n2, row 3: "Set field" needs a field name.`
- **`FlowEngine`**: `conditionSet()` uses `firstMatch()` (the loop moved out of `condition()`, which calls `matches()`) and `setField()` (the "Set" moved out of `set()`). It logs the condition event (`row N` or `no`), then the field event. An empty field name sets nothing, logs no field event and leaves by `set`. The note says which row matched and what was set (shown on the Test tab).
- **`BotcakeSendQueue::REPEATABLE`** has the new type. **`variableGroups()`** lists its fields as "set by n2 (Condition + Set field)". **`ChatbotPageCheck`** knows its fields, and ignores the text left on an own-exit row.
- **`public/js/chatbot-buttons.js`**: `withIds()` also fixes the row ids of the new box; new `rowPorts()` (the same as the server) and `rowSummary()`.
- **`editor.blade.php`**: the add button (right after Condition), label, colour (Condition's amber, as in the mockup), exits ("field set", "no match", an own exit labelled like a Condition row through the shared `rowLabel()`), the card summary, defaults, and the form. IF uses the Condition row's inputs (`ifRow()`, shared). THEN is a choice: Set field (Customer field, Text) or Go to its own exit (no other input). IF and THEN are side by side from 1024 px and stacked below that. The dialog is wider for this box only (`max-w-6xl`; every other box keeps `max-w-2xl`).

**Where the mockup and the spec or the build differ** (the spec wins):
- Mockup card: lists the IF of several Set field rows and "… and the 4 combined rows". Built: "9 rows set address question" (case 4.3).
- Mockup form: one header row, "IF (same as Condition today)" and "THEN (new)", plus a footer line with the THEN choices. Built: "IF" and "THEN" on each row (so they still read when stacked), and a "Then" list with the two choices.
- Mockup form: the field and the text on one line ("address question =", then the text), and a narrow Rule column. Built: Customer field above Text, and the Condition row's own three equal columns.
- Mockup flow: a 300 px card, the own exit in green, NEW and ONE BOX badges. Built: the normal 220 px card and normal exit rows; the badges are notes of the mockup.

**Every place that uses box types** (searched app, resources, public/js, routes, config, database, scripts and docs for each type name, for code that walks a graph's nodes or a run's path, and for readers of the `condition` and `field` events):

| Place | Result |
|---|---|
| `FlowGraph::TYPES`, `ports()`, `cleanConfig()`, `publishProblems()` | changed |
| `FlowGraph::cleanConfig()` `counts_order` list, and the editor's "Counts as an order" list | no change needed, because the saved shape has only `rows` |
| `FlowGraph::publishNotice()` | no change needed, because it looks at encode_macro, upload_macro and send, and walks every wire whatever the box |
| `FlowGraph::tapPorts()`, `tapProblem()`, `hasTaps()` | no change needed, because they are for Send message only |
| `FlowEngine::execute()` | changed |
| `FlowEngine::steps()` condition event (`type === 'condition'`) | no change needed, because `conditionSet()` logs its own event, so it comes before the field event |
| `FlowEngine::resumePoint()`, `aiText()` | no change needed, because they are for Send message and AI (a field set from an AI field is handled as with Set field) |
| `BotcakeSendQueue::REPEATABLE` / `repeatable()` / `sideEffects()`; `ChatbotSequences::preSendEffects()` | REPEATABLE changed; the others read it |
| `ChatbotFlowController::variableGroups()` | changed |
| `ChatbotPageCheck::flowPrints()` (saved fields), `names()` | changed |
| `ChatbotPageCheck::flowPrints()` deps and `graphs()` | no change needed, because they are for Sequence only |
| `ChatbotPageCheck::usedKeys()`, `FlowFields::needs()` | no change needed, because they read `names()` |
| `ChatbotEvents::text()` | no change needed, because the events have the same type and form: "Condition n2 → row 2", "Custom field value changed — … was set to …" |
| `Inbox` (thread, panel), `inbox.blade.php` | no change needed, because they show `ChatbotEvents::text()` and the step ids; the inbox's "+ Condition" is a customer filter |
| `ChatbotResults`, `BotHealth`, `LiveFeed`, `InboxFilters`, `ResponseSpeed`, `MissedReplies`, `ChatEchoes`, `ForbeastWatch`, `ChatAttachments` | no change needed, because none of them reads the condition or field events (Results reads only `order` events, so it shows neither event for any box) |
| `ChatbotRunner`, `ChatbotSequences` (resume after a wait, AI, send or encode) | no change needed, because only send, ai and encode_macro can wait |
| `FlowRun` (`usesAdId()`, `usesOrderVars()`) | no change needed, because the first is for upload_macro and the second reads the whole graph as text, so it sees `order_missing` in a row |
| `ChatbotTags`, `ProblemsPanel`, `ButtonPages` | no change needed, because they use the graph's hash, the `failed` wires, and Send and Sequence steps |
| `ChatbotTabsController` (Test tab), `test.blade.php` | no change needed, because they show the path with its type, port and note for any type, and use the test customer (psid 0) |
| `GatewayPageValuesController` (number of steps) | no change needed, because it counts every step except Start |
| `EncodeWait`, `FlowEncode`, `OrderEncode\Runner`, `docs/order-encode.md` | no change needed, because they are about the encode and upload boxes |
| Migration `2026_10_24_100100` | no change needed, because it names the event types only in a comment |
| Other hits for `condition` (`ChatbotProviderEventsController`, `ForbeastWatch`, `ForbeastSendHealth`, `GatewayFailover`, `MacroOutputController`, `TaskController`, `NightAstraRun`) | no change needed, because they are not box types |
| `editor.blade.php`: colours, add buttons, LABEL, PORT_LABEL, `ports()`, `portLabel()`, `summary()`, DEFAULTS, the add handler, `openForm()` | changed |
| `editor.blade.php`: Done, Duplicate, Delete, Undo/Redo, Arrange, map, wires, `replaceGraph()`, load | no change needed, because they work from `ports()` and the graph; `withIds()` is already called on load, Discard and Restore |
| `public/js/chatbot-buttons.js` `withIds()` | changed |
| `FlowWebhookBuilderTest::test_s_321_6_2` (pins TYPES) | changed |

## Evidence per done-when item

**1. Every case has a passing test; which were red first.** Run on ba508789 (b2f75ac1's app code): 39 tests, 30 errors, 8 failures, 1 pass.
- The one that passed first is `test_S_328_2_5_*`. It guards today's behaviour: b2f75ac1's own code made its fixture.
- The other 38 were red. 28 errors: `InvalidArgumentException: Node n2 has an unknown type.`; 1 error: `Node n50 has an unknown type.` (3.2, the interrupted run); 1 error: `Undefined array key "rows"` (2.1, ids). The 8 failures include 4.1 (script): `TypeError: ChatbotButtons[fn] is not a function`. Because the type did not exist, most cases were red for that one reason, not for their own rule.
- On b583b867 all 39 pass: 1.1 to 1.7 and 3.1 in `ConditionSetRunTest`; 2.1 to 2.5 in `ConditionSetGraphTest`; 3.1 (Inbox), 3.3 and 3.4 in `ConditionSetRecordsTest`; 3.2 in `ConditionSetRepeatTest`; 4.1 to 4.3 in `ConditionSetEditorTest`.
- The first run with the code: the 33 server tests passed and the 6 editor tests failed. Five failed on a misplaced parenthesis in the new form. The sixth failed on a test row, an empty PHP `[]`, which becomes a JS array whose id is lost in JSON; that row is now `['value' => 'no id']`. Both fixes are in b583b867; no expected value changed.
- 1.7 sets the run's `order_*` values directly (`FlowRun::$orderVars`); it does not read an order row. It uses its own short texts, not the owner's.
- 4.1 to 4.3 run the rendered page's own script in node (`tests/js/flow-editor.cjs`, on the repo's `dom-stub.cjs`) with the real `/graph` JSON, and save what it produces through the real endpoint. That DOM has no layout, so the side-by-side and stacked layouts are checked by their classes only.

**2. Full suite** (`php -d memory_limit=4G vendor/bin/phpunit --log-junit …`, Herd PHP 8.4, this worktree):

| Run | Tests | Assertions | Failures | Skipped | Time |
|---|---|---|---|---|---|
| Base: b2f75ac1's app code | 7114 | 113937 | 3 | 15 | 23:30 |
| Branch: b583b867 | 7153 (+39, the new tests) | 114470 | 3 | 15 | 24:29 |

The same 3 tests fail on both, and the branch adds no new failure: `ExampleTest::test_the_application_returns_a_successful_response`, `ItemTableFitScriptTest::test_every_catalog_column_id_has_a_minimum_width_and_a_place_in_the_drop_order` and `SharedPagesBasePinTest::test_S_42_4_the_shared_owner_pages_render_byte_for_byte_as_at_the_base` with data set "/owner/private". I compared the two junit files by test name: every base test is in the branch run, and the only added ones are the 39 ConditionSet tests.

I ran the base myself. It started at b2f75ac1 before any 328 file existed, and the new test files were added later, so none of them is in it. `git diff b2f75ac1 --stat` on app, public, resources, routes, config and database was empty when it ended. The generation of the fixture and the red runs ran beside it.
The neighbouring tests (chatbot, flow, encode and sequence) on the branch: 1134 tests, 0 failures, 2 skipped.

**3. The list of every place that uses box types** is the table above.

**4. `git diff b2f75ac1 --stat`** (no migration and no unrelated file):

```
 app/Http/Controllers/ChatbotFlowController.php           |   3 +-
 app/Services/Chatbot/BotcakeSendQueue.php                |   7 +-
 app/Services/Chatbot/ChatbotPageCheck.php                |   4 +-
 app/Services/Chatbot/FlowEngine.php                      |  44 +++-
 app/Services/Chatbot/FlowGraph.php                       |  78 +++++++-
 docs/specs/328-condition-set-field.md                    |  77 +++++++
 docs/specs/328-condition-set-field.result.md             | 166 ++++++++++++++++
 public/js/chatbot-buttons.js                             |  52 ++++-
 qa/stories.md                                            |  37 ++++
 resources/views/chatbot/editor.blade.php                 |  67 +++++--
 tests/Feature/Chatblast/ConditionSetEditorTest.php       | 284 ++++++++++++++++++++++++++
 tests/Feature/Chatblast/ConditionSetGraphTest.php        | 217 ++++++++++++++++++++
 tests/Feature/Chatblast/ConditionSetRecordsTest.php      | 134 +++++++++++++
 tests/Feature/Chatblast/ConditionSetRepeatTest.php       |  76 +++++++
 tests/Feature/Chatblast/ConditionSetRunTest.php          | 267 +++++++++++++++++++++++++
 tests/Feature/Chatblast/fixtures/328/existing-boxes.json | 485 +++++++++++++++++++++++++++++++++++++++++++++
 tests/Feature/OrderEncode/FlowWebhookBuilderTest.php     |   2 +-
 tests/js/flow-editor.cjs                                 | 114 +++++++++++
 18 files changed, 2071 insertions(+), 43 deletions(-)
```

**5. Not checked in a browser.** The Browser pane opened a static render of the editor, but its page tools do not work on a local file ("This tab shows a local file, not a web page; page tools can't act on it here"). So there was no screenshot, page read or click, and I used no other way (another browser or a server of my own is not in the allowed commands). Still to be looked at on a real screen: the look of the form at 1024 px and wider and on a phone, and the card's height.

**6. Stories:** `qa/stories.md`, `## Slice 328 – Condition + Set field box`.

**7. Pushed:** branch `feat/328-condition-set-field`. The last commit (this result and the stories) is in the report, because a commit cannot contain its own hash. The code is b583b867.

**Commands outside the allowed list:** node, to apply my prepared edits with an exact-match script and to check that script's output (`node --check`); simple shell and PowerShell file and wait commands; and the one Browser pane attempt. Two throwaway phpunit tests in the git-ignored `storage/logs` made the 2.5 fixture and the editor render. The script, both tests and the render are deleted. Nothing touched a server, and no real outside service was called.

## Story changes

- New slice 328 in `qa/stories.md`.
- `FlowWebhookBuilderTest::test_s_321_6_2_existing_types_keep_their_ports_and_config` lists every type except the new ones. `condition_set` joins `webhook` in that exception. The old types, and their order, are still pinned.
- Case 2.2 is stored as the code works for the other boxes (the first ruling).

## Rulings

- Ruling: a wire on a port that no longer exists is refused by `clean()` and dropped by the editor on Done. Case 2.2 says "dropped by clean() as for other boxes", but `clean()` drops no wire for any box: it refuses the save (S-237.1.4 pins this). Both parts of the sentence cannot be true, so the new box does what the other boxes do. The editor does not load the saved graph back after a save, so a silent drop would leave a wire on the screen that is not in the draft, and Publish could make that live — cost if wrong: a graph posted outside the editor with such a wire gets "Not saved: Node n2 has no port …"; dropping it for this box only would be a small change in `clean()`. **Please confirm this one.**
- Ruling: the server repairs row ids itself, always in the same way. Taps do not work like that (an invalid id is dropped, a duplicate is refused), but case 2.1 asks for repair. A random id would make the same posted graph differ from the published one each time — cost if wrong: a client that leaves out the ids gets ids by row position, so after a row is deleted another row can get its old id. The editor always sends ids. A wire on an invalid id is still refused, because that port does not exist.
- Ruling: an own-exit row keeps its stored field and text (case 3.4 allows it), so switching back brings them back. The run, the variable list, Publish and the page Check all ignore them — cost if wrong: unused text stays in the saved graph.
- Ruling: `ChatbotPageCheck` is changed although the spec does not name it. Without this, a botfield that uses the field would show as "(unknown)", and a botfield named only in an own-exit row's leftover text would show as "Missing" — cost if wrong: none found; only rows with `then: exit` are read differently.
- Ruling: a duplicated box keeps the same row ids, as duplicated buttons do, because a port belongs to its box (`from` and `port`). The test wires both boxes, saves and reloads — cost if wrong: none found.
- Ruling: the card lists at most 4 summary lines; with more than 4 different fields, the first 3 and "+ N more fields". Long names are cut to 24 characters. Own-exit rows appear once, as the card's labelled exits — cost if wrong: with 5 or more fields, the later counts are visible only in the form.
- Ruling: IF and THEN are side by side from 1024 px, because a Condition row already has three inputs; a tablet below that gets the stacked form — cost if wrong: one class to change.
- Ruling: the colour is Condition's, as in the mockup — cost if wrong: one colour to change.
- Ruling: the Test tab shows the type and port as raw names (`condition_set → exit_proceed1`), as it does for every box. The note says the row number and the rule — cost if wrong: display only.

## Merge danger

- **Migration, setting, package:** none. No saved flow is changed. The shared code that moved (`firstMatch()`, `setField()`, `$if`, `ifRow()`, `rowLabel()`, `withIds()`) also runs for the old boxes. 2.5 proves cleaning, ports and publishing byte for byte. 1.5 compares the rules of the two boxes, 3.1 compares their events, and the existing engine, button and editor tests pass.
- **If the code is reverted while a flow uses the box** (from b2f75ac1's code):
  - *Live runs:* the published graph is not cleaned at run time. `FlowEngine::execute()` sends an unknown type to `default => ['port' => null]`, so the run stops at the box with "no next step". There is no error and no fallback: **the customer gets no message from that point on.** A customer waiting on the Send message box after it gets the same when the reply goes back to the box.
  - *Saving:* `clean()` throws "Node n2 has an unknown type.", so saving a draft, Publish, and restoring a version that has the box all answer 422. Discard still works when there is a published version, but if that version has the box, it stays. The old editor shows the box with no label and no exits; the flow can be saved again only once the box is deleted.
  - *Sequences:* the old code counts the unknown type as having side effects, so an interrupted step with the box before its first send is not run again.
- **Safe revert:** (1) with the new code still live, list the flows that use the box (the query below); (2) in each one, restore a version from before the box (History) or rebuild it with Condition and Set field boxes, then publish, and check that the draft does not have the box either; (3) run the query again: every `live` and `draft` must be 0 (old versions in History may still have the box, and cannot be restored after the revert); (4) revert b583b867 and ba508789 (its tests need the code).
- **Read-only check after release:**
  1. `SELECT /*+ MAX_EXECUTION_TIME(15000) */ id, name, published_at, (graph LIKE '%"condition_set"%') AS live, (draft_graph LIKE '%"condition_set"%') AS draft FROM chatbot_flows WHERE graph LIKE '%"condition_set"%' OR draft_graph LIKE '%"condition_set"%';` should return no rows before anyone uses the box.
  2. Open an existing flow in the editor and change nothing. "Condition + Set field" is next to Condition. The old Condition and Set field boxes have the same exits, wires and form as before. The chip does not change to "Draft", and nothing is saved.
  3. Look at the Laravel log after release for errors that name `FlowGraph` or `FlowEngine`.
  4. After the owner publishes a flow with the box: run each row on the Test tab first. Then, for one real customer in the Inbox with the executed actions shown, look for "Condition n… → row N" followed by "Custom field value changed — … was set to …".
- **Open editor tabs:** a tab opened before the release keeps its old script. If it opens a flow that already has the new box, it shows no exits for it, and Done on that box removes its wires. Reload open editor tabs after the release.
