# Spec 347, Astra's own check: amendment 5, the edit history and the remaining overlaps

This follows Likha `1d3dedbee266973138b9715827621f968511daad` and Incepxion `ffd0101fe24579b4c66287ce999ec9077aed69eb`. Stopping was correct. The spec and amendments 1 to 4 still apply, except for the changes below.

## Rulings

1. **The added `TO FIX` write-back must also leave a newer edit history alone.** Its SQL must also require that HISTORICAL LOGS still has the value that was loaded. This UPDATE writes three columns, and all three must be unchanged. An empty (null) history must still work. If any of the three has changed, nothing is written, the answer is true and nothing is sent, as at the base. No other write changes.
2. **C1, C2 and B4 are accepted as limits.** This replaces amendment 4's list of accepted overlaps (its rulings 2 and 3) with one rule. A difference from the base is an accepted limit only if all of these are true:
   - Another writer (the import, Astra, an encode or staff) writes the same row between one writer's load and its write.
   - There's no AI call between that load and that write. Both of these are outside this rule:
     - **The Astra button:** it needs a staff click, and stays a recorded staff limit.
     - **Spot and night Astra:** they hold the row lock and write the code and the note together. Any difference caused by a write during their AI call is still a stop.
   - It isn't caused by the added write-back replacing a newer code, note or edit history.

   **Why they're accepted:** the gap is the same kind as in amendment 4. Closing it means changing the import, or changing how the encode writes. The result must list every reproduced case, including those where a late encode's older data replaces newer data. **Don't call them rare:** nobody has measured how often they happen.
3. The staff, hand-made-request and sheet cases already in the result stay as recorded limits. **Any other normal automatic difference is still a stop, including any that happens without an overlap.** Don't look for more overlaps that fit ruling 2. If you happen to find one, add it to the limits and go on.
4. **Record how the databases compare text.** The new conditions use a normal `=`. With some MySQL collations, text that differs only in case, accents, trailing spaces or some symbols counts as the same. In that case, the write-back could replace such a change. Don't add a raw or binary comparison. This goes on the list of live checks to do before the release. Don't run it.

## Tests and checks

- **Failing tests first:** for both `update()` and `encodeRow()`, use a marked row and an encode that gives `TO FIX` with no other change. After the encode loads the row, a staff edit changes another column and adds its line to HISTORICAL LOGS. Test it once with an empty (null) history and once with a history that already has a line. The staff value and its log line must stay, the code and the note must not change, the answer must be true, and nothing must be sent. Also show that the write-back still works on a row with a null history, one with an empty-string history, and one with lines, when nothing changed in between.
- Remove the new condition. A test must catch it. Run amendment 4's mutations of the write-back again, too.
- Run the import overlap script again on both sites, base against head. Its results must match amendment 4's. Then run all the 347 test files and all the related test files on both sites. **Don't run the full suites.**
- **Don't run the sequences, the 1,728 cases, the 98 flows, the 76 cases, `decide()` or the CXD cases again.** An independent review follows, and it compares the sends of the final code again. Say in the result which commit each of these last ran on. Show from the diff that the only product changes since then are the new condition and comments.
- Change an existing test only if it checks the exact SQL of this UPDATE. Quote the old and new result.
- **Update the result:** mark the stop as settled, then add the limits, the collation note and the new totals.

## Limits

- **Where:** the same two worktrees and branches. Check both HEADs above and that both trees are clean. **The only product file that may change is `app/Services/OrderEncode/LiveOrder.php`,** and it must be byte-identical on both sites. The Astra blobs must stay `6f549502e3ea8d4089fc561df378ae7aa15b60f1` and `446e2095c3472065137a5b9e3c3bf037529fda5b`.
- Save this text word for word on Likha as `docs/specs/347-astra-own-check-amendment-5.md` and commit it before any other change. Don't edit it afterward. Cherry-pick the Likha commits to Incepxion, and don't use a union merge on code. Put new files in `w347\a5\`.
- **All of amendment 4's other limits still apply,** including: no deletions at all, in-memory SQLite only, no outside contact, one heavy job at a time in the background with no polling, and its rules on denials, names and attribution lines. Don't push, merge, rebase, reset, stash, switch branches or release.
- **Budget:** about 40 minutes and 30 tool calls, with at most two tries per step. If you reach a limit, commit what is finished and report.

## Report (under 250 words)

Start with both full commits, and whether anything stopped. Then give: the product lines changed since `1d3dedbe`; the tests that failed first; the mutations; the import overlap results; the changed tests; the test totals for each site; both Astra blobs; denials, mistakes and leftover files; and what isn't verified. Don't say that it's safe for live: say what was tested.
