# Plan 414: sign up with Gmail, create a company, platform approval

## Step 1, the investigation: can a company be created at runtime?

Yes. Since amendment 368-1 a company is app_settings rows, not code (`config/company.php`, `database/companies.php`:
"a new company is new app_settings rows"). `ManyCompaniesTest` already runs a third company (`acme`) made of rows only.

What a company is, and what a new one needs:

| Piece | Where | New company |
|---|---|---|
| Listed | `company.<slug>.name` (`Company::companies()`, `valid()`) | written on approval |
| Active on this server | `company.<slug>.active` = 1 (`Company::active()`, only while `APP_COMPANY_ROWS` is on) | written on approval, last |
| Address | `company.<slug>.url`; `host()` gives the slug as the key when the address is the server's own (spec 378) | the server's own address (APP_URL), so the key is the slug and sign-in at that host finds it (`signInCompanies`) |
| Order reference prefix | `company.<slug>.ref_prefix` | the slug in capitals, at most 10 |
| Own settings only | `company.<slug>.settings.own_only` = 1 (spec 372 Q2) | written, so it never falls back to the server company's plain settings (Meta ad accounts, night-run times, ...) |
| Credentials | `company.<slug>.config.*` (`CompanyConfig`); a non-default company never borrows the default's | none: every service stays off for it until its own keys are set |
| Users | `company.user.<id>` = slug (`Company::ofUser`, `UserCompanies`) | the Owner's row |
| Pages | `page_settings` site/company rows | none at first: `Company::scope` for a company with no pages is `1 = 0` |
| host_scope tables | `Company::scopeHost`: `host_scope = <slug>` | nothing of anyone else's matches; the slug is at most 20 characters (the narrowest host_scope column) |
| Business type (spec 412, not merged here) | `company.<slug>.business_type` (`CompanySetting::writeKey` for a non-default company) | written as 412's `BusinessType::set` would |
| Background work | `Company::forEachActive` and the per-company schedule in `routes/console.php` | it gets its ~22 schedule entries like any active company; each finds no pages or keys |

Two limits found, handled without a redesign:

1. `active()` lists only the default company while `APP_COMPANY_ROWS` is off. Approval refuses on such a server.
2. Activating a company on a server with ONE active company flips D9 (`hidesUnowned()`): every untagged page of the
   server's company would belong to no company. `company:activate` guards that with `CompanyOwnTags::missing()`, which
   scans every order: too heavy for a web click. Approval therefore refuses unless two or more companies are already
   active (production: Incepxion and Likha on one app). Adding a third then changes nothing for the first two.

So the stop condition does not apply. Build.

## Storage (no new table)

Following the precedents of the company rows themselves (368-1) and `platform.owner_user_id` (379): app_settings rows.

- `signup.request.<sha1(gmail)>.<n>`: one row per request, JSON value (gmail, Google subject, company name, profile,
  business type, logo file, host, status pending/approved/rejected/cancelled, reason, times, decided by, company slug,
  user id, notified). Its app_settings id is the request id. `<n>` is the Gmail's request number: the unique key on
  app_settings.key makes two concurrent requests of one Gmail collide (one pending request per Gmail, race-safe).
- `platform.admin_user_ids`: JSON list of user ids. Seeded by a migration with 1000000001 when that user exists, else the
  `platform.owner_user_id` row, else empty (the `platform:admins --add=<id>` command sets one).
- Logo: re-encoded to PNG with GD (any payload dropped), max 1 MB upload, jpeg/png/webp only, 512 px max side, stored on
  the private `local` disk under `signup-logos/`, served by a controller (requester's session or a platform admin) with
  `Content-Type: image/png`, `nosniff`, `no-store`.

## Flow

1. `GoogleSignInController::callback`, login mode: a verified Google account that matches no account at all (subject,
   email, linked Gmail or pending Gmail of any company) no longer gets "not linked": its subject and Gmail go into the
   session (`CompanySignup::SESSION`, 30 minutes) and the browser goes to `/signup/company` (or `/signup/status` when a
   request exists). Every known account signs in exactly as before.
2. `/signup/company` (GET form, POST store; throttled per IP and per Gmail): name, logo, profile, business type. The Gmail
   comes only from the session, never from the form.
3. `/signup/status`: pending (request + Cancel), rejected (reason + send a new request), approved (sign in with Google).
   A pending person has no account, so every other page sends them to `/login`.
4. `/platform/companies` (auth, allowed_ip, platform admins only; 404 for everyone else): pending requests with Approve /
   Reject (reason), the companies, and the platform admins (add by email, remove, never the last).
5. Approve: one transaction: company rows (active last), the Owner account (Gmail as email, Google subject linked, random
   unusable password, role Owner, company row), the business type, the request marked approved. Next Google sign-in:
   a one-time "approved" message.
6. Identity API under `/api/gateway/site/identity/` (SiteIdentityGuard): `POST signup/company` and `GET signup/status`
   (actor 0), `GET platform/companies`, `POST platform/companies/{id}/approve|reject` (actor must be a platform admin,
   else 404).

## Code

- `app/Support/PlatformAdmins.php`, `app/Services/CompanySignup/{CompanySignup,SignupRequests,SignupLogo,NewCompany}.php`
- `app/Http/Controllers/CompanySignupController.php`, `app/Http/Controllers/PlatformCompaniesController.php`, API methods
  in `SiteIdentityController`
- views `resources/views/signup/{form,status}.blade.php`, `resources/views/platform/companies.blade.php`
- migration `2026_12_17_414000_seed_platform_admins.php`, command `platform:admins`
- `GoogleAccounts::known()`, the callback branch

## Tests (tests/Feature/Signup414, Google faked as in 391)

Unknown Gmail to form to pending; pending sees only the waiting page; approve creates an isolated company (route walk
as its Owner over every GET route with both companies' rows seeded: no seeded value of Likha or Incepxion in any answer);
reject; one Gmail one company (and a known Gmail never gets the form); non-admins 404; last admin can't be removed;
identity API routes; untrusted input (logo type, size, SVG, names as text).
