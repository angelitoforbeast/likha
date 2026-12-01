# 347 result: Astra checks the address it read

Built and tested locally on both sites. Nothing was pushed, deployed or released. **One item stopped and needs a decision:** the copy of the note
in CXD (check 5). The first spec of this slice (`347-keep-place-code.md` and amendments 1 and 2) was replaced and not built.

| Site | Branch | Base |
|---|---|---|
| Likha | `fix/347-keep-place-code` | `e93c7d86200df5e4fa1fb9091da1a48b4fc580ea` |
| Incepxion | `fix/347-astra-own-check-incx` | `1372303e01c1a79ee30ed80bcba086b8de81d9af` |

## The change

The three product files are byte-identical on the two sites (`cmp`), +144 and -21 lines:
- `AstraAddressRules.php` (+90/-15): `decide()` has a third, optional callback. `ownCheck()` is the rule. `mapPlace()` and `barangayOf()` are
  `mapForm()`'s own steps, moved so that both use them. `mapResolvedToList()` only reads the confidence to stop at `low`, so `mapPlace()` gives it
  a fixed `high`; `mapForm()` still stops at `low` itself.
- `AstraEncoder.php` (+38/-6): `placeUntouched()` is the callback (one query by primary key, seven columns). Only `processRow()` passes it. The message.
- `LiveOrder.php` (+16): `placeEdited()` (new, public) uses the existing `staffFields()`, `UPDATABLE` and `PLACES`. `update()`, `encodeRow()` and
  `keptAddress()` aren't changed, and nothing that writes or sends changed.

**Where the table needed a reading** (the code follows the table as written):
- The form's city matches nothing but Astra's partial line has a city: that isn't a conflict, so the code is `City and Barangay` or `Full Address`.
- A province written another way ("Iloilo Province") counts as in the list, as in `mapForm()`.
- "All six fields are filled" and "the row's place is ✅" are checked after Astra's own writes, as in today's branch. A part of a J&T line can fill
  a blank field first (1,974 of the 9,894 changed inputs in check 1).
- With the new rules and high confidence, `mapForm()` decides a fully matching place itself, so S-347.2.1 applies instead of S-347.1.3.

## Tests first

On `546d6a79`, 63 of the 94 new tests failed because the code was today's `TO FIX`, the note was today's, or the callback wasn't called. The other 31
check today's results and passed. Two of my own mistakes were fixed with the code: a row with the province `#N/A` passes today's row check (the list
corrects it), and the whole-path tests needed a fixed date. Two tests were added later, so there are now 95 (52, 31 and 12).

**Changed existing test:** one row of `AstraAddressRulesTest::test_S_28_5_*`, "a province not on the list". The form is "Atlantis City, Atlantis"
and the gate fails. Old expected code: `TO FIX`. New: `Full Address` (S-347.1.2 and S-347.1.7). The gate result, STATUS and the comparison with
the switch off are the same.

## Checks

PHP is Herd's `php84/php.exe`. Base and head ran in separate processes. Only three product files differ, so the base process loaded the base
commit's copies of them (checked with `cmp`), and every run printed which files it used.

**1. Before and after.** 235,872 inputs to `decide()`. For each one, the expected code was worked out from the base's own result (the needsHuman
branch, Astra decided, two lines) and the spec's table. **Every input had exactly that code.** PROCEED: 5,234 on both sides. The fields,
gate calls, verdict and replay block are the same. 135,288 inputs reached the branch, and 9,894 changed, all from `TO FIX`:

| New code | Why | Inputs |
|---|---|---|
| `Barangay` | the barangay is blank or not in the list | 3,192 |
| `Barangay` | the customer's text doesn't confirm it | 1,086 |
| `City and Barangay` | no city, the province is in the list | 2,040 |
| `Full Address` | no city, the province is blank or not in the list | 3,576 |

- A version without the "Astra didn't decide a place" condition failed the comparison (2,156 wrong codes), so the comparison can fail.
- My first checker looked at the row before Astra's writes and reported 1,974 of these inputs as failures. I replaced it with the exact one above
  instead of relaxing it. Its one extra assumption, that the branch always gives `TO FIX`, was also wrong: with the new rules, cancel and inquiry
  keep their own code there (40,236 inputs, the same on both sides).
- Staff edits are "untouched", "edited" and "no callback" here. Edits before and during the AI call are in the encoder's tests and check 4.
- **`mapForm()`:** 21,576 forms from the list with changed spellings gave byte-identical results, and every kind of result appeared.

**2. False questions.** Texts from real J&T lines, the form equal to the text, no J&T line from Astra, low confidence. **This doesn't predict how often
it happens on live orders.** The last two columns are place codes:

| Spelling | Texts per rule set | `Barangay`, old / new rules | `City and Barangay`, old / new |
|---|---|---|---|
| Exact, with "Brgy" | 2,500 | 62 / 33 | 0 |
| Exact, without "Brgy" | 2,500 | 62 / 36 | 0 |
| Title case, no hyphens | 600 | 13 / 9 | 0 |
| No "City" | 600 | 26 / 28 | 0 |
| No province | 600 | 12 / 9 | 0 |
| No parentheses | 600 | 115 / 26 | 0 |
| Shortened (Sta., Sto., Gen., Pob.) | 600 | 4 / 13 | 0 |
| N for Ñ, or Ñ for N | 308 | 2 / 2 | 0 |
| Roman numeral or digit | 600 | 173 / 44 | 0 |
| One letter missing in the barangay | 600 | 533 / 535 | 0 |
| One letter missing in the city | 600 | 0 | 597 / 597 |
| **"Manila" for a Manila district** | 600 | 0 | **600 / 600** |

`Full Address` never appeared. All 43,152 lines of the list, written exactly with "Brgy", were then checked for the matcher's own reason:
- **old rules, 660:** the name is one character ("BARANGAY 3"), and `mentions()` needs at least two. One more (JALA-JALA) wasn't found in the text;
- **new rules, 536:** the existing text matcher doesn't find the name. Many of these have dots or dashes, but the exact cause of each wasn't traced;
- **both, 80:** two labels of the city have the same normalized name, so these lines are ambiguous.

71 lines gave `TO FIX` because their place is unclear. The matcher wasn't tuned. For unambiguous lines, the 661 and 536 are the failures that the spec asks
to explain: the customer wrote the barangay correctly, but today's guard check doesn't confirm it.

**Cost:** today's slowest `decide()` here took 103 ms, for three 60,000-character texts with a Quezon City barangay. The own check alone took up to
110 ms, and the guard followed by the own check up to 225 ms. A form value of 2,000,000 characters took 5.8 ms (cut by the length check).

**3 and 4. The whole path and what happens next.** 272 scenarios and 908 steps per side, from each side's real first Astra run. Each Astra run checked that
the fake answer was parsed. The encode → Astra → `OrderVars` path, spot Astra with the address sequence, the night job and the button ran with
the old and new rules and the address-line setting off and live. The Checker 1 readers also ran with web first.
- **The same in every step:** the order's fields, STATUS, AI calls and cost, TeleSMS bodies, address sequence subscriptions, and every other queued
  job except Forbeast sends.
- **Queries:** 538 Astra runs. 366 had exactly one more query, the callback's read, and 172 had the same queries. The UPDATE of the row can name
  different columns, because Eloquent writes only those that changed. SQLite schema queries were left out.
- **The same:** night selection, start and top-up, button counts and lists in both scopes, all the Checker 1 filters, Validate 1, Validate, Validate
  items and the classic button (fields, code and calls). Their JSON answers are the same too.
- **Second runs:** answers that still can't confirm the place, decide it or cancel, with no edit or an edit to the place, the address or the name.
  The edit came between the runs (the real route) or during the AI call (written straight to the row, with the same columns and a staff log line).
- **Forbeast:** the order data never differs. In 36 of the 66 flows, the last `encoded` send isn't made or is `uploaded`: 24 normal flows, and 4 each with
  paused, sent-again or superseded sends (the table in "merge danger"). When the reply fixes the place, all 12 flows send `PROCEED` on both sides.
- The results are from one full run of each harness per side. Before that, short trials found and fixed a helper whose name clashed with PHPUnit's, and a
  comparison that counted every query after the new one as different.

**5. Everything that reads the new values** (read from the code unless it says run):
- **Display, counts, logs and exports:** Checker 1 (filter run; the red cells now follow the place code), the buttons, AI logs and answers, night rows and
  summary by code, the live notes on `/order-encode`, `/order-encode/final` (the scheduled `compare-final` compares the code and stores the result),
  Macro export and HISTORICAL LOGS.
- **Flows:** `order_checker`, and on Likha `order_missing` (run).
- **The same for `TO FIX` and a place code:** `AddressQuestion` and `holdReason` (run). `OrderVars` looks for `HOLD R<number>` at the start of AI ANALYZE;
  neither text has it. `LiveOrder` compares the code and AI ANALYZE with the encode's to find what changed (run; that's the Forbeast difference).
- **TeleSMS and Forbeast** don't send the code, AI ANALYZE, or the row's CXD.
- **Imports:** the Macro import can overwrite the code, AI ANALYZE and CXD, whatever they were. The Likha import sets AI ANALYZE only on new rows.
- **Dashboards:** a search found no other code that names the checker column. Not every page that reads `macro_output` was traced.
- **Dry run and replay** don't make the check. The dry run was tested. Replay looks for evidence lines that start with `GUARD: barangay "`,
  `CHECK: existing prov/city/brgy vs list` and `PANCAKE:`, and the new line starts with none of them.
- **`order-encode:address-line-backtest`** (manual) passes the row's whole CXD to its paid AI call, so its prompt can differ, and its report uses the old code's
  place. The command has no write, queue or sender; the only request is that AI call.
- **The copy in CXD: this item stopped.** See the next section.

**6. Each rule removed:** 38 broken versions, one at a time, loaded from a copy in my folder, so the worktree was never changed. **A test catches each of
them.** In the full run, one wasn't caught (Astra's line with another city of the same province). I added a test, and that version, run again by itself,
was then caught.

**7. Test suites** (SQLite, `-d memory_limit=4G`):

| Run | Commit | Result |
|---|---|---|
| Likha, 82 related files, one at a time | `948e4a8a` | 81 passed. `AstraAddressRulesTest` had 1 failure: the changed test above. With its new expected code it passes (100 tests, `acb1fe46`) |
| Likha, full suite, once | `948e4a8a` | 7,758 tests, 130,166 assertions, 15 skipped, **4 failures:** the 3 known ones and that same test |
| Incepxion, 79 related files, one at a time | `d7d9e30e` | all passed |
| Incepxion, full suite, once | `d7d9e30e` | 7,691 tests, 129,807 assertions, 15 skipped, **3 failures:** the known ones |

The known failures are `ExampleTest`, `ItemTableFitScriptTest` and `SharedPagesBasePinTest` (`/owner/private`), and the 15 skips are as expected. No run ran out of
memory. No other test failed, so no base worktree was needed. Likha's full suite wasn't repeated after the change to the test's expected code.

## The item that stopped: the note's copy in CXD

S-347.3 says the copy in CXD must use the new text. Check 5 says that `customerBlocks`, `OrdersPlaceholderMixups` and `NotesBuilder` (with a blank
`extracted_details`) must give the same results, also for a block that has been cut short or has no end marker. **Both can't be true.** I ran the real
readers on 3,381 made-up cases per side:

| The ASTRA block | Result |
|---|---|
| Whole, and the AI's reason is one line | **the same** for all three |
| Cut before the note | **the same** for all three |
| No end marker, or cut inside the note | `customerBlocks` and `OrdersPlaceholderMixups` can include the note's text, so they can differ. `NotesBuilder` is the same with a one-line reason |
| Only the end of a block is left | all three can differ |
| **Old rules**, and the AI's reason has line breaks and `---` | the block ends early, so all three differ even when it's whole, e.g. `NotesBuilder` reads the barangay `X  TO FIX` on the base and `X` on the head |

- The base has the same weakness: these blocks already let the note into what the readers see. The text is what changed.
- `customerBlocks` feeds Astra's next prompt and the barangay check, and `NotesBuilder` runs on a schedule and can save address notes. So in these cases, the
  difference isn't only display. How often they happen on live wasn't checked. With the new rules, the reason is always one line.
- **Suggestion:** keep today's text for the `Check:` line in CXD, and use the new text only in AI ANALYZE. Both texts would come from `decide()`, in the
  same files. The readers would then get today's bytes. That changes S-347.3, so I didn't build it.

## For the owner to know

1. **"Manila" alone gives `City and Barangay`** for every Manila district address tested (600 of 600), because the J&T list files Manila by district. The
   bot may ask for a city the customer already gave.
2. **Small spelling mistakes give a question:** one missing letter in the barangay (about 89%) or the city (99.5%).
3. **Old rules and one-character barangays** ("Barangay 3"): the customer's text never confirms them, so the code is `Barangay`.
4. **An edit can still be missed** between the callback's read and the write. Locally that took 0.4 ms on average and 0.67 ms at most (40 runs on SQLite,
   with no other query between them). Today's code has no check at all, so its gap is the whole AI call. The night and spot runs write only while STATUS
   is blank; the button writes without that condition. Live timing wasn't measured.
5. **Paused Forbeast sends:** when the `encoded` send is missing, the waiting `uploaded` send can have one more recorded try and another
   stored reason. The order data is the same.

## Merge danger

- **Restart:** the workers for `astra-live` and `astra` (spot, encode and night Astra), `encode-live` and `encode`, and any other worker that loaded these
  classes. Reload PHP-FPM or OPcache for the button. `queue:work` keeps the old code until it restarts. There's no migration, setting or job change.
- **Old and new code together:** each run uses one version. An old worker still gives `TO FIX`, and the next run by a new worker can give a place code, and
  the other way around. Never mix the old `AstraEncoder` with the new `AstraAddressRules` or the reverse on purpose; deploy the three files together.
- **What staff see:** some rows that had `TO FIX` now show `Barangay`, `City and Barangay` or `Full Address`, with red place cells, a ⚠ note and another
  button message. They're still under "To Fix". The night summary's counts move between codes.
- **What customers see:** published flows that use `order_missing` (Likha) or `order_checker` (both sites) can ask for that part, including the false questions
  above. The address sequence starts in the same cases as before.
- **Forbeast:** in the cases below, the order data is the same, but the status of the last send isn't. The reviewer read Forbeast at
  `0e1646cb3496b4abe2e41b3bbda77cb65354f0e8`, which stores that status but doesn't use it. Which version is live wasn't checked. A re-encode that changes
  no column already skips `encoded` today (read from the code).

  | Sends after the first | Base | Head |
  |---|---|---|
  | Normal | `uploaded`, `encoded` | `uploaded` |
  | Both waiting, the newer one wins | `encoded` | `uploaded` |
  | Paused, then resumed | `uploaded`, `encoded` | `uploaded`, `uploaded` |
  | Then Send again | `uploaded`, `encoded`, `encoded` | `uploaded`, `uploaded` |

- **How to go back:** deploy the old three files and restart the same workers. Rows that already have a new code keep it: a later Astra run on the old code can
  set them to `TO FIX` again, and no data needs repair. They were never PROCEED. The notes in AI ANALYZE, CXD and the logs stay. A question that a flow
  already sent can't be taken back.
- **Read-only checks before the release:** decide the CXD item; the live Forbeast version and how it uses the status; the published flows (and their drafts) that
  name `order_checker` or `order_missing`, and what each does for the three codes; the rule mode and the address-line setting on each site; that the live
  `macro_output` has the seven columns; and the live versions of the three files. The release must be rebuilt on what's live.
- **After the release:** the workers' start times; counts by code and by hour; `ASTRA_PLACE_READ` errors; a sample of new codes against the customer's
  text, above all "Manila" and one-character barangays; PROCEED and AI cost, which shouldn't change because of this; and the Forbeast sends.
- **Could a read-only replay show how often each code would appear?** Yes, in part. Recent rows in `ai_checker_logs.detail` hold Astra's form, the six fields
  before the run, the evidence, the J&T answer and the `replay` block. It would need those, the chat, history and CXD as they were then (only today's
  texts and the stored lengths are available, so some rows would be inexact), the rule mode, the address list of that day (`list_crc`), the
  gate's inputs, and the staff edits at that time. It would run `decide()` on them with a callback that always returns true and print only counts. It would need no
  AI call and no write. Logs older than 90 days are deleted. It wasn't built or run.

## Mistakes, and what isn't verified

- **The SQLite rule was broken once.** My first `decide()` comparison ran outside PHPUnit without the database settings. There's no `.env`, so the app's default is
  a local Postgres (`127.0.0.1:5432`, database `forge`), and a setting read tried to connect to it. Each read took about 2 seconds, which fits a
  refused connection, but I didn't confirm that. The code only reads a setting there. I stopped that process (checked by its ID), threw away its
  output, and made the scripts stop unless the database is SQLite in memory. The earlier feasibility and `mapForm()` scripts also ran without those
  settings. The code they called doesn't read the database, but I didn't log its connections.
- A full Likha run was done on `948e4a8a`. After it, only the expected code in the changed test above was edited (`acb1fe46`), and that file was run again.
  The full suite wasn't repeated.
- **Not verified:** real customers, real AI answers, live data or timing, MySQL or Postgres, two real processes writing at the same moment, the live Forbeast, and
  published flows. Check 2 and the query counts were done on Likha only; Incepxion has the same three product files and ran the tests.
