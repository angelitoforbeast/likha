# Result 427: Paste a row understands the staff's sheet

Site branch `fix/427-paste-sheet-columns` (from 2df5cfef), bot branch `fix/427-paste-sheet-columns` (from 5df8bd8f). Not pushed, not deployed.

## Amendments applied
- **427-1 (owner, 2026-12-18: "ibalik lang yung logic").** The goal became restoring the old grid's paste (specs 141/152/343) in the new Page settings "Paste a row". Dropped and not built: S-427.4 (refuse unknown header), S-427.5 (flag image-in-text), S-427.6 (row counter); they had been drafted in the test file only and were removed before any commit. Kept: S-427.1–427.3 as far as the old logic goes, S-427.7, S-427.8.
  - One addition beyond the old grid, kept because the old logic cannot work without it in the new dialog: **the staff's header names** ("Seq 2a", "Seq Img 2a", "Follow-up text 2", "Follow-up 2 image", "PAGE NAME", "Qty"). Without them the old `aiRow` treats the staff's header line as the data row, so the AI (and the fallback) gets "Seq 1a…" as values: the reported "Daily Cart Shop" damage. Only Page settings passes this option (`sheet`); the old grid, the list's bulk paste and Table view do not.
- **Second live case ("Frame Perfection", 2026-12-18).** A row with no header put the texts in Follow-up 1–10 text and the 10 image links in Follow-up 11 image, 11 text, 12 image, 12 text… The base script reproduces it exactly with a row of empty image columns + texts (the old grid's layout), then 10 image links, from "Follow-up 1 image" (see "Preview" below). Fix: the old Seq order rule of spec 152 (texts to Seq n, n+1…; images to Seq Img n, n+1…, in sheet order) is applied to the follow-up cells of a row without header **when the position order does not fit them** (a link where a follow-up text would go, or a text where an image would go). It is used for the AI's guesses and for the fallback. A row in the old grid's own order (image, text, image, text…) still goes by position. Test: `test_S_427_3_ten_texts_then_ten_images_go_to_follow_up_1_to_10_never_11_to_20`.

- **Code review (1 major, 4 minors), fixed test-first** (site 51feeea4, bot 7b0a673c):
  1. (major) The Seq order rule took any http link as an image, so a follow-up text that is a shop link (https://shopee.ph/x) renumbered the whole row. Now only an image link (.jpg/.jpeg/.png/.webp/.gif, a query or # allowed, or botcake.pro/i/) counts as an image, and only an image link in a text slot reorders. `chatbot-paste.js` `isImageValue`/`seqByContent`. Test `test_S_427_3_a_follow_up_text_that_is_a_shop_link_never_reorders_the_row` (and bot node test).
  2. The AI preview gets only the fields the page's type shows (`st.data.fields.filter(shown)`), so an Appointments-only field is not pasted onto an Orders page or the other way round.
  3. A second column for a field already named ("Seq 1b" after "Seq 1a") is listed under "Not a field, ignored" and gets no AI guess; no meaning is guessed for b. Test `test_S_427_1_a_second_column_for_the_same_field_is_listed_as_ignored`.
  4. Page settings' paste-map uses the old route's own limiter key (`chatbot-paste-map` + the hashed user id), so a person has 30 a minute across the old grid and Page settings. The editor shows the 429 text ("Too many pastes. Try again in a minute. The header/position mapping was used.") instead of the generic note. Test `PageSettingsPasteMap427Test::test_S_427_the_old_grid_and_page_settings_share_one_limit`.
  5. Unticked fields are reset when the AI's answer replaces the preview.
  The staff fixture and Frame Perfection previews below are unchanged by these fixes (re-run, same output).

## What the old grid did, and what Page settings now does
The old grid's Edit paste (`resources/views/chatbot/index.blade.php` `peAiPaste`) sent the row to `POST /chatbot/paste-map` (`ChatbotController::pasteMap` → `PasteFieldAi`): the AI picks each cell's field with the header as a hint and the sheet-order position guesses (`ChatbotPaste.positionKeys`), then the Seq order rule (`PasteFieldAi::continueSeq`) continues Seq/Seq Img in order. With no answer (no key, failure, 30 s) it fell back to the header/position `ChatbotPaste.plan`. Page settings now runs that same flow:
1. A Copy values copy (COPY_MARK) is pasted as before.
2. Otherwise the row goes to the new API action `paste-map`, which calls the old grid's own `ChatbotController::pasteMap` (same AI, same prompt, same rule, same fallback note). The preview shows each value exactly as pasted in its field; "low" answers say "Not sure: check this", continued ones "in order after Seq k"; two values on one field keep the first and name the field; missing Seq columns and another item are shown as in the old grid (text only; the "Add Seq 21–22" button is not in the new dialog).
3. No answer: the header/position plan, with the old notes ("Not a field, ignored: …", "Only the first row is used.").

## Files changed
Site:
- `public/js/chatbot-paste.js`: `sheetKey` :59 (the staff's names), `seqByContent` :73 (the Seq order rule on a row without header), `namer` :90, `isHeader` :119, `aiRow` :127 and `positionKeys` :137 take `sheet`, `aiChanges` :158 (the AI mapping as the preview, through `applyMapping`), `plan` :246/:270 (`sheet`).
- `public/js/chatbot-page-editor.js`: Paste a row asks the AI :490–512 (400 ms debounce, 30 s wait, only the last paste counts), preview branches :544–566, the note under a field :514, re-ask on paste/start change :641/:645.
- `app/Services/Chatbot/PageSettingsApi.php`: action `paste-map` :31/:69, `pasteMap` :172 (30 per person per minute, as the old route), calling the old grid's controller.
- Tests: `tests/Feature/Chatblast/PasteSheetColumns427Test.php` (node), `tests/Feature/Chatblast/PageSettingsPasteMap427Test.php` (feature, OpenAI faked).

Bot:
- `resources/js/site-screens/page-settings/chatbot-paste.js`, `chatbot-page-editor.js`: byte-identical to the site's.
- `app/SiteIdentity/SiteIdentity.php`: `paste-map` in `PAGE_SETTINGS_ACTIONS` :698, `PASTE_MAP_TIMEOUT = 25` :702 (the site waits up to 20 s on the AI), used :726.
- Tests: `tests/Feature/Chatbot/PageSettingsTest.php::test_427_paste_a_row_asks_the_sites_paste_map_and_the_scripts_are_the_sites`, `test/builder/paste-sheet-columns.test.mjs`.

## Tests per story
| Story | Tests |
|---|---|
| S-427.1 | `PasteSheetColumns427Test::test_S_427_1_a_header_name_of_the_staff_sheet_maps_its_column_by_name` (16 names), `…names_map_whatever_the_order_and_a_column_of_their_own_is_ignored` |
| S-427.2 | `PasteSheetColumns427Test::test_S_427_2_…` (staff fixture: AI row and header, name guesses, AI preview, fallback preview; "Seq 1a" and "Follow-up text 1" sheets), `PageSettingsPasteMap427Test::test_S_427_2_…` (through /chatbot/pages-api/paste-map, header and guesses reach the AI) |
| S-427.3 | `PasteSheetColumns427Test::test_S_427_3_a_row_without_header_…`, `…ten_texts_then_ten_images_go_to_follow_up_1_to_10_never_11_to_20` (Frame Perfection), `PageSettingsPasteMap427Test::test_S_427_3_a_row_without_header_follows_the_old_seq_order_rule_after_the_ai`, `…without_the_ai_…` |
| S-427.7 | bot `test_427_…` (proxy, body, 405, timeout, scripts), `test/builder/paste-sheet-columns.test.mjs` (3 tests on the bot's own copy) |
| S-427.8 | `PasteSheetColumns427Test::test_S_427_8_…`; existing ChatbotPasteScriptTest, ChatbotPasteMapTest, ChatbotPasteTest, CopyValues*, PageSettings421*/4214* unchanged and green except the known base failures |
| (action) | `PageSettingsPasteMap427Test::test_S_427_the_paste_map_action_keeps_the_screens_rights_pages_and_limit` (405, page not listed 422, 429 after 30) |

Red runs: with the code stashed, the 427 tests failed for the missing behaviour (header names not mapped, `Undefined array key "paste-map"`, no `api('paste-map'…)`); the Frame Perfection test failed on the guesses before `seqByContent`; the bot test got 404 and the node test failed on the header before the scripts were copied.

## Suites
- Site full suite (C:\tools\likha-prun.sh, 444 units, 11,678 tests): failing units are the known base ones (ChatbotDataSpeed S_207_9, CopyValuesServer S_343_3, CopyValuesScreen S_343_4, ItemTableFitScript, ExampleTest, Read395Pin) plus three that pass alone (SequencePoolThroughput: OK 18; AstraReplayCommand: OK 19; MarketingSummaryPerf: 2 skipped). PageSettings4214Script (timing) failed once while the bot suite ran at the same time, OK alone. No new failures. The parallel run started before the second commit, so every paste and Page settings test file (13 files) was run again on the final tree: all OK except the two known CopyValues failures.
- Bot: `phpunit` 6,791 tests OK (32 skipped); `npm run test:builder` 468/468; `tsc --noEmit` clean; `eslint .` only the known `scripts/fake-graph.mjs` error; dev-kit hook tests 1,003/1,006: the 3 failures are the symlink tests (Windows without symlink rights), not touched by this change.
- After the review fixes: the 13 paste and Page settings test files on the site: all OK (PasteSheetColumns427Test 25 tests, PageSettingsPasteMap427Test 5) except the two known CopyValues failures; PageSettings4214Script's timing test failed once in that run and passed 3 of 3 alone (its files are not changed). Bot: `test:builder` 470/470 (paste-sheet-columns 5), `tsc` clean, PageSettingsTest 13 OK.
- Proof the tests ran this worktree's code: `vendor/` is a real copy (no junction) in both worktrees; `ReflectionClass(PageSettingsApi)` → `C:\mira\mira\projects\likha-wt427\app\Services\Chatbot\PageSettingsApi.php`, `ReflectionClass(SiteIdentity)` → `C:\mira\mira\projects\forbeast-wt427\app\SiteIdentity\SiteIdentity.php`.

## Preview the staff sheet fixture now gives
Fixture: header `PAGE NAME, PAGE ID, PRICE, Seq 1a…Seq 10a, Seq Img 1a…Seq Img 10a, Notes` + one row (`Daily Cart Shop`, `123456789`, `299`, 10 two-line quoted texts with `"quote"`, 10 `https://botcake.pro/i/newN.jpg`, `ok na`), CRLF between the lines as Sheets copies them.
- Before (2df5cfef): the header is taken as the row: Flow ← "Seq 1a", Price ← "Seq 2a" … Prompt 3 ← "Seq Img 1a", Follow-up 1 text ← "Seq Img 4a" …
- Now, AI guesses sent: `_page, _page_id, price, seq_1…seq_10, seq_img_1…seq_img_10, none`. Preview (fallback, and the AI keeping the guesses):
  - Price ← 299
  - Follow-up 1…10 text ← text "Hi po! Follow-up 1…" … "Hi po! Follow-up 10…" (both lines kept)
  - Follow-up 1…10 image ← botcake.pro/i/new1.jpg … new10.jpg
  - Notes: "Not a field, ignored: Notes." (fallback). With the AI, the old Seq rule also continues the trailing "ok na" into Follow-up 11 text ("in order after Seq 10"): see below.
- Frame Perfection row (no header: empty image column + text ×10, then 10 links, from Follow-up 1 image): before → Follow-up 1–10 text correct, Follow-up 11 image ← new1, 11 text ← new2 … 15 text ← new10; now → Follow-up 1–10 text ← texts, Follow-up 1–10 image ← new1…new10, nothing in 11–20.

## Unexpected / for Mira
- The old Seq order rule (`PasteFieldAi::continueSeq`, spec 152) sweeps ANY text cell the AI leaves as "none" after the last Seq into the next Seq: the staff fixture's own "Notes" column ("ok na") becomes Follow-up 11 text, marked "in order after Seq 10". Kept as the old behaviour (amendment 427-1); it shows in the preview and can be unticked. A fix would be a server change to `continueSeq` (skip cells whose header is a known non-field name).
- A staff row WITHOUT header that starts with the page name: Auto starts at the page name and assumes the old layout (page name, page ID, Bot, Flow, PRICE…). The staff's sheet has no Bot/Flow columns, so the cells before the follow-ups are guessed two columns off (the AI is asked to correct them, as in the old grid). Pasting the header line avoids this.
- The new dialog has no per-value field dropdown or "Add Seq 21–22" button (the old grid had both); the preview shows the AI's choice with ticks, and the missing-column text only.
- While working, a PowerShell .NET write with a relative path briefly changed `C:\mira\mira\projects\likha\public\js\chatbot-paste.js` (main checkout, two comment/export lines). It was restored with `git checkout` of that file at once; the file has no other local changes.

427: done — Page settings "Paste a row" uses the old grid's AI paste with the staff's header names, and rows without header follow the old Seq order; both branches committed locally, no new suite failures.
