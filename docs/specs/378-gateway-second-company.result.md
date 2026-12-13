# 378 result

Branch `feat/378-gateway-second-company`, based on `ffbe52f9` (live). Nothing was pushed or deployed. The head SHA is
the commit that adds this file; see `git log -1`. The code is complete at `051679d5`.

## Changes

### 1. Signed calls from Forbeast (page calls and site reads)

- `app/Support/Company.php:770` `several()`: returns true when two or more companies are active. With
  APP_COMPANY_ROWS off it reads no rows.
- `app/Support/Company.php:780` `ofRequestHost()`: returns the one active company whose address has the request
  host (with or without `www.`). It returns null when no company has that host, when two companies share it, or
  when the server has one company.
- `app/Http/Controllers/GatewaySiteController.php:51` `callAction()`: every action (adopt, export, import, hold,
  release, activate) is checked first. When two or more companies are active, the action then runs as the company
  that signed (`Company::runAs`). The six actions no longer call `refused()` themselves; they take `$this->raw`.
- `app/Http/Controllers/GatewaySiteController.php:150-208` `refused()` and `secrets()`:
  - One company: the same loop as before.
  - Two or more companies: the host company's secrets are tried. When the host maps to no company, every active
    company's secrets are tried. All of them are compared with `hash_equals` and no early exit, and exactly one
    company must match; otherwise the answer is 401.
  - A Meta page id this server knows must be a page of the signing company. Otherwise the answer is 404
    `unknown_page`, and that includes a page of no company (D9).
- `app/Http/Middleware/SiteReadGuard.php:188-212` `signed()` and `roots()`: the same choice of company. The match
  carries the company with it.
- `app/Http/Middleware/SiteReadGuard.php:79-81`: the signing company is the site for the nonce key and the envelope.
- `app/Http/Middleware/SiteReadGuard.php:116`: `companyOf()` (368d B7) still picks the company, with the signer as
  the site. A read that resolves to any other company answers 404 `company`.

### 2. Callback URLs and the "ours" checks

- `app/Support/Company.php:796` `siteUrl()`: for the server's default company it returns APP_URL, byte for byte as
  before. For any other company it returns the company's `url` row, or APP_URL when that row is empty. With one
  company it always returns APP_URL.
- `app/Support/Company.php:805` `siteUrlOf($page)`: `siteUrl()` of the page's company. A page with no company uses
  the current company.
- `app/Services/Chatbot/Gateways.php:89-91` `eventsUrl($gateway, ?$page)`.
- `app/Services/Chatbot/ForbeastPageSetup.php:87` (`connect`, the PUT of the webhook) and `:135` (`retest`, the
  nightly and manual re-test).
- `app/Services/Chatbot/ChatbotConnections.php:368`: the webhook check in `saveForbeast`.
- `app/Services/Chatbot/ChatbotConnections.php:435`: the Botcake "ours" check (`blockStateFrom`). `$page` is passed
  through `blockState`, `takeover`, `takeoverFrom` and `guard` (lines 170, 212, 300, 312, 316, 425-466).
- `app/Http/Controllers/ChatbotController.php:773, 832`: On and + Page pass the page to `guard()`.
- `app/Services/BotcakeChatBlock.php:49, 79, 87`: the chat block URL comes from the page's company.
- `app/Http/Controllers/ChatblastChatController.php:148`: the chat setup screen shows the signed-in company's
  address.

### 3. OAuth redirects

Nothing to change. The only redirect URI is Meta Ads: `app/Services/MetaAds/Connections.php:50`
`redirectUri() = Company::url() . '/ads_manager/meta/callback'`. That is already the current (signed-in) company's
address, and `appDomain()` (line 45) is built the same way. The repo has no other OAuth client.

## Tests

### New tests that fail before the change and pass after

All of them are in `tests/Feature/Company/378/`. Incepxion is the server's default company and Likha is the second
company, with its own address and its own site secrets on both gateways. Run against `ffbe52f9`'s `app/`, 15 of the
18 fail. The 3 that pass are "the default company works as before" guards.

- `GatewaySiteSecondCompanyTest`:
  - `likhas_own_secret_on_likhas_address_runs_as_likha`
  - `a_host_of_no_company_tries_every_active_company`
  - `one_companys_secret_never_reaches_another_company`
  - `a_secret_two_companies_share_is_refused_without_a_host`
- `SiteReadSecondCompanyTest`:
  - `likha_reads_on_its_own_address_with_its_own_secret`
  - `a_host_of_no_company_tries_every_active_company`
  - `one_companys_secret_never_reads_another_companys_data`
- `CallbackUrlSecondCompanyTest`:
  - `events_url_is_the_pages_company_address`
  - `nightly_retest_of_a_likha_page_accepts_its_own_webhook`
  - `a_likha_page_whose_webhook_points_at_the_server_address_is_not_ours`
  - `connect_writes_the_likha_address_as_the_webhook`
  - `saving_a_likha_token_whose_webhook_is_already_likhas_asks_nothing`
  - `botcake_chat_block_points_at_the_pages_company`
  - `botcake_ours_check_reads_the_likha_block_as_ours`
  - `chat_screen_shows_the_signed_in_companys_address`

### Existing tests changed (for the reviewer)

These are two-company cases only. The one-company tests are unchanged and pass.

- `tests/Feature/Company/368d/B/SiteReadNamesCompanyTest.php`, tests b7 #1 and #2: before, the server's (Likha's)
  secret read Incepxion's data through `company=incepxion` or `pages=2001`. That is exactly what spec 378 forbids.
  Incepxion now has its own secret, and its reads are sent to incepxion.pro signed with it. New assertions check
  that Likha's secret naming Incepxion is 404 `company`.
- `tests/Feature/Company/368c/S2/SiteReadCompanyTest.php` #26: the same rule. Incepxion's read is signed with
  Incepxion's own secret. In this fixture APP_URL (incepxion.pro) is both the default company's (Likha's) address
  and Incepxion's url row. `ofRequestHost()` therefore treats a shared host as no company, and the signature
  decides.

### Runs

- `tests/Feature/Company/378`: 18 tests OK. `tests/Feature/Company/368d`: 118 OK. `tests/Feature/SiteRead`: 168 OK.
  `tests/Feature/Company/368c/S2/SiteReadCompanyTest.php`: OK.
- Full suite (`likha-prun.sh`, 12 jobs) at `051679d5`: 10124 tests, 8 failures, 0 errors, 28 skipped.
  - The 3 known base failures: ExampleTest, ItemTableFitScriptTest, SharedPagesBasePinTest `/owner/private`.
  - `Company/368e/M/Review2MinorsTest::test_r2_the_followup_command_fails...` also fails on `ffbe52f9`'s `app/`, so
    it is not from this change.
  - Under parallel load only, and passing when rerun on their own: AdPagesUploadTest (2), JntCompanyGapsTest C3 and
    AdsManagerUploadCharacterizationTest. In the first full run (before `051679d5`) they passed, and
    NightRun AstraReplay failed instead; it also passes on its own.
- The scan test (`CompanyScanTest`, no request host or APP_URL outside the Company helper) passes. The host is read
  only in `Company::ofRequestHost()`.

## Not fixed, or found along the way

1. **Adopt of a new page by Likha.** A page that Forbeast adopts with Likha's secret is created as Likha
   (`runAs`), but it gets no `site/company` row. With two companies, D9 makes it a page of no company: Likha staff
   won't see it, and later signed calls for it answer 404. Tagging it as the signer's company on adopt would be a
   new behaviour, so I left it for the owner to decide.
2. **`GatewayPageValuesController`** (`/api/gateway/pages/{id}/values`, flow codes) checks the page's own webhook
   secret. That works for Likha pages, but the call does not run as the page's company. It was not in the survey;
   it is worth a look before Forbeast edits Likha botfields.
3. **Links written by queued work** (`url('/checklist')` in `AiFollowups`, `url('/chat')` in
   `ChecklistAiFollowupController` and others) use the request or console root. In a job that root is APP_URL,
   so Likha's messages would link to incepxion.pro. These are links, not callbacks, so I left them.
4. **Server-wide on purpose:** `ChatbotSequences::site()` (a cache key from APP_URL) and `site_read.actors` (one
   app_settings row).
5. **Before the move**, Likha's own site key and secret rows (`company.likha.config.services.forbeast_site.*`,
   `services.incepxionbot.site_*`) must exist on the Incepxion server, from `company:import-env`. Without them
   Likha has no secret and every signed call for Likha still answers 401.
