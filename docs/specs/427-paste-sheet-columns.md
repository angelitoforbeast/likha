# 427: Paste a row understands the staff's sheet

## Why
Staff paste a row from their Google Sheet into Page settings > Paste values. The sheet's column names ("Seq 2a", "Seq Img 2a", "Follow-up text 2", "Follow-up img 2") and order (all texts, then all images) are not recognised, so values go into the wrong fields: follow-up texts shift and image links land in text fields. A page was damaged this way. Pasting a sheet row must just work, and never silently put values in the wrong fields.

## Stories
- S-427.1 Header recognised: a first line with names like "Seq 1a", "Seq 10a", "Seq Img 1a", "Seq 1", "Seq Img 1", "Follow-up text 1", "Follow-up img 1", "Follow-up 1 text", "Follow-up 1 image" (any case/spacing, optional trailing letter a/b, img/image) maps each column to the right field by NAME, whatever the column order. Other known sheet columns (page name, page ID, PRICE, etc., as the old grid knew them) map too; unknown columns are listed as "not used".
- S-427.2 Header + one data row copied from Google Sheets (quoted cells with line breaks) → the preview shows the real texts and images in the right fields; nothing shifted.
- S-427.3 No header, data row only: values follow the SHEET's column order (the order the old grid / Sheets page uses), not the editor's on-screen order. If that order can't be determined with confidence, show a clear warning and ask the user to include the header line, rather than guessing.
- S-427.4 Safety: a first line that looks like column names but isn't recognised (most cells are short labels, none are values) → stop with an error naming the unknown names ("These column names aren't known: Seq 2a … Copy the header line from the page sheet, or name the columns Seq 1 / Seq Img 1"); never use it as values.
- S-427.5 Safety: an image link (http… .jpg/.png/.webp/.gif or botcake.pro/i/) going into a TEXT field, or plain text going into an IMAGE field, is flagged in the preview and unticked by default.
- S-427.6 The counter shows the real number of rows pasted.
- S-427.7 Same behaviour on the bot's Page settings (same JS).
- S-427.8 Everything else unchanged: "From another page", Copy values (COPY_MARK), bulk paste in the list and Table view, Starting at field Auto.

## Done when
- JS tests for S-427.1–427.6 (including a fixture that mirrors the staff sheet: header "Seq 1a…Seq 10a, Seq Img 1a…Seq Img 10a" + a data row with multi-line quoted cells and botcake links), feature tests where PHP is touched, bot test for S-427.7.
- Site full suite adds no new failures versus 2df5cfef (known failing at base: CopyValuesServer S_343_3, CopyValuesScreen S_343_4, ChatbotDataSpeed S_207_9, ItemTableFitScript, ExampleTest, Read395Pin; some fail only under load — rerun alone). Bot suite no new failures versus 5df8bd8f; eslint/tsc no new errors (bot scripts/fake-graph.mjs has one existing eslint error).
- Result file docs/specs/427-paste-sheet-columns.result.md in each branch: files changed (file:line), tests per story, suite counts, and the exact preview the staff sheet fixture now produces (field → value shape).

## Out of scope
Restoring Daily Cart Shop's data; AI column guessing; other screens.
