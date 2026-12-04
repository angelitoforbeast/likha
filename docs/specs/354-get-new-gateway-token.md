# 354: a page can get a new incepxionbot token with one button

## Why
On /chatbot/pages, a page whose gateway (Forbeast) token is missing can't be moved to "Bot 2 (Incepxion)". The page shows "Add the Forbeast token first". Today the only fix is a person pasting a token.

Example: "Bianca Santos" auto-switched to Botcake on 2026-11-13. Its token was then cleared on 2026-11-13 15:06. It has stayed on Botcake since, although its connection on incepxionbot has been OK since 2026-11-17.

The owner wants this fixed without anyone handling a token. A parallel Forbeast spec, 076, adds an incepxionbot endpoint:
- **Request:** `POST /api/v1/site/pages/{meta_page_id}/token {actor}`, authenticated like the site's take and transfer calls.
- **Success:** 202 `{ok:true}`. A new token is then posted to this site's existing `adopt` endpoint (`/api/gateway/site/pages/{metaPageId}/adopt`, `GatewaySiteController::adopt`), with `{name, token, mode: 'token'}`.
- **Refusals:** 404, 409 `not_owner`, 409 while a move is in progress, 409 `not_connected`, 429.

## Decisions already made (the owner, 2026-12-05; don't reopen)
| Topic | Decision |
|---|---|
| Adopt mode `token` | `PageTransfers::adopt` accepts the mode `token` (validation: take, transfer or token). With `token` it writes **only** the gateway token (`settings->set($page, $gateway, 'token', …, secret)`) with source "new token from incepxionbot", then connects (`forbeast->on($gateway)->connect($page)`). It never changes the provider, active, page_id, gateway key or hold rows. The page must already exist here: an unknown page gets 404. |
| The button | Add "Get a new token from incepxionbot" to the Forbeast panel of the page's Connections dialog. Show it when the token is missing, or when the last test failed. Only CEO users can use it, the same role that saves tokens today. It calls the Forbeast endpoint above for that page, through the same client and auth that take and transfer requests use, with the actor set to the user's name. It then shows the result in plain words, and the Connections test once the token has arrived. |
| The move | When "Apply" to "Bot 2 (Incepxion)" stops on "Add the Forbeast token first: <page>", the message also points to the button. The move stays a person's choice: getting a token never moves the page by itself. |
| Both sites | Same code on Likha and Incepxion. |

## Stories and cases
**S-354.1: adopt with mode `token`.**
- Happy: an existing page gets the new token. Provider, active and the other settings are unchanged, and connect is called.
- Negative: an unknown page gets 404, with no page created. A bad signature is refused as today.
- Edge: the page is on Botcake. It gets the token and stays on Botcake.

**S-354.2: the button.**
- Happy: a CEO clicks the button. The Forbeast call is made with the right page id and actor. "Requested" is shown, then the test result once the token arrives.
- Negative: a non-CEO user doesn't see the button and gets 403 on the route. Each Forbeast refusal (404, 409 not_owner, 409 moving, 409 not_connected, 429) is shown in plain words.

**S-354.3: the move message.** The "Add the Forbeast token first" error names the button.

**S-354.4: nothing else changes.** Take and transfer adopts behave exactly as before.

## Constraints
- Use TDD: each test must fail on `3b62b709`.
- Make the smallest change, and reuse the existing Forbeast site client.
- Threat model: the adopt request is untrusted. It is signed today, so keep that check. The button is CEO only. No token appears in logs, history or the UI.
- Risk tier: high (credentials).
- Done when: every case has a passing test, the full suite adds no new failures (the known 3), and the result lists the files and the parity check.
- Budget: medium job, 2 attempts per step. If the Forbeast contract above is unclear in the code, stop and ask; don't guess.

## Out of scope
- The Forbeast endpoint itself (spec 076).
- Moving the page automatically.
- Release.

## Report back
- The commits.
- What changed in each story, with test names.
- The suite totals.
- The parity result.
- Any question.
