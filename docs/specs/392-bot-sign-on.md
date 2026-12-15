# 392 / 095 Every site page from incepxionbot, signed in once (site menu + sign-on)

## Why
The owner's direction: the site is the only backend; incepxionbot is the front end people sign in to (spec 093: bot sign-in with the person's site account, linked by site_key / site_user_id / site_role). The owner wants every page the site shows today to be reachable from incepxionbot now, with the same UI and the same data, without a second password. The bot's own screens for these sections come later, one section at a time; until then the bot opens the site's own page.

## Read first
SITE: docs/specs/379-site-accounts-api.md (+result: identity API, signing, actor rules), 385, 389 (+results), 391 if present on another branch is NOT in your base — ignore it; App\Models\NavLink + NavLinkRoleVisibility + NavSettingsController (the menu: nav_links catalog with key/label/route_url/icon/section/sort_order/is_active, per-role visibility), resources/views/components/sidebar.blade.php (how the sidebar renders for a user), the login controller and the IP allow-list middleware (allowed_ips), App\Support\Company.
BOT: docs/specs/090, 093 (+results), the site identity client (SiteIdentity / site accounts code), the site reads client (signed calls), the Sites screens and shell/nav (spec 093 commit 9a94889f "show Sites directly when it is the only item").

## Decisions already made (don't reopen)
| Decision | Why |
|---|---|
| SITE: a signed server-to-server identity endpoint returns the menu for one site user exactly as the site's sidebar shows it to that user (sections, labels, icons, order, route path, active), using the same visibility code the sidebar uses — not a copy. Same signing/actor rules as the 379 identity API; behind the same identity switch. | One source of truth: the site's own menu and role rules. |
| SITE: a signed server-to-server endpoint issues a one-time sign-on ticket for one site user (random ≥32 bytes, stored hashed, single use, expires in 60 s, bound to that user and company, logged). Browser endpoint GET https://<host>/auth/bot-sign-on?ticket=…&to=<path> consumes it, signs that user in exactly as a password login does (same session handling, same deactivated/IP allow-list rules, same login log with a "via incepxionbot" marker), then redirects to `to` only if it is a relative path on this host that starts with "/" and not "//" (else "/"). Wrong, used, expired or other-company tickets → the login page with a plain message. Only for accounts the identity API may serve. | Sign in once; no new way around the site's protections; no open redirect. |
| BOT: for a signed-in person linked to a site (site_key set) — and for the Owner/platform admin, for each site they read — the bot shows a "Site pages" menu built from the site's menu endpoint (cached per person ≤5 min; on site error show the last good copy or a short "Site menu unavailable" note, never break the bot). Clicking an item asks the site for a ticket (server side) and redirects the browser to the site's /auth/bot-sign-on in the SAME tab (a "Back to incepxionbot" link on the site is out of scope). Unlinked people see no site menu. | Everything the site shows is reachable from the bot, same UI. |
| BOT: the existing Sites › Replies/Results/CPP screens stay as they are; where the site menu has the same item (e.g. CPP), the bot shows its own screen first and offers "Open on the site" next to it. | Bot screens win where they exist. |
| No iframes. No proxying of site pages through the bot. The bot never stores site data beyond the menu cache. | Cookies/security stay simple; the site serves its pages. |
| Both behind switches, default off: site `bot_sign_on` (setting or env, same style as the identity switch) and bot `FORBEAST_SITE_MENU` (env). | Release off, turn on after checks. |

## Stories (cases become tests)
- S-392.1 Menu endpoint: signed call for a CEO returns the same items, sections and order the sidebar shows that CEO; for a Marketing user only their visible items; unsigned/bad signature/unknown user/other company/switch off → refused like other identity calls.
- S-392.2 Ticket: issue → consume signs in that user and redirects to the safe path; reuse, expiry (61 s), wrong company host, deactivated user, IP not allowed (for a role that the allow-list applies to) → refused to login page; `to=//evil.com`, `to=https://evil.com`, `to=javascript:` → redirected to "/"; login log row written with the marker.
- S-095.1 Linked person sees "Site pages" with the site's sections/items; unlinked person sees none; switch off → none.
- S-095.2 Clicking an item gets a ticket and redirects to https://<site host>/auth/bot-sign-on?ticket=…&to=<item path>; the ticket never appears in bot logs or the page HTML before the click (fetched server-side at click time).
- S-095.3 Site down or slow (timeout ≤3 s): bot pages still load; last good menu or the note shown.
- S-095.4 Owner/platform admin sees both sites' menus (one group per site) and signs on to the account the site maps them to; refused cleanly if the site has no account for them.
- S-095.5 Items the bot already has (CPP, Replies, Results) open the bot screen, with "Open on the site" beside them.

## Done when
Stories pass as tests in both repos; both full suites add no new failures vs base; bot Pint/types/build pass, ESLint no new errors. Results list: env/settings keys and how to turn on (site first, then bot with an instance replacement since bot env reaches containers at boot), checks after turn-on, way back (switches off), and anything the owner must do (nothing in Meta or Google Cloud expected).

## Out of scope
Rebuilding site pages in the bot; Google sign-in on the site (spec 391, separate); a "Back to incepxionbot" link on site pages; changing the site's menu or roles.

## Threat model and risk
Untrusted: browser parameters (ticket, to), all network input. Trusted only: signed server-to-server calls with the existing keys. Risks: session fixation (regenerate the session on sign-on), ticket replay or leakage (single use, 60 s, hashed, never logged, POST-free GET is acceptable only because single-use + short TTL — say so), open redirect, bypassing the IP allow-list or deactivation, one company's user signing into the other host, the bot showing a menu to someone the site doesn't know. Risk: high. Separate Spec and Correctness review notes in each result; run an independent reviewer over both diffs before finishing.
