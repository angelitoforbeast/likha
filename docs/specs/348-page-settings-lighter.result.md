# Result: spec 348, the page settings page sends only the data it uses

**Status: built and tested under amendment 1. Nothing was pushed or released.** The first step stopped, and its record comes first. **Amendment 1 starts at "# Amendment 1" and replaces the parts above where they differ.**
**Date:** 2026-12-02
**Branch:** `fix/348-page-settings-lighter`, from `2478e99f` (spec 343's release candidate)

## Why it stopped

1. **Staff can see and change the chatbot settings on this page.** The main table doesn't show them, but an open row (▸) does: its "Other keys" list shows each one with a column in full. Staff can edit the ones that aren't read-only, and open their History, which shows the full value as "Now" with "Clear the value". In the base's real page script, a 6,332-character prompt was shown in full in the open row, the editor and History. Leaving these values out breaks S-348.2. The server can't give the same result without sending them, and a separate request isn't allowed. The earlier note about the main table was right, but it left out the open row.
2. **Leaving out only what nothing reads saves too little.** In the two main data sets, it made the JSON **10% to 11% smaller (7% to 10% compressed)**. Those have short dropdown lists. Each list is sent twice and the second copy is never read, so longer lists save more. The saving stayed under half in all 7 data sets. The most extreme one had very long lists and almost no long chatbot text: **45.7% uncompressed, but only 19% to 20% compressed** (gzip 6 and gzip 1). **The live split isn't known** (see Sizes).
3. **Loading the values only when a row opens needs something new** (S-348.5): a new or extended route, plus a separate request. No existing route returns the current values of just one page.

**Leaving values out or shortening them can also damage live settings.** I changed only the chatbot values in the first data, then ran the real page script:

| Change | What the page did |
|---|---|
| Chatbot cells removed | The open row showed `+ set`, as if there was no value. The editor was empty, and History said `(empty)`, without "Clear the value". From reading the code, text typed there would be saved over the real prompt |
| Values cut to 20 characters | The row and editor showed the short text. Adding " more" and pressing Enter sent `PROMPT START Hello p more` to be saved. **That would have replaced the whole prompt** |

## Plan (before any code)

1. List every field and what uses it, and check the main risks in the real page script. **Done.**
2. Measure what can be left out safely, on data close to the live page sizes. **Done.**
3. If no stop point applies, write the comparison tests first, then make the smallest change. **Not started, because steps 1 and 2 reached stop points.**

## Field list (S-348.1)

**Kept:** used, so it must be sent. **Could go:** I found nothing that reads it, but it was also left in, because of stop point 2. "Use" comes from reading the code, unless a probe is named.

**Cells** (`rows[].cells`): one for each active setting, except those of `_all`, analyst and ad groups.

| Part | Use | Decision |
|---|---|---|
| Key name | Every lookup. The Flow problems chip goes through all the key names | Kept |
| `value`: Botcake settings in the main table, and `telesms.order_calls` | Display, editing, Ready, colours, chips, drift and checks. The token shows only its last 4 characters | Kept |
| `value`: shipping template and other flow IDs | An open row (other flow IDs only show if the page has them), editing and History | Kept |
| `value`: other keys with a column, such as **chatbot**, `order_encode`, `facebook` and custom keys | **An open row: the full text, editing (an unchanged value isn't saved) and History's "Now"** (probes 1 and 2) | **Kept** |
| `value`: `forbeast.token` (last 4 characters only) | History's "Now". The cell itself isn't drawn | Kept |
| The whole `forbeast.token_status` cell | Its column always exists, but no cell or History button is drawn for it. Its page must still get a row (S-348.3) | Could go |
| `value`: flow and field lists (`.options`) | The dropdowns, field name, guides and warnings. `+ Column` can also show the saved text | Kept |
| `value`: flow names (`.name`) and template text (`.text`) | Only if someone adds them with `+ Column` | Kept |
| `value`: `botcake.setup.check` and `botcake.setup.delivery` | Ready, the Check column, colours and chips. They can also get a column | Kept |
| `value`: image check | The Check column, and "Other keys" in an open row | Kept |
| `value`: `chatbot.auto_switch`, `botcake.chat_block`, and `forbeast.webhook_secret` (last 4 characters only) | They have no column at first. A poll or `+ Column` can add one, and **an open row then shows the value already sent** (probe 3: a poll for the first two, `+ Column` for all three) | Kept |
| `line` of the shipping flow's name and template text | The Flow cell and the open row | Kept |
| `line` of other flows' names | Nothing | Could go |
| `line` and `tone` of the flow and field lists | Nothing. **`line` is a second copy of the whole list** | Could go |
| `tone` of flow names and template text | Their text, the Flow problems chip and the row colour | Kept |
| `checked` | The image check's time | Kept |
| `by`, `at` | Hover texts, "Checked" and "Tested" texts, History's "Now". Ready also uses `by` | Kept |
| `ts` of Botcake `page_id`, `token`, `flow.shipping`, `field.message` and `test_ok` | Ready and "Needs a test send" | Kept |
| `ts` of every other key | Nothing | Could go |
| `secret: true` | Editing keeps a secret hidden. A poll uses it for a new column | Kept |
| `secret: false` | The same as no `secret`, for this script | Could go |
| `id` | Nothing | Could go |

**Rows, row info and the rest**

| Part | Use | Decision |
|---|---|---|
| `rows` and their order | Every page's row, also with only chatbot settings. Sync all uses the order. The page sorts the rows itself | Kept |
| `key`, `name` | Lookups, requests, sort, the `?q=` link and **search, which only uses the page name** | Kept |
| `info.orders`, `last_send`, `botcake` | Sort, counts, colours and chips; Ready; buttons and Test all | Kept |
| `info.last_sync`: `dates`, `failed`, `at`, `status`, `stop_reason`, `kind`, `new`, `updated`, `matched`, `ad_filled`, `error` | The Sync cell, hover text, open row, colour and chip | Kept |
| `info.next`: `kind`, `label`, `from` | The Sync plan, Sync cell and open row. Sync all uses `kind` | Kept |
| `columns`: `key`, `provider`, `name`, `label`, `secret`, `readonly`, `group`, `important` | Drawing cells, editing, saves, clear questions, History and `+ Column` | Kept |
| `now` | The start time for the first poll | Kept |
| `setup.names` | The setup form (Blade), and the script's guides | Kept |
| `setup.progress`: `status`, `total`, `done`, `x`, `failed`, `finished_at` | The Setup box | Kept |
| `setup.progress`: `by`, `queued_at`, `started_at` | Not the page. The server uses the two times for Check all | Could go, small |
| The latest `sync_all` run: `status`, `done`, `total`, `current`, `current_kind`, `current_batches`, `waiting`, `failed`, `skipped`, `remaining`, `totals`, `seconds`, `started_by`, `started_at`, `finished_at` | The panel and its buttons | Kept |
| `sync_all.history`: `started_at`, `started_by`, `status`, `done`, `total`, `failed`, `skipped`, `totals.new`, `totals.matched`, `totals.ad_filled`, `seconds` | The list of the last 10 runs | Kept |
| The rest of `sync_all`: `key` and `ok`; in its history, also `finished_at`, `remaining`, `current`, `waiting` and `totals.updated` | Nothing in the page script | Could go, small |
| `sync_lock`, `plan_summary`, `order_days` | Blade prints them from the PHP data. The script doesn't read them from the first JSON | Could go from the first JSON, small |

**By feature**

- **Search, filters, chips, summary, sort and Ready** don't use chatbot values. They use the page name, Botcake settings and row info. The setup, delivery and flow checks affect Ready or the chips. The image check is only display.
- **Editing and saving:** each save compares with the value in the page's data. From reading the code, the flow ID and field dropdowns use the saved lists. **Escape puts back that same value.**
- **History:** the page takes "Now" from its own data. `/history` returns only earlier values. **This page has no Restore or Undo button.**
- **`+ Page`** uses page keys and names. **`+ Column`** uses the list of columns, and can show any value already sent for that key.
- **Tests, Sync and setup** use names, `botcake`, `sync_all`, the plan and setup data. Their answers can also update cells.
- **Polls** use every changed cell's key and value, also chatbot ones. Except for flow names, template text and lists, a changed key without a column gets one when it has a value. **So a poll can show other pages' values that were already sent.** Polls also use `info`, `sync_lock`, `sync_all` and `now`.

**Server code and tests**

| Caller | Use |
|---|---|
| `index()` | All of `build()`, for Blade and the script |
| `grid()` without `since` | All of `build()` as JSON. I found no page or other app code here that asks for it. Other apps weren't checked |
| `grid()` with `since` | `changes()`. It returns changed cells from `cell()`, and changes to row info and Sync |
| Saves, token tests, image check and mark as tested | `cell()` |
| The History route | `history()`, which uses `cell()` for earlier values |
| `BotcakeSyncAll::plannedPages()` | Row order, `key` and `info.next.kind`. Inside `build()`, `next()` uses `key`, `info.botcake` and the `botcake.token_status` value |
| Tests that call `build()` | `PageSettingsCountsTest` (the old class only, as the standard), `AdGroupsTest`, `ChatblastReadyReadTest`, `ChatblastSetupCheckTest`, `BotcakeWindowReadTest`, `AnalystRtsTest` |
| Files that mention the grid route | `PageSettingsGridTest`, `PageGridOrdersTest`, `FlowNamesTest`, `FlowFieldDropdownTest`, `PageSettingsCountsTest`, `PageSettingsScreenTest`, `SyncAllTest`, `ChatblastSetupCheckTest`, `ChatblastAppTest`, `ForbeastPageTokenTest`, `GatewayPageValuesTest`, and `tests/perf/browser341.mjs` |
| `CopyValuesServerTest` | Also saves chatbot values through this page's routes |

## Evidence

Two scratch test files, not in the repository, ran one at a time with this repository's PHPUnit settings, Herd PHP 8.4.16 and SQLite in memory. `vendor` is a copy of `likha-wt343`'s (same `composer.lock`). The screen tests use the base's real server HTML and its whole page script, in Node with `tests/js/pages-screen.cjs`.

**`vendor/bin/phpunit -c phpunit.xml <scratch>/Probe348Test.php`: 4 tests, 42 assertions, all pass.**

| Test | Result |
|---|---|
| 1 | The prompt isn't in a closed row. In the open row it's in full, with who saved it and when. The editor holds the full text, and Escape sends nothing. History shows it in full, with a Clear button. The real save route changed the stored prompt |
| 2 | The table under "Why it stopped". A chatbot-only page has its row and shows its value |
| 3 | A poll for one page added a column for `chatbot.auto_switch`, then for `botcake.chat_block`. Each time, the other page's open row showed the value already sent. `+ Column` did the same, and showed only the last 4 characters of `forbeast.webhook_secret` |
| 4 | The page ran with and without every cell part marked "Could go", and `sync_lock`, `plan_summary` and `order_days`. **All 55 recorded results were the same.** They cover closed and open rows, each chip, "Now" in History for every History button, the flow and field dropdowns, and closing them with Escape. The data included a removed flow. **It didn't test saves, polls, real page layout, or the "Could go" parts of setup and Sync all.** Those rely on reading the code |

## Sizes

**`vendor/bin/phpunit -c phpunit.xml <scratch>/Size348Test.php --filter "test_incepxion_size|test_likha_size"`: 2 tests, 16 assertions, both pass.** Then `--filter test_steps` (1 test, 1 assertion) and `--filter test_split` for each extra list size (5 runs, each 1 test with 3 assertions). All pass. MB = 1,000,000 bytes.

Each page has 76 settings: 63 chatbot (3 long prompts, 20 sequences and others) and 13 Botcake. In the two main data sets, each page's dropdown lists have 12 flows and 12 fields, made by the app's own code. I adjusted text lengths and repeated phrases to get close to the live sizes: 20.1 MB for 303 rows (live 19.8 MB) and 7.7 MB for 106 rows (live 7.5 MB). The live compressed sizes (4.6 and 1.4 MB) are between these gzip 1 and gzip 6 results. **But the mix of data is made up, and matching those sizes doesn't show the live mix.** Pages with many Sync all runs or other large settings weren't tested.

| Version | Incepxion size: raw / gzip 1 / gzip 6 | Likha size: raw / gzip 1 / gzip 6 |
|---|---|---|
| Base HTML | 20.091 / 5.069 / 3.976 MB | 7.661 / 1.641 / 1.222 MB |
| Base JSON | 19.988 / 5.035 / 3.949 MB | 7.558 / 1.607 / 1.194 MB |
| **JSON without the measured "Could go" parts** | 17.794 / 4.692 / 3.617 MB (**-11.0% / -6.8% / -8.4%**) | 6.796 / 1.485 / 1.080 MB (**-10.1% / -7.6% / -9.5%**) |
| Not allowed: the same, and no chatbot cells | 1.883 / 0.260 / 0.211 MB (-90.6% / -94.8% / -94.7%) | 0.669 / 0.091 / 0.074 MB (-91.2% / -94.3% / -93.8%) |
| All the data, with letters, emoji and `/` sent without escapes | 19.471 / 4.983 / 3.909 MB (-2.6% / -1.0% / -1.0%) | 7.360 / 1.588 / 1.180 MB (-2.6% / -1.2% / -1.2%) |

**Nothing was built, so there's no head version.** Rows 3 to 5 were made from the base's grid data in the scratch test, so there are no HTML sizes for them. "Measured" means the cell parts, `sync_lock`, `plan_summary` and `order_days`. The small "Could go" parts of setup and Sync all weren't taken out.

**Longer dropdown lists.** I lowered the amount of chatbot text so the total stayed near the live size. HTML sizes are raw. "Saved" is for the same measured parts:

| Data (flows + fields per page) | HTML | Chatbot cells / unread list copy, as part of the raw JSON | Saved: raw / gzip 1 / gzip 6 |
|---|---|---|---|
| 106 rows, 60 + 40 | 7.607 MB | 53.4% / 19.9% | 25.3% / 12.4% / 19.0% |
| 106 rows, 90 + 60 | 7.602 MB | 33.5% / 29.8% | 35.2% / 14.3% / 17.2% |
| **106 rows, 115 + 80, very little chatbot text** | 7.362 MB | 12.8% / 40.1% | **45.7% / 20.0% / 19.1%** |
| 303 rows, 60 + 40 | 21.195 MB | 52.7% / 20.2% | 25.8% / 11.3% / 15.9% |
| 303 rows, 110 + 75, very little chatbot text | 19.977 MB | 13.4% / 39.7% | 45.6% / 19.9% / 19.2% |

**These results don't show which mix is live.** Uncompressed, the extreme mixes are 8 to 10 times larger than compressed, while the live pages are only 4.3 and 5.4 times larger. So they don't look like live data, but that isn't proof. At 5.2 to 6.2 times, the 60 + 40 mix for 106 rows could fit Likha. A read-only check of the live sizes would tell.

**What the base JSON is made of** (the main data sets, raw; braces and some commas aren't counted):

| Part | Incepxion size | Likha size | Could go? |
|---|---|---|---|
| Chatbot `value` | 14.719 MB (73.6%) | 5.710 MB (75.6%) | No |
| Chatbot key names, `by`, `at` | 1.134 MB (5.7%) | 0.397 MB (5.3%) | No |
| Chatbot `ts`, `secret`, `id` | 1.003 MB (5.0%) | 0.346 MB (4.6%) | Yes |
| Botcake `value` | 1.334 MB (6.7%) | 0.467 MB (6.2%) | No |
| Botcake `line`, `tone` | 1.209 MB (6.0%) | 0.423 MB (5.6%) | Partly: the unread parts |
| Botcake key names, `by`, `at` | 0.243 MB (1.2%) | 0.084 MB (1.1%) | No |
| Botcake `ts`, `secret`, `id` | 0.205 MB (1.0%) | 0.071 MB (0.9%) | Partly: not the 5 `ts` that Ready uses, or `secret: true` |
| Columns | 0.013 MB | 0.013 MB | No |
| `info.next` | 0.015 MB | 0.005 MB | No |
| Row keys and names | 0.011 MB | 0.004 MB | No |
| The remaining parts together | 0.004 MB | 0.002 MB | Partly |

## Server times

**These aren't live times.** Everything ran in one PHP process with SQLite, while other work ran on this computer. Each value comes from 6 runs after an uncounted one. Base and smaller JSON encoding took turns going first. Each row is the average, then the max. Request times were measured separately from their parts, so they can be lower than `build()` plus the view.

| Step | Incepxion size | Likha size |
|---|---|---|
| `build()` | 1,723 ms / 2,169 ms | 637 ms / 819 ms |
| Its queries together | 173 ms / 304 ms | 77 ms / 137 ms |
| Base JSON | 74 ms / 97 ms | 17 ms / 20 ms |
| JSON without the measured "Could go" parts | 66 ms / 80 ms | 18 ms / 22 ms |
| Taking those parts out | 9 ms / 13 ms | 4 ms / 5 ms |
| Blade page, with the JSON | 159 ms / 187 ms | 49 ms / 57 ms |
| The whole page request | 1,766 ms / 2,038 ms | 652 ms / 721 ms |

So taking those parts out didn't save server time in this test.

**The steps of `build()` at Incepxion's size** (each step called by itself; the sort, the rows' `info`, and the setup and Sync panels weren't timed):

| Step | Average / max |
|---|---|
| **Making the cells and rows** | **1,136 ms / 1,280 ms** |
| A separate timing of just the two date texts (`at` and `ts`) | 483 ms / 506 ms |
| Columns | 164 ms / 180 ms |
| Reading the active settings | 123 ms / 148 ms |
| User names | 64 ms / 72 ms |
| Ready | 47 ms / 49 ms |
| Splitting off `_all` | 38 ms / 43 ms |
| Finding image checks | 35 ms / 43 ms |
| Last sync, order counts (cached) and next sync | 0 to 1 ms each / at most 2 ms |

In this run, the active settings query averaged 40.7 ms (max 43.2 ms), and the Ready settings query 2.8 ms (max 4.1 ms). The other four listed queries averaged up to 0.2 ms (max 0.4 ms). Only the 6 queries with the most total time were listed. There were no sync runs or messages, so this doesn't measure the live `lastSends()`, sync or order queries. The spec has the live page times, and spec 341's result has larger local MySQL timings. Build, encoding and query times weren't split by data field.

## What's still large, and suggested next steps (none started)

**The whole page is still large.** On Likha's connection, 1.4 MB in 99 s is about 14 KB/s, the same speed as the plain file. If time follows compressed size, the measured parts (7% to 20% of the JSON) could save about 7 to 20 s of those 99 s. That's an estimate, not a test.

1. **First, check the live split (read-only):** the total and longest value lengths of active settings, for chatbot, the dropdown lists and the rest. Limit the rows and the time. Estimate the JSON size from the same data too, because quotes and emoji take more space there. This shows if removing the lists' unread copy is worth its own small spec, and how much option 2 could save.
2. **Main option: load one page's chatbot values when its row opens. The owner must approve it, because it needs a new or extended route and a separate request.** In the two main data sets, the first JSON would be about 91% smaller (this includes the safe parts). At Likha's size, the first HTML could be about 0.10 to 0.13 MB compressed. That's about 7 to 10 s at 12 to 14 KB/s. Each opened row would load roughly 58 KB (10 to 13 KB compressed, about 1 s). **These are estimates from one made-up mix. Long dropdown lists would stay in the first HTML and reduce the saving.** Risks its spec must cover:
   - **Editing, Clear and History must never use a missing, cut or old value.** They must wait until that page's values arrive. An error must never look like `+ set`.
   - Polls, saves and Clear can be newer than an answer that arrives late. The newest change must win, including a Clear and a poll that arrives before the page's values.
   - Columns added by a poll or `+ Column`, several open rows, `?q=`, loading, errors, Retry, sign-in and request limits all need tests.
   - The page's access check must still apply, and secrets must stay hidden. Only the opened page's values may be sent.
   - **During a release or when going back, an old page must never get data without the values.** It could show `+ set`, and new text could replace a real prompt. So the old view must always get the full data. One way is for the new view to leave out the values, with the new route and PHP loaded first. Test every mix of old and new files, and tabs that are already open.
3. **Another option for the owner: stop showing chatbot settings here,** and link to `/chatbot/pages`. This is simpler but removes things staff can do here. I didn't check if every setting can be changed there.
4. **Check server compression.** On the main data sets, gzip 6 made the HTML 22% to 26% smaller than gzip 1. Brotli 5 made it 20% to 21% smaller than gzip 6. This wouldn't change page code or staff data, but adds server work. The live settings and Brotli support weren't checked. Use the same settings on both sites.
5. **A separate server fix, if live timings show the same cost:** the date conversion in `cell()` runs twice. This wouldn't make the download smaller.

## Not done, and what's not verified

- **S-348.2 to S-348.6 weren't built.** S-348.7 has only the base measurements and calculated JSON sizes. So there are no comparison tests, tests that fail on the base first, head timings or deliberate breaks.
- **The related tests, full suite and browser check weren't run,** because there's no product change to test. How long the page takes to open in a browser also wasn't checked.
- Not checked: live sites, databases and settings sizes; live compression; MySQL or PHP-FPM; other apps that use the JSON route; and the list of tests above (I found them by search, and didn't run them).
- **Mistakes, all fixed before the recorded results:** Probe 2 first read the request wrongly. The scratch size scripts had inherited method names and missing backslashes, so they didn't run. One data set compressed too little. **My first sizes also left out the lists' second copy and the fields list, and gave the saving as only 5% to 6%.** I found this when I checked the field list, before anything was committed. I added both, repeated the screen, size and timing runs, and added the other list sizes. The old numbers aren't used here.

## Differences from the spec

- Nothing was built, so there's no head version, and "Done when" wasn't met. This follows the stop points.
- Server times weren't split by data field. I timed the whole JSON, and most steps of `build()`.

## Release and going back

There's nothing to release. Only documents were added, so open tabs don't change. If this commit is merged and has to come out, reverting it only removes the documents.

# Amendment 1

The sections above are the record of the first step, when the work stopped. The owner then approved loading a page's chatbot values when its row opens, for the build and tests only, not a release. **Where this section differs, it replaces the text above.**

## Plan (before any code)

### The first data

- **Left out:** the `value` of every `chatbot.*` cell. The field list shows that nothing reads these values before a row is open. This includes `chatbot.auto_switch`, which can get a column later.
- **Kept in each of those cells:** its key, `by`, `at`, `secret`, and the mark `unloaded: true`. It has no `value`, so its text can't be mistaken for blank. `id` and `ts` go, because nothing reads them for these keys. **No entry for a key still means the page has no such setting,** as today.
- **Also left out:** `line` and `tone` of the two dropdown lists (their unread copy). Nothing else changes.
- **A page keeps its full values if its own name can't find it again.** Laravel trims request text. A name with an invisible character or a non-breaking space at its start or end could then point to another page or to none. The check is `pageKey()` of the trimmed name against the row's key.

### The request

- `GET /chatblast/page-settings/values?page_name=…` is in the page's own route group and has the same `checkAccess()`. The limit is 120 a minute per user, with its own counter.
- **The page is found with the grid's own rule, `pageKey()`, in PHP.** The database only picks the names to check. Then every row's name is checked again with `pageKey()`, because MySQL treats more names as equal than the grid does (for example, with and without accents). The same settings are excluded as in the grid (`_all`, analyst, ad groups). If one key has two active rows, the newest is used, as in the grid.
- **Answer:** `{"page": key, "cells": {key: cell}}`, with only this page's `chatbot.*` cells, made by the same `cell()`. Secrets show only their last 4 characters. A grid page without chatbot cells gets no cells. A page that isn't in the grid gets a 404 with a clear message, and a missing or wrong `page_name` gets a 422.

### The not-loaded state

- **How the script knows:** a cell isn't loaded if it has the mark **or** if its `value` isn't text. A normal cell always has a text value, so a cell whose mark got lost still isn't treated as blank.
- **What staff see:** each such cell shows `loading…`, then its value or `couldn't load`. A line under "Other keys" says the same, gives the reason, and has **one Retry for the whole page**, because one answer fills all its cells. History's "Now" also shows the state, with no Clear button. It updates when the value arrives.
- **Asked for when an open row is drawn,** so ▸, `?q=` and redraws all work the same. A page has only one request at a time. Closing and reopening a row doesn't send another. After a failure, only Retry or reopening the row asks again. A request fails after 60 s, and a later answer to it is ignored.
- **`+ Column` and columns from polls** are only drawn in open rows. Their cells were asked for when that row opened, also if they had no column then. Closed rows need no values. **So no extra request is needed.** A key that a page has never had still shows `+ set`, because it really is blank.

**The guards against a save.** (Corrected after the independent check. The plan wrongly said that each one works by itself, and listed the two History guards as one.)

| Guard | What it stops | By itself |
|---|---|---|
| 1. `startEdit()` | Opening an editor by click, Enter or F2. This also stops pasting, because pasting needs an editor | **Fails if the cell changes after its editor opens** |
| 2. `save()` | A save (also autosave and leaving a cell) if the cell isn't loaded now, **or wasn't loaded when its editor opened** | **Blocks edits, but not Clear** |
| 3. History, drawing it | Showing Clear for a cell that isn't loaded | **Blocks neither edits nor Clear** |
| 4. `sendCell()` | **It makes the page's only save requests, for edits and Clear.** It checks the cell again, now and as it was at the start, and refuses before any request | **Blocks every path** |
| 5. History, the click | A click on Clear, if the cell isn't loaded now, or wasn't when Clear was shown | **Blocks Clear, but not edits** |

**The independent check tried all 32 on/off combinations. A save gets through only if guards 1, 2 and 4 are all removed (edit), or 3, 4 and 5 are all removed (Clear).** So with any one guard of a group left, the combinations it tried sent no save on that path. But that doesn't mean guards 1 and 3 are enough by themselves. From reading the code, guard 1 only checks when an editor opens, and guard 3 only when History is drawn. Neither checks again when a save is sent.

Guards 2 and 4 check how the cell was at the start. Otherwise, an answer that arrives while an editor is wrongly open would make its text look safe to save.

### Newest change wins

- **An answer fills a cell only if the exact "not loaded" object that was asked for is still there.** A save, clear or poll replaces or removes that object. So a late answer can't replace a newer value, bring back a cleared one, or fill another cell. It never makes a cell blank: only a save, Clear or poll can. If a key is missing from the answer, its cell stays not loaded. If it was cleared, the next poll says so.
- **A poll sends the new value, as it does today.** This is safer than "marked as changed", because the cell gets its newest value at once, without another request that could fail or arrive late. **The poll's answer also stays exactly as it is now,** so old and new pages can both use it.
- **New case: a poll that started before a load's answer can arrive after it.** It may have an older value, or say the key was cleared before someone set it again. So each change to a chatbot cell gets a number. If it's higher than the number when the poll started, the poll's change is skipped. **That poll's end time isn't saved,** so the next poll asks for the same period again. This way nothing is lost, even if the skipped change was really newer. The same rule covers saves, clears and overlapping polls for these keys.
- **An answer only changes the texts of the cells it fills, and this status line.** It doesn't redraw the table. An open editor, focus, search, filters and the other cells aren't touched. If `⋯` has the focus, it stays in place. Retry stays if it has the focus.
- **Not changed:** what the server does with saves and History, and how the page handles its own late save answer after another person's change. That works as it does today.

### Old and new files

**Only the new view makes the smaller data, and only if all of these are there:** `PageSettingsGrid::first()` and `values()`, the controller's `values()`, and the route. If anything is missing, it uses the full data, as today. `build()`, `changes()`, `index()` and `/grid` don't change, so:

| Case | What happens |
|---|---|
| Old view, with any mix of the others | Full data, as today |
| New view, with any other file old | Full data, as today. The page never asks for values |
| New view, with all the others new | Smaller data |
| A tab with the smaller data, and the server goes back | Opening a row shows `couldn't load`. Nothing that isn't loaded can be saved. Values already loaded work as before, and polls are the same |
| A tab from before the release | It has every value, and polls, saves and History are the same |

The 16 mixes of the 4 files, and tabs that stay open across a release or a way back, will be tested with the real script.

### Tests and order

1. Tests first. They use the old grid class and a copy of the old page as the standard. That copy is checked against the base commit.
2. The code, then each deliberate break in a copy, the related tests one file at a time, the 16 mixes, the sizes and times, and a local Chrome check if allowed.

**Stop points:** any save over a value that isn't loaded, any server change to how values are saved, or anything staff would lose.

## What was built

**Status: built and tested on the branch. Nothing was pushed, released or run on a live site.** The plan above was followed, with one addition from the Chrome check (below).

| File | Change |
|---|---|
| `app/Services/PageSettingsGrid.php` | `first()` makes the smaller first data. `values()` reads one page's chatbot cells. `build()`, `changes()`, `history()` and `cell()` are unchanged |
| `app/Http/Controllers/PageSettingController.php` | `values()`: access, then the page name, then the answer. Nothing else changed, including how values are saved |
| `routes/web.php` | One route: `GET values`, at most 120 requests a minute per user |
| `resources/views/page_settings/index.blade.php` | Chooses the smaller data only if everything it needs is there. Also loading, failure and Retry, the 5 save guards, and the newest-change rules |
| `PageSettingsValuesCase`, `PageSettingsValuesTest`, `PageSettingsValuesScreenTest`, `fixtures/348-old-page.blade.php` | New tests. The fixture is a copy of the base page, and a test compares its git hash (`3cc75c95`) |
| `tests/perf/browser348.mjs`, `serve348.php`, `Seed348Test.php` | The local Chrome check. It isn't part of the test suites, and it deletes nothing |

**Added after the Chrome check:** if a row on the screen got its values while someone typed below it, it grew by thousands of pixels and pushed their input off the screen. Now, if what has the focus is on the screen, the table scrolls so it stays in the same place. Node couldn't show this, because it has no layout.

## A risk for live prompts today, not caused by this work

**On the old page as well as the new one, opening a multi-line value and pressing Enter without changing anything saves it without its line breaks.** In Chrome, the old page removed all 32 line breaks from a made-up prompt, and the new page removed all 34 from another one. The rest of each text stayed the same. Each page sent one save.

- **Why:** the editor is a one-line `<input>`. The browser removes line breaks from its text, so the page thinks the text was changed. From reading the code, leaving the cell does the same. Escape saves nothing.
- **I didn't change it,** because it changes what a save does today and isn't in this spec. The same thing can affect any setting with several lines on this page. Live values that this has already changed weren't checked. Earlier values should still be in History.
- **Suggested next, as its own spec:** use a multi-line editor for these values, and never save text that the person didn't change. Until then, staff should edit multi-line texts on `/chatbot/pages`. If one is opened here, they should press Escape.

## Evidence for each amendment item

| Item | Evidence |
|---|---|
| 1. First data | Server A1_1: the old class is the standard. The first data is the same except for the 27 left-out values, the list copies, and those cells' `id` and `ts`. The other two chatbot cells are kept, because a request can't carry their pages' names. A1_2: none of the checked left-out texts is in the page |
| 2. The request | Server A2_1 to A2_8 and A7_1: every page with several spellings, current values, 404 and 422, secrets, similar names, the number of queries, six roles, a blocked address, signed out, and the 120 limit |
| 3. Not loaded | Screen A3_1 to A3_9, and Chrome. **A3_5 removes the editor guard, alone or together with either of the other guards for edits, and tries 32 cases each time. In some, the value arrives while the editor is wrongly open. Nothing is ever sent.** A3_6 does the same for Clear. With all the guards for that path removed, both tests do see saves, so they can notice one. A3_9: the script has only one place that sends a cell save, and it's in `sendCell()` |
| 4. Newest wins | Screen A4_1 to A4_7: saves, clears, polls, polls that overlap, rows opened again, several rows, missing keys, focus, typing, scroll and filters. Chrome checks typing and scroll with a real layout |
| 5. Same results | Screen A5_1 runs the old and new page with the same steps and compares table HTML, hover texts, requests, saves, notices and History: 4 addresses, more than 100 steps for 3 of them. The fourth (`?q=wala`) has only 3 steps. Each opened row gets its real answer. A5_2 covers `+ Column` and columns from polls, and A5_3 covers `?q=`. A7_3 sends the edited full prompt to the real save route. **Chrome also compares the visible text, hover text, position and size of every part of the table, closed and with open rows** |
| 6. Old and new files | Server A6_1 to A6_3, screen A6_4, and the 16 mixes below |
| 7. Tests and numbers | 47 new tests, the breaks, the related tests, Chrome, and the sizes and times below |

**Copying text** was checked as the same visible text in the same boxes. The clipboard itself wasn't tested. This page has no paste code, Restore or Undo. A paste needs an open editor, and one never opens for a cell that isn't loaded. A change that someone restores elsewhere arrives in a poll (A4_1).

**The choice for polls:** a poll gives the new value, for the reasons in the plan. **If the cell hadn't been loaded, it can be edited right away, because the poll gave its full value** (A4_5).

**Kept before a row is open:** nothing from chatbot cells is needed, so only pages that a request can't name keep all their values. **`+ Column` with chatbot keys:** the values are only shown in open rows, which have already asked for every chatbot cell. Nothing more needs to be loaded, and a left-out value never shows as `+ set`.

## Old and new files (16 mixes)

"Old" is `2478e99f` and "new" is this branch. Each mix ran in the copy, with its own server code and the real script. The script got that mix's real poll and, when there was one, its real values answer. If there was no values answer, it got a test error with the same status. It then opened a row, opened History, got the poll and tried to save an edit. I also ran tabs that had been opened on all-old and all-new files. **All 16 pass, also on the final code (`295b80dd`). The page, the full grid, the poll and Sync all always answered 200. In every case, either the whole new text was saved or nothing was.** Saving to the server wasn't tested here; the script sent its save request.

| View | Controller, grid and routes | This page | The values request | An old tab | A new tab |
|---|---|---|---|---|---|
| Old | All old, or any mix that isn't all new (7) | Every value at once | 404 without the new route; 500 with it | Every value at once | `couldn't load`; can't save that value |
| Old | All new (1) | Every value at once | 200 | Every value at once | Loads, then the full value |
| New | All old, or any mix that isn't all new (7) | Every value at once | 404 without the new route; 500 with it | Every value at once | `couldn't load`; can't save that value |
| New | All new (1) | Loads, then the full value | 200 | Every value at once | Loads, then the full value |

- **The page itself never gives a 500.** In 6 mixes the new route is there, but the controller or grid is old, so a direct **values** request gets 500. The page never sends that request in those mixes; only a new tab that was already open can. It then shows `couldn't load`, and nothing can be saved.
- **Going back:** the rows with a new tab and old files show what a new tab does after going back. Values that were already loaded still work. Saving one is still an ordinary save.
- **An old tab during the release,** or a new tab after going back, isn't changed by the poll: polls are exactly the same (A6_1). The mixes test both.
- **"A missing new route"** is also in server A6_3, which removes the real route.
- **Not tested:** OPcache, compiled-view or route cache in these mixes. If a server has a cached route but an old controller, it should be the same as the "new routes, old controller" mixes.

## Breaks

**62 different rules were broken, one at a time in a copy, and every break was caught.** Each was a real test failure, not a change that couldn't be made. The first 59 ran on `b014f06e`. After the scroll fix, I repeated the 8 for the changed lines and added 2 new ones, on `14f0857c`. All 10 were caught. On `295b80dd`, I repeated the break of the line that had moved and added one for the only place that sends a save. Both were caught. The other breaks weren't run again, because their lines didn't change.

| Group | Breaks |
|---|---|
| First data (6) | No "not loaded" mark, **shortened values**, blank values, no name of who changed it, a wrong secret mark, names that a request can't carry left out too |
| Access, names, limits (13) | **Access removed, the wrong page's values (2 ways)**, only one spelling, other settings sent, `_all`, pages with only ad group or analyst settings, inactive values, the older duplicate, an unknown page as an empty page, no limit, a shared limit, and the page asking without its route |
| Old pages (3) | **The smaller data sent to an old page** by the controller, the grid route or polls |
| Secrets (2) | **A secret sent** by the new request, and by every cell |
| Guards (9) | **Each of the 5 save guards removed**, a second place that sends saves, guards 2 and 4 without the check of how the cell was at the start, and a lost mark counted as loaded |
| What's shown (7) | **`+ set` for a cell that isn't loaded (2 ways)**, a failure that still says loading, no Retry, Retry lost while focused, History not updated, and `?q=` that doesn't load |
| Newest change (22) | **A late answer wins**, a cleared value comes back, an answer after the limit, no limit, a missing key as blank, another page's answer, a cell with no text, an older poll wins, a skipped change is lost, 4 ways to lose a change's number, two requests for one page, asking again by itself, not asking after reopening, the whole table redrawn, focus lost, an open editor reset, the focused input moved, scrolling to something off the screen, and Retry left after a poll |

## Tests

| Run | Result |
|---|---|
| Before the code (`0aeeaa79`, with the new tests) | **Server: 13 of 15 failed. Screen: 25 of 28 failed.** The 5 that passed must stay the same: the full data, what the old page gets, the old-page comparison, a page that can't be requested, and an old tab. On the base, the comparison ran the old page against itself, so its steps worked. The 3 later screen tests (the two controls and A4_7) weren't run on the base. A4_7's two breaks fail without its scroll fix. A3_9 was added after the last breaks; its own break (a second save line) was run by itself |
| Now | **`PageSettingsValuesTest`: 15 tests, 648 assertions. `PageSettingsValuesScreenTest`: 32 tests, 522 assertions. All 47 pass** on `295b80dd`, the last code commit |
| Related: every PageSettings and Botcake test, and every test that uses this page, its grid or controller, or Sync all (a search on `page-settings`, `PageSettingsGrid`, `PageSettingController`, `page_settings.index` or `BotcakeSyncAll`) | **First run, on `14f0857c`: 70 files, 1,065 tests (the new files are included). 69 files passed, and one test failed because of my change.** `PageSettingsGridTest::test_S_054_10` expects two lines of the Clear code to stay together, and I had put a line between them. I moved my line up and didn't change the old test. All of it runs in one go, so it does the same thing. The file then passed. That test wasn't run on the base. **Final run, on `295b80dd`: all 25 PageSettings files pass (309 tests).** The 45 other files weren't run again after that line moved |
| The full suite | Left for after the review |

Every PHP run used Herd PHP 8.4.16 and SQLite in memory, one file at a time, except the copy's seed step and web server for Chrome. Chrome and the deliberate breaks overlapped once, when only its working checks were running, not its timings. Another worker's full suite was running on this PC at the same time.

## Sizes

The data is the same made-up data as in the first step: 76 settings a page (63 chatbot and 13 Botcake), and 12 flows and 12 fields in each page's lists. **The mix isn't the live one, so the live saving may differ.** MB = 1,000,000 bytes. "Base" is the old page with the full data. The test checks that each measured JSON is really the JSON in its page.

| Raw / gzip 1 / gzip 6 | Incepxion size (303 rows) | Likha size (106 rows) |
|---|---|---|
| HTML, base | 20.091 / 5.069 / 3.976 MB | 7.661 / 1.641 / 1.222 MB |
| **HTML, head** | **3.939 / 0.579 / 0.450 MB (-80.4% / -88.6% / -88.7%)** | **1.460 / 0.227 / 0.179 MB (-80.9% / -86.2% / -85.4%)** |
| JSON, base | 19.988 / 5.035 / 3.949 MB | 7.558 / 1.607 / 1.194 MB |
| **JSON, head** | **3.827 / 0.541 / 0.419 MB (-80.9% / -89.3% / -89.4%)** | **1.348 / 0.189 / 0.147 MB (-82.2% / -88.2% / -87.7%)** |
| One row's answer, average (max), 20 rows | 51.9 (58.8) / 15.5 (17.7) / 13.4 (15.1) KB | 58.0 (66.2) / 14.5 (16.5) / 12.1 (13.6) KB |

**This saves less than the 91% estimated in the first step.** That estimate left out the chatbot cells completely and removed more unused parts. Each left-out cell has to keep its key, who changed it, when, its secret mark and its "not loaded" mark. In the other cells, only the unread copies of the lists are left out.

**What's left in the head JSON** (Incepxion / Likha size): the chatbot cells without their values, 46.6% / 46.3%; the dropdown lists, 28.7% / 28.5%; the other Botcake cells, 22.8% / 22.7%; columns, 0.3% / 0.9%; and everything else, 1.5% / 1.5%.

**Longer dropdown lists save less,** because the lists are still sent once:

| Data (flows + fields a page) | HTML, base → head | Saved: raw / gzip 1 / gzip 6 |
|---|---|---|
| 106 rows, 60 + 40 | 7.607 → 2.594 MB | 65.9% / 72.9% / 74.1% |
| 303 rows, 60 + 40 | 21.195 → 7.180 MB | 66.1% / 76.5% / 77.9% |
| 106 rows, 115 + 80, very little chatbot text | 7.362 → 4.013 MB | 45.5% / 28.6% / 28.5% |

**Likha's slow connection (an estimate, not a test):** at 12 to 14 KB/s, 0.18 to 0.23 MB would take about 13 to 19 s instead of 99 s, and opening a row about 1 s. This uses the main made-up data set, and assumes that the time follows the compressed size. With long lists, it would take longer.

## Server times

Everything ran in one PHP process with SQLite in memory, so **these aren't live times.** There were 6 runs after an uncounted one. Base and head took turns going first. Each value is the average, then the max. Request and step times were measured separately.

| Step | Incepxion size: base | Incepxion size: head | Likha size: base | Likha size: head |
|---|---|---|---|---|
| `build()` (the same code) | 5,258 / 5,321 ms | 5,235 / 5,414 ms | 1,808 / 1,826 ms | 1,810 / 1,866 ms |
| Taking the values out (`first()`) | – | 22.4 / 25.4 ms | – | 7.9 / 12.4 ms |
| JSON | 121 / 144 ms | 27.7 / 33.9 ms | 32.8 / 37.6 ms | 7.2 / 9.7 ms |
| Blade view (with its JSON; in the head, also `first()`) | 225 / 293 ms | 93 / 113 ms | 86 / 106 ms | 36 / 41 ms |
| The whole page request | 5,476 / 5,623 ms | 5,265 / 5,372 ms | 1,892 / 1,951 ms | 1,837 / 1,882 ms |

**One row's request in PHP (20 rows):** average 23.3 ms, max 25.4 ms at Incepxion's size; average 20.3 ms, max 21.9 ms at Likha's. All its queries together averaged 3.2 ms (max 3.5 ms) and 1.6 ms (max 1.8 ms).

- **The server still builds all the data for the page,** so it's only a little faster. What's smaller is the HTML, and how long it takes to send and read.
- **`build()` took about 3 times as long as in the first step, on the base too.** I timed it in separate processes at Likha's size, taking turns between the base's grid class and this branch's. The base averaged 1,807, 1,782 and 1,765 ms (max 1,853, 1,824 and 1,821 ms). This branch averaged 1,786, 1,281 and 1,793 ms (max 1,806, 1,822 and 1,825 ms). **This doesn't show any slowdown from the change.** The computer was slower during this run, and I don't know why. Another full suite was running. So don't compare times from different runs.
- The first Likha-size timing overlapped with other measurements of mine, so I didn't use it. The numbers here are from a run without any other work of mine.
- Times weren't split by data field. The first step has the times of `build()`'s steps. The other queries on the page's first load are the same as the base's, and weren't measured again on MySQL.

## Chrome

I ran `browser348.mjs` in the installed headless Chrome, with a throwaway SQLite file, made-up pages, no sign-in, and its own web server. Tailwind's CDN was the only outside host requested, and the script answered that itself with the stand-in styles of `browser341.mjs`. So the layout check compares the two pages, not the real look.

**Likha's size (106 rows): all 24 checks pass. Incepxion's size (303 rows; only the timings and layout): all 5 pass.** Both ran on `295b80dd`. The check that the web pages had no script errors ignores errors about the Tailwind and Alpine stand-ins, as `browser341.mjs` does.

| What was checked | Result |
|---|---|
| Layout, old page and new page | The same text, hover text, position and size for each of 1,697 parts with rows closed and 1,829 with two rows open (Incepxion size: 4,849 and 4,981). The scroll position was set to the top first. The table had the same height, with no new sideways scrolling |
| Loading | Opening a row sent one request. Every chatbot cell said `loading…`. A click, Enter, F2 and typing opened and saved nothing |
| Typing while a row loads | The same input, text and cursor, place on the screen and filter. **The row grew by 5,286 px, either on the screen above the input or above the screen. The input didn't move by more than 1 px** |
| Editing | The editor started with the full value of an image link, and saved the whole new text |
| A failure (HTTP 500) | `couldn't load` and one Retry. A click opened nothing. Retry worked with the keyboard and kept its focus. At 390 px, the failure and Retry were on the screen |

**Opening times on this computer, without compression or a slow connection.** The old and new pages took turns over 5 counted rounds, with 3 rows opened each time (average / max):

| | Likha size, old | Likha size, new | Incepxion size, old | Incepxion size, new |
|---|---|---|---|---|
| HTML, uncompressed | 7.611 MB | 1.430 MB | 20.081 MB | 3.854 MB |
| First byte | 1,594 / 1,651 ms | 1,465 / 1,549 ms | 4,140 / 4,317 ms | 4,062 / 4,193 ms |
| HTML complete | 1,686 / 1,735 ms | 1,481 / 1,564 ms | 4,335 / 4,542 ms | 4,112 / 4,255 ms |
| **Page ready** | 2,220 / 2,251 ms | **1,854 / 1,922 ms** | 5,636 / 5,815 ms | **5,046 / 5,187 ms** |
| Longest browser task | 322 / 332 ms | 161 / 167 ms | 844 / 893 ms | 419 / 442 ms |
| **From opening a row until its text shows** (15 rows) | 241 / 309 ms | **283 / 347 ms** | 631 / 789 ms | **723 / 820 ms** |
| The row's request alone (15 rows) | – | 100 / 173 ms; 58,366 bytes on average, 65,954 at most | – | 120 / 196 ms; 51,847 bytes on average, 57,691 at most |

- **On this computer, opening a row takes 42 to 92 ms longer on average,** and the whole page opens 366 to 590 ms sooner.
- **Opening a row was already slow, because the page redraws the whole table.** That isn't part of this spec.
- The HTML sizes differ slightly from the Sizes section, because the made-up pages aren't exactly the same (for example, they have different orders).
- `348-1` to `348-4` are screenshots with made-up data: loading, loaded while typing, failed, and failed at 390 px. At 390 px, the two columns of cells overlap. The old page already uses those two columns there, but that part wasn't compared with it at 390 px.

## Not changed, and the risks left for live prompts

1. **Line breaks are lost, today and after this change** (above). This is the biggest risk for prompts.
2. **A late save answer can replace a newer value on the screen, as it does today.** For example, a poll brings another person's newer value before the page gets its own older save answer. If the poll has moved on, the page can keep the older value until that setting changes again or the page is reloaded. An edit can then start from that older text. Loading doesn't add a new case of this, and the amendment keeps save answers as they are. It needs its own spec if it should change.
3. **Two people saving at once: the last one still wins,** as today. The server doesn't check which text an edit started from, and the stop point ruled out changing that.
4. **A row's value is only as new as its last answer or poll,** as today. Polls stop while a tab is hidden, or if its sign-in has ended.
5. **If a page can't be asked for, its full values are sent.** In the test, this was two names that start with an invisible character. I didn't check live names.
6. **Rows take longer to show chatbot values,** because the browser must ask for them. On Likha's slow connection, the wait could be a second or more. If a request fails, staff see `couldn't load` and can't edit those values until Retry works. **That's on purpose:** it stops them from changing a value the page hasn't loaded.
7. **MySQL wasn't run.** The new request uses two queries: page names in one `GROUP BY`, then that page's rows by name. I expect it to use the index that starts with `page_name`, but the live plan, time and name matching weren't checked. The grid's own name check runs again in PHP, so another page's values shouldn't be returned. If MySQL misses a spelling, its values should say `couldn't load`.

## Release and going back

Nothing is ready to release until it's reviewed and the owner approves the exact commit.

- **The view can go last:** `PageSettingsGrid` and the controller, then the routes, then the view. Any other order worked too in the 16 mixes. Rebuild the route cache if it's used, then clear the compiled views and reload PHP. There's no database, setting or worker change.
- **Check after the release:** the page opens, and a row's values load, also for a name with unusual spaces. Open History on one loaded value, but **don't press Clear. Also don't click a value that has several lines** (see the line break risk). Look at the new request's time, 404s, 429s and 500s, and the slow query log.
- **Going back:** put the view back first, then the other three files in any order. Rebuild or clear the same caches and reload PHP. No data needs to change. New tabs that are still open may show `couldn't load` for rows they hadn't opened. Ask staff to reload. Nothing that wasn't loaded can be saved. **Tabs from before the release keep all their values,** so they keep working.
- **What staff may notice:** for a moment, chatbot values in an open row say `loading…`, and they can't be opened or cleared until they load. Everything else works at once.
- **Incepxion:** The grid, controller and view are the same on the Incepxion candidate, `7a32ab69`, as on the base. The final report says if the final commit applies there cleanly.

## Differences from the amendment

- **"Retry" is one button per open row, next to "couldn't load",** not one for each of about 60 cells, because one answer fills them all. History shows "couldn't load", and Retry is in the row.
- **The page can still ask for the full data** when one of the new parts is missing, or when its name can't be requested. Amendment item 6 asks for the first case. I added the second so no page ends up with values that can't be loaded.
- **Polls skip an older answer only for chatbot cells.** Other cells work exactly as they do today.
- The Chrome run measured time without compression, so it doesn't show the slow connection.
- Some checks used Node instead of Chrome, as listed above. Chrome didn't test paste, History, or all 27 failures.

## After the independent check

The check found no way to save, clear, shorten or blank a value that isn't loaded, and no critical or major problem. It found three minor points. **Where this section differs from the sections above, it replaces them. The test counts and "the last code commit" above are from before these fixes.**

1. **An invalid UTF-8 page name gave a 500 on the new route.** `normPage()` gets null from its text search for such a name, but must return text. The controller's `values()` now refuses the name first, with the same 422 as a blank name. That's one condition on one line, and the only product change. `test_A2_9` has 16 names: 4 kinds of invalid bytes, each at the start, middle and end, and alone. **All 16 gave 500 before the fix, and now give 422.** `test_A2_10` (ordinary and accented names, emoji, other letters and a non-breaking space) passed before and after.
2. **Nothing failed if the view's checks for the new methods were removed.** `test_A6_5` loads the real class with one or more methods renamed, each time in its own process on SQLite in memory. It covers no `first()`, no `values()` in the grid, neither of them, and no `values()` in the controller. The page gives 200 with the full old data, no "not loaded" cells and an empty values address. With nothing missing, the same steps give the smaller data, so the test can see the difference. These passed as soon as they were added, because the view already had the checks. **The proof is this: I removed each check on its own, in a copy, and each removal made only its own test fail:**

| Check removed | What failed |
|---|---|
| The grid's `first()` | `test_A6_5` "the grid has no first()" |
| The grid's `values()` | `test_A6_5` "the grid has no values()" |
| The controller's `values()` | `test_A6_5` "the controller has no values()" |
| The route | `test_A6_3` |
| The UTF-8 check | All 16 names of `test_A2_9` |

   Without a break, all 37 tests in the file passed in the copy.
3. **This result wrongly said each guard works by itself.** The table in the plan now has the check's findings. Two test names said the same thing, so they're now `test_A3_5_no_edit_is_sent_while_guard_2_or_guard_4_is_left` and `test_A3_6_no_clear_is_sent_while_guard_4_or_guard_5_is_left`. Their steps didn't change. Story S-348.3.5 is corrected, and S-348.5.8 and S-348.6.4 are new.

**Separate finding, not fixed here:** `/chatblast/page-settings/history` and `/page-check` have the same older problem. With an invalid UTF-8 name, both gave a 500 in a scratch test. With an ordinary name, both gave 200. They need their own spec.

**Tests after these fixes, one file at a time:** all 25 PageSettings files pass (331 tests). That includes `PageSettingsValuesTest` (37 tests, 737 assertions) and `PageSettingsValuesScreenTest` (32 tests, 522 assertions). The full suites run on the release commits. Their results are in the final report, not here.

## Work mistakes and clean-up (amendment 1)


- **The guard tests first proved nothing for normal values:** with the first guard removed, the script crashed before it could reach the others. I gave a wrongly opened editor a safe start, then added runs with every guard removed. Those runs see saves, so the tests can notice one.
- **The first Chrome run found the scroll problem and four mistakes in my script.** The first line-break comparison used a value with no line breaks for the old page, so I ran it again with one that had them. One Chrome run repeated the old script, because a script edit had stopped.
- **The shell** refused one command that was too long, so I used the Write tool for that file. It also changed some backslashes or line breaks in my scratch scripts. I fixed each one before I used its result. One test used the CEO, who may use any address, for its address check. I changed it to another role.
- **No permission or safety check blocked any work.** The command-length refusal was a technical limit, not a safety check.
- **What stays in the scratch folder:** `c` (the copy with `vendor`, about 310 MB), the `chrome` folders, `oldview`, `snap`, `shots`, and the test scripts and logs. I didn't delete any folders. The Chrome script stopped its own web server and Chrome. The worktree's copied `vendor` is for the reviewer.
