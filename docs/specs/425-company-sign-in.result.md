# 425 result: a company made by sign-up signs in and works on the bot

Branch `feat/425-company-sign-in`, built on live `4bfa45fb9`, with release/421b (`fe0eceaf`) merged in for the release order. Not pushed, merged or deployed. Bot side: spec 113
(forbeast `feat/113-company-sign-in`).

Commits, oldest first:
- `c113d7c9` docs(specs): the spec;
- `7c4b65df` test(site-identity): the 425 tests first (7 of 15 fail on the base code);
- `f35bb483` feat(site-identity): the narrow signer exception, every call inside the actor's company, `POST signup/cancel`;
- `dfd1337f` test(signup): the 414 isolation test now expects the exception for the server's own company only;
- this result file.

## What was built

| Where | What |
|---|---|
| `SignupCompanySigner::covers` | The only exception to the signer binding: the signing company is the server's own (`APP_COMPANY`), the actor's company is a valid, active company other than it, made by sign-up (`company.<key>.signup_request` names an **approved** request **for that company**), and has no identity secret of its own. Anything else is refused as today (401). |
| `SiteIdentityGuard` | Binding: `actor company === signer` or `covers()`. Nothing else changed. |
| `SiteIdentityController::run` | Every identity call runs inside `Company::as(actor's company)` (config `site_identity.as_actor_company`, true; a test seam, not an env key). For Likha and Incepxion people it is the company they already are in: the test compares every GET answer with it on and off. |
| `POST signup/cancel` | Actor 0. Body `{gmail, google_subject}`. Cancels the Gmail's newest request only while pending and only for the subject that sent it. 200 `{request}`, 404 `not_found` (no request, or another subject), 409 `not_pending`, 422 `invalid`, 429 per Gmail (30 a minute), 403 for a person actor. |

| Sign-in answers | For a person of a company made by sign-up, `company_name` beside `user` (the bot names its company after it). Likha's and Incepxion's answers are unchanged (`user` only). |
| Chart log | `ChartLog::actAs(null)` in a `finally` of every identity call: the actor is never carried to the next call in a long-lived worker. |

No migration, no new table, no new setting.

## Tests

| Check | Result |
|---|---|
| (a) every identity route of `IdentityContractTest::ROUTES` called as the new company's Owner, aimed at Likha's and Incepxion's ids, boxes, pages and bookings: no other company's data in any answer, nothing written to them (users, profiles, settings, chart logs, IPs, bookings, page settings snapshot unchanged) | pass (`IdentityWalk425Test`) |
| (b) Likha and Incepxion sign-in and calls unchanged; `Company::as` a no-op for them; a Likha secret never acts for the new company | pass |
| (c) pending, rejected, cancelled: `not_linked`; request no longer approved, pointing at another company, company inactive, admin-made, or with its own secret: 401 | pass |
| (d) a Likha or Incepxion Gmail, a linked Gmail, a linked subject: `account_exists` | pass |
| (f) cancel only by the requesting subject, only while pending, rate limited | pass |
| `tests/Feature/Signup425` | 17/17 (2 added in review; both fail without the review fix) |
| Full suite after merging release/421b (11,634 tests) | the same 11 failures as below, nothing new |
| `tests/Feature/SiteIdentity` 168/168, `Signup414` 52/52, `Google391` 49/49, `Org389` 20/20 | pass |
| Full suite (`likha-prun.sh`, 11,594 tests) | 11 failures, all failing on the base code too: ExampleTest, ItemTableFitScriptTest, MarketingSummaryPerfTest (2), Read395PinTest (2), ChatbotDataSpeedTest (61 vs 60 queries), CopyValuesScreenTest, CopyValuesServerTest (each re-run on base: same failure); SequencePoolThroughputTest and AstraReplayCommandTest pass alone (timing under parallel load) |

## Release

**Precondition:** `company.default` = `incepxion` and `company.rows` = true on the server (check below). A company
deactivated on the site (`company.<key>.active` off) is refused at its people's next call: the guard answers 401.

No new setting. Needs what 414 and 415 already need: `APP_COMPANY_ROWS` on, `site_identity.enabled` on, and the
server's company (`APP_COMPANY`) = `incepxion`, the company whose secret the bot signs sign-ups with.

Read-only check for the deployer, in the app folder on 47.130.227.170 (prints the company, writes nothing):

```
php artisan tinker --execute="echo config('company.default'), PHP_EOL, var_export(config('company.rows'), true), PHP_EOL;"
```

Expected: `incepxion` and `true`.

`ChartLog`'s actor is a static; it is now reset after every identity call (tested).
