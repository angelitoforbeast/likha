# Result 322: Address Line 1 written and checked by the strong model, and it is one of the checker codes

**Status:** done (pending the review; nothing deployed; the setting ships off)
**Branch:** `fix/322-address-line-strong-model`, cut from origin/main 0c9c0cce

## Plan

Risk tier: medium (spec). No migration: the shadow result fits in `order_encodes.outputs` (JSON).

**G1. The code rule** (backend, pure): new `App\Services\AddressLineCode`: the token `Address Line`, the 7 place codes, the 8 new
codes, `with(place, missing)`, `has(code)` (exact token, never the bare word "address"), `place(code)`, `only(code)`,
`missing(code)` (order_missing of a code), `forHold(rule, final)` (R2 → Province, R4/R6 → Barangay), `red(code)` (the cells
Checker 1 paints).

**G2. The setting** `order_encode_address_line_model` = off (default) | shadow | live, in `OrderEncode\Settings`
(`addressLineModel()`), read like the other order_encode app settings. Every new behaviour checks it; off = today.

**G3. The strong-model writer**: new `App\Services\OrderEncode\AddressLineWriter`: the tested prompt ($SYS), schema, user text and
request (Responses API, strict json_schema, effort medium, store false), the model and key of AstraEncoder
(`engineSettings()['model']`, `resolveApiKey()`), one retry on a failed call / timeout / invalid JSON, the schema check, the
phone strip ($stripPhone), `AddressLine::isReal`, the 250 cut. No fallback.

**G4. The encode** (`Encoder`, `Checker`, `Runner`, `LiveOrder`):
- live: no weak address-line call (STEP 3, fill_missing L; the address half of name_addr is ignored), no form compose, no purok or
  landmark append; after the place is final, the writer writes ADDRESS; R7 stays the hold; when the line is missing the encode's
  final is the place word plus `Address Line` (`line_missing` in outputs) and LiveOrder writes it over the TO FIX of a hold (the
  hold reason stays in AI ANALYZE); a re-encode clears an old ADDRESS when the line is missing (no fallback).
- staff ADDRESS (edited_address or a staff line in HISTORICAL LOGS): no call, the staff line is checked as the line.
- shadow: everything as off, plus the writer's line, complete and would-be code in `outputs.line_shadow`.

**G5. Readers**: `OrderMissing` (combined values), `OrderVars::basis` (a line code is never read as ✅), `FlowEncode::afterEncode`
and `AddressQuestion::afterEncode` (no Astra when the code is exactly `Address Line`, a note says why),
`MacroCheckerController::blankRowsQuery` and `NightAstraRun::selection` (skip exactly `Address Line`), the To Fix filter
(checked), Checker 1 red cells (`AddressLineCode::red`).

**G6. Other writers in live**: `MacroChecker` (classic), `AstraAddressRules` (through AstraEncoder: `line_code`; a row whose line the
strong model decided keeps its ADDRESS), `validateCheckerToFix` (Validate 1).

**G7.** Backtest command `order-encode:address-line-backtest {--limit=} {--from=} {--to=}` (read-only), compare-final group, help
texts (ChatbotFlowController, editor.blade.php).

**G8.** One failing test per case first (named after the case), red lines recorded, full suite vs base 0c9c0cce, stories, result.

## What shipped

Commits: `01f567fb` spec + empty result, `e48591e5` plan, `ad5e140c` tests (red on 0c9c0cce), `e3a86b40` the change, then this result
and the stories.

### Files
- **New:**
  - `app/Services/AddressLineCode.php`: the code rule (TOKEN, PLACES, CODES, `with`, `of`, `has`, `only`, `place`, `forHold`, `red`). Pure.
  - `app/Services/OrderEncode/AddressLineWriter.php`: the strong model. `SYSTEM` is the dry run's `$SYS` byte for byte (checked with a
    script: identical, 2308 bytes), `SCHEMA`, `input()` (the three blocks of `$mk`), `request()` (Responses API, strict json_schema
    `address_line`, effort medium, store false), `write()` (Astra's model `engineSettings()['model']` and key `resolveApiKey()`, 2 tries,
    120 s each, schema check, `stripPhone` = the dry run's `$stripPhone` plus the reviewer's fix (a leftover "+" or contact label is dropped), `AddressLine::isReal`, the 250 cut through
    `AddressLandmark::compose`), `cost()` (the `ai_checker_prices`, like Astra and the dry run). No batching, metrics or fallback.
  - `app/Console/Commands/OrderEncodeAddressLineBacktest.php`: `order-encode:address-line-backtest {--limit=50} {--from=} {--to=}`.
- **Changed:**
  - `OrderEncode/Settings.php`: `ADDRESS_LINE_MODEL` = `order_encode_address_line_model`, `LINE_MODES`, `addressLineModel()` (default
    off, anything else off), `addressLineLive()`.
  - `OrderEncode/Encoder.php`: writer + mode in the constructor, `keepLine()`; live: STEP 3 `SKIP:STRONG_MODEL`, no fill_missing L, no
    form compose, no purok/landmark append, the strong call after the place (step `address_line_model`: WROTE, NOT_COMPLETE, FAILED,
    KEPT_STAFF), ADDRESS = the accepted line or blank, `outputs.line_missing`, `outputs.final` = place word + Address Line; shadow:
    `outputs.line_shadow` (line, complete, accepted, code, missing, ok).
  - `OrderEncode/Checker.php`: `$lineByModel`: name_addr does not take the address line in live.
  - `OrderEncode/Runner.php`: builds the writer when the setting is not off; the staff ADDRESS (`LiveOrder::keptAddress`).
  - `OrderEncode/LiveOrder.php`: `values()` writes the line code over the TO FIX of a hold; `clearsAddress()` (no fallback on a re-encode);
    `keptAddress()`; `proceed()` writes `Address Line` instead of TO FIX in live.
  - `OrderEncode/OrderMissing.php`: the 4 combined values; `place()` split out (steps 1–5 unchanged).
  - `OrderEncode/OrderVars.php`: `basis()` never reads a line code as ✅.
  - `OrderEncode/FlowEncode.php`: `onlyAddressLine()` + note `ONLY_LINE_NOTE`; `afterEncode` skips Astra.
  - `OrderEncode/AddressQuestion.php`: no spot Astra for only Address Line (the question still runs).
  - `OrderEncode/FinalComparer.php`: checker result `address_line` (own group).
  - `MacroChecker.php` (classic), `AstraAddressRules.php` (`line_code`, `line_by_model`), `AstraEncoder.php` (`lineInput()`),
    `MacroOutputController::validateCheckerToFix` (Validate 1).
  - `NightAstraRun.php`: `whereNotOnlyAddressLine()` in `selection()`; `MacroCheckerController::blankRowsQuery` uses it.
  - `OrderEncodeFinalController.php` + `order-encode/final.blade.php`: the "Address Line codes" count.
  - `ChatbotFlowController.php` (ORDER_VAR_INFO `order_checker`, `order_missing`), `chatbot/editor.blade.php` (help line).
  - `macro_output/index.blade.php`: red cells from `AddressLineCode::red`.
  - `docs/order-encode.md`: order_missing values and a spec 322 section.
  - Tests: new `AddressLineFakes` (trait), `AddressLineTestCase`, `AddressLineWriteTest`, `AddressLineCodeTest`, `AddressLineMissingTest`,
    `AddressLineAstraTest`, `AddressLineCompareTest`, `NightRun/AddressLineWritersTest`; `EncodeWaitTest` (+2 tests, uses the trait);
    `EncodeWaitBuilderTest` (two help-text assertions updated to the new text, S-322.3.9).
- **Migrations:** none. The shadow result is in `order_encodes.outputs` (JSON, already there).

### How the codes are made (live)
- Encode: `final` = `AddressLineCode::with(AddressLineCode::forHold(hold rule, checker final), true)` when the line is missing
  (R2 → Province, R4/R6 → Barangay, R7 → the checker's ✅ → `Address Line`). LiveOrder writes it instead of TO FIX; AI ANALYZE keeps
  "HOLD Rn: …".
- Classic, Astra, Validate 1: `with(their place code, true)` when the final ADDRESS is not a real line; a real line keeps today's code
  (TO FIX for the gate, TO FIX - SHOP DETAILS, the place code).

## Evidence per done-when item

**1. A test for every case, named after its case ID; full suite vs 0c9c0cce.**
- `--filter S_322`: 132 tests, 724 assertions, all pass (after the stripPhone fix, `a3f41df3`; 129 / 706 at e3a86b40). Every case S-322.1.1 … S-322.7.2 has at least one test whose name starts with its case ID
  (S-322.5.1–5.5 share `test_S_322_5_1_to_5_*` with data sets named after each case).
- Full suite, base 0c9c0cce (run in a scratch copy of the base, same vendor): **6835 tests, 3 failures, 15 skipped**. Red at the base:
  - `ExampleTest::test_the_application_returns_a_successful_response`
  - `ItemTableFitScriptTest::test_every_catalog_column_id_has_a_minimum_width_and_a_place_in_the_drop_order`
  - `SharedPagesBasePinTest::test_S_42_4_the_shared_owner_pages_render_byte_for_byte_as_at_the_base with data set "/owner/private"`
- Full suite, branch (e3a86b40): **6964 tests (129 new), 3 failures, 15 skipped**: the same three tests as the base, no new failure.

**2. Red line per slice, watched before the code** (`ad5e140c` on 0c9c0cce code, `--filter S_322`: 129 tests, 87 errors, 23 failures):
- S-322.1: `AddressLineWriteTest::test_S_322_1_1_…` → `Error: Undefined constant App\Services\OrderEncode\Settings::ADDRESS_LINE_MODEL`
- S-322.2: `AddressLineCodeTest::test_S_322_2_3_the_lists_and_the_token` → `Error: Class "App\Services\AddressLineCode" not found`
- S-322.3: `AddressLineMissingTest::test_S_322_3_2_each_new_code_gives_its_order_missing` ("Barangay and Address Line") → `Failed asserting
  that two arrays are identical.` (`-'barangay_address_line'` `+'address_line'`). S-322.3.1, 3.3, 3.4, 3.5 and 3.7 passed at the base:
  they are regressions of today's values (3.1: a row coded `Address Line` already fell to step 6 = `address_line`).
- S-322.4: `NightRun\AddressLineWritersTest::test_S_322_4_2_the_night_run_does_not_select_rows_coded_exactly_address_line` → `Failed
  asserting that an array does not contain 1.`
- S-322.5: `test_S_322_5_1_to_5_the_page_paints_the_cells_from_the_code` → `Failed asserting that two arrays are identical.` (ADDRESS not red)
- S-322.6: `AddressLineWriteTest::test_S_322_6_1_off_is_exactly_as_before` → `Error: Call to undefined method
  App\Services\OrderEncode\Settings::addressLineModel()`; S-322.6.4 → `CommandNotFoundException: The command
  "order-encode:address-line-backtest" does not exist.`; S-322.6.5 → `Failed asserting that two strings are identical.`
- S-322.7: `test_S_322_7_1_classic_ai_checker_on_a_row_with_no_line_writes_the_new_code_when_live` → `Error: Undefined constant
  App\Services\OrderEncode\Settings::ADDRESS_LINE_MODEL`

**3. Readers and writers of APP SCRIPT CHECKER and order_missing** (line numbers at `e3a86b40`).

Changed (writers):
- `app/Services/OrderEncode/Encoder.php:186-209` (final with the line code; shadow would-be code)
- `app/Services/OrderEncode/LiveOrder.php:361` (values: the line code over TO FIX), `:381` (the write), `:229` (proceed: Address Line in live),
  `:142`, `:201`, `:159` (no fallback: ADDRESS cleared)
- `app/Services/MacroChecker.php:436-446` (classic AI Checker)
- `app/Services/AstraAddressRules.php:243`, `:262-263` (Astra; `:177` keeps the strong line)
- `app/Http/Controllers/MacroOutputController.php:744`, `:811-818`, `:852-857`, `:883-897` (Validate 1)

Changed (readers):
- `app/Services/OrderEncode/OrderMissing.php:44-78` (order_missing), `app/Services/OrderEncode/OrderVars.php:95` (basis)
- `app/Services/OrderEncode/FlowEncode.php:128`, `:146-152` and `app/Services/OrderEncode/AddressQuestion.php:35` (Astra skip)
- `app/Services/NightAstraRun.php:65-71`, `:92` (night run) and `app/Http/Controllers/MacroCheckerController.php:109` (buttons)
- `app/Services/AstraEncoder.php:426-440` (`lineInput`)
- `app/Services/OrderEncode/FinalComparer.php:46` (compare-final group), `app/Http/Controllers/OrderEncodeFinalController.php:59`, `:92`, `:107` (count)
- `resources/views/macro_output/index.blade.php:583` (red cells)
- `app/Http/Controllers/ChatbotFlowController.php:46-51`, `resources/views/chatbot/editor.blade.php:933` (help)

Checked and left alone:
- `app/Http/Controllers/MacroOutputController.php:1216-1236` (To Fix filter: `<> ''` and `<> ✅`, so every new code is in it; S-322.5.6)
- `app/Http/Controllers/MacroOutputController.php:357` `validateAddresses` (Validate: writes validate_2 only, never the code)
- `app/Http/Controllers/MacroOutputController.php:907`, `:921` (Validate 1 soft and ✅ writes: unchanged); `app/Services/MacroChecker.php:454`, `:457`
  (gate TO FIX / SHOP DETAILS with a real line: unchanged, S-322.7.2)
- `app/Http/Controllers/MacroCheckerController.php:273` (rowState: returns the value)
- `app/Http/Controllers/MacroExportController.php:41` (export column), `app/Jobs/ImportMacroFromGoogleSheet.php:179` (sheet import copies the sheet's value)
- `app/Services/AiCheckerRowRunner.php:84` (log of the value), `resources/views/encoder/ai_checker_answers.blade.php:146`
- `app/Services/OrderEncode/OrderVars.php:41` (`order_checker` = the row's value), `:44` (`order_missing` through OrderMissing)
- `app/Services/OrderEncode/FinalComparer.php:29` (filled), `app/Console/Commands/OrderEncodeCompareFinal.php`
- `app/Services/OrderEncode/Comparer.php` (the per-sheet compare of spec 130: `final` vs the sheet's O, exact; see Merge danger)
- `app/Services/OrderEncode/FlowEncode.php:184-200` (`holdReason`: any code other than ✅ is `address`, so the new codes are `address`)
- `resources/views/macro_output/index.blade.php:1821` (JS recovery shows the value)

**4. `qa/stories.md`**: `## Slice 322 – Address Line 1 written and checked by the strong model`, 7 stories, 45 cases, Test and Last run filled.

**5. Pushed**: `git push -u origin fix/322-address-line-strong-model` (see Merge danger).

## Story changes
- The slice is added as written in the spec. Two notes in the rows: S-322.2.8 states the longest code is 38 characters (the spec's 29 is
  `Full Address and Address Line`); S-322.1.3 has the data sets "contact: 09171234567", and, from the reviewer's ruling on the stripPhone gap, "contact: +63 917 123 4567",
  "cp: +639171234567" (both an Address Line code) and "Prk 2, near school, +63 917 123 4567" ("Prk 2, near school").
- Existing tests changed: `EncodeWaitBuilderTest::test_S_315_1_the_variable_picker_lists_order_missing_with_help` and
  `test_S_315_3_the_form_summary_port_label_and_help_explain_the_wait_and_order_missing` assert the old help text; updated to the new text
  (S-322.3.9). `EncodeWaitTest` uses the new fake trait for its two S-322 tests; its S-315 tests are unchanged.

## Rulings
- Ruling: in live the weak model's name_addr call still runs when the name is missing, and its address_line1 is ignored — the spec keeps the
  weak model's other fields and that call is the name call — cost if wrong: one weak call per such order still asks for an address it does not use.
- Ruling: in live no purok or landmark is appended to the strong line — the dry run's numbers (purok 97.7%, numbers 95.1%, 0 invented) are for
  the model's line alone, and S-322.1.1 says ADDRESS is the model's line — cost if wrong: the 2.3% of puroks the model drops are not re-added by code.
- Ruling: ADDRESS gets the line only when the model says complete and `AddressLine::isReal` agrees; otherwise ADDRESS is blank (the model's
  partial line is kept in the `address_line_model` step) — "no fallback" — cost if wrong: staff see a blank cell where a partial line existed.
- Ruling: a re-encode in live clears an old ADDRESS when the new line is missing (a staff-edited ADDRESS is never cleared) — S-322.1.4 "no fallback to
  the old ADDRESS, even when that one looks real" — cost if wrong: an earlier line is gone from the cell (it stays in HISTORICAL LOGS).
- Ruling: a staff ADDRESS (edited_address, or a staff line for ADDRESS in HISTORICAL LOGS, the same test LiveOrder already uses) means no strong
  call in shadow and live; the staff line is judged with isReal — S-322.1.8 — cost if wrong: shadow has no strong line for those rows.
- Ruling: shadow and live also call the strong model on import-shadow encodes (`mode = import`, under the ImportShadow cap) — "for every order" —
  cost if wrong: about $0.0002 per imported order encoded while the setting is not off.
- Ruling: 120 s timeout per call, at most 2 calls (the dry run used 180 s) — both must fit in the 600 s encode job with the weak calls — cost if
  wrong: a call slower than 120 s counts as a failure and the order gets the Address Line code (never PROCEED).
- Ruling: no Astra key (resolveApiKey null) in live = no call and the Address Line code — "no fallback", never PROCEED — cost if wrong: every
  live order is held until the key is set.
- Ruling: the longest code is `Province and Barangay and Address Line`, 38 characters (the spec says 29, which is `Full Address and Address Line`);
  both are tested; both fit Astra's 60 cut and the 64 of ai_checker_logs.final_code — no cost.
- Ruling: Validate 1 takes the place word from its own hierarchy: province invalid → Full Address, city invalid → City and Barangay, barangay invalid →
  Barangay — that hierarchy cannot judge the lower parts, as OrderMissing does — cost if wrong: three red cells where only the province is wrong
  (order_missing re-checks the J&T list and still says `province_address_line` when only the province is wrong).
- Ruling: a real line with a blacklisted address keyword stays TO FIX in Validate 1 — it is not a missing line and the bot cannot ask for it.
- Ruling: the AI Checker (classic) button skips rows coded exactly `Address Line` too — `blankRowsQuery` serves both buttons and has no engine;
  neither engine can find the customer's street — cost if wrong: staff use the per-row AI Fix for those rows.
- Ruling: in live, Astra keeps ADDRESS only on a row whose line the strong model decided (the code has Address Line, or the row's last done encode
  has `line_missing`); other rows (imports, rows from before) keep today's Astra ADDRESS logic, with the new code when no real line — S-322.4.4 and
  "do not change the Astra place logic" — cost if wrong: an imported row in live may still get Astra's form line.
- Ruling: `$stripPhone` is copied exactly except for one fix. **Fixed (the reviewer's ruling):** "contact: +63 917 123 4567" used to leave "contact: +",
  which passed `isReal`. Now `+` is in the trim set, and a contact label left dangling by the strip (cp, cel, cell, cellphone, contact, phone,
  mobile, tel, gcash, at the end of the line, up to 3 in a row) is dropped. The rest of the function is unchanged.
  - Red first (`36718497` on `e3a86b40`): `test_S_322_1_3_…` data set "a label and a +63 phone with spaces" → `Failed asserting that two strings are
    identical.` (`-''` `+'contact: +'`). The data set "a line, then a +63 phone" was red too (`+'Prk 2, near school, +'`).
  - "cp: +639171234567" was already held at e3a86b40, because `isReal` rejects "cp: +".
  - Commit `a3f41df3`.
- Ruling: `AddressLineCode::with()` turns a non-place code (TO FIX, blank) plus a missing line into `Address Line`, and the Astra intent codes
  (CANCEL?, INQUIRY?) keep their own code — S-322.2.5 "the Address Line code wins" — no cost.
- Ruling: shadow's would-be code: the place code with Address Line when the line is not accepted; TO FIX when another (non-R7) hold exists; else
  the checker's final — what live would have written.
- Ruling: the per-sheet compare (`Comparer`, spec 130) is left alone; only compare-final was asked — cost if wrong: in a page set to shadow with a
  compare sheet, a new code shows as `different` in /order-encode.
- Ruling: /order-encode's cost tile uses `config/order_encode.prices`, which has no entry for Astra's model, so the strong tokens are priced at
  `default` there; the backtest and the steps use `ai_checker_prices` (Astra's price) — left alone — cost if wrong: that tile is off by the price gap.

## Merge danger
- **Migration:** none.
- **Setting:** `order_encode_address_line_model` in `app_settings`, values `off` | `shadow` | `live`; no row (or any other value) = `off`. Ships `off`.
  Nothing in the code is site-specific; Likha and Incepxion read the same key.
- **Cost per order in live (and shadow):** one call to Astra's model (`astra_encoder_model`), two on a retry. The dry run measured about **$0.0002 and
  3 s per order** at the configured model. The price follows that setting: at `gpt-6-astra`'s configured price (10 / 50 USD per 1M tokens) the
  same ~900 in / 120 out tokens would be about $0.015. Shadow costs the same as live. The backtest prints the real total.
- **What staff see (live only):** the 8 new codes in APP SCRIPT CHECKER (`Address Line`, `Barangay and Address Line`, …); a red ADDRESS cell
  for them on Checker 1; they are in the To Fix filter; ADDRESS is blank when the model has no complete line (also on a re-encode); Validate 1 writes
  `Address Line` (or place + Address Line) instead of TO FIX for a ✅ or blank row with no real line; Astra, the night run and the AI Checker /
  Astra buttons skip rows coded exactly `Address Line` (a note on the order says why); /order-encode/final counts "Address Line codes".
- **Flow 33:** needs Condition rows for the new `order_missing` values (`address_line`, `barangay_address_line`, `city_address_line`,
  `province_address_line`, `full_address_address_line`), and its else branch must not send "Order Confirmed" before `live` is turned on (a
  TO FIX for another reason keeps a blank order_missing and still takes the else branch).
- **Revert:** set `order_encode_address_line_model` to `off` (immediate: the next encodes are as before; codes already written stay on their
  rows, stay in the To Fix filter and still map in order_missing), then `git revert` of `e3a86b40` (and `ad5e140c` for the tests).
- **Incepxion cherry-pick touches:** `app/Console/Commands/OrderEncodeAddressLineBacktest.php` (new), `app/Services/AddressLineCode.php` (new),
  `app/Services/OrderEncode/AddressLineWriter.php` (new), `app/Http/Controllers/ChatbotFlowController.php`, `MacroCheckerController.php`,
  `MacroOutputController.php`, `OrderEncodeFinalController.php`, `app/Services/AstraAddressRules.php`, `AstraEncoder.php`, `MacroChecker.php`,
  `NightAstraRun.php`, `app/Services/OrderEncode/{AddressQuestion,Checker,Encoder,FinalComparer,FlowEncode,LiveOrder,OrderMissing,OrderVars,Runner,Settings}.php`,
  `resources/views/chatbot/editor.blade.php`, `resources/views/macro_output/index.blade.php`, `resources/views/order-encode/final.blade.php`,
  `docs/order-encode.md`, the spec and result, `qa/stories.md`, and the tests listed above.
- **Read-only check after the release** (each site):
  - `php artisan list | grep address-line-backtest` shows the command;
  - `SELECT value FROM app_settings WHERE key = 'order_encode_address_line_model';` → no row or `off`;
  - `SELECT COUNT(*) FROM macro_output WHERE "APP SCRIPT CHECKER" LIKE '%Address Line%';` → 0 while off;
  - the newest `order_encodes` rows have no `line_missing` / `line_shadow` in `outputs` and no `address_line_model` step while off.
