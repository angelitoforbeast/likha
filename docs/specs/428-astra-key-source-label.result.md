# 428 — result

Branch `fix/428-astra-key-source-label`, based on 20246a6c.

## What changed
- app/Services/AstraEncoder.php:125 — the `apiKeyInfo()` doc comment lists `company` as a source.
- app/Services/AstraEncoder.php:149-162 — new `keySourceLabel(string $source)`: the label list of the old line 289 plus `'company' => 'company settings'`, and `?? $source` for any source without a label.
- app/Services/AstraEncoder.php:304 (old :289) — the KEY evidence line calls `self::keySourceLabel((string) $keyInfo['source'])`.
- resources/views/encoder/checker_1/settings.blade.php:142 — `'company' => 'Company settings'` added to the page's label list (its `?? $src` fallback was already there).

One difference from the Change section: the label list moved into a small static method instead of staying inline at line 289. Case 428-3 (an unknown source) cannot reach line 289 through `processRow()`, because `apiKeyInfo()` only returns known sources and is called as `self::`, so a subclass cannot replace it. The method is what lets a test check the fallback. The labels and the line's output are the same as the inline version would give.

## Tests added
tests/Feature/NightRun/AstraKeySourceLabelTest.php (extends NightAstraTestCase: Http::preventStrayRequests, faked OpenAI response, no network):
- `test_428_1_a_company_key_row_runs_past_the_key_step_with_a_plain_label` — the default company with `company.rows` on, no settings-page key and an encrypted row `company.likha.config.services.openai.astra_encoder_key`. `processRow()` gives evidence[0] `KEY: company settings`, status `fixed`, summary key_source `company`, and one OpenAI call sent with that key.
- `test_428_2_the_existing_sources_keep_their_labels` — `settings`, `env_astra`, `env_openai` and `wala` labels are exactly as before, and a real row with the settings-page key still logs `KEY: settings page (database)`.
- `test_428_3_an_unknown_source_shows_its_own_name` — `some_future_source` gives `some_future_source`, and an empty string gives an empty string. Neither throws.
- `test_428_4_the_checker_1_settings_page_labels_the_company_source` — GET /encoder/checker_1/settings as CEO with the company key row. The source badge reads `Company settings` and the masked key `…9876` is shown.

Fail before / pass after (same test file, code files at 20246a6c vs this branch):
- Base: `Tests: 4, Assertions: 28, Errors: 3, Failures: 1.`
  - 428-1 `ErrorException: Undefined array key "company"` (the live error)
  - 428-2 and 428-3 `Call to undefined method App\Services\AstraEncoder::keySourceLabel()`
  - 428-4 badge regex not matched (the page showed the raw `company`)
- After: `OK (4 tests, 41 assertions)`.

## Full suite (C:\tools\likha-prun.sh, 12 jobs)
445 units, 11,691 tests. 8 units nonzero, 11 failures. Every failure was rerun alone on this branch and on 20246a6c:

| Test | Fix alone | Base alone |
|---|---|---|
| ChatbotDataSpeedTest S_207_9 | fail | fail |
| CopyValuesScreenTest S_343_4 | fail | fail |
| CopyValuesServerTest S_343_3 | fail | fail |
| ExampleTest successful response | fail | fail |
| ItemTableFitScriptTest catalog column widths | fail | fail |
| Read395PinTest S_395_1 (2 data sets) | fail (2) | fail (2) |
| MarketingSummaryPerfTest S_395_1 / S_395_3 | skipped alone (MySQL only) | skipped alone |
| AstraReplayCommandTest S_31_3 | pass | pass |
| PageSettings4214ScriptTest 421_4_5 | fail once, then pass 4 of 4 | pass |

- AstraReplayCommandTest S_31_3 compares the size of storage/logs/laravel.log before and after. The parallel units write to that log at the same time, so it fails only in the parallel run.
- PageSettings4214ScriptTest 421_4_5 is the known flaky timing test. It failed once on the first alone run while the base run followed, then passed 4 runs in a row. It does not touch Astra.

Result: no new failures. The other Astra, AI checker and night Astra tests (NightRun, OrderEncode, PancakePsid, Company units) all passed. In the NightRun unit, the only failure was S_31_3 above.

## Not done (out of scope)
Retrying the rows that already failed, and any change to key resolution, company rows, settings or .env.
