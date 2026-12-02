# 347 result: Astra checks the address it read (with amendments 1 to 5)

**Nothing is stopped. Amendment 5 settles amendment 4's stop:** C1, C2 and B4 are accepted limits, under one rule for overlaps between a load and its write. The write-back now also leaves a newer edit history alone.
Since amendment 4, the only product change is that condition, with its comment. The sequences, the 1,728 cases, the 98 flows and the 76 cases weren't run again, because an independent review compares the sends of the final code.

Everything was built and tested locally on both sites. Nothing was pushed, deployed or released. **The full suites weren't run on this code:** they run
on the release candidate, after it's rebuilt on what's live. The first spec of this slice (`347-keep-place-code.md` and its amendments) was replaced
and not built.

| Site | Branch | Base |
|---|---|---|
| Likha | `fix/347-keep-place-code` | `e93c7d86200df5e4fa1fb9091da1a48b4fc580ea` |
| Incepxion | `fix/347-astra-own-check-incx` | `1372303e01c1a79ee30ed80bcba086b8de81d9af` |

## The change

The three product files are byte-identical on both sites (`cmp`), and so are their base versions:

| File | Since the base | `8ad17df5` to `2afbf918` (amendment 3) | Since `2afbf918` (amendment 4) |
|---|---|---|---|
| `AstraAddressRules.php` | +131 -15 | +8 -2 | none (blob `6f549502e3ea8d4089fc561df378ae7aa15b60f1`) |
| `AstraEncoder.php` | +40 -8 | none | none (blob `446e2095c3472065137a5b9e3c3bf037529fda5b`) |
| `LiveOrder.php` | +93 -9 | +69 -11 | +5 -2, then +2 -2 in amendment 5 (the history condition and its comment) |

- **The check:** `decide()` has an optional callback. `ownCheck()` is the rule. `mapPlace()` and `barangayOf()` are `mapForm()`'s own steps, used by both.
  Only `processRow()` passes the callback, `placeUntouched()` (one query by primary key, seven columns).
- **Amendment 1:** one closure in `decide()` makes both texts. `cxd_summary` exists only when the own check gives the code, and `processRow()` uses it for
  the CXD block. AI ANALYZE has the new note.
- **Amendment 2, barangay:** it's confirmed when `confirmedByText()` or `mentions()` (of the list label or the form's wording) confirms it, in both rule sets.
- **Amendment 2, conflicts:** `noCityConflicts()` runs when the form has no city or none that matches.
- **Amendment 3, Forbeast:** amendment 2's rule (an unchanged encode with one of the three codes sends) is removed. When the own check gives the code, AI ANALYZE starts with
  `⚠ <code> (own check) · `. `LiveOrder` compares a row with this marker as if its code were `TO FIX`. That list of changes is the base's, and it alone decides the send and
  the answer. The marker and the code are cleaned up in the same conditional UPDATE. The marker's text is in both files, and a test checks that they match.

**Where the rulings needed a reading:**
- **Asking the mapper again without the form's province** (ruling 3) has no code of its own, because it can't change a result. In `mapResolvedToList()`, the province
  only adds candidates (the labels with a province prefix) or chooses between them, so a city that isn't found with it isn't found without it. A search
  of 34,713 made-up forms had 9,876 cities not found with the province. None was found without it. A test checks this too. A city that is found, but with
  a wrong province, was already `TO FIX`, except a city name that's unique in the whole list: `mapForm()`'s existing filing exception still accepts that.
- **`Novaliches, Cebu City` with Metro Manila:** `mapPlace()` accepts another province when the city name is unique in the list ("Cotabato City" under
  Maguindanao), and Cebu City is one of those. In `noCityConflicts()` only, a part's province is compared with the form's directly. So "Novaliches, Cotabato City" with
  Maguindanao also stays `TO FIX`.
- **Every part of a city with commas is checked, the first one too** ("Laguna, Novaliches" with Metro Manila). A part in more than one place counts as a conflict, as in `mapPlace()`.
  A city with no comma isn't split: "Laguna" as the city, with Metro Manila, still gives `City and Barangay`.
- **A new encode note when the marker stays** (a blank code, or staff changed the code): the note is written after the marker and a second `· `. When the marker is removed later, that
  note is restored exactly. Without this, the same note counted as a change again, and one extra send was made. A test sequence found it.
- **A stale marker:** the classic button can change the code and leave the marker. It doesn't count then, but it would again if a later encode wrote the marker's code.
  So an encode that writes a code removes any stale marker in the same UPDATE. This adds no UPDATE and no send.
- **A note that staff changed:** the page has no field for AI ANALYZE, but a hand-made request can change it. If the marker is still at the start, only ` (own check)` is removed and the staff
  text isn't touched. If the marker is gone, it doesn't count, and a send can be lost (below).
- **The row's code is in the removal UPDATE even when it doesn't change,** so the log can have `APP SCRIPT CHECKER|Barangay|Barangay`.
- **As before:** a province written another way counts as listed, "filled" and ✅ are checked after Astra's own writes, and with the new rules, high confidence
  and a full match in the form, the program already decides the place (S-347.2.1).

## The scheduled Macro import (settled by amendments 4 and 5)

`night:import macro` can start at two set times (01:00 and 02:00 by default), if its switch is on. The live switches weren't checked. The import has no row lock. It loads the row, then calls `$existing->update($data)`,
and Eloquent writes only the columns that differ from what it loaded. Spot Astra and the encodes hold the row lock, but that doesn't stop the import. Night Astra doesn't start while an import runs.
The import file is the same on both sites.

- **Amendment 4 settles amendment 3's stop.** Its ruling 1 fixes one overlap (B1 and B2), and its ruling 2 accepts the others it lists as limits.
- **Ruling 1's fix:** the added UPDATE (`TO FIX` written back, with no other change) also requires that APP SCRIPT CHECKER and AI ANALYZE still have the loaded values. If not, nothing is written or logged, the answer is true and nothing is sent.
  It's the same single UPDATE, with no extra read or lock. Every other write has the same SQL as before.
- **Case 3's reason, corrected:** case 3 of amendment 3's result is B1 here. The base makes no UPDATE there, but the head did. Its condition checked only STATUS, so it replaced the import's newer code and note with
  values based on the older ones it had loaded. The earlier result also said that another change in the same encode might leave no difference. **B3 shows that this isn't always true.**
- **C1 and C2:** an encode writes between the import's load and its write. Amendment 4 stopped here. Amendment 5 accepts them under its ruling 2: another writer writes between one writer's load and its write, with no AI call in between, and the added write-back doesn't replace a newer code, note or edit history.
  **Outside this rule, and still a stop:** any difference without an overlap, and one caused by a write during spot or night Astra's AI call. The Astra button stays a recorded staff limit.

**The overlaps, run with the real import, Astra and encode code.** There are 10 cases. Each ran with both methods and both endings (two later encodes, or one late encode after a newer upload), so 40 in all. Both sites have the same results.
The other process ran at the exact point between the load and the write. It ran in the same process, so two processes never wrote at once. "Later sends" are for two encodes, then for one late encode. `✅ …` is the base's note
and `⚠ …` is the head's, after `⚠ Barangay` (`(own check)` is written where it's still there). "Upload" in the last column is the newer upload's data, and "late" is the late encode's older data.

| Case | Row after the overlap, base → head | Later sends, base → head | Row at the end, base → head | Data kept after the late encode, base → head |
|---|---|---|---|---|
| **A1:** the row has `TO FIX` and a note. Astra writes between the import's load and write (the sheet has `TO FIX`, `x`) | `TO FIX`, `x` → `Barangay`, `x` | `[1,0]` and `[1]` → `[0,0]` and `[0]`: **missing** | `Barangay`, `x` on both | late → upload |
| **A2:** as A1, but the row has `Barangay` and the sheet has `Barangay`, `x` | `TO FIX`, `x` → `Barangay`, `x` | `[1,0]` and `[1]` → `[0,0]` and `[0]`: **missing** | `Barangay`, `x` on both | late → upload |
| **A3:** as A1, but the row's note is blank and the sheet has `Barangay` and a blank note | `Barangay`, `✅ …` → `Barangay`, `⚠ … (own check)` | `[0,0]` and `[0]` → `[1,0]` and `[1]`: **extra** | `Barangay`, `✅ …` → `Barangay`, `⚠ …` | **upload → late** |
| **A4:** as A3, but the sheet has `City` | `City`, `✅ …` → `City`, `⚠ … (own check)` | the same | `City`, `✅ …` → `City`, `⚠ … (own check)` | the same |
| **B1:** the import (`Barangay`, `x`) writes between the load and write of an encode with `TO FIX` and no other change | `Barangay`, `x` on both | the same | the same | the same |
| **B2:** as B1, but the sheet has `City`, `x` | `City`, `x` on both | the same | the same | the same |
| **B3:** as B1, but the encode also has another address | `Barangay`, `x` → `TO FIX`, `⚠ …` | `[0,0]` and `[0]` → `[1,0]` and `[1]`: **extra** | `Barangay`, `x` → `Barangay`, `⚠ …` | **upload → late** |
| **B4:** the import (`City`, `x`) writes between the load and write of an encode with `Barangay`. The later encodes have `Barangay` and the remark `x` | `Barangay`, `x` → `Barangay`, `⚠ …` | `[0,0]` and `[0]` → `[1,0]` and `[1]`: **extra** | `Barangay`, `x` on both | **upload → late** |
| **C1:** an encode with `Barangay` writes between the import's load of a marked row and its write (the sheet has `TO FIX`, `x`) | `Barangay`, `x` → `TO FIX`, `x` | `[0,0]` and `[0]` → `[1,0]` and `[1]`: **extra** | `Barangay`, `x` on both | **upload → late** |
| **C2:** as C1, but the encode has `City` and the sheet has `Barangay`, `x` | `Barangay`, `x` → `City`, `x` | `[1,0]` and `[1]` → `[0,0]` and `[0]`: **missing** | `City`, `x` on both | late → upload |

- **The overlap itself:** every import answered `done, updated 1, inserted 0`. The sends and answers during the overlap are the same on both sides: no send in A1 to A4, B1 and B2, one in B3 to C2, and every encode in B1 to C2 answers true.
  Every later encode answers true on both sides too.
- **Data kept after two later encodes:** A1 and A2 keep the first one's on the base and none on the head. A3 keeps none on the base and the first one's on the head. B3, B4 and C1 keep the overlap encode's on the base and the first later one's on the head, and C2 is the reverse.
  A4, B1 and B2 keep none on both sides.
- **Accepted (amendment 5, ruling 2):** every case in this table that differs: A1, A2, A3, A4 (the note only), B3, B4, C1 and C2.
- **These overlaps can cause missing sends and extra sends.** With an extra send, **a late encode could then replace newer Forbeast data,** as A3, B3, B4 and C1 show. Nobody has measured how often these overlaps happen.
- **The gap is only between one process's load and its write,** with no AI call in between. Its length wasn't measured. Spot and night Astra write the code and the note together, so their AI call doesn't cause a partial write.
- **A staff edit in the same gap is fixed (amendment 5):** the write-back also requires that HISTORICAL LOGS still has the loaded value, so a staff edit's value and log line stay. Tests cover an empty (null) history, an empty string and one with lines.
- **The three conditions use the database's normal `=`.** With some MySQL collations, text that differs only in case, accents, trailing spaces or some symbols counts as the same, and the write-back could then replace such a change. The app's default is `utf8mb4_unicode_ci`.
  The conditions ran only on SQLite. **Check the live collation before the release** (below). No raw or binary comparison was added, as amendment 5 says.

## Tests first

| Commit | Failed first | Why |
|---|---|---|
| `546d6a79` (the first version) | 63 of 94 | today's code or note, or the callback wasn't called |
| `79a3bebc` (amendment 1) | 42 | CXD had the new note, or `decide()` had no separate text |
| `4c4cc37f` (amendment 2) | 41 | 28 rule cases, 1 changed test and 12 Forbeast tests. In the Forbeast comparison, the base's row made its send and the head's row made none |
| `a42ec5e8` (amendment 3) | 78 | 36 Forbeast tests (1 was an error: the marker's constant didn't exist), 3 in `AstraOwnCheckTest` and 39 in `AstraOwnCheckRunTest`. There was no marker, and amendment 2's extra sends were still there |
| `9b7f4536` (amendment 3, the stale marker) | 6 | a stale marker counted again |
| `e5b1211c` (amendment 5) | 6 | 4 new tests: the write-back replaced a staff edit's history. 2 existing data sets: the SQL didn't check the history |
| `e8b68491` (amendment 4) | 8 | 6 new tests: the write-back replaced the import's values. 2 existing tests: its SQL didn't have the new conditions |

These are the Likha commits. The old `LiveOrder` test (S-347.2.8) and the two missing `mentions` tests passed at once, because that code didn't change. The broken versions below check the `mentions` tests.
The final 347 tests: 67 (`AstraOwnCheckReviewTest`), 52 (`AstraOwnCheckTest`), 69 (`AstraOwnCheckRunTest`), 78 (`AstraOwnCheckForbeastTest`) and 12 (`AstraOwnCheckOrderTest`), 278 in all. Amendment 5 added 6 Forbeast tests. 2 of them check that the write-back still works and passed at once.
Amendment 4 added 20 Forbeast tests. 6 failed first. The other 14 passed at once: 6 check that the write-back still works and that the other writes aren't refused, and 8 are for the two mutations that survived before.

**Changed tests** (each checks exactly what a rule here changes):
- `AstraAddressRulesTest::test_S_28_5_*`, "a province not on the list": old `TO FIX`, new `Full Address` (S-347.1.2 and 1.7). Amendment 1 only added a missing space.
- `AstraOwnCheckRunTest::test_S_347_1_1_the_row_*`: CXD had to contain `Check: ` and the AI ANALYZE text (`⚠ Barangay · …`). It now has to contain today's
  `Check: ✅ METRO-MANILA / QUEZON-CITY / ALICIA (existing, hindi nakumpirma ni Astra) · 👤 … · TO FIX` (amendment 1).
- `AstraOwnCheckTest::test_S_347_1_3_each_rule_set_uses_the_text_check_of_its_guard`, now `…either_text_check_is_enough_in_both_rule_sets`: the new rules' result was `Barangay`,
  and is now `TO FIX` (ruling 2).
- **Amendment 3:** the start of AI ANALYZE in `AstraOwnCheckTest` (`S_347_3`) and `AstraOwnCheckRunTest` (`S_347_3` and `S_347_1_1`): old `⚠ <code> · `, new `⚠ <code> (own check) · `. Amendment 2's `S_347_2_7` send tests
  (an unchanged encode with one of the three codes sends) are replaced. The imported order's first send: old, the encode changed nothing and the log was empty. New, the note starts with
  `⚠ Full Address (own check) · ` before the encode and `⚠ Full Address · ` after it. There's still exactly one send.
- **Amendment 4:** `test_S_347_2_7_the_only_added_update_writes_to_fix_back` checks the write-back's exact SQL. Old: it ended with `and ("STATUS" is null or TRIM("STATUS") = '')`. New: after that, it also has
  `and ("APP SCRIPT CHECKER" = ? and "AI ANALYZE" = ?)`. The checks of the other writes' SQL didn't change.
- **Amendment 5:** the same test. Old: `and ("APP SCRIPT CHECKER" = ? and "AI ANALYZE" = ?)`. New: `and ("APP SCRIPT CHECKER" = ? and "AI ANALYZE" = ? and "HISTORICAL LOGS" is null)`. The history is null in that test.

## Checks of amendment 5

They ran on Likha `edd6bde8` and Incepxion `7d8c693e`, which have the final product and test files. Later commits change only docs.
- **The import overlaps, base against head:** all 40 runs per site (10 cases, both methods and both endings) have the same results as in amendment 4, on both sites. B1 and B2 still match the base.
- **Conditions removed, one at a time (Likha):** 8 changes to `LiveOrder`, all caught: the history condition removed, and amendment 4's seven changes to the write-back again (no condition, no code condition, no note condition, the conditions on every write, only on the other writes, left out of the SQL, and a refused write-back answering false). An unchanged copy passes.
- **All five 347 test files and all related test files,** one file at a time, SQLite only. The full suites weren't run. Likha has 95 files and 2,182 tests. Incepxion has 92 files and 2,118 tests. 0 files fail.
- **Where the other checks last ran:**
  - The sequences, the 1,728 cases, the 98 flows, the 76 cases and the new `LiveOrder` with the old Astra files ran on Likha `4816445e` and Incepxion `f8da385d` (amendment 4).
  - `decide()` ran on Likha `ac113f2b`, and the CXD cases ran on Likha `ac113f2b` and Incepxion `dd189c13` (amendment 3).
  - Since `4816445e`, `git diff` shows only the history condition and its comment in `LiveOrder.php`. Both Astra blobs are unchanged.

## Checks of amendment 4

They ran on Likha `4816445e` and Incepxion `f8da385d`, which have the final product and test files. Later commits change only docs. Base and head ran in separate processes, and each side used its own real Astra.

| Check, base against head | Likha | Incepxion |
|---|---|---|
| Random sequences | 3,000 sequences: 4,539 sends on each side | 1,500 sequences: 2,296 sends on each side |
| 1,728 cases | 861 sends on each side | 861 sends on each side |
| 98 flows (536 steps; sends only) | 262 sends on each side, all identical | 262 sends on each side, all identical |
| 76 ruling 3 cases | the same as in amendment 3 | the same as in amendment 3 |
| The new `LiveOrder` with the old Astra files, random sequences | 4,539 sends on each side, no difference at all | 2,296 sends on each side, no difference at all |

- **Missing, extra and different sends are 0 in the sequences, the cases and the flows.** In the sequences and the cases, the bodies, answers, send states and kept data match too. Their only other difference is `updated_at`, from the write-back
  (31 sequences on Likha, 17 on Incepxion and 123 cases on each site). The differences in the 76 cases are the ones already recorded below.
- **Conditions removed, one at a time (Likha):** 9 changes to `LiveOrder`, all caught. They are: both new conditions removed, only the code's removed, only the note's removed, the conditions on every write, the conditions only on the other writes,
  the conditions left out of the SQL, a refused write-back answering false, and **both mutations that survived in amendment 3.** "A refused write answers true" fails 2 tests, and "the marker is kept on the hold of `proceed()`" fails 6. An unchanged copy passes.
  `S_347_2_8` was left out, as in amendment 3. The old `proceed()` test missed its mutation because it ran two encodes, and the second one removed the marker.
- **Not run again:** `decide()`, the CXD cases, `mapForm()`, the false questions and the cost checks. Both Astra files have the same blobs as before. The night, CXD and other whole-path comparisons below are from amendment 3, so they ran before this `LiveOrder` change.
  The eight mixes weren't run again either, except for the new `LiveOrder` with both old Astra files.

**Related tests,** one file at a time, SQLite only. The full suites weren't run:

| Site | Commit | Files | Tests | Failing files |
|---|---|---|---|---|
| Likha | `4816445e` | 95 of 95 | 2,176 | 0 |
| Incepxion | `f8da385d` | 92 of 92 | 2,112 | 0 |

## Checks of amendment 3

**This section describes the code before amendment 4.** The checks above replace its Forbeast numbers and related-test totals.

Base and head ran in separate processes, each with its own copies of the three files, and each side used its own real Astra. Every script forced in-memory SQLite before the app started and refused any other database.
The Likha comparisons ran on `ac113f2b`, and Incepxion's on `dd189c13`. Its product files are the same. Later Likha commits change only docs.

**Forbeast, base against head.** Only `version` is left out when bodies are compared.

| Check | Sends, base and head | Missing | Extra | Other bodies, answers, states or kept data |
|---|---|---|---|---|
| Likha, 3,000 random sequences | 4,539 and 4,539 | 0 | 0 | 0 |
| Likha, 1,728 cases | 861 and 861 | 0 | 0 | 0 |
| Incepxion, 1,500 random sequences | 2,296 and 2,296 | 0 | 0 | 0 |
| Incepxion, 1,728 cases | 861 and 861 | 0 | 0 | 0 |

- **The 98 flows (536 steps)** have 262 sends on each side, on both sites. All 98 have identical sends. This check doesn't compare the kept data or the answers.
- On the head, the sequences had 2,248 marked rows on Likha and 1,133 on Incepxion. 2,763 and 1,436 encodes ran on marked rows, and `TO FIX` was written back 334 and 174 times.
- **The only other difference in the sequences and the cases is the row's `updated_at`:** 31 sequences on Likha, 17 on Incepxion and 123 cases on each site. In an earlier trial of 60 sequences, `8ad17df5`
  had 5 extra sends and 1 case with other kept data, so this comparison can find the problem.
- **Refused writes** (a STATUS set after the load, a STATUS of spaces, tabs or line breaks, a waybill, and a deleted row) send nothing in the committed tests.
- **The fake Forbeast follows the version rule** of `SiteOrderController` at `0e1646cb`: the first body creates the order, a higher version replaces the data, the same one is a duplicate and a lower one is stale.
  It doesn't copy the rest of Forbeast, such as its sign-in or checks.

**Other writers (ruling 3), with the real code.** 76 cases on each site, with the same results. Two unchanged encodes follow each event, or one late encode after a newer upload. "Sends" are for the two encodes, base → head.

| Who | Event | Result |
|---|---|---|
| Automatic, with nothing between a load and its write | nothing; Astra again (the same code, another code, every part passes, cancel); the Macro import (the same code with no note, `TO FIX` with a note, or another code) | the same sends and kept data. After Astra again, the answer shown can be the place code instead of `TO FIX` |
| Staff | Validate 1; the classic button with another code; the Astra button with one encode during its AI call | the same |
| **Staff** | **the classic button gives the code that the row already has** (tested with `City and Barangay`), so the marker stays | `[0,0]` → `[1,0]`. **The late encode's older data replaces the newer data** |
| Hand-made request | `update-field` with another code, or a note that keeps the marker | the same |
| **Hand-made request** | `update-field` or a bulk update writes the same code | `[0,0]` → `[1,0]`. The late encode's older data replaces the newer data |
| **Hand-made request** | `update-field` or a bulk update changes the note and removes the marker | `[1,0]` → `[0,0]`: a missing send. In the late case, the base keeps the late encode's data and the head keeps the newer data |
| **A person puts the exact marker text and its code in the sheet** | the Macro import, manual or scheduled | `[0,0]` → `[1,0]`. The late encode's older data replaces the newer data |

- A person has to put that text in the sheet, but the scheduled import can then import it with no further action.
- From reading the code, the Likha import doesn't change the code or the note of existing rows.
- **The Astra button** has no row lock, and Eloquent writes only the changed columns after its AI call, so other sequences could differ. Only one was run. This needs a staff click.

**What reads the note or the log** (the same places on both sites, from a search of the code):
- **AI ANALYZE:** exports, the two imports, Astra, the encoder and `LiveOrder`. The export shows the marker. `OrderVars` looks for `HOLD R…` at the start of the note, and only when the row has no finished encode. A kept marker before that text would hide it,
  but from reading the code, a finished encode is normally used first. That fallback wasn't run with a kept marker.
- **HISTORICAL LOGS:** the orders page and the export show the new lines. The checker summary, the notes builder and `LiveOrder`'s staff check skip lines by "Likha encode".

**Queries and UPDATEs:** 366 of the 538 Astra runs on each site have one more query, the callback's read, and 172 have none. The `TO FIX` write-back on a marked row is the only added UPDATE. A test checks this.

**Repeated checks:**
- **`decide()`, 235,872 inputs on Likha:** without the marker, the output is byte-identical to `8ad17df5`'s. So PROCEED is still 5,234, as it was on both sides in amendment 2's comparison. The base wasn't run again.
- **CXD:** all 3,381 reader cases are the same on both sites.
- **The whole path and what happens next:** 272 scenarios and 908 steps on both sites. The only differences are the code, AI ANALYZE, the button's answer, logs and notes about the code, HISTORICAL LOGS, `order_checker` and
  `order_missing` (Likha only). The order fields, STATUS and PROCEED, AI calls and cost, TeleSMS and sequences match the base.
- **Not run again:** `mapForm()`, the false questions and the cost checks. The diff since `8ad17df5` in `AstraAddressRules` is only the marker's constant, the text of the note and comments, and `AstraEncoder` didn't change.

**Old and new files.** In one process, I tested all eight mixes of the base and new versions of the three files on both sites, with no errors. Only all three new files together give a place code and the marker. All the others give `TO FIX` with no marker and
the base's sends. With the old `LiveOrder`, the new Astra can't read `PLACE_EDIT_COLUMNS`, so it fails safely as `TO FIX`. A committed test checks this. **The new `LiveOrder` with both old Astra files matches the base exactly:**
4,539 sends in 3,000 sequences on Likha and 2,296 in 1,500 on Incepxion, with no difference at all.

**Across processes** (from reading the code), an old `LiveOrder` doesn't know the marker. On a marked row, an otherwise unchanged encode with the same code sends nothing, so **a send is lost**. An otherwise unchanged encode with `TO FIX`
changes the code, so it makes **an extra send** and leaves a stale marker. Old Astra with the new `LiveOrder` writes no new markers. Any markers already on rows still work, except in the cases above.

**Conditions removed, one at a time:** 52 one-line changes on Likha, loaded from copies so the worktree didn't change. They cover amendment 3 and the earlier ones for the note, CXD and `LiveOrder` that still apply. **50 are caught and 2 survive:**
- **"A refused write answers true"** survives all the tests that ran for it, including `ForbeastOrdersTest` and `OneRowPerDayTest`. It can change a result (`Runner`'s note). The base-against-head comparisons found no different answer, but no committed test catches it.
- **"The marker is kept on the hold of `proceed()`"** can change the text of the note, and no test catches it. I haven't shown that it can't change anything else.
- **Amendment 4 added tests that catch both** (above). In amendment 3, I didn't add any, because the code work had stopped. Three of the 50 weren't applied in the first run, because their text is in the file twice. They were caught in the second run. The unchanged copies passed in both runs. `test_S_347_2_8` was left out for
  `LiveOrder` changes only, because the harness loads a `LiveOrder` first, so that test would always fail. Searching only the chat, the chat and history, or the chat and customer blocks in `mentions` is caught each time.

**Related tests,** one file at a time, SQLite only, on the final product and test files:

| Site | Commit | Files | Tests | Failing files |
|---|---|---|---|---|
| Likha | `0250aa21` | 95 of 95 | 2,156 | 0 |
| Incepxion | `dd189c13` | 92 of 92 | 2,092 | 0 |

In amendment 3, only this result file changed after these commits.

## Checks from amendment 2

These ran on `eef79720`, which has the same product files as `8ad17df5`. Its Forbeast results aren't listed here, because its rule was replaced.

**`decide()`:** all 235,872 inputs have exactly the code the spec and ruling 3 give. PROCEED is 5,234 on both sides. The fields, gate calls, verdict and replay block match the base,
and the text for CXD is identical for every input. 6,102 changed, all from `TO FIX`:

| New code | Why | Inputs |
|---|---|---|
| `Barangay` | the barangay is blank or has no single match | 3,192 |
| `Barangay` | no text confirms it | 1,086 |
| `City and Barangay` | no city, the province is in the list | 1,248 |
| `Full Address` | no city, the province is blank or not in the list | 576 |

3,792 differ from `648d741c`, all back to `TO FIX` by ruling 3: 2,448 because Astra's line has a city, and 1,344 because its province doesn't match the form's. No other input differs.
These inputs don't cover ruling 2, which is covered by its own tests, the false questions and the replies below. All 21,576 `mapForm()` results are the same as the base's.

**False questions, with the same made-up texts.** This isn't a live forecast. At the base, every text gives `TO FIX`, so it has 0 place codes. Place codes, old / new rules:

| Spelling | Texts per rule set | Base | `648d741c` | Final |
|---|---|---|---|---|
| Exact, with "Brgy" | 2,500 | 0 / 0 | 62 / 33 | 4 / 4 |
| Exact, without "Brgy" | 2,500 | 0 / 0 | 62 / 36 | 4 / 4 |
| Title case, no hyphens | 600 | 0 / 0 | 13 / 9 | 0 / 0 |
| No "City" | 600 | 0 / 0 | 26 / 28 | 3 / 3 |
| No province | 600 | 0 / 0 | 12 / 9 | 0 / 0 |
| No parentheses | 600 | 0 / 0 | 115 / 26 | 13 / 13 |
| Shortened (Sta., Sto., Gen., Pob.) | 600 | 0 / 0 | 4 / 13 | 4 / 4 |
| N for Ñ, or Ñ for N | 308 | 0 / 0 | 2 / 2 | 2 / 2 |
| Roman numeral or digit | 600 | 0 / 0 | 173 / 44 | 16 / 16 |
| One letter missing in the barangay | 600 | 0 / 0 | 533 / 535 | 532 / 532 |
| One letter missing in the city | 600 | 0 / 0 | 597 / 597 | 597 / 597 |
| **"Manila" for a Manila district** | 600 | 0 / 0 | 600 / 600 | 600 / 600 |

The last two rows give `City and Barangay`; the others give `Barangay`. Every change from `648d741c` in this table is ruling 2. Over all 43,152 lines written exactly with "Brgy", place codes fell
from 741 / 616 to 81 / 81. 80 of those are two labels of one city with the same normalized name. The other is `RIZAL|JALA-JALA|FIRST (SPECIAL) DISTRICT (POB.)`, which neither text check finds.

**Cost:** on this busier PC, the slowest `decide()` with today's guard took 175 ms. The own check alone took up to 192 ms, and the guard followed by the own check up to 279 ms (three 60,000-character texts). The own
check can now run a second text search. A 2,000,000-character form value took 8 ms, and a form with 60 commas 1.4 ms.

**Repeated questions:** one encode and four replies with the same place, with Astra's answer faked to stay the same and the encode's check never confirming the barangay. Each ran with
both rule sets, in a flow (`order_missing`) and with Astra on the spot. The code was the same after all five:

| The customer wrote | `648d741c`, old / new rules | Final, old / new rules |
|---|---|---|
| Commonwealth, then Batasan Hills; 12 Commonwealth Ave, Brgy Batasan Hills; Commonwealth in a customer block | `TO FIX` / `Barangay` | `TO FIX` / `TO FIX` |
| Barangay 5, Malilipot; Barangay 3, Himamaylan | `Barangay` / `TO FIX` | `TO FIX` / `TO FIX` |
| Laoag `BGY. NO. 46`; Mt. Ararat | `TO FIX` / `Barangay` | `TO FIX` / `TO FIX` |
| Only the AI gave the barangay; the guard removed it; Testing Uno | `Barangay` / `Barangay` | `Barangay` / `Barangay` (`barangay`) |
| Manila only | `City and Barangay` / same | `City and Barangay` / same (`city`) |

- `TO FIX` gives a blank `order_missing`, so a flow has nothing to ask. Where a place code remains, it was the same every time, so **a flow can ask the same thing again after every reply**.
- **Limits in the repository:** the address sequence starts at most once per order row (seen in all 22 spot runs). The flow engine limits the steps and AI calls in one run, and I found no
  limit per customer or order on a question that a flow sends. Nothing was added. **The live flow's own limit must be checked before the release.**
- Another barangay in the Pancake history is covered by a `decide()` test, not by this run. If the encode itself confirms the place, the order can be PROCEED and there's no question. In an earlier run, that happened
  for Mt. Ararat with the place in the customer's form.

**Amendment 2's removed conditions:** a test caught each of its 83 one-line changes, 2 of them only after their tests were made stronger. The ones about its Forbeast rule no longer apply.

## For the owner to know

1. **Import overlaps are accepted limits (amendment 5).** They can cause missing and extra sends, and a late encode could then replace newer Forbeast data. Nobody has measured how often they happen.
2. **Staff actions, hand-made requests and the marker text in a sheet can still make the sends differ,** as shown in the table above.
3. **Text from an older order can confirm a barangay,** so the code stays `TO FIX`, as today.
4. **A question can repeat** when the place really is missing or wrong, and for "Manila" only (600 of 600 tested districts). Check the live flow's limit.
5. **One missing letter** in the barangay (89%) or the city (99.5%) still gives a place code.
6. **Edits to the place can be missed** between the callback's read and Astra's write (0.4 ms on average and 0.67 ms at most on local SQLite; not measured again). At the base, the gap is the whole AI call.
7. **Limits of amendment 2 that don't change (ruling 5).** Only the code and the text that shows it change in these cases:
   - `Cebu City` with Metro Manila and no comma follows `mapForm()`'s existing exception. With no barangay, it gives `Barangay`.
   - Conflicts in text without commas aren't found.
   - Some false conflicts stay `TO FIX`.
   - A street, house number, price or name in the text can confirm a barangay.

## Merge danger

**Nothing is stopped. The third independent review found no blocker** (Likha `090535e846b96b1ff79ae855ac305224aa0eb06e`, Incepxion `ccf77f2f5d6f1fb893bcbf0486e6a5ed2f7c1122`).

**Rebuilt on the newer site versions.** Release from these branches, not the old ones:

| Site | New base | 347 head (before this result update) | Branch |
|---|---|---|---|
| Likha | `2478e99fd616b71b8ca0614a4454887d14a20098` (spec 343) | `624e5cd08acbf099685f8f9c953851ce44e33786` | `fix/347-astra-own-check-r` |
| Incepxion | `7a32ab6947fb05aa0491ed82d05b3ef6902ff8cf` (spec 343) | `f85a96cca56245f395f19f68f4b9fa2da7bee387` | `fix/347-astra-own-check-incx-r` |

- **The cherry-picks:** all 38 commits, in order, on each site, with the same messages. One commit conflicted on each site, both in `qa/stories.md` only: Likha `af7d4e7a` and Incepxion `9439f2c5`, the docs and stories commit. Both blocks were kept, the base's slices 341 to 346 first and then 347,
  and only the conflict markers were removed. Compared with the old branches, the new ones touch the same 23 files. Every file except `qa/stories.md` is byte-identical. `qa/stories.md` has the same added lines, except one blank line, and no base line is removed.
- **The three product files** have the same blobs on both sites: `6f549502e3ea8d4089fc561df378ae7aa15b60f1` (`AstraAddressRules.php`), `446e2095c3472065137a5b9e3c3bf037529fda5b` (`AstraEncoder.php`) and
  `b31130303323ba1455c48310cad43362d2a2be89` (`LiveOrder.php`). The new bases didn't change these files, `composer.json` or `composer.lock`.
- **Tests on the 347 heads,** SQLite in memory only:
  - All five 347 files and the related tests pass: Likha 95 files, 2,182 tests; Incepxion 92 files, 2,118 tests.
  - The full suites with PHP 8.4: Likha 8,225 tests with 3 failures and 15 skipped; Incepxion 8,158 tests with 3 failures and 15 skipped. The failures on both sites are only the known three: `ExampleTest`, `ItemTableFitScriptTest` and
    `SharedPagesBasePinTest` (`/owner/private`).
- **Way-back branches,** one commit each on top of the head that has this update. Neither was released:
  - `revert/347-astra-only-likha` and `revert/347-astra-only-incx` put both Astra files back as they are at the base, and keep the new `LiveOrder` (the first going-back step below).
  - `revert/347-all-likha` and `revert/347-all-incx` put back every file that 347 changed, so their tree is the new base's tree.

The steps below are for the release. None of them has been run.

- **Release order:**
  1. Release `LiveOrder.php` alone. Restart the workers for `encode-live`, `encode`, `astra-live` and `astra`, and any other worker that uses it. Reload PHP-FPM or OPcache. Check that all of them loaded the new file.
  2. Only then release `AstraAddressRules.php` and `AstraEncoder.php` together. Restart the Astra workers and reload PHP-FPM or OPcache again.

  There's no migration, setting or job change.
- **Going back:** put both old Astra files back first, restart the same workers and reload PHP-FPM or OPcache. **Keep the new `LiveOrder`.** The old one is safe again only when no process has the new Astra files loaded, no Astra or encode job from before the change is
  still running, and no open row has a marker that counts. Imports must also not be able to put one back.
- **Read-only check for open rows with the marker (not run):** count the `macro_output` rows where STATUS is null or blank after trimming, APP SCRIPT CHECKER is exactly one of the three codes, and AI ANALYZE starts with exactly `⚠ `, that same code and ` (own check) · `.
  Don't filter on the waybill, because `update()` doesn't check it. **The check can miss:**
  - rows marked after it, or by a job that's still running
  - rows whose STATUS is cleared later
  - rows that lost the marker but kept the own check's code
  - a STATUS that the database trims differently
  - sheets or exports with the marker that can be imported again
- **What staff see:** some `TO FIX` rows become `Barangay`, `City and Barangay` or `Full Address`, with red place cells, a ⚠ note in AI ANALYZE and another button message. They're still under
  "To Fix", and the night counts move between codes. The CXD block still says `TO FIX`.
- **What customers see:** published flows that use `order_missing` (Likha) or `order_checker` (both sites) can ask for the part, including the false and repeated questions above. The address sequence
  starts in the same cases as before.
- **Forbeast:** amendment 2 was wrong: its extra sends could replace newer Forbeast data, and some writes that the base refuses queued a send. Both are fixed in the cases tested here, but the limits above remain. The live Forbeast wasn't checked.
- **Read-only checks before the release:** the collation of `APP SCRIPT CHECKER`, `AI ANALYZE` and `HISTORICAL LOGS` in the live `macro_output` (see the import section); the live versions of the three files; the live Forbeast version, and how it handles repeated and first sends; the published flows and drafts that use
  `order_checker` or `order_missing`, and their limits on repeated questions; the rule mode and address-line setting on each site; the seven columns of `macro_output`; and the worker list.
- **After the release:** the workers' start times; codes by hour; `ASTRA_PLACE_READ` errors; a sample of new codes against the customers' text, above all "Manila"; Forbeast sends and failures, above all around the import times; repeated questions; and PROCEED and AI cost.
- **A read-only replay of stored answers** could estimate how often each code would appear. `ai_checker_logs.detail` has Astra's form, the six fields before the run, the J&T answer and the `replay` block. It would also
  need that day's chat, history, CXD, address list, gate inputs and staff edits. Only today's texts and the stored lengths are available, so some rows would be inexact, and older logs are deleted
  after 90 days. It would run `decide()` with a callback that returns true and print only counts, with no AI call or write. It wasn't built or run.

## Mistakes, and what isn't verified

- **In amendment 3, the import case wasn't reproduced.** The first try changed a copied variable, and the second had a missing backslash in a class name. Neither reached the sequence. In amendment 4, the corrected script worked on its first try on both sites.
- **Amendment 3 missed two mutations.** Amendment 4's tests catch both.
- **Amendment 5:** a `sed` edit put `$changes` in twice, and PHP's syntax check caught it before any test ran. I fixed it with the Edit tool. That `sed` also dropped a space, which a separate commit put back.
- **Amendment 3's result didn't include the encode overlaps (C1 and C2).** It also said that another change in the encode might leave no difference, and B3 shows that this isn't always true.
- **Earlier scripts deleted my own generated test output with `rm -f` and variables in the path.** The spec doesn't allow that. In amendment 3, a command with another one was denied and didn't run. The scripts were then written again with new file names and no delete.
- **The SQLite rule was broken once, before the amendments.** A `decide()` script outside PHPUnit used the app's default, a local Postgres (`127.0.0.1:5432`), and tried to read a setting. Each read took about
  2 seconds, which fits a refused connection, but that wasn't confirmed. I stopped it (checked by its process ID) and threw away its output. Two earlier scripts also lacked the settings. Their code doesn't
  read the database, but their connections weren't logged. All amendment 1 and 2 scripts had the stricter rules above.
- **My first version lost Forbeast sends, and my comparison missed it.** Its flows always had an earlier upload. The independent review found it. **Amendment 2's version made extra sends,** and the second review found that.
- A few test inputs and scripts needed fixing: a fake AI answer that never arrived, a staff edit that wasn't saved, a helper name that clashed with PHPUnit's, backslashes lost in the shell, a wrong file
  name, and a related-test loop that ran only one file on each site (PHPUnit read the rest of the list). Results from runs with those mistakes weren't used, except the matrix trial's count of 153, as explained above.
- **The full suites ran only on the first version:** Likha on `948e4a8a` (7,758 tests, 15 skipped; the 3 known failures and the S-28.5 test that was then changed) and Incepxion on `d7d9e30e` (7,691 tests, 15 skipped; the 3 known
  failures). **They weren't run on this code.** That's for the release candidate.
- **Not verified:** real customers, real AI answers, live data and timing, MySQL or Postgres, two processes writing at the same moment, the live Forbeast, the live import switches and sheets, the published flows, the server's workers, the release order and going back.
  The `decide()`, `mapForm()`, false-question, repeated-question and mutation runs were on Likha only. Incepxion has the same three files.
