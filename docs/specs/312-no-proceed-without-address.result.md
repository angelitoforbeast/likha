# 312 · Result

## Plan
(Written before the code, then changed by amendments 312-1 and 312-2; see Story changes.)
1. Base: full suite on 3c187bb5 before any code change (count under Evidence).
2. NA-1, one rule in one place: `AddressLandmark::isPlaceholderAddress()` also treats a bare field label as empty
   ("Address:", "Address Line 1:", "Addr:", "Street:", "Purok:", "House No.:", with or without a colon, any case and
   spacing); a label followed by ":" / "-" / "=" is a placeholder when what follows is empty or itself a placeholder.
   Everything that already uses the rule picks it up.
3. NA-3, one reason text `AddressLandmark::NO_ADDRESS_LINE` = "no address line", and the gate in every path that writes
   PROCEED in code: the encode (hold R7 → TO FIX), `LiveOrder`, the classic AI check (`MacroChecker`), the shared gate
   `validateRow`, Astra (`AstraAddressRules::decide`) and the Validate button.
4. NA-3 E: an ADDRESS of only the barangay/city/province stays allowed (as today); give a server count.
5. Tests first (three new files), then the code, then the full suite against the base, then this file, then push.

## What shipped
Branch `fix/312-no-proceed-without-address` (base 3c187bb5). Commits: 5cc854cc (spec + skeleton), 0da7e844 (plan),
c44909df (code + tests, amendments 1–2), 96a2fa7a (code + tests, amendments 3–4), then this result. The first test
files were written before the code; the amendment tests were written alongside their code. Tests are committed with
their code (no separate red commit).

| Where | Change |
|---|---|
| `App\Services\AddressLine` (new; `classify` is pure, `isReal` reads two settings) | `classify($address, $barangay, $city, $province, $junk)` gives the reason class, code only (no AI, amendment 312-4); `isReal(...)` = `real`, or `location_only` when the site setting is `allow`; `locationOnlyMode()` reads `app_settings.address_location_only` (`fix` default, `allow`; anything else or an unreadable table = `fix`); `junk()` reads the junk lists from `app_settings.address_junk_values` (JSON `{"label":[],"filler":[],"punctuation":[],"prefix":[]}`, each key present replaces its default; no row, broken JSON or an unreadable table = `DEFAULT_JUNK`, the amendment 312-3 list); `shape()` gives a text-free shape for the server count. |
| `AddressLandmark` | `isPlaceholderAddress()` also knows bare field labels (`FIELD_LABEL`) and "label: placeholder". New constant `NO_ADDRESS_LINE` = "no address line". `clean()`, `apply()`, `compose()` unchanged; 311's callers (FormAddress, the landmark step) keep `isPlaceholderAddress`. |
| `OrderEncode\Encoder` | STEP 3 and fill_missing: an answer that is not `isReal` (with the form's own province/city/barangay) becomes empty (`PLACEHOLDER`). After the checker: D that is not `isReal` is cleared (`address_placeholder` `CLEARED`). New gate R7: a ✅ order whose D is not `isReal` gets `proceed = false`, `hold = {rule: R7, reason: "no address line"}` and step `rule_hold` `HOLD:R7`, in improved and sheet mode. The STEP 3 prompt also says to return an empty string, never a field label. |
| `OrderEncode\Rules` | R7 documented, `Rules::NO_ADDRESS = 'R7'`. |
| `OrderEncode\LiveOrder` | `update` / `encodeRow`: PROCEED only when the ADDRESS the row ends with `isReal` (a staff-kept label stays and the row gets TO FIX + "HOLD R7: no address line"). `create` relies on the encode's R7. |
| `OrderEncode\Checker::finalizeNameAddr` | "filled" = `isReal(D, G, F, E)`; an answer is written only when it `isReal`. |
| `OrderEncode\AddressQuestion`, `FlowEncode`, `OrderVars` | R7 is an address hold; the "blank address" check is "not `isReal`". |
| `MacroChecker` (classic AI check) | NAMEADDR fills an ADDRESS that is not `isReal` from the chat like an empty one, and never writes an answer that is not `isReal`. Gate: a ✅ row whose final ADDRESS is not `isReal` gets APP SCRIPT CHECKER `TO FIX`, gate `hard = ["no address line"]`, evidence `GATE: TO FIX — no address line`, no STATUS. `validateRow` names it `ADDRESS: no address line`. |
| `AstraAddressRules::decide` (Astra) | An address composed from Astra's form that is not `isReal` is not written. A ✅ row whose final ADDRESS is not `isReal` gets code `TO FIX`, evidence `GATE: TO FIX — no address line`, no STATUS; the gate is not called. |
| `MacroOutputController::validateCheckerToFix` (Validate button) | An ADDRESS that is not `isReal` is invalid like a blank one (TO FIX instead of ✅). The setting is read once per click. |
| `tests/Feature/NightRun/AstraAddressRulesTest.php` | The S-33.4 pin: the three cases with no form (so no ADDRESS) now end `TO FIX` instead of `✅` (both without STATUS, as before); the frozen fixture is untouched, the override is in the test. |

### The reason classes (`AddressLine::classify`)
Checked against the row's own barangay, city and province, as stored (J&T labels such as "LAHUG (POB.)", "QUEZON-CITY"):
each place is removed as a whole phrase, also without "City" / "(Pob.)" / "Province" / "City of" / "Brgy".

1. `empty`: blank.
1b. The junk lists (setting, seeded with `DEFAULT_JUNK`): the whole value, lowercased with one space (also without a
   trailing "."), found in `label` / `filler` / `punctuation` → that class. Seeded values: labels "address:", "address line
   1:", "landmark:", "address: landmark", "house number, purok/sitio, landmark", "house number: purok/sitio: address:
   landmark:", "house number", "landmark"; fillers "n/a", "[n/a]", "na", "none", "wala", "wala po", "(wala po)", "not
   provided", "[not provided]", "(not provided)", "[missing]", "[kulang]", "[please provide]", "hindi pa ibinigay",
   "[hindi pa ibinigay]", "[hindi ibinigay]", "[walang ibinigay]", "[walang nakalagay]", "(walang nakalagay)", "[walang
   na-mention]", "[walang namention]", "(walang namention)", "wala pong namention", "(wala pong namention)", "wala pong
   nabanggit", "(walang nabanggit)", "[walang nabanggit]", "not found inc details", "cannot proceed"; punctuation "-",
   "---", ".", "?", "*", "#"; prefixes "not found ", "no address line", "no address provided", "no address line 1".
2. A label in front is stripped, repeatedly: a field label (address, addr, address line 1, complete/full address, street,
   purok, sitio, purok/sitio, house no/number/#, house/lot, landmark) followed by `:` `-` `=` `,` `;` or the end, or the AI
   note "no address line(,)". If nothing is left, or the rest is a placeholder → `label`. If the label was a part label
   (Purok, Sitio, Street, House No.) and something is left → `real` ("Purok: 3" = "Purok 3").
3. No label stripped and the value starts with a junk prefix → `filler` ("not found in details", "no address line 1 or
   landmark provided."). A label stripped first wins: "no address line, near chapel" is judged on "near chapel".
4. No label and a placeholder (311's list: "n/a", "wala", "[n/a]", "not provided"…) → `filler`, or `punctuation` when it
   has no letter or digit.
5. Otherwise, after removing punctuation, symbols and emoji, "Address Line 1" anywhere, and the row's places, each word is:
   an address word → `real` at once (purok, prk, sitio, zone, blk, block, lot, phase, street, road, avenue/ave, drive,
   extension/ext, village, subd, compound, near, tapat, likod, harap, beside, malapit, katabi, tabi, landmark,
   building/bldg, unit, apartment/apt, highway/hwy), a digit, a street abbreviation (st, rd, dr, ph), a place word (brgy,
   barangay, city, municipality, province, pob, poblacion, town, of), a filler (address, line, house, number, no, na,
   none, wala, null, test, same, ok, okay, yes, unknown, not, provided, found, details, cannot, proceed, kulang, hindi,
   ibinigay, nakalagay, po, lang, please, provide, salamat, sa, ng, the, and…), a word of 3+ letters, or a 1–2 letter
   fragment.
6. Then: a 3+ letter word → `real` (but a value wholly in ( ) or [ ] with no digit and no street word is a note →
   `filler`: "[kulang na detalye]"); label + digit or place → `label_plus_location`; label → `label`; digit → `real`
   ("9", "9, B"); fragment or a lone abbreviation → `fragment` ("s B", "St"); filler → `filler`; place →
   `location_only`; nothing → `punctuation`.

`isReal`: `real` always; `location_only` only when the site setting is `allow` (default `fix`). Every other class is
never an address line: the encode, the checker and the classic check fill it from the chat; if the chat has none, no
PROCEED (the encode's R7 → TO FIX → spot Astra).

### Every path that can set PROCEED (NA-3) and what each now does
The missing-address status everywhere is **TO FIX** in APP SCRIPT CHECKER, with STATUS left empty, and the reason line
"no address line".

| Path | Who calls it | Without a real address line |
|---|---|---|
| Encode: `Encoder::run` → `LiveOrder::create` / `update` / `encodeRow` (the Likha encode's auto PROCEED; Encode order step, Upload to macro + encode, re-encode of an open row, the express lane) | flow runs, `EncodeOrder` job, `Runner` | hold R7: APP SCRIPT CHECKER `TO FIX`, AI ANALYZE `HOLD R7: no address line`, step `rule_hold HOLD:R7`, no STATUS; address question / spot Astra as for any address hold |
| `LiveOrder::update` / `encodeRow` when the row keeps an old ADDRESS (staff edit) | same | same TO FIX + HOLD R7 line when the kept ADDRESS is not real |
| Classic AI check: `MacroChecker::processRow` / `runFixSequence` | checker_1 run-row (engine classic), the AI checker batch, the night run with the classic engine, `AiCheckerRowRunner` | `TO FIX`, gate `hard: ["no address line"]`, evidence `GATE: TO FIX — no address line` (in `ai_checker_logs.evidence` and AI EVIDENCE); pass 2 with the Pancake chat now runs for these rows (the code is not ✅) |
| Astra: `AstraEncoder::processRow` → `AstraAddressRules::decide` | night run, spot Astra, Encode-order Astra, run-row engine astra, replays/dry runs (read only) | code `TO FIX`, evidence `GATE: TO FIX — no address line`, AI ANALYZE ends "· TO FIX" |
| Shared gate `MacroChecker::validateRow` (used by the classic check and Astra) | both above | hard `ADDRESS: no address line` |
| Validate button `MacroOutputController::validateCheckerToFix` (sets ✅ or TO FIX, never STATUS) | staff, /macro_output | TO FIX instead of ✅, like a blank ADDRESS |
| Not changed: staff setting STATUS by hand (`MacroOutputController::updateField` / `update`, the dropdown) and the Google Sheet import (`ImportMacroFromGoogleSheet` copies the sheet's STATUS) | staff, trusted pipeline | unchanged: these are people's decisions, not code |

## Evidence per done-when item

1. **A test for every H, N and E case passes** (three new files; fake OpenAI everywhere, `Http::preventStrayRequests`):

   | Case | Test |
   |---|---|
   | NA-1 H labels/fillers → placeholder | `AddressLabelPlaceholderTest::test_S_312_NA1_H_a_label_or_filler_is_a_placeholder` (32 values: the spec's list, without colons, the Incepxion values) |
   | NA-1 H real short addresses stay real | `..._NA1_H_a_real_short_address_stays_real` (17: "Purok 3", "Blk 2 Lot 5", "Zone 1", "123", "Sitio Ilaya", "Address: Purok 3", "Purok: 3"…) |
   | NA-1 E case and spacing variants | `..._NA1_E_case_and_spacing_variants_are_placeholders` (9: "  ADDRESS : ", "address line 1 :"…) |
   | 312-1/2/3 table, both directions | `..._A2_every_shape_gets_its_class` and `..._A2_is_real_follows_the_class_and_the_location_only_setting`, the same 126 cases (label 19, filler 42, punctuation 12, fragment 6, label_plus_location 4, location_only 11, real 30, empty 2), each checked for its class and for `isReal` under `allow` and `fix`; `..._A2_without_the_row_places_a_place_name_is_a_word`; `..._A2_the_shape_for_the_server_count_has_no_customer_text` (7) |
   | NA-2 H label → filled from the chat | `AddressLabelPlaceholderTest::test_S_312_NA2_H_a_label_address_is_filled_from_the_chat` (5 labels, checker direct); `NoProceedWithoutAddressTest::test_S_312_NA2_H_a_label_address_is_filled_from_the_chat_and_can_proceed` (full encode → "Purok 3, Mabini St", PROCEED); `NoProceedWithoutAddressGateTest::test_S_312_NA2_H_the_classic_check_fills_a_label_address_from_the_chat_and_proceeds` |
   | NA-2 N label, only places in the chat → stays empty | `AddressLabelPlaceholderTest::test_S_312_NA2_N_a_label_with_only_places_in_the_chat_gets_no_address_from_the_checker`, `..._NA2_a_label_answer_from_the_ai_is_never_written`; the full encode in NA-3 H below |
   | NA-3 H no address anywhere → TO FIX with the reason | encode: `NoProceedWithoutAddressTest::test_S_312_NA3_H_a_label_with_no_address_anywhere_is_to_fix_with_the_reason` (ADDRESS '', STATUS null, TO FIX, "HOLD R7: no address line", step HOLD:R7, holdReason "address"), `..._NA3_N_an_empty_address_is_to_fix_too`, `..._A2_junk_is_always_to_fix` (7), `..._A3_an_r7_hold_queues_spot_astra`, `..._NA3_the_no_address_hold_asks_the_address_question`, `..._NA3_an_open_row_that_keeps_a_staff_label_does_not_proceed`; classic: `NoProceedWithoutAddressGateTest::test_S_312_NA3_H_the_classic_check_gives_to_fix_with_the_reason_when_there_is_no_address_line` (5: empty, "Address:", "Address Line 1:", "n/a", "address line 1: not provided"; evidence "GATE: TO FIX — no address line"), `..._A2_junk_is_to_fix_in_the_classic_check` (6), `..._NA3_the_classic_check_never_writes_a_label_answer`; Astra: `..._NA3_H_astra_gives_to_fix_with_the_reason_when_there_is_no_address_line` (5, old and new rules), `..._A2_astra_gives_to_fix_to_junk_and_follows_the_setting_for_the_places`, `..._NA3_astra_never_writes_a_label_from_its_form`; shared gate: `..._NA3_the_shared_gate_names_a_label_address`; Validate button: `..._NA3_the_validate_button_gives_to_fix_to_a_label_address` |
   | NA-3 H real address → PROCEED as today | `NoProceedWithoutAddressTest::test_S_312_NA3_H_a_real_address_proceeds_as_today`, `..._NA3_an_open_row_with_a_label_gets_the_real_address_and_proceeds`; `NoProceedWithoutAddressGateTest::test_S_312_NA3_H_a_real_address_proceeds_as_today_in_the_classic_check`, `..._NA3_H_astra_proceeds_with_a_real_address_as_today`; and every existing OrderEncode / NightRun test (their addresses are real) |
   | NA-3 E only the places | `NoProceedWithoutAddressTest::test_S_312_NA3_E_an_address_of_only_the_places_follows_the_site_setting` (4 shapes: `fix` default → R7/TO FIX, `allow` → PROCEED), `..._A3_the_location_only_setting_is_read_from_app_settings_and_defaults_to_fix`; classic and Astra: `NoProceedWithoutAddressGateTest::test_S_312_NA3_E_an_address_of_only_the_places_follows_the_site_setting_in_the_classic_check`, `..._A2_astra_gives_to_fix_to_junk_and_follows_the_setting_for_the_places` |
   | NA-4 H AI says "Address:" → saved empty | `NoProceedWithoutAddressTest::test_S_312_NA4_H_a_label_from_the_ai_is_saved_as_an_empty_address` (STEP 3 and fill_missing `PLACEHOLDER`, ADDRESS '') |
   | NA-4 N real AI address → unchanged | `..._NA4_N_a_real_address_from_the_ai_is_saved_unchanged` |
   | 312-3 junk list is a setting | `NoProceedWithoutAddressTest::test_S_312_A3_the_junk_list_is_a_site_setting` (no row = seeded list; a new filler and prefix take effect; a missing key keeps its default; broken JSON = seeded list) |

   Targeted, on the tip: `tests/Feature/OrderEncode`, `NightRun`, `PancakePsid`, `Orders` (incl. the three new files):
   1,462 tests, 8,816 assertions, OK.

   **Full suite vs base** (Herd PHP 8.4, `-d memory_limit=4G`, `vendor/bin/phpunit`):

   | Run | Tests | Assertions | Errors | Failures | Skipped |
   |---|---|---|---|---|---|
   | Base 3c187bb5 (before any code change) | 6135 | 107709 | 0 | 3 | 15 |
   | Tip 96a2fa7a | 6508 | 108503 | 0 | 3 | 15 |

   - +373 tests are the three new files (36 methods with their data sets). No new failures, no red of this spec.
   - The 3 failures are the same on both runs, all known: `ExampleTest::test_the_application_returns_a_successful_response`,
     `ItemTableFitScriptTest::test_every_catalog_column_id_has_a_minimum_width_and_a_place_in_the_drop_order`,
     `SharedPagesBasePinTest::test_S_42_4_the_shared_owner_pages_render_byte_for_byte_as_at_the_base` ("/owner/private").
   - One existing test changed on purpose: `AstraAddressRulesTest::test_S_33_4` (three no-form cases now `TO FIX`; see
     Rulings).

2. **Every path that can set PROCEED**: the table under What shipped. The missing-address status is TO FIX (APP SCRIPT
   CHECKER) with STATUS empty and the reason "no address line"; the final patterns are the reason classes and the seeded
   junk lists above (plus 311's `isPlaceholderAddress`, extended with the bare field labels: address, addr, address line
   1, complete/full/exact/home/delivery/shipping address, street, street name, st, purok, purok/sitio, sitio, house,
   house no/number/num/#, house/lot, lot, blk, block, zone, landmark, subdivision, subd, village, with ":" "-" "=" or
   nothing after, or a placeholder after).
3. **Pushed** `fix/312-no-proceed-without-address` with the Merge danger section below (no merge, no deploy).

## Story changes
Four amendments from the reviewer, all 2026-11-23, each saved verbatim in the main checkout's untracked handoff folder
`C:\mira\mira\projects\likha\handoff\312-no-proceed-without-address\` as `AMENDMENT-1.md` … `AMENDMENT-4.md` (the folder
exists, as the amendments ask). Later amendments win where they conflict.
- **312-1:** NA-1 becomes a positive test (`AddressLine::isReal`) used by the checker, the gate and the encoder clean-up,
  with a 40+ case table in both directions; NA-3/NA-4 use it; Merge danger gets a read-only snippet grouped by shape.
- **312-2:** `classify()` returns a reason class; label, filler, punctuation, fragment and label_plus_location are always
  junk; location_only follows a per-site setting; a label in front of real text is stripped; the table uses the real
  shapes from the 17–23 Nov count; Merge danger gives the count per class.
- **312-3:** R7 on the website path (Encoder → LiveOrder → Runner), STATUS blank so spot Astra picks the row up; the junk
  lists become a site setting seeded from the live data (with prefix matches and bracketed notes); location_only default
  **fix** (RTS +7 pp); a one-cell AI check — **superseded by 312-4**.
- **312-4:** keywords only, no AI check. The AI check was drafted and removed before it was committed; no setting, test or
  code of it remains.
- So **NA-3 E** ("ADDRESS = only the places") is decided by the site setting, default `fix` = TO FIX (R7 → Astra);
  `allow` = PROCEED as before. The plan's "prefer allowed" is replaced by 312-3's data-backed default.

## Rulings
- **The missing-address status is TO FIX** (APP SCRIPT CHECKER), STATUS stays empty, in every path. In the encode it is
  hold rule R7 (the spec 135 hold mechanism): LiveOrder writes "TO FIX" and "HOLD R7: no address line" in AI ANALYZE; the
  row has no STATUS, so `AddressQuestion::afterEncode` queues spot Astra (only R5 skips it) and, after Astra, the address
  question as for any address hold. R7 is `Rules::NO_ADDRESS` (documented in Rules.php) but applied in `Encoder::run`
  right after the R6/R2/R4 block, so it also holds in sheet mode (no Rules object) and only when no other hold applies.
- **An empty ADDRESS on a ✅ row is TO FIX too** (classic check and Astra), not "✅ without PROCEED". Same STATUS outcome;
  the row now shows why. This changes the S-33.4 pin for the three Astra cases with no form.
- **The classic check does not compose from the order form** before the chat (NA-2's "form fields first"): on encode rows
  the form is already composed by STEP 3 (311), so junk left in ADDRESS means the form parts were empty too. It fills from
  the chat, as for an empty ADDRESS, and now also runs its pass 2 with the Pancake chat for these rows (the code is not
  ✅): up to one more round of AI calls on those rows only.
- **Part labels.** "Purok: 3", "Sitio: Ilaya", "Street: Rizal", "House No.: 12" are real (the label names the part). Only
  the address labels (address, addr, address line 1, landmark) followed by only a number or a place are
  `label_plus_location` ("address line 1: 9, B"). A digit alone ("9") is real.
- **Prefix vs label.** "no address line, near chapel" (312-2) and the prefix "no address line…" (312-3) are both honoured:
  a stripped label wins, so the first is real, while "no address line 1 or landmark provided." is filler.
- **Bracketed notes.** A value wholly in ( ) or [ ] with no digit and no street word is filler ("[kulang na detalye]",
  "(customer di nagbigay)"); "(Purok 7)" and "[Blk 5 Lot 3]" stay real.
- **Street abbreviations** (st, rd, dr, ph) count only with a name ("Rizal St"); alone or with only places they are a
  fragment ("St", "st B").
- **"w" in 312-2** is read as a word of 3+ letters that is not a filler or the row's place; a single letter is a fragment.
- **Without the row's places** a place name is just a word ("Lahug" = real); every gate call passes the row's
  barangay/city/province (STEP 3 and fill_missing: the customer's written ones; after the checker and in the gates: the
  final ones).
- **Settings have no page.** `address_location_only` and `address_junk_values` are rows in each site's `app_settings`
  (Merge danger). `isReal` reads them per call (two indexed SELECTs); the Validate button reads the location setting once
  per click.
- **311's callers keep `isPlaceholderAddress`** (FormAddress parts, the landmark step); everything that decides on ADDRESS
  uses `isReal`.
- **Pint** is not enforced: the touched files already fail `pint --test` at the base (one-line `if` style, checked on
  FormAddress.php), so the new code keeps the files' style.
- **Outside the worktree**: only the four amendment files in the main checkout's untracked `handoff/` folder, as the
  amendments asked.

## Merge danger
- **What changes for staff (both sites):** more TO FIX rows and more spot Astra runs. Every new website-path order whose
  ADDRESS is junk (label, filler, punctuation, fragment, label + only a number/place, and with the default `fix` only the
  row's places) and whose chat gives no real line gets no STATUS, APP SCRIPT CHECKER `TO FIX`, AI ANALYZE "HOLD R7: no
  address line", then spot Astra (which can PROCEED only with a real line it finds in the chat), then the address question
  if the sequence is set. The classic check and Astra give such rows TO FIX with "GATE: TO FIX — no address line"; the
  Validate button turns such ✅ rows into TO FIX. Existing rows are not changed by code; a re-encode of an open row follows
  the new rule.
- **Expected volume** (reviewer's read-only count of 17–23 Nov PROCEED rows, all paths; confirm per path with the snippet):

  | Class | Incepxion (~59.9k) | Likha | Held |
  |---|---|---|---|
  | label | ~1,287 | 0 | always |
  | filler | ~363 | ~21 | always |
  | punctuation | ~9 | ~12 | always |
  | fragment | ~138 | ~35 | always |
  | label_plus_location | ~64 | 0 | always |
  | location_only | ~4,250 | ~806 | with `fix` (default) |

  With the default `fix`: about 6,111 of ~59.9k rows a week on Incepxion (~10%, ~870 a day) and ~874 a week on Likha
  (~125 a day) would have been held instead of PROCEED, minus those whose chat has a real line (the encode's checker fills
  them). The 312-3 values seen since auto-encode began ("not found inc details" ~2,577 on Incepxion, "no address line…"
  ~900 on Likha) are filler/prefix and held too. **Extra Astra load:** each held website-path row gets one spot Astra run
  (when spot Astra is on), so about that many extra Astra rows a day per site; with `allow` the location_only rows drop
  out (~1,861 a week held on Incepxion, ~68 on Likha).
- **Read-only count on each server** (counts only, no customer text). Before the deploy, copy the branch's
  `app/Services/AddressLine.php` to `/tmp/AddressLine.php` on the server (it uses `AddressLandmark::isPlaceholderAddress`,
  live since 311; without 312's label patterns a few bare "Street"/"Purok" values may count as `filler` instead of
  `label`; both are held). After the deploy skip the `require`. In `php artisan tinker`:
  ```php
  require_once '/tmp/AddressLine.php';
  use App\Models\MacroOutput; use App\Models\OrderEncode; use App\Services\AddressLine;
  $from = now('Asia/Manila')->subDays(6)->toDateString(); $all = []; $web = []; $shapes = [];
  $count = function ($q, array &$c, ?array &$s = null) use ($from) {
      $q->where('STATUS', 'PROCEED')->where('ts_date', '>=', $from)->select(['id', 'ADDRESS', 'BARANGAY', 'CITY', 'PROVINCE'])
        ->chunkById(2000, function ($rows) use (&$c, &$s) {
            foreach ($rows as $r) {
                $k = AddressLine::classify($r->ADDRESS, $r->BARANGAY, $r->CITY, $r->PROVINCE, AddressLine::DEFAULT_JUNK);
                $c[$k] = ($c[$k] ?? 0) + 1;
                if ($s !== null && $k !== 'real') { $sh = $k . ' | ' . AddressLine::shape($r->ADDRESS, $r->BARANGAY, $r->CITY, $r->PROVINCE); $s[$sh] = ($s[$sh] ?? 0) + 1; }
            }
        });
  };
  $count(MacroOutput::query(), $all, $shapes);
  $count(MacroOutput::query()->whereIn('id', OrderEncode::query()->where('mode', 'live')->whereNotNull('macro_output_id')->select('macro_output_id')), $web);
  ksort($all); ksort($web); arsort($shapes);
  print_r(['all_paths' => $all, 'website_path' => $web]); print_r(array_slice($shapes, 0, 50, true));
  ```
  Plain SELECTs in chunks of 2,000 by id; no CTAS, no write. Held with `fix` = every class except `real`; with `allow` =
  every class except `real` and `location_only`. R7's share of the website path = held / total of `website_path`.
  `empty` is held too (the encode used to PROCEED an empty ADDRESS).
- **The settings, per site** (no deploy needed; tinker or a row in `app_settings`):
  - `AppSetting::set('address_location_only', 'allow')` lets location-only PROCEED again; `'fix'` or no row = held.
  - `AppSetting::set('address_junk_values', json_encode([...]))` with any of the keys `label`, `filler`, `punctuation`,
    `prefix` (lists of values, matched lowercased with one space; a prefix keeps its trailing space). A key given replaces
    that default list, so start from `App\Services\AddressLine::DEFAULT_JUNK` and add to it. No row or broken JSON = the
    seeded list.
- **Revert:** `git revert` the two code commits on each site's line, newest first (the tests are in the same commits). No
  data to undo: rows held in between are ordinary TO FIX rows staff can fix; the two settings rows (if set) are inert
  without the code.
- **Incepxion cherry-pick:** the code commits touch `app/Services/AddressLine.php` (new), `AddressLandmark.php`,
  `AstraAddressRules.php`, `MacroChecker.php`, `Http/Controllers/MacroOutputController.php`, and in
  `Services/OrderEncode/` `Encoder.php`, `Checker.php`, `LiveOrder.php`, `Rules.php`, `AddressQuestion.php`,
  `FlowEncode.php`, `OrderVars.php`, plus the tests (`tests/Feature/OrderEncode/AddressLabelPlaceholderTest.php`,
  `NoProceedWithoutAddressTest.php`, `tests/Feature/NightRun/NoProceedWithoutAddressGateTest.php`, the S-33.4 change in
  `AstraAddressRulesTest.php`). It needs 311 on that line (`AddressLandmark::isPlaceholderAddress`, `FormAddress`) and the
  spec 135/136 encode rules, LiveOrder and spot Astra. Conflicts can come where Incepxion's `MacroChecker` gate,
  `validateCheckerToFix` address check or Encoder rules block differ. Run the three new files, `tests/Feature/OrderEncode`
  and `tests/Feature/NightRun` there. No migration, no config, no route.
