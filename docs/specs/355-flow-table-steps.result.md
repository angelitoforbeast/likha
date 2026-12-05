# Result: spec 355, table steps in the flow builder (Get row, Insert row, Update row, Upsert)

**Status: built and tested on both bases. Nothing was pushed, merged, released or deployed, and no live server or real Google/API was used.**
**Date:** 2026-12-05
**Branch:** `feat/355-flow-table-steps` from `3b62b709`. Commits: `1af14cbc` (spec), `64969b6c` (feature and tests), `884b8496` (local Chrome check), `12ed93ae` (the 1 MB cut-off reason), `ad5fe501` (spec 328 fixture re-pin), `d0558f48` (this result, the stories in `qa/stories.md` Slice 355, the screenshots), then after the review (amendment 355-1) `faa9c1c0`, `72d12d1a` and the commit that adds the "After review" section.
**Incepxion:** local branch `test/incx-355` in `likha-wt355-incx`, from live `7e5d0058`: the same commits cherry-picked (not pushed).

## In short

- Four new steps: **Get row** (ports `found`, `not_found`, `failed`), **Insert row**, **Update row**, **Upsert** (ports `next`, `failed`). In `FlowGraph::TYPES`, the editor (buttons, cards, forms, summaries), the Test tab (notes) and the history (`table` event lines).
- A step picks a saved **source** by id. Three kinds: **Google Sheet** (a tab; row 1 = the column names; through `ChatbotSheet` and its service account), **our table** (one of this site's tables on the CEO's allowlist) and **API** (https link, method, key header, JSON body template, rows path and field mapping; "internal" = must use a trusted host; "lookup only" = Test may call it).
- **CEO screen** `/chatbot/table-steps` (link "Table steps" on Page settings, CEO only, 403 for everyone else): our tables and per column Read / Write (with the index mark), the sources, and the trusted internal API hosts.
- **No new table, no migration.** Everything is `page_settings` rows on the reserved page `_all`, provider `table_steps` (the GatewayFailover / Webhooks precedent): `table.<name>` = `{read, write}`, `api_hosts` = `[hosts]`, `s<id>.info` = the source, `s<id>.secret` = the encrypted API key. Each site has its own rows in its own database.
- **Seed** (the owner's first allowlist, as amended by 355-1), read only, until the CEO saves that table once: `macro_output` = waybill, STATUS, FULL NAME, ITEM; `from_jnts` = waybill_number, status, signingtime. Phone and address off; writing off. A table with no row, an empty or broken row, a column the table lacks, a key-like column (password, token, secret…) or a never-table (users, page_settings, sessions, jobs, cache, migrations…) allows nothing.
- **The engine holds no worker beyond the limits**: every call is synchronous inside the run, as the Sheet and Webhook steps already are, with 8 s per call (5 s to connect) and one retry on a Google 429. A source that fails 5 times in a row (outages only) is skipped for 60 s, so a burst of customers takes `failed` at once instead of each waiting 8 s. So the "stop and report" condition did not happen.

## Changed files

| File | Change |
|---|---|
| `app/Services/Chatbot/TableSettings.php` | New. The allowlist (seed, default deny, never-tables and key columns, index-led lookup columns), the trusted hosts, the table list of this site's own schema, the CEO's saves. |
| `app/Services/Chatbot/TableSources.php` | New. The sources (add, update with blank key = keep, remove key, delete wipes the key), checks per kind (sheet link, allowed table, https public link, placeholders only after the host, trusted host for internal, JSON body, field lines), `forEditor()` with names and columns only. |
| `app/Services/Chatbot/TableStep.php` | New. The four steps: allowlist and mapping at run, empty value rules, many-matches and match options, Test mode, once per run and node (a claim in the customer's run state, `__table_writes`; amendment 355-1), the 5-failure pause, events and notes. Also `saveProblem()` for the editor's save. |
| `app/Services/Chatbot/TableInternal.php` | New. Our table: bound values, `=` or escaped `LIKE … ESCAPE '!'`, only the needed columns, ≤101 rows by id, 15 s cap on MySQL (`max_execution_time` / `max_statement_time`), writes by id, Upsert in one transaction with the lookup locked, text cut to the column length, blank = NULL, timestamps filled. |
| `app/Services/Chatbot/TableSheet.php` | New. Sheet: ≤5,000 rows read as shown, exact header names, one-call writes (cells of one row, or one appended row), one retry on quota, share-email message, tab-not-found message. |
| `app/Services/Chatbot/TableApi.php` | New. API: link check again at the call (pinned IP, same host), no redirects, 1 MB cap (header, download progress, body), UTF-8 and JSON checks, single-pass templates (URL-encoded in the link, JSON values in the body), rows path, mapped fields, text-only values. |
| `app/Services/Chatbot/TableStepFailed.php` | New. The short reason (and whether it was an outage). |
| `app/Http/Controllers/ChatbotTableStepsController.php` | New. The CEO screen and its saves; the editor's columns call (`/chatbot/table-sources/{id}/columns`, editor access, names only). |
| `resources/views/chatbot/table-steps.blade.php`, `partials/table-source-form.blade.php` | New. The CEO screen. |
| `app/Services/Chatbot/FlowGraph.php` | The 4 types, their ports, `cleanConfig` (source id only, columns by name, options), `tableProblems()` (missing parts), the allowlist check in `clean()` (save, publish, restore), and Publish refusing missing parts. |
| `app/Services/Chatbot/FlowEngine.php` | The 4 types run `TableStep`. |
| `app/Services/Chatbot/ChatbotSheet.php` | New methods only: `rows()`, `setCells()`, `appendRow()`, `freshHeaders()` on a second client with the 8 s / 5 s limits. `append()`, `info()` and `headers()` (the Sheet step and its editor) are unchanged. |
| `app/Services/Chatbot/ChatbotEvents.php` | The `table` history line. |
| `app/Http/Controllers/ChatbotFlowController.php` | `graph()` gives `table_sources`; `saveGraph()` gives `missing` (still saves). |
| `resources/views/chatbot/editor.blade.php` | Buttons, labels, ports, card summaries (⚠ Source missing), defaults, the step form (`tableForm`), "Still missing: …" after a save. |
| `resources/views/chatbot/index.blade.php` | The CEO's "Table steps" link next to Webhooks. |
| `routes/web.php` | 7 routes (6 CEO, 1 editor), throttled. |
| `tests/Feature/Chatblast/TableSteps*.php` | New: harness + 5 files, 53 tests. |
| `tests/Feature/OrderEncode/FlowWebhookBuilderTest.php` | Re-pin only: its list of the older step types now also leaves out the 4 new types. |
| `tests/Feature/Chatblast/ConditionSetGraphTest.php` | Re-pin only: "every existing type is in the spec 328 fixture" leaves out the 4 new types. |
| `tests/perf/Seed355Test.php`, `tests/perf/browser355.mjs` | Local Chrome check (not in the suites). |
| `docs/specs/355-*.png` | Screenshots. |

The 354 worker's files (PageTransfers, GatewaySiteController, the Connections dialog) were not touched.

## Per story (every test in `tests/Feature/Chatblast/`)

- **S-355.1 Sources set up once** (`TableStepsSettingsTest`): `test_S_355_1_1_the_ceo_saves_a_source_of_each_kind_and_a_step_picks_it_by_name`, `test_S_355_1_2_everyone_but_the_ceo_gets_403`, `test_S_355_1_3_a_bad_local_private_or_metadata_link_is_refused` (http, localhost, 127.0.0.1, ::1, 10.x, 169.254.169.254, a host with any private address, user:pass, unresolvable; a host re-pointed inside is refused at the call with nothing sent; internal needs a trusted host), `test_S_355_1_4_a_missing_source_fails_the_step_and_the_editor_names_it_and_a_renamed_one_still_works`, P2 `test_S_355_1_5_long_and_non_ascii_names_work` (80 characters, Ñ/注文/✓).
- **S-355.2 Secrets never shown** (`TableStepsSettingsTest`): `test_S_355_2_1_the_key_is_masked_on_the_screen_in_the_editor_in_errors_logs_and_history` (also: the link never reaches the editor; a transport error holding the key is not logged), `test_S_355_2_2_a_blank_key_keeps_the_old_one_a_new_one_replaces_it_and_remove_clears_it`, `test_S_355_2_3_copying_a_flow_carries_the_source_id_only`.
- **S-355.3 Get row** (`TableStepsGetRowTest`): `test_S_355_3_1_…found_and_fills_the_chosen_fields` (sheet, table, API), `test_S_355_3_2_…not_found_and_leaves_the_fields_and_an_empty_value_reads_nothing` (no Google call, no HTTP call, no query), `test_S_355_3_3_many_matches_…` (newest default, oldest, error; "N matches"), `test_S_355_3_4_exact_matching_or_ignoring_case_and_extra_spaces`, `test_S_355_3_5_values_are_compared_and_kept_as_text` (09171234567 ≠ 9171234567, 1,200.50, 12/05/2026, 007), `test_S_355_3_6_a_renamed_column_or_tab_takes_failed`.
- **S-355.4 Insert row** (`TableStepsWriteTest`): `test_S_355_4_1_…`, `test_S_355_4_2_an_unshared_sheet_fails_with_the_share_email`, `test_S_355_4_3_formula_like_text_is_stored_as_text`, `test_S_355_4_4_a_retry_of_the_same_run_step_does_not_insert_twice`, P2 `test_S_355_4_5_quotes_newlines_emoji_and_long_text_and_two_inserts_at_once_give_two_rows`.
- **S-355.5 Update row** (`TableStepsWriteTest`): `test_S_355_5_1_update_changes_only_the_chosen_cells_of_the_one_winning_row` (one `C4` cell sent), `test_S_355_5_2_no_match_fails_and_an_empty_lookup_value_writes_nothing`, P2 `test_S_355_5_3_an_empty_set_value_is_skipped_by_default_or_clears_the_cell`, P2 `test_S_355_5_4_updates_of_different_columns_keep_their_own_columns`.
- **S-355.6 Upsert** (`TableStepsWriteTest`): `test_S_355_6_1_upsert_twice_with_a_new_key_inserts_then_updates_one_row` (run result inserted / updated, also the API's own answer), `test_S_355_6_2_a_failed_write_leaves_no_half_row`, `test_S_355_6_3_an_empty_key_fails_and_many_matches_update_one_row_and_insert_none`.
- **S-355.7 Source down** (`TableStepsSafetyTest`): `test_S_355_7_1_an_api_that_is_down_…` (9 cases: 500, refused, timeout, 429, over 1 MB, cut off at 1 MB while downloading, HTML, not UTF-8, redirect; the flow goes on by `failed`), `test_S_355_7_2_google_quota_is_tried_once_more_and_a_google_outage_takes_failed` (also over 5,000 rows, and the 8 s / 5 s constants), `test_S_355_7_3_a_failed_port_with_no_wire_ends_the_run_cleanly`, `test_S_355_7_4_a_burst_of_100_customers_on_a_down_source_does_not_hold_the_queue` (100 runs, 5 calls, all `failed`, called again after 61 s).
- **S-355.8 Allowlist on the server** (`TableStepsSettingsTest`): `test_S_355_8_1_the_seed_and_the_editor_offer_only_allowed_tables_and_columns`, `test_S_355_8_2_a_hand_crafted_save_for_anything_else_is_refused` (422 naming the column; also `FlowGraph::clean` itself), `test_S_355_8_3_a_column_taken_off_later_fails_on_run_and_read_only_columns_refuse_writes`, `test_S_355_8_4_default_deny`, `test_S_355_8_5_names_are_never_sql_text_and_lookup_values_are_bound` (bindings, `!` escaping of `%` and `_`, only the mapped columns are selected: P2).
- **S-355.9 Untrusted input** (`TableStepsSafetyTest`): `test_S_355_9_1_customer_text_and_api_replies_stay_plain_text`, `test_S_355_9_2_json_and_url_injection_is_escaped`, `test_S_355_9_3_lists_or_objects_where_text_is_expected_are_blank_and_long_values_are_cut`.
- **S-355.10 Test tab** (`TableStepsSafetyTest`): `test_S_355_10_1_the_test_tab_writes_nothing_and_get_row_reads_into_the_test_customer` (through `/chatbot/test/send`), `test_S_355_10_2_an_api_runs_in_test_only_when_it_is_lookup_only`.
- **S-355.11 Editor** (`TableStepsEditorTest`): `test_S_355_11_1_the_ports_appear_and_survive_save_and_reload`, `test_S_355_11_2_missing_parts_are_named_on_save_and_block_publish`, `test_S_355_11_3_the_sheet_and_webhook_steps_are_unchanged_and_saved_flows_need_no_migration`, `test_S_355_11_4_the_editor_and_the_settings_screen_carry_the_steps`, `test_S_355_11_5_the_history_lines`. Phone width (P2): the Chrome check below. The flow-save conflict rule is the existing one (the steps go through the same `saveGraph`); Asia/Manila: no new time is shown.

**TDD:** with the app, routes and views back at `3b62b709` (the new files removed), 51 of the 52 tests of the first commit fail (48 errors, 3 failures). The one that passes is `test_S_355_11_3`, which guards behaviour that must not change (like S-353.5). The later 1 MB case fails without `12ed93ae` (the reason was "did not answer").

## Tests

| Run (Herd PHP 8.4.16, in-memory SQLite, Google and HTTP faked) | Result |
|---|---|
| `--filter TableSteps tests/Feature/Chatblast` | OK (53 tests, 548 assertions) |
| Related files: `ChatbotSheetPickerTest`, `WebhookDestinationsTest`, `FlowWebhookBuilderTest` (incl. its `node --check` of the editor scripts), `FlowWebhookTest`, `ChatbotTestTabTest`, `PageSettingsLoadTest` | OK |
| The same TableSteps tests + `FlowWebhookBuilderTest`, `FlowWebhookTest`, `ChatbotSheetPickerTest`, `ChatbotTestTabTest` on Incepxion `7e5d0058` + the cherry-picks | OK (53 + 47 tests) |
| Full suite on `12ed93ae`, `-d memory_limit=-1`, no coverage, two processes: `tests/Feature/Chatblast`, then `tests/Unit` and every other `tests/Feature` entry | **8,437 tests, 245,090 assertions: 5 failures, 20 skipped.** Chatblast: 3,003 tests, 2 failures, 2 skipped. The rest: 5,434 tests, 3 failures, 18 skipped: the known base three (`ExampleTest`, `ItemTableFitScriptTest`, `SharedPagesBasePinTest` for `/owner/private`) |
| The 2 Chatblast failures | `ConditionSetGraphTest::test_S_328_2_5…`: its fixture check wants every type in `FlowGraph::TYPES` in the spec 328 fixture; the 4 new types are not "existing" types, so `ad5fe501` leaves them out (the same kind of re-pin as `FlowWebhookBuilderTest`). `BigBroadcastTest::test_S_167_1_5000_messages…` (4,563 of 5,000 handed to the pool "at once"): a timing test, not on any path this change touches; it passes alone on the branch (with `ConditionSetGraphTest`: 17 tests OK, 1 min 12 s). The suite ran while other workers' tests were on the machine. |

## Chrome check (screenshots)

`node tests/perf/browser355.mjs --work=<new folder> --shots=<folder>` (the spec 348/349 method): `Seed355Test` renders the pages on the tests' database with made-up sources; installed headless Chrome opens them with every answer served by the script, every host but 127.0.0.1 blocked, and Tailwind's CDN answered with browser341's stand-in styles (so the look is close, not exact: no `sm:` grids). **17 passed, 0 failed**: no key, link or sheet id in the editor's answers; the screen never shows the key; the tables and sources listed; each saved source shows only its own kind's fields; the seed reads no phone or address; no sideways scroll at 1366 and 390 px; the cards show the 4 steps with their ports; the Get row form offers only `waybill` to search by and no PHONE NUMBER; Insert row on a sheet lists row 1's names (the columns call); the Upsert form has the key column and the empty-value option; no script error.

- `355-1-settings.png`: the CEO screen (tables, sources, hosts), 1366 px.
- `355-2-settings-phone.png`: the same at 390 px.
- `355-3-get-row.png`: the Get row step form (our table).
- `355-4-upsert.png`: the Upsert step form.
- `355-5-get-row-phone.png`: the Get row form at 390 px.

The check found one real bug, fixed before the commit: a saved source showed every kind's fields, because the `hidden` attribute loses to a `grid` class. A saved source now renders only its own kind; the add form hides the other kinds with `style.display`.

## Parity with Incepxion (`7e5d0058`)

| File | Same on both bases? | On Incepxion |
|---|---|---|
| `ChatbotSheet.php`, `index.blade.php`, `routes/web.php` | yes | clean |
| `ChatbotFlowController.php`, `FlowEngine.php` | differ (Incepxion lacks the spec 315 encode wait and one order_* tooltip) | cherry-picked cleanly |
| `FlowGraph.php`, `ChatbotEvents.php`, `editor.blade.php` | differ (same reason) | conflicts only next to the encode-wait lines; resolved keeping Incepxion's lines and adding the spec 355 lines |
| All new files (8 PHP, 2 views, 6 tests, 2 perf files) | new | byte-identical |
| `FlowWebhookBuilderTest.php` | differs (encode wait) | same re-pin line |
| `ConditionSetGraphTest.php` | yes | clean; passes there (7 tests) |

Every line the spec 355 commits add is the same on both branches, except the editor's two lines that sit on Incepxion's own `ports()` / `PORT_LABEL` (no `timeout` there). Each site reads only its own database: the table list is the current schema's, and the settings are each site's own `page_settings` rows.

## How to set up a source (for staff)

1. Open **Chatbot → Page settings → Table steps** (CEO only).
2. **Our tables** (only for "our table" sources): pick a table under "Add a table", tick **Read** for what a step may look at and **Write** for what it may change, and press Save. A step can search only by a column marked **index**. Leave phone and address off unless needed.
3. **Add a source**: give it a name staff will recognise, pick the kind:
   - **Google Sheet**: paste the sheet link and the tab name. Share the sheet with `gsheet-to-database@banded-arch-432107-c9.iam.gserviceaccount.com` as **Editor**. Row 1 must hold the column names; keep the tab under 5,000 rows. An Update writes to the row number it found a moment before: if someone inserts or deletes rows above it at that same moment, the write can land one row off (Google has no row lock).
   - **Our table**: pick one of the tables turned on above.
   - **API**: the https link (put `{{value}}` where the looked-up value goes, e.g. `?waybill={{value}}`), the method, the key and its header, and under **Fields** one line per column: `status = shipment.status`. "Rows at" is where the list is in the answer (e.g. `data`). Tick **Lookup only** if calling it changes nothing (then Test may call it). For Update and Upsert, the API chooses which row it changes: the step sends the column and value. Changing the link to another host removes the key: paste it again. For our own systems, add the host under **Trusted internal API hosts** first and tick **Internal API**.
4. In a flow, add **Get row / Insert row / Update row / Upsert**, pick the source, pick the columns (only the allowed ones are offered), and wire `found` / `not_found` / `failed` (or `next` / `failed`). Try it on the Test tab: Get row really reads; the writes only say what they would do.

## Open questions (answered in amendment 355-1; see "After review")

1. **Seed columns.** "name" and "items" were read as `FULL NAME` and `ITEM` (not `NAME`, whose meaning I could not confirm), and "status time" as `from_jnts.signingtime`. `COD` and `PAGE` are in as "similar". The CEO can change them on the screen.
2. **API Update and Upsert** send one call (`action` update / upsert) and the API finds the row: the many-matches option does not apply there, a 404 means "no row found", and the Upsert's result is the answer's `result` (updated / inserted) or "upserted". If you want the lookup to go first (two calls, the same rules as sheets and tables), that is a follow-up.
3. **"Once per run and node"** was a 1-day cache claim; after the review it is a claim in the customer's run state written before the write, so a write that may have reached the API is not tried again (item 3).
4. **Sheets:** an update writes the row number found a moment before; a row inserted above it by someone else in between would shift it. Google has no row lock.
5. **Test tab + API not "lookup only":** Get row goes to `failed` with "the API was not called" (an outage is never "not found").
6. **MySQL behaviour** (the 15 s cap, `LIKE … ESCAPE '!'`, case-insensitive collation then the exact check in PHP, varchar length cuts) was written for MySQL but tested on SQLite only; no live data was looked at.

## After review (amendment 355-1)

Saved as `handoff/355-flow-table-steps/AMENDMENT-1.md` (the main checkout's local handoff folder, beside 354's). Done on both branches: Likha `faa9c1c0` (fixes and tests) and `72d12d1a` (the Chrome check and screenshots for the new seed); Incepxion `87d17d0e` and `b065a161`, cherry-picked cleanly; every changed line is the same on both. New tests: `tests/Feature/Chatblast/TableStepsReviewTest.php` (11) plus the changed seed test. **All 12 fail on `d0558f48`** (the code before the review: 10 failures, 2 errors) and pass after.

| Item | Fix | Test |
|---|---|---|
| 1 (major) 1 MB counted compressed bytes | `TableApi::transfer()`: `decode_content` off, `Accept-Encoding: identity`, a reply with any `Content-Encoding` but identity refused at its headers (before the body); a `Content-Length` over 1 MB refused at the headers; a body without one cut off by curl's own transfer callback at 1 MB + 1. The connection pin moved into the same curl options. | `test_A1_1_on_a_real_transfer_…`: a real `php -S` server on 127.0.0.1 (`fixtures/355/transfer-router.php`): a gzip reply (about 50 KB, 50 MB expanded) is refused with under 8 MB of memory; a 5 MB `Content-Length` and a 30 MB body without a length end "over 1 MB" with under 8 MB, in under 8 s. For the record, the old options on the same server took **+53.5 MB** for the gzip reply. |
| 2a (major) near matches cut at 101 | `TableInternal::find`: when the search returned 101 rows and the exact check dropped any, `failed` "Too many near matches…", never `not_found`, "no row" or an insert. | `test_A1_2a_…` (1 real row + 101 look-alikes: Get row and Update both fail; nothing written; the exact value still finds it) |
| 2b loose under 3 characters | `failed` on our tables when "ignore case and extra spaces" has under 3 letters or digits. | `test_A1_2b_…` |
| 2c Upsert loose on our tables | Refused on save (`FlowGraph::clean` → 422) and `failed` at run for a graph saved before; the editor offers only Exact there. Sheets keep both. | `test_A1_2c_…` |
| 3 once-per-run in a cache | The claim is the customer's run state: the hidden field `__table_writes` (a `chatbot_customer_values` row) holds the newest 50 `<flow>:<run>:<node>` claims, written **before** the write (`writing`), then `done`. A dropped cache, a loop back to the step, or a worker that died mid-write never writes again; a write that failed lets go. "Clear all fields" keeps it. The 1-day cache claim is gone. | `test_A1_3_…` (Cache::flush between two passes: one row; a loop that clears every field: one row in 100 steps; a failed write can be tried again) |
| 4 breaker | Any answer of the source (a lookup, Get row included, or a write) ends the streak. A streak goes on while each failure comes within 60 s of the one before; the 5th pauses the source 60 s. A Test run never strikes. | `test_A1_4_…` (4 fails + a found row + 4 fails: no pause; 5 fails 50 s apart: paused; 6 fails 61 s apart: never; 6 Test fails: a live call still goes out) |
| 5 lock wait | Upsert on MySQL: reads the session `innodb_lock_wait_timeout`, sets 5, runs the locked lookup and the write in one transaction, then puts the old value back (also after a failure). A 1205 lock timeout is `failed` "The row was locked by another write for 5 s…". | `test_A1_5_…` (a MySQL stand-in records the statements: SELECT, SET 5, SET 50; a 1205 gives the failure and still puts back 50) |
| 6 seed | `macro_output` = waybill, STATUS, FULL NAME, ITEM; `from_jnts` = waybill_number, status, signingtime. No id, COD or PAGE. `id` is searchable only when the CEO ticks it. | `test_S_355_8_1_…` (changed) |
| 7 API 404 | `not_found` only when the 404 body is empty or JSON; an HTML or text 404 is `failed` "The API answered 404 with something that is not JSON (a wrong link?)". | `test_A1_7_…` (also on the real transfer in A1_1) |
| 8 key on a new host | Saving an API source whose link has a new host removes the saved key (unless a new key comes with it); the screen says "The link has a new host, so the key was removed: paste the key again." | `test_A1_8_…` (same host, new path: kept; new host: removed and not sent; new host + key: the new key) |
| 9 unique id | A table can be allowed only when `id` is its primary key or a unique index of id alone (also for a row saved by hand). | `test_A1_9_…` |
| 10 one sheet read | Sheet Update and Upsert write with the row 1 they just read (no second read). | `test_A1_10_…` (update: 1 read + 1 write; upsert insert: 1 read + 1 append) |

**Kept as built (accepted deviation):** a renamed source keeps working, because steps name it by id; a deleted source still gives `failed` "Source missing" (S-355.1.4).

**Q2:** the editor now says it plainly for an API source on Update and Upsert: "the API chooses the row, not this step: one call is sent (action update/upsert) with the column and value, and the API decides which row it changes (or adds). The 'more than one row' option does not apply." The help of both steps says "On an API source, the API chooses the row."
**Q4:** one line in the staff note below. **Q5:** as built.

**Tests after the review**

| Run | Result |
|---|---|
| `--filter TableSteps tests/Feature/Chatblast` (Likha) | OK (63 tests, 625 assertions) |
| Full suite on `72d12d1a`, `-d memory_limit=-1`, Chatblast then the rest | **8,448 tests, 275,180 assertions: 1 error, 3 failures, 20 skipped.** Chatblast: 3,014 tests, 1 error, 2 skipped. The rest: 5,434 tests, 3 failures (the known base three), 18 skipped. |
| The 1 Chatblast error | `ButtonsWithoutWaitEditorTest::test_S_338_12_4…`: a UNIQUE clash on `chatbot_flows.name`, because the test names its flows `'Condition ' . random_int(1, 99999)` and two of them got the same number. Not this change; the file passes again (36 tests). The first run's `BigBroadcastTest` timing failure did not come back. |
| Incepxion `b065a161`: `--filter TableSteps` | OK (63 tests, 625 assertions) |
| Incepxion: `FlowWebhookBuilderTest`, `FlowWebhookTest`, `ChatbotSheetPickerTest`, `ChatbotTestTabTest`, `ConditionSetGraphTest`, `WebhookDestinationsTest` | OK (62 tests, 586 assertions) |
| Chrome check (`browser355.mjs`) on `72d12d1a` | 17 passed, 0 failed (the Get row form now offers only `waybill` to search by); screenshots refreshed |

## Not done

- No push, merge, release or deploy; the Incepxion branch is local.
- No real Google sheet or API was called.
