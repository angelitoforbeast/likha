# 433 — Result

Branch `feat/433-replace-image-link`, from 78ee320b.

## Changes (file:line)
- `public/js/chatbot-page-editor.js:410-417` `replaceImage(key)`: opens the choice instead of the file picker straight away.
  Upload calls `pickPicture(key, …)` exactly as before; a link calls `set(key, url)`, `render()` and the toast.
- `public/js/chatbot-page-editor.js:881-917` (outside `mount`, on `window.CbPageEditor`): `LINK_ERROR`,
  `imageLinkError(v)`, `imageChoiceHtml(label)`, `imageChoice(label, upload, use)`.
- `public/js/chatbot-paste.js:74,437`: `isImageValue` (the 427 rule) is exported as `ChatbotPaste.isImageValue`; one
  comment line. The rule itself is unchanged and the editor reuses it (no new rule).
- `tests/js/call-global.cjs:10`: the stub `document` gets `getElementById() { return null; }` so the editor script can
  be loaded in node (it looks for `#cbp-editor` at load).
- Tests: `tests/Feature/Chatblast/ReplaceImageLink433ScriptTest.php` (node), `tests/Feature/Chatblast/ReplaceImageLink433Test.php` (PHP).

## Final UI text and behaviour (for the bot's copy)
Every `[data-replace]` control (main picture "Replace", a step image's "Replace" over the picture, the empty
"Add an image" / "Not an image link: replace" box) opens one dialog through `U.dialog`, width `max-w-[520px]`:
- Header (`U.dialogHead`, image icon): title `Replace: <field label>` (escaped), line under it
  `Upload a file, or use a link to an image you already have.`, Close button (`aria-label="Close"`).
- Button `Upload a file` (upload icon, `U.btn.ghost`, full width): closes the dialog, then today's file picker runs
  (Image Host upload, toast `Picture uploaded. Press Save to keep it.`), unchanged.
- Form: label `Use a link` (for the box), text box `type="url"` with placeholder `https://…/picture.jpg`, button `Use`
  (`U.btn.primary`, the form's submit, so Enter in the box submits).
- Use / Enter: the value is trimmed and checked with `ChatbotPaste.isImageValue` (http(s), no spaces, ending in
  .jpg/.jpeg/.png/.webp/.gif with an optional ?query or #part, or a botcake.pro/i/ link).
  - Image link: the dialog closes, the draft value becomes the link (the field shows Edited, Undo, the preview shows
    the picture), toast `Image link set. Press Save to keep it.` Save sends it like any other change.
  - Anything else (empty, a page without an extension, text, javascript:, data:, ftp:): the dialog stays, nothing
    changes, the message under the box (`role="alert"`, red) reads
    `Use an image link that starts with http:// or https:// and ends in .jpg, .png, .webp or .gif.`, the box gets
    `aria-invalid="true"` and the focus. Typing again hides the message.
- Keyboard: the first focus is `Upload a file`; Tab goes to the box, then `Use`; Close (in the header) comes before `Upload a file` in the Tab order. Esc and the backdrop close
  the dialog (U.dialog), and the focus goes back to the Replace button.

## 433-4: server side
Already validated, nothing added. `/chatbot/pages-api/save` → `PageSettingsScreen::save` (app/Services/Chatbot/PageSettingsScreen.php:746)
→ `valueError` (:827) → `ChatbotFields::valueError` (app/Services/ChatbotFields.php:108): an image field (`picture`,
`seq_img_n`, `after_order_img_n`) must be a valid URL with http or https, else 422
`Use an image link that starts with http:// or https://.` and nothing of that save is written. The bot saves through
the same API. Note: the server rule is the looser one (any http(s) URL, as paste's `isImageLink` and the old grid);
it does not require a picture extension, so a page link sent straight to the API is still accepted there. Tightening it
would also change the old grid, paste, restore and the bot, so it was left as is.

## Tests
`ReplaceImageLink433ScriptTest` (node, call-global): 433-2/433-3 the rule over good and bad links and equal to
`ChatbotPaste.isImageValue`; 433-1/433-5 the dialog's HTML (labels, form with submit, alert, no tabindex -1, U.dialog's
Escape); 433-2/433-3 the dialog wiring driven through a stand-in U.dialog (bad link keeps the dialog and shows the
message, typing clears it, a good link is used once and closes it, empty box refused, Upload closes then picks);
433-1/433-6 every Replace goes to `replaceImage`, which puts the link in the draft only (no API call).
`ReplaceImageLink433Test` (PHP): 433-4 bad links straight to the save API are 422 for picture, seq_img_2 and
after_order_img_1 and nothing changes; 433-2/433-6 a good link saves and the field's History lists it newest first.

Before (editor, paste and call-global at 78ee320b, the new tests): 4 of 6 fail (the 4 node tests); the 2 PHP tests pass,
as the server already refused bad links. After: 6 of 6 pass (232 assertions).

## Full suite
C:\tools\likha-prun.sh, 8 jobs (another build's suite ran at the same time), 448 units: 11,723 tests, 656,749
assertions, 10 failures, 0 errors, 30 skipped. Every failure is on the known list for 78ee320b:
ChatbotDataSpeed S_207_9, CopyValuesScreen S_343_4, CopyValuesServer S_343_3, ExampleTest, ItemTableFitScript widths,
Read395Pin S_395_1 (data-marketing, daily-ceo); timing/flaky: PageSettings4214Script 421_4_5, SequencePoolThroughput
BP_2_H, AstraReplayCommand S_31_3. MarketingSummaryPerf S_395_1/S_395_3 are listed as risky only (skipped perf tests,
error handlers), as before. No new failures.

## Story changes
None to the stories. 433-4 needed no server change (see above).
