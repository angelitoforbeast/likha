# 347 result: Astra checks the address it read (with amendments 1 and 2)

Built and tested locally on both sites. Nothing was pushed, deployed or released, and nothing is stopped. **The full suites weren't run on this code:** they run
on the release candidate, after it's rebuilt on what's live. The first spec of this slice (`347-keep-place-code.md` and its amendments) was replaced
and not built.

| Site | Branch | Base |
|---|---|---|
| Likha | `fix/347-keep-place-code` | `e93c7d86200df5e4fa1fb9091da1a48b4fc580ea` |
| Incepxion | `fix/347-astra-own-check-incx` | `1372303e01c1a79ee30ed80bcba086b8de81d9af` |

## The change

The three product files are byte-identical on both sites (`cmp`), and so are their base versions:

| File | Since the base | Since `648d741c` |
|---|---|---|
| `AstraAddressRules.php` | +125 -15 | +48 -13 |
| `AstraEncoder.php` | +40 -8 | +2 -2 |
| `LiveOrder.php` | +28 -5 | +12 -5 |

- **The check:** `decide()` has an optional callback. `ownCheck()` is the rule. `mapPlace()` and `barangayOf()` are `mapForm()`'s own steps, used by both.
  Only `processRow()` passes the callback, `placeUntouched()` (one query by primary key, seven columns).
- **Amendment 1:** one closure in `decide()` makes both texts. `cxd_summary` exists only when the own check gives the code, and `processRow()` uses it for
  the CXD block. AI ANALYZE has the new note.
- **Amendment 2, barangay:** it's confirmed when `confirmedByText()` or `mentions()` (of the list label or the form's wording) confirms it, in both rule sets.
- **Amendment 2, conflicts:** `noCityConflicts()` runs when the form has no city or none that matches.
- **Amendment 2, Forbeast:** `writeAndSend()` also sends when nothing changed, the encode's code is exactly one of the three codes, and the loaded row has no STATUS.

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
- **The waybill:** the base's `encodeRow()` refuses a row with a waybill, but its `update()` checks only STATUS. The new send is the same in each path. Otherwise, a send
  that the base makes would be lost.
- **STATUS:** with no change, `write()` doesn't read the database, so the send checks the row that was already loaded (no new query). A STATUS set between that
  read and the send isn't seen. The base's conditional UPDATE would have refused that write.
- **As before:** a province written another way counts as listed, "filled" and ✅ are checked after Astra's own writes, and with the new rules, high confidence
  and a full match in the form, the program already decides the place (S-347.2.1).

## Tests first

| Commit | Failed first | Why |
|---|---|---|
| `546d6a79` (the first version) | 63 of 94 | today's code or note, or the callback wasn't called |
| `79a3bebc` (amendment 1) | 42 | CXD had the new note, or `decide()` had no separate text |
| `4c4cc37f` (amendment 2) | 41 | 28 rule cases, 1 changed test and 12 Forbeast tests. In the Forbeast comparison, the base's row made its send and the head's row made none |

One more case ("Laguna, Novaliches") failed before its fix, and two conflict tests
were made stronger because their mutations survived (below). The final 347 tests: 65 (`AstraOwnCheckReviewTest`), 52 (`AstraOwnCheckTest`), 68 (`AstraOwnCheckRunTest`),
14 (`AstraOwnCheckForbeastTest`) and 12 (`AstraOwnCheckOrderTest`), 211 in all.

**Changed tests** (each checks exactly what a rule here changes):
- `AstraAddressRulesTest::test_S_28_5_*`, "a province not on the list": old `TO FIX`, new `Full Address` (S-347.1.2 and 1.7). Amendment 1 only added a missing space.
- `AstraOwnCheckRunTest::test_S_347_1_1_the_row_*`: CXD had to contain `Check: ` and the AI ANALYZE text (`⚠ Barangay · …`). It now has to contain today's
  `Check: ✅ METRO-MANILA / QUEZON-CITY / ALICIA (existing, hindi nakumpirma ni Astra) · 👤 … · TO FIX` (amendment 1).
- `AstraOwnCheckTest::test_S_347_1_3_each_rule_set_uses_the_text_check_of_its_guard`, now `…either_text_check_is_enough_in_both_rule_sets`: the new rules' result was `Barangay`,
  and is now `TO FIX` (ruling 2).

## Checks on the final code

They ran on `eef79720` (the final product files; later commits change only tests and docs). Base, `648d741c` and head ran in separate processes, each with its own copies of the three
files. Every run printed the file it used. Every script forced in-memory SQLite before the app started, gave the other connections an invalid host and stopped
with any other database. A test run of that stop refused Postgres before any query.

**Forbeast.** Only `version` (the time of the send) is left out when bodies are compared.

| Check | Base sends | Final sends | Base sends missing | Different bodies |
|---|---|---|---|---|
| Likha matrix, 1,728 cases | 861 | 1,227 | **0** | 0 |
| Likha chain, 98 flows, 536 steps | 262 | 262 | **0**: all 98 flows are identical | 0 |
| Incepxion matrix, 1,728 cases | 861 | 1,227 | **0** | 0 |
| Incepxion chain, 98 flows, 536 steps | 262 | 262 | **0**: all 98 flows are identical | 0 |

The matrix runs both methods with the encode codes, earlier send states and staff edits (name, price, place or the code itself), and rows with a STATUS or a waybill. Each
side uses its own `LiveOrder` and the code its own Astra would leave. Before the fix, a trial of the matrix found **153 base sends missing** on `648d741c`. (That trial didn't save
the staff edit to the code, so its totals differ from this table.)

**The 366 extra sends in the matrix, by reason:**
- **123:** an unchanged encode with one of the three codes, when 347 didn't set the code;
- **120:** staff changed the code, so the encode can't change it. The base sends nothing, because nothing changed;
- **123:** the encode changes the own check's code to `TO FIX`. At the base, it was already `TO FIX`. This was already so on `648d741c`.

These are counts of made-up cases, not a live rate. The review's probe: an imported order that was never sent, then the Astra button, then an unchanged encode. The base makes
one send, `648d741c` made none, and the final code makes one, **on both sites**. An unchanged re-encode with one of the three codes adds exactly the queries of `ForbeastOrders::queue()`.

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

**CXD:** all 3,381 reader cases (`customerBlocks`, `OrdersPlaceholderMixups` and `NotesBuilder`, with whole, cut and unclosed blocks) match the base. No CXD
differs in any step below. So the prompt of `order-encode:address-line-backtest` can't differ because of CXD. Its report can still follow the code. That
command is manual. From the code, it has no write, queue or sender, and its only request is its AI call. I didn't find that an automatic process runs it.

**The whole path and what happens next:** 272 scenarios and 908 steps on each side on Likha, and the same number on Incepxion, with the same results (Incepxion has no `order_missing`). In every step, the order's fields, STATUS, AI calls and cost, TeleSMS bodies, sequence subscriptions and
queued jobs (except Forbeast sends) match the base. 366 Astra runs had one more query, the callback's read, and 172 had none. (SQLite's schema queries and the column list of the row's UPDATE were left out.)
Selection, button lists, filters, Validate and the classic button match. The differences left are the code, AI ANALYZE, the message, logs and log lines, `order_checker` and `order_missing`.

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

**Every rule removed:** 83 one-line changes, loaded from copies, so the worktree wasn't changed: the earlier ones that still apply, the ones for amendments 1 and 2, and the review's nine.
The two about "each rule set uses its own text check" no longer apply. In the full run, 81 were caught. Two weren't, because of weak tests:
"Quezon City" with no province is already unclear by itself, and no test had a province that's also a town name elsewhere (Rizal). With the stronger tests, both were caught when run again by themselves.
**So a test catches each of the 83.**
**The review's nine** (the length limit's boundary, the old rules' form wording, label and line break, the new rules' form wording, near and compact matches, the partial line's province, spaces in staff
values, and letter case) can all change a result. Each now has a test that catches it. A compact match alone can't change a result any more, because `mentions()` has the same check; a near match can.

**The amendment 1 mutation run didn't count:** all its 14 versions "survived" because PHPUnit couldn't open a bootstrap file with the wrong name. The script's own check showed that. All 14 are in the final 83.

**Related tests** (every file that mentions the changed classes, Forbeast orders, uploads or flow encodes, and all of `OrderEncode`), one file at a time, SQLite only:

| Site | Commit | Files | Tests | Failed | Skipped |
|---|---|---|---|---|---|
| Likha | `6c26d61e` | 95 of 95 | 2,115 | 0 | 0 |
| Incepxion | `84e454a9` | 92 of 92 | 2,051 | 0 | 0 |

They include every Forbeast, `LiveOrder`, upload and flow-encode test found by that search. An earlier run was thrown away because it ran only one file on each site. The script now reports an invalid run if a file is skipped.
Only the result file was added after these commits.

## For the owner to know

1. **Extra Forbeast sends.** An unchanged re-encode whose code is `Barangay`, `City and Barangay` or `Full Address` now sends `encoded` again, even when Astra didn't set the code.
   It uses the same reference and the row's current data. Example: a customer replies "ok po", the encode gives `Barangay` again, and nothing changes. It's also sent when staff changed the code.
2. **A first send for an imported order.** Example: an imported order already has `Barangay`, and an Encode order without an upload gives `Barangay` and changes nothing. The base
   doesn't send it, but now it's sent for the first time. This can also happen when 347 didn't set the code.
3. **Text from an older order can confirm a barangay,** so the code stays `TO FIX`, as today.
4. **A question can repeat** when the place really is missing or wrong, and for "Manila" only (600 of 600 tested districts). Check the live flow's limit.
5. **One missing letter** in the barangay (89%) or the city (99.5%) still gives a place code.
6. **`update()`'s answer:** when a row already has a STATUS, its write answer can differ from the base (6 of 1,728 matrix cases). `Runner` then adds or leaves out its note "got a status meanwhile". Nothing is written or sent.
   This was already so on `648d741c`.
7. **Edits that can be missed:** an edit between the callback's read and Astra's write (0.4 ms on average and 0.67 ms at most on local SQLite; not measured again on the final code).
   Today's gap is the whole AI call. Also, a STATUS set between the encode's read and the new send.

## Merge danger

- **Deploy the three files together.** Restart the workers for `astra-live` and `astra` (spot, encode and night Astra), `encode-live` and `encode` (`LiveOrder`), and any other worker that loaded these
  classes. Reload PHP-FPM or OPcache for the Astra button. There's no migration, setting or job change.
- **Old and new code together:** a new Astra process can write a place code while an old encode worker uses the old `LiveOrder`. **That pair can lose a Forbeast send.** Restart the encode workers
  first or at the same time, and don't leave old ones running. An old Astra with a new `LiveOrder` can only make extra sends. Workers can also switch a row between `TO FIX` and a place code.
- **What staff see:** some `TO FIX` rows become `Barangay`, `City and Barangay` or `Full Address`, with red place cells, a ⚠ note in AI ANALYZE and another button message. They're still under
  "To Fix", and the night counts move between codes. The CXD block still says `TO FIX`.
- **What customers see:** published flows that use `order_missing` (Likha) or `order_checker` (both sites) can ask for the part, including the false and repeated questions above. The address sequence
  starts in the same cases as before.
- **Forbeast:** in the final tests, no base send is missing and every body that both sides send matches. **My earlier claim that the order data never differed was wrong.** It only covered flows
  with an earlier upload. On `648d741c`, an order's first send could be lost, and so could later data or a replacement for a failed send. What Forbeast does with the extra sends wasn't checked.
- **How to go back:** deploy the old three files together and restart the same workers. **Rows with an own-check code keep it, and the old `LiveOrder` can then lose a send:** an unchanged re-encode with the same
  code sends nothing, where a base `TO FIX` row would have sent. No data repair was built. To find them read-only: open orders (no STATUS or waybill) with one of the three codes whose last Astra log (`ai_checker_logs`)
  has the same `final_code` and `OWN CHECK` in its evidence. Then compare the times of their later live encodes with each order's last Forbeast send (`order_encodes.forbeast`).
  Orders with no send, or with a later encode than their last send, need a person to check. This wasn't run.
- **Read-only checks before the release:** the live versions of the three files; the live Forbeast version, and how it handles repeated and first sends; the published flows and drafts that use
  `order_checker` or `order_missing`, and their limits on repeated questions; the rule mode and address-line setting on each site; the seven columns of `macro_output`; and the worker list.
- **After the release:** the workers' start times; codes by hour; `ASTRA_PLACE_READ` errors; a sample of new codes against the customers' text, above all "Manila"; Forbeast sends, failures and
  first sends of imported orders; repeated questions; and PROCEED and AI cost.
- **A read-only replay of stored answers** could estimate how often each code would appear. `ai_checker_logs.detail` has Astra's form, the six fields before the run, the J&T answer and the `replay` block. It would also
  need that day's chat, history, CXD, address list, gate inputs and staff edits. Only today's texts and the stored lengths are available, so some rows would be inexact, and older logs are deleted
  after 90 days. It would run `decide()` with a callback that returns true and print only counts, with no AI call or write. It wasn't built or run.

## Mistakes, and what isn't verified

- **The SQLite rule was broken once, before the amendments.** A `decide()` script outside PHPUnit used the app's default, a local Postgres (`127.0.0.1:5432`), and tried to read a setting. Each read took about
  2 seconds, which fits a refused connection, but that wasn't confirmed. I stopped it (checked by its process ID) and threw away its output. Two earlier scripts also lacked the settings. Their code doesn't
  read the database, but their connections weren't logged. All amendment 1 and 2 scripts had the stricter rules above.
- **My first version lost Forbeast sends, and my comparison missed it.** Its flows always had an earlier upload. The independent review found it.
- A few test inputs and scripts needed fixing: a fake AI answer that never arrived, a staff edit that wasn't saved, a helper name that clashed with PHPUnit's, backslashes lost in the shell, a wrong file
  name, and a related-test loop that ran only one file on each site (PHPUnit read the rest of the list). Results from runs with those mistakes weren't used, except the matrix trial's count of 153, as explained above.
- **The full suites ran only on the first version:** Likha on `948e4a8a` (7,758 tests, 15 skipped; the 3 known failures and the S-28.5 test that was then changed) and Incepxion on `d7d9e30e` (7,691 tests, 15 skipped; the 3 known
  failures). **They weren't run on this code.** That's for the release candidate.
- **Not verified:** real customers, real AI answers, live data and timing, MySQL or Postgres, two processes writing at the same moment, the live Forbeast, the published flows, the server's workers, and going back.
  The `decide()`, `mapForm()`, CXD reader, false-question, repeated-question and mutation runs were on Likha only. Incepxion has the same three files.
