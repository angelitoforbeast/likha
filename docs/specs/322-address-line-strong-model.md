# 322 — Address Line 1 is written and checked by the strong model, and it is one of the checker codes

**Project:** Likha (Laravel). COD order encode from Messenger chats into macro_output, then J&T.
**Shape:** change · **Weight:** architectural · **Risk tier:** medium (business logic on a trusted path; customer chat text is untrusted input to a model)

## Why
Today the weak model (gpt-4o-mini) writes Address Line 1 (ADDRESS), or code builds it from the bot form (spec 311), and nothing checks it. Customers' purok, house numbers and landmarks were lost, and some lines were invented.

The checker codes (APP SCRIPT CHECKER) name only province, city and barangay. A missing address line ends as a plain "TO FIX". The flow then cannot tell what to ask the customer: `order_missing` has no value for TO FIX, so the flow fell through and sent "Order Confirmed" for an order that was not PROCEED.

A dry run of the new prompt on the strong model over 300 random PROCEED orders gave:
- purok kept 97.7%, numbers kept 95.1%, complete 99.3%;
- 0 words invented by the model;
- about $0.0002 and 3 s per order.

This spec makes the strong model the one that writes and checks Address Line 1, and makes Address Line 1 a checker code. The bot can then ask for exactly what is missing.

## Stories
Add these to `qa/stories.md` under `## Slice 322 – Address Line 1 written and checked by the strong model`, in the slice 315 format. Case IDs are `S-322.N.M`.

### S-322.1 The strong model writes Address Line 1, the weak model keeps the rest (P1)
As the shop owner, I want the strong model to write the customer's street line, so that J&T gets a usable address.
Independent test: encode one order whose chat has a street, purok and landmark. ADDRESS is the strong model's line. PROVINCE, CITY, BARANGAY, FULL NAME and PHONE are still the weak path's.

| Case | Type | Given / When / Then |
|---|---|---|
| S-322.1.1 | happy | Given a chat with a street, purok and landmark, when encoded, then ADDRESS is the strong model's line from the tested prompt. PROVINCE, CITY, BARANGAY, FULL NAME and PHONE come from the existing path. The weak model's address-line call is not made. |
| S-322.1.2 | happy | Given a bot form with address parts (the spec 311 path), when encoded, then the strong model still writes the line, for every order. The form is in its input as "BOT FORM". |
| S-322.1.3 | negative | Given the strong model returns the order's phone, or any phone-like number, inside the line, when post-checked, then the phone is stripped. If nothing real is left (`AddressLine::isReal`), the order gets an Address Line code and is not PROCEED. |
| S-322.1.4 | negative | Given the model returns blank, "N/A", a place name only, or complete=false, then ADDRESS is not a real line and the order gets an Address Line code. There is no fallback to the old or weak-model ADDRESS, even when that one looks real. |
| S-322.1.5 | negative | Given the strong-model call fails, times out or returns invalid JSON, when encoding, then it is retried once. If it fails again, the order gets an Address Line code. It is never PROCEED and never stuck. |
| S-322.1.6 | edge | Given Filipino or non-ASCII text ("Blk 5 Lot 3, Purok Maligaya, tapat ng simbahan, Peñafrancia"), then the accents and words survive. |
| S-322.1.7 | edge | Given an empty chat, a very long chat or a line over the column limit, then there is no error. A blank line gives the code, and a long line is cut as today. |
| S-322.1.8 | edge | Given an encode already in flight, or an ADDRESS kept by staff (`edited_address` or the existing equivalent), then there is no second paid call and the staff's ADDRESS is not overwritten. |

### S-322.2 Address Line 1 is a checker code: 16 cases (P1)
As staff, I want the code to name every wrong part, so that I know what to fix.
Independent test: for each of the 16 combinations of province, city, barangay and address line, the written code is the exact spelling below. The code is ✅ only when all four are right.

Spelling (place words keep the existing order and wording, "Address Line" is appended last):
- the 7 existing codes stay as they are: `Barangay`, `City`, `Province`, `City and Barangay`, `Province and City`, `Province and Barangay`, `Full Address`;
- the new codes are `Address Line`, `Province and Address Line`, `City and Address Line`, `Barangay and Address Line`, `Province and City and Address Line`, `Province and Barangay and Address Line`, `City and Barangay and Address Line`, `Full Address and Address Line`.
- The token is exactly "Address Line". No reader may match the bare word "address", because "Full Address" contains it.

| Case | Type | Given / When / Then |
|---|---|---|
| S-322.2.1 | happy | Given only Address Line 1 is wrong, then the code is exactly `Address Line`, STATUS is blank, and the code is saved untruncated. |
| S-322.2.2 | happy | Given all four parts are right, then the code is ✅ and STATUS is PROCEED. |
| S-322.2.3 | happy | Given each of the other 14 combinations (a data set), then the code is the exact string from the list. |
| S-322.2.4 | negative | Given a wrong place and a good line, then the code is the old place word, without "Address Line". |
| S-322.2.5 | negative | Given a missing line plus a phone, name, duplicate or blacklist problem, then the Address Line code (or place-and-address-line code) wins, because the bot can ask for it. The other reason stays readable in AI ANALYZE. |
| S-322.2.6 | edge | Given a rule hold (R2, R4 or R6) plus a missing line, then the code is the place word plus "Address Line", not TO FIX. |
| S-322.2.7 | edge | Given the same facts, then every writer produces the same string: Encoder, LiveOrder (proceed and values), classic MacroChecker, AstraAddressRules, and Validate / Validate 1 on a ✅ row with no real address (no more TO FIX for that). |
| S-322.2.8 | edge | Given the longest code (29 characters), then it survives Astra's 60-character cut, the column and `ai_checker_logs.final_code`. |

### S-322.3 Without a complete Address Line 1 the order is not proceeded, and the flow knows what to ask (P1)
As the owner, I want only complete orders confirmed, and the bot to ask everything that is missing in one message.
Independent test: encode an order with a good place and no street line. STATUS is blank, the code is `Address Line`, and `order_missing` is `address_line`.

`order_missing` values:
- single codes keep today's values: `barangay`, `city`, `province`, `full_address`;
- `Address Line` → `address_line`;
- the combined codes carry both parts, so the bot can ask both at once ("ano pong barangay nyo, at saan po kayo malapit?"):
  - `Barangay and Address Line` → `barangay_address_line`
  - `City and Address Line` and `City and Barangay and Address Line` → `city_address_line`
  - `Province and Address Line` → `province_address_line`
  - `Province and City and Address Line`, `Province and Barangay and Address Line` and `Full Address and Address Line` → `full_address_address_line`

  These follow how the existing WORDS map groups the place codes.
- TO FIX for any other reason (phone, name, duplicate, shop details) stays blank, so the flow takes its else branch.

| Case | Type | Given / When / Then |
|---|---|---|
| S-322.3.1 | happy | Given the code `Address Line`, when the flow reads the row, then `order_checker` = `Address Line` and `order_missing` = `address_line`. |
| S-322.3.2 | happy | Given each of the 8 new codes, then `order_missing` is the value from the list above. |
| S-322.3.3 | happy | Given each of the 7 existing place codes, then `order_missing` is unchanged (regression of OrderMissingTest). |
| S-322.3.4 | negative | Given TO FIX or TO FIX - SHOP DETAILS for a non-address reason, then `order_missing` is blank. |
| S-322.3.5 | negative | Given a PROCEED or final row (with a waybill), then `order_missing` is blank. |
| S-322.3.6 | edge | Given the customer answers with a street line and the row is re-encoded, then the code moves to ✅ and STATUS to PROCEED, and no old code is left. |
| S-322.3.7 | edge | Given a row from before this change (TO FIX, AI ANALYZE "HOLD R7: no address line", no new encode), then `order_missing` = `address_line`. |
| S-322.3.8 | edge | Given a wait-for-result encode step, then the condition sees the new code and `order_missing` without a delay step (re-run the 315 case). |
| S-322.3.9 | edge | Given the flow variable help text (ChatbotFlowController, editor.blade.php), then it lists the new codes and the new order_missing values. |

### S-322.4 Astra and the night run skip rows where only Address Line 1 is wrong (P1)
As the owner, I want no paid Astra call that cannot help: Astra fixes places, not the customer's street.
Independent test: a row coded exactly `Address Line` gets no Astra call from the encode, the night run or the Astra buttons.

| Case | Type | Given / When / Then |
|---|---|---|
| S-322.4.1 | happy | Given the encode result `Address Line`, when afterEncode runs, then RunEncodeAstra is not dispatched, and a note says why. |
| S-322.4.2 | happy | Given the night run, then rows coded exactly `Address Line` are not selected, and the night summary still works. |
| S-322.4.3 | happy | Given a row coded `Barangay and Address Line`, then Astra still runs on the barangay. |
| S-322.4.4 | negative | Given Astra fixes the place on a "… and Address Line" row, then it never writes PROCEED. The result code becomes `Address Line`, and the strong model's line is kept. |
| S-322.4.5 | negative | Given the manual Astra buttons (all, and scope=blank), then rows coded exactly `Address Line` are not selected. |
| S-322.4.6 | edge | Given the kill switch `order_encode_spot_astra` is off, then nothing else changes for these rows. |
| S-322.4.7 | edge | Given staff fix ADDRESS by hand on a row coded `Address Line`, then the code stays until it is re-checked (as TO FIX does today), and Validate does not pick it as a candidate. |

### S-322.5 Checker 1 shows the new codes (P2)
| Case | Type | Given / When / Then |
|---|---|---|
| S-322.5.1 | happy | Given `Address Line`, then only the ADDRESS cell is red. |
| S-322.5.2 | happy | Given `Barangay and Address Line`, then BARANGAY and ADDRESS are red. |
| S-322.5.3 | happy | Given `Full Address and Address Line`, then PROVINCE, CITY, BARANGAY and ADDRESS are red. The "full address" early return must not hide ADDRESS. |
| S-322.5.4 | negative | Given the old `Full Address`, then ADDRESS is not red. |
| S-322.5.5 | negative | Given ✅ or blank, then no cell is red. |
| S-322.5.6 | edge | Given the To Fix filter, then every new code is in it and ✅ is not. |

### S-322.6 Off, shadow, live (P1)
As the owner, I want proof on old orders before the new line decides anything.
One setting, `order_encode_address_line_model`, with the values `off` | `shadow` | `live`, read the way the other order_encode settings are read.
- It ships as `off`.
- Same setting and values on every site; nothing hard-coded.

| Case | Type | Given / When / Then |
|---|---|---|
| S-322.6.1 | happy | Given `off`, then behaviour is exactly as before and no new code is ever written (existing tests stay green). |
| S-322.6.2 | happy | Given `shadow`, then the strong model runs and its line, complete flag and would-be code are saved on the encode record (order_encodes or its existing JSON), and macro_output is untouched. |
| S-322.6.3 | happy | Given `live`, then S-322.1 to S-322.5 apply. |
| S-322.6.4 | happy | Given an artisan command `order-encode:address-line-backtest {--limit=} {--from=} {--to=}`, when run, then for each old order it calls the strong model and prints the old ADDRESS, the new line, complete, the would-be code, and the counts and total cost. It writes nothing to the database. |
| S-322.6.5 | edge | Given compare-final against the sheet, then the new codes are reported as their own group, not as drift. |

### S-322.7 Classic paths agree (P2)
| Case | Type | Given / When / Then |
|---|---|---|
| S-322.7.1 | happy | Given classic AI Checker on a row with no address line, then the code is the new one, not TO FIX (when the setting is `live`). |
| S-322.7.2 | negative | Given a real TO FIX (phone, name, duplicate, shop details) with a good line, then it stays TO FIX. |

**Tests:** write one failing test per case first, named after its case ID, at the seam the case describes. Expected values come from the case, never recomputed the way the code does it. If the code shows a gap that no case covers, write it under Rulings and ask before building it.

## Constraints
**Decisions already made** (settled with the owner; do not reopen):

| Topic | Decision |
|---|---|
| Who writes Address Line 1 | The strong model (the model Astra uses), with the tested prompt and the phone strip, for every order. The weak model keeps province, city, barangay, name and phone. |
| Fallback | None. No complete line from the strong model means an Address Line code, and the bot asks the customer. |
| Codes | Address Line joins the codes: 16 cases. Spelling as above. |
| Combined codes | The bot asks both parts in one message, so order_missing carries the combination. |
| Address line plus phone or name wrong | The Address Line code wins; the other reason stays in AI ANALYZE. |
| Other TO FIX | Stays TO FIX with a blank order_missing (the flow's else branch). |
| Model failure | One retry, then the Address Line code. Never PROCEED, never stuck. |
| Astra | Skipped when only Address Line is wrong (encode, night run, buttons). |
| Rollout | Ships `off`. Backtest, then shadow, then live, on the owner's word. Likha first, then the same on Incepxion. |
| Migrations | None, unless the encode record has no place for the shadow result. Then one small additive migration, explained under Rulings. |

**Threat model.**
- Untrusted: customer chat text (all_user_input, CXD) sent to the model, and the model's output. Treat both as data. Validate the JSON against the schema and never execute or interpolate it into SQL.
- Trusted: settings, repo files, the owner's inputs.
- A major finding needs a one-line realistic scenario. Fix loops stop after two.

**Rules**
- Same stack and style as recent specs. Reuse AstraEncoder's model setting and key source; never a new secret.
- Do not change what province, city and barangay codes mean, or the Astra place logic, except the skips and the "… and Address Line" result above.
- No flow graph changes. Flow 33 is edited and published by the owner.

## Allowed commands
- composer install
- vendor/bin/phpunit with Herd's PHP: targeted runs, then the full suite in the background
- vendor/bin/pint --test on changed files, if the repo uses pint
- git add, git commit, git push -u origin fix/322-address-line-strong-model

## Budget
- Attempts: at most 2 tries at the same failing step, then stop and report.
- Size: large job, about 4 hours. If it is turning out much bigger, stop and report first.

## Done when
1. A test for every case passes, each named after its case ID. The full suite adds no new failures against 0c9c0cce: run it there first, state the base count, and list any red test.
2. The result has a red line (test name, first failure line) for each slice, watched before the code.
3. The result lists every reader and writer of APP SCRIPT CHECKER and order_missing you changed, and the ones you checked and left alone, with file:line.
4. `qa/stories.md` has the slice, with "Last run" filled.
5. The branch is pushed. The result's Merge danger section covers:
   - migration (none or which);
   - the new setting and its default `off`;
   - the cost per order in live mode;
   - what staff see change: new codes, the red ADDRESS cell;
   - that flow 33 needs condition rows for the new order_missing values, and that its else branch must not send "Order Confirmed" before `live` is turned on;
   - how to revert (setting `off`, then the revert commit);
   - the files the Incepxion cherry-pick touches;
   - a read-only check for after the release.

## Out of scope
- Separate TO FIX codes for phone, name and duplicate.
- Flow 33 edits, and the double "Order Confirmed".
- Changing the weak model's other fields.
- Turning the setting on.

## Report back
Fill in the result, commit it, and push the branch. Then report what shipped, the full suite base vs branch, every ruling (`Ruling: <decision> — <why> — <cost if wrong>`) and the merge danger.
