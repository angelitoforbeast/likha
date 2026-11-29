# Result: spec 328 a new flow box, "Condition + Set field"

**Status:** in progress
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

## Evidence per done-when item

## Story changes

## Rulings

## Merge danger
