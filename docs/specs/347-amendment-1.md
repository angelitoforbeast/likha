# Amendment 347-1: change only today's TO FIX

This follows `c27f4ba6b0439c7d2461d72b6edff88ffef0d044`. The work stopped correctly at check 4. These are the reviewer's decisions. They only make the change smaller, and each one keeps today's result. Everything else in spec 347 still holds.

## Rulings

1. **There is only one place to change.** The kept place code may replace today's code only where `decide()` now gives exactly `TO FIX` **because of `needsHuman`** (the `'Astra: '` branch). In that branch, the row's place check gives `✅`, all six fields are filled, the address line is real, and no earlier branch applied. All six conditions in the spec's decisions table must also be true. Everywhere else, the code, STATUS, fields and AI ANALYZE stay exactly as they are today.
2. **No real address line: today's result, whatever the setting** (decision 1: yes). This replaces that half of S-347.1.7. `Address Line` stays `Address Line`, and with the setting off, `TO FIX` stays `TO FIX`. Don't change which rows are selected for Astra. The other half stays: with a real address line, all six conditions true and `Barangay and Address Line` as the old code, today's `TO FIX` becomes `Barangay`. Do the same for each of the seven place codes combined with `Address Line`.
3. **A required field is blank: today's result** (decision 2: keep `✅`). Add this as case **S-347.2.8**, and test each of the six fields blank, one at a time.
4. **A kept code must never contain "Address Line".**

## More checks

5. **Check 1:** the only code change allowed is from `TO FIX` to one of the seven place codes. AI ANALYZE and the evidence may change only in those same cases (S-347.3). Anything else is a failure. Include rows with blank fields and rows without a real address line, with `line_code` on and off.
6. **What happens next (S-347.2.9).** A comparison of `decide()` alone can't show this. Use rows that differ only in the result the base and head give for the same first Astra run: the code (`TO FIX` or the kept code) and the AI ANALYZE text. The real code must treat them the same in all of these:
   - the night-run selection and its top-up, the Checker 1 button count and row list in both scopes, and the classic AI Checker button
   - Validate and the To Fix filter
   - a **second Astra run with the same faked answers**, through the night **job**, the spot and encode path, and the button. Compare the AI calls, queries, fields, STATUS, final code and AI ANALYZE. Use a second answer that decides the place, one that still can't, and one that returns cancel. Run each with no edit, and with a staff edit between the runs to the place, the address line, and another field.
   - the encode of the same row after a customer reply
   - `AddressQuestion`: whether the sequence starts, and how many times
   - TeleSMS and Forbeast orders: whether anything is sent or queued, and what it contains (faked)
   
   **These differences are allowed:**
   - When the second run still can't confirm the place, the base gives `TO FIX` and the head gives the kept code, **unless staff edited the place in between**. After that edit, the head gives today's `TO FIX`, as S-347.2.4 says. AI ANALYZE and the evidence may follow the code.
   - The code itself, wherever it's only shown, counted or grouped: displays, reports, exports, logs and red cells. List each place.
   - `order_checker` and `order_missing` in flows.
   
   **Stop and report any other difference,** especially extra AI calls, a new message, or a STATUS change. The same PROCEED on both sides isn't a difference.
7. **Finish check 4** for import overwrites, dashboards, and the dry-run and replay reports. If one of them can only show the code, say so. Also list everything that reads or parses **AI ANALYZE**, including its start or end, and the new evidence line. If something uses that text for more than display, stop and report it.
8. Use real models and real code for these checks, with the AI, HTTP, queues and senders faked. Keep the corrected probe as evidence, but don't commit it. Before relying on its results, make sure each fake answer really reaches `decide()`: check the parsed answer, not only the final result.

## Constraints

- **Continue in `C:\mira\mira\projects\likha-wt347`.** Check that HEAD is `c27f4ba6b0439c7d2461d72b6edff88ffef0d044` and the tree is clean. Save this text word for word as `docs/specs/347-amendment-1.md` and commit it before any other change. Don't edit it or the spec after that. In the Incepxion branch, include this commit too, after the spec's commit.
- The limits, the list of product files and the stop rules haven't changed. Check 4 no longer has to stop over the two decided items. It still has to for anything new.
- **The budget starts again:** about 2 hours and 100 tool calls, with at most two tries per step.
- Use the spec's report format, and add the results of items 5 to 7.
