# Spec 379: Accounts, roles and org chart served to the bot

**Project:** Likha / Incepxion site (incepxion.pro and likhaaitech.com, one app, companies `likha` and `incepxion`). This spec makes the site the source of truth for people, roles and the org chart. The bot app (incepxionbot.com) becomes the front end.
**Stack:** Laravel 11, PHP 8.4, MySQL 8.4 (RDS), Blade + Alpine, Tailwind CDN, PHPUnit (`bash /c/tools/likha-prun.sh` for the full suite)
**Shape:** change · **Weight:** architectural · **Risk tier:** high (auth, passwords, cross-company data)

> Committed with the work as `docs/specs/379-site-accounts-api.md`. Names no people and no decision ids:
> "the owner" decided, "the reviewer" checks and merges.

---

## Why

The owner wants one account per person across both apps. The site (this repo) holds accounts, roles, companies and, new here, the org chart. The bot app (Forbeast, incepxionbot.com) becomes the screen people use. It signs people in with their site account and reads and edits people and the chart through a signed API on the site. The bot never holds a site password.

The bot's side is spec 090 in the Forbeast repo. It is built in parallel against the contract in section "API contract" below. That contract must not change without the reviewer.

Today, from a read of e53f4590:
- Login is email and password only (`LoginController`).
- A user's company is the app_settings row `company.user.<id>`.
- `employee_profiles.role` is the role that gates pages.
- `AccountRoles::creatableBy` decides who creates whom.
- There is no org chart. `employee_profiles.supervisor_id` is unused.
- No endpoint serves users.
- The site-read API (`app/Services/SiteRead/*`, `SiteReadGuard`, `x-site-read-*` headers) is the signing pattern to copy.

## Stories

Add these to `qa/stories.md` under `## Slice 379 – Accounts, roles and org chart for the bot`. Renumber S-379.x to the next free ids if they clash.

### S-379.A Sign-in check for the bot (P1)
As the site, I want one signed endpoint that checks an email and password and returns only safe fields, so that the bot signs people in without ever holding a site password.

| Case | Type | Given / When / Then |
|---|---|---|
| A.1 | happy | Active Likha Marketing user, right email and password → 200 `{user}` (shape below), company `likha` |
| A.2 | negative | Wrong password → 401 `invalid_credentials`. The body is identical to the unknown-email answer and in the same timing class (always run a hash check) |
| A.3 | negative | Right password, company inactive on this server → 403 `company_inactive` with the site's message. No Login event, no session |
| A.4 | negative | Deactivated user → 401 `invalid_credentials` |
| A.5 | security | No response, error or log line contains `password`, `password_plain`, the hash or `remember_token` |
| A.6 | security | Bad signature, missing header or timestamp outside 60 s → 401 before any credential check |
| A.7 | security | Replay of a valid call (same nonce) → refused |
| A.8 | security | More than 10 failures per email per 15 min, or 30 per client IP → 429, and a later right password is also refused until the window ends |
| A.9 | edge | Email with other case or trailing spaces matches as `/login` does today; ñ in names round-trips exactly |
| A.10 | edge | No `company.user.<id>` row → the default company, as `Company::ofUser` gives |
| A.11 | security | Non-CEO whose `client_ip` (from the signed body) is not in allowed_ips for their company → 403 `ip_not_allowed` with the site's message. A CEO is exempt, as on the site |

### S-379.B Site login unchanged (P1)
As any site user, I want `/login` on both addresses to work exactly as today.

| Case | Type | Given / When / Then |
|---|---|---|
| B.1 | happy | A CEO and a Marketing user sign in at `/login` on both incepxion.pro and likhaaitech.com. They land on `/`, and the CEO still gets the 30-day remember |
| B.2 | negative | Wrong password → "Invalid credentials.", no session |
| B.3 | edge | A password changed through the API ends the user's site sessions and remember token, as `/owner/users` reset does today |

### S-379.C People of one company (P1)
As the CEO, Admin or Marketing - OIC of a company, I want to create, edit, deactivate and reset passwords for my company's people only.

| Case | Type | Given / When / Then |
|---|---|---|
| C.1 | happy | A Likha CEO (actor) creates a Data Encoder → user and profile exist, `company.user.<id>` = likha, sign-in works on both apps |
| C.2 | happy | A Likha Admin creates a Marketing - OIC. A Likha Marketing - OIC creates a Marketing |
| C.3 | negative | Marketing - OIC creates a CEO or an Admin → 403. An Admin creates a CEO → 403 |
| C.4 | negative | Any actor touches a user of the other company (list, show, edit, reset, deactivate) → 404, no change. This holds for the server owner too |
| C.5 | negative | Marketing or Data Encoder actor calls any write → 403 |
| C.6 | negative | Email already used (any case) → 422 `email_taken` |
| C.7 | negative | Unknown role → 422. ` ceo ` spelling is saved as canonical `CEO` |
| C.8 | edge | The last active CEO of a company is deactivated or demoted → 422 `last_ceo` |
| C.9 | edge | Reset sets the hash and the sealed copy (`PasswordCopy`), ends that user's sessions, and never returns the password |
| C.10 | edge | Password length 3 → 422, length 4 and 255 → ok (today's rule) |
| C.11 | security | Extra fields (`company`, `company_id`, ids) in the body are ignored. Company always comes from the actor |
| C.12 | edge | The same create twice (same `idempotency_key`) → one account, and the second gets the same answer |

### S-379.D Org chart stored on the site (P1)
As a CEO or Admin, I want one org chart per company stored on the site and editable here and on the bot.

| Case | Type | Given / When / Then |
|---|---|---|
| D.1 | happy | Add, rename, move, fill, empty and remove boxes on the site page `/org-chart`. The rules match the bot's `OrgChart`: max 500 boxes, title 1-80 with no line breaks, one person per box, no cycles, a person in at most one box |
| D.2 | happy | `GET chart` returns the company's boxes with site user ids and a `version` |
| D.3 | negative | Reading or writing the other company's chart (page or API) → 404 |
| D.4 | negative | A cycle, a 501st box, an 81-character title, or a person of the other company or a deactivated one → 422, with the same message texts as the bot's `ChartRefused`, and nothing stored |
| D.5 | edge | A box whose person was deactivated shows "vacant (left)" and can be re-filled. No 500 |
| D.6 | edge | A write with a stale `version` → 409 `stale_chart` with the current chart. No silent overwrite. The site page shows "Someone else changed the chart. Reload." and keeps the unsaved edit on screen |
| D.7 | edge | The same add twice (same `add_key`) → one box |
| D.8 | edge | A stored chart that can't be parsed → both page and API say "chart can't be read". The API returns 500-free `{"error":"chart_unreadable"}`. No upward access is implied |
| D.9 | happy | `PUT chart` with a whole chart (`import` mode, used once by the bot's migration) is accepted only for an empty chart and only by a CEO actor, and the same rules apply |

### S-379.E Google link (P1)
As a person, I want my Gmail linked to my site account so that the bot can sign me in with Google.

| Case | Type | Given / When / Then |
|---|---|---|
| E.1 | happy | `POST link-google` with `{actor = the user, google_subject, google_email}` stores the subject on that user |
| E.2 | negative | A subject already linked to another user → 409 `google_taken` |
| E.3 | happy | `POST sign-in-google {google_subject}` → the linked user, with the same checks as A.3, A.4 and A.11 |
| E.4 | negative | An unknown subject → 401 `not_linked` (no email fallback) |
| E.5 | happy | `DELETE link-google` by the user or by their company's CEO or Admin clears it |

### S-379.F Admin role (P1)
| Case | Type | Given / When / Then |
|---|---|---|
| F.1 | happy | `Admin` is a sixth role: in `AccountRoles`, the role picker, nav visibility rows (same as Marketing - OIC unless the owner adds more), and Spatie `roles` (seeded by migration) |
| F.2 | happy | An Admin opens `/accounts/create`, `/owner/users` and `/org-chart` for their own company only |
| F.3 | negative | An Admin is not exempt from allowed_ips (only CEO is) |

## API contract (shared with bot spec 090; do not change without the reviewer)

**Base:** `/api/gateway/site/identity/…`
- **Signing:** same scheme and guard behaviour as `SiteReadSigning`/`SiteReadGuard`:
  - headers `x-site-read-version|timestamp|nonce|actor|signature`;
  - 60 s skew, one-time nonce for 180 s;
  - canonical query.

  Differences from the read API:
  - The key is `HMAC-SHA256(root secret, "forbeast-site-identity-v1")`. A read-API signature must fail here and the other way round.
  - JSON bodies are allowed, and the signature covers `sha256(body)` exactly as the bot's `ReadSigner` builds it (`v1\nMETHOD\npath\ncanonical-query\ntimestamp\nnonce\nactor\nsha256(body)`). Match the bot's string byte for byte. Its builder is `app/SiteReads/ReadSigner.php` in the Forbeast repo; a copy of the format is in the tests.
  - Which root secret: the same per-gateway secret the read API uses for the calling gateway.
- **Actor:** the site user id acting (`0` for sign-in calls, before anyone is signed in). Every write re-checks the actor's role and company on the site; the bot's word is never trusted for permission.
- **Off switch:** app_settings `site_identity.enabled` = `1`. When it is not set, every route answers 404.

| Method, path | Body / query | 200 response |
|---|---|---|
| POST `sign-in` | `{email, password, client_ip}` | `{user}` |
| POST `sign-in-google` | `{google_subject, client_ip}` | `{user}` |
| GET `users/{id}` | – | `{user}` (same company as actor, or actor 0 only right after sign-in: not allowed, use the sign-in answer) |
| GET `users` | `?page=` | `{users:[user], next_page}` (actor's company only, 100 per page) |
| POST `users` | `{name, email, role, password, idempotency_key}` | `{user}` |
| PATCH `users/{id}` | any of `{name, email, role}` | `{user}` |
| POST `users/{id}/password` | `{password}` | `{ok:true}` |
| POST `users/{id}/deactivate`, `…/reactivate` | – | `{user}` |
| POST `users/{id}/google` / DELETE same | `{google_subject, google_email}` | `{user}` |
| GET `chart` | – | `{chart:{v:1, version, boxes:[{id,title,parent_id,user_id}]}}` |
| POST `chart/boxes`, PATCH `chart/boxes/{box}`, DELETE same, POST `chart/moves` | the bot's chart edit shapes (`app/Chart/ChartWrites.php` there) + `version` (+ `add_key` on add) | `{chart}` |
| PUT `chart` | `{chart, mode:"import"}` | `{chart}` |
| GET `chart/pages` (spec 411) | – | `{version, pages:[{key, name, facebook_page_id, team_box_id}]}` (Owner, CEO, Admin, a Manager in their box; else 403 `forbidden`) |
| PUT `chart/levels` (spec 411) | `{version, levels:[{id?, name, team?}]}` | `{chart, org}` (Owner, CEO; else 403 `forbidden`) |
| PUT `chart/roles` (spec 411) | `{version, roles:{role: level id \| null}}` | `{chart, org}` (Owner, CEO; else 403 `forbidden`) |
| POST `chart/team-pages/claim` (spec 411 amendment 2) | `{facebook_page_id, name}` (+ optional `version`: checked when sent) | `{added:true, team_box_id}` or `{added:false, reason:"held"\|"no_team"\|"all_pages", team_box_id\|null}` (any active person of the company; the actor is who connected the Page) |
| GET `roles` | – | `{roles:["CEO","Admin","Marketing - OIC","Marketing","Data Encoder - OIC","Data Encoder"], creatable_by_actor:[…]}` |

- **`user` shape:** `{id, name, email, company, role, active, google_linked, updated_at}`. Nothing else.
- **Errors:** `{error:<code>, message:<text for people>}`, with the codes named in the cases.
- **Changes since:** `users` and `chart` responses carry an `ETag`, and `If-None-Match` gives 304, so the bot can cache cheaply.
- **Spec 389 and 411 additions** (the 379 rows above answer exactly as before):
  - GET `chart?org=1` adds `org` (levels, `team_level`, role map, each box's level and team, the company's pages with `page_ids` and `team_box_id`, `actor_pages`).
  - PATCH `chart/boxes/{box}` also takes exactly one of `level` (a level id or null) or `team` (`{name, pages: "all" | [page keys or names]}` or null), with `confirm_move: true` to take pages another team holds (without it: 422 `pages_held` with `held:[{page, box_id, team}]`); the answer is then `{chart, org}`.
  - GET `chart/pages` lists every page a team can hold: the pages with a Facebook page id (`facebook_page_id` = the lowest of its ids) and the company's order pages without one (`facebook_page_id: null`), sorted by name; `key` is the page key a team's `pages` may name; `team_box_id` is the team box holding it, or null. It carries an `ETag`.
  - PUT `chart/levels` and PUT `chart/roles` are the `/org-chart` page's saves (also PUT `chart` with `mode: "levels"` / `"roles"`, unchanged).
  - Every chart write: `version` required; a stale one is 409 `stale_chart` with the current `chart`; a Manager outside their part of the chart, or anyone but the Owner and CEO on levels or roles, is 403 `forbidden`; a page that is not the company's is 422 `chart_refused`.

**Chart storage:** app_settings rows (no new table), following the site's row-based precedent:
- `company.<slug>.org_chart`: the JSON `{v:1, boxes, adds}`.
- `company.<slug>.org_chart_version`: an integer.

Write under a row lock (`SELECT … FOR UPDATE` on the version row). `adds` keeps the last 200 add keys.

**Google subject:** a nullable unique `google_subject` column on `users` (a column, not a table).

## Constraints

**Decisions already made** (settled with the owner; don't reopen them unless something is actually broken):

| Topic | Decision |
|---|---|
| Source of truth | The site holds accounts, roles, companies and the org chart. The bot reads and writes them through this API |
| Org chart | Stored on the site. Editable on the site (new `/org-chart` page) and on the bot. Both edit the same data |
| Roles | The site's roles are the only role list. The bot follows them |
| Who manages people | One company per owner. CEO and Admin of a company manage that company's people and chart. Marketing - OIC may still create accounts in its own company, but never CEO or Admin |
| Admin | A new role, per company. It manages accounts and the chart of its own company only. It gets no other new access |
| Passwords | Never leave the site. `password_plain` and the hash are never in any response, log or error |
| allowed_ips | Applies to sign-ins coming through the bot, using the person's IP sent in the signed body. CEO exempt, as today |
| Addresses | incepxion.pro and likhaaitech.com both serve the app. The host never chooses the company |
| Look of the new page | `/org-chart` uses `<x-layout>` and the existing sidebar and styles |

**Threat model.**
- **Untrusted:** every field of every API body and query (including `client_ip`, `actor`, ids, emails, titles), form posts on `/org-chart` and `/accounts`, and chart JSON already stored.
- **Trusted:** this repo, config, env, the owner's own inputs.
- This is high risk: the work adds auth and password checks, cross-company data, and writes. A major needs a one-line realistic scenario.

**Rules**
- Don't start other Claude Code sessions; use subagents inside this session.
- Talk only to the reviewer. Plan first, then build.
- No `Co-Authored-By`, `Claude-Session` or "Generated with Claude Code" lines in commit messages or the PR body. Comments, commits and branch names never name people or decision ids. The spec number may appear.
- Page labels, buttons and errors are in English.
- Every query that reads people or the chart is scoped with the site's existing helpers (`Company::scope`, `UserCompanies::scope`, `Company::ofUser`). Add a test per endpoint that a user of the other company gets 404.
- Bounded queries. No `CREATE TABLE … AS SELECT`.
- The migration adds only the `google_subject` column and seeds the `Admin` Spatie role and nav visibility rows. It must run on a live database with no long table lock. `users` is small, but check it.
- UI cases behind sign-in use the seeded test accounts in the test database only. Never a real person's account.
- Base: `main` at e53f4590 or later. Branch `feat/379-site-accounts-api`.

## Budget
- Attempts: at most 2 tries at the same step; then stop and report what you tried and what you need.
- Size: large. If the API surface turns out bigger than the table above, stop and report before going on.

## Done when
- [ ] Cases A.1–A.11, B.1–B.3, C.1–C.12, D.1–D.9, E.1–E.5 and F.1–F.3 pass, each with a test named after its case id.
- [ ] A contract test file pins every route, its auth, its 200 shape and its error codes. It also pins a signature fixture shared with spec 090: given a fixed secret, method, path, query, body, timestamp, nonce and actor, the expected signature hex.
- [ ] A test proves a read-API signature fails on identity routes, and the other way round.
- [ ] A grep test proves no response serializer can include `password`, `password_plain` or `remember_token`.
- [ ] With `site_identity.enabled` unset, every identity route returns 404, and the site behaves exactly as at e53f4590 (full suite: no new failures beyond the known list in the result doc of spec 372).
- [ ] `/org-chart` works for a CEO and an Admin, refuses Marketing, and shows the conflict message on a stale save.
- [ ] `qa/stories.md` has the stories with "Last run" filled.
- [ ] The result (`379-site-accounts-api.result.md`) is filled in, including the turn-on steps (the app_settings rows to set) and the rollback (unset `site_identity.enabled`).

## Out of scope
- Any bot code (spec 090).
- Moving other screens to the bot.
- A Google sign-in on the site's own `/login`.
- Changing the session or cookie setup. It was changed by hand on the server, to host-only cookies.
- Deleting `user_roles` or Spatie leftovers.
- Turning the API on in production. That is a separate step with the owner's yes.

## Report back
Fill in `docs/specs/379-site-accounts-api.result.md` from its template and commit it with the work. Include every ruling you made (`Ruling: <decision> — <why> — <cost if wrong>`) and the deferred minors, then message the reviewer that it's ready.

Push the branch only; no PR to production and no deploy. In the result, state:
- the final green output, naming any red test even if pre-existing;
- the accepted findings;
- **Merge danger**: one-way or two-way door, blast radius, how to revert.

Run the full suite on the tree that will be merged.
