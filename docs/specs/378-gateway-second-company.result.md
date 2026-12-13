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
- It reports `<co>: N ok, N mismatch, N already, N failed.` and exits with code 1 when any page failed or
  mismatched. It is safe to rerun.
- At the default 500 ms sleep, 109 Likha pages take about 1-2 minutes.

**Other places checked for Likha's own host**
- CORS: there is no `config/cors.php` and no Sanctum.
- Session cookie: `SESSION_DOMAIN` is env and per server. Left unset (null), the cookie is host-only for incepxion.pro.
- Mail: there are no Mail or Notification classes. Links in queued jobs stay at APP_URL, which is correct per ruling 4.
- No PHP or Blade file names likhaaitech.com, apart from `database/companies.php`.
- The read API site and the fee and cache keys are fixed above.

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

### Existing tests changed (two-company cases only; the one-company tests are unchanged)

- `tests/Feature/Company/368d/B/SiteReadNamesCompanyTest.php` b7 #1, #2: Incepxion's reads are signed with its own
  secret at its own address. New assertions check that Likha's secret naming Incepxion is 404 `company`.
- `tests/Feature/Company/368c/S2/SiteReadCompanyTest.php` #26: the same rule.
- `tests/Feature/Company/368e/M/Review2MinorsTest.php`: the cherry-picked clock fix.

### Runs

**Folders at `e83f446e` (final code)**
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
2. Set `company.likha.url` to `https://incepxion.pro` (an app_settings row).
3. In Forbeast, change the site row of `likha` to https://incepxion.pro, with the same site secret. Forbeast's
   outbound calls for Likha (transfers, reads) go there.
4. Run `forbeast:repoint-webhooks --company=likha --dry-run`. Expect 109 gateway pages. Then repoint, either one
   page at a time (`--page=<name or id>`) or all at once without `--page`. Rerun it for any `failed` or `mismatch`
   pages.
5. Likha's Meta Ads app: add incepxion.pro as the App Domain and add
   `https://incepxion.pro/ads_manager/meta/callback` as a valid OAuth redirect URI. `Connections::redirectUri()` now
   builds it at incepxion.pro.
6. **The Botcake chat blocks of Likha pages are the biggest open risk.** Each Likha page's Default Reply JSON API
   card still points at `https://likhaaitech.com/api/botcake/chat`. Once that DNS is gone, Botcake chats of Likha
   pages that use Botcake will not reach the app.
   - "Fix chat block" per page rewrites the block at incepxion.pro.
   - Do not use `botcake:chat-setup --all`. It has no `--company`, and it turns every page On (`turnOn` sets
     chatbot.active = 1).
   - A dedicated `--company` repoint that keeps each page's On/Off would be a follow-up. That needs the owner's go.
   - The nightly Botcake check will report these pages as "elsewhere: likhaaitech.com" until they are rewritten.
7. Full `https://likhaaitech.com/...` links already saved in checklist text stay full links to the dropped address.
   Only bare `likhaaitech.com/...` text is rewritten. A one-off data replace can fix them if the owner wants.

## Not fixed

- The Botcake chat block repoint (ops note 6) is not automated. It can be a follow-up command like
  `forbeast:repoint-webhooks`.
- Saved full links to likhaaitech.com (ops note 7).
