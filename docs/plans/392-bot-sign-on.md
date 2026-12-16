# Plan 392: site menu and one-time sign-on for incepxionbot

Spec: `docs/specs/392-bot-sign-on.md` (bot side: Forbeast spec 095). Branch `feat/392-bot-sign-on`, base `aad91c4c`.
Risk: high (a new sign-in path from the browser, new signed routes). Every slice is test first.

## Design

### Switch
- `bot_sign_on.enabled` = `1` in `app_settings` (one row per server, the identity switch's style), read by
  `App\Services\SiteIdentity\BotSignOn::enabled()`. It is on only while `site_identity.enabled` is on too.
- `php artisan site-identity:bot-sign-on on|off` writes or removes the row (like `site-identity:switch`).
- Off: the three new identity routes answer 404 `not_found` (as every identity route with the identity switch off), and
  `GET /auth/bot-sign-on` answers 404.

### Identity routes (same guard, same signing and actor rules as 379)
| Method, path | Actor | Body | 200 |
|---|---|---|---|
| GET `menu` | the site user | – | `{company, sections:[{name, icon, items:[{key, label, icon, path, active}]}]}` |
| POST `sign-on` | the site user | – | `{ticket, expires_in: 60}` |
| POST `sign-on/match` | 0 | `{email}` | `{user_id}`; 404 `no_account` |

- `menu`: `SiteMenu::of(Actor)` runs the sidebar's own code for that person, `NavMenu::links(role, id)` and
  `NavSections::group()`, as the company of the person (`Company::as`). Role as the layout reads it (the profile role).
  No "view as", no pins (personal shortcuts that repeat items). `path` is the link's `route_url`; a link whose
  `route_url` is not a path on the site (an absolute URL) is left out, since it can't go through sign-on. `active` is
  the link's `is_active` (only active links are in the sidebar).
- `sign-on`: `BotSignOn::issue(Actor)`: 32 random bytes as 64 hex characters, cached under
  `bot-sign-on:v1:<sha256(ticket)>` for 60 s with `{user, company, issued_at}`; never the ticket itself. One log line
  (user id, company), never the ticket.
- `sign-on/match` (the bot Owner and the platform admin on a site that is not their own; the bot decides who asks): the
  one active account of the signing company whose email is that email (trimmed, any case, as `/login`), an account the
  identity API may serve (`Actor::of` rules). None or several: 404 `no_account`. The signing company must be the
  account's company. No email or a bad one: 422.

### Browser route `GET /auth/bot-sign-on?ticket=…&to=…` (web group, throttled)
Order:
1. Switch off: 404.
2. `to` → `BotSignOn::safePath()`: a string starting with `/`, not `//`, with no backslash, space or control character,
   at most 2,000 bytes; anything else is `/`.
3. Consume: the ticket must be 64 hex characters; `Cache::add(<key>:used)` makes it single use (atomic, as the 379
   nonce); the stored row is read and forgotten; its `issued_at` must be within 60 s.
4. The host: `Company::ofRequestHost()` (null when one company or both at one address); when it names a company, it must
   be the ticket's. The ticket's company must still be the user's company.
5. The checks of `/login`: user exists; company active on this server (`Company::canSignIn`, its message); deactivated
   (`People::inactive`) → "Invalid credentials."; the allow-list rule of `AllowedIpMiddleware` for the browser's IP
   (`SignInCheck::ipAllowed`, made public: CEO and Owner exempt, local env exempt, loopback refused) → its message.
6. Sign in as `/login` does: a different person already signed in in this browser → the session is invalidated first;
   `Auth::login`; the CEO's 30-day remember and its second cookie (moved out of `LoginController::login` into
   `LoginController::rememberCeo()`, used by both); `session()->regenerate()` (no fixation).
7. The login log: the `staff_events` `login` row gets `source = incepxionbot` (request attribute read by
   `StaffLoginActivity`), plus one log line (user id, company).
8. The ticket is removed from the request's query string before the session stores the "previous URL".
9. Redirect to the safe path, `Cache-Control: no-store`, `Referrer-Policy: no-referrer`.
Refusals go to `/login` with one plain message: a bad, used, expired or other-company ticket all read "This sign-in
link has expired or was already used. Open the page again from incepxionbot."

Why a GET is acceptable: the ticket is single use, lives 60 s, is stored only as a hash, is never logged by the app,
and is fetched by the bot only at the click. A GET means it can appear in the web server's access log and the browser
history: by then it is used or expired.

## Tasks
1. **Menu endpoint + switch + command** (backend, high). Tests: S-392.1 (CEO's menu equals the rendered sidebar's links,
   sections and order; Marketing only theirs; unsigned, bad signature, unknown user, other company, either switch off).
2. **Ticket and match endpoints** (backend, high). Tests: ticket shape, hashed storage, log line without the ticket,
   match by email, no account, other company, inactive.
3. **Browser sign-on** (backend, high). Tests: S-392.2 every case, session regenerated, the previous URL without the
   ticket, password login unchanged.
4. **Contract pins** (backend, medium): the three routes in `IdentityContractTest::ROUTES`.
5. **Docs**: result, qa slice.

Review: an independent reviewer over the diff before the result.
