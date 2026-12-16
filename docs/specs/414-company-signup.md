# 414 Sign up with Gmail, create a company, platform approval

Base: `130dae54` (spec 410). Work branch: `feat/414-company-signup`.
Save this text as `docs/specs/414-company-signup.md` in your first commit; fill `docs/specs/414-company-signup.result.md` at the end.

## Why

The site holds every company's data, and the bot is only its front end. Today there is no sign-up (spec 298: accounts are made at `/accounts/create` by a CEO or Marketing - OIC) and companies are set up by hand on the server. The owner wants anyone to be able to start a company with their Gmail, with a platform approval before the company can do anything.

## Decisions already made (do not reopen)

| Decision | Why |
|---|---|
| Anyone may start a company by signing in with Google (spec 391 sign-in). A Gmail that belongs to no account gets "Create your company": company name, logo (image upload, optional), short profile (optional), business type (`orders` or `appointments`; the company setting spec 412 reads; default orders). | Owner: "kahit sinong Gmail". |
| One Gmail, one company. That Gmail becomes the company's Owner/CEO account. A Gmail already on an account signs in as today. | Owner: "one company one Gmail". |
| The new company is **pending** until a **Platform admin** approves it. Pending: the person sees only a "Waiting for approval" page (with their request and a cancel button); nothing else of the site. Rejected: a page saying so, with the reason. | Owner: "for approval ... may platform CEO/admins para dito". The bot already works this way (its spec 088). |
| Platform admins: a platform-level list (not a company role). The first is the owner's own account (the Likha Owner account, id 1000000001, the one linked to his Gmail); a Platform admin can add or remove others (never the last one). Screen `/platform/companies`: pending requests (name, Gmail, type, when), Approve / Reject with reason, and the list of companies. | Owner: "ikaw, at puwede kang magdagdag ng iba". |
| After approval the Owner adds users at `/accounts/create` as today, in their own company. | Owner. |

## What to build

1. Company records for new companies: follow how companies are defined since spec 368/385 (`App\Support\Company`, owners, `APP_COMPANY`, company rows/config). New companies must be real companies in that model (their own scope for every company-scoped table and read), created only on approval. If the current model can't hold a company created at runtime (for example it is a fixed list in config), stop after the investigation and report what would have to change, with options; don't redesign it without that report.
2. Sign-up flow on Google sign-in's callback (spec 391 `GoogleSignInController`): unknown Gmail → "Create your company" form → pending request stored → "Waiting for approval". Signed requests only; one pending request per Gmail; rate-limited.
3. `/platform/companies` and the platform admin list, as above. Approve creates the company, its Owner/CEO account (the Gmail linked, no password; they sign in with Google), the business type setting, and notifies the person on their next sign-in. Reject keeps the request with the reason.
4. Identity API routes for the bot (signed like the others): `POST /signup/company` (from a Gmail the bot verified), `GET /signup/status`, and for platform admins `GET /platform/companies`, `POST /platform/companies/{id}/approve`, `POST /platform/companies/{id}/reject`. Write the exact shapes into the result.
5. Google sign-in stays behind its switch (`GoogleSignInOn`); the keys are set at release, not in code. Write in the result exactly which settings the release must set and which redirect URIs the Google OAuth client needs.

## Constraints

- Site repo only. Migrations allowed (plain `migrate`). Existing companies, accounts and logins unchanged.
- Untrusted: everything typed in the form and the uploaded logo (type and size checked, stored like other uploads, served safely). Names rendered as text.
- No secrets in code or logs. Never open `.env`.
- Page labels, buttons and errors in English.
- Commit messages: no attribution lines, no personal names; the spec number is allowed. Never bare `git stash`.
- Risk tier: high (new accounts, company isolation, public entry point).

## Done when

1. Feature tests: unknown Gmail → form → pending; pending sees only the waiting page; approve creates an isolated company (a user of it sees none of Likha's or Incepxion's data in a sample of company-scoped pages and reads); reject; one Gmail one company; non-admins get 404 on platform screens; last platform admin can't be removed; identity API routes.
2. Screenshots (1440 and 390) of the form, the waiting page and `/platform/companies` into `C:/Users/Forbeast/AppData/Local/Temp/claude/2e760ef270dbe960/2fb52c53-4be0-43eb-aa8a-499578a21e95/scratchpad/shots414/`.
3. The full test suite adds no new failures against 130dae54 (runner `bash C:/tools/likha-prun.sh <worktree> <outdir> 12`; known failures: ExampleTest, ItemTableFitScriptTest, SequencePoolThroughputTest, AstraReplayCommandTest, MarketingSummaryPerfTest S_395_1/S_395_3, Read395PinTest data-marketing/daily-ceo, timing tests under parallel load). `npm run build` passes.

## Budget

Large job. Two attempts per failing step, then stop and report.
