# 312 — No PROCEED without a real address line

## Why
On 2026-11-23 the owner found orders on the Incepxion site (page "All Time Finds", Nov 22) set to PROCEED whose address line was only the label "Address:". The same day, after spec 311 went live there, 21 more PROCEED orders had an ADDRESS that was a label ("Address:", 16) or a placeholder ("n/a", "address line 1: not provided", 5). Over Nov 21–22 about 100 a day had the same. Causes found in the code:
- The encoder's address step writes the label "Address:" (or a placeholder) when the customer left the form's Address field blank, instead of leaving ADDRESS empty.
- 311's placeholder list does not recognise a bare label such as "Address:", so Checker::finalizeNameAddr thinks the address is filled (SKIP:ALREADY_FILLED) and never fills it from the whole chat, the way the old sheet checker filled an empty Address Line 1.
- The PROCEED gate in MacroChecker only checks that ADDRESS is not empty (trim !== ''), so a label or placeholder passes.
These orders go to J&T with no street, purok or landmark. The owner: this should never happen.

## Stories and cases
**NA-1 A label or placeholder is not an address (P1).** isPlaceholderAddress treats as empty any ADDRESS that is only a field label, punctuation or a filler, with or without a colon: "Address:", "Address Line 1:", "Addr:", "Street:", "Purok:", "House No.:", "-", ".", "none", "wala", "N/A", and 311's existing placeholders. Real short addresses stay real ("Purok 3", "Blk 2 Lot 5", "Zone 1", "123", "Sitio Ilaya").
- H: each label/filler above → placeholder; each real short address above → not.
- E: case and spacing variants ("  ADDRESS : ", "address line 1 :") → placeholder.

**NA-2 The checker fills it from the chat (P1).** When ADDRESS is a placeholder or label, finalizeNameAddr (and any other fill step) runs as for an empty address: it builds the address from the form's House Number, Purok/Sitio and Address fields (311's composeAddress) and, if those are empty, from the whole customer chat, as the old sheet checker did.
- H: ADDRESS "Address:", chat names a street and purok → ADDRESS becomes that street and purok; status can be PROCEED.
- N: ADDRESS "Address:", nothing in the form or chat but barangay/city/province → ADDRESS stays empty; see NA-3.

**NA-3 The gate never gives PROCEED without a real address line (P1).** Every path that can set PROCEED (the MacroChecker gate, the classic AI check, Astra, auto-proceed, any bulk or re-validate action — list them all in the result) refuses PROCEED when ADDRESS is empty, a label or a placeholder, and sets the same status the gate already uses for a missing address (TO FIX or its equivalent; name it), with a reason line in the row's log ("no address line").
- H: "Address:" with no address anywhere → TO FIX (not PROCEED), with the reason.
- H: a real address → PROCEED as today (regression).
- E: ADDRESS equals only the barangay/city/province already in their own columns → decide and record: allowed (as today) or TO FIX. Prefer allowed, and record how many of the last 7 days' PROCEED rows this rule would have changed if you can count it from a fixture or say how a reviewer can count it on the server.

**NA-4 The encoder leaves ADDRESS empty instead of writing a label (P1).** The address_line1 step returns an empty string when the form's Address/House/Purok fields and the chat give no address line; its output is cleaned so a bare label or placeholder becomes empty before it is saved.
- H: fake AI returns "Address:" → saved ADDRESS is empty, and NA-2/NA-3 take over.
- N: fake AI returns a real address → saved unchanged (regression).

## Decisions already made (don't reopen)
| Decision | Reason |
|---|---|
| No PROCEED without a real address line | The owner: it should never happen |
| Fill from the chat before giving up | That is how the sheet checker worked |
| Existing rows are not changed by code | Old rows are fixed by hand on the server |
| Same code goes to Incepxion | Both sites run the same setup |

## Constraints
- Same stack and style; keep comments in the file's language and style. No migration.
- Keep 311's behaviour (purok kept in the address) unchanged.

## Threat model and risk
- Untrusted: customer chat and form text, AI output.
- Trusted: staff actions.
- Tier: medium. A too-broad placeholder rule would send good orders to TO FIX; a too-narrow one lets empty ones through. Test both directions with real-looking short addresses.

## Allowed commands
composer install; vendor/bin/phpunit with Herd's PHP (targeted files, then the full suite with -d memory_limit=4G); vendor/bin/pint --test on changed files if the repo uses pint; php artisan list; git add, git commit, git push -u origin fix/312-no-proceed-without-address.

## Done when
1. A test for every H, N and E case passes, and the full suite adds no new failures against 3c187bb5 (state the base count; known failures include ExampleTest, ItemTableFitScriptTest, SharedPagesBasePinTest); list any red.
2. The result lists every path that can set PROCEED and shows each one refuses an empty/label/placeholder address, names the missing-address status, and gives the final placeholder patterns.
3. The branch is pushed, with a Merge danger section (what changes for staff: more TO FIX rows; how to revert; the Incepxion cherry-pick notes; a read-only SQL a reviewer can run on each server to count today's PROCEED rows that the new rule would block).

## Out of scope
Fixing existing rows; J&T submission; the purok logic of 311; TeleSMS.

## Budget
Small-to-medium job, wanted within about 2 hours. At most 2 attempts at the same failing step, then stop and report.
