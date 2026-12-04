# Result: spec 354, a page can get a new incepxionbot token with one button

**Status: built and tested. Nothing was pushed, merged or released.**
**Date:** 2026-12-05
**Branch:** `feat/354-get-new-gateway-token`, from `3b62b709`, in the worktree `likha-wt354-token` (the path `likha-wt354` is taken by another spec 354, `feat/354-site-read-api`). Commits: `c471fe9d` (spec), `c3d604cf` (failing tests), `e92b8092` (code), `69110a3e` (amendment 1, code and tests), and this result with the stories (`qa/stories.md`, Slice 354).
**Amendment:** `handoff/354-get-new-gateway-token/AMENDMENT-1.md` in the main checkout (local, not committed, as earlier handoffs): Forbeast's history now has `token` records, the confirmed 076 contract, and an idempotent token adopt.

## In short

- The site's `adopt` accepts the mode `token`. It writes only the token of the gateway that signed the request, then connects. It never creates a page: an unknown page gets 404.
- The Connections dialog has "Get a new token from incepxionbot" for the CEO. It asks Forbeast through the same client and site key as take and transfer, with the user's name as the actor. It shows "Requested…", then reads Connections every 3 s for up to a minute and shows the Test result when the new token is there.
- Amendment 1: a retry of the token adopt with the same token writes nothing and doesn't reconnect a working page. A `token` record in Forbeast's transfer history shows on /chatbot/owners as "New token from incepxionbot", and is never treated as a move or as a take's failure.
- "Add the Forbeast token first: <page>" now ends with: `A CEO can get one with "Get a new token from incepxionbot" in the page's Connections.` The page is never moved by this.

## Changed files

| File | Change |
|---|---|
| `app/Services/Chatbot/PageTransfers.php` | `ADOPT_MODES` (take, transfer, token) and `NEW_TOKEN_SOURCE`. `adopt()` hands mode `token` to the new private `newToken()`: 404 for an unknown page; else `settings->set($page, $gateway, 'token', …, secret, system, 'new token from incepxionbot')`, then `forbeast->on($gateway)->connect($page)`; a failed connect is 502 `connect_failed`, as take and transfer. Take and transfer code is unchanged. |
| `app/Http/Controllers/GatewaySiteController.php` | The mode check uses `ADOPT_MODES`: "The mode is take, transfer or token." The signature check is unchanged and still runs first. |
| `app/Services/Chatbot/ForbeastSite.php` | `newToken($metaPageId, $actor)`: `POST /v1/site/pages/{id}/token {actor}` through the existing `call()`. Refusals in plain words by `error` code (unknown_page, not_owner, moving, not_connected, too_many_requests), and by status for 404 and 429. The shared `REFUSALS` of take and transfer are unchanged. |
| `app/Services/Chatbot/ForbeastPageSetup.php` | `NEW_TOKEN_BUTTON` and `NEW_TOKEN_HINT`. |
| `app/Http/Controllers/ChatbotController.php` | `newToken()` (POST `/chatbot/new-token`): 403 unless CEO; 422 when not linked, the page is not listed or has no Page ID; 202 `{status: requested}`, or 422/502 with the plain refusal. Writes nothing. `newTokenGateway()` for the view. `provider()` appends the hint to "Add the Forbeast token first". |
| `routes/web.php` | `chatbot.new-token`, throttle 10 a minute. |
| `resources/views/chatbot/index.blade.php` | The button (hidden until painted) in the card of the gateway the site calls, for the CEO only; `data-new-token-url` (CEO only) and `data-new-token-hint`; the `new-token` helpers, the click handler, and the hint on the bulk Apply's client-side check. |
| `app/Http/Controllers/ChatbotOwnersController.php` | Amendment 1: `claim()` skips `token` records when it looks for the running take in Forbeast's history. |
| `resources/views/chatbot/owners.blade.php` | Amendment 1: a `token` record in the page history reads "#id · New token from incepxionbot → <site> · status". |
| `tests/Feature/Chatblast/GatewayNewTokenTest.php` | New, 20 tests (16 + 2 amendment tests + 2 refusal sets). |
| `tests/Feature/Chatblast/ForbeastPageTokenTest.php` | The 3 exact "Add the Forbeast token first" asserts carry the hint. |
| `qa/stories.md` | Slice 354. |

## Per story

**S-354.1 Adopt with mode token.**
- `test_S_354_1_a_token_adopt_writes_only_the_gateway_token_and_connects`: provider gateway, active 1, chatbot.gateway, transfer.adopted and transfer.hold set first. After the adopt, every active row other than the token has the same id, exactly one row was added, the token row is secret with source "new token from incepxionbot", the Meta name is ignored, and connect was called once. The token is not in the answer.
- `test_S_354_1_an_unknown_page_is_404_and_no_page_is_created`: 404 `unknown_page`, no rows, no connect.
- `test_S_354_1_a_token_adopt_with_a_bad_signature_is_refused_and_nothing_is_saved`: 401. This one passes on the base too, since the check is today's ("refused as today").
- `test_S_354_1_a_page_on_botcake_gets_the_token_and_stays_on_botcake`.
- `test_S_354_1_a_token_signed_by_incepxionbot_is_written_to_the_incepxionbot_token` (added: the token goes to the gateway that signed, as the decision's `$gateway` says).

**S-354.2 The button.**
- `test_S_354_2_a_ceo_asks_forbeast_for_a_new_token_for_the_page_with_the_user_name_as_actor`: one POST to `…/v1/site/pages/1001/token`, `Bearer <site key>`, body exactly `{actor: "CEO User"}`, 202 "Requested…", no row written.
- `test_S_354_2_the_button_is_in_the_forbeast_panel_for_the_ceo_only`: one button, in the Forbeast card, for the CEO; Marketing gets no button, no URL and 403, and nothing is sent.
- `test_S_354_2_each_forbeast_refusal_is_shown_in_plain_words` (404, 409 not_owner, 409 moving, 409 not_connected, 429).
- `test_S_354_2_the_button_shows_when_the_token_is_missing_or_the_last_test_failed_and_the_test_shows_when_the_token_arrives`: the page's own helpers in Node: shown for no token, `invalid`, `error`; hidden for `ok` and for a token never tested; "arrived" when the token, status or test time changes; "New token arrived. Test: …".
- `test_S_354_2_no_token_reaches_the_page_or_the_answers`: the request, /chatbot/pages, Connections and Changes.

**S-354.3 The move message.** `test_S_354_3_add_the_forbeast_token_first_names_the_button`: the exact error with the hint, the page stays on Botcake, the hint is on the page for the bulk Apply. `test_S_113_7_…` updated to the new text.

**S-354.4 Nothing else changes.** `test_S_354_4_the_mode_is_take_transfer_or_token`. All 26 `GatewaySitePagesTest` tests (take, transfer, export, import, hold, release, activate) pass unchanged.

**Amendment 354-1.**
- Where Likha reads `GET /v1/site/transfers`: only `ChatbotOwnersController` (via `ForbeastSite::history()`), for the page history on /chatbot/owners and for `claim()` (is a running take done or failed?). `PageTransfers` and /chatbot/pages never read it. The pending list of `GET /v1/site/pages` already keeps only `push` and `pull`, so a token record there is skipped (now tested).
- `test_A_354_1_a_token_record_in_the_forbeast_history_is_shown_as_a_new_token_and_never_as_a_move`: the history line, a move line as before, no "token  →", no accept/decline/cancel for it, and a failed token record that has a running take's id leaves the take "Claiming…".
- `test_A_354_1_a_retried_token_adopt_with_the_same_token_changes_nothing_more`: `PageSettings::set` already answers "unchanged" for the same token, so a retry adds no row. When the page is working, it is not connected again (a reconnect makes a new webhook secret). When its last test failed, it is connected again.
- The refusal list: `moving` now also says "or is already getting a new token" (a set for each case). `invalid_request` (422) is shown with the existing message, "Forbeast did not accept the request. Reload the page and try again." That set passes on the code before the amendment too.
- The adopt body `{name, token, mode}` is what the adopt reads; the actor isn't needed for mode token.

All S-354 tests but the bad-signature one fail on `3b62b709` (15 of 16). The two amendment tests and the two `moving` sets fail on `e92b8092` (the code before the amendment).

## Tests

| Run (Herd PHP 8.4.16, `-d memory_limit=-1`) | Result |
|---|---|
| `GatewayNewTokenTest` + `ForbeastPageTokenTest` + `GatewaySitePagesTest` (final code) | OK (56 tests) |
| New tests on `3b62b709` (the base) | 15 of 16 S-354 tests fail; the bad-signature one passes (today's check) |
| Amendment tests on `e92b8092` | both A-354.1 tests and both `moving` sets fail; `invalid_request` passes (existing message) |
| Full suite, part 1: `tests/Feature/Chatblast` (final code, `69110a3e`) | **2,971 tests, 156,010 assertions, 0 failures, 2 skipped** |
| Full suite, part 2: everything else (Unit + Feature without Chatblast; a scratch config with `<exclude>`), run on `e92b8092` | **5,434 tests, 118,654 assertions, 4 failures, 18 skipped.** Three are the known base failures: `ExampleTest`, `ItemTableFitScriptTest` and `SharedPagesBasePinTest` for `/owner/private`. The fourth, `AstraReplayCommandTest::test_S_31_3_…`, checks that `storage/logs/laravel.log` doesn't change while it runs, and the Chatblast run wrote to the same log at the same time. Alone, after that run: OK (19 tests). |
| Total | **8,405 tests: the known 3 failures, no new ones.** |

Part 2 ran on the code before amendment 1. The amendment changes only `PageTransfers`, `ForbeastSite`, `ChatbotOwnersController` and `owners.blade.php`, whose tests are all in part 1, which ran on the final code. Part 1 was restarted once, because the amendment landed while it was running.

## Parity with Incepxion (`7e5d0058`)

`git diff 3b62b709 7e5d0058 -- <file>` is empty for every file touched and for the ones read on this path: `ChatbotController.php`, `ChatbotOwnersController.php`, `chatbot/owners.blade.php`, `PageOwnersScreenTest.php` (read), `GatewaySiteController.php`, `ForbeastPageSetup.php`, `ForbeastSite.php`, `PageTransfers.php`, `chatbot/index.blade.php`, `routes/web.php`, `ForbeastPageTokenTest.php`, and (read, not changed) `Gateways.php`, `ChatbotConnections.php`, `ChatbotProvider.php`, `BotcakeChat.php`, `ChatblastTestCase.php`, `BotcakeApiTestCase.php`. `composer.lock` is the same. The three code commits (`c3d604cf`, `e92b8092`, `69110a3e`) cherry-pick cleanly onto `7e5d0058`, and there `GatewayNewTokenTest`, `ForbeastPageTokenTest`, `GatewaySitePagesTest` and `PageOwnersScreenTest` pass (108 tests, 654 assertions; scratch worktree, removed).

## Decisions taken while building, and questions

- **Which card has the button.** The decision says the Forbeast panel. The button goes in the card of the gateway the site's client calls (`ForbeastSite::gateway()`, Forbeast first), because that gateway signs the adopt and its token is the one written. On Likha that is the Forbeast card. On a site linked only to incepxionbot it would be the Incepxionbot card. Question: is that right for Incepxion.pro?
- **CEO only.** The decision says "the same role that saves tokens today". Today Connections (token Save) is open to CEO, Marketing - OIC and Marketing. The button follows the decision's "CEO only", so Marketing still can paste a token but cannot press the button. The hint says "A CEO can get one…" for that reason.
- **The 429 text.** Any 429 (`too_many_requests`) shows "Too many new token requests for this page: Forbeast allows 3 an hour." Forbeast's per-minute site-writes limit uses the same code, so it gets the same text. That is rare from one button.
- **Actor.** The user's name, as the decision says (take and transfer send name and email), at most 150 characters (the adopt's own actor limit); the email if the name is empty.
- **Spec number.** Another spec 354 (`354-site-read-api`, plan only) exists on its own branch. The two files don't clash, but the number is shared.

## Not done

- The Forbeast endpoint (spec 076), release, and a browser check of the dialog (no live Forbeast 076 to answer it).
