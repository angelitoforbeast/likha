# 359 result: send_flow again on the pages_utility_messaging refusal

Branch `feat/359-utility-auto-resend`, from `origin/main` `c0ea78b0`. Not merged, not deployed.

## What changed
In `ChatblastSender::stepper()`, the flow step is now a loop. When `send_flow` answers `success:false` and the answer
contains `pages_utility_messaging`, the same run calls `send_flow` again right away. It does this up to
`utilityTries()` calls in all (default 3). There is no new field write or read-back, and the run keeps its customer lock.
Every other answer ends the run exactly as before:
- 401/403 → token invalid.
- HTTP 0, 408, 5xx, or 2xx without a clear `success` → `unknown`.
- Any other `success:false` → `failed`.
- `success:true` → `sent`.

`finish()` still runs once per row. That means the broadcast fail streak, `CustomerReach` and the error label all see
only the final result.

## Changed files
| File | Change |
|---|---|
| `app/Services/ChatblastSender.php` | The flow-step loop. Constants `UTILITY_TRIES_KEY` (`chatblast.utility_tries`), default 3, range 1 to 5. `utilityTries()`, `validTries()` and `utilityRefused()` (a fixed substring, on `success:false` only). |
| `app/Jobs/SendChatblastMessage.php` | The comment names this one automatic exception and why it is safe (`success:false` = not sent). |
| `app/Http/Controllers/PageSettingController.php` | `saveUtilityTries()`: page-settings access (404 otherwise), CEO only (403 otherwise), 422 on a bad value. `index()` passes the current value to the view. |
| `routes/web.php` | `POST /chatblast/page-settings/utility-tries` (`page-settings.utility-tries`), throttle 10/min. |
| `resources/views/page_settings/index.blade.php` | The "Tries of send_flow" field in the Setup box, its Save button (CEO) and a small fetch handler. |
| `tests/Feature/Chatblast/ChatblastUtilityRetryTest.php` | New: S-359.1 to S-359.4, S-359.5 waiting sender, S-359.6. |
| `tests/Feature/Chatblast/ChatblastUtilityRetryPoolTest.php` | New: S-359.5 for `botcake:send-pool`. |
| `tests/Feature/Chatblast/BroadcastTest.php` | One new case (fail streak). The fake's `answers` also accepts a closure now. |
| `tests/Feature/PageSettings/PageSettingsLineBreaksTest.php` | S6_1 lists every `<input>` on `/chatblast/page-settings`. It now includes `utility-tries`, a number field that holds no cell value. |
| `docs/specs/359-...md`, `docs/plans/359-...md`, this file | Spec, plan, result. |

No migration and no new table. The setting is one `page_settings` row: page `_all`, provider `botcake`, key
`chatblast.utility_tries`, written with history like the Setup names. The pool (`BotcakeSendPool`),
`ChatblastSendError` and the History panel are unchanged.

## Where the setting is shown
On `/chatblast/page-settings`, in the "Setup for every page" box (the site-wide chatblast settings, rows of `_all`).
The field is labelled "Tries of send_flow" and sits under the flow, field and template names.
- The CEO sees a number field (1 to 5) with a Save button.
- Everyone else with page-settings access sees the value, disabled, with "Only the CEO can change it."

A missing row reads as 3. A stored value that is not a whole number from 1 to 5 also reads as 3.

## Tests per case
| Case | Test |
|---|---|
| S-359.1 happy | `ChatblastUtilityRetryTest::test_S_359_1_refused_once_then_sent_is_sent_with_both_flow_calls_in_the_steps` |
| S-359.1 edge | `ChatblastUtilityRetryTest::test_S_359_1_refused_twice_then_sent_on_the_third_try` |
| S-359.2 | `ChatblastUtilityRetryTest::test_S_359_2_all_three_tries_refused_is_failed_with_todays_reason_and_label_and_no_fourth_call` |
| S-359.3 other success:false (free messages limit, #2022, #551, no text) | `ChatblastUtilityRetryTest::test_S_359_3_another_success_false_gets_one_call_as_today` (4 sets) |
| S-359.3 HTTP 0, 408, 5xx, 2xx without a clear success | `ChatblastUtilityRetryTest::test_S_359_3_an_unsure_answer_stays_unknown_after_one_call_and_is_never_retried` (7 sets, including 500 with the utility text, `"success":"false"` as a string, and a text body) |
| S-359.3 401/403 | `ChatblastUtilityRetryTest::test_S_359_3_a_401_or_403_is_token_invalid_as_today` (2 sets) |
| S-359.3 429 | `ChatblastUtilityRetryTest::test_S_359_3_a_429_keeps_its_backoff_inside_one_call_and_is_not_a_try` |
| S-359.4 default 3 | `ChatblastUtilityRetryTest::test_S_359_4_the_default_is_three_tries_when_no_row_exists`, `..._a_stored_value_outside_1_to_5_reads_as_the_default` |
| S-359.4 CEO saves 1 | `ChatblastUtilityRetryTest::test_S_359_4_the_ceo_saves_1_and_there_is_no_automatic_retry` |
| S-359.4 CEO saves 5 | `ChatblastUtilityRetryTest::test_S_359_4_the_ceo_saves_5_and_up_to_5_calls_are_made` |
| S-359.4 bad value refused, old value stays | `ChatblastUtilityRetryTest::test_S_359_4_a_value_outside_1_to_5_or_not_a_number_is_refused_and_the_old_value_stays` (0, 6, -1, a word, 2.5, empty, missing, an array) |
| S-359.4 non-CEO | `ChatblastUtilityRetryTest::test_S_359_4_a_non_ceo_user_cannot_change_it` (403 with page-settings access, 404 without) |
| S-359.4 shown | `ChatblastUtilityRetryTest::test_S_359_4_the_setting_is_shown_in_the_setup_box_and_is_not_a_page` |
| S-359.5 waiting sender | `ChatblastUtilityRetryTest::test_S_359_5_the_waiting_sender_job_retries` |
| S-359.5 pool, never blocks | `ChatblastUtilityRetryPoolTest::test_S_359_5_the_pool_retries_the_refusal_and_never_blocks_another_row_while_it_waits` |
| S-359.5 pool, stops at the setting | `ChatblastUtilityRetryPoolTest::test_S_359_5_the_pool_stops_after_the_set_number_of_tries` |
| Manual Retry gets its own tries | `ChatblastUtilityRetryTest::test_S_359_5_a_manual_retry_of_a_failed_row_gets_its_own_tries` |
| S-359.6 | `ChatblastUtilityRetryTest::test_S_359_6_a_test_send_refused_once_then_sent_is_a_successful_test_and_marks_the_page_ready` |
| Broadcast fail streak | `BroadcastTest::test_S_359_the_fail_streak_counts_the_rows_final_result_not_each_refused_try` (21 rows, each refused twice then sent: no pause, streak cleared) |

Run on the base (`c0ea78b0` app, routes and views with the new tests), 37 tests:
- 24 fail: every happy, edge, setting, sender, test-send and streak case.
- 13 pass: the S-359.3 negative cases (4 other `success:false` texts, 7 unsure answers, 401/403). They pin today's
  behaviour, so they pass before and after by design.

After the change, all 37 pass (164 assertions).

## Suite
I ran the full suite on the branch (at `ff299dcf`) and on the base `c0ea78b0`, each in its own worktree, with PHP 8.4
(Herd) and `-d memory_limit=-1`. The logs are next to the repo: `likha-wt359-branch-suite.txt` and
`likha-wt359-base-suite.txt`.

| Run | Tests | Errors | Failures | Skipped |
|---|---|---|---|---|
| Base `c0ea78b0` | 8,672 | 5 | 23 | 23 |
| Branch `ff299dcf` | 8,709 | 5 | 24 | 23 |

**No new failures.** The two runs fail the same 28 tests. The branch had one more:
- `PageSettingsLineBreaksTest::test_S6_1_no_other_single_line_field_on_the_page_edits_or_restores_a_cell_value`,
  which lists every input on the page. It was updated for the new field in `cc878414` and passes (11 tests, 307
  assertions).

The 28 shared failures:
- The 3 known ones: ExampleTest, ItemTableFitScriptTest, SharedPagesBasePinTest.
- 25 in `ResponseSpeedTest`, `SpeedMemoryTest`, `SpeedPrecomputedTest` and `SpeedPrewarmTest`. In both full runs the
  Sequences section is missing from `/chatbot/speed`. All 66 of these tests pass when run alone, on the base code and
  on the branch. They also pass when run in one process with the new 359 tests and `BroadcastTest` (141 tests, OK).
  So something earlier in the full run changes their result. This happens on the base too: it is not part of 359.
  This list is longer than the known list in the spec.

## Parity with Incepxion
`ChatblastSender.php` and `ChatblastSendError.php` do **not** differ between `origin/main` and
`origin/release/incx-357`: the blobs are the same (`336a8f42` and `5a59cda7`). The change applies to both sites
as it is.

## Story changes
None to the stories. Additions and notes for the reviewer:
- **Retry condition.** The retry fires on any answer that is not token-invalid and not unsure, with `success === false`
  (strict), and the fixed substring anywhere in the JSON answer. The spec does not name an HTTP code, so a 4xx with
  that body is retried too. A 5xx with the text stays `unknown`. A 2xx with `"success":"false"` (a string) stays
  `unknown`, as today.
- **Stored value outside 1 to 5.** A value the screen never writes (it can only come from a direct DB edit) reads as
  the default 3, not as an error.
- **Job timeout.** The waiting job keeps `timeout = 300`. A refused call answers fast, so the extra calls add little
  time. Only when each extra call is also slowed by 429 backoffs could a run pass 300 s. The job would then be killed
  after `send_flow` was called and end as `unknown` (today's handling): no double send, but no further Retry on that
  row. I did not add a time guard, because the spec did not ask for one.
- **Pool.** A retry goes to the back of the page's lane, like any next step, so other rows keep going.
  `called_at` stays set from the first call, so a pool restart in the middle makes the row `unknown`, as today.
- **Manual Retry.** Unchanged. It starts a new run with its own write and read-back and its own tries.
