# Result: spec 349, multi-line values keep their line breaks on the page settings page

**Status: built and tested on the branch. Nothing was pushed, merged or released, and no live server was used.**
**Date:** 2026-12-02
**Branch:** `fix/349-page-settings-line-breaks`, from `99dea005` (live)

## The cause (confirmed)

As the spec said. In `resources/views/page_settings/index.blade.php` on `99dea005`:

- **Line 1051:** the cell editor is `el('input', …)`. Setting `input.value = original` (line 1053) drops every `\r` and `\n`, so the editor holds a one-line text.
- **Lines 1120-1121:** `save()` compares `ed.input.value.trim()` with `ed.original.trim()`. They differ as soon as the value had a line break, so the flattened text is sent.
- **Line 1067** (Enter calls `finishEdit(true)`) and **line 1070** (blur calls `finishEdit(true)`) both reach `save(ed, true)`. Anything that takes the focus away (a click elsewhere, Tab, another cell, the toggle) does the same. Escape (`finishEdit(false)`) never saved. The typing pause (line 1064) saves only after an `input` event.

Proof on the base, in this branch's new tests: Enter on `First line\nSecond line\nThird line` sent `{"value": "First lineSecond lineThird line"}` (`test_S1_2`). In Chrome, the page of `2478e99f` (the old page of spec 348) sent 1 save and left 0 of 5 line breaks; spec 348's own Chrome check, run again here, shows the same old-page result (32 line breaks, then 0).

## What changed

| File | Change |
|---|---|
| `resources/views/page_settings/index.blade.php` | `startEdit()`: the editor is a `textarea` (`rows="1"`, `resize-none overflow-hidden`, no spellcheck), except a secret cell, which keeps its one-line `input` (it starts blank, so nothing can be flattened, and its behaviour is unchanged). New `grow()`: the textarea is as tall as its text plus its border, when it opens and on every `input`. Enter saves and leaves as before; Shift+Enter in the textarea is left to the browser, which adds a line. New `sameText()`: the unchanged check in `save()` compares after the outer trim and with `\r\n` and `\r` read as `\n` (a textarea gives `\n` for both). Nothing else in the script changed: the save body, the outer trim, `cellBody()`, the five save guards, `finishEdit()`, polls, `refocus`, pick lists and how a value is shown |
| `tests/Feature/PageSettings/PageSettingsLineBreaksTest.php` | New, 11 tests (below) |
| `tests/Feature/PageSettings/PageSettingsValuesScreenTest.php` | Spec 348's screen tests: `S.input` finds `textarea, input`, and the old-against-new comparison (A5_1) shows a cell editor as its placeholder and value only, since the old page's is an input and this one's a textarea. Every other step is still compared |
| `tests/perf/browser349.mjs` | New local Chrome check (not in the suites), on spec 348's made-up data and web server |
| `tests/perf/browser348.mjs`, `tests/perf/browser341.mjs` | Their editor checks accept a `TEXTAREA` as well as an `INPUT` |
| `docs/specs/349-1-editor-open.png`, `349-2-one-line-editor.png` | Chrome screenshots |
| `qa/stories.md` | Slice 349, 18 cases |

No server file changed. No route, table, setting, cache or migration.

## S-349.4: the server path

`POST /chatblast/page-settings/cell` → middleware `web`, `auth`, `allowed_ip`, `throttle:120,1`, plus Laravel's default global `TrimStrings` and `ConvertEmptyStringsToNull` (the app uses `Application::configure`) → `PageSettingController::saveCell()` → `PageSettings::validate()` → `PageSettings::set()` → `PageSetting::create()`.

- `TrimStrings`, `saveCell()` (`trim()`), `validate()` and `set()` (`trim()`) only trim the outer whitespace. Nothing changes the inner text, and validation doesn't look at line breaks for chatbot or custom keys.
- `\n` is stored and returned unchanged: by the save answer, the values request (`/values`) and the grid (`test_S4_1`, and `test_S2_2` sends the exact bodies the page sent to the real route).
- **`\r\n` is stored as `\r\n`**, as before. Sending the same text again is `unchanged` (an exact comparison in `set()`). A secret with a line break is stored encrypted and read back with it.
- So the server didn't need a change, and none was made.
- **What the page now sends for a `\r\n` value:** if staff edit it, the textarea gives `\n` line breaks, so the saved text has `\n` (S-349.2.3). If they don't change it, nothing is sent and the `\r\n` stays.

## S-349.6: other single-line fields on this page

| Place | What it writes | Needs the fix? |
|---|---|---|
| Cell editor, non-secret | A cell value | **Fixed** (textarea) |
| Cell editor, secret | A secret cell value | No. It starts blank (blank = no change) and never shows the stored value, so opening and leaving can't flatten anything. Kept as an input so its rules stay exactly as before. A secret pasted with line breaks still loses them, as before |
| "Type an ID…" (flow and message field) | A digits-only ID | Uses the same editor, so it's a textarea now; the server takes digits only |
| History | Nothing but Clear | No field: "Now" and the earlier values are shown as text, and Clear sends `clear: true` only. **There is no Restore or Undo on this page** (they're on `/chatbot/pages`), so there's nothing to fix there |
| Setup box (flow, custom field, template names) | `_all` Setup names | No. `saveSetup()` turns every run of whitespace into one space, so these names are always one line (`test_S6_1`) |
| `+ Page` | Nothing stored (a GET of `page-check`) | No |
| `+ Column` | Nothing stored (a column on the screen) | No |
| Search | Nothing stored | No |
| Spec 343's copy and paste | Not on this page (it's `/chatbot/pages`) | Not touched |

## Tests added

`PageSettingsLineBreaksTest`: **11 tests, 307 assertions, all pass.** The screen tests run the page's whole script in Node with `tests/js/pages-screen.cjs`, on the real server HTML and the real `/values` answers, as spec 348's do. The Node stub keeps form values as they're set, so the test gives it the browser's rules (an input drops `\r` and `\n`; a textarea gives `\n` for `\r\n` and `\r`), and `test_S1_1` checks those rules. The shared harness wasn't changed.

| Test | Covers |
|---|---|
| `S1_1` | The browser rules of the test |
| `S1_2` | Enter on 11 unchanged values (`\n`, `\r\n`, `\r`, blank lines, outer spaces, outer line breaks, tabs, emoji and non-Latin text, one plain line, a 120-line prompt, a custom key): a textarea with the whole text, nothing sent, the same text shown, the focus back on the cell |
| `S1_3` | 11 ways of leaving × 11 values: Enter, Escape, Shift+Enter then Enter, Tab, a click away, a click on another cell, the row closing, a poll with a new row, a poll with a new value in the row, the pause and the same text typed again, and F2 then Enter. Nothing is sent |
| `S1_4` | A poll changes the open cell: Enter, Escape or a click away send nothing and the cell shows the poll's value |
| `S2_1` | A textarea, `rows=1`, as tall as its text, growing as lines are added |
| `S2_2` | Shift+Enter adds a line and sends nothing; Enter sends one save with every inner line (7 values), and the real server stores and returns that exact text |
| `S3_1` | The pause save keeps the lines, never follows without new typing, and never sends an unchanged text (also `\r\n` typed back) |
| `S4_1` | The server path above |
| `S5_1` | A secret: input, blank = no change, no pause save, Shift+Enter saves as Enter did |
| `S5_2` | The Clear question for an important cell, pick lists and "Type an ID…", the keyboard (Enter opens, Escape returns the focus), and a value that isn't loaded can't be opened |
| `S6_1` | The page's inputs, the script's editor elements, History with no field or Restore, and the Setup names on the server |

**On the base (`99dea005` view, same tests): 8 of 11 fail**, among them `test_S1_2` with the flattened save shown above. The 3 that pass there are the browser-rule check, the server path and the secret, which this change mustn't alter.

## Deliberate breaks

Each in a scratch copy of the branch, one at a time, then `PageSettingsLineBreaksTest` (or Chrome for break 16). **16 breaks, all caught.** Breaks 2 to 6 and 9 to 15 ran on `b2da79e2`; 1, 7, 8 and 16 ran on `8d207858` (after `grow()` changed). The copy was left clean after each.

| # | Break | Caught by |
|---|---|---|
| 1 | The editor is an input again | S1_2, S1_3, S1_4, S2_1, S2_2, S3_1, S5_2, S6_1 |
| 2 | The unchanged check doesn't read `\r\n` as `\n` | S1_2, S1_3, S1_4, S3_1 |
| 3 | The unchanged check doesn't trim | S1_2, S1_3 |
| 4 | The old check (`value === ed.original.trim()`) | S1_2, S1_3, S1_4, S3_1 |
| 5 | Shift+Enter saves too | S1_3, S2_2 |
| 6 | Enter leaves without saving | S2_2, S5_1, S5_2 |
| 7 | No `grow()` when the editor opens | S2_1 |
| 8 | No `grow()` while typing | S2_1 |
| 9 | No `rows="1"` | S2_1 |
| 10 | A secret gets the textarea | S5_1 |
| 11 | A secret saves on the pause | S5_1 |
| 12 | No outer trim on the page | S2_2, S5_2 |
| 13 | The server turns line breaks into spaces | S2_2, S4_1 |
| 14 | The server turns `\r\n` into `\n` | S4_1 |
| 15 | A poll's value becomes the editor's starting text | S1_4 |
| 16 | `grow()` leaves out the border | Chrome ("shows every line without its own scroll": 368 px of text in 366 px) |

## Related tests and the full suite

Herd PHP 8.4.16, SQLite in memory, `vendor` copied from `likha-wt348` (same `composer.lock`), one file at a time.

- **Page settings, all 26 files** (`tests/Feature/PageSettings/*Test.php`, on `0c2a9f15`): **342 tests, 6,334 assertions, all pass.** By file: BotcakeCustomersView 5, BotcakePanel 5, BulkTokenTest 8, ClearConfirm 9, FieldName 3, FlowFieldDropdown 4, FlowNames 21, ImageFlowSaves 19, ImportBotcakeSettings 2, PageAutoSetup 14, PageGridOrders 3, PageRestrictionDeadlock 6, PageSettingsCache 7, PageSettingsCounts 29, PageSettingsGrid 22, PageSettingsLineBreaks 11, PageSettingsLoad 26, PageSettingsScreen 15, PageSettingsSnapshot 9, PageSettings 15, PageSettingsValuesScreen 32, PageSettingsValues 37, PsidCoverage 9, SupplyCornerReadBack 9, SyncAll 18, SyncPlan 4. Some files report PHPUnit deprecations only.
- **Chatblast, all 229 files** (`tests/Feature/Chatblast/*Test.php`, on `b2da79e2`; the later commits changed only `grow()` and test scripts outside the suites): **2,931 tests, 155,707 assertions, all pass**, with 2 skipped (`QueueRedisHorizonTest` 1, `SequenceReRunTest` 1). This includes spec 343's copy tests: `CopyValuesScreenTest` 87 tests and `CopyValuesServerTest` 99 tests, both pass.
- **Full suite** (`vendor/bin/phpunit`, on `8d207858`, whose page code is the final one): **8,027 tests, 264,834 assertions, 3 failures, 15 skipped**, 129 PHPUnit deprecations, 34 min. The 3 failures are exactly the known base ones: `ExampleTest` (302 instead of 200), `ItemTableFitScriptTest` (0 instead of 45) and `SharedPagesBasePinTest` for `/owner/private` only. **No new failures.** The base suite wasn't run again here; the comparison uses the base failures given in the spec.

## Chrome

`node tests/perf/browser349.mjs --work=<new folder> --shots=<folder>`: installed headless Chrome, a throwaway SQLite file with spec 348's made-up pages (20), its local web server, no sign-in. Every host but 127.0.0.1 was blocked; Tailwind's CDN was answered with the stand-in styles of `browser341.mjs`, so the look is close, not exact. **13 passed, 0 failed** on `8d207858`:

- Old page (`2478e99f`): an input, 5 line breaks in the value, 0 in the editor; Enter sent 1 save and 0 line breaks were left.
- This page: a textarea with all 10 line breaks; Enter sent nothing and the value stayed. Click away, Tab, Escape and the pause sent nothing.
- Shift+Enter added a line break and sent nothing; then typing and Enter sent 1 save, and the database had every earlier line plus the new one.
- The grown editor showed every line without its own scroll (368 px of text, 368 px inside). A one-line value's editor was 21 px tall, 36 px after Shift+Enter.
- No script error, no failed answer.

Spec 348's Chrome check (`--only=loading,still,lines`) also passed (10 of 10): its line-break note now reads "new page: 34 line breaks … 0 save(s) sent; line breaks in the editor 34, saved now 34". `browser341.mjs` wasn't run again (only its tag check changed).

![The open editor after Shift+Enter](349-1-editor-open.png)
![A one-line value's editor](349-2-one-line-editor.png)

## Final commit

The commit that adds this file and the stories, on top of `0c2a9f15` (the last code commit). Commits on the branch: `ce6c9f29` spec, `b2da79e2` fix and tests, `8d207858` the border in `grow()` and the Chrome check, `0c2a9f15` the older Chrome checks, then this one.

## Left open

1. **Values already flattened aren't repaired** (out of scope). Their earlier text should be in History.
2. **A `\r\n` value that staff edit is saved with `\n` line breaks.** Chatbot replies show the same lines; if anything compares the text byte for byte with `\r\n`, it will see a change.
3. **Secrets keep the one-line input**, so a secret pasted with line breaks still loses them, as before. Say if any secret here can have lines.
4. **How a value is shown wasn't changed**: closed cells and History still show the text as before.
5. Enter while an input method (for example Japanese) is still composing saves, as it did before. Not changed.
6. The stand-in styles aren't Tailwind, so the exact look of the textarea on the live page (border, height) wasn't checked.
7. Not released. The other site's release build isn't part of this.

## After QA

QA passed 349 with no critical or major findings. Two follow-ups:

- **M1 (done):** no test covered a secret cell in a column that isn't secret (`const secret = col.secret || !!(cell && cell.secret)`). `test_S5_1` now also covers it: a poll gives one page's `chatbot.v_plain` as a secret, and that cell opens as the one-line input, starts blank, sends nothing on blank Enter or on the pause, and sends `is_secret: true` on Enter. **Break 17**, the editor's secret flag taken from the column only (`const secret = col.secret;`), was made in the scratch copy and caught by `test_S5_1` alone (it got a textarea holding `••••4321`, a pause save, and `is_secret: false`). `PageSettingsLineBreaksTest`: 11 tests, 307 assertions (the new steps are inside the same log comparison), all pass.
- **M2 (noted, no change):** a multi-line paste into a digits-only "Type an ID…" cell (flow or message field) now keeps its lines, where the input used to join them. The server's digits-only rule will most likely reject it ("takes digits only"), so nothing wrong is saved, but staff see an error instead of a joined number. No change was made.
