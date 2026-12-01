# Spec 347, Astra's own check: amendment 2, after the independent review

This continues amendment 1. **Keep the code work from amendment 1. If its long comparisons haven't run yet, run them once, after both amendments are built.** If one is running now, let it finish, then run it again on the final code. `347-astra-own-check.md` and amendment 1 still apply, except for the changes below.

## What the review found

An independent reviewer tested `648d741ca6c8bcce70b662b81f66a1ca66a8b424` with its own inputs. In those runs, PROCEED, the order fields and `mapForm` didn't change. It found one blocker, shown in `C:\Users\Forbeast\AppData\Local\Temp\claude\2e760ef270dbe960\a4a4c79e-cc36-40fa-9909-6277e4ca57f2\scratchpad\r347\R347ProbeTest3.php`:

1. An imported order has never been sent to Forbeast. The Astra button changes its code to `Full Address`. At the base, it stays `TO FIX`.
2. Encode order runs without Upload and also gives `Full Address`. Nothing changes on the row, so `LiveOrder::writeAndSend()` queues nothing. **The base queues the first send. The head doesn't.**

A test must not assume that an earlier Upload or send was made. Even after an earlier send, a missing send can leave out later changes to the row, or fail to replace a failed send. So this fix covers every send that can be missing, not only the first.

## Rulings

1. **Forbeast: every send the base makes is also made at the head.** In `LiveOrder`, when an encode's write succeeds but changes no column, still queue the `encoded` send if the encode's result code is exactly `Barangay`, `City and Barangay` or `Full Address`. This applies to both `update()` and `encodeRow()`. Don't send when the write is refused (the row has a STATUS or waybill), and use the existing `toForbeast()` with its own checks.
   - This needs no new query, marker, setting or table, and no change to `ForbeastOrders`.
   - It replaces the rule that `LiveOrder`'s sends must not change, for this case only. The missing `encoded` send is no longer an allowed difference. The HISTORICAL LOGS line can still be missing, because nothing changed.
   - **The cost:** an unchanged re-encode with one of these three codes now sends, even when 347 didn't set the code. It uses the same reference and the row's current data. An imported order that the base would skip can be sent for the first time. List both for the owner, with examples.
   - Codes combined with Address Line don't change. The own check never gives them.
2. **The barangay is confirmed if either existing text check confirms it.** For both rule sets, `Barangay` isn't given when the matched barangay passes `confirmedByText` **or** `mentions` (for the label or for the form's barangay), using the same texts as now. The result then stays `TO FIX`. This replaces the rule that each rule set uses its own check.
   - **Why:** if the customer already gave the barangay, asking again may not help. The new rules refuse to confirm a barangay when the text also names another one, so the bot could ask after every reply. The old rules can't confirm one-character names.
   - This applies only to `ownCheck()`. The guard, and what Astra is allowed to write, don't change. Don't add a new matcher or change the existing ones.
   - If the barangay is blank, matches no label, or matches more than one, the result is still `Barangay`. Testing Uno still gives `Barangay`.
   - Text from an older order can also confirm a barangay. The result then stays `TO FIX`, as today. Record this as a limit.
3. **The first row of the table wins: if the parts conflict, keep `TO FIX`.** When the form's city is blank or matches no city, also keep `TO FIX` if:
   - Astra's partial line has a listed city; or
   - Astra's partial line has a listed province, and the form's province is blank, isn't in the list, or is a different province; or
   - the form has a city, and the same shared mapper, asked again **without the form's province**, finds one city or more than one possible city. The city then conflicts with the form's province; or
   - one part of a city with commas conflicts with another part or with the province. Use only the existing checks. `Novaliches, Cebu City` with Metro Manila must give `TO FIX`.

   If a part can't be resolved by the existing matching code and no listed conflict is found, it stays unmatched. Typos and short names such as `QC` with no partial line still follow the table. **Don't add aliases, and don't add a special rule for Manila.** The owner was told about "Manila". `mapForm`'s results must not change.
4. **A question can still repeat** when the place really is missing or wrong. Don't add a limit in the code. The live flow's limit must be checked before the release.

## Tests and checks

- **Failing tests first:**
  - **Forbeast:** the review's case for all three codes, through both `encodeRow()` and `update()`. Cover an order that was never sent, and one whose last send is `sent`, `failed`, `paused` or `queued`, with a staff edit to the name or price in between. For a TO FIX or ✅ result with no change, or a refused write, the number of sends must match the base. Compare every body in full. **Every send made at the base must also be made at the head, with the same order data.** Count the extra sends at the head, and group them by reason.
  - **Barangay:** `Brgy Commonwealth`, then `Brgy Batasan Hills`; `12 Commonwealth Ave, Brgy Batasan Hills`; `Barangay 5, Malilipot, Albay`; a Laoag `BGY. NO. 46`; another barangay in the history or in a customer block; a barangay that only the AI gave, and one that the guard removed and that isn't in any text (both must still give `Barangay`). Run each with both rule sets, through one encode and four replies. Show the code and `order_missing` after each one.
  - **Conflicts:** every case in ruling 3, with the province valid, blank, misspelled and different, and the partial line missing, matching and different. Include `QC` with a Metro Manila and Quezon City line, `Dasma` with Region IV-A and a Cavite line, `Makatti` with a Quezon City line, and `Novaliches, Cebu City`. Also test cities with the same name in two provinces, a city with no province, and a city whose province is wrong.
- **The reviewer's nine missed changes.** The report covers a length limit at its exact boundary, the old rules' form wording, list label and source line breaks, the new rules' form wording, near and compact matches, a partial line's province, spaces in staff values, and letter case. Work out each one from the code and `r347\mutate.php`. Add a test for each one that can change a result. Show from the code why any other can't.
- **Run these on the final code of both amendments,** with the real base and head: `decide()` (235,872 inputs), `mapForm` (21,576 results), the CXD readers (3,381 cases per side), the whole path, what happens next, and the false questions with the same texts. Replace the old table with before and after numbers: the base, `648d741c` and the final code, for both rule sets. Every code that changes from the base must fit the table as changed here. For each code that differs from `648d741c`, give the ruling that explains it.
- **PROCEED, STATUS, order fields, AI calls and AI cost must match the base.** The callback's one read is still the only extra query in an Astra run. Compare the queries of an unchanged re-encode too. It may add only what `ForbeastOrders::queue()` already does.
- Remove each new or changed condition, one at a time, and run all 38 earlier one-line changes that still apply. A test must catch each one.
- Run all the related test files on both sites, including every Forbeast, `LiveOrder`, upload and flow-encode test. **Don't run the full suites now.** You may change an existing test only if it checks exactly what a ruling here changes. Quote the old and new result. If another existing test must change, stop that item and report it.
- **Run Forbeast and whole-path tests on Incepxion too,** not only on Likha. The review's probe must queue the send on both sites.
- **Update the result's merge danger section:** extra Forbeast sends, all processes to restart, and old and new code running together. After going back, old codes from the own check can still make a base send go missing. Say how to find those orders with a read-only check, without running it. Correct the earlier claim that the order data never differs.

## Limits

- Product files: the same three only. `ForbeastOrders`, `MacroChecker`, `FlowEncode`, `Runner` and `OrderMissing` must not change. If another product file must change, stop that item and report it.
- Save this text word for word on Likha as `docs/specs/347-astra-own-check-amendment-2.md`. Commit it before you change the code for this amendment, and don't edit it afterward. Cherry-pick to Incepxion, with the same three product files. Follow amendment 1's limits: force in-memory SQLite before the app starts, run one heavy job at a time, use no foreground sleeps or polling, never delete with a variable or wildcard, and don't push or release. The same rules for denials, names and attribution lines apply. Put new files in `w347\a2\`. Read `r347`, but don't change it.
- If one item stops, finish the others and commit each finished part.
- **This replaces amendment 1's budget:** about 2 hours and 100 tool calls from now for both amendments, with at most two tries per step.

## Report (under 700 words; this replaces amendment 1's report)

Start with both full commits, and whether anything stopped. Then give: the product lines changed since `648d741c`; the tests that failed first; the Forbeast results (sends made at the base but missing at the head, which must be 0, and extra sends by reason); the results for both barangay checks, the conflicts and the repeated questions; the CXD readers; each repeated comparison, with PROCEED on both sides; the new false-question table; the removed rules and the nine missed changes; the changed tests; the related test totals per site; what the owner should know, and merge danger in short; denials, mistakes and leftover files; and what isn't verified. Don't say that it's safe for live: say what was tested.
