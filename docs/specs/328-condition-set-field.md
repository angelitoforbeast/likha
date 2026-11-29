# 328 - A new flow box, "Condition + Set field": each row can set a field and share one exit

**Project:** Likha (Laravel), chatbot flow builder. The same code may later run on Incepxion.
**Shape:** change · **Weight:** bounded · **Risk tier:** medium (the flow engine runs every customer reply, but only flows that add the new box use the new code)

## Why
To ask a customer for a missing part of the address, one flow now uses a Condition box with one exit per missing part, each wired to its own Send message box: 10 boxes and 29 lines. The only difference between those boxes is the text. The owner approved a mockup of one box that picks the text and saves it to a field, followed by one Send message box that sends that field.

## Decisions already made (settled with the owner unless marked "design"; do not reopen)
| Topic | Decision |
|---|---|
| A new box | Type `condition_set`, label "Condition + Set field", with its own add button next to Condition and Set field. The existing Condition and Set field boxes do not change in any way. |
| IF (left side of a row) | The same as a Condition row today: Variable, Rule, Value. Same rule list, same matching code (reuse `FlowEngine::matches`, do not copy it). |
| THEN (right side of a row) | One of two choices: **Set field** (a field name and a text) or **Go to its own exit**. |
| Exits | Every Set field row leaves through one shared exit labelled "field set". Every "Go to its own exit" row has its own exit, labelled like a Condition row's exit. When no row matches: "no match". |
| Order | The first matching row wins, whatever its THEN is. "+ Row" adds a row. |
| Set field | It sets (replaces) the field, with placeholders filled in the same way as the Set field box's "Set" (`$run->text()`, `$run->fields->set()`). No append or clear in this box. |
| Help text in the form | `The first row that matches wins. Every "Set field" row leaves through one shared exit: "field set". None matches → "no match".` |
| Limits (design) | The existing ones: MAX_ROWS (20) rows, MAX_TEXT (2000) for the value and the text, 100 for the variable, field names through `ChatbotVars::norm`. |
| Port names (design) | `set` for the shared exit, `no` for no match, and `exit_<id>` for a row's own exit, where `<id>` is a stable id stored on the row (same shape as TAP_ID, made by the editor, repaired and de-duplicated by the server the way taps are). Deleting or changing one row must not move another row's wire. Port order: own exits in row order, then `set` (only when at least one row sets a field), then `no`. |
| Saved shape (design) | `{"rows": [{"id", "variable", "rule", "value", "then": "set"|"exit", "field", "text"}]}`. An unknown `then` becomes `set`. |
| Empty field name (design) | A Set field row with no field name is a publish problem that names the step and the row. A draft may still be saved with it. At run time such a row sets nothing and still leaves by `set`. |

## Threat model
Untrusted: customer text reached through variables (it is only compared and filled into text; the regex rule keeps its present handling), and the graph JSON posted by the editor (cleaned on the server). Trusted: signed-in staff with access to the flow builder, as today. No new route, no new permission.

## Stories (one failing test per case first, named after its case ID)
**S-328.1 Run**
- 1.1 happy: a Set field row matches. The field holds the text with its placeholders filled, the run leaves by `set`, and the next Send message box with `{{that field}}` sends that text.
- 1.2 happy: an own-exit row matches. The run leaves by that row's exit and no field changes.
- 1.3 negative: no row matches. The run leaves by `no` and no field changes. A value the field held from an earlier pass stays.
- 1.4 edge: two rows match. The first wins, in both mixes (set before exit, exit before set).
- 1.5 edge: every rule in `FlowGraph::RULES` gives the same match or no-match as the Condition box for the same inputs (a data set covering each rule).
- 1.6 edge: a Set field row with no field name sets nothing and leaves by `set`. A matching exit with no wire ends the run as it does for Condition.
- 1.7 replay: a graph like the owner's: `order_status is PROCEED` goes to its own exit; nine `order_missing` rows (barangay, city, province, address_line, full_address, barangay_address_line, city_address_line, province_address_line, full_address_address_line) each set `address question`; one Send message `{{address question}}` waits for the reply and then returns to the box. Each of the nine values sends its own text. A second pass with a different missing part sends the new text, not the first one. PROCEED takes its own exit.

**S-328.2 Save, ports and publish**
- 2.1 the server cleans a posted config: unknown keys dropped, more than 20 rows cut, long text cut, an unknown rule becomes `is`, an unknown `then` becomes `set`, missing, invalid or duplicate ids repaired.
- 2.2 `ports()` returns the ports and the order in the table. Wires on ports that no longer exist are dropped by `clean()` as for other boxes.
- 2.3 deleting a middle row, or switching a row from exit to set, keeps every other row's wire.
- 2.4 publish is refused for a Set field row with no field name, with a clear English message. The draft still saves.
- 2.5 unchanged: cleaning and publishing a graph that has only existing box types gives byte-for-byte the same result as before (a fixture with Condition and Set field boxes), and their ports are the same.

**S-328.3 Records and safety**
- 3.1 a run logs a condition event (which row, or no match) and, for a Set field row, a field event in the same form as the Set field box. Results, the Inbox and the customer's history show both in plain English.
- 3.2 the box counts as repeatable for send retries in the same cases as a Condition box plus a Set field box that only sets. The test shows an interrupted run is handled the same way.
- 3.3 the Test tab runs the box and shows the row that matched. It changes no real customer's fields.
- 3.4 the variable list shows the fields this box sets, with "set by <step> (Condition + Set field)". An own-exit row adds none, even if an old field name is still stored on it.

**S-328.4 Editor**
- 4.1 the add button, label, colour, exits, exit labels and form match the table and the help text. IF is on the left and THEN on the right on a wide screen, and stacked on a phone. Existing placeholders and variable suggestions work in the text box.
- 4.2 switching THEN shows only the inputs for that choice. Done, Undo/Redo, Duplicate and reload keep the rows. A duplicated box has working wires of its own.
- 4.3 the card shows its rows in a readable, short form (the rows that go to their own exit, and the number of rows that set each field), so ten rows do not make a very tall card.

## Constraints
- Keep the change small. Reuse the Condition and Set field code through shared helpers; move code only when its behaviour stays the same, and prove it with 2.5.
- Find every place that lists or switches on box types (PHP, Blade, JS) with a search. List each place in the result with "changed" or "no change needed, because…".
- No migration, no new table, no new setting, no new package.
- Do not edit any saved flow.

## Allowed commands
vendor/bin/phpunit (targeted tests, then the full suite in the background); php -l; the repo's existing JS checks, if any; git status, diff, add, commit, log, show and grep; git push -u origin feat/328-condition-set-field. Budget: medium. Make at most 2 attempts at the same failing step, then stop and report.

## Done when
1. Every case above has a passing test, and the result says which tests were red first.
2. The full suite adds no new failures against b2f75ac1. State both counts and name any test that fails on both. If you did not run the base suite yourself, say so and give the evidence you have.
3. The list of every place that uses box types is in the result.
4. `git diff b2f75ac1 --stat` is in the result and shows no migration and no unrelated file.
5. The editor was checked by rendering it in a browser if one is available to you. If not, the result says it was not checked in a browser.
6. qa/stories.md has the S-328 stories.
7. The branch is pushed, and the result gives the final commit. Merge danger covers: what happens to a flow that uses the new box if this code is reverted (state what `clean()` and the engine do with an unknown type, from the code), how to revert safely, and the read-only check after release.

## Out of scope
Changing the existing Condition or Set field box, changing any flow, append or clear in the new box, more than one action per row, the phone-number rule (it already exists), and Incepxion.

## Report back
Fill in the result, commit and push. Then report: the final commit, what shipped, test counts (base and branch), rulings, story changes, merge danger, and anything not verified.
