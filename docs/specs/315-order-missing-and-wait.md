# 315 — The flow knows exactly what is missing in the address, and can wait for the encode

## Why
The owner wants the flow to ask a customer for the missing part of the address right after the order is encoded, while the order is still blank (staff mark CANNOT PROCEED only the next day). Today:
1. `order_hold_reason` says only "address", so the flow can only ask a general question ("barangay and town please"). The owner wants the exact question ("Anong barangay po?", "Anong bayan po?").
2. Encode order runs in the background (spec 143) and the flow goes to next at once, so the result is known only in a later sequence step after a guessed delay (5-10 minutes, Astra included). The owner wants an option to wait for the result at the Encode order step and continue as soon as it is known.

Spec 143 removed the old "Wait up to" because it suspended the flow up to 120 s and failed in sequence steps ("Encode order cannot wait in a sequence step"). The wait here is opt-in (default off) and must work in a main flow AND in a sequence step.

## Stories and cases
**OM-1 order_missing says exactly what the address lacks (P1).** A new order_* variable `order_missing`, computed when read (like the other order_* variables, from the same row), with one value:
- `` (blank): the row is final (PROCEED/waybill), not encoded yet, or the hold is not about the address;
- `barangay`: province and city are known and valid together, but the barangay is empty, not in the J&T list for that city, or ambiguous (R6: another barangay also named in the chat);
- `city`: province known, city empty or not in the J&T list for that province (barangay then cannot be judged);
- `province`: province empty, not in the J&T list, or contradicting what the customer wrote (R2);
- `address_line`: province, city and barangay are a valid J&T combination but Address Line 1 is not a real address line (AddressLine::isReal false / spec 312 rule);
- `full_address`: nothing usable (no place at all, R7/no address), or two or more of the above at once where province itself is missing.
Use the encode's own outputs and hold rule, Astra's final result when Astra ran, and the row's current fields, in that order; reuse the existing checks (Rules, MacroChecker maps, AddressLine) — do not add a new AI call. Listed in the editor's variable picker under Order with one-line help, and in ORDER_VAR_INFO.
- H: city + province valid, barangay blank → `barangay`.
- H: barangay not under that city → `barangay`; city not under that province → `city`.
- H: place valid, Address Line 1 "N/A" or only the barangay name → `address_line`.
- H: no place at all → `full_address`.
- N: PROCEED row → blank; hold reason phone/duplicate/price → blank.
- E: Astra fixed the place but Address Line 1 is still not real → `address_line`.

**OM-2 Encode order can wait for the result (P1).** The Encode order form gets a checkbox "Wait for the result (and Astra)" (default off) and a max wait in seconds (default 180, allowed 30-600). When on, the step suspends the run and resumes it at the same step as soon as the encode, and Astra when it is queued for that row, is finished, then goes to **next** with order_* (including order_missing) already reflecting the result. If the max wait passes first, it goes to a new port **timeout** (or next when timeout is not wired) and the background work continues as today. When off, behaviour is exactly spec 143's (no change for existing flows; old configs load unchanged).
- H: main flow, wait on: Upload → Encode order (wait) → Condition on order_status / order_missing sees the final result without any delay step.
- H: sequence step, wait on: the same works inside a sequence step (the 2026-10-25 failure must not happen).
- H: Astra runs (encode held) → resumes only after Astra finished; Astra off or not needed → resumes after the encode.
- N: max wait passes → port timeout (or next), note says so; the row is still encoded later in the background.
- N: wait off → next at once (spec 143 cases still pass).
- E: the customer writes while the run waits → handled the same way a waiting AI step handles it today (say which in the result); no duplicate encode (busy rule).
- E: the Test tab → nothing queued, no wait.
- E: the encode job fails / is lost → resume through timeout (or the existing stale rule), never stuck.

**OM-3 Everything is shown and editable (P2).** The Encode order block summary on the canvas shows "waits up to N s" when on; the help text explains wait vs background and the order_missing values; the timeout port is drawn only when wait is on.

## Decisions already made (don't reopen)
| Decision | Reason |
|---|---|
| Wait is opt-in, default off; background stays the default | Existing flows keep working; the owner wants to choose per flow |
| The wait must work in sequence steps too | The old wait failed there and was removed for it |
| order_missing reuses the encode/Validate/Astra checks, no new AI call | Same rules as the encoder; no extra cost |
| No change to Astra's prompt, the encoder's rules, or STATUS rules | Out of scope |

## Constraints
- Same stack and style as 137, 143 and 312-314. Keep comments in the file's language and style.
- No new settings table; a migration only if the resume needs a column that does not exist (prefer the existing AI-queue ticket / resume mechanism). If a migration is needed, it must be additive.
- Both sites run this code: nothing site-specific.
- Queued job classes: if any gains typed properties without defaults, say so in Merge danger (a release must drain them first).

## Threat model and risk
- Untrusted: customer chat and form text; the AI's answers.
- Trusted: staff flow settings.
- Tier: medium. Risks: a run stuck waiting (covered by max wait and the stale rule), a duplicate encode, a wrong order_missing that makes the bot ask the wrong question (test every value), a change in behaviour for flows that do not use the wait (must be none).

## Allowed commands
composer install; vendor/bin/phpunit with Herd's PHP (targeted files, then the full suite in the background); vendor/bin/pint --test on changed files if the repo uses pint; npm run build if the editor's assets need it; git add, git commit, git push -u origin feat/315-order-missing-and-wait.

## Done when
1. A test for every H, N and E case passes, and the full suite adds no new failures against 3a27c554 (run it there first and state the base count); list any red.
2. The result lists: the exact rule for each order_missing value with the code it reuses; how the wait suspends and resumes (main flow and sequence step) and what happens on timeout, customer message, job failure; the editor changes.
3. The branch is pushed, with a Merge danger section: migrations (or none); queued job classes changed or not; what staff see change (a new checkbox and variable; no change when unused); how to revert; files the Incepxion cherry-pick touches; and a read-only check for after the release (runs that waited: count, average wait, timeouts; order_missing values seen).

## Out of scope
The address question flow itself (the owner builds it); Astra's prompt; the 4 AM held-order routine; deploying.

## Budget
Medium job, about 3 hours. At most 2 attempts at the same failing step, then stop and report.
