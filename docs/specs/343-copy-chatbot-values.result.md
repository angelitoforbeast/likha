# Result: spec 343, copy a page's or ad group's values (with amendments 1 to 3)

**Status:** built and tested on Likha's code. It passed the independent recheck at `57baab1b`. Not pushed, merged or released. **The section "Amendments 2 and 3" has the newest results and replaces anything above it that differs.** The last section has the recheck's outcome and the accepted limits. Nothing is waiting for a decision.
**Date:** 2026-12-01 and 2026-12-02
**Branch:** `feat/343-copy-chatbot-values`, from `e6a12a31`. The first report (2f606c8f) stopped before building and has the plan. Amendment 1 settled both stop points.

## How it works

- **Copy** is next to Edit on each page and ad group. It puts `[[CHATBOT-VALUES-COPY]]{"v":1,"values":{…}}` on the clipboard, on one line, with no server call. A group's copy has only its own values. Copyable blanks are `""`.
- **Paste** works only in the Edit paste box, and is recognized before any AI, header or position mapping. Each value goes to the field with the same key, and blanks clear. A good paste replaces the last one. A refused paste changes nothing.
- **Before Save:** each change shows "Was: ...", with how many fields will change, how many will be cleared, any that can't be saved, and the skipped secret or uncertain fields. The item check also runs. At Save, the pasted fields are checked again.
- **Strict reading:** one version, 5,000,000 characters at most, and the exact JSON form. So cut, changed or repeated parts are refused. Values must be text. Only fields on the server's list can be pasted; others are skipped and named (the first 200).

| File | Change |
|---|---|
| `ChatbotFields` | The marker check in `valueError()`, and `isCopyable()` |
| `ChatbotController` | The list sends `copy_fields`, and `secret` in every row |
| `PageSettingController` | The marker check, only in `store()` and `saveCell()`, 5 lines each |
| `chatbot-paste.js` | The format, strict reading, the marker rules, and one function each for the check at paste and at Save |
| `chatbot-adgroups.js` | Copy on groups; tracks saves and loads in progress; refuses a copy in the value editor |
| `index.blade.php` | Copy, its message, paste, counts, save tracking, and the guards for other paste spots |

`AdGroups.php` didn't need a change: its value check already calls `valueError()`. There's no new migration, table, setting, package, endpoint or AI change.

## Amendment items

**1. Secrets (option B).** `secret` comes from the active rows the list already reads. One secret row is enough, even if a newer row for that page isn't secret. It's always sent, even when empty. Copy leaves those fields out and names them all, also for groups of that page. Group values are still saved as not secret.

| When | Flag |
|---|---|
| Cell save, clear, Restore, bulk save or Undo confirmed | Removed. Tests on the real server show each leaves no secret value. Bulk save and Undo also reload the list |
| No answer, a 5xx, or an unexpected answer | The field may be out of date, so it's refused until the next list |
| A save is confirmed while an older list is loading | Refused until the next list |
| The list is loading or failed, or has no `secret` or `copy_fields` | Everything is refused |
| Group values are being saved, loading, failed or uncertain | That page's groups are refused |

Values that changed after Edit was opened, as far as the page knows, stop the paste. **As with values, someone else's change is only seen when the list loads again.**

**2. Secret target fields.** Replaced by amendment 2 (last section): they're skipped, and no longer stop the whole paste.

**3. Allowed fields.** `isCopyable()` uses only rules the code already has: `AdGroups::isValueKey()`, `RESERVED`, `PageSettings::isSystemKey()` and `keyLike()`. Code that writes `chatbot.*` keys was searched: every system key found is covered, and the dot rule also excludes the `failover.*` keys. So custom fields can be told apart. `ai_notes` and `restricted_area` are still allowed. Keys left over from old code weren't checked in git history or live data.

**4. Marker check.** The rules are now the two in amendment 3 (last section). The save paths below are the same.

| Save path | Tested |
|---|---|
| Cell, bulk, group save and value(s), page and group Restore | Refused, nothing written |
| Page values API and page transfers | Refused, nothing saved |
| Page settings form and cell save, also as a secret | Refused, nothing written. Other providers and rules work as before. Ad group keys were already refused there |
| Group AI settings and flow | Already refused by their own checks |
| **`BotcakeStressPage`** | **Not covered (a known limit)** |

There's no other page settings path for chatbot values, and no Restore: the others write fixed Botcake settings, and Deactivate saves no text. Direct database writes aren't covered. **Everything else gets the same answer as before.** The last section has the newest proof. A value that only mentions the marker later still saves.

**5. Compared with `e6a12a31`.** The test used 30 pages (10 with a secret), both list answers, and a cold and warm cache. **The only new parts were `copy_fields` and each row's `secret`; everything else was identical.** The queries were the same one for one, values included: 77 and 32 for the full list, 23 and 19 for the first answer (cold, warm). It added 1,222 bytes. Timing wasn't measured.

Three tests compare the whole answer. They now take out only those two fields, and the rest is still compared. The timer and fast-list tests also check that it keeps the same bytes; that was already their rule.

| Test | Change |
|---|---|
| `PagesListTimerTest` (5 tests), `PagesListFastTest` (1) | Use `BaseChatbotData::withoutCopyFields()` |
| `ChatbotDataSpeedTest` | Checks both fields, then removes them. Its saved snapshot is the same |

**6. Separate findings, not changed:**
1. `/chatbot/data` still sends secret values as plain text to anyone who can open the page.
2. Saving new text over a secret on `/chatbot/pages` stores it unencrypted and removes the secret mark. Undo also saves the old text unencrypted.
3. System keys can still appear as ordinary columns. From reading the code, a blank there can clear them. This isn't in the amendment.

## Paste spots

**Two guards:** (1) `paste`, `drop` and `beforeinput` are checked before any other code on the page, and the message says to use the Edit paste box; (2) the value is checked again when saving.

| Spot | Guards |
|---|---|
| Edit paste box (pages and groups) | The only place that accepts a copy. It replaces the box. Mixed or broken text is refused |
| Grid | 1. Also, a block with a copy in any cell fills nothing. 2 and the server |
| Single-cell link editor, long text, Edit fields (page and group) | 1, 2 and the server |
| Group value editors (text, link, AI) | 1, 2 and the server. The text and link editors were tested; the AI one uses the same code but wasn't |
| New group name, ID boxes, + Column, + Page, page and ad searches | 1 (tested) |
| Connections, AI settings, Flow search, dates, filters | 1, because it covers the whole page. Not tested one by one |
| Rename group | A browser prompt, so the page can't check it. It's a name, not a reply |

## Tests (first round, up to 12a23e48)

Herd PHP 8.4.16, made-up data, in-memory SQLite, no outside calls. The screen tests run the page's full scripts on the real server's HTML, list and group answers.

| Run | Result |
|---|---|
| New tests on the base | Server: **27 of 33 fail**; the 6 that pass check what mustn't change. Screen: **all 29 fail**, on a fresh copy with no compiled pages. Most fail only because the base has no Copy button, so the breaks below prove the rules |
| New tests on the final code | 33 server tests (49,064 assertions) and 29 screen tests (2,285) pass |
| Related tests, one file at a time | Base: 120 of 120 files pass (1,315 tests). New code with the 2 new files: **122 of 122 pass** (1,377 tests), **no new failures**. That run was on 40d0a80a. After it, only the browser server and one added test check changed; the control runs below include that check |
| Breaking one rule at a time | **42 of 42 were caught by the test for that rule.** See below |
| Chrome, 1400 × 1000 and 390 × 844 | **30 of 30 pass**, three times in a row |

**Breaks:** done only in an ignored copy, and each one started from the committed files (20b137d1). Both test files passed there unchanged. The script's checksum was the same before and after. At the end, the copy matched the commit again, and the worktree had no changed tracked files.

| Break results | Used? |
|---|---|
| First run (22:11:55 to about 22:14), stopped by hand. All its results came before the overwrite | **Dropped:** the code changed after it. Its one miss led to a new check |
| Second run (22:16:16 to about 22:30:50), also stopped by hand. Another task replaced its script file at 22:21:42. The process and its output file both date from 22:16:16, before that, and its results match this spec's list. Results came both before and after 22:21:42, all from the script loaded at 22:16:16 | **All dropped.** Two breaks were caught by unrelated tests. Its one miss led to a new check |
| Third run (22:31:55 to 22:36:33), with a new script in its own folder: the 39 breaks again and 3 new ones | **The only results used** |

No run of the replaced script was started, and `likha-wt345` wasn't touched by this work.

## Evidence for each story

**`qa/stories.md` has the full list of cases and tests. This table is from the first round.**

Names start with `test_S_343_`. "Server" and "screen" are `CopyValuesServerTest` and `CopyValuesScreenTest`.

| Story | Evidence |
|---|---|
| .1 | Screen `1_*`: saved values, no request, confirmation, 7 kinds of unsaved change, blocked clipboard; Chrome |
| .2 | Screen `1_copy_takes_*`: every field and blank, 14,000 × Ñ, line breaks, tabs, quotes, emoji; `4_each_*` |
| .3 | Server and screen `3_*`: secrets, flags, system and excluded keys, stale data |
| .4 | Screen `4_*`: all four directions and six pairs (including sparse groups), site-only fields, no AI, paste-map or column request. The real server accepts each save, and nothing else changes |
| .5 | Screen `5_*` and `4_each_*`: clears with the blanks box off and on, "Was", counts, Cancel, skipped secrets, the check at Save; Chrome |
| .6 | Screen `6_*`: other item and bad link; `4_each_*` |
| .7 | Screen `7_*`: 29 broken texts, each typed and pasted, with no request or change; `4_fields_*` for `__proto__` |
| .8 | Server and screen `8_*`: the save paths and spots above; Chrome for the grid |
| .9 | Server `9_*`, screen `9_*`, the related tests, and Chrome for Undo, keyboard, touch and sideways scrolling |

## Browser check

`node tests/perf/browser343.mjs [--shots=folder]` uses headless Chrome, a throwaway database, and no outside connection. It checks Copy, keyboard and touch, blocked clipboard, wrong place, paste, counts, item message, secret fields and Cancel (the last section has the newest checks). Desktop also saves to a group and a page, then uses Undo. Copy adds no sideways scrolling and stays inside its cell. The message doesn't cover Save.

- **Limits:** Tailwind is a small stand-in style. The PC's clipboard isn't used: Copy writes to a test value, and paste is a browser event. A real phone, another browser and the real clipboard permission weren't checked.
- **Screenshots:** [copied](343-1-copied.png), [wrong place](343-2-wrong-place.png), [pasted](343-3-pasted.png), [phone, copied](343-4-phone-copied.png), [phone, pasted](343-6-phone-pasted.png), [phone, skipped secret fields](343-7-phone-secret.png), [skipped secret fields](343-8-secret.png)

## Mistakes and fixes

- **Browser check:** it sometimes failed because the server script taken from spec 340 used the worktree's normal cache. So values saved in one run came back in the next. It looked like a bug that mixed up values, but the database and requests showed the cache was the cause. This server now uses its own cache folder and won't run with any other. **Spec 340's server script has the same lines; it wasn't changed.**
- **State in the wrong place:** 17 older script tests failed at first because new page state was in the wrong place. It was moved, and those tests weren't changed.
- **A wrong base run:** one run used a compiled copy of the new page. It was repeated on a fresh copy.
- **Other fixes during the work:** shell quoting broke some edits before any commit. Some first test setups and browser steps were wrong. Secret fields were named only up to 30, and now all are.
- **Clean-up:** both base copies, the browser databases, profiles and servers, and 35 cache files in this worktree were deleted. Ports 8343 and 9383 are closed. `vendor` is an ignored copy from `likha-wt339`. No guard or permission check blocked anything.

## Differences from the spec

- Copy on phones says "Copy"; Edit and Preview still show only icons there. The message closes on the next click.
- Text mixed with a full copy in the Edit paste box is refused. Text that only mentions the marker still goes to the AI, as today.
- If Save gets no clear answer, its copied fields count as uncertain until the list loads again. A new paste skips them, so the page may need a reload first. For a group, all its values are refused until its data loads again.
- The paste notes now scroll when they're long.

## Not checked

The full test suite (as instructed), production, live data, real MySQL, speed, Incepxion's tests, and the items under Browser check.

**Incepxion (`17d6826e`):** the whole change applies cleanly (`git merge-tree --merge-base=e6a12a31 17d6826e HEAD`, exit 0). Of the files it changes, only `qa/stories.md` is different there. Not built or tested there. With the 341 branch (3b3081dd), `PageSettingController.php` merges by itself. Only `qa/stories.md` conflicts with 341 and with 342 (e93c7d86).

**Way back:** in a reviewed revert, revert `7806d974`, `326a8afc` and `ab17f615`, newest first, with their tests. Also revert the other 343 commits if they aren't needed. No data or cache needs changing: saved values stay ordinary values. Open tabs keep the old script until they're reloaded.

## Amendments 2 and 3 (from 12a23e48)

Both amendments were committed word for word, before their changes. Commits `326a8afc` and `7806d974` change the product, and later commits only add tests and documents. **Product files changed since 12a23e48:** `ChatbotController.php`, `ChatbotFields.php`, `chatbot-paste.js`, `chatbot-adgroups.js` and `chatbot/index.blade.php`. There's no new migration, table, setting, package, endpoint or AI change.

### Amendment 2: secret and uncertain fields are skipped

| When | What happens |
|---|---|
| **Paste** (`splitCopyForPaste()`) | A secret or uncertain field is always skipped, whether the copy has a different, blank or same value. The other fields are pasted. If every field is skipped, nothing is pasted, and the message says so |
| **Before Save** | A separate line names every skipped field, says they stay as they are and whether they're secret or uncertain, and never shows their values. It stays up after another, refused paste. The counts leave these fields out |
| **An older value in the input** | A skipped field goes back to its saved value. If this removes unsaved text, the window says so. Text typed there before the paste doesn't come back when the paste box is emptied or another paste replaces this one |
| **Save** (`pastedFieldsNowLocked()`) | If any pasted field is now secret or uncertain, nothing is saved, the field is named, and the person has to paste again. This includes a field that was pasted with the value it already had |
| **What the person types, or sets with Use template, after the paste** | Today's rules, even if it matches the pasted text. The field isn't named as skipped any more |
| **Restore while Edit is open** | The restored value counts as the saved one. It stays when the paste box is emptied |
| **Windows line breaks** | A browser changes them by itself. After a copy, a field that wasn't touched or pasted, or whose copied value is the saved one, isn't saved because of that. Without a copy, it's as today |
| **Item warning** | It also works when the item field is skipped. If the item is secret or uncertain, or the list can't be trusted at Save, it doesn't show that item |

The whole paste is still refused if the list can't be trusted, or if a value to paste changed after Edit was opened. Copy works as before.

**A limit:** the check at Save is on the page, like the rest of this rule. If someone else marks a field secret after the last list load, this page doesn't know. The server doesn't check it when saving, as today. If the person types over a secret field themselves, "Was: ..." still shows its old value, as today.

### Amendment 3

1. **Marker rules.** `isCopy()` in PHP and JavaScript use the same two rules and the same fixed list: 347 ranges from Unicode 17. A test checks that the two lists match. `\p{…}` isn't used, because PHP and browsers can have different Unicode versions. Characters added in later versions won't be on the list. Each part of a value is read once. Every place named in amendment 3 uses these rules.
   - **Invalid bytes:** they're ignored before the marker and between it and "{". If the check fails, the value counts as a copy. The cell save also checks the original input, because its `mb_substr` turns a bad byte into "?", which would let a copy through. The page treats half of a surrogate pair the same way.
   - **U+2800** (a blank Braille pattern) counts as visible. Laravel removes it from the start of input, so the server sees only the marker and refuses it. The page doesn't stop it first.
   - **In the paste box,** text with a copy in any cell is refused. Text that only mentions the marker still goes to the AI.
2. **Property names.** Edit, copied values, the changed-value check, unsaved changes and counts use only the row's own value. So do the group value editor and the group values in Edit. Their normal-object stores are now objects without built-in properties. The values in other columns stay the same. **Not changed, only listed:**
   - The table's cells and SHOP DETAILS; its single-cell and long-text editors; the check for changes before a cell save; pending grid changes, and grid copy; the Flow cell and its popup.
   - The group cells in the table (`groupCell`; its default value now uses the row's own value), and `valueKeys`, where a key named `__proto__` isn't stored like other keys.
   - Field names in header and position mapping (`isHeader`, `positionKeys` and `plan`), which can also mix up a name like "constructor". `plan` also skips that column as if it had already been used.
   - While the long-text editor of such a column is open, Copy may say there are unsaved changes.
3. **Stories.** Rewritten by hand and read again: 43 cases in the usual format (10 happy, 18 negative, 15 edge). Compared with the base, the file has 85 new lines and none removed.
4. **`peClassic`: the extra check was removed.** Every header or position mapping goes through `pePaste`, which has the same check, and `peClassic` only calls it. A break now removes the `pePaste` check, and a test catches it.

### Proof

- **Skips:** 40 tests cover all four directions with a different, blank or same value, then several fields, then all. Each one is run as secret and as uncertain, and checks the fields, names, counts, that no skipped value appears in a message, and what Save sends. Others cover older values, repeated and normal pastes, flag changes, typed values, Restore, line breaks and the item warning; all but Restore and line breaks use a page and a group. Both check functions also have unit tests, including every field locked.
- **Every code point (1,114,112),** before the marker and between it and "{", gets the same answer from PHP and the page. It also matches PHP's own, older Unicode data for every character it knows, and all of Node's Unicode 17. Over 4,000 mixed texts also get the same answer on both.
- **Other values:** about 4,000 random and fixed values, 8 fields and 2 link rules, compared with the base check kept in the test. Values without the marker, or that only mention it, get the same answer as on the base. A separate test of the two rules decides which values are copies.
- **Long values:** 9 on the server and 8 on the page, with up to 1,000,000 invisible characters (over 3 MB on the server) or 100,000 markers. Each takes less than 1.5 s on the server and 3 s on the page.
- **Invalid bytes:** 6 kinds sent as forms to every page and group save, to page settings, and from old versions through Restore. All were refused and nothing was written. Page transfers refuse them too. JSON requests, including the page values API, don't accept invalid bytes.

### Results

| Run | Result |
|---|---|
| Final tests at 12a23e48, in a new copy with no compiled pages | **51 of 99 server tests and 63 of 87 screen tests fail.** All 40 skip tests fail: 24 because the wrong fields change, and 16 because the skipped fields aren't named. None fails because a page element is missing |
| Final tests on the new code | **99 server tests (66,284 assertions) and 87 screen tests (3,114) pass** |
| Related tests, one file at a time, on e8394ae3 (2026-12-01) | **122 of 122 files pass,** including the two new ones. Later commits only change tests and documents. The three tests of the list answer passed again on 2026-12-02 |
| Chrome, 1400 × 1000 and 390 × 844, on the final product code | **38 of 38, twice in a row** (and once before). New: skipped fields, names without values, the item warning, room for Save, and a hidden copy in the paste box that never goes to the AI. On desktop, after Save, **the database rows of the secret fields are exactly the same**, even for one with Windows line breaks and text typed over it before the paste |

**Breaks (run 4, only in its own copy of the committed files):** both test files passed there first. **96 of 98 were caught by the test for that rule.** The two others showed gaps in the tests, not the product: one test read a setting too late, and the other used a second test page without the browser's line-break behaviour. Both tests were fixed in `271bd05e`. **Then those two, and one similar break, were caught (3 of 3) after a new control run.** So all 98 were caught.

- **The breaks:** 34 unchanged ones from the last round, 2 of the same rule on new code (blanks don't clear, and values that changed after opening), and 62 new. The new ones include replacements for 6 older breaks whose rule or code is gone. They include each rule removed only on the server, only on the page, and between the marker and "{" on each side, and the check in `pePaste`.
- **Before and after:** run 4's script had the same checksum. After both runs, the copy matched the commit, and no tracked file in the worktree had changed.

**Mistakes, all fixed:** one existing message's wording was changed by accident, and an older test caught it. In some new tests, the old code first failed only because an element was missing. The shell dropped some backslashes, so a few edits didn't apply. **Nothing was left behind:** both copies and the browser check's data were deleted, ports 8343 and 9383 are closed, and scratch files are only in `w343`. No guard or permission check blocked anything.

**Not covered:** the same as under "Not checked" above; Unicode characters newer than version 17; flag changes on the server after the last list load (see the limit above); the other places that read property names; and a real phone or other browsers, also for line breaks. No full test suite was run. The result of the independent check of 12a23e48 is not part of this work.

## Independent recheck and accepted limits

**Outcome:** the independent recheck of `57baab1bfaaf635cb674ed48eaddcef7a7c7fcf9` passed, with no critical or major findings. Its minor comment on the format of the stories was accepted, and nothing was changed for it. Only this file was changed after the recheck.

These limits were accepted:

1. **Secret flags changed by someone else:** the page only sees these changes when the list loads again. Until then, a field that someone else marked secret can still be copied, changed or cleared. The server doesn't check the flag when saving.
2. **Characters that look blank but aren't on the fixed list:** these count as visible. For example, visible text, then the marker, one of those characters and "{" still saves as ordinary text.
3. **The stress-test command and direct database writes** don't check for the marker.
4. **Text that a person types into a skipped field after the paste** follows today's rules, so Save can change that field.
5. **The separate findings about secret values** aren't changed: the pages list still sends secret values as plain text, and saving new text over a secret stores it unencrypted and removes its secret mark. Undo also saves the old text unencrypted.

343: done; built and tested with amendments 1 to 3; passed the independent recheck; not released
