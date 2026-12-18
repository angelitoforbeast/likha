# 428 — Astra key source "company" breaks every Astra row

## Why
Since spec 368 (commit 43393a8c), `AstraEncoder::apiKeyInfo()` can return the key source `'company'` (app/Services/AstraEncoder.php:140, the company's own config row). The evidence line at app/Services/AstraEncoder.php:289 looks the source up in a fixed label array that only has `settings`, `env_astra`, `env_openai`, `wala`. When the source is `company`, PHP raises `Undefined array key "company"`, Laravel turns it into an ErrorException, and AiCheckerRowRunner records the row as failed before any API call. On the live server this happens for every row of the server's default company since its company config rows were turned on: on-the-spot Astra, the night Astra run and the manual Astra fix all fail for that company, and about 450 orders a day go to staff instead. The other company reads its key from its settings row, so it works.

## Story
As the owner, every company's orders go through Astra whatever source its API key comes from, so orders Astra can settle don't wait for staff.
- Case 428-1 (happy): key source `company` → processRow runs past the evidence step, the evidence line reads `KEY: company settings` (or similar plain English label), no exception.
- Case 428-2 (each existing source): `settings`, `env_astra`, `env_openai`, `wala` keep their current labels exactly.
- Case 428-3 (edge): an unknown future source never throws; the evidence shows the raw source name.
- Case 428-4: the Checker 1 settings page (resources/views/encoder/checker_1/settings.blade.php:142) shows a proper label for `company` (it already falls back to the raw value; add the label, e.g. "Company settings").

## Change
- AstraEncoder.php:289: add the `company` label and fall back to the raw source (`?? $keyInfo['source']`) for anything unknown.
- Update the doc comment at :125 to list `company`.
- settings.blade.php:142: add the `company` label.
- Nothing else.

## Done when
- A unit/feature test that fails on 20246a6c and passes after covers cases 428-1..428-3 (drive processRow or the smallest unit that reaches line 289 with a key whose source is `company`; follow existing AstraEncoder tests in tests/ for how they fake the HTTP call — no real network). A view assertion or simple test for 428-4 if an existing test renders that page; otherwise state why not.
- The existing Astra/AI checker/night Astra tests pass.
- Full suite adds no new failures versus 20246a6c.
- `git diff 20246a6c --stat` shows only the files above, the test(s), the spec and the result file.

## Out of scope
Any change to how keys are resolved, to company config rows, settings, .env, migrations, or retrying the rows that already failed.
