# Result: Spec 385, an Owner role above CEO, one per company

Branch `feat/385-owner-role`, from origin/main 76110f28. No migration. Not pushed, merged or deployed.

## What changed

**The role and the helper** (`app/Support/AccountRoles.php`)

- New role `Owner` (`AccountRoles::OWNER`), first in `ALL` and in the identity API's `CONTRACT_ORDER`; `TOP = [Owner, CEO]`.
- One helper, `AccountRoles::isCeoOrOwner($role)` (also `User::isCeoOrOwner()`): true for CEO and Owner, in any case or spacing
  (it goes through `canonical`). It replaces every direct access comparison with `'CEO'` in `app/`, `routes/` and
  `resources/views/`: about 150 sites in 80 files (controllers, middleware, `AccessRule`, `NavAccess`, `SupplyAccess`,
  `ChatAccess`, `AiCheckerAccess`, `ChecklistBadge`, `SignInCheck`, `RefuseRememberedLoginUnlessCeo`, `routes/web.php`
  closures, and the views' own checks). Role lists that granted access (`['CEO', 'Marketing - OIC', …]`) became
  "`isCeoOrOwner($role) ||` the other roles"; SQL role lists that pick people (campaign assignment, chat group admins)
  name `owner` beside `ceo`. Normalizers that returned `'CEO'` now return the canonical name (`CEO` or `Owner`), and every
  check after them uses the helper.
- `rowRole($role)`: the Owner reads the CEO's per-role rows. Used by `NavLink::visibleFor`, so the Owner's sidebar is
  the CEO column of `/owner/nav-settings` (no Owner column; the CEO column header says "and Owner").
- Rules on top of CEO: `creatableBy(Owner)` = every role; `creatableBy(CEO)` = every role but Owner; Admin and
  Marketing - OIC lists unchanged. `mayActOn`: the Owner acts on anyone of its company; a CEO on anyone but an Owner
  (`owner_protected`); Admin and Marketing - OIC get `owner_protected` on an Owner, everything else as before.
  `giveRefusal($actor, $role)` names the refusal for a role the actor may not give.
- Messages: `owner_protected` "Only the Owner can change the Owner's account or give the Owner role."; `owner_taken`
  "This company already has an active Owner. A company has one Owner."

**One Owner per company** (`app/Support/CompanyOwners.php`): the one read of a company's active Owners (company-scoped
with `UserCompanies::scope`, never by id range, bounded). Checked before and again, locked, inside the write's
transaction, in: the identity API (create, role change, reactivate), `/accounts/create`, `/assign-roles` and the command.

**Where the Owner rules are enforced**

- Identity API (`People`): create and role change use `giveRefusal` and `owner_taken`; the last-CEO rule counts the CEOs
  and the Owner together (`last_ceo`'s message is now "…at least one active CEO or Owner."); the Owner may act on people
  (`target`); chart import accepts the Owner. `IdentityError` has `owner_protected` (403) and `owner_taken` (422).
- `/accounts/create` (`AccountController`): Owner is offered only to an Owner (from `creatableBy`), only in its own
  company, and refused when the company has an active Owner.
- `/assign-roles` (`RoleAssignmentController`): Owner is offered only to an Owner (without a Spatie `roles` row); a
  non-Owner giving Owner or changing the Owner's role gets 403 with the `owner_protected` message; a second Owner gets 422;
  an Owner's row is shown read-only to anyone else.
- `/owner/users` (`OwnerUsersController`): a CEO gets no reset on the Owner's row ("only the Owner resets this account")
  and 403 on a reset by POST; the platform owner never resets another company's Owner.
- Layout: the "view as role" menu is shown to the Owner too, its first choice reads "Owner (actual)".

**The data command** `users:set-owner` (`app/Console/Commands/UsersSetOwner.php`)

- `--user=<id>`: makes an existing user of an active company the Owner of its company (company from `Company::ofUser`).
  Refuses a missing or profile-less user, a deactivated user, an inactive company, and a company that already has another
  active Owner (names that Owner's user id only). A user who is already the Owner: "Nothing to do." (exit 0).
- `--company=<key> --email=<email> --name=<name>`: creates the account with role Owner, the company row (none for the
  server's own company while it is alone, as the identity API does), and `Hash::make(Str::random(64))` as the password.
  The password is never printed, logged or stored other than as the hash. Refuses an unknown or inactive company, a bad
  email or name, a company with an active Owner, an email already used (without printing it; if that account is already
  the company's Owner: "Nothing to do.").
- `--dry-run` writes nothing and says what it would do. Idempotent. All refusals exit 1.

**Tests** (`tests/Feature/Owner385/`, each named after its case; slice 385 added to `qa/stories.md`)

- `OwnerRouteWalkTest` (A.1, B.4), `CeoComparisonGrepTest` + `ceo-allow-385.php` (A.2), `OwnerMenusTest` (A.3),
  `OwnerLimitsTest` (B.1–B.4), `OwnerRolesTest` (helper, B.1, C.1), `SetOwnerCommandTest` (D.1–D.3), `OwnerSiteApiTest` (E.1).
- Spec 381's route walk moved unchanged into a trait (`tests/Feature/Company/381/GetRouteWalk.php`) that both walks use.
- Existing tests changed because they pin what 385 changes: `SiteIdentity/AdminRoleTest` F.1 (the role list now starts
  with Owner), `SiteIdentity/IdentityContractTest::test_the_roles_answer` (GET roles lists Owner first; a CEO is not
  offered it), `SiteIdentity/ReviewRound4Test` item 7 (it matched the old SQL text of the active-CEO read),
  `Accounts/CreateAccountTest` (a CEO's offered roles: Owner is not among them), and the two recorded one-company SQL
  fixtures of specs 368d M and 368f (`one-company-screens-sql.json`, `one-company-chat-sql.json`): the chat's group-admin
  read is now `TRIM(role) IN (?, ?)` (CEO and Owner) instead of `TRIM(role) = ?`; nothing else in them changed.
- Two places keep their old exact match on purpose: `/owner/private`'s Claude Action column (`roleSeesClaudeAction`, its
  test S-339.1.8 says a made-up spelling like `ceo` sees nothing: now exact `CEO` or `Owner`), and the Chatbot Inbox
  reply-roles list, which still stores and shows `CEO` (the settings answer is unchanged); who may send there is
  `isCeoOrOwner || in the list`.

## Route walk numbers (A.1)

393 GET routes per company (spec 381's walk minus its allow list), each walked as a CEO and as an Owner of the same
company. Zero routes differ; no 500.

| Company | 200 | 404 | 422 | 302 | 400 | 202 | 409 | 301 |
|---|---|---|---|---|---|---|---|---|
| Likha (CEO = Owner) | 319 | 30 | 24 | 14 | 3 | 1 | 1 | 1 |
| Incepxion (CEO = Owner) | 314 | 35 | 24 | 14 | 3 | 1 | 1 | 1 |

(The 404s are the routes spec 368d keeps to the server's own company and routes whose test row is missing; 422 and 400
are routes that need input the walk doesn't send. They are the same for the CEO.) B.4: every statement on a company table
that the Owner's pages run carries the Owner's company (spec 381's RouteGuard), both companies.

## Full suite

Through `C:\tools\likha-prun.sh` (402 units, about 8 minutes):

- main 76110f28 (with only the spec file): 10642 tests, 5 failing: `ExampleTest` (the app's `/` test),
  `ItemTableFitScriptTest` (catalog column widths), `SharedPagesBasePinTest` `/owner/private`, and two that pass on a
  rerun: `SequencePoolThroughputTest` BP-2-H and `AstraReplayCommandTest` S-31.3.
- This branch: 10670 tests, 3 failing, the first three above, and nothing else. `/owner/private`'s render hash is the
  same on main and here (374222…), so 385 doesn't change that page's HTML.

`users:set-owner` on a test database (sqlite file with the users, profiles and settings tables; a CEO with id
1000000001): `--user=1000000001 --dry-run` and `--company=likha --email=… --name=… --dry-run` printed what they would do
and the three tables were byte-identical after; the real `--user` run made it the Owner, a second run said "Nothing to
do.", and a create for the same company was then refused (exit 1) with the one-Owner message.

## The site API (item 5)

The identity API of spec 379 (`/api/gateway/site/identity/…`) carries roles: `sign-in`, `sign-in-google`, `users`,
`users/{id}`, `POST users`, `PATCH users/{id}`, `…/password`, `…/deactivate`, `…/reactivate`, `…/google` return the
user shape with `role`, and `GET roles` returns `roles` and `creatable_by_actor`. The Owner is served as `Owner`.
`GET roles` now answers `["Owner", "CEO", "Admin", "Marketing - OIC", "Marketing", "Data Encoder - OIC", "Data Encoder"]`,
and `creatable_by_actor` has Owner only for an Owner. This is a contract change for the bot (incepxionbot, spec 090):
its role picker and any check of `role == "CEO"` on its side need to know Owner. The site-read API of spec 357 carries no
roles.

## What the spec didn't decide (rulings taken, and open points)

1. **Handing the Owner role over.** With one active Owner per company and only an Owner able to give the role, an Owner
   can never give it to someone else directly: the other account would be a second active Owner (`owner_taken`). A
   handover today is: the Owner changes their own role to CEO (or is deactivated), then the operator runs
   `users:set-owner --user=<new>`. Open: whether to add an atomic "hand over" action.
2. **No password flow for the new Incepxion Owner.** The app has no password-reset or forgot-password flow (no such
   routes; `/profile` edits the name only). A CEO can't reset an Owner (B.2), and the Owner is the only one who could. So
   the account made by `--company … --email …` has a password nobody knows and can't sign in with a password until
   something sets one. Open: the planned bot-side Gmail sign-in (`sign-in-google` after a Gmail link, out of scope here),
   or an operator command to set an Owner's password, or allow the platform owner to reset it.
3. **The Owner is "exactly like a CEO" also for the server-owner powers.** `RefuseRememberedLoginUnlessCeo::isCeo` (used
   for remember-me, Horizon, and `CompanyNoOwner::isOwner`, the server-owner check) now accepts the Owner. Without it,
   user 1000000001 would lose the platform-owner and server-owner powers it has as a CEO the moment it becomes the Owner.
   Consequence: an Owner of the server's own company has the same server-wide reach as that company's CEOs (nav
   settings, platform owner if it is the configured id). The other company's Owner gets 404 there, as its CEOs do.
4. **Spelling.** The helper accepts any case and spacing (`owner`, ` CEO `), as `canonical` does. A few old checks were
   exact (`=== 'CEO'`); they now also accept `ceo`. The release pre-check below lists any non-canonical role spelling.
5. **One-Owner race.** The rule is a locking read inside the write's transaction, not a unique index (a partial unique
   index per company isn't possible with the company in `app_settings`). Two writes at the same instant in two
   transactions are serialized by the row locks only when they read the same rows; a gap remains for two creates of a new
   Owner at once. Very unlikely (only an Owner or the operator can make one); the command refuses a second.
6. **The last-CEO rule counts the Owner.** A company keeps at least one active CEO or Owner; so the last CEO can be
   demoted while the Owner is active.
7. **No migration.** The role is a string in `employee_profiles.role`; Owner needs no Spatie `roles` row (offered by
   code). The nav needs no Owner rows (the Owner reads the CEO's).
8. **Roles count.** The spec lists five roles; the repo also has Admin (spec 379). Admin is left as it was.
9. **Main has 5 failing tests, not 3** (listed under Full suite); two of them pass on a rerun.

## Release steps

Both servers deploy the same `main`; the data step runs on each server for its own company. Read-only checks first.

1. Pre-check (read-only, each server, bounded): the role spellings in use and that no Owner exists yet:
   `SELECT role, COUNT(*) FROM employee_profiles WHERE id > 0 GROUP BY role LIMIT 50;` Expect only the canonical names
   (and NULL/empty). Any other spelling of CEO still works (the helper is case-insensitive); note it.
2. Deploy as usual (push origin main; both sites). No migration. After the Likha push, stop the workers the Likha hook
   resumes, as every release.
3. Likha server: `php artisan users:set-owner --user=1000000001 --dry-run` — expect "Dry run: would make user 1000000001
   the Owner of likha (role now: CEO)". Then without `--dry-run`. Run it again: "already the Owner… Nothing to do."
4. Incepxion server: `php artisan users:set-owner --company=incepxion --email=<the Incepxion Gmail> --name="Incepxion Owner" --dry-run`,
   then without `--dry-run`. Note the user id it prints.
5. Check: sign in as user 1000000001 on likhaaitech.com: the same sidebar as before, `/owner/nav-settings`,
   `/owner/users`, `/assign-roles` open; the view-as menu reads "Owner (actual)". `/owner/users` as a Likha CEO shows
   "only the Owner resets this account" on the Owner's row.
6. Tell the bot side (spec 090) that `GET roles` now starts with `Owner` and the Owner signs in with role `Owner`.

## Risks and what to watch

- **Lock-out of user 1000000001**: if any CEO-only check was missed, the Owner loses a page it had. The route walk shows
  none on GET routes; POST actions are covered by the grep test, not walked. Watch the first day's 403/404s for user
  1000000001 (`access_records` and the logs). Fallback: set the role back to CEO (one row) — nothing else depends on Owner.
- **Bot contract**: the bot may treat an unknown role `Owner` as no access until it knows it (its own release).
- **The new Incepxion Owner can't sign in with a password** (open point 2).
- **Server-owner reach** of the default company's Owner (open point 3).
- The display-only allow list (`tests/Feature/Owner385/ceo-allow-385.php`) is reviewed; a new CEO comparison fails the
  test until it uses the helper or is listed with a reason.
