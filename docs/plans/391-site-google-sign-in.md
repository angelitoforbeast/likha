# Plan 391: Gmail sign-in on the site; each account's Gmail, company and org place on the accounts screen

Base `239fe36d` (live). Branch `feat/391-site-google-sign-in`. Spec `docs/specs/391-site-google-sign-in.md` and
amendment 391-1 (Integrations card; Owner readiness check; S-391.E.1), which is local only.

## What the code has today (read before planning)

- `/login` (`LoginController`): email + password. Before the login: company active on this server (368c D6) and, while
  the identity switch is on, a deactivated person gets "Invalid credentials.". After: a CEO or Owner gets the 30-day
  remember and its second cookie; session regenerated; `redirect()->intended('/')`. The IP allow-list is not checked at
  sign-in: `allowed_ip` runs on every page after it (CEO and Owner exempt).
- `users.google_subject` (nullable, unique) from 379. Nothing on the site talks to Google; the bot verifies Google and
  calls `POST users/{id}/google` / `sign-in-google` with a subject. `google_email` sent by the bot is validated and
  dropped.
- The people admin: `/owner/users` (Owner, CEO and, while the switch is on, Admin; own company; password reset with
  `AccountRoles::mayActOn`), `/accounts/create` (create), `/assign-roles` (role only, CEO/Owner). The identity API's
  `People` already has the full edit rules (name, email, role; owner_taken, last_ceo, email_taken, mayActOn).
- A user's company is the app_settings row `company.user.<id>`; about 75 tables reference users.
- The bot's `SiteUser::fromAnswer` refuses a `user` with any key beyond the 8 contract fields, and 379/389 tests pin the
  answers' top-level keys (`['user']`, `['users', 'next_page']`).

## Design

### Storage (one migration, two nullable columns, no new table)
`users.google_email` (string 255, the verified Gmail of the linked Google account, lower case) and
`users.google_pending_email` (string 255, unique, lower case: the Gmail a manager set, waiting for its first sign-in).
Following 379's `google_subject` precedent (a column, not a table). Both INSTANT on MySQL 8.4; the unique index is an
INPLACE build on a small table. `down()` drops them. Every reader checks the columns exist, so the 379 tests (which do not
run this migration) see 379 as it was.

The change log is a log line `GMAIL_LINK_CHANGE` (actor id, target id, action, old and new masked, time), written for
every change: own link and unlink, a manager's set and clear, a first sign-in that links, and the identity API's link and
unlink. No new table (house rule); the users row's `updated_at` moves too.

### Google round trip (`App\Services\GoogleSignIn\*`, Laravel HTTP client only)
- `GoogleSignIn::configured()`: both `services.google_signin.client_id` and `.client_secret` (env
  `GOOGLE_SIGNIN_CLIENT_ID`, `GOOGLE_SIGNIN_CLIENT_SECRET`) are non-empty. Off: every `/auth/google/*` route 404s and no
  button is drawn.
- Start: a 40-character `state`, a `nonce` and a PKCE `code_verifier` (S256 challenge) in the session with the mode
  (`login` or `link` + the user id), the host and the time. Scopes `openid email`, `prompt=select_account`.
- Redirect URI: `https://<request host>/auth/google/callback`, only for a host that is one of the app's own
  (`Company::siteHosts()` + APP_URL's host, with or without `www.`); any other host 404s (no redirect URI is built from
  an untrusted Host header).
- Callback: the stored round trip is pulled (one use) and must match the state (`hash_equals`), the host and be under
  10 minutes old; Google's `error` → "Google sign-in was cancelled."; then the code is exchanged at
  `https://oauth2.googleapis.com/token` with the secret and the verifier (no redirects followed, timeouts, no retries).
- The ID token is verified by Google's `tokeninfo` endpoint (checks the signature) and then here: `iss`
  (accounts.google.com, with or without https), `aud` = our client id, `exp` in the future, `nonce` = ours, `sub`
  printable, `email_verified` true, `email` a valid address. Any failure: one generic refusal, nothing logged but a code.

### Sign-in rules (`GoogleSignIn\Matcher`)
Host companies = the active companies whose address is the request host; none matched → the server's own company.
1. An account with this subject: it must be of a host company, active (profile not Inactive), its company active on this
   server. Otherwise refused; never falls through to step 2.
2. No account has the subject: the one account of a host company with no subject whose pending Gmail equals the verified
   Gmail, or (when it has no pending Gmail) whose email equals it (case-insensitive). Exactly one → link (subject,
   google_email, pending cleared, logged), then the step 1 checks. Zero or several → refused.
3. Refused: "This Google account is not linked to an account here. Ask your CEO." Deactivated: "This account is
   deactivated. Ask your CEO." Inactive company: the /login text. Nothing is ever created.
4. Sign-in itself goes through the same code as `/login` after the password (shared `LoginController::finish`): the CEO
   and Owner 30-day remember, session regenerate, `intended('/')` (same-site only, no `next` parameter). The IP
   allow-list then applies to every page exactly as after a password sign-in.

### Profile (`/profile`, a Gmail card)
Shows Linked (masked Gmail), Pending (masked, "set by a manager; sign in with Google using it to link") or Not linked.
"Link Gmail" (POST `/auth/google/link`, CSRF) starts a `link` round trip for the signed-in person; the callback links only
for that same signed-in person and refuses a Google account linked to someone else ("This Google account is already
linked to another account."). "Unlink" (POST `/auth/google/unlink`). Buttons only when configured.

### Accounts screen (`/owner/users`, extended)
- New columns: Gmail state, Company (read-only), Org (level · team, link to `/org-chart#box-<id>` while the chart page is
  on).
- Per row "Edit" (only where `mayActOn` allows): name, email, role (the roles the viewer may give), Gmail. Saves through
  `PATCH /owner/users/{id}` (the identity API's `People::update`: same rules and messages as the bot) and
  `POST /owner/users/{id}/gmail` (set: pending Gmail, replaces a current link; clear: removes link and pending). Who: the
  viewers of the page (Owner, CEO, Admin while the switch is on), own company only (404 otherwise, the platform owner
  too), `mayActOn` per target. A Gmail already linked or pending on another account, or another account's email, is
  refused.
- Company: **read-only with a note** (C.2's second branch). Reason from the code: the company is the
  `company.user.<id>` row; "no activity yet" can't be read from one place (about 75 tables reference users, plus
  sessions, staff_events, caches of the company map), a move writes a person into a company the mover does not manage,
  and moves already have their own tool (CompanyMove). Any `company` field sent is ignored.

### Identity API (D.1)
Opt-in, like 389's `?org=1`: with `?gmail=1` (signed, as every query) the answers that carry `user` or `users` gain a
sibling key `gmail` (`{state: linked|pending|none, address: masked|null}`; for `users`, by id). Without it every answer
is byte-for-byte as now (the bot's strict parser and the pinned tests). `POST users/{id}/google` now also stores the sent
`google_email` (lower case) and clears a pending Gmail; both API link calls are logged.

### Integrations (amendment 391-1, `/owner/integrations`, Owner and CEO, own company)
A Facebook card: the company's Pages (`AdPages::pageList`, as spec 389), each with its gateway connection state from the
page_settings rows (`<gateway>.token_status`, connected yes/no), never a token. "Connect or reconnect Facebook" opens
`FORBEAST_CONNECT_URL` (https only) in a new tab; hidden when unset. No Meta or gateway call. Linked from `/owner/users`.

## Tests (each named after its case)
`tests/Feature/Google391/`: `GoogleButtonTest` (A.1), `GoogleSignInTest` (A.2), `ProfileGmailTest` (B.1),
`PendingGmailTest` (B.2), `AccountsScreenTest` (C.1, C.2), `IdentityGmailTest` (D.1), `IntegrationsTest` (E.1).
Google is faked with `Http::fake` (token and tokeninfo); stray requests are refused.

## Order
1. Spec (done), this plan.
2. Migration + `GmailLinks` (state, set, clear, link, log) + Google client + matcher + routes + login view + tests A.
3. Profile card + tests B.1; accounts screen + tests B.2, C; identity API + D; integrations + E.
4. Folders, then the full suite; re-record SQL pins only where the diff is this spec's reads.
5. Result, qa slice 391, screenshots.
