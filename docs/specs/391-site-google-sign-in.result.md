# 391 result: Gmail sign-in on the site; each account's Gmail, company and org place on the accounts screen

Branch `feat/391-site-google-sign-in`, built on `239fe36d` (live). Not pushed, merged or deployed. Plan:
`docs/plans/391-site-google-sign-in.md`. Amendment 391-1 (local, not committed: the Integrations card, a check that an
Owner signed in with Gmail can run the company, story S-391.E.1) is part of this result.

Commits, oldest first:
- `a72f6a6d` docs(specs): the spec;
- `2f09170c` docs(plans): the plan;
- `fb63ba43` feat(auth): Sign in with Google on /login (off until both keys are set), the Gmail columns, first sign-in link by email (A.1, A.2);
- `135d6fb8` feat(profile): the Gmail card: link your own Gmail through Google, unlink, see a pending Gmail (B.1);
- `af63d34e` feat(accounts): `/owner/users` shows Gmail, company (read-only) and org place; edit name, email, role and Gmail in your own company (B.2, C.1, C.2);
- `6e28827e` feat(site-identity): `?gmail=1` adds the Gmail state beside `user` and `users`; API links keep the Gmail and are logged (D.1);
- `d5ff02ca` feat(owner): 391-1 Integrations (E.1);
- `b0555544` refactor(auth): the Google sign-in host checks live in the Company helper (CompanyScanTest);
- `6346c306` test(company): re-record the one-company SQL pins for `/owner/users`;
- `bc95a71b` feat(auth): the login page fits a phone; the migration test;
- this result file, slice 391 in `qa/stories.md` and the screenshots.

## What changed

| Where | What |
|---|---|
| `users` (migration `2026_12_16_391000_add_google_email_columns_to_users`) | Two nullable columns: `google_email` (the Gmail of the linked Google account) and `google_pending_email` (a Gmail a manager set, unique). `google_subject` (379) stays the link. Rerun-safe; `down()` drops only these two. No new table. |
| `/login` | "or" and a "Sign in with Google" button, only when both keys are set. Password form unchanged (`LoginController::finish()` is the old tail of `login()`, shared by both). Viewport meta added so it fits a phone. |
| `/auth/google/redirect`, `/callback`, `/link`, `/unlink` | 404 unless both keys are set (`GoogleSignInOn`). Redirect: authorization code flow, `scope=openid email`, `prompt=select_account`, state (40), nonce (40), PKCE S256 (verifier 64), kept once in the session for 10 minutes with the host and the mode (login / link + the user id). Callback: state checked with `hash_equals`, same host, same mode, not used, not old; code exchanged with the verifier at `oauth2.googleapis.com/token` (Laravel HTTP client, no redirects followed, 5/15 s timeouts); the ID token checked by Google (`tokeninfo`, signature) and here: `iss` accounts.google.com, `aud` = our client id, `exp` in the future, `nonce` ours, `sub` present, `email_verified` true. No composer package added. |
| `/profile` | A "Gmail sign-in" card: Linked / Waiting (set by a manager) / Not linked, address masked (`ma•••@gmail.com`); "Link Gmail" (a Google round trip in link mode), "Unlink". Without the keys: the state only, no buttons. |
| `/owner/users` | New columns Gmail, Company (read-only), Org ("Team Leader · Team Glow", link to `/org-chart#box-<id>`, which now scrolls to and highlights the box). "Edit" opens a dialog: name, email, role (only the roles the viewer may give), Gmail. `PATCH /owner/users/{id}` (People::update of the identity API: same rules and messages), `POST /owner/users/{id}/gmail`. A note says company is read-only and how a set Gmail works. A link to Integrations for the Owner and the CEO. |
| `/owner/integrations` (amendment 391-1) | Owner and CEO, own company: the company's Facebook Pages (`AdPages::pageList`), who answers each (Botcake / gateway), and per gateway set up: Connected / Token failing / No webhook / Not connected with the last `token_status` line (120 characters). The token and the webhook secret are never read into the page. "Connect or reconnect Facebook" opens `FORBEAST_CONNECT_URL` in a new tab (`noopener noreferrer`), only when that is an https address. No Meta call, no token stored by the site. |
| Identity API (379) | With `?gmail=1` every answer with `user` gets a sibling `gmail: {state, address}` and `users` gets `gmail: {<id>: {state, address}}`. Without it, byte-for-byte as before. `POST users/{id}/google` stores the sent `google_email` (lower case) and clears a pending one; link and unlink are logged. |
| Log | `GMAIL_LINK_CHANGE` {actor, user, action, old, new, at}; old/new are `linked ma•••@gmail.com`, `pending …`, `none`. Actions: `first_sign_in`, `own_link`, `own_unlink`, `manager_set`, `manager_clear`, `api_link`, `api_unlink`. `GOOGLE_SIGNIN_FAILED` {reason} for a refused token (no token, no code, no address in the line). |

## Rulings made here (please confirm)

1. **Company is read-only for everyone, with a note (C.2 "or" branch).** A user's company is an `app_settings` row
   (`company.user.<id>`); about 75 tables point at users (orders, checklist, payroll, chat logs), so "no activity yet"
   cannot be proven by a short list, and a move writes into a company the mover does not manage. The existing
   `CompanyMove` console tool stays the way to move someone. A `company` sent with an edit is ignored.
2. **Gmail state in the identity API is opt-in (`?gmail=1`) and beside `user`, not inside it.** The bot's
   `SiteUser::fromAnswer` refuses any key it does not know inside `user`, and the 379 tests pin the top-level keys
   `['user']` and `['users','next_page']`. A sibling key the bot asks for is additive and changes nothing for it today.
3. **A pending Gmail replaces the "email equals Gmail" rule for that account.** With a pending Gmail set, only that
   Gmail links on the first Google sign-in, the account's own email included. More than one unlinked account matching
   one Gmail: refused (never a guess).
4. **IP allow-list applied as after a password sign-in.** The allow-list (`allowed_ip`) runs on the pages after sign-in,
   as today; the Google routes are not behind it, as `/login` is not. A Marketing person signed in with Google from an
   address not on the list gets the same 403 on every page; CEO and Owner are exempt as today.
5. **Which companies a host takes:** the active companies whose address is the request's host (both, when served at one
   address, spec 378); else the server's own company. Another company's account is refused there even when its email
   matches; it signs in at its own address. The host only narrows; it grants nothing.
6. **Admin on `/owner/users`:** where today's screen lets an Admin in (identity switch on), an Admin edits and sets
   Gmail with `mayActOn`: not the Owner, not a CEO.
7. **One-company SQL pins re-recorded** (`368d/A`, `368e/M`, `368l`, with `S368D_RECORD_FIXTURE`,
   `S368E_M_RECORD_FIXTURE`, `S368L_RECORD_FIXTURE`). The diff is only `/owner/users`: one column read, one Gmail read
   of the listed ids, two reads of `site_identity.enabled`, and (368e/M) the company rows now warmed by that page before
   the checklist step, so one statement moved out of that step. All three passed on `239fe36d` before the change.

## Env keys (both servers, same values; nothing changes until they are set)

| Key | Value |
|---|---|
| `GOOGLE_SIGNIN_CLIENT_ID` | The OAuth client id (Web application) from Google Cloud. |
| `GOOGLE_SIGNIN_CLIENT_SECRET` | Its secret. Server `.env` only, never in the repo or a chat. |
| `FORBEAST_CONNECT_URL` | Optional, amendment 391-1: the https address of the incepxionbot Page-connect screen. Unset: no connect button. |

Redirect URIs to register on that OAuth client ("Authorized redirect URIs"), exactly:
- `https://likhaaitech.com/auth/google/callback`
- `https://incepxion.pro/auth/google/callback`
- and, only if the site is also served at `www.`: `https://www.likhaaitech.com/auth/google/callback`,
  `https://www.incepxion.pro/auth/google/callback` (the redirect URI is always the host the person opened).

Authorized JavaScript origins are not needed (server-side flow). The consent screen needs only `openid` and `email`.

## Release steps

1. Deploy the branch to both servers as usual (GitHub main, then the server push).
2. Run the migration: `php artisan migrate --path=database/migrations/2026_12_16_391000_add_google_email_columns_to_users.php --force`
   on both (the Likha hook does not migrate), in the same release. Until it runs the code checks for the two columns:
   the bot's link keeps working (subject only), screens show "Not set", and setting a Gmail on `/owner/users` is
   refused with "Google sign-in did not work. Try again.". It must run before the keys are set.
3. On Likha, stop the workers the hook resumes, as after every Likha push.
4. The site looks the same except: the Gmail card on `/profile` (state only, no buttons), the new columns and the Edit
   dialog on `/owner/users`, the Integrations page. No sign-in changes.
5. When the owner has the OAuth client: the deployer adds `GOOGLE_SIGNIN_CLIENT_ID` and `GOOGLE_SIGNIN_CLIENT_SECRET`
   (and `FORBEAST_CONNECT_URL` if wanted) to `.env` on both servers with the same values, runs
   `php artisan config:cache` where the server caches config (Likha; Incepxion has no config cache), and restarts PHP-FPM
   if the deploy procedure does. Check: `/login` shows the button on both hosts; one owner test sign-in on each.

## The way back

- Turn it off: remove (or empty) `GOOGLE_SIGNIN_CLIENT_ID` / `GOOGLE_SIGNIN_CLIENT_SECRET`, `config:cache` where used.
  The button goes, the four routes are 404 again; password sign-in was never changed. Links stay stored.
- Remove the code: revert the commits above, then
  `php artisan migrate:rollback --path=database/migrations/2026_12_16_391000_add_google_email_columns_to_users.php --force`
  (drops only `google_email` and `google_pending_email`; `google_subject` is 379's and stays).

## An Owner signed in with Gmail (amendment 391-1 item 2)

A Google sign-in logs in the same user row as the password, through the same `finish()` (CEO/Owner 30-day remember),
so every screen and rule is the password one. What the Owner can do, and where:

| Task | Screen | Who | Notes |
|---|---|---|---|
| Add a person | `/accounts/create` | Owner (any role), CEO (not Owner), Admin and Marketing - OIC as today | Unchanged. The new person is in the Owner's company. |
| Set Gmail, name, email, role | `/owner/users` → Edit | Owner, CEO (Admin while the identity switch is on, not on a CEO/Owner) | New (this spec). |
| Set company | none | nobody | Read-only (ruling 1). |
| Arrange the org: boxes, levels, teams, team pages (389) | `/org-chart` | Owner and CEO edit everything; Managers inside their box | Only while the identity switch (`site_identity.enabled`) is on; off, `/org-chart` is 404 and `/owner/users` shows no org links. |
| Facebook Pages and bot connection | `/owner/integrations` | Owner, CEO | Linked from `/owner/users`; no nav row added (a nav row is a migration on `nav_links`; left for a later release if wanted). |

Nothing was missing for an Owner beyond what this spec adds, so nothing extra was built.

## Tests

`tests/Feature/Google391/` (Google faked at its two endpoints): 49 tests, 644 assertions, all pass:
GoogleButtonTest 5, GoogleSignInTest 16, ProfileGmailTest 7, PendingGmailTest 5, AccountsScreenTest 7,
IdentityGmailTest 4, IntegrationsTest 4, GmailColumnsMigrationTest 1. Each case is in slice 391 of `qa/stories.md`.

Unchanged and passing: `tests/Feature/SiteIdentity` (379, 140 tests), `Owner385` (28), `Org389` (16), `Auth` (58),
`Accounts` (76), `CompanyScanTest`, `CeoComparisonGrepTest`.

Full suite (`likha-prun.sh`, parallel, 406 units, 10,802 tests): 3 failures, all on the known list (`ExampleTest`,
`ItemTableFitScriptTest` on main; `AstraReplayCommandTest` parallel-only). The first run also failed `CompanyScanTest`
(host checks outside the Company helper, fixed in `b0555544`) and the three SQL pins (re-recorded in `6346c306`).

## Screenshots (made-up people and pages, rendered from the app's views)

- Login: `391-desktop-login.png`, `391-phone-login.png`
- Profile Gmail card: `391-desktop-profile-linked.png`, `391-phone-profile-linked.png`, `391-phone-profile-pending.png`
- Accounts screen: `391-desktop-accounts.png`, `391-desktop-accounts-edit.png`, `391-phone-accounts.png` (the table
  scrolls sideways on a phone, as before)
- Integrations: `391-desktop-integrations.png`, `391-phone-integrations.png`

## Spec review

- Decisions table: all five followed, with rulings 1 (company read-only, the "or" branch the spec allows) and 2
  (opt-in sibling key, because of the bot's strict parser) to confirm.
- A.1 both hosts, button hidden and all four routes 404 without either key; A.2 every listed case, plus a used or old
  state, cancelled at Google, and no address taken from the request after sign-in.
- B.1, B.2 as written; the change log is the `GMAIL_LINK_CHANGE` log line (who, when, old/new masked), no new table.
- C.1, C.2 as written; Admin per ruling 6. D.1 additive, existing tests unchanged. E.1 as written.
- Out of scope kept: no Google Cloud setup, no account made from Google, no bot screens.

## Correctness review

- Takeover by linking: a subject links to one account only (unique `google_subject`, checked in a transaction, the index
  catches a race → "already linked"); a Gmail is never set as pending when another account has it as email, linked or
  pending Gmail (any company); the email rule needs `email_verified`, no subject yet and no pending Gmail; a link round
  trip completes only for the signed-in user who started it.
- Cross-company: sign-in looks only in the host's companies; `/owner/users` edits and Gmail check `Company::ofUser` and
  `People::find(ownCompany)` → 404; Integrations reads `AdPages::pageList` of the viewer's company only.
- Open redirect: after sign-in `redirect()->intended('/')` (a page of this site saved by `auth`); `next`/`redirect`
  parameters are ignored; the redirect URI is built from the request host only when it is one of the app's own
  (`Company::ownRequestHost`), else 404.
- Login loops: a refused or cancelled callback goes to `/login` with a message and starts nothing by itself; a signed-in
  person hitting the redirect goes home.
- Secrets: the client secret only in the token POST body; tokens, codes and addresses are never logged; addresses are
  masked on every screen and in the API; the bot token and webhook secret are never read into the Integrations view
  (test greps the page for them).
- Session fixation: `finish()` regenerates the session, as the password sign-in.
