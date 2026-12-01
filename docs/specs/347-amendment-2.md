# Amendment 347-2: the Forbeast send, and when to stop

This follows `889991e8875706597998fb5027f624f12fde90d5`. The work stopped correctly under amendment 347-1, item 6. Spec 347 and amendment 347-1 still apply, except for the changes below. **Build the fix now.**

## Rulings

1. **One `encoded` send may be missing (decision 2). Don't change `LiveOrder`, except for the shared helper that the spec allows.** After a customer reply, the upload sends `uploaded`. If the encode then changes no column, the `encoded` send that the base makes for `TO FIX` → place code may be missing on the head. HISTORICAL LOGS won't have that line either.
   - **Why this is acceptable:** the reviewer read Forbeast's code at `0e1646cb3496b4abe2e41b3bbda77cb65354f0e8`. `SiteOrderController` saves the site's status only in `site_data.status`, and a search found no product code that reads it. `OrderDrawer` reads only `site_data.cxd`, and Forbeast's own order status is separate. In `ForbeastOrders::payload()`, the two stages use the same code for everything except `status` and `version`. Which Forbeast version is live wasn't checked.
   - **Prove it on the real head code:** run all three probe rows with the old and the new rules, and with the address-line setting off and live. Compare the full body of every send. **The only differences allowed** are the missing `encoded` send, that stage in the saved order, and the missing HISTORICAL LOGS line, plus those that amendment 347-1 allows. Apart from `status` and `version`, the head's `uploaded` body must match the body of the base's missing `encoded` send. **If any other order data differs, stop.** Also run a reply that fixes the place. `encoded` must be sent then, and the results must match, apart from each send's `version`.
   - Also run Send again, a paused send that resumes, and a newer send that supersedes an older one, each when the last stage is `uploaded`. List this in merge danger, together with the fact that a re-encode with no changes already skips this send.
2. **Anything that reads AI ANALYZE or the same text in CXD (item 7):**
   - `NotesBuilder` with a blank `extracted_details`, `customerBlocks`, and `OrdersPlaceholderMixups` must give the same result for the base and head text. Also test a block without its end marker, and one that has been cut short. If any of them differs, stop.
   - `order-encode:address-line-backtest` is a manual report. Its prompt and its place comparison may follow the new text or code, but only if the command can't change an order or send anything to a customer or another site. Show from the code that it can't, and list the difference. The same applies to other manual reports and dry runs. **If any automatic process does this, stop.**
   - The new evidence line must not start with anything that replay looks for.
3. **Only `processRow()` passes the new input.** The dry run must give the same result as today, so it can show `TO FIX` where a live run gives a place code. Record that in the docs and merge danger.

## When to stop, and when to go on

**Stop only if the head compared with the base:**
- changes STATUS, PROCEED or an order field (other than the code, AI ANALYZE, its copy in CXD, and the differences allowed above), or
- makes an extra AI call or adds a paid service call, or
- sends, repeats, changes or loses a message to a customer or an automatic sequence, or
- changes or loses order data sent to another system, apart from ruling 1, or
- needs a change outside the files that the spec allows, or
- breaks a rule that says the result must stay as it is today.

The expected effect of a published flow reading `order_checker` or `order_missing` is still allowed: list it. **For any other new difference, record it** with its steps and whether the base has it too. Put it under "For the owner to know", and keep going. Never call it safe or approved. If one item stops, **finish every other item that doesn't depend on it**, and commit each finished part.

## Constraints

- **Continue in `C:\mira\mira\projects\likha-wt347`.** Check that HEAD is `889991e8875706597998fb5027f624f12fde90d5` and the tree is clean. Save this text word for word as `docs/specs/347-amendment-2.md` and commit it before any other change. Don't edit any of the three texts after that. Include all three commits on the Incepxion branch.
- Write the failing tests and the fix first, then repeat the item 6 comparisons with the **real** base and head code. Don't use the simulated head as the final proof. Compare each pair under the same conditions. Every run must show that the fake answer reached `decide()`.
- All other limits still apply. **The budget starts again:** about 2.5 hours and 120 tool calls, with at most two tries per step. Use the same report format, and add the results of the rulings above and the "For the owner to know" list.
