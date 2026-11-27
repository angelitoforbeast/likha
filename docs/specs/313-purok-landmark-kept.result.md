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
Branch `fix/313-purok-landmark-kept` (base b93234ec). Commits: d550ac67 (spec + skeleton), 83381003 (plan), c7ce6493
(code + tests), 44a5b8e1 (drop reasons only on the parts shape, time words), then this result. Tests are committed with their code.

| Where | Change |
|---|---|
| `App\Services\AddressLandmark` | New `contains($hay, $needle)`: whole words on the normalised text (lowercase, one space; a letter or digit may not touch either end). `join` uses it for "part inside another part" and "part inside the landmark" (a part that is only numbers, "5" / "12-A", is never dropped as inside the landmark), and `apply` uses it for "landmark already in the line". New `composeResult($parts, $landmark)` → `{address, result, dropped}`: result `added` / `kept` / `none` / `no_room`; dropped = part index => `duplicate` / `inside_landmark` / `cap` (gone) / `cut` (shortened). `compose()` returns `composeResult()['address']`. No_room as in `apply`: the joined parts plus ", near " reach 250, or the cap would leave no word of the landmark → the line is returned whole, without the landmark. `apply`'s cut-at-a-word rule is unchanged. |
| `App\Services\AstraAddressRules` | `composeAddressResult($form)` (new) and `composeAddress` returns its address. `decide` writes the evidence line `ADDRESS: landmark no_room — buo ang address line, walang landmark` when the landmark had no room. Astra's AI prompt is not touched. |
| `OrderEncode\FormAddress` | PK-2 in `stripPlaces`: a strip that would leave only the purok/sitio/zone word is undone ("Sitio San Jose" with barangay San Jose stays whole); a value that is only the place is stripped as before. `read()` also returns `lines` (the labels seen). `explain()` and `composeExplained()` give the parts, the lines read and each dropped part with its reason. `findPurok()` (PK-1) and `chatLandmark()` (PK-4), below. |
| `OrderEncode\Encoder` | STEP 3 prompt (below) and one sentence added to fill_missing for Address Line 1. The `address_line1` step carries `shape`, `read`, `dropped`, `trimmed`. The `purok` step runs for every shape (was: only when the form had a real Purok/Sitio and the line was from the AI). The `landmark` step takes the chat landmark when the form has none, and on the composed path uses `composeExplained` (its no_room). |

### Every input shape and source the encode reads for Address Line 1
Inputs of one order: `cxd` (EXTRACTED DETAILS, the flow's form text), `input` (ALL USER INPUT: the customer's own
messages), `name`, `phone`, `shop`.

| Shape (`address_line1.shape`) | How it is recognised | How Address Line 1 is made |
|---|---|---|
| `parts` | a `House Number:` or `Purok/Sitio:` line (311 labels) with at least one real part | In code from House Number, Purok/Sitio, Address (`FORM_PARTS`, no AI call); places and placeholders taken off; then the purok step (details, chat) and the landmark (form, else chat) through `composeExplained`. |
| `parts`, all parts placeholders / places | as above | The AI path below. |
| `one_line` | an `Address:` line, no House Number / Purok/Sitio line | The AI path below. |
| `none` | no address label (free text, or only Brgy/City/Province) | The AI path below. |

AI path: STEP 3 on the whole `cxd`; if empty or not real, fill_missing on `name + phone + input`; if still not real,
the checker's `finalizeNameAddr` on K (`FB NAME`, phone, `input`, `shop`). Then, in code, whatever the model wrote:
1. **Purok** (`findPurok`), first source that has one: `form_purok` = the form's real Purok/Sitio value (311);
   `details` = every other line of `cxd` except the Name, Phone Number, Brgy/Barangay, City/Municipality, Province and
   Landmark lines (so the one-line `Address:`, House Number, an earlier `Purok/Sitio:` line, a value on the line after
   an empty label, a line with an unknown label such as `Sitio/Purok:` and free text); `chat` = `input`.
   Read: Purok / Prk / Pk (+ optional No. / # / ":" / "-") + a number (1–3 digits, optional letter), a roman numeral
   or a name of up to three words; Sitio + a name; Zone + a number. In the details only: `So.` (with the dot) + a name and
   `P5` / `P-5` (1–2 digits). In the chat Prk/Pk need a number, "so" and "P500" are not read. A name ends at a filler or
   address word ("lang", "po", "kami", "St", "Brgy"…). Not taken: no number or name ("Purok: N/A", "purok wala po",
   "Purok -"), the row's barangay/city/province (form and J&T, "zone i" = "zone 1"), a purok after a landmark word in the
   same clause ("malapit sa Purok 5 chapel"), two different ids of the same kind in one source (`conflict`). The same
   purok in other spellings is one (Purok 5 = Prk. 5 = P-5 = Purok V, 311's matcher).
   Added when the line lacks it (`hasPurok`): on the composed path it becomes the Purok/Sitio part and the line is
   recomposed; on the AI path it goes in front (`keepPurok`). An empty line gets nothing (as 311).
2. **Landmark**: the form's `Landmark:` line; when it is missing or a placeholder, `chatLandmark(input)`: near / malapit
   sa / tapat ng / likod ng / katabi ng / beside / in front of, followed by the place up to punctuation or a filler
   ("po", "lang", "salamat"…), leading "po / the / ang / yung / may / sa" dropped. Nothing when: no such phrase
   ("malapit lang po"), no place ("malapit sa amin", "near here", "malapit sa N/A": `no_place`), more than six words
   (`too_long`), the row's place (`place`), or two or more different places (`conflict`). The same place twice is one.
   Then `AddressLandmark::apply` (AI line) or `composeExplained` (composed line).

### The new prompt text
STEP 3 (system message unchanged, "You are a helpful assistant that extracts Address Line 1 including the landmark only."):

> Extract Address Line 1 including landmark. Keep every address part the customer gave, as written: purok/sitio/zone,
> house/lot/block number, street, subdivision/village, building and landmark. Remove name, phone number, barangay, city,
> province, zip code, and instructions. Do not explain. Return only the address line. If there is no address line (for
> example the Address field is blank), return an empty string, never a field label such as "Address:".
>
> Input:
> (the extracted details)

fill_missing for Address Line 1 only, after the sheet's sentence: "Keep every address part the customer gave:
purok/sitio/zone, house/lot/block number, street, subdivision/village, building and landmark." The other fill labels
and the checker's name_addr prompt are unchanged.

### What each step log entry says (no customer text beyond what the log already stored)
| Step | Status | New keys |
|---|---|---|
| `address_line1` | `FORM_PARTS`, `WROTE_ADDRESS_LINE1`, `EMPTY_RESPONSE`, `PLACEHOLDER`, `SKIP:*`, `ERR_*` (as before) | `shape` (parts / one_line / none); `read` (labels seen: house_number, purok_sitio, address, brgy, city, province); on the parts shape `dropped` = part => `placeholder` / `place` / `duplicate` / `cap` / `cut` and `trimmed` = parts that lost a place at their end. Empty lists are left out. |
| `purok` | `purok_added`, `purok_kept`, `purok_none` (no line, or found but not taken) | `source` (form_purok / details / chat), `dropped` = reason => count (`place`, `landmark`, `conflict`). No step when no purok was found anywhere, as in 311. |
| `landmark` | `landmark_added`, `landmark_kept`, `landmark_no_room`, `no_landmark`, `no_address` (as before) | `source` (form / chat) with the landmark text (already logged before); on `no_landmark`, `chat` = `no_place` / `too_long` / `place` / `conflict` when the chat had a phrase that was not taken. |
| Astra evidence | | `ADDRESS: landmark no_room — buo ang address line, walang landmark` |

### The "Purok N" misses (PK-3 H)
No production data was read (no server access). Shapes that lose a "Purok N" given in the form were built as fixtures
and run on the base code (FormAddress at b93234ec), then on the tip (`PurokLandmarkKeptTest::test_S_313_PK3_H_...`):

| # | Shape | Base (b93234ec) | Tip | Cause |
|---|---|---|---|---|
| a | Purok/Sitio "Purok 1", Address "Purok 12 Rizal St" | 3, Purok 12 Rizal St | 3, Purok 1, Purok 12 Rizal St | `join`: "purok 1" is a substring of "purok 12" |
| b | Purok/Sitio "Purok 1", Landmark "Purok 12 chapel" | 3, Rizal St, near Purok 12 chapel | 3, Purok 1, Rizal St, near Purok 12 chapel | same, against the landmark |
| c | Purok/Sitio "5", House Number "15 Rizal St" | 15 Rizal St | 15 Rizal St, 5 | "5" inside "15" |
| u | House Number "5", Landmark "Purok 5 court" | Purok 6, Rizal St, near Purok 5 court (house 5 lost) | 5, Purok 6, Rizal St, near Purok 5 court | a number inside the landmark |
| d | two blocks, the last `Purok/Sitio: N/A` | 3, Rizal St | 3, Purok 5, Rizal St | the last line of a label wins and it is a placeholder |
| e | `Purok/Sitio:` empty, "Purok 5" on the next line | 3, Rizal St | 3, Purok 5, Rizal St | the value is on an unlabelled line |
| f–j | labels `Sitio/Purok:`, `Purok/Sitio/Zone:`, `• Purok/Sitio:`, `**Purok/Sitio:**`, `Purok No.:` | 3, Rizal St | 3, Purok 5, Rizal St (j: "3, Purok No.: 5, Rizal St") | the label is not one 311 reads |

All of these causes are in this code and are fixed: a–c and u by the whole-word rule (PK-5), d–j by the details source
of `findPurok`. Which of them the 12 Likha / 64 Incepxion orders are cannot be said from the repo; from now on the step
log tells (`address_line1.dropped.purok_sitio`, `purok.source`, `purok.dropped`). Shapes that are not a cause here: a
bracketed "(Purok 5)", "Purok - 5", "Purok / Sitio :" with spaces, a purok whose number is also the barangay's number,
a long house number (the purok is the second part, so only a house number over 240 characters reaches the cap).

## Evidence per done-when item

1. **A test for every H, N and E case passes.** Three new files, 97 tests with data sets, 187 assertions, OK:
   `tests/Feature/OrderEncode/PurokLandmarkKeptTest.php` (full encode through `Runner`, fake OpenAI),
   `tests/Feature/OrderEncode/AddressJoinCapTest.php` (pure), `tests/Feature/NightRun/AstraLandmarkNoRoomTest.php`
   (Astra `decide`, pure).

   | Case | Test (`test_S_313_…`) |
   |---|---|
   | PK-1 H one-line "Prk 5 Rizal St tapat ng chapel", AI "Rizal St, near chapel" → "Prk 5, Rizal St, near chapel" | `PK1_H_a_one_line_form_keeps_its_purok_after_the_ai_drops_it` (also: step `purok_added` / `details`, shape `one_line`, read names labels only, proceed) |
   | PK-1 H chat "purok 3 lang po kami, malapit sa school", no Purok line, AI line without purok → added | `PK1_H_a_purok_said_only_in_the_chat_is_added` → "Purok 3, Blk 5 Lot 3, near school" (source chat, chat landmark too); `PK1_H_a_purok_from_the_chat_goes_into_a_composed_form_line` → "12, Purok 7, Rizal St" |
   | PK-1 the prompt names the parts | `PK1_H_the_prompt_names_the_parts_to_keep`, `PK1_H_fill_missing_names_the_parts_too` (the request sent to the fake) |
   | PK-1 N "Purok 5" in the AI line, "Prk. 5" in the source → once | `PK1_N_a_purok_already_in_the_ai_line_appears_once` (3: one-line Prk. 5, chat prk 5, chat Purok V vs P-5; `purok_kept`) |
   | PK-1 N placeholders never added | `PK1_N_a_placeholder_is_never_added` (6: chat "Purok: N/A", "purok wala po", "Purok -", "sitio lang po", a "Purok/Sitio: -" line, form "wala"; no purok step) |
   | PK-1 E no purok anywhere → as today | `PK1_E_no_purok_anywhere_is_the_same_as_today` (5, today's values from 311's E test: "Blk 5 Lot 3", "Blk 5 Lot 3, near chapel", no address line, a chat with "P500", the 311 parts form "12, Purok 5, Rizal St") |
   | PK-1 risks: wrong part / barangay repeated | `PK1_risk_a_purok_after_a_landmark_word_or_two_different_puroks_are_not_added`, `PK1_risk_a_zone_that_is_the_barangay_is_not_repeated`; pure `PK1_find_purok` (21 cases), `PK1_a_zone_equal_to_the_barangay_is_a_place` |
   | PK-2 H "Sitio San Jose" + barangay San Jose + "Rizal St" | `PK2_H_a_sitio_named_like_the_barangay_stays_and_proceeds` → "Sitio San Jose, Rizal St"; pure `PK2_a_purok_word_keeps_a_value_named_like_a_place` (7) |
   | PK-2 N "San Jose" + barangay San Jose → stripped | `PK2_N_a_bare_barangay_in_the_purok_field_is_stripped_and_the_step_says_place` → "Rizal St" |
   | PK-2 E 312's checks pass (risk: a real address held) | same H test: `AddressLine::isReal` true, `classify` = real, proceed true, no hold |
   | PK-3 H stripped purok → the step names the part and "place" | `PK2_N_…` asserts `address_line1.dropped = {purok_sitio: place}`, `read`, and no "San Jose" text in the step; `PK3_explain_names_every_dropped_part_and_its_reason_without_text` |
   | PK-3 H the "Purok N" misses | `PK3_H_the_shapes_that_lost_a_purok_n_keep_it` (11 shapes, table above; base values from the FormAddress probe at b93234ec) |
   | PK-4 H "tapat ng Mercury Drug" → "near Mercury Drug" | `PK4_H_a_landmark_said_only_in_the_chat_is_added` (source chat); `PK4_H_a_placeholder_form_landmark_lets_the_chat_landmark_in`; `PK4_H_the_form_landmark_wins_over_the_chat` |
   | PK-4 N "malapit lang po" → nothing; N two phrases → nothing | `PK4_N_no_clear_chat_landmark_adds_nothing` (5, with the step's `chat` reason); `PK4_N_the_same_landmark_twice_is_one`; pure `PK4_chat_landmark` (17) |
   | PK-5 H "5" and "15 Rizal St" → both | `PK5_H_a_number_inside_a_longer_number_is_kept` |
   | PK-5 N "Rizal St" and "15 Rizal St" → duplicate | `PK5_N_a_part_inside_another_as_whole_words_is_dropped_as_a_duplicate` |
   | PK-5 H Astra line of 245 + landmark → not cut, no_room | `AstraLandmarkNoRoomTest::…_the_evidence_says_no_room` (ADDRESS 245 characters, evidence line, proceed); `PK5_H_an_astra_form_line_of_245_…` (`composeAddressResult` = no_room); encode: `PK5_H_a_form_line_near_the_cap_is_not_cut_and_the_step_says_no_room` (`landmark_no_room`) |

   Existing tests: `tests/Feature/OrderEncode` + `AstraAddressRulesTest` + `NoProceedWithoutAddressGateTest` on c7ce6493,
   unchanged: 1147 tests, OK. No existing test was edited.

   **Full suite vs base** (Herd PHP 8.4, `-d memory_limit=4G`, `vendor/bin/phpunit`)

   | Run | Tests | Errors | Failures | Skipped |
   |---|---|---|---|---|
   | Base (b93234ec code and tests, checked out in the worktree) | 6508 | 0 | 3 | 15 |
   | Tip 44a5b8e1 | 6605 | 0 | 3 | 15 |

   - +97 tests are the three new files. No new failures, no errors.
   - The 3 failures are the same on both runs, all known: `ExampleTest::test_the_application_returns_a_successful_response`,
     `ItemTableFitScriptTest::test_every_catalog_column_id_has_a_minimum_width_and_a_place_in_the_drop_order`,
     `SharedPagesBasePinTest::test_S_42_4_the_shared_owner_pages_render_byte_for_byte_as_at_the_base` (/owner/private).
   - A first base run was stopped and discarded because code changed in the worktree while it ran; the base above was
     run with app/ and tests/ checked out at b93234ec and nothing else changing.
2. **The result lists** every input shape and source, the new prompt text, each step log entry and the cause of the
   "Purok N" misses: see What shipped (four subsections).
3. **Pushed:** `fix/313-purok-landmark-kept` (head in the report), with the Merge danger section below. No merge, no deploy.

## Story changes
None. PK-1 to PK-5 shipped as written.

## Rulings
- **Purok on an empty line.** When the AI path leaves Address Line 1 empty, a purok found in the details or chat is
  not written alone (311's `keepPurok` rule); the order stays held by R7 (TO FIX, "no address line") for staff, with
  `purok_none` in the log. A purok in the form's parts is still composed in code as in 311.
- **Order of sources.** The form's own Purok/Sitio, then the other details lines, then the chat; the first source
  with a purok (or a conflict) decides, so the chat never overrides the form.
- **Chat purok words.** In the chat only "Purok/Sitio + name" and "Purok/Prk/Pk/Zone + number" are read; "So." and
  "P5" only in the form text, because in chat "so" is a word and "P500" is a price.
- **Purok after a landmark word** in the same clause is the landmark's, not the customer's purok, and is not added.
- **Chat landmark words** are the seven in the spec. "sa tabi ng", "harap ng" and "next to" are not read from the
  chat (they are still accepted in the form's Landmark line by `AddressLandmark::clean`).
- **Dedupe.** Whole words for every "inside" check in `join` and for `apply`'s "kept"; a part that is only numbers is
  never dropped because it appears in the landmark ("5" and "Purok 5 court").
- **No_room in compose** follows `apply`: no room when the parts plus ", near " reach 250, or the cap leaves no word of
  the landmark. When some words fit, the landmark is cut at a word, as `apply` already did (spec 187 test unchanged).
- **One-line forms** keep the AI; the purok is added after it. 311's routing (which forms are composed in code) is
  unchanged, and the label list of `FormAddress::read` is unchanged: unknown labels are covered by the details source.
- **Pint** is not enforced (the changed files fail `pint --test` at the base, as 311 found); the new code keeps the
  files' style.

## Merge danger
- **No migration**, no setting, no route, no config. No backfill: existing orders are not touched; a re-encode of an
  open row writes the new value unless staff edited ADDRESS (the guards of `LiveOrder` are unchanged).
- **What staff see change (both sites):** more new orders have the customer's purok/sitio/zone in ADDRESS and on the
  J&T label (one-line forms, chat-only puroks, unknown purok labels, a purok on the next line), a landmark from the
  chat ("near Mercury Drug") when the form has none, "Sitio San Jose" kept when the barangay is San Jose, and house
  numbers or puroks that were eaten as substrings are back ("5, 15 Rizal St"). A long Astra address no longer gets a
  partial "near …" when there is no room; the evidence says no_room. Orders with no purok and no chat landmark: as
  today.
- **Revert:** `git revert c7ce6493 44a5b8e1` on each site's line (code and tests together). No data to undo; addresses
  written in between are valid address lines.
- **Files the Incepxion cherry-pick touches:** `app/Services/AddressLandmark.php`, `app/Services/AstraAddressRules.php`
  (`decide` one evidence line, `composeAddress` / `composeAddressResult`), `app/Services/OrderEncode/Encoder.php`,
  `app/Services/OrderEncode/FormAddress.php`, the new tests `tests/Feature/OrderEncode/PurokLandmarkKeptTest.php`,
  `tests/Feature/OrderEncode/AddressJoinCapTest.php`, `tests/Feature/NightRun/AstraLandmarkNoRoomTest.php`, and the two
  docs. Specs 311 and 312 must be on Incepxion's line first (`FormAddress`, `AddressLine`, R7).
- **Read-only check after the release** (MySQL, plain SELECT; set the release time). Orders whose source has a purok or
  a landmark that ADDRESS lacks, by shape and by the step's reason:

```sql
SELECT
  JSON_UNQUOTE(JSON_EXTRACT(oe.steps, '$[*].shape'))                       AS shape,
  JSON_UNQUOTE(JSON_EXTRACT(oe.steps, '$[*].dropped.purok_sitio'))          AS form_purok_dropped,
  JSON_UNQUOTE(JSON_EXTRACT(oe.steps, '$[*].source'))                      AS sources,
  JSON_UNQUOTE(JSON_EXTRACT(oe.steps, '$[*].dropped'))                     AS dropped,
  JSON_UNQUOTE(JSON_EXTRACT(oe.steps, '$[*].chat'))                        AS chat_landmark,
  COUNT(*) AS orders
FROM order_encodes oe
WHERE oe.created_at >= '2026-11-28 00:00:00'          -- the release time
  AND oe.mode = 'live'
  AND (
       (CONCAT(JSON_UNQUOTE(JSON_EXTRACT(oe.input, '$.row[6]')), ' ', JSON_UNQUOTE(JSON_EXTRACT(oe.input, '$.row[4]')))
          REGEXP '(^|[^a-z])(purok|prk|sitio|zone)[ .:#-]*[0-9a-z]'
        AND JSON_UNQUOTE(JSON_EXTRACT(oe.outputs, '$.address_line')) NOT REGEXP '(^|[^a-z])(purok|prk|pk|p-?[0-9]|sitio|so\\.|zone)')
    OR (CONCAT(JSON_UNQUOTE(JSON_EXTRACT(oe.input, '$.row[6]')), ' ', JSON_UNQUOTE(JSON_EXTRACT(oe.input, '$.row[4]')))
          REGEXP '(^|[^a-z])(landmark:|near |malapit sa |tapat ng |likod ng |katabi ng |beside |in front of )'
        AND JSON_UNQUOTE(JSON_EXTRACT(oe.outputs, '$.address_line')) NOT REGEXP 'near ')
  )
GROUP BY 1, 2, 3, 4, 5
ORDER BY orders DESC;
```
  The JSON paths read the step list as stored in `order_encodes.steps`; group further by hand from the raw `steps` of a
  few rows when a bucket is large. Expected: most remaining rows show `purok_none` with `conflict` / `landmark` /
  `place`, `no_landmark` with `chat = conflict / no_place`, or an empty line (R7), each a deliberate "not added".

## Fix after release
**Bug (found by a read-only dry run after 895c2295 went live on Likha):** `FormAddress::findPurok`'s `details` scan
read the form line "Purok/Sitio: <value>" as free text. When that value had been dropped as a place (it equals the
barangay) it returned "Sitio:" (the label word, the colon, and the value stripped as a place); with "NA" it returned
"Sitio: NA". On the AI path `keepPurok` put it in front ("Sitio:, W, W W"); on the parts path `compose` dropped it,
but the step still said `purok_added`. Reproduced in tests before the fix: the new tests below gave 17 errors and 8
failures on 895c2295, including the H case (ADDRESS "Sitio:, Rizal St, near chapel").

**Fix** (commit 286ecf56, `FormAddress` and `Encoder::purok`):
1. The details scan never reads a form label as text. For a line with a label that `read` knows (House Number,
   Purok/Sitio, Address), only the value after the colon is scanned. The last Purok/Sitio line is skipped: it is the
   form's own value, which `explain` already used or dropped (place, placeholder). The Name, Phone, Brgy, City,
   Province and Landmark lines stay skipped. A keyword at the end of one line is no longer joined to the next line
   ("House Number: Purok" + "Address: Rizal St" is not "Purok Rizal").
   Ruling: the scan does not skip these lines entirely, because two cases from the first release depend on their
   values. The one-line form's purok is in its `Address:` value (PK-1 H, "Prk 5 Rizal St"), and an earlier real
   `Purok/Sitio: Purok 5` matters when the last one is N/A (fixture d).
2. A label that `read` does not know ("Sitio/Purok: San Jose", "Zone: NA") is read as label plus value. The value
   counts only when it is not a placeholder and not the row's place; the colon is not written ("Purok No.: 5" →
   "Purok No. 5"; fixture j changed from "3, Purok No.: 5, Rizal St" to "3, Purok No. 5, Rizal St").
3. New `FormAddress::isPurokValue()`: a value that starts with purok/prk/pk/sitio/so/zone/p must have a number or a
   name after the word, the optional "/Sitio", "No." and ":" (so "Sitio:", "Purok/Sitio:", "Purok No.:", "Purok -",
   "Sitio: NA", "Zone: -" and "Prk." are refused). It is checked at three points: `findPurok` (form_purok and every
   candidate), `keepPurok` (returns none), and `Encoder::purok`. On both paths `purok_added` is logged only when the
   purok is in the new line; otherwise the line stays unchanged and the step says `purok_none`.

**Evidence**
| Case | Test |
|---|---|
| H the form's Purok/Sitio is the barangay (dropped as a place), AI line "Rizal St" → "Rizal St, near chapel", no "Sitio:", no purok_added | `PurokLandmarkKeptTest::test_S_313_FIX_H_a_purok_field_that_is_the_barangay_adds_no_label_on_the_ai_path` |
| H the parts path with the same field → "12, Rizal St", no purok_added | `…FIX_H_the_parts_path_never_logs_purok_added_for_a_label` |
| N placeholder Purok/Sitio on the AI path (N/A, NA, n.a., none, wala, -, (Wala pong na-mention), Not provided, empty) → "Rizal St" | `…FIX_N_a_placeholder_purok_field_on_the_ai_path_adds_no_label` (9) |
| N an unknown label whose value is the barangay → nothing | `…FIX_N_an_unknown_label_with_a_place_value_adds_nothing` |
| N "Purok/Sitio:" empty, purok on the next line → the value is kept, not the label (parts path and AI path) | `…FIX_N_an_empty_purok_label_keeps_the_value_on_the_next_line_not_the_label`, `…FIX_N_the_ai_path_with_the_purok_on_the_next_line` |
| findPurok never returns a bare label; keepPurok refuses one | `AddressJoinCapTest::test_S_313_FIX_find_purok_never_returns_a_bare_label` (12), `…FIX_keep_purok_refuses_a_bare_label` (13) |
| E no output of any encode test matches `(^\|, )(Sitio\|Purok\|Zone): *(,\|$)` | `EncodeRunTestCase::tearDown` (new): after every test that extends it (LiveRowTestCase, FinalTestCase and the rest, 18 classes in tests/Feature/OrderEncode), it asserts that no `order_encodes.outputs.address_line` and no `macro_output.ADDRESS` matches the regex. It caught the H case before the fix (that test was reported twice). |

Runs on 286ecf56: `tests/Feature/OrderEncode` + `AstraAddressRulesTest` + `NoProceedWithoutAddressGateTest` +
`AstraLandmarkNoRoomTest`: 1283 tests, OK (the tearDown assertions included).

| Full suite | Tests | Errors | Failures | Skipped |
|---|---|---|---|---|
| Base b93234ec | 6508 | 0 | 3 | 15 |
| Tip 286ecf56 | 6644 | 0 | 3 | 15 |

- +136 against the base: 97 from the first release and 39 from this fix (14 encode tests, 25 pure). No new failures.
- The same 3 known failures as the base: ExampleTest, ItemTableFitScriptTest, SharedPagesBasePinTest (/owner/private).

**Merge danger update:** the same files as before (`FormAddress.php`, `Encoder.php`), plus
`tests/Feature/OrderEncode/EncodeRunTestCase.php` (the tearDown guard). Revert: `git revert 286ecf56` returns to the
released behaviour, bug included, so reverting the whole spec is `git revert 286ecf56 44a5b8e1 c7ce6493`. Orders
already written with a bare label are not changed (no backfill). The coordinator's regex finds them read-only:
`JSON_UNQUOTE(JSON_EXTRACT(outputs, '$.address_line')) REGEXP '(^|, )(Sitio|Purok|Zone): *(,|$)'` on `order_encodes`
since 21:26, or the same regex on `macro_output.ADDRESS`. The live count at the time of the report was 1 of 19.
