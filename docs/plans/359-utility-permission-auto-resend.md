# 359 plan: send_flow again on the pages_utility_messaging refusal

## Where the change goes
- `ChatblastSender::stepper()`, step 3: the `send_flow` call runs in a loop of up to N calls. After each answer:
  401/403 → token invalid (as today); HTTP 0, 408, 5xx, or 2xx without a clear `success` → `unknown` (as today);
  `success:true` → `sent`; `success:false` whose answer contains `pages_utility_messaging`, and calls left → call again
  right away; anything else → `failed` with today's reason. No new field write or read-back; the run keeps its lock.
- N is `ChatblastSender::utilityTries()`: the row page `_all`, provider `botcake`, key `chatblast.utility_tries`
  (default 3; a stored value outside 1..5 or not a whole number reads as 3). Read once per run, at the flow step.
- Both senders run the same generator. The waiting sender (`sendSteps`) loops until the generator ends. The pool
  (`BotcakeSendPool::respond`) puts the next request at the back of the page's lane, so the extra call waits its turn
  like any step and other rows keep going: no pool change. Its `called_at` is set at the first send_flow and stays.
- `finish()` runs once per row, so `Broadcast::finished` (fail streak) and `CustomerReach::note` see the final result
  only. `ChatblastSendError::label` already reads every step's answer: 3 refused flow steps still give the permission
  label. The History panel lists every step as it is (step, method, path, HTTP, tries, time, answer).
- Setting on the screen: the "Setup for every page" box on `/chatblast/page-settings` (the other site-wide chatblast
  settings, rows of `_all`) gets a number field. CEO can save (new route `POST /chatblast/page-settings/utility-tries`);
  others with page-settings access see it read-only and get 403 on save; no page-settings access → 404 as today.
  Bad values → 422 with a message, old row stays.
- `SendChatblastMessage` comment: names the one automatic exception and why it is safe.

## Tests (new file `tests/Feature/Chatblast/ChatblastUtilityRetryTest.php`, fake HTTP like ChatblastSendTest)
- S-359.1 happy (refused, sent) and edge (refused, refused, sent).
- S-359.2 all three refused: failed, today's reason and label, three flow steps, no fourth call.
- S-359.3 other success:false texts (free messages limit, #2022, #551): one call; 0/408/5xx/2xx-no-success: unknown, one
  call; 401/403: token invalid; 429: today's backoff inside one call.
- S-359.4 default 3; CEO saves 1 (one call) and 5 (five calls); bad values refused, old value stays; non-CEO refused.
- S-359.5 pool path (in `BotcakeAsyncSendTest` style): refused then sent through `botcake:send-pool`; another row on
  the page goes out while the retry waits its turn.
- S-359.6 test send refused once then sent: `sent`, page marked Ready (`test_ok`).
- Broadcast: two refusals then sent leaves the fail streak at 0.

## Order
Tests first (fail on c0ea78b0), then the stepper loop, the setting and its route and field, the comment, the full suite.
