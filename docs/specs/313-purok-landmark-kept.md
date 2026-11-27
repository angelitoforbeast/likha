# 313 — The customer's purok and landmark stay in Address Line 1, whatever shape the order came in

## Why
Staff report orders whose Address Line 1 lacks the customer's purok or landmark. While encoding ran in Google Sheets the purok was kept; it got lost after encoding moved to the website. Spec 311 (live since 2026-11-21/23) builds the address in code when the order form has a Purok/Sitio line, and the drop fell from 55–65% to about 1%. A read-only check of orders from 2026-11-24 to 11-27 (Likha about 7.9k, Incepxion about 27.6k) found these remaining losses:
1. The form's Purok/Sitio value is a place name that equals the order's barangay, city or province (for example "Sitio San Jose" with barangay San Jose). `FormAddress::stripPlaces` removes it as a place, so it is left only in the barangay column. This hit about 395 of 5,600 Likha and 1,170 of 18,560 Incepxion orders with a purok; the count is a substring match, so it may be high.
2. A "Purok N" given in the form's Purok/Sitio field is still missing in 12 Likha and 64 Incepxion orders. No step records why.
3. When the purok or landmark is only in the chat or in a one-line "Address:" form, the AI path still runs on the sheet's prompt ("Address Line 1 including landmark"), which names no purok. Nothing adds the purok back in that shape (`purok()` runs only when the form has a purok line). This was about 11 of 80 Likha and 25 of 130 Incepxion chat-only purok orders. `Parse::landmark` reads only the "Landmark:" line, so a landmark said only in the chat is not added (Likha 11, Incepxion 7).
4. These were seen in the code but not in the data: `AddressLandmark::join` drops any part contained in a longer one with a plain `str_contains`, so "5" can vanish inside "15 Rizal St"; `compose` (used by Astra) has no `no_room` guard, so the 250-character cap can cut the trailing "near <landmark>".

The website's address prompt is the sheet's, word for word. The visible difference is the model: the sheet used gpt-3.5-turbo, and the website uses `order_encode_model_extract` (default gpt-4o-mini). A separate read-only check of the shadow-period data is confirming whether the model or the input caused "the sheet kept it, the website lost it"; its answer is in the reviewer's hands, and the fixes below do not depend on it, because they keep the purok in code whatever the model writes.

## Stories and cases
**PK-1 A purok or sitio the customer wrote is never lost (P1).** In every shape of input the encode reads (the form with parts, the one-line "Address:" form, chat only), the purok/sitio/zone the customer wrote (Purok N, Prk N, P-N, Sitio X, Zone N and the forms the code already knows) appears once in Address Line 1. For the AI path: the prompt names purok/sitio, house number, street, subdivision and landmark as parts to keep (the way Checker's name_addr prompt does), and after the AI answers, code adds a purok the source text has but the line lacks (reuse the matching 311 built for the form case). Record every source the code reads and how.
- H: one-line form "Address: Prk 5 Rizal St tapat ng chapel" and a fake AI answer "Rizal St, near chapel" → "Prk 5, Rizal St, near chapel" (or the equivalent compose gives).
- H: chat only, the customer writes "purok 3 lang po kami, malapit sa school", form without Purok line, fake AI line without the purok → the purok is added.
- N: the AI line already has "Purok 5" and the source says "Prk. 5" → it appears once.
- N: a placeholder ("N/A", "wala", "-") is never added.
- E: no purok anywhere → the output is the same as today (regression with today's expected value).

**PK-2 A purok/sitio that shares a place's name stays (P1).** When the Purok/Sitio value starts with a purok/sitio/zone word ("Sitio San Jose", "Purok Mabini"), it stays whole in Address Line 1 even when the rest equals the barangay, city or province. A bare value that only repeats the barangay, city or province (no purok/sitio word, nothing else) is stripped as today, since Address Line 1 never repeats them.
- H: Purok/Sitio "Sitio San Jose", barangay San Jose, Address "Rizal St" → the line has "Sitio San Jose" and "Rizal St".
- N: Purok/Sitio "San Jose", barangay San Jose → stripped as today.
- E: spec 312's address checks still pass for the H case (a sitio is a real address part, not location-only).

**PK-3 Every address build says what it kept and dropped (P1).** The address_line1 step records, without customer text beyond what the step log already stores: the shape, which parts were read, and for each part dropped, the reason (place name, duplicate of another part, placeholder, no room, cap). A "Purok N" miss can then be traced from the step log.
- H: a form whose purok is stripped as a place → the step names the part and "place".
- H: find the cause of the 12/64 "Purok N" misses with test fixtures built from the shapes you can reproduce, and fix it if it is in this code; if you cannot reproduce it, say so and leave the logging in place.

**PK-4 A landmark said only in the chat is kept (P2).** When the form has no Landmark line (or a placeholder), and the customer's own messages have one clear landmark phrase (near, malapit sa, tapat ng, likod ng, katabi ng, beside, in front of, followed by the place), it is added as "near <landmark>" with AddressLandmark's rule. When there are two or more different phrases, or none, nothing is added. Prefer missing one over adding a wrong one.
- H: form without Landmark, chat "tapat ng Mercury Drug" → "near Mercury Drug".
- N: chat "malapit lang po" with no place → nothing added.
- N: two different phrases → nothing added.

**PK-5 Dedupe and the cap never eat a part (P2).** `AddressLandmark::join` drops a part only when it is contained as whole words (word boundaries, case-insensitive) in another part. `compose` keeps the landmark when the line is near the cap, the way `apply` does (no_room: keep the line whole and do not cut it).
- H: house number "5" and street "15 Rizal St" → both kept.
- N: "Rizal St" and "15 Rizal St" → "Rizal St" dropped as a duplicate (as today).
- H: an Astra form line of 245 characters plus a landmark → the line is not cut, and the step says no_room.

## Decisions already made (don't reopen)
| Decision | Reason |
|---|---|
| Keep the purok in code, never trust the AI to keep it | The AI dropped it in 55–65% of orders; code composition (311, Astra) keeps it |
| Address Line 1 still never repeats a bare barangay, city or province | The J&T label carries those in their own fields |
| No change to the model setting in this spec | The fix must hold whatever model runs |
| Missing a chat landmark is better than adding a wrong one | A wrong landmark sends the rider to the wrong place |

## Constraints
- Same stack and style as 305 to 312. Keep comments in the file's language and style.
- No migration, no new settings, no change to Astra's own AI prompt.
- Do not re-encode or change existing orders (no backfill).
- Both sites run this code: nothing site-specific.

## Threat model and risk
- Untrusted: customer chat and form text, the AI's answer.
- Trusted: staff settings.
- Tier: medium. Risks: a wrong part added to the address, a barangay repeated in Address Line 1, a real address now held by 312's gates. Test all three.

## Allowed commands
composer install; vendor/bin/phpunit with Herd's PHP (targeted files, then the full suite); vendor/bin/pint --test on changed files if the repo uses pint; git add, git commit, git push -u origin fix/313-purok-landmark-kept.

## Done when
1. A test for every H, N and E case passes, and the full suite adds no new failures against b93234ec (run it there first and state the base count); list any red.
2. The result lists every input shape and source the encode reads for the address, the new prompt text, what each step log entry says, and the cause found (or not) for the "Purok N" misses.
3. The branch is pushed, with a Merge danger section: no migration; what staff see change (the purok and landmark in more orders' Address Line 1); how to revert (revert the commits); the files the Incepxion cherry-pick touches; and a read-only check a reviewer can run after the release (orders since the release with a purok or landmark in the source but not in Address Line 1, by shape and by the step's drop reason).

## Out of scope
Changing existing orders; the model setting; Astra's prompt; any other order field; TeleSMS.

## Budget
Medium job, wanted within about 2 hours. At most 2 attempts at the same failing step, then stop and report.
