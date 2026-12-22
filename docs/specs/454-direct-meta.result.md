# 454 result: the site talks to Meta directly

Branch `feat/454-direct-meta`, from 54869df4. Nothing pushed, nothing released. Ships OFF: with no Meta app on the
server (no `META_APP_ID`/`META_APP_SECRET` and no saved rows), nothing changes.

## Commits

| Commit | Part |
|---|---|
| fc37019f | docs(specs): 454 spec, verbatim |
| b44278a3 | A: server Meta app config, signed webhook endpoint |
| ea4d6bfb | B: Meta events into the site's gateway event path |
| 9f43aa03 | C: direct sends, comments and typing through the server Meta app |
| c6fbfba6 | D: connect pages, reconnect, deauthorize and data-deletion callbacks, policy pages |
| f7e9e6f0 | E: Platform > Meta app screen |
| d873ab0b | test: a cancelled Facebook sign-in stores nothing |
| 69ab4e13 | fix: no extra query or company literal while no Meta app is set up |
| (this file) | docs: result |

## Files

New (all under spec 454):

- `app/Services/Meta/`: MetaApp, MetaAppSettings, MetaId, GraphClient, GraphException, SendFailure, WebhookSignature,
  SignedRequest, CappedStream, DownloadedMedia, MediaDownload, MediaDownloadFailed, EventNormalizer, MetaInbound,
  MetaPages, MetaProvider, OutboundMessage, PageSendLimiter, ReusableAttachments, MetaTyping, MetaComments, MetaConnect
- `app/Http/Controllers/`: MetaWebhookController, MetaPagesController, MetaCallbackController, PlatformMetaAppController
- `app/Http/Middleware/VerifyMetaSignature.php`, `app/Jobs/ProcessMetaWebhook.php`
- `resources/views/meta/pages.blade.php`, `resources/views/meta/legal.blade.php`, `resources/views/platform/meta-app.blade.php`
- Tests: `tests/Feature/Meta/` (MetaTestCase, MetaWebhookTest, MetaInboundTest, MetaSendTest, MetaCommentsTest,
  MetaConnectTest, MetaAppScreenTest), `tests/Unit/Meta/MetaPortedTest.php`

Ported from the bot (forbeast-wt123 at 5161ffba), without its forwarding layer: the Graph client, the error mapping
(SendFailure), webhook signature and signed_request checks, the event normalizer, the media download with its size cap,
the reusable attachment ids with the upload fallback, and the reconnect probe (spec 068's rule).

Existing files changed, and why. Every change is a branch that does nothing unless the page's `chatbot.provider` is
`meta` AND the server's Meta app is set up; gateway and Botcake pages take the same code as before.

| File | Change |
|---|---|
| `app/Services/Chatbot/ChatbotProvider.php` | `META` provider: `name()` says meta only when the app is set up (else Botcake, no failover); `via`, `viaOf`, `viaLabel` ('Meta'), `for()` returns MetaProvider |
| `app/Jobs/HandleGatewayEvent.php` | takes events from Meta as well as the gateway (`gateway: meta` in the flat fields, the name from the event, refs `gw-meta-event-`) |
| `app/Models/BotcakeChat.php` | `pageMap()` also maps active `meta.page_id` rows while the Meta app is set up (a page with no `botcake.page_id` row works); `botcake.page_id` wins; no app: the same query as before |
| `app/Services/PageSettings.php` | `meta.*` are system keys, `meta.token` a secret key; the page map is forgotten on `meta.page_id` writes |
| `app/Services/Chatbot/ChatEchoes.php` | an echo from the server's own app id is the bot's own ('Bot (Meta)') |
| `app/Services/Chatbot/ReplyLife.php` | echo, delivery and read of a direct send mark its reply |
| `app/Services/Chatbot/CommentReplies.php`, `CommentCheck.php` | meta pages may reply to comments; the comment check reads `meta.comments` |
| `app/Http/Controllers/BotcakeChatController.php` | standby handled for meta pages as for gateway pages |
| `app/Services/Chatbot/PageContentCheck.php` | 3 Botcake-only checks now say `=== BOTCAKE` instead of `!== GATEWAY` (same result for the two old providers) |
| `app/Models/ChatbotReply.php` | `confirmColumns()`: a meta send's confirmation comes from MetaProvider |
| `app/Services/Chatbot/BotcakeOutbox.php` | meta replies are not marked by the Botcake outbox |
| `app/Services/Chatbot/BotcakeSendQueue.php` | meta pages send in the job (not the async pool); the token check says `=== BOTCAKE` |
| `app/Services/Chatbot/BotcakeSendPool.php`, `SequenceSendPool.php` | safety net: a ticket queued before the page moved to meta goes to Meta once |
| `app/Services/Chatbot/GatewayTyping.php`, `GatewayComments.php` | typing and comment replies of meta pages go to Meta |
| `app/Support/ChatblastNav.php` | "Meta pages" in the chatbot nav, only when the app is set up, for the Owner and CEOs |
| `resources/views/platform/_menu.blade.php` | "Meta app" item |
| `config/services.php`, `.env.example`, `phpunit.xml` | `meta_app` block and its env keys (tests: empty, typing off) |
| `routes/api.php`, `routes/web.php` | the new routes below |

No migration. No new table.

## Settings and env keys

Env (or Platform > Meta app, which wins): `META_APP_ID`, `META_APP_SECRET`, `META_VERIFY_TOKEN`, `META_GRAPH_VERSION`
(default v26.0), `META_LOGIN_CONFIG_ID`. Tuning: `META_TYPING`, `META_PAGE_SENDS` (40 per 1.1 s). `META_ADS_*` is not used.

- App settings rows (server-wide): `meta_app.app_id`, `meta_app.app_secret` (encrypted), `meta_app.verify_token`
  (encrypted), `meta_app.graph_version`, `meta_app.login_config_id`; `meta_app.deletion.<code>` per data-deletion request.
- Page settings rows (provider `meta`, source `meta-connect`): `page_id`, `token` (encrypted, secret key),
  `token_status` (ok | reconnect_needed), `connected_by`, `fb_user`, `comments`; plus `botcake.page_id` when the page had
  none, the company row for a new page, and `chatbot.provider = meta`.
- Cache only: attachment ids (30 days), duplicate events (1 day), profile names (1 day), per-page send window, the
  10-minute encrypted page list of a sign-in, the app rows (60 s).
- Marker file `storage/framework/meta-app-rows` (config `services.meta_app.rows_marker`): there are saved app rows. Rows written
  by hand without the screen are not read until it exists.

## Addresses and permissions

| What | URL |
|---|---|
| Webhook (GET verify, POST events) | `https://<server>/api/meta/webhook` |
| Deauthorize callback | `https://<server>/api/meta/deauthorize` |
| Data deletion request | `https://<server>/api/meta/data-deletion` (status page `/meta/data-deletion/<code>`) |
| OAuth redirect, one per company host | `https://<company host>/meta/pages/callback` |
| Privacy policy / terms / data deletion instructions | `/privacy`, `/terms`, `/data-deletion` (amendment 454-1: real text, 404 without a Meta app) |
| Connect pages (Owner, CEOs) | `/meta/pages` |
| App values (platform admins, platform host) | `/platform/meta-app` |

Webhook fields: messages, messaging_postbacks, messaging_optins, messaging_referrals, message_echoes,
message_deliveries, message_reads, feed. Permissions: pages_show_list, pages_messaging, pages_manage_metadata,
pages_read_engagement, pages_manage_engagement, business_management.

## Connecting on a blank server

1. Meta console: a Business app with Messenger, Webhooks and Facebook Login for Business. In Login for Business make a
   configuration with the permissions above (its id is the Login configuration ID).
2. On the server: the five values in the env, or Platform > Meta app (verify token: any random 8 to 200 characters).
3. Meta console, Webhooks (Page): the webhook URL and the verify token, then subscribe the fields above.
   Login for Business: each company host's OAuth redirect URI. App settings: privacy policy URL, data deletion
   callback URL, deauthorize callback URL.
4. Advanced access or app review for the permissions, then switch the app to Live.
5. The Owner or a CEO opens Meta pages > Connect pages, signs in with Facebook, picks the pages and clicks Connect
   selected pages. The page answers through Meta from then on. No new queue worker: events use the reply path's queue.

## Tests

- Meta tests (tests/Feature/Meta + tests/Unit/Meta): 80 tests, 858 assertions, all pass.
- Full suite (likha-prun.sh, 12 jobs, on 69ab4e13): 461 units, 12,100 tests. Failures, each checked:
  - Same as base 54869df4 (also run on a clean base copy): ExampleTest (302), ItemTableFitScriptTest, ChatbotDataSpeedTest
    (61 queries, the base count; it was 62 before 69ab4e13), CopyValuesScreenTest S_343_4, CopyValuesServerTest S_343_3,
    Read395PinTest S_395_1 (date), MarketingSummaryPerfTest (no MySQL), AstraReplayCommandTest (flaky).
  - Load only, pass when run alone: SequencePoolThroughputTest, PageSettings4214ScriptTest (588 vs 590, a timing
    count), Org411.
  - Runner only: the OrderEncode files (47 errors "file_put_contents ... No such file"): the runner's per-file temp path
    under the scratch folder is longer than Windows allows. tests/Feature/OrderEncode run alone with a short temp folder:
    1,569 tests, all pass.
  - No new failure from this work.

Stories and their tests (`test_S_454_<story>_<n>`): S-01 01_1..4; S-02 02_1..5; S-03 03_1..7; S-04 and S-05 in
MetaInboundTest (field-by-field equality with the gateway's fixture); S-06 06_1..7; S-07 07_1..3; S-08 08_4..8 plus the
error map unit tests; S-09 09_1; S-10 10_1..5; S-11 11_1..3; S-12 12_1..2; S-13 13_1..2; S-14 14_1..2.

S-10: no existing test's assertions were changed. Two existing test lists got entries, as their rules ask for a new route or read:
- `tests/Feature/Company/scan-allow.php`: reviewed reasons for MetaConnect::owner/forget (server-wide by design: refusing another company's page id, Meta's server-wide callbacks), MetaInbound::one (the page map), MetaProvider::confirmed and MetaAppSettings::save (no company rows read).
- `tests/Feature/Company/381/GetRouteWalk.php`: a PARAMS entry for `meta/data-deletion/{code}`.

With no Meta app the queries are the same as at 54869df4: the page map reads meta rows only while the app is set up, and the saved app rows are read only while the marker file `storage/framework/meta-app-rows` (written by the screen) exists. Checked with the query-count and same-SQL tests (ChatbotDataSpeedTest at its base count, ChatbotResultsBackgroundTest, OneCompanyOrderSqlTest).

## Story changes and choices

- S-08 timeout: the reply is `sent` with no confirmed status (the site's "unconfirmed") and the error text, and the rest
  of that send stops; the heal-confirmations command only reads gateway vias, so nothing is sent twice.
- S-07: a comment rate limit is a plain failure, no retry loop.
- S-02 disconnect: "provider back to none" is done by removing the page's `chatbot.provider` row (the page is then a
  Botcake page, as with no row).
- S-01 non-admin answer is 403 as the spec says (the other platform screens answer 404). The screen is on the platform
  host only, as the other platform screens.
- Meta pages send in the flow job (not the async pool); the pools only have a safety net.

## Open items

1. Possible existing bug (not changed): the bot's normalizer nests delivery `{mids, watermark}` and read `{watermark}`,
   but the site's `HandleGatewayEvent::life()` reads them at the top level, so gateway deliveries and reads may never set
   `delivered_at`/`seen_at`. Meta events set them (the normalizer here puts them at the top level). Worth a check on the
   live gateway data.
2. Some report screens (LiveFeed, ResultsPieces, ReplyRows labels) and the Page settings Bot type column (spec 426:
   exactly Botcake and IncepxionBot) do not know `meta`: a meta page shows as Botcake there. Needs the owner's word to
   add a third Bot type.
3. Inbox manual send on a meta page is one try (as Botcake's `$once`), no retries.
4. Done in amendment 454-1: the privacy, terms and data-deletion pages have the real text.
5. Not done (out of scope): moving production pages, Meta console setup, failover, Messenger profile, release.

## Review fixes

One commit per group, tests first (each new test fails on the code before its fix).

| # | Commit | Fix | Test |
|---|---|---|---|
| 1, 3 | 384480fa | The pools try a meta ticket once (`MetaProvider::handBack`: no slot or retry wait inside the loop). A send stopped by the page limit or a Meta rate limit goes back in its own `meta:<page>` lane with a delay (`send_backoff` by try, at most `send_max_attempts`), then fails with Meta's reason. A flow run's direct send waits at most `send_max_wait_seconds` (120) in all; past it, failed with "gave up: Meta asked to wait longer than 120 s in one send". | S_454_06_8 (a rate-limited meta page and a gateway page in one pool: the gateway reply goes out in the first tick, no sleep, meta tried 5 times on its backoff), S_454_08_9 |
| 2 | b800c7c2 | The webhook signature is checked before the failed-check limit (a validly signed delivery always passes), and the limit is per REMOTE_ADDR, never X-Forwarded-For. Past it a failed check is 429 instead of 403. | S_454_03_8 |
| 4 | 759af0f1 | Connecting keeps the page's `chatbot.provider` as `meta.previous_provider`; disconnect sets it back (a gateway page goes back to the gateway). | S_454_02_6 |
| 5 | 1ab1f3a6 | Platform > Meta app refuses an App ID that is a bot's (ChatEchoes::APPS, the IncepxionBot app id, `services.gateway.app_ids`). | S_454_01_5 |
| 6 | 96378cad | An unknown or malformed data-deletion code is 404. | S_454_12_1 (changed: 404 instead of a "not known" page) |
| 7 | 67dfad33 | `MetaApp::current()` is kept 5 s in the app container (one per process; each test starts fresh), so echoes, menus and sends add no settings, config or marker-file read per call; a save forgets it at once. | S_454_01_6 |
| 8 | 4ddc65c9 | `PlatformAdminOnly` on `/platform/meta-app`: 404 for non-admins, as its siblings (the controller's own check stays). | S_454_01_1 (changed: 404 instead of 403) |
| 9 | c7258649 | Saving or removing a `meta.page_id` row flushes the company map, as `botcake.page_id` does (`PageSetting::booted`). | S_454_13_3 |
| 10 | 8830a87d | `routes/api.php`: the gateway events line is back as it was (no stray change). | diff |
| - | 7066e86e | SequenceSendPool reads the page's way once per claim and per take (as before 454), after the throughput test showed the extra read. | SequencePoolThroughputTest BP_2_H |
| 11 | - | Note: the saved-settings marker file (`storage/framework/meta-app-rows`) is per host. Fine while the app runs on one host; a server with several app hosts sharing one database would need it on each (or the rows written once per host). | - |

S-01 now reads "non-admin 404" (fix 8) instead of 403.

Tests after the review fixes:
- Meta tests (tests/Feature/Meta + tests/Unit/Meta): 87 tests, 954 assertions, all pass (and tests/Feature/Chatblast --filter Sequence: 224 tests, all pass, after the read-once commit).
- Full suite (likha-prun.sh, 12 jobs, after fix 10; outdir with a short path so the OrderEncode files run): 461 units,
  12,107 tests. Failures, each checked:
  - Same as base: ExampleTest, ItemTableFitScriptTest, ChatbotDataSpeedTest (61 queries, the base count),
    CopyValuesScreenTest S_343_4, CopyValuesServerTest S_343_3, Read395PinTest S_395_1 (2 data sets),
    MarketingSummaryPerfTest (no MySQL), AstraReplayCommandTest (flaky).
  - Under load only, pass alone: JntLabelsAheadTest, AdsUploadVideoColumnsTest, AstraAddressRulesTest.
  - SequencePoolThroughputTest BP_2_H (a steps-per-second floor of 8.0, measured 7.94 to 7.98): with the pool's extra
    read of the page's way it failed 1 run in 3 alone (base 0 in 3). After the read-once commit it passed 4 of 4 alone.
  - No new failure from this work.

## Rebased on d4f03af9

2026-12-22: `git rebase origin/main` (d4f03af9: 453/455 Overall Summary, 456 Generate templates) replayed all 20 commits with
no conflicts. The only files both sides touched, `routes/web.php` (456 platform routes, 454 Meta routes added after them) and
`tests/Feature/Company/scan-allow.php` (separate entries), merged on their own. No migration on 454; 456's one migration
is untouched.

Tests on the rebased head:
- tests/Feature/Meta + tests/Unit/Meta: 87 tests, all pass. Pool tests (Sequence*, BotcakeAsyncSend, ReplyPool*,
  GatewayRepliesPool, GatewayFailoverPool, GatewayRouteSequencePool, 368c BotPoolsCompany) and Generate (PageGenerate421,
  450, 456*): all pass.
- Full suite (likha-prun.sh, 12 jobs): 468 units, 12,180 tests, 9 units with failures. Same as base d4f03af9: ExampleTest,
  ItemTableFitScriptTest, ChatbotDataSpeedTest (61 queries, the base count), CopyValuesScreen S_343_4, CopyValuesServer
  S_343_3, OwnerPrivate Read395Pin / MarketingSummaryPerf, AstraReplayCommandTest. Under load only, pass alone:
  SequencePoolThroughputTest BP_2_H, Org417 MakeTeamTest S_417_4 (422 under load; 8 of 8 alone). No new failure.

Switching the current incepxion.pro to direct Meta later (nothing done yet):
1. Meta: a NEW Business app (the IncepxionBot app id is refused, fix 5) with Messenger, Webhooks, Login for Business; a login
   configuration with pages_show_list, pages_messaging, pages_manage_metadata, pages_read_engagement,
   pages_manage_engagement, business_management; advanced access / app review, then Live.
2. Server: `META_APP_ID`, `META_APP_SECRET`, `META_VERIFY_TOKEN` (random, 8 to 200 chars), `META_LOGIN_CONFIG_ID` in .env
   + `php artisan config:cache`, or Platform > Meta app on the platform host (saved rows win over env).
3. Meta webhooks (Page): `https://incepxion.pro/api/meta/webhook`, same verify token, fields messages, messaging_postbacks,
   messaging_optins, messaging_referrals, message_echoes, message_deliveries, message_reads, feed. OAuth redirect
   `https://incepxion.pro/meta/pages/callback`; privacy `/privacy`, deletion `/api/meta/data-deletion`, deauthorize
   `/api/meta/deauthorize` (real policy text first).
4. Per page (Owner/CEO, test page first): Meta pages > Connect. Writes `meta.page_id/token/token_status/connected_by/
   fb_user`, `meta.previous_provider = gateway`, `chatbot.provider = meta`. The bot app may stay subscribed (gateway
   events for a meta page are dropped).
5. Roll back: Meta pages > Disconnect per page (unsubscribes, retires `meta.*`, `chatbot.provider` back to gateway, so
   incepxionbot answers). Disconnect pages before clearing the app values: with no app a meta page reads as Botcake.

## Rebased on f6ee0b45

2026-12-22: `git rebase origin/main` (f6ee0b45: 457 Pricing (AI) column, 457-1 fix, 458 Pricing history, on top of
d4f03af9) replayed all 21 commits with no conflicts. No migration on 454 (nothing under `database/migrations`).

Tests on the rebased head:
- tests/Feature/Meta + tests/Unit/Meta: 87 tests (67 + 20), all pass. Pool tests (Sequence*, BotcakeAsyncSend, ReplyPool*,
  GatewayRepliesPool, GatewayFailoverPool, GatewayRouteSequencePool, 368c BotPoolsCompany) and 457/458 (PricingCheck457,
  PricingList457, PricingHistory458, PromoAi, PromoAiCompany, OwnerPrivate PricingColumn457): all pass.
- Full suite (likha-prun.sh, 12 jobs, beside another suite): 471 units, 12,201 tests, 12 units with failures. Same as base:
  ExampleTest, ItemTableFitScriptTest, ChatbotDataSpeedTest (61 queries, the base count), CopyValuesScreen S_343_4,
  CopyValuesServer S_343_3, OwnerPrivate Read395Pin / MarketingSummaryPerf, AstraReplayCommandTest. Under load only, pass
  alone: SequencePoolThroughputTest BP_2_H, BigBroadcastTest S_167_1 (4263 of 5000 in the time), ForbeastHoldTest S_214_3
  (46 s for 45), GatewayPageValuesTest S_162_2 "future timestamp", PageSettings4214ScriptTest 421_4_5 (587 for 590).
  No new failure.

## Release notes

- No migrations. Ships OFF until the server has a Meta app (env or Platform > Meta app).
- After the push: set the app values, set the Meta console addresses, then connect a test page first.

## Amendment 454-1

2026-12-22, owner-approved: the placeholder privacy / data-deletion pages are replaced with real ones adapted from the
IncepxionBot app's Incepxion pages (`resources/legal/incepxion/privacy.html`, `terms.html`), and the pages belong to the
server's Meta app: a server without one has none.

What changed:
- `/privacy`, `/terms` (new) and `/data-deletion` go through `MetaLegalController`: `abort_unless(MetaApp::on(), 404)`.
  The status page `/meta/data-deletion/{code}` (`MetaCallbackController::status`) has the same check first. The POST
  callbacks (`/api/meta/data-deletion`, `/api/meta/deauthorize`) and the webhook are unchanged (403 without an app).
- `resources/views/meta/legal.blade.php`: the bot's structure and wording (sections 1-12 of the privacy policy, 1-14 of
  the terms), product name `config('app.name')`, Incepxion Services Inc., Philippines, admin@incepxion.com, effective
  2026-12-22. Fitted to this app: the six permissions (pages_show_list, pages_messaging, pages_manage_metadata,
  pages_read_engagement, pages_manage_engagement, business_management) each with its use; Page comments and public /
  private replies; order details (name, address, phone) and the Page's team accounts in "Information we collect";
  processors Meta, Amazon Web Services (Singapore), and OpenAI / Anthropic / DeepSeek only when the Page turns AI replies
  on (no Cloudflare, no "Sites"); Philippine Data Privacy Act of 2012 kept. The data deletion part
  (`resources/views/meta/legal-deletion.blade.php`) is shared by privacy section 9 and `/data-deletion`: the Facebook
  callback (removes that user's Page tokens, pages to reconnect, confirmation code and status link), the email steps
  (subject "<app name> — Data deletion", Page name, profile name, approximate date, never passwords/tokens/secrets),
  copies at Meta not deleted. The status page: confirmation code, "Completed <date> (Manila time)". No placeholder note,
  no Forbeast / LIKHA DIGITAL TRADING / hello@forbeast.app text. Labels in English.
- Platform > Meta app lists `Terms of service URL` (`/terms`) beside the privacy and deletion addresses.
- On incepxion.pro and likhaaitech.com (no Meta app today) all four pages answer 404 after release.

Tests (written first, failed 4 of 6 before the code):
- New `tests/Feature/Meta/MetaLegalPagesTest.php`: A1_1 no app: 404 for /privacy, /terms, /data-deletion and a stored
  status code; A1_2 with the app: 200, "Incepxion Services Inc.", "admin@incepxion.com", the app name, no "Placeholder",
  no Forbeast / LIKHA DIGITAL / hello@forbeast.app / Cloudflare, and "Amazon Web Services" on every page; A1_3 status page
  200 with the app (code, "carried out"), an unknown code 404; A1_4 the callbacks stay 403 without an app.
- Changed `MetaConnectTest::test_S_454_12_2`: asserted `Privacy policy` (the placeholder's lower-case h1) and expected 200
  with no further check; now asserts `Privacy Policy` (the bot's title), adds `/terms` "Terms of Service", and after
  `metaApp(false)` expects 404 for /privacy and /data-deletion (the amendment's rule). The test's setUp has the app on, so
  it never expected 200 without an app.
- Changed `MetaAppScreenTest::test_S_454_01_2`: also asserts `/terms` among the addresses (added line on the screen).
- No other assertion changed. `S_454_12_1` (status page "carried out") is unchanged and passes: its setUp has the app.
  `GetRouteWalk` / scan-allow needed no change (the walk fails only on 5xx; /terms is 404 there without an app).

Results:
- tests/Feature/Meta + tests/Unit/Meta: 91 tests, all pass.
- Full suite (likha-prun.sh, 12 jobs): 471 units, 12,205 tests, 9 units with failures, all on the known base list:
  ExampleTest, ItemTableFitScriptTest, ChatbotDataSpeedTest (61 queries, the base count), CopyValuesScreen S_343_4,
  CopyValuesServer S_343_3, OwnerPrivate Read395Pin S_395_1 / MarketingSummaryPerf, AstraReplayCommandTest S_31_3;
  load-only: SequencePoolThroughputTest BP_2_H, PageSettings4214ScriptTest 421_4_5, AstraAddressRulesTest S_26_18.
  Every tests/Feature/Company unit passed. No new failure.

Switch checklist step 3 now: privacy `/privacy`, terms `/terms`, deletion instructions `/data-deletion` (they show once
the app values are set), deletion callback `/api/meta/data-deletion`, deauthorize `/api/meta/deauthorize`.