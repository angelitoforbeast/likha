# Result: spec 344, the J&T checker matches letters such as Ñ in capitals and small letters

**Status:** built, tested and reviewed. Not pushed, not released. The full test suite hasn't run.
**Review:** at 90685ca9, with no critical or major findings. The reviewer compared 22,000 uploads from their own generator, checked with their own rules. None of today's 12,636 matches changed, moved or were removed, and all 6,425 new matches were explained. All 22 of the reviewer's breaks were caught, and the test of the whole path passed. The commit after 90685ca9 only changes this file: it adds the review, its decisions and the mapping limit.
**Date:** 2026-12-01
**Branch:** `fix/344-jnt-checker-letters`, from e93c7d86. The code and tests are final at fdc332cb. The commits after it only change the stories and this result.

## Plan

1. **Today's rule runs first, unchanged:** the same keys, shared phones, order of rows and choices. Its matches are final, so the new rule can't move or remove one.
2. **The new rule only looks at what's left over.** It starts from the text today's rule compares (already small A-Z), repairs `Ã‘`, and makes the other capital letters small, one letter at a time. A letter changes only if it and its small letter are a pair both ways, so `İ` doesn't become `i`, and the Kelvin sign doesn't become `k`. Invalid UTF-8 stays as it is today. Only the compared text changes, never the shown text. Anything that's the same today stays the same under the new rule.
3. **What counts as a clear choice:** for each new key, every row and every order is counted, including the ones today's rule already matched. A waybill is assigned only when there's one order and one row. Several rows with the same waybill, such as the same file twice in a ZIP, count as one, and only the first gets the order. Otherwise, nothing is assigned. On a shared phone (checked again with the new names), the name must also be the same. A row with no phone always needs the name, because a blank phone says nothing about who it is.
4. **Senders:** today's lookup is unchanged. Only if it finds no page does the new lookup check **every** mapping row, not just the ones today's lookup kept. If they lead to more than one page, there's no match. A row whose page comes from the new lookup takes no part in step 1.
5. **Tests first.** A copy of the base matcher is kept in the tests for comparison. Random made-up uploads go through both. A separate check written in the test, not in the matcher, decides which new matches are allowed. A stand-in for the Excel reader passes in rows, including invalid bytes that a real .xlsx can't hold.
6. Break each protection on purpose, then time a large upload with the base and new matchers, taking turns.

## Decision: two of the same order stay unmatched

**Confirmed after the review.** Also confirmed: the way unclear rows are shown doesn't change.

Today's rule gives out repeated orders in the order of the rows. **The new rule doesn't.** If a customer has two of the same order and two waybills, and today's rule can't match them because of Ñ, all of them stay unmatched, as they do today. Nothing says which waybill belongs to which order, and the spec says a waybill is never assigned unless the choice is clear. The spec also says an order that differs only in letters is matched, so these orders are the exception. If today's order of rows is acceptable for them, that's a separate change.

How many of the measured rows this affects isn't known. The measurement counted rows with one possible order, but didn't say if another row fits the same order or if that order was already used. Either would keep the row unmatched, so **don't expect all of the 127, 138 and 168 rows to be matched.**

## What changed

| File | Change |
|---|---|
| `app/Services/Jnt/JntCheckerMatcher.php` | The only product file that changed |
| `tests/Feature/Jnt/JntCheckerLettersTest.php` | New: 21 tests |
| `tests/Feature/Jnt/Legacy/JntCheckerMatcherBefore344.php` | New: the base matcher. `diff` shows only the namespace, the class name and a note as differences |
| `docs/specs/344-*`, `qa/stories.md` | The spec, this result and the stories |

No existing test changed.

**Every place a key is made or looked up**

| Text | Today's rule, unchanged | New rule | Break |
|---|---|---|---|
| Sender in the mapping | `run()`, first lookup | `anyCaseSenderToPage()` | P1 |
| Sender on the row | `parseExcelFileToResults()` | the same method, only if today's rule finds no page | P2 |
| Page in the mapping (is it one page?) | none | `anyCaseSenderToPage()` | P3 |
| Page and item, on rows and orders | `makeKey()` | `anyCaseKey()` | P4, P5 |
| Name on the row, for shared phones | `receiver_name_norm` | `$addName` in `matchAnyCase()` | P6, C12 |
| Name on the order, for shared phones | Step C | `$addName` in `matchAnyCase()` | P7, C13 |
| Name on rows and orders, for the match | Step D | `$groupOf` in `matchAnyCase()` | P8 |

Rows and orders use the same `anyCaseKey()` and `anyCase()`. Phones and CODs use the same functions as before. The other `strtolower` calls are for the host, file types, column headers and "Cancel Order", and they didn't change.

`ProcessJntCheckerRun` only compares waybills and doesn't use this matcher, so it didn't change. No other product file needs these keys. The checker page has no CSV code, and nothing about CSV changed.

**How today's matches are kept (S-344.5 and S-344.6)**

- Steps C and D use the same keys and code as before. The only change is the "not mapped" count: a row whose sender the new rule finds is no longer counted. That row still has no key for today's rule, so it can't take an order there.
- `matchAnyCase()` gets a copy of the rows and the list of orders that are still free. It only returns a row and an order that are both unmatched.
- A group has every row and order with the same new page, phone, item and COD, plus the name when it's needed. Rows and orders that today's rule matched count too. So if a repeated row is left over, it can't get another spelling of the order.
- In the new key, a line break separates the parts. Texts can't have one, so a "|" in a page or item can't join two different keys.
- When only the new rule finds a sender, the page shown is the first spelling in byte order, whatever the order of the mapping rows.

**Limit: today's sender lookup can still depend on the order of the mapping rows.** If two sender names differ only in A-Z capital or small letters, today's lookup treats them as the same name and keeps the page of the last row read. If they lead to different pages, the order of the rows decides which page is used, as it did before this spec. Today's result always wins (S-344.5), so this doesn't change. The new lookup, which is used only when today's finds no page, never depends on the order of the rows.

**When a new match could still be wrong**

1. The row's real order isn't in the check because of its date or status, and another order of the same person, page, item and COD is the only one left. Today's rule has the same risk.
2. A row or an order has no name, and the phone looks like one person's. Then only the page, phone, item and COD decide, as today. With no phone or with phone `0`, the new rule is stricter than today's.
3. Rows with the same waybill count as one parcel only within a group. If the file repeats a parcel with a different item or COD, and each version fits its own order, the waybill can go on both orders. Today's rule allows this because one waybill can have several items.
4. A text really has `Ã` followed by `‘`. It's treated as Ñ, as the spec says.

**Letters that stay as they are today:** of all Unicode capitals that have a small letter, only İ, ϴ, ẞ and the Ohm, Kelvin and Angstrom signs aren't a pair both ways. 1,328 pairs change. Symbols such as Ⓐ never change. Neither do letters with a separate accent mark (no Unicode normalization), apart from A-Z as today.

## Checks

PHP 8.4.16 (Herd's `php84/php.exe`), in-memory SQLite, with a copy of likha-wt342's `vendor` (its `composer.lock` is the same). Nothing used the network.

| Check | Result |
|---|---|
| `vendor/bin/phpunit tests/Feature/Jnt tests/Feature/Orders/PhoneTenDigitsTest.php` on e93c7d86, before any change. A search of the tests shows these are the only ones that use the matcher | 101 tests, 645 assertions, OK |
| The new tests with the base matcher, at 4050ff79 and again with the final tests (the matcher was then restored and its hash checked) | **15 of 21 failed** both times: 14 failures and 1 error. The other 6 are protections that must hold before and after the change: S-344.5.1, 5.2, 5.4, 6.1 (nothing is assigned when it's unclear), 6.2 and 6.5 |
| The same two paths as the first check, on fdc332cb (the final code and tests) | **122 tests, 64,890 assertions, OK:** the same 101 and the 21 new ones |
| Extra: `tests/Feature/Nav` and `tests/Feature/OrderEncode`, which don't use the matcher | 101 and 1,471 tests with no failures (46 PHPUnit deprecations in OrderEncode). They ran while the breaks below were changing the matcher, and weren't compared with the base |
| Extra, on the final code: `tests/Feature/CPP` with `tests/Unit`, and all of `tests/Feature/Orders` | 245 and 45 tests with no failures (2 and 1 PHPUnit deprecations). They weren't compared with the base. An extra run of `tests/Feature/NightRun` and `tests/Feature/StaffActivity` was stopped before it finished, so it has no result |

**Evidence for each story** (the tests are `test_S_344_<number>_*`)

| Story | Tests | On the base |
|---|---|---|
| S-344.1 | 1.1 to 1.3: names, items, pages and senders, with and without a name, and a phone that's no longer shared | All 3 fail: the row isn't matched |
| S-344.2 | 2.1: `Ã‘` in each kind of text, on either side. The names, items, pages and senders checked are shown as today, and a waybill is never repaired | Fails: not matched |
| S-344.3 | 3.1: pairs that must never match, each tried as a name, item, page and sender. 3.2: two people on one phone. 3.3: every Unicode character | 3.1's "never match" checks pass, then it fails on rows that should now match. 3.2 fails on its first check, where Ana Piña's row should match her order. 3.3 fails because `anyCase()` doesn't exist there |
| S-344.4 | 4.1: 10 pairs with invalid bytes, each as a name, item, page and sender | The "never match" checks pass. It fails on the valid text beside invalid text |
| S-344.5 | 5.1 to 5.4 | 5.3 fails: the sender isn't found. The others pass, as they should |
| S-344.6 | 6.1 (2 tests) to 6.6 | 4 fail: 6.1 (what isn't part of the choice), 6.3, 6.4 and 6.6. The other 3 pass, as they should |
| S-344.7 | 7.1: a real .xlsx through the upload, the check, the page and Update. It checks each waybill, and that no other order data changes. 7.2: the large upload | Both fail. 7.1 stops when the page doesn't show the page name found through the sender, before it reaches the waybills. 7.2 stops because there are no new matches |

In 7.1, the test sends a made-up file and deletes it afterwards, and doesn't check its bytes. The change doesn't touch the code that saves the file, and the new code only reads the rows.

## Random comparison

`test_S_344_6_6_*` sends the same made-up uploads through the copy of the base matcher and the new one. They include duplicate names, orders and rows, shared and blank phones, different CODs, items, pages and senders, cancelled rows, repeated rows with the same waybill, invalid bytes, `Ã‘`, emoji, and letters that look alike. The seed is fixed, so a run can be repeated. `JNT344_UPLOADS` and `JNT344_SEED` change how many uploads run and the seed.

- The expected new matches come from `allowedNewMatches()` in the test. It compares the made-up rows and orders in pairs, using its own list of letters and the base's result. It shares no code with the matcher. **The new result must be exactly the base's matches plus these.** So the test also fails if an allowed match is missing.
- Each new match must have a reason why today's rule left it out. Everything else the screen gets must be the same: every other field of each row, the counts, the "not in Excel" rows and the waybills to write.

**On the final code: 60,000 uploads (20,000 each for seeds 1, 2 and 3), and no match was changed or removed.** The test suite runs 1,500 uploads with seed 344: 1,419 of today's matches, none changed or removed, and 471 new ones.

| | Seed 1 | Seed 2 | Seed 3 | Total |
|---|---|---|---|---|
| Rows that aren't cancelled | 133,373 | 133,110 | 133,077 | 399,560 |
| Cancelled rows | 12,481 | 12,487 | 12,582 | 37,550 |
| Orders | 100,401 | 100,458 | 100,321 | 301,180 |
| Today's matches | 19,338 | 19,041 | 19,443 | 57,822 |
| **Changed or removed** | **0** | **0** | **0** | **0** |
| New matches, all allowed and explained | 6,255 | 6,371 | 6,379 | 19,005 |
| Still unmatched with the new matcher | 107,780 | 107,698 | 107,255 | 322,733 |
| Of these, rows that fit a free order but were left out as unclear | 7,586 | 7,404 | 7,700 | 22,690 |

Why today's rule left out the 19,005 new matches (one can have several reasons): the item in 8,577, the sender in 5,490, the name in 4,923, the page in 4,561, and only the phone no longer being shared in 83. Each upload has one extra row that never matches, so 60,000 of the unmatched rows are these. The texts were chosen to be hard, so these numbers don't show how many matches a real upload would gain.

## Broken on purpose

A scratch script broke the matcher in one way at a time, ran the new tests except the large upload, restored the file, and checked its hash at the end. **All 46 breaks on fdc332cb, with the final tests, made at least one test fail.** The numbers in brackets are the failing tests.

| Group | Breaks |
|---|---|
| Letters | T1 no pair check (3.1, 3.3, 6.6). T2 and T3 `mb_strtolower`, on invalid text only and on all text (4.1 and others). T4 no `Ã‘` repair (2.1, 5.2, 6.6, 7.1). T5 the repair in `normText`, which changes what's shown (2.1, 6.6, 7.1). T6 symbols change too (3.1). T7 accents removed (8 tests). T8 "?" also matches ñ (3.1). T9 the page and item compared as one text (6.6). T10 emoji and symbols dropped (3.1, 3.3) |
| Each place a key is made | P1 to P8, in the table above. P7 is caught only by the random comparison, and the others also by tests of their own |
| Senders | S1 the new lookup goes before today's (5.1, 5.4, 6.6). S2 different pages, the first one wins (5.2, 6.6). S3 only the names today's lookup kept (5.2). S4 the page shown depends on the order of the rows (5.3). S5 a blank page doesn't count (5.2, 6.6). S6 a row found by the new lookup joins today's rule (5.4, 6.6). S7 that row is still counted as not mapped (1.2, 5.3, 6.6) |
| Today's matches | C1 the new rule replaces today's, in one pass (7 tests). C5 a used order is used again (6.5, 6.6). C6 a matched row moves (6.5) |
| Clear choice | C2 several orders, the first one wins (6.1, 6.3, 6.6, 7.1). C3 only free orders are counted (6.5). C4 only free rows and orders are counted (5.4, 6.2, 6.5, 6.6). C7 different waybills, the first one wins (6.1, 6.6). C8 rows without a waybill are one parcel (6.1, 6.6). C9 waybills compared as numbers (6.1). C10 the same parcel again makes it unclear (6.3, 6.6). C18 "\|" between the parts of the new key (6.5). C19 no COD in the key (6.1, 6.6). C21 the last row gets the order (6.1, 6.3, 6.6) |
| Shared phones | C11 no name needed (7 tests). C12 and C13 the names on the rows, or on the orders, don't count (5 and 7 tests). C14 and C15 no name needed without a phone, or with phone `0` (6.4, 6.6). C16 two blank names are the same (6.4, 6.6). C17 the name is always needed (5 tests) |
| What's shown | C20 a newly matched order stays in "not in Excel" (1.1, 6.6, 7.1) |

**The first run, on 9c11f30d, had 44 breaks and caught 42.** T8 and C3 survived because the tests had no case for them. In T8, plain A-Z text skips the changed code, so `Pi?a` couldn't catch it. In C3, only a "|" in a key can separate the used order from its row. be2ed78c added cases for both. It also fixed emoji pairs whose extra spaces could hide a dropped emoji (T10 is new), and added a check to 5.1 that catches S1. P8 was added for the final code. A separate `mb_check_encoding` check was removed before 9c11f30d because it repeated another protection, so breaking either one alone wouldn't have failed a test.

## Large upload

12,000 Excel rows and 12,020 orders. One row in 10 differs from its order only in Ñ, and one in 50 is on one shared phone. `test_S_344_7_2_*` ran in 5 separate processes with `JNT344_ROUNDS=2`, so each matcher ran 10 times for each kind of upload. They took turns, and swapped who goes first each round. Nothing else of this job ran at the same time, but other work on the PC may have. The new matcher keeps all of the base's matches and adds exactly the 1,200 that differ only in Ñ, each with its own waybill.

| Upload | Matcher | Average time | Max time | Average extra memory | Max extra memory |
|---|---|---|---|---|---|
| Real .xlsx, the whole check | base | 1.551 s | 1.702 s | 102.9 MB | 103.8 MB |
| | new | 1.663 s (+0.11 s, 7%) | 1.913 s | 112.6 MB | 116.5 MB |
| Rows already read (no .xlsx reading) | base | 0.387 s | 0.428 s | 54.5 MB | 54.5 MB |
| | new | 0.459 s (+0.07 s, 19%) | 0.501 s | 55.0 MB | 55.0 MB |

- **Almost all of the real file's extra memory is from the order they run in, not the new rule.** A scratch copy put the base in both places. The second place used 112.0 MB on average, and the first used 102.9 MB. That leaves about 0.6 MB for the new matcher. Without the file reading, it's 0.5 MB.
- **When almost every row differs** (11,280 new matches): a scratch copy of the test, in 3 processes with 2 rounds each.

  | Upload | Matcher | Average time | Max time | Average extra memory | Max extra memory |
  |---|---|---|---|---|---|
  | Real .xlsx, the whole check | base | 1.866 s | 2.151 s | 99.9 MB | 100.8 MB |
  | | new | 2.254 s | 2.784 s | 114.4 MB | 118.3 MB |
  | Rows already read | base | 0.457 s | 0.537 s | 51.5 MB | 51.5 MB |
  | | new | 0.817 s | 0.952 s | 56.8 MB | 56.8 MB |

  The first version of `matchAnyCase()` used 73.7 MB in this last case, so its groups were made smaller (fdc332cb). The 73.7 MB is from a run that overlapped another process.
- **Not counted:** one set of timings that overlapped a random run, and the runs with 10 rounds in one process. The first 10-round run printed nothing, and its error wasn't saved. The second used up PHP's 1 GB in PhpSpreadsheet. That isn't from this change: with only the base running, each later read of the real file left another 47 to 62 MB in the process (follow-up 1).

## Not tested

- The full suite, a real J&T file, real data, and MySQL. The tests use SQLite, with stand-ins for MySQL's `RIGHT` and `STR_TO_DATE`. Neither the matcher's queries nor the Update's changed.
- Production's PHP version. Composer allows PHP 8.2 and later. The code uses PHP's one-letter case rules because PHP 8.3 and later change how `mb_strtolower` handles a Greek Σ at the end of a word. Only 8.4.16 was run.
- Invalid bytes through a real .xlsx, which can't hold them. The stand-in reader gives them to the rest of the real code.

## Incepxion

`JntCheckerMatcher.php`, `JntCheckerRuns.php`, both checker jobs, the controller, the existing checker tests and `composer.lock` are the same on e93c7d86 and on 1372303e. Of the files this branch changes, only `qa/stories.md` differs there, in older slices. `git merge-tree --write-tree --merge-base=e93c7d86 1372303e a90d9320` ends with exit code 0 and no conflicts, with all the commits as one change. Its matcher and new tests are exactly the same as on this branch. Only this result file changed after a90d9320. The tests weren't run there, and no branch was built. Run this check again if either commit changes before the release.

## Follow-ups (not changed here)

1. After reading an Excel file, the checker doesn't free PhpSpreadsheet's workbook, on the base too. In the test, each later 12,000-row file left another 47 to 62 MB in the same process, even after PHP's clean-up (`gc_collect_cycles()`). If a queue worker handles many uploads before it restarts, its memory may grow the same way. This wasn't measured on a worker. PhpSpreadsheet has `disconnectWorksheets()` for this, but it wasn't tried here.

## Way back

Nothing is released, so for now, leave the branch unmerged. After a release, revert this spec's commits, newest first, as a new release. There's no migration, setting or stored data format to undo. **No way back removes waybills that Update already saved with the new matches.** They stay on their orders, and nothing marks which ones the new rule added. Before Update is pressed, a check changes no orders.
