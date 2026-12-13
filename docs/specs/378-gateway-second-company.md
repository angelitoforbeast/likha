# 378: Forbeast gateway calls for a second company on one server

## Why

Likha moves onto the Incepxion server: one app, two companies. Incepxion is the server's default company
(APP_COMPANY), Likha the second, and likhaaitech.com points at the Incepxion server. A code survey found three
places where Likha's pages on the Forbeast gateway ("incepxionbot") break once Likha is not the server's default
company. Each one assumes the server's default company or the server's APP_URL.

## 1. Signed calls from Forbeast only try the default company's secret

**Where.** `GatewaySiteController::refused()` (page adopt, export, import, hold, release, activate) and
`SiteReadGuard::signed()` (the site-read API). Both check the HMAC with `ForbeastSite::secret()` as
`Company::current()`. Nobody is signed in on these requests, so that is the server's default company.

**Effect.** Likha's own secret (`company.likha.config.services.<gateway>.site_secret` / `forbeast_site.secret`,
`CompanyConfig::MOVED`) is never tried. Every Likha call answers 401.

**Fix.**
- With one active company (today) nothing changes: same code path, same order, no new query.
- With two or more active companies:
  - The request host picks the company: the active company whose address (`Company::url`, APP_URL for the default
    company, the `company.<slug>.url` row for the others) has the request's host, with or without `www.`. Only that
    company's secrets are tried.
  - If the host is no company's address, every active company's secrets are tried, all of them (no early exit,
    `hash_equals`). Exactly one company must match; none or two is 401.
  - The request then runs as the company whose secret matched (`Company::runAs`).
  - A signature made with one company's secret never reaches another company's data:
    - page calls: a Meta page id this server knows must be a page of the signing company, else 404 `unknown_page`;
    - site reads: the 368d B7 `companyOf()` rules still pick the company (signed `company` parameter, Page list,
      else the site), with the signing company as the site; a read that resolves to any other company is 404
      `company`. The nonce key and the envelope's `site` are the signing company.
- The host only chooses which secret is checked. It never grants anything: the signature must still match that
  company's own secret.

## 2. The gateway events URL and the nightly checks use the server's APP_URL

**Where.** `Gateways::eventsUrl()`, `ForbeastPageSetup::connect()` and `::retest()`, `ChatbotConnections::saveForbeast()`,
the Botcake "ours" check (`ChatbotConnections::blockStateFrom()`), the Botcake chat block URL
(`BotcakeChatBlock::block()`) and the chat block URL shown on the Chat setup screen (`ChatblastChatController`).

**Effect.** Every Likha page gets `token_status = error · Webhook points to likhaaitech.com`, which turns off
`ready()`, and with it auto-return from Botcake, bulk switch and the gateway picker. A manual re-test also rewrites the
webhook to incepxion.pro. The Botcake check calls Likha's chat block "elsewhere: likhaaitech.com".

**Fix.** Every callback URL of a page is built from the address of the page's company (`Company::siteUrl()`):
APP_URL for the server's default company (exactly today's value), else the company's `url` row (APP_URL when the
row is empty). A page with no company uses the current company. The screen URL uses the signed-in user's company.

## 3. OAuth redirects

Check whether any redirect URI is built from APP_URL; if so, build it from the current company's address.

## Constraints

- One company per server (today): behaviour and SQL unchanged. The existing one-company tests in
  `tests/Feature/Company/*` pass unchanged.
- Every fix has a test that fails before the change and passes after, with two companies: Incepxion the default,
  Likha the second company with its own site secret and address.

## Done when

- Tests: `tests/Feature/Company`, the gateway, chatbot and Forbeast tests, then the full suite (known base failures
  only: ExampleTest, ItemTableFitScriptTest, SharedPagesBasePinTest `/owner/private`).
- The result is in `docs/specs/378-gateway-second-company.result.md`: head SHA, each change as file:line, the tests
  that failed before and pass after, the suite counts, anything not fixed.
