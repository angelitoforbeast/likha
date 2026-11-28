# Result 322: Address Line 1 written and checked by the strong model, and it is one of the checker codes

**Status:** in progress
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

## Evidence per done-when item

## Story changes

## Rulings

## Merge danger
