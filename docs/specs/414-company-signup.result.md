# 414 result: sign up with Gmail, create a company, platform approval

Branch `feat/414-company-signup`, built on `130dae54`. Not pushed, merged or deployed. Plan:
`docs/plans/414-company-signup.md`. Amendment 414-1 (Industry on the company profile) is part of this result; its text
is saved, not committed, at `C:/mira/mira/projects/likha/handoff/414-company-signup/AMENDMENT-1.md`.

Commits, oldest first:
- `9dce291c` docs(specs): the spec;
- `8f5de466` docs(plans): the plan and the company-model findings (step 1);
- `ce7b59c9` test(signup): the 414 tests first; the 391 "unknown Gmail" cases now reach the form;
- `4c6b4be6` feat(platform): the platform admin list, the first admin seeded, `platform:admins`;
- `575dcf94` feat(company): 414-1 company profile settings (Industry, Business type suggestion, profile), Owner/CEO screen;
- `69c1db86` feat(signup): "Create your company" after Google, the waiting page, `/platform/companies`;
- `00872d04` feat(site-identity): the five signed API routes;
- `0efe00ee` fix(platform): the platform screen stacks rows as cards on phones;
- `5d8750bf` feat(site-identity): signup 422 answers carry the field errors;
- this result file.

## Step 1: can the company model hold a company made at runtime? Yes

Since amendment 368-1 a company is a set of `app_settings` rows (`company.<key>.name`, `.url`, `.ref_prefix`,
`.config.*`, `.active`), users carry `company.user.<id>`, pages carry their `site` / `company` page setting, and every
company-scoped read goes through `Company::scope` / `scopeHost` / `UserCompanies::scope` / `CompanySetting`. None of it
is a fixed list when `APP_COMPANY_ROWS` is on, so the stop condition did not apply. Two limits shape the approval (see
ruling 1).

## What was built

| Where | What |
|---|---|
| Google callback (391) | Login mode only, after the existing checks: a Google account that **no** account has (its subject, or the address as email, linked Gmail or pending Gmail, in any company) is not signed in; its verified subject and Gmail go into the session (`company_signup_414`, 1 hour, session id regenerated) and it is sent to `/signup/company`, or to `/signup/status` when it already has a request. A known Gmail signs in exactly as before; on the first sign-in after approval it gets "Your company <name> is approved. Welcome!" once. |
| `/signup/company` (GET, POST) | "Create your company": Company name (required, 80), Logo (optional), Industry, Business type, "Your industry" (only for Other, 60), Short profile (optional, 500), "Send for approval". The Gmail shown is the one Google verified; it is never read from the form. Standalone page with inline CSS: no CDN, nothing loaded from outside. |
| `/signup/status` | Pending: "Waiting for approval" with the request (logo, name, Gmail, industry, type, profile, when) and "Cancel request". Rejected: "Your request was not approved" with the reason and "Send a new request". Approved: "sign in with Google". |
| `/signup/cancel`, `/signup/logo` | Cancel (frees the Gmail; back to `/login`). The person's own logo, served safely (below). |
| Pending person | Has no account and no session login, so every other page answers as to a guest (redirect to `/login`, or 401/403/404). The test walks every GET route that needs `auth`. |
| `/platform/companies` | Platform admins only, **404 for everyone else** before any other check (`PlatformAdminOnly`). Pending requests (logo, company + profile, Gmail, Industry, Business type, Sent) with Approve (confirm) and Reject with a required reason; Companies (name, key, state, industry, business type, Owner account); Decided requests (newest 50, with reasons); Platform admins (Remove, never the last; "Add platform admin" by an existing account's email). Phones: each row becomes a card. |
| `/company/profile` (amendment 414-1) | Owner and CEO of the signed-in person's own company only (403 for other roles): Industry, Business type, Your industry, Short profile. |
| Platform admins | `app_settings` row `platform.admin_user_ids` (JSON list of user ids). Migration `2026_12_17_414000_seed_platform_admins` adds `[1000000001]` when that user exists, else the existing `platform.owner_user_id`, else nothing; it never overwrites a list that exists. An admin counts only while the account exists, is not Inactive and its company is active. Add / remove under a row lock; removing refuses when no usable admin would remain ("The platform must keep at least one platform admin."). Console: `php artisan platform:admins [--add=<id>] [--remove=<id>]`. Logged as `PLATFORM_ADMIN_ADDED` / `PLATFORM_ADMIN_REMOVED`. |
| Requests | `app_settings` rows `signup.request.<sha1(gmail)>.<n>` with a JSON value {gmail, subject, name, business_type, industry, industry_other, profile, logo, status, reason, created_at, decided_at, decided_by, company, user_id, via}. No new table (owner's lean-schema rule). The id in URLs and the API is the row id. One pending per Gmail (checked, and the key collides on a race). Statuses: pending, approved, rejected, cancelled. Logged as `COMPANY_SIGNUP_REQUESTED` / `_APPROVED` / `_REJECTED` / `_CANCELLED` without the Gmail. |
| Rate limits | `POST /signup/company` 10 per hour per address (`throttle:10,60`, 429) and 5 requests per Gmail per day (refused with "Too many requests for this Gmail today. Try again tomorrow."); cancel 30 per minute; approve/reject 60 per minute; admin changes 30 per minute. |
| Logo | Optional; PNG, JPG or WebP judged by the bytes (not the name or the browser's type), at most 1 MB and 4000 px a side, then re-encoded by GD to a PNG of at most 512 px (drops any script, metadata or polyglot payload). Stored on the private `local` disk as `signup-logos/<40 random>.png`, never under `public/`. Served only through `/signup/logo` (the person's own) and `/platform/companies/{id}/logo` (admins) with `image/png`, `nosniff`, `Content-Security-Policy: sandbox`, `private, no-store`. Refused: "The logo must be a PNG, JPG or WebP picture of at most 1 MB." |
| Untrusted text | Names, profile, other-industry text and reasons are stripped of control characters, length-checked and printed with `{{ }}` (escaped) everywhere; a `<b>` in a name shows as text (tested). |

## How a new company is made, and why it is isolated

Approve (web or API) runs in one transaction, with the request row locked and still pending:

1. Refuses unless `APP_COMPANY_ROWS` is on **and** two or more companies are already active (ruling 1), or if the Gmail
   got an account meanwhile ("This Gmail is already used by an account.").
2. Key: `Str::slug(ascii(name))`, at most 16 characters (the narrowest company column is 20), starts with a letter
   (else `co-`), not a reserved word, `-2`, `-3`... when taken (`Likha` -> `likha-2`; `!!!` -> `company`).
3. Rows: `company.<key>.name`, `.url` (= the server's own APP_URL, ruling 2), `.ref_prefix` (upper-case key, 10),
   `.signup_request` (the request id), `.settings.own_only` = 1 (it never falls back to the server company's plain
   settings), the profile rows (`company.<key>.industry`, `.industry_other`, `.business_type`, `.company_profile`,
   `.company_logo`), then `.active` = 1.
4. Owner account: email = the Gmail, name = the part before `@`, a random 64-character password that is never shown (no
   password sign-in in practice), role **Owner**, status Active, tagged `company.user.<id>` = `<key>`, Google subject and
   Gmail linked (`GmailLinks::link`, action `signup_approved`). They sign in with Google and add users at
   `/accounts/create` as today, in their own company.

Isolation comes from the existing model, not from new code: the company has no pages, so `Company::scope` gives it
`1 = 0` on every page-scoped table; its users are only its own; its settings are its own rows. `NewCompanyWalkTest`
makes a company through the real approval path, signs in as its Owner and calls **every GET route** (id routes with
Likha's and Incepxion's ids; 300+ calls) over rows seeded for both companies: no 500, and no marker of either company
that is not also shown to the other existing company. Eleven pages show values of both Likha and Incepxion to every
company (Boardroom agents, chatbot sequences and flow field names, Chatblast campaign/sequence data,
`/order-encode/final`): these are shared by design or the known gaps on spec 381's allow list, not something a new
company gets that the others do not. They are listed in "Not done".

## Identity API (379 signing, under `/api/gateway/site/identity/`)

Same guard as the other routes: off (404) unless `site_identity.enabled` = 1, HMAC-signed, the signer binding. Errors
are `{"error": "<code>", "message": "..."}`; a 422 from sign-up adds `"errors": {"<field>": "<message>"}`.

`request` object (all five routes):

```json
{"id": 123, "status": "pending|approved|rejected|cancelled", "company_name": "Glow Salon",
 "gmail": "owner@gmail.com", "business_type": "orders|appointments", "industry": "salon_spa"|null,
 "industry_other": "Pet grooming"|null, "profile": "..."|null, "has_logo": true,
 "created_at": "2026-12-17T01:00:00+08:00", "decided_at": null, "reason": null, "company": "glow-salon"|null}
```

| Route | Actor | Body / query | 200 | Errors |
|---|---|---|---|---|
| `POST signup/company` | 0 (the bot, for a Gmail it verified with Google) | `google_subject`, `gmail`, `name`; optional `business_type`, `industry`, `industry_other`, `profile`, `logo_base64` | **201** `{"request": {...}}` | 409 `account_exists`, 409 `request_pending`, 422 `invalid` (+`errors`; also the per-Gmail daily limit), 403 for a person's actor |
| `GET signup/status?gmail=` | 0 | `gmail` | `{"request": {...}}` (the newest) or `{"request": null}` | 422 `invalid` |
| `GET platform/companies` | a platform admin | | `{"requests": [newest first], "companies": [{"slug","name","active","business_type","industry","owner_user_id"}, ...] (server company first), "admins": [{"id","name","email"}]}` | 404 `not_found` for anyone else; 403 for actor 0 |
| `POST platform/companies/{id}/approve` | a platform admin | | `{"request": {...}, "company": {slug, name, active, business_type, industry, owner_user_id}}` | 404 `not_found`, 409 `not_pending`, 409 `account_exists`, 409 `cannot_approve` (ruling 1) |
| `POST platform/companies/{id}/reject` | a platform admin | `reason` (required, 500) | `{"request": {...}}` | 404, 409 `not_pending`, 422 `invalid` |

The bot never sends a password; the site makes the account. `logo_base64` follows the same checks as an upload.

## Release settings (both servers, same values)

| Setting | Why |
|---|---|
| `GOOGLE_SIGNIN_CLIENT_ID`, `GOOGLE_SIGNIN_CLIENT_SECRET` (server `.env`) | Sign-up starts at Google sign-in. Without both, `/signup/*` and `/auth/google/*` are 404 and nothing changes. |
| `APP_COMPANY_ROWS=true` and two or more active companies | Approve refuses otherwise (ruling 1). On a one-company server requests can be made and rejected, not approved. |
| `site_identity.enabled` = 1 (app_settings) | Only for the bot's five routes; already the 379 switch. |
| Migration: `php artisan migrate --path=database/migrations/2026_12_17_414000_seed_platform_admins.php --force` | Seeds the first platform admin. The Likha hook does not migrate. Then `php artisan platform:admins` should list 1000000001 on Likha. Where user 1000000001 does not exist it seeds `platform.owner_user_id` if set, else nothing: then add one with `platform:admins --add=<id>`. Check the list on both servers after the migration. |

Redirect URIs on the Google OAuth client (unchanged from 391; sign-up uses the same callback):
- `https://likhaaitech.com/auth/google/callback`
- `https://incepxion.pro/auth/google/callback`
- only if served at `www.`: `https://www.likhaaitech.com/auth/google/callback`, `https://www.incepxion.pro/auth/google/callback`.

## Rulings made here (please confirm)

1. **Approval needs rows on and 2+ active companies already.** Turning a one-company server into a two-company one flips
   `Company::hidesUnowned()` (D9) and is guarded by `company:activate`'s scan of every order (`CompanyOwnTags`); that
   must not run from a web click. So approval refuses with "This server serves one company..." until the server is
   already multi-company. Today each live server serves one company, so **approval will refuse on both until one is
   activated by hand**.
2. **A new company's address is the server's own APP_URL**, so its Owner signs in there (spec 378 one-address rule).
3. **Requests are app_settings JSON rows**, admins a JSON row. No new table.
4. **After a rejection the person may send a new request; cancel frees the Gmail.** Approved: the Gmail now has an
   account, so it signs in.
5. **The new account's role is Owner** (spec 385), named after the Gmail's local part; the Owner can rename it.
6. **"Signed requests"**: on the web, the Gmail comes only from Google's verified token held in the session; on the API,
   from the 379 HMAC signing with actor 0.
7. **Industry and business type are not added to `CompanySetting::KEYS`** to stay clear of spec 412 (which adds
   `business_type`). `CompanyProfile` writes the same key 412 reads (`company.<key>.business_type`, or the plain key for
   the server's company while it is alone).
8. **Each approved company adds about 22 scheduled entries** (the per-company commands in `routes/console.php`).
9. **391 behaviour changes for an unknown Gmail**: it now gets the sign-up form instead of "This Google account is not
   linked...". A known Gmail is refused or signed in exactly as before. Three 391 tests were changed for this.
10. **The login page has one new line** under the Google button: "New company? Sign in with Google to create it; a
    platform admin approves it." (only when Google sign-in is on).

## Tests

New: `tests/Feature/Signup414/` (42 tests, 930 assertions): `SignupFlowTest` (15), `PlatformCompaniesTest` (11),
`SignupApiTest` (7), `IndustryTest` (8), `NewCompanyWalkTest` (1). Changed: `Google391/GoogleSignInTest` A_2,
`PendingGmailTest` B_2, `ProfileGmailTest` B_1 (unknown Gmail -> the form), `SiteIdentity/IdentityContractTest` (the
five routes in the contract list), `Company/381/route-allow-381.php` (`platform/companies/{id}/logo`, admins only).
Google is faked with `Http::fake`; no test calls a real server.

| Suite | Base `130dae54` | Head |
|---|---|---|
| Full suite, 12 in parallel (`C:/tools/likha-prun.sh`) | 418 units, 10,735 tests counted; 25 units nonzero, 20 of them Chatblast units that crashed mid-run (exit 127, no result) | 419 units, 11,193 tests; 3 units nonzero (clean run, `suite414-head2`) |
| Base Chatblast rerun on its own (262 files) | 1 failure: `SequencePoolThroughputTest` BP_2_H (known) | the whole folder passes in the clean run |
| Failing | ExampleTest, ItemTableFitScriptTest, MarketingSummaryPerfTest S_395_1 / S_395_3, Read395PinTest daily-ceo (known); AstraReplayCommandTest S_31_3, AstraAddressRulesTest S_26_18, SiteReadLimitsTest 357_12 (timing); SequencePoolThroughputTest BP_2_H (known) | ExampleTest, ItemTableFitScriptTest, MarketingSummaryPerfTest S_395_1 / S_395_3, Read395PinTest daily-ceo: all on the known list |
| First head run (shared the machine with screenshots and 414 runs) | | 7 more failures, all timing or chat-file 404s from the shared disk (BigBroadcast S_167_1, AiProviderPool S_150_F3, TestTab S_091_1, GatewaySendStalls S_383_A_4, 368c4 AdPagesUpload S2, 368f 3, 368f one-company SQL). Each passes alone and in the clean run. |
| `tests/Feature/Signup414` | n/a | 42 / 42 |
| `Google391`, `SiteIdentity`, `Owner385`, `Auth`, `Company/381` route walk, `CompanyScanTest` (run alone) | pass | 49/49, 168/168, 28/28, 58/58, 1/1, 6/6 |
**New failures against `130dae54`: none.**

`npm run build`: passes (vite, 53 modules).

Screenshots (local headless Chrome, outside requests blocked by `--host-resolver-rules`, made-up data), in
`C:/Users/Forbeast/AppData/Local/Temp/claude/2e760ef270dbe960/2fb52c53-4be0-43eb-aa8a-499578a21e95/scratchpad/shots414/`:
`414-form-1440.png`, `414-form-390.png`, `414-waiting-1440.png`, `414-waiting-390.png`, `414-platform-1440.png`,
`414-platform-390.png`. The pages were rendered by the app in a test and opened as files rather than through
`php artisan serve`, so the Google round trip could stay faked; the site layout's CDN scripts were removed from the copy
and the built CSS used instead. Headless Chrome on Windows will not go below about 500 px wide, so the 390 shots are a
390 px frame, cropped.

## Not done / follow-ups

- **Activating the first second company on a live server** (ruling 1) is by hand: `company:activate` with its scan.
- **Shared pages** seen by every company (found by the walk): `/boardroom/api/agents`, `/boardroom/api/bootstrap`
  (Boardroom has no company key: 381 known gap), `/chatbot/sequences`, `/chatbot/sequences/{id}`, `/chatbot/sequences/{id}/subscribers`
  (sequences are shared since 368b; the subscriber list shows other companies' page names), `/chatbot/flows/{id}/graph`
  (field names shared by design), `/chatblast/campaigns/data`, `/chatblast/sequence/data`, `/order-encode/final`. A new
  company sees them the same as Likha and Incepxion do today.
- **No email or chat message on approval**: the notice is shown at the next Google sign-in, as the spec asks.
- **The logo is stored, not yet shown** anywhere but the request and the platform screen (the site has no company logo
  slot).
- **Spec 412 merge**: if 412 lands first, `business_type` will be in `CompanySetting::KEYS`; `CompanyProfile` reads and
  writes the same key, so only the import line may conflict.
