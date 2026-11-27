# 313 · Result

## Plan
1. Base: full suite on this branch before any code change (only the spec docs are committed; same code as b93234ec).
2. PK-5 first, in `AddressLandmark` (shared by the encode and Astra): one whole-word test (`contains`, word boundaries on
   the normalised text) for "part inside another part", "part inside the landmark" and "landmark already in the line";
   `composeResult()` returns the address with what happened (landmark added / kept / none / no_room, each dropped part
   and why: duplicate, inside_landmark, cap). `compose()` stays the same call and returns its address. No_room the way
   `apply` does it: when the joined parts plus ", near " reach the cap, or the cap would eat the whole landmark, the
   line is returned whole (no landmark, not cut). Astra writes one evidence line on no_room.
3. PK-2 in `FormAddress::stripPlaces`: a strip that would leave only the purok/sitio/zone word ("Sitio" from "Sitio San
   Jose") is undone, so the value stays whole. A bare value equal to a place is stripped as today.
4. PK-3: `FormAddress::explain()` gives, per form part, read / kept / dropped with the reason (placeholder, place,
   duplicate, cap) and the parts that lost a place at the end (trimmed). The `address_line1` step carries shape, read and
   dropped on every path (no customer text); the `purok` and `landmark` steps carry the source and the drop reason.
5. PK-1: the STEP 3 prompt names the parts to keep (purok/sitio/zone, house/lot/block, street, subdivision, building,
   landmark). After the AI, `FormAddress::findPurok()` looks for a purok/sitio/zone in this order: the form's Purok/Sitio
   value (311), the other lines of the extracted details (not Name/Phone/Brgy/City/Province/Landmark), then the
   customer's chat. A phrase that is a placeholder, a place of the row, said after a landmark word ("malapit sa Purok 5
   chapel") or in conflict with another of the same kind in the same source is not added. On the composed path the
   found purok goes into the Purok/Sitio part and the line is recomposed; on the AI path it goes in front (keepPurok).
6. PK-4: when the form has no real landmark, `FormAddress::chatLandmark()` takes the one landmark phrase of the chat
   (near, malapit sa, tapat ng, likod ng, katabi ng, beside, in front of + place); none, an empty place, a pronoun, a
   place of the row, or two different places → nothing.
7. PK-3 H: fixtures for the shapes that can lose a "Purok N" given in the form's Purok/Sitio field, run against the base
   code first, then fixed where the cause is in this code.
8. Tests for every H/N/E case, targeted files, the full suite against the base, this file, push.

## What shipped

## Evidence per done-when item

## Story changes

## Rulings

## Merge danger
