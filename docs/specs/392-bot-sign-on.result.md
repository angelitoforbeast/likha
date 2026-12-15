# Spec 392 result: bot sign-on and the site menu for incepxionbot

Branch `feat/392-bot-sign-on`, rebased onto `473ff2ca` (spec 391, Google sign-in, live; first built on `aad91c4c`).
The bot half is spec 095 in the Forbeast repo
(`docs/specs/095-site-menu-sign-on.result.md`).

## What changed

| Commit | What |
|--------|------|
| `25aae5be` | The spec, verbatim. |
| `b2220653` | The plan (`docs/plans/392-bot-sign-on.md`). |
| `6c4d034f` | `GET /api/gateway/site/identity/menu`: one person's sidebar, behind `bot_sign_on.enabled`; the switch command. |
| `39ef0c5f` | `POST sign-on` (ticket), `POST sign-on/match` (account by email) and the browser's `GET /auth/bot-sign-on`. |
| `530e159f` | Review fixes: another person's remember cookie is dropped on sign-on; `sign-on/match` limited per company. |
| `cb9dee50` | Result and qa slice (slice 392 after slice 391). |
| `ce325bc3` | Test: a page asked for before does not steer the bot sign-on (the merged `LoginController::finish`). |
| (this commit) | Result updated after the rebase onto 391. |

### The rebase onto 391

Spec 391 moved the end of a password sign-in into `LoginController::finish($request)`, so Google sign-in could share it.
Spec 392 had pulled the CEO remember out into `LoginController::rememberCeo()`. They are now one design:
- `finish($request, ?string $to = null)` calls `rememberCeo()`, regenerates the session id, then redirects. It goes to
  the page asked for before, or to `$to` when the caller already made it a safe path on this host. With `$to`, the page
  asked for before is dropped.
- The password login, the Google callback and the bot sign-on all end with `finish()`.
- `SiteIdentityController` keeps 391's `gmail()` helper beside 392's `menu`, `signOn`, `signOnMatch` and `botSignOn`.
- `qa/stories.md` keeps both slices.

The `530e159f` fix ends another person's sign-in, including their remember cookies, before signing someone in. It has
no Google counterpart to add: the Google callback never signs in over anyone. With a session, or a remember cookie the
middleware has already used, `Auth::check()` is true and the callback goes home without signing in.

No migration. `staff_events.source` already exists (2026-10-16); nothing new is stored in the database.

## How it works

All three API routes sit in the 379 identity group: signed with the existing site row's key, and 404 when
`site_identity.enabled` or `bot_sign_on.enabled` is off.

**`GET menu`** (actor = the person):
- The answer is `{company, sections: [{name, icon, items: [{key, label, icon, path, active}]}]}`.
- It is built with the sidebar's own code: `NavSections::group(NavMenu::links(role, id))`, run inside
  `Company::as(actor company)`, with the person's profile role.
- Same items, same sections, same order as the sidebar that person sees.

**`POST sign-on`** (actor = the person), returns `{ticket, expires_in: 60}`:
- The ticket is 32 random bytes (64 hex characters).
- It is stored only as `sha256(ticket)` in the cache, with the user, company and issue time.
- The log line "bot sign-on ticket issued" carries the user id and company, never the ticket.

**`POST sign-on/match`** (actor 0, body `{email}`), returns `{user_id}` or 404 `no_account`:
- Finds the one active account with that email in the signing company only. It refuses inactive accounts, accounts of
  another company, and emails that match more than one account.
- Limited to 30 per signing company per minute (429 `too_many_attempts`).

**`GET /auth/bot-sign-on?ticket=…&to=…`** (browser), in this order:
1. 404 while off. Then `to` is made safe: a path on this host, or `/`.
2. The ticket is used once: an atomic "used" marker is set before it is read, so it is burned even when it is refused.
   It is refused after 60 s.
3. The person is checked as at sign-in, as `/login` and `AllowedIpMiddleware` do:
   - the ticket's company is still the person's;
   - the host, when it names a company, is that company;
   - the company is active on this server;
   - the profile is not deactivated;
   - this browser's IP is allowed for the role (CEO and Owner exempt).
4. Another person's sign-in in this browser (a session or a remember cookie) is ended. Then `Auth::login` and
   `LoginController::finish($request, $to)`, the same ending as the password and Google sign-ins: the CEO's 30-day
   remember, a new session id, and the redirect.
5. The login row in `staff_events` gets `source = 'incepxionbot'`; `last_login_at` is set as for any login. The log line
   "bot sign-on" carries the user id and company.
6. Redirect to `to`, with `Cache-Control: no-store, private` and `Referrer-Policy: no-referrer`.
- `QUERY_STRING` is cleared before the session is saved, so the ticket is never kept as the "previous URL".
- Every refusal goes to `/login` with one plain message. A bad, used, expired or other-company ticket all read: "This
  sign-in link has expired or was already used. Open the page again from incepxionbot."
- Throttle: 30 a minute per IP.

## Decisions made in the build (for the owner)

1. **The menu leaves out pinned links and links to full URLs** (another host). Pins are a per-person shortcut row, not
   part of the menu. A full-URL link cannot be opened through the sign-on, which only follows paths on this host.
   Everything else is exactly the sidebar.
2. **The Owner or platform admin on the other site is matched by email** (`POST sign-on/match`, signed by that site's
   row, actor 0). The site answers only for its own company, one account, active. The bot sends only an email it can
   stand behind (see 095).
3. **The login marker is `staff_events.source = 'incepxionbot'`.** This is the existing column; password logins keep
   `source` empty.
4. **A ticket is burned on its first use, even a refused one.** A second try always gets the expired message.

## Accepted risks (as the spec allows)

- **The ticket is in a GET URL.** It can reach the nginx access log and the browser history. By then it is used or
  expires within 60 s, and the page answers `no-store` and `no-referrer`.
- **Login CSRF.** Someone holding their own fresh ticket could get another person's browser to open it, and that
  browser would be signed in as the ticket holder. The window is 60 s and the ticket works once. The bot always sends
  the person to their own ticket.
- **The bot's signing key can now open a browser session** as any active person of that company, the CEO included.
  Before, it reached only the identity API. The spec asks for exactly this. Keep the key where it is now: the site
  row on each server and the bot's secret store.

## Checks

- **New tests, all pass:**
  - `tests/Feature/SiteIdentity/SiteMenuTest.php`: 7 tests.
  - `tests/Feature/SiteIdentity/BotSignOnTest.php`: 21 tests.
  - `tests/Feature/SiteIdentity/IdentityContractTest.php`: 14 tests, with the 3 new routes pinned.
- **Folders:** `tests/Feature/SiteIdentity` + `tests/Feature/Nav` gave 266 OK before the review fixes.
  `tests/Feature/SiteIdentity` gave 167 OK after them.
- **After the rebase onto 391** (head `ce325bc3`):
  - `tests/Feature/Google391`: 49 OK.
  - `tests/Feature/SiteIdentity`: 168 OK.
  - `tests/Feature/Auth`: 58 OK.
  - `SiteMenuTest`: 7 OK; `BotSignOnTest`: 21 OK.
- **Full suite** (`likha-prun.sh`, 406 units), before the rebase:
  - On `e0ac292d`: 10,783 tests. 4 failing tests, all known:
    - known failures: `ExampleTest`, `ItemTableFitScriptTest`;
    - parallel-only: `SequencePoolThroughputTest` BP_2_H, `AstraReplayCommandTest`.
  - On `67de9337` (now `530e159f`), run while another full suite shared the machine: 10,785 tests (+2 new). Failing units:
    - known failures: `ExampleTest`, `ItemTableFitScriptTest`;
    - known parallel-only: `SequencePoolThroughputTest`, `GatewaySendStallsTest`, `AstraReplayCommandTest`,
      Company/368c `AdPagesUploadTest`, `MetaAds`;
    - Company/368f and `Item/QuotePhotoTest` pass alone (17 and 5 OK);
    - `Chatblast/BigBroadcastTest` S_167_1 ("all 5,000 handed to the pool at once") fails alone too, with a different
      count each run (2,758, 3,670, 3,196). Other sessions had 16 PHP processes running. It passed in the first run, and
      that commit touches only `BotSignOn` and its controller. Re-run it on a quiet machine before release.
- **Full suite after the rebase onto 391** (head `ce325bc3`, 407 units, other workers running): 10,835 tests.
  Failing tests:
  - known failures: `ExampleTest`, `ItemTableFitScriptTest`;
  - known parallel-only: `SequencePoolThroughputTest` BP_2_H, `GatewaySendStallsTest` S_383_A_4;
  - `ChatbotInboxListFastTest` IL_1 and `ChatbotLiveRulesTest` S_200_5 pass alone (7 and 12 OK);
  - `NightRun/AstraAddressRulesTest` S_26_18 fails alone on its time limit ("25.54 is less than 25.0"). It is a
    timing budget, with 24 PHP processes of other sessions running;
  - `Chatblast/BigBroadcastTest` S_167_1, alone twice: 3,868 and 3,755 of 5,000 (before the full run: 3,180). This is
    the same wall-clock count as above.
  - Nothing under `NightRun` or `Chatblast` is touched by 392: the diff from `473ff2ca` is the sign-on, menu and login
    files only. Re-run both on a quiet machine before release.

## Production

The site goes first; the bot follows (095). Run the same steps on both servers (Likha and Incepxion), with the same
values. `deploy` runs migrations as usual; there are none here.

### Settings (rows in `app_settings`, per server)

| Key | How | Needs |
|-----|-----|-------|
| `site_identity.enabled` | `php artisan site-identity:switch on` (spec 379) | Already the identity API's switch. |
| `bot_sign_on.enabled` | `php artisan site-identity:bot-sign-on on` | The identity API on. The command warns when it is off. |

There is no env key on the site. Both switches are off by default, and with them off every new route answers 404.

### Turn on

1. Release this branch (no migration). Check: `/login` signs in as before; `/auth/bot-sign-on` answers 404.
2. On each server: `php artisan site-identity:bot-sign-on on`. The identity API must already be on, with the bot's
   outbound IP allowed for it, as for 379/093.
3. Then turn the bot on (095: `FORBEAST_SITE_MENU=on` by instance replacement).

### Checks after turn-on

- A linked Marketing person opens Site pages on the bot, clicks an item, and lands on that page of the site, signed in.
- On the site, `staff_events` has a `login` row for them with `source = incepxionbot`.
- `storage/logs` has "bot sign-on ticket issued" and "bot sign-on" with their user id, and no ticket.
- Reloading the site's address bar URL (the used ticket) shows the expired message on `/login`.
- A person whose IP is not allowed on the site is refused with the site's IP message, as `/login` does.

### Way back

| Step | Way back |
|------|----------|
| Bot side | `FORBEAST_SITE_MENU` unset (095). |
| Site switch | `php artisan site-identity:bot-sign-on off` on each server: the routes 404, unused tickets are dead. |
| Release | Redeploy the previous commit. Nothing to undo in the database. |

People already signed in through the bot stay signed in until they log out or their session ends, as with `/login`.

### What the owner must do

Nothing in Meta or Google Cloud. Say yes to each release and to the two switch steps.

## Spec review

- **S-392.1:** done. Same items, sections and order as the sidebar. The test renders the real sidebar for a CEO and
  for a Marketing user and compares. Refusals and the switch off answer like other identity calls.
  - Pins and full-URL links are left out (decision 1).
- **S-392.2:** done. Covered: reuse, 61 s, wrong company host, deactivated, IP not allowed (with the CEO exemption),
  `//evil.com`, `https://evil.com`, `javascript:` and more unsafe `to` values, and the login row with the marker.
- **Beyond the spec:**
  - the `sign-on/match` route, which the bot's S-095.4 needs;
  - the switch command;
  - the person moved company, and the company inactive on this server, are refused too.
- **Not done:** a "Back to incepxionbot" link (out of scope in the spec).

## Correctness review

An independent reviewer read both diffs (given the code, not this summary). On the site it found:

1. **Minor, fixed in `530e159f`.** Signing on over someone else's remembered CEO login kept the CEO's remember cookie.
   The browser could fall back to the CEO when the new session ended. That cookie and the since cookie are now dropped
   with the session.
   - The site's own web middleware (`RecordStaffActivity`) still reads a remembered CEO on any page first. This gives
     the CEO the same "remembered visit" login row as on every page today; it is not new here.
2. **Minor, fixed in `530e159f`.** `sign-on/match` (actor 0) had no rate limit, because actor 0 skips the actor
   bucket. It is now 30 per signing company per minute.
3. **Minor, kept.** When the host names no company (one company active, both on one address, or the bare IP), the
   ticket's company is not checked against the host. It still must be the person's company, and tickets live in each
   server's own cache. There is no way to use it today.
4. **Nit, kept.** The menu reads the profile role with a plain `value('role')`; the sidebar uses the `employeeProfile`
   relation. Both read the one profile a person has.

Checked and found sound:
- ticket randomness, hash-only storage, single use under a race, and the 60 s limit;
- the `to` check against open redirects;
- session regeneration, and the ticket never kept in the session;
- the deactivated, company and IP checks at the moment of use;
- the other company's accounts never matched;
- `/login` unchanged with the switches off.
