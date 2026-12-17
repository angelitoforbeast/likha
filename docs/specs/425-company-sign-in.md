# 425 A company made by sign-up works on the bot

Base: `4bfa45fb` (live). Work branch: `feat/425-company-sign-in`. Bot side: incepxionbot spec 113
(`feat/113-company-sign-in`). Save this text as `docs/specs/425-company-sign-in.md` in the first commit; fill
`docs/specs/425-company-sign-in.result.md` at the end.

## Why

Owner, 2026-12-18: a person who creates a company with a new Gmail on the bot (incepxionbot.com) and gets approved
must be able to sign in and use that company on the bot. Today the site answers their Google sign-in with their
company, but every later identity call as them is refused: the bot signs with the server company's secret, and the
guard's signer binding (spec 379) only lets a company's secret act for that company's people. A company made by
sign-up has no secret of its own.

Also bot gap 1 of spec 111: there is no identity call to cancel a sign-up request.

## Decisions already made (do not reopen)

| Decision | Why |
|---|---|
| One narrow exception to the signer binding: the signing secret is the **server's own company** (APP_COMPANY), **and** the actor's company has **no signing secret of its own**, **and** that company was **made by sign-up** (`company.<key>.signup_request` names a request) whose request is **approved** for this company, **and** the company is active. Everything else exactly as today. | The bot holds the server company's secret already; a company with its own secret (Likha) is never covered. Pending, rejected, cancelled, suspended (inactive) and admin-made companies are never covered. |
| Every identity call with an actor runs as the actor's company (`Company::as`). For Likha and Incepxion this must change nothing (tested). | No identity call may read or write another company's rows through `Company::current()`. |
| `POST signup/cancel` (actor 0): the bot sends the Gmail and Google subject it verified. Only the newest request of that Gmail, only while pending, only when the subject is the request's own. | Gap 1. |
| No migration, no new table. | Lean schema. |

## What to build

1. `SiteIdentityGuard`: the exception above, in one place (a small service), logged once per refused try as today.
2. `SiteIdentityController::run`: the actor's calls inside `Company::as($actor->company)`.
3. `POST signup/cancel` {gmail, google_subject}: 200 `{request}` (status cancelled); 404 `not_found` (no request, or the
   subject is not the request's); 409 `not_pending`; 422 `invalid`; 403 for a person's actor. Rate limit as the web
   cancel. Logged as `COMPANY_SIGNUP_CANCELLED`.
4. The contract route list gains the route.

## Tests first

- (a) Every identity route (the contract list) called as a new company's Owner, signed with the server company's
  secret: no Likha or Incepxion data in any answer, and no Likha or Incepxion row changed.
- (b) Likha and Incepxion sign-in and calls unchanged; `Company::as` changes no answer of theirs; the exception never
  lets Likha's or Incepxion's secret act for the other.
- (c) Pending, rejected and cancelled requests give no sign-in; a company whose request is not approved, an inactive
  company, a company with its own secret and an admin-made company are refused (401).
- (d) A Gmail that belongs to Likha or Incepxion cannot sign up.
- (f) Cancel only by the requesting Gmail (and its subject), only while pending.

## Done when

The tests above pass; `tests/Feature/SiteIdentity`, `Signup414`, `Google391` pass; the full suite
(`C:/tools/likha-prun.sh`) has no new failures against the base.
