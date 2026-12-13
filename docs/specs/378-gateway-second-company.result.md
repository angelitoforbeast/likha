# 378 result

Branch `feat/378-gateway-second-company`, based on `ffbe52f9` (live). Nothing was pushed or deployed. The head SHA is
the commit that adds this version of the file (`git log -1`).

Rounds:
- **1. The spec.** Signed calls, callback URLs and OAuth.
- **2. The reviewer's rulings.**
  - B7 cross-company reads are refused (accepted as built).
  - Adopt tags the new page with the signer's company.
  - Page values run as the page's company.
  - Links in queued jobs stay.
  - The clock fix `a2377ca5` is cherry-picked (`72a2d380`).
- **3. likhaaitech.com is dropped.** Both companies are served at https://incepxion.pro, and a command re-registers
  the webhooks.
- **4. The Botcake chat-block repoint.** A command points each Likha page's "Chat to site" card at incepxion.pro and
  keeps each page's On/Off.
- **5. The reviewer's fixes at `8bb637a2`.** Adopt and the values import refuse any name of another company, both commands touch only this
  app's pages and stop on a 429 or a published-flag change, the site read actor list is per company, and
  `company:check` fails on a shared site secret.

## Changes

### 1. Signed calls from Forbeast (page calls and site reads)

**`app/Support/Company.php`**
- `several()` (:788) is true when two or more companies are active. With APP_COMPANY_ROWS off it reads no rows.
- `ofRequestHost()` (:798) returns the one active company whose address has the request host (with or without
  `www.`). It returns null when no company has that host, when two companies share it, or when the server has one
  company.

**`app/Http/Controllers/GatewaySiteController.php`**
- `callAction()` (:51) checks every action (adopt, export, import, hold, release, activate) first. With two or more
  companies it then runs the action as the company that signed (`Company::runAs`).
- `refused()` and `secrets()` (:150-208):
  - With one company: the same loop as before.
  - With two or more: the host company's secrets are tried. When the host names no single company, every active
    company's secrets are tried. Every secret is compared with `hash_equals`, with no early exit, and exactly one
    company must match; otherwise the answer is 401.
  - A Meta page id this server knows must be a page of the signing company. Otherwise the answer is 404
    `unknown_page`, and that includes a page of no company (D9).

**`app/Http/Middleware/SiteReadGuard.php`**
- `signed()` and `roots()` (:188-212) choose the company the same way.
- The signer is the site for the nonce key and the envelope (:79-81).
- `companyOf()` (368d B7) still picks the company. A read that resolves to any company other than the signer is 404
  `company` (:116).

### 2. Callback URLs and the "ours" checks

**`app/Support/Company.php`**
- `siteUrl()` (:814) gives APP_URL for the server's default company, exactly as before. Any other company gets its
  `url` row, or APP_URL when the row is empty. With one company it always gives APP_URL.
- `siteUrlOf($page)` (:823) gives `siteUrl()` of the page's company. A page with no company gets the current company.

**Where they are used**
- `app/Services/Chatbot/Gateways.php:89-91`: `eventsUrl($gateway, ?$page)`.
- `app/Services/Chatbot/ForbeastPageSetup.php:87` (connect) and `:135` (retest).
- `app/Services/Chatbot/ChatbotConnections.php`:
  - `:368` (saveForbeast).
  - `:435`, the Botcake "ours" check. The page is threaded through lines 170, 212, 300, 312, 316 and 425-466.
- `app/Http/Controllers/ChatbotController.php:773, 832`.
- `app/Services/BotcakeChatBlock.php:49, 79, 87`.
- `app/Http/Controllers/ChatblastChatController.php:148`: the setup screen uses the signed-in company.

### 3. OAuth redirects

The only one is Meta Ads: `app/Services/MetaAds/Connections.php:50` uses `Company::url()`, the current company's
address. No code change was needed. See the ops note below for the one-address move.

### Round 2 (the rulings)

- **Adopt tags the new page.** `app/Services/Chatbot/PageTransfers.php:90-101`:
  - With two or more companies, a page with no company row gets the `site/company` row of the signing company. That
    is the same row + Page writes (`ChatbotController::addPage`).
  - A name whose row says another company is 409 `name_taken`, unless it is a shared channel.
  - With one company, nothing is read or written.
- **Page values run as the page's company.** `app/Http/Controllers/GatewayPageValuesController.php:52` `callAction()`:
  - With two or more companies, every action (show, update, flowCode, pageFlow, applyFlow), signature check included,
    runs as the page's company (`Company::as`).
  - A page of no company, or of an inactive company, runs as before.
  - With one company it is unchanged.
- **Clock fix.** Cherry-picked `a2377ca5` as `72a2d380`. Review2MinorsTest now passes at any hour.

### Round 3 (one address, https://incepxion.pro)

**`company.likha.url`** is set to https://incepxion.pro. This is a server data change; see the ops notes.
- `siteUrl('likha')` becomes incepxion.pro.
- A host shared by two companies names no company, so every secret is tried (the 051679d5 rule).
- Inbound callbacks already find their company by page id: `HandleGatewayEvent:191` and `BotcakeChatController:180`.

**`app/Support/Company.php` changes**
- `host()` (:759): the company key of fee rates and cache keys. A company whose address is the server company's own
  host gets its token, so the key stays one per company and `ofHost()` maps it back.
  - Without this, `ofHost('incepxion.pro')` returned likha. Incepxion's fee rates (`FeeSetting::scopeOf`) would have
    been read as Likha's, and the `item_stock` cache keys would have been shared.
  - With one company there is no change: the default company keeps its real host.
- `ofOwnUrl()` (:131): with one address, the server's own company is the read API's site (SiteIdentity). Before
  this, the first matching row won, which was likha.
- `siteHosts()` (:146): also includes the first addresses of config company.list (`database/companies.php`). A bare
  `likhaaitech.com/path` in checklist text still opens as `/path` here.

**New command: `app/Console/Commands/ForbeastRepointWebhooks.php`**
- Run it as `forbeast:repoint-webhooks --company=likha [--page=<name or page id> ...] [--dry-run] [--sleep-ms=500]`.
- `--page` is repeatable and repoints only the pages named, so the incepxionbot pages can be moved one at a time. It
  also works with `--dry-run`. A name that is no gateway page of the company prints `<name>: failed (not a gateway
  page of likha)`. Without `--page`, every gateway page of the company is repointed.
- After each repoint the page is read back from the gateway (`GET /v1/pages/{id}`, as retest does). It prints `ok`
  when the webhook host is now the target, else `mismatch (webhook at <host>)`. A mismatch fails the run.
- It runs as the company (RunsForCompany).
- Which pages: each page of the company with its own token on a set-up gateway. Each gateway of a page is handled on
  its own.
- For each page and gateway it GETs the page with the page's own token. When the webhook is already the target, the
  page counts as "already". Otherwise it calls `ForbeastPageSetup::connect`, the same as Save/Test: a new webhook
  secret, stored only after the gateway's 2xx, and a token_status update.
- `--dry-run` lists `<page> [<gateway>]: <current host> -> <target host>` and writes nothing.
- It sleeps between pages. A failing page prints `failed (<reason>)` and the others go on.
- It reports `<co>: N ok, N mismatch, N already, N failed.` (round 5: `..., N skipped, N failed.`) and exits with code 1 when any page failed or
  mismatched. It is safe to rerun.
- At the default 500 ms sleep, 109 Likha pages take about 1-2 minutes.

**Other places checked for Likha's own host**
- CORS: there is no `config/cors.php` and no Sanctum.
- Session cookie: `SESSION_DOMAIN` is env and per server. Left unset (null), the cookie is host-only for incepxion.pro.
- Mail: there are no Mail or Notification classes. Links in queued jobs stay at APP_URL, which is correct per ruling 4.
- No PHP or Blade file names likhaaitech.com, apart from `database/companies.php`.
- The read API site and the fee and cache keys are fixed above.

### Round 4 (the Botcake chat-block repoint)

**New command: `app/Console/Commands/BotcakeRepointChat.php`**
- Run it as `botcake:repoint-chat --company=likha [--page=<name or Botcake page ID> ...] [--dry-run] [--sleep-ms=500]`.
- It runs as the company (RunsForCompany). Which pages: each page of the company with a Botcake page ID and token
  (`PageSettings::pagesWith`, then `Company::ofPage === co`). Each page is read and written with its own Botcake token.
- The target is `Company::siteUrlOf($page) . '/api/botcake/chat'`, the URL `BotcakeChatBlock::block()` builds.
- Per page it reads `GET /default_reply/content`. A chat card is a `json_api` card whose URL path is
  `/api/botcake/chat` on a host of this app (`Company::siteHosts()`, which includes likhaaitech.com) or the target.
  - No chat card: `skipped (no chat block of this app; it calls <host>)`. Another site's card is never rewritten.
  - Every chat card already at the target: `already`.
  - Otherwise only those cards' `config.url` changes. The other blocks, the `X-Chat-Key` header and the body stay as
    read, and the content is written back with `POST /default_reply/content`.
- **On/Off is never changed.** It never calls `POST /default_reply` (publish) and never writes `chatbot.active`, so a
  page that is Off stays Off. This is the difference from `BotcakeChatBlock::turnOn` and `botcake:chat-setup`.
- **Read back:** after the write it reads the content again. It prints `ok` when every chat card is the target with
  the key as written, else `mismatch (block calls <host>)`. It also reads Botcake's `is_published` before and after;
  if the write moved it, it prints `mismatch (Botcake published changed from on to off)` and does not fix it.
- Each line is `<page> [On|Off]: <current host> -> <target host>: <state>`. On/Off is the page's `chatbot.active`
  here (`'0'` = Off). `--dry-run` prints `would repoint` and writes nothing.
- `--page` is repeatable, by name or Botcake page ID, and works with `--dry-run`. A name that is no Botcake page of
  the company prints `<name>: failed (not a Botcake page of likha)`.
- It sleeps between pages. A failing page prints `failed (<reason>)` and the others go on.
- It reports `<co>: N ok, N mismatch, N already, N skipped, N failed.` (dry run: `N to repoint, ...`) and exits with
  code 1 when any page failed or mismatched. It is safe to rerun.
- A page costs up to 5 Botcake calls (read, published, write, read back, published) at the per-page rate, plus the
  sleep.

### Round 5 (the reviewer's fixes at `8bb637a2`)

**1. Adopt** (`app/Services/Chatbot/PageTransfers.php:92-101`)
- The shared channel exemption is dropped. Any name tagged to another company answers 409 `name_taken`, so Likha's
  adopt can no longer overwrite the other company's page_id, provider, gateway token and transfer rows, and `connect()`
  never runs on that page.
- An untagged name that already has rows (`PageSettings::pageQuery($page)->exists()`) answers 409 too. Only a name with
  no rows at all is tagged with the signer.
- One company: unchanged. The check is skipped, as before (`AdoptOneCompanyTest` still sees no company row).

**2. `forbeast:repoint-webhooks`** (`app/Console/Commands/ForbeastRepointWebhooks.php`)
- A page with a `transfer.hold` row prints `skipped (transfer hold)` and is not called at all.
- After the read, a webhook that is set and whose host is not one of this app's (`Company::siteHosts()` or the target)
  prints `skipped (webhook at <host>)` and is left alone. A null webhook is repointed.
- The summary is now `<co>: N ok, N mismatch, N already, N skipped, N failed.`

**3. `botcake:repoint-chat`** (`app/Console/Commands/BotcakeRepointChat.php`)
- When the first `GET /default_reply` fails (published flag unknown), the page prints `failed (could not read whether
  the Default Reply is published: ...)` and is not written.
- The published flag is read back right after the write. The first page whose flag changed (or can't be read back)
  prints its mismatch, and then the whole run stops with `Stopped: Botcake's published flag changed at <page>. Resume
  with: --page="..."` (the pages not yet done). Exit 1.

**4. Site read actor list per company** (`app/Services/SiteRead/SiteReadActors.php:23-47`,
`app/Http/Middleware/SiteReadGuard.php:63-72, 87-92`)
- The key is **`site_read.actors`**. With two or more active companies it is read per company:
  `company.<co>.site_read.actors` of the signing company, after the signature check (before the nonce), as step 3 was.
  - The server's default company keeps the plain `site_read.actors` until its company row exists (as `CompanySetting`
    does in 368).
  - Any other company reads only its own row. No row means its reads are off (404 `not_enabled`), never another
    company's list. A malformed row makes only that company's reads 503 `unavailable`.
- One company: the same row and the same query at step 3, as before.
- Confirmed by the reviewer: no fallback. A company without its own row has its signed reads off.

**5. The values import of a new page** (`app/Services/Chatbot/PageTransfers.php:76-92` `companyTag()`, used by adopt
`:112` and the values import `:311`)
- The values import (`POST .../import?part=values`, the first step of a transfer) creates a page by name for an
  unknown page id. It had only the page-id clash check. It now uses the same rule as adopt, which moved into
  `companyTag()`:
  - a name tagged to another company: 409 `name_taken`, nothing written;
  - an untagged name that already has rows: 409;
  - a name with no rows: tagged with the signer, in the same transaction as the values.
- The tag matters for the transfer itself: values come before adopt (spec 164). Without it, a new page moved to Likha
  was untagged after its values import, so the adopt that follows was refused (404 `unknown_page` in the controller,
  then 409 under the round 5 adopt rule).
- One company: unchanged, nothing read.

**Minors**
- `company:check` (`app/Console/Commands/CompanyCheck.php`): with two or more active companies, each linked gateway's
  site secret of each company must differ from every other company's. A shared one is an error, exit 1:
  `Two active companies share a site secret: <co> (<gateway>) and <co> (<gateway>). Each company needs its own.` No
  secret is printed. One company: nothing is read.
- Both commands: `--sleep-ms` has a floor of 200 (`app/Console/Concerns/RepointRun.php`). An HTTP 429 stops the run:
  - forbeast: any gateway response of the page that is 429 (the HTTP client's `ResponseReceived` event, listened to
    for this run only);
  - Botcake: a call that still answers 429 after `BotcakeClient`'s own retries.
  - It prints `Stopped: <gateway|Botcake> answered 429 (too many requests) at <page>. Resume with: --page="<page>"
    ...`, listing that page and every page not yet done. Exit 1.
- `tests/Feature/Company/368c/S2/SiteReadCompanyTest.php`: the two statements that shared one line are split.

## Tests

### New tests that fail before the change and pass after

All of them are in `tests/Feature/Company/378/`.
- **Round 1:** 15 of these 18 fail on `ffbe52f9`'s `app/`. The other 3 guard that the default company works as before.
  - `GatewaySiteSecondCompanyTest`: 4 of 5.
  - `SiteReadSecondCompanyTest`: 3 of 4.
  - `CallbackUrlSecondCompanyTest`: 8 of 9.
- **Round 2:** 4 fail before. `AdoptAndValuesSecondCompanyTest` covers adopt by Likha, adopt by the default company,
  an existing or foreign name, and page values running as the page's company.
  - `AdoptOneCompanyTest` passes before and after. It proves a one-company adopt reads and writes no company row.
- **Round 3:** 4 fail before.
  - `OneAddressTest::one_address_keeps_one_key_per_company`.
  - `RepointWebhooksTest`, 3 tests: the dry run, repointing with each page's own token (one failure, rerun safe), and
    an unknown company.
- **`--page` and the read-back:** 5 fail on the previous command (`7cb52efd`).
  - 4 new `RepointWebhooksTest` tests: `--page` by name and id with `--dry-run`, one page at a time read back, a
    mismatch, and a named page that is not the company's.
  - The main run test, because the summary now has the mismatch count.
  - `OneAddressTest`'s other 2 tests (signed calls are the company whose secret matches; callbacks are built at
    incepxion.pro and routed by page id) already passed after rounds 1-2. That confirms the one-address setup end to
    end.
- **Round 4:** `RepointChatTest`, 5 tests, all fail before (`botcake:repoint-chat` did not exist). Botcake is a fake
  that keeps each page's blocks and published flag and answers 401 to any token but the page's own.
  - The dry run: hosts and On/Off per page, nothing written, the Incepxion page never read.
  - A run rewrites only the chat card URL (other blocks, key and body unchanged), another site's card is left, and a
    rerun writes nothing.
  - An Off page stays Off: no publish call, no `chatbot.active` row, still unpublished in Botcake.
  - `--page` only reads and writes the named pages, by name and by ID with `--dry-run`; another company's page fails.
  - A write that does not read back, and a write that unpublished the page, are mismatches.
- **Round 5:** 19 tests fail before the fixes (each fix was committed after its tests, which failed on the code before).
  - `AdoptAndValuesSecondCompanyTest`, 2: a shared channel name of another company is 409 with nothing written; an
    untagged name with rows is 409 and not tagged.
  - `RepointWebhooksTest`, 9: another site's webhook and a held page are skipped (a null webhook is repointed); a 429
    stops the run with the resume list; the 200 ms floor. The 6 earlier tests fail before only on the summary, which
    now has the skipped count.
  - `RepointChatTest`, 4: a page whose published flag can't be read is failed and not written; a published change
    stops the run and names the page, with the next page untouched; a 429 stops the run with the resume list; the
    200 ms floor. The block-mismatch test was rewritten so it no longer includes a published change.
  - `SiteReadSecondCompanyTest`, 1: Likha's own row allows only its actors, Incepxion's plain row only its own;
    without its row Likha's reads are off; a malformed Likha row affects only Likha.
  - `CompanyCheckSecretsTest`, 1 of 2: a shared site secret (Incepxion's incepxionbot = Likha's forbeast) fails.
  - `AdoptAndValuesSecondCompanyTest`, 3 (the values import): another company's name is 409 with nothing written; an
    untagged name with rows is 409; a new page moved to Likha is tagged by its values import and the adopt then passes.
  - `AdoptOneCompanyTest`, 1 more that passes before and after: a one-company values import reads and writes no
    company row.

### Existing tests changed (two-company cases only; the one-company tests are unchanged)

- `tests/Feature/Company/368d/B/SiteReadNamesCompanyTest.php` b7 #1, #2: Incepxion's reads are signed with its own
  secret at its own address. New assertions check that Likha's secret naming Incepxion is 404 `company`.
- `tests/Feature/Company/368c/S2/SiteReadCompanyTest.php` #26: the same rule.
- Round 5: in both files above, the second company (incepxion, not the default there) gets its own
  `company.incepxion.site_read.actors` row, because its reads no longer use the default company's list.
- `tests/Feature/Company/368e/M/Review2MinorsTest.php`: the cherry-picked clock fix.

### Runs

**Round 5 with the values fix, at `8ae2b9c1` (final code)**
- `tests/Feature/Company` (the whole folder): 915 tests OK, 1 skipped.
- Full suite (`likha-prun.sh`, 12 jobs): 10160 tests, 8 failures, 0 errors, 28 skipped.
  - 3 are the known base failures: ExampleTest, ItemTableFitScriptTest, SharedPagesBasePinTest `/owner/private`.
  - 5 fail under parallel load only, and each file passes on its own:
    - `Company/368c/S4/AdPagesUploadTest` (2; 16 OK alone, and it passed in the Company folder run);
    - `Jnt/JntLabelsAheadTest` (2; 20 OK);
    - `Chatblast/SequencePoolThroughputTest` (1; 18 OK).

**Round 5 at `76cef6b7` (before the values fix)**
- `tests/Feature/Company` (the whole folder): 911 tests OK, 1 skipped.
- Full suite (`likha-prun.sh`, 12 jobs): 10156 tests, 13 failures, 0 errors, 28 skipped.
  - 3 are the known base failures: ExampleTest, ItemTableFitScriptTest, SharedPagesBasePinTest `/owner/private`.
  - 10 fail under parallel load only, in 5 files that all pass on their own:
    - `Company/368c/S4/AdPagesUploadTest` (5; 16 OK alone, and it passed in the Company folder run);
    - `Jnt/JntLabelsAheadTest` (2; 20 OK);
    - `Chatblast/SequencePoolThroughputTest` (1; 18 OK);
    - `MetaAds/AdsUploadVideoColumnsTest` (1; 19 OK);
    - `NightRun/AstraReplayCommandTest` (1; 19 OK).

**Round 4 at `cea430c1` (round 4 code)**
- `tests/Feature/Company/378/RepointChatTest.php`: 5 OK.
- `tests/Feature/Company` (the whole folder): 899 tests OK, 1 skipped.
- Full suite (`likha-prun.sh`, 12 jobs): 10144 tests, 6 failures, 0 errors, 28 skipped.
  - 3 are the known base failures: ExampleTest, ItemTableFitScriptTest, SharedPagesBasePinTest `/owner/private`.
  - 3 fail under parallel load only and pass on their own: `MetaAds/AdsUploadLongHeadlineTest` (6 OK),
    `MetaAds/MetaAdsAdLinkTest` (24 OK) and `NightRun/AstraReplayCommandTest` (19 OK).

**Folders at `e83f446e` (round 3 code)**
- `tests/Feature/Company/378`: 33 OK.
- `tests/Feature/Company/368d`: 118 OK.
- `tests/Feature/SiteRead`: 168 OK.

**Full suite (`likha-prun.sh`, 12 jobs) at `e83f446e`:** 10139 tests, 4 failures, 0 errors, 28 skipped.
- 3 are the known base failures: ExampleTest, ItemTableFitScriptTest, SharedPagesBasePinTest `/owner/private`.
- 1 is `Company/368c/AdPagesUploadTest::S1_a_row_without_a_page_id...`. It fails under parallel load only; rerun on
  its own, AdPagesUploadTest passes (16 OK).
- Earlier full runs had other load-only failures, all of which pass on their own: JntCompanyGapsTest C3,
  OneCompanySqlTest C3, QuotePhotoTest, SiteReadLimitsTest 357_12, AdsManagerUploadCharacterizationTest and NightRun
  AstraReplay.
- Review2MinorsTest passes since the cherry-pick.
- `CompanyScanTest` (no request host or APP_URL outside the Company helper) passes.

## Ops notes for the move (not code; the owner or the deployer)

1. Run `company:import-env` for Likha. Likha's own site key and secret rows must be on the Incepxion server:
   `company.likha.config.services.forbeast_site.*` and `services.incepxionbot.site_*`. Without them every signed call
   for Likha answers 401.
   - Then run `company:check`. It now fails when two active companies share a site secret.
   - Add Likha's site read actor list as `company.likha.site_read.actors` (the value of `site_read.actors` on the Likha
     server). Without it, Likha's signed reads are off (404 `not_enabled`). Incepxion keeps its plain
     `site_read.actors`. This key belongs on the 372 move list.
2. Set `company.likha.url` to `https://incepxion.pro` (an app_settings row).
3. In Forbeast, change the site row of `likha` to https://incepxion.pro, with the same site secret. Forbeast's
   outbound calls for Likha (transfers, reads) go there.
4. Run `forbeast:repoint-webhooks --company=likha --dry-run`. Expect 109 gateway pages. Check any `skipped (webhook
   at <host>)` (another site's webhook, left alone) and `skipped (transfer hold)` (a page in a transfer, not touched).
   - **What a repoint does to a page.** It is `ForbeastPageSetup::connect()`, the same as Save/Test:
     - it makes a new webhook secret and sends it with the new URL;
     - it rewrites the page's scopes, apps, comment status, Facebook name and token_status.
   - Events that arrive between the gateway's PUT and the moment the new secret is saved can fail their signature
     check. So repoint one page first (`--page=<name or id>`), check that its events arrive, then run the rest.
   - Rerun it for any `failed` or `mismatch` pages; pages already pointed are skipped.
   - A 429 from the gateway stops the run. Wait, then rerun with the printed `--page=...` list.
5. Likha's Meta Ads app: add incepxion.pro as the App Domain and add
   `https://incepxion.pro/ads_manager/meta/callback` as a valid OAuth redirect URI. `Connections::redirectUri()` now
   builds it at incepxion.pro.
6. **Repoint the Botcake chat blocks of Likha pages.** Each Likha page's Default Reply JSON API card still points at
   `https://likhaaitech.com/api/botcake/chat`. Once that DNS is gone, Botcake chats of those pages do not reach the
   app, so this must run after steps 1-2 and before likhaaitech.com goes away.
   - Run `botcake:repoint-chat --company=likha --dry-run` first. Check the page count, the `[On]`/`[Off]` per page and
     any `skipped` page (its Default Reply calls another site; it is left alone).
   - Then run one page: `botcake:repoint-chat --company=likha --page=<name>`. Expect `ok`, and check in Botcake that
     the page's Default Reply is still published (On) or unpublished (Off) as before. A `mismatch (Botcake published
     changed ...)` means Botcake's write moved the published flag: stop there and tell the owner.
   - Then run it without `--page`. Rerun it for any `failed` or `mismatch` pages; pages already pointed are skipped.
   - The run stops on its own at the first page whose published flag changed (it names the page; fix that page in
     Botcake before going on) and on a 429 from Botcake. Both print the `--page=...` list to resume with. A page whose
     published flag can't be read first is `failed` and not written.
   - Do not use `botcake:chat-setup` for this. It publishes the Default Reply and sets `chatbot.active` = 1, so a
     named page that is Off would be turned On, and `--all` covers every company's pages.
   - The nightly Botcake check reports a page as "elsewhere: likhaaitech.com" until it is rewritten.
7. Full `https://likhaaitech.com/...` links already saved in checklist text stay full links to the dropped address.
   Only bare `likhaaitech.com/...` text is rewritten. A one-off data replace can fix them if the owner wants.

## Not fixed

- Whether `POST /default_reply/content` keeps `is_published` was not tried against the real Botcake; the
  command checks it per page and reports a change as a mismatch (ops note 6), but it does not restore it.
- Saved full links to likhaaitech.com (ops note 7).
- **Follow-up (left alone in 378 by ruling): signature replay on page calls.** The page-transfer calls signed with the
  site secret (`GatewaySiteController`) sign `ts.body`, so a signed GET covers only `ts.`. There is no nonce, so a
  captured request (any path, the same company's secret) can be replayed within the 5-minute skew. The site reads
  (`SiteReadGuard`) already sign the method, path, query and actor and keep a one-time nonce; the page calls could do
  the same. This was there before 378 and needs a Forbeast change too.
