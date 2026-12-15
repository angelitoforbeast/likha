# 391 Gmail sign-in on the site, and each account's Gmail, company and place in the org set on the site

## Why
The site is becoming the only backend; incepxionbot becomes its front end and reads accounts from the site (identity API, spec 379; bot spec 093 in progress). The owner wants the site ready for that: people can sign in to the site with Gmail, and the site is where each account's Gmail, company, role and place in the org are set — not the bot.

## Read first
docs/specs/379-site-accounts-api.md (+ result: users.google_subject, sign-in-google, identity API), 385-owner-role (+ result), 389-org-teams-pages (+ result), 381/368* (company scoping), the login page and auth controllers, the people/users admin screens (find where CEO/Admin create and edit accounts and roles), App\Support\Company, AccountRoles.

## Decisions already made (don't reopen)
| Decision | Why |
|---|---|
| "Sign in with Google" on the site's login page (both hosts). Off unless GOOGLE_SIGNIN_CLIENT_ID and GOOGLE_SIGNIN_CLIENT_SECRET are set (button hidden, routes 404). Redirect URI per host: https://<host>/auth/google/callback. Password login unchanged. | The owner registers the redirect URIs in Google Cloud; until then nothing changes. |
| A Google sign-in succeeds only for an active account whose linked Google subject matches; if no subject is linked yet but the verified Gmail equals the account's email (case-insensitive) on THIS host's company, link it on first sign-in. Otherwise refuse with a clear message ("This Google account is not linked to an account here. Ask your CEO."). Never create accounts from Google. Respect the existing IP allow-list / login restrictions exactly as password login does. | No self-service accounts; same protections. |
| One Google account links to at most one site account (unique). Linking: (a) the person, signed in by password, links/unlinks their own Gmail in their profile via a Google round trip; (b) the Owner or CEO of the company (and Admin if today's people screen lets Admin edit accounts) sets or clears another person's Gmail address on the accounts screen — stored as a pending Gmail that becomes the linked subject on that person's first Google sign-in with that address. Every change is logged (who, when, old/new masked). | Gmail can differ from the account email. |
| Accounts screen (the existing people/users admin, extended, not a new app): per person show and edit name, email, role (existing), Gmail (as above), company (read-only for everyone except the Owner, who may set the company only for accounts with no activity yet — or, if the code shows moving is unsafe, read-only with a note), and a link to their box in /org-chart (spec 389) with their level/team shown. Owner/CEO only edit their own company's people; never another company's (404). | "dito na din maset yung company, org etc." |
| The identity API (379) answers include the linked-Gmail state additively (no change to existing fields) so the bot can show it; the bot's sign-in-google keeps working. | Bot front end later. |

## Stories (cases become tests)
- S-391.A.1 Button hidden and /auth/google/* 404 when not configured; shown when configured, on both hosts.
- S-391.A.2 Linked subject signs in; email-equal unlinked account links on first sign-in; unknown Gmail refused; deactivated refused; another company's account refused on this host; state/PKCE mismatch refused; IP restriction applies.
- S-391.B.1 Person links own Gmail from profile; unlinks; a Gmail already linked elsewhere is refused.
- S-391.B.2 CEO/Owner sets a pending Gmail for a staff member; that staff member's first Google sign-in with it links; a different Gmail is refused; change log written.
- S-391.C.1 Accounts screen shows role, Gmail state, company, org level/team; Owner/CEO edit only their company; another company → 404; non-managers can't edit.
- S-391.C.2 Company field rules as decided (Owner only, accounts with no activity; or read-only with a note), with tests.
- S-391.D.1 Identity API answers gain the Gmail state; existing 379/385/389 tests pass unchanged.

## Done when
Stories pass as tests; full suite adds no new failures vs the known list. Result lists: env keys, the exact redirect URIs to register in Google Cloud (both hosts), release steps (deploy; nothing changes until the env keys are set), how to set the env keys (owner/deployer), and the way back.

## Out of scope
Creating Google Cloud credentials; account creation from Google; the bot's screens.

## Threat model and risk
Untrusted: all OAuth parameters, Google responses (verify signature/aud/iss/exp/email_verified), form input. Risks: account takeover by Gmail linking, cross-company edits, open redirect after login, login loops, bypassing the IP allow-list. Risk: high. Separate Spec and Correctness review notes in the result.
