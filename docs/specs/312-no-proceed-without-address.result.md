# 312 · Result

## Plan
1. Base: full suite on 3c187bb5 before any code change (count under Evidence).
2. NA-1, one rule in one place: `AddressLandmark::isPlaceholderAddress()` also treats a bare field label as empty:
   address / addr / complete / full address, address line 1, street, st, purok, sitio, purok/sitio, house (number / no. / #),
   house/lot, lot, blk / block, zone, landmark, subdivision, village, with or without a colon, any case and spacing; a label
   followed by ":" / "-" / "=" is a placeholder when what follows is empty or itself a placeholder ("Address: N/A",
   "address line 1: not provided"), and real when it is real ("Address: Purok 3"). A label followed by a value with no
   separator ("Purok 3", "Lot 5", "Zone 1", "Street 5") is real. Everything that already uses the rule (STEP 3, fill_missing,
   the checker's finalize, the after-checker clear, FormAddress parts) picks it up: that is NA-2 and NA-4 in the encode.
3. NA-3, one reason text `AddressLandmark::NO_ADDRESS_LINE` = "no address line", and the gate in every path that writes
   PROCEED in code:
   - Encode (`OrderEncode\Encoder`): after the rules, a ✅ order whose address line is empty or a placeholder gets the hold
     R7 (`Rules::NO_ADDRESS`), so `LiveOrder` writes APP SCRIPT CHECKER "TO FIX" and AI ANALYZE "HOLD R7: no address line",
     no STATUS. R7 is added to the address holds of AddressQuestion, FlowEncode and OrderVars, and their "blank address"
     check uses the placeholder rule.
   - `LiveOrder::update` / `encodeRow`: PROCEED only when the ADDRESS the row ends with is real (covers a staff-kept label).
   - Classic AI check (`MacroChecker::runFixSequence`): a placeholder ADDRESS is filled from the chat like an empty one, a
     placeholder answer is never written, and a ✅ row without a real address line gets "TO FIX" with "GATE: TO FIX — no
     address line" in the evidence. `validateRow` (the shared gate, also Astra's) names a placeholder ADDRESS.
   - Astra (`AstraAddressRules::decide`): a ✅ row whose final ADDRESS is empty or a placeholder gets "TO FIX" with the same
     reason; a placeholder composed from Astra's form is not written.
   - Validate button (`MacroOutputController::validateCheckerToFix`, sets ✅ / TO FIX, not STATUS): a placeholder ADDRESS is
     invalid like a blank one.
4. NA-3 E: an ADDRESS of only the barangay/city/province stays allowed (as today); give a server count.
5. Tests first (three new files), then the code, then the full suite against the base, then this file, then push.

## What shipped

## Evidence per done-when item

## Story changes

## Rulings

## Merge danger
