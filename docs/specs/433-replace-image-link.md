# 433 — Replace an image with a link in Page settings

## Why
In Page settings (public/js/chatbot-page-editor.js), "Replace" on the main picture and on each Follow-up / After-order step image only opens a file picker (pickPicture, ~line 383-412): the file goes to the Image Host and its link is put in the draft. Staff often already have the image's link (from Botcake, the Image Host or a sheet) and want to paste it instead of downloading and uploading the file.

## Stories
- 433-1: Replace opens a small choice: "Upload a file" (today's flow, unchanged) and "Use a link" (a text box + Use button). Same for the main picture (data-replace="picture") and every step image (data-replace on step keys) and the empty "Add an image" box.
- 433-2: a link that is an image link by the same rule as paste (ChatbotPaste.isImageLink / the 427 rule: http(s) and .jpg/.jpeg/.png/.webp/.gif path, or a botcake.pro/i/ link; find the shared helper and reuse it, don't write a new rule) → the draft value becomes the link, the preview shows it, toast "Image link set. Press Save to keep it." Save works as for an uploaded link.
- 433-3: not an image link (other domain page, no extension, text, javascript:, data:) → the box shows "Use an image link that starts with http:// or https:// and ends in .jpg, .png, .webp or .gif" (match existing wording if one exists) and nothing changes.
- 433-4: the server-side save of page settings already validates image fields — confirm (find it) that a bad link sent directly to the save API is refused; if it is not validated server-side, add the same rule there (the bot also saves through this API).
- 433-5: keyboard and screen reader: the choice and the box are reachable with Tab, Enter submits, Esc closes; labels in English.
- 433-6: History of the field shows the new value like any other change.
Match the editor's existing UI helpers (U.dialog, U.btn, U.toast, esc) and look.

## Done when
- Tests for 433-1..433-6 (JS script tests in the repo's style for the editor, plus a PHP test for 433-4); fail before where behaviour changes, pass after.
- Full suite: no new failures vs 78ee320b.
- `git diff 78ee320b --stat` lists only needed files, tests, spec, result.

## Out of scope
The bot's copy of the editor (built separately), image library/browsing, changing upload, other screens.
