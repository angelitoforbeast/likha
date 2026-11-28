# Spec 316: Send the order's place and details to TeleSMS; fix the page switch that does not read back

**Project:** Likha (both sites). **Shape:** change + bug · **Risk:** medium.

## Stories (`qa/stories.md`, `## Slice 316 - Order details to TeleSMS`)

**S-316.1 (P1) Send the place fields.**
- Each order body to TeleSMS also carries `province`, `city` and `barangay` (each ≤ 120) and `address` (≤ 255), from the row's PROVINCE, CITY, BARANGAY and ADDRESS.
- Values are trimmed and scrubbed to valid UTF-8. Empty values are omitted.

**S-316.2 (P1) Send the other order data as `details`.**
- A `details` object of at most 40 entries. Keys match `^[A-Za-z0-9 _.-]{1,40}$`. Values are strings ≤ 500 or null. This is the same contract as TeleSMS spec 077.
- The values come from the `macro_output` row's **customer-facing order columns**. Propose the exact whitelist in the plan, built from the columns the four create paths fill: for example quantity, variant, payment and the delivery fields.
- Never send internal, AI or diagnostic columns, tokens, PSIDs, raw chat text or anything secret. The plan lists every column with send or not and why.
- Values are cut to 500. Keys are the column names, mapped to the allowed charset (spaces allowed).

**S-316.3 (P1) Backward compatible.**
- With TeleSMS before 077, which ignores unknown fields, sending still works.
- A 422 naming `details` or a place field is logged as `failed:422:<fields>`, as in 314.
- Tests use `Http::fake` and check the exact body.

**S-316.4 (P1) Bug: on the site `incepxion`, the page "Supply Corner" reads back null for `telesms.order_calls`.**
- This happens after `PageSettings::set('Supply Corner','telesms','order_calls','on')`. It returned `status: unchanged`, and a row exists (setting id 339773, provider telesms, key order_calls, active, source office). Every other page reads back `on`.
- **Phase 1, investigate:** reproduce the failure in a test first (a page named "Supply Corner" on a fresh DB, plus whatever condition makes `get()` return null). Find the cause from the code: the cache key, a name normalisation, a "detail key" or system-key rule, or "Supply" matching something. Report the cause to the reviewer with evidence and wait for the OK.
- **Phase 2, fix:** the smallest fix, with a regression test that fails before and passes after.
- Also list any other page names that could hit the same rule.

**Tests:** cases first, named with IDs, expected bodies written out by hand. Keep every 314 test green.

## Done when
- [ ] S-316.1–S-316.4 pass with tests; red lines watched; the Phase 1 cause is reported before the fix.
- [ ] The full suite adds no new failures vs 2ed68f27.
- [ ] Stories slice filled in.
- [ ] Result with the column whitelist and the cause of the "Supply Corner" bug.

## Out of scope
Turning pages on or off, env changes, deploy, TeleSMS code.
