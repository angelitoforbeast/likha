# 359: Chatblast tries send_flow again when Botcake refuses for pages_utility_messaging

## Why
Chatblast J&T updates (In transit, Delivering) and broadcasts go out through Botcake: write the message field, read it back, then `send_flow`. On some pages, Botcake's `send_flow` answers HTTP 200 with
`{"message":"Requires pages_utility_messaging permission to manage the object","success":false}`. The row becomes failed ("The flow was not sent (HTTP 200)"), and staff press Retry by hand.

The refusal is per try, not per customer, message or time (Incepxion, 2026-12-05 to 2026-12-07, 7 pages: Trendora Finds, Market Buddy, Daily Cart Shop, Easy Finds Store, Daily Essentials, Mainstreet Finds, Visionary Vibe):
- 106 refused and 528 sent, with the same flow per page. Refused and sent rows sit in the same second (Market Buddy 12:06:22 on 2026-12-07: 2 refused, 6 sent).
- A manual resend of the same row (same customer, same text) went through 35 times out of 66.
- One customer was refused on 4 runs and went through on the 5th. The time since the customer's last message makes no difference.
- `success:false` is a certain "not sent", so trying `send_flow` again cannot double a message.

## Decisions already made (the owner, 2026-12-07; don't reopen)
| Topic | Decision |
|---|---|
| What is retried | Only this refusal: the `send_flow` answer is `success:false` and contains `pages_utility_messaging`. Every other error behaves as today. |
| How | Inside the same run, `send_flow` is called again right away. There is no new field write or read-back: the field still holds the checked text, and the run keeps the customer lock it already holds. |
| How many | Up to 3 `send_flow` calls in total per run (the first plus 2 more). The number is one settings row of the reserved page `_all` (Page / Key / Value, like the other site-wide chatblast and failover rows), default 3, range 1 to 5. 1 means "no automatic retry". It is shown and editable (CEO) where the other site-wide chatblast settings are shown. |
| Outcome | Sent on any try = `sent`. All tries refused = `failed`, with the same reason and the same error label as today ("The page's Facebook permission is missing (pages_utility_messaging)"). |
| What it covers | Every row that goes through `ChatblastSender::stepper()`: In transit, Delivering, broadcasts, test sends, and both the waiting sender and `botcake:send-pool`. |
| Manual Retry | Unchanged. A manual Retry run gets its own up-to-3 tries. |
| Broadcast fail streak | Counts the row's final result only, not each refused try. |
| Both sites | The same code on Likha and Incepxion. |

The existing comment in `SendChatblastMessage` ("resending is pressed by a person, not automatic, because it's outbound") stays true for every other case. Update it to name this one exception and why it is safe (`success:false` = not sent).

## Stories and cases
**S-359.1. A refused send goes out on a later try.**
- Happy: try 1 is refused for pages_utility_messaging and try 2 answers `success:true`. The row is `sent`, `sent_at` is set, and `steps` holds both flow calls in order, each with its own time, HTTP code and answer.
- Edge: tries 1 and 2 are refused and try 3 is sent. The row is `sent`, with 3 flow steps.

**S-359.2. All tries refused.**
- All 3 tries are refused. The row is `failed` with today's reason and error label. `steps` holds 3 flow calls. There is no fourth call.

**S-359.3. Only this refusal is retried.**
- Negative: `success:false` with another text (for example "limit of free messages", #2022, #551) gets one call, as today.
- Negative: HTTP 0, 408, 5xx, or a 2xx without a clear `success` stays `unknown` after one call, as today. Never retried.
- Negative: 401 or 403 is "token invalid", as today.
- Negative: a 429 keeps today's rate-limit handling inside a single call.

**S-359.4. The setting.**
- The default is 3 tries in total when no row exists.
- The CEO saves 1: there is no automatic retry. The CEO saves 5: up to 5 calls.
- A value outside 1 to 5, or not a number, is refused with a clear message, and the old value stays.
- A non-CEO user cannot change it.

**S-359.5. Both senders.** The waiting sender (the queue job) and `botcake:send-pool` both retry. The pool never blocks other rows while it waits on a retry.

**S-359.6. Test sends.** A test send that is refused once and then sent counts as a successful test, and the page is marked Ready as today.

## Constraints
- Smallest change: `ChatblastSender::stepper()` (the flow step), the settings row with its screen field, and the comment in `SendChatblastMessage`. Read `ChatblastSendError` and the History or steps display, so the extra flow steps show correctly.
- TDD: write a test that fails on the base and passes after, for each case above. Mock Botcake as the existing Chatblast tests do (`BotcakeMockTest`, `ChatblastSendTest`, `BotcakeFailedReasonsTest`).
- Lean schema: no new table and no migration.
- **Threat model.** Untrusted: Botcake's and Meta's answer texts. They are data, matched only by the fixed substring `pages_utility_messaging` together with `success:false`. Trusted: the settings row that CEO users write.
- **Risk tier:** medium. This sends messages to customers on both sites. The main risk is a double send, which must be impossible: retry only on an explicit `success:false`.
- Base: `origin/main` (`c0ea78b0`). Work on branch `feat/359-utility-auto-resend`. Commit messages and the PR carry no attribution lines (`Co-Authored-By`, "Generated with").
- Done-when:
  - every case has a passing test;
  - the full suite adds no new failures (known base failures: ExampleTest, ItemTableFitScriptTest, SharedPagesBasePinTest for /owner/private);
  - `docs/specs/359-utility-permission-auto-resend.result.md` lists:
    - each changed file;
    - where the setting is shown;
    - whether `ChatblastSender.php` and `ChatblastSendError.php` differ between `origin/main` and `origin/release/incx-357`;
    - any story change.
- Budget: small job, 2 attempts per step. Stop and report if the pool path cannot retry without blocking, or if the change grows past these files.

## Out of scope
- Fixing the permission itself (reconnecting pages in Botcake).
- The chatbot reply gateway, GatewayFailover and incepxionbot.
- Any other error class, and any change to manual Retry.
- Release commits and deploys. The reviewer asks for them after checking.

## Report back
Push the branch, then fill the result file. Report the test names per case, the suite result, and the parity answer.
