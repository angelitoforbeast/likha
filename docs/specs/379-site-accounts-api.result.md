# 379 result

Branch `feat/379-site-accounts-api`, based on `e53f4590` (live). Nothing was pushed or deployed. The head SHA is the
commit that adds this version of the file (`git log -1`).

Rounds:
- **1. The plan**, approved with the reviewer's rulings 1 to 10 (below).
- **2. Amendment 379-1** (the owner's decision, `handoff/379-site-accounts-api/AMENDMENT-1.md`, local only): no one sees a
  password, the CEO is the top account, and who resets whom.
- **3. Review of the developer rulings**: the three rulings marked "Mine" on the OIC targets, open reads and the 404 on a
  missing box are confirmed. People reads never return a password or its copy (`UserShape`, and the serializer grep in
  `IdentityContractTest`). Code comments and test names now state reasons, not ruling or amendment numbers. The sealed
  copy stays until the owner decides about the stored copies.
- **4. Code review**: nine items fixed, one commit each, test first (see "Round 4" below). Three points accepted unchanged.
- **5. Amendment 379-2**: no reversible copy of a password anywhere; the stored copies are cleared (see "Amendment 379-2" below).
- **6. Release review**: six items, the merge with main `363de7a1` and the release runbook (see "Release review" below).

## Changes

### The identity API (`/api/gateway/site/identity/…`, contract shared with bot spec 090)

- **`app/Services/SiteIdentity/IdentitySigning.php`**: key `HMAC-SHA256(root, "forbeast-site-identity-v1")`. The signed
  text is `SiteReadSigning::text` with `sha256(body bytes)`: `v1\nMETHOD\npath\ncanonical-query\ntimestamp\nnonce\nactor\nsha256hex(body)`,
  byte for byte the bot's `ReadSigner::signedText`. The canonical query is the read API's. The actor is `0` or a site user id.
- **`app/Http/Middleware/SiteIdentityGuard.php`**: checks in this order:
  1. The off switch: 404 `not_found` when `site_identity.enabled` is not `1`.
  2. A REMOTE_ADDR limit (300 a minute).
  3. The body: at most 256 KB, no `transfer-encoding`, none on a GET.
  4. The five `x-site-read-*` headers, 60 s skew, plain path characters only, and the signature. Every active company's
     secrets are tried (the host never chooses), with no early exit, and exactly one must match.
  5. Signer binding: for an actor other than 0, the signing company must be the actor's company.
  6. The nonce: one use in 180 s.
  7. A per-actor limit (120 a minute).

  Every 401 is the same `{error:"unauthorized"}` body. A log line carries the route, gateway, actor, status and ms, never a body.
- **`app/Http/Controllers/SiteIdentity/SiteIdentityController.php`** and the routes in `routes/api.php`: the 18 routes of
  the contract table, nothing more (pinned by the contract test).
  - It reads the exact signed body bytes (not Laravel's trimmed input).
  - The sign-in calls need actor 0; every other call re-reads the actor (`Actor::of`: it must exist, be active and belong to an active company; otherwise 403).
  - Errors are `{error, message}` (+ `chart` on a stale write).
  - Any other failure is a 503 that logs only the exception class.
  - `users` and `chart` carry an `ETag`, and `If-None-Match` gives 304.
- **`app/Services/SiteIdentity/People.php`**: every person lookup is `UserCompanies::scope(…, actor's company)`, so another
  company's person is 404 for everyone, the owner included.
  - Create checks `creatableBy`. Edit, reset, deactivate and reactivate check `AccountRoles::mayActOn` (amendment 379-1).
  - The company keeps one active CEO (`last_ceo`).
  - Passwords are 6 to 255 characters (ruling 4).
  - A reset writes the hash only (an old copy is cleared, amendment 379-2) and a new remember token, and ends the user's sessions (`setPassword`, shared with `/owner/users`).
  - Create is idempotent per actor and key (24 h, under a cache lock).
- **`app/Services/SiteIdentity/SignInCheck.php`**: the sign-in rules.
  - An unknown email still runs one hash check (against a dummy hash).
  - Failures are counted per email (10) and per client IP (30) in 15 minutes, and the count is checked before any hash.
  - Inactive person → 401. Inactive company → 403 `company_inactive`.
  - The allowed_ips rule of `AllowedIpMiddleware` is applied to the signed `client_ip`: CEO exempt, loopback refused, the user's company's list.
- **`app/Services/SiteIdentity/UserShape.php`**: the only serializer, the 8 fields from named columns.
- **`SiteReadGuard::roots()`** is now public, so both guards read the same per-gateway secrets. Its behaviour is unchanged.

### Roles (F) and amendment 379-1

- **`app/Support/AccountRoles.php`**:
  - `ADMIN` sits right below CEO in `ALL`.
  - `creatableBy`: CEO all; Admin all but CEO; Marketing - OIC all but CEO and Admin.
  - `managesChart` and `managesUsersList`: CEO and Admin.
  - `mayActOn`: CEO anyone; Admin anyone but a CEO (`ceo_protected`); Marketing - OIC only Marketing, Data Encoder - OIC and Data Encoder.
  - `CONTRACT_ORDER` is the role list of `GET roles`.
- **`NavSettingsController::ROLES`** has Admin, so the matrix shows its column.
- **Migration `2026_12_15_379100_site_identity_google_subject_and_admin_role`**:
  - `users.google_subject`: nullable, unique. On MySQL 8.4 the column is INSTANT and the index INPLACE, so there is no long lock.
  - The Spatie `Admin` role.
  - Admin nav rows: a copy of Marketing - OIC's on every link, plus visible on `/accounts/create`, `/owner/users` and `/org-chart`.
  - The "Org Chart" nav link (Settings), visible to CEO and Admin only.
  - It reruns safely, and `down()` removes what it added.
- **`/owner/users`** (`OwnerUsersController`, `owner/users.blade.php`):
  - A CEO or an Admin opens it, each for their own company.
  - No `password_plain` is read and nothing is decrypted. The password column holds only a "Reset password" button, or
    "only a CEO resets this account" for a row the viewer may not act on.
  - The reset answers `{ok, id}` without the password, and an Admin resetting a CEO gets 403 `ceo_protected`.
  - No password copy is written (amendment 379-2).
  - `/owner/users` keeps its own minimum of 4.
- **`/login`** (ruling 3): while `site_identity.enabled` is set, a person with `employee_profiles.status = Inactive` gets
  "Invalid credentials." before the login (no Login event, no session). Switch off: as at e53f4590.
- **`php artisan site-identity:inactive-report`**: per active company, the deactivated people who signed in during the
  last 30 days, as counts and user ids (no names, no emails). Read-only.

### The org chart (D)

- **`app/Support/OrgChart/OrgChart.php`**: a port of the bot's `App\Chart\OrgChart` (spec 077) with its texts.
  - Rules: 500 boxes, titles of 1 to 80 characters (`Str::trim`, no control characters), one person per box, no cycles,
    a person in one box, 12-hex ids, 32-hex add keys.
  - The bot's `leavers` is not ported. `adds` keeps 200 keys (ruling 7).
  - A whole-chart parse (used by import) gives the FULL, CYCLE and TITLE texts instead of the bot's generic "could not be read".
- **`app/Support/OrgChart/OrgChartStore.php`**: the rows `company.<slug>.org_chart` (JSON `{v, boxes, adds}`) and
  `company.<slug>.org_chart_version`.
  - Each change runs in one transaction with `lockForUpdate` on the version row, reads the chart again, and refuses a stale version (409 with the current chart).
  - A person may sit in a box only while active in the company.
  - A box whose person left is emptied before it is filled again.
  - Import works only into an empty chart and only for a CEO (the controller checks), under the same rules.
- **`/org-chart`** (`OrgChartPageController`, `resources/views/org-chart/index.blade.php`, under `auth` + `allowed_ip`):
  - CEO or Admin of the company only; anyone else gets 404.
  - `<x-layout>` with the existing sidebar, an indented tree, and add, rename, move under, fill, empty, move person and remove.
  - Each change is a JSON call through the same store with the loaded version.
  - On a 409 the page shows "Someone else changed the chart. Reload." and returns before it replaces the chart or clears a form.
  - An unreadable chart shows "The chart can't be read." and no controls.

## Rulings

From the reviewer (round 1):
- Ruling: the identity label is `forbeast-site-identity-v1` and actor `0` is the sign-in actor — agreed with 090 — the
  bot's `ReadSigner::ACTOR` refuses 0, so 090 needs its own actor rule.
- Ruling: signer binding for actor ≠ 0 (the same 401 body as a bad signature); sign-in accepts either company's
  signature and answers the user's own company — a leaked secret of one company can't manage the other's people — none.
- Ruling: deactivated = `employee_profiles.status = 'Inactive'`. While the API is on, it also blocks `/login`.
  `site-identity:inactive-report` runs before turn-on — cost if wrong: deactivated people still in use lose `/login`
  at turn-on (the report lists them first).
- Ruling: API create and reset take 6 to 255 characters; `/owner/users` keeps 4; C.10 changed — none.
- Ruling: an Admin on `/owner/users` lists and resets their own company's people and never sees `password_plain`
  (superseded by amendment 379-1: no one sees it).
- Ruling: the chart write shapes. `PATCH boxes/{box}` takes exactly one of `{title}`, `{parent_id}` or `{user_id}`
  (null empties the box), `POST moves` takes `{user_id, box_id}`, every write carries `version` and an add carries
  `add_key`. They are pinned in `IdentityContractTest::CHART_BODIES`.
- Ruling: `adds` keeps 200; both limits of A.8; the ETag; the local-environment IP exemption mirrored.

Mine:
- Ruling: Marketing - OIC's narrow target list (Marketing, Data Encoder - OIC, Data Encoder) applies to edit, deactivate
  and reactivate too, not only reset — the amendment says "the same limits" — cost if wrong: an OIC can't edit a peer
  OIC (a CEO or Admin can).
- Ruling: making or changing a CEO account by a non-CEO is `ceo_protected`. Any other role the actor may not give is
  `forbidden` — C.3 names no code — cost if wrong: the bot shows another message.
- Ruling: reads (`GET users`, `users/{id}`, `roles`, `chart`) are open to any active person of the company; writes
  follow the role rules — the bot decides who sees which screen — cost if wrong: a Marketing person can list their
  company's people through the bot (only the 8 safe fields).
- Ruling: deleting a box that is not in the company's chart is 404 `box_missing`. The bot's own chart treats "already
  gone" as no change. The version check already refuses a stale double submit, and D.3 asks for 404 — cost if wrong: the
  bot must treat a 404 on delete as done.
- Ruling: `chart_unreadable` is 422 (D.8 asks only for "not 500") — none.
- Ruling: `google_email` is checked as an email when sent but not stored (the spec stores only the subject) — none.
- Ruling: deactivating also rotates the remember token and ends the person's sessions, like a reset — cost if wrong: none.
- Ruling: the users page and the API share one password write (`People::setPassword`). The page keeps the session of
  the person resetting — as before — none.

## Story changes

- C.10: "5 → 422; 6 and 255 → ok" (ruling 4).
- C.13 to C.15 are new (amendment 379-1). F.4 and F.5 are new (amendment 379-1: no password shown; an Admin can't reset a CEO on `/owner/users`).
- B.4 is new (ruling 3). K1 to K8 are the contract cases of "Done when".
- Amendment 379-1 removed the CEO's password list from `/owner/users`. Spec 369's B-cases ("the CEO sees a password …")
  now read "never shown", and the existing tests were changed to match (below).
- C.9 in the spec is stale and the spec is left as written: it says a reset sets "the hash and the sealed copy
  (`PasswordCopy`)". Since amendment 379-2 a reset sets the hash only and clears an old copy, and `PasswordCopy` is gone;
  the test is `PeopleTest::test_C_9_a_reset_sets_the_hash_only_ends_sessions_and_never_returns_the_password`.

## Tests

### New tests (`tests/Feature/SiteIdentity/`, 98 tests)

| File | Tests | Cases |
|---|---|---|
| `SiteIdentityTestCase.php` | base | migrations, two companies, an independent signer (not the app's), `api()`, `signIn()`, `assertError()` |
| `SignInTest.php` | 14 | A.1 to A.11, actor 0 only |
| `PeopleTest.php` | 28 | C.1 to C.15, list (100 a page), deactivate and reactivate, an inactive actor |
| `GoogleLinkTest.php` | 6 | E.1 to E.5 |
| `LoginUnchangedTest.php` | 5 | B.1 (both addresses), B.2, B.3, ruling 3 at `/login` |
| `ChartApiTest.php` | 10 | D.2 to D.9 through the API, who writes, remove refusals |
| `OrgChartPageTest.php` | 6 | D.1, D.3, D.5, D.6, D.8 on `/org-chart`; CEO and Admin only |
| `ChartRulesTest.php` | 6 | the ported rules and texts, `adds` 200, unparseable stored charts |
| `AdminRoleTest.php` | 8 | F.1 to F.3, amendment 379-1 on `/owner/users` |
| `IdentityContractTest.php` | 14 | the fixtures, cross-rejection with the read key, every route, off switch, shapes, ruling 6 bodies, ETag, signer binding, tamper, errors, the serializer grep, a one-company server |
| `InactiveReportTest.php` | 1 | ruling 3's report |

The contract fixtures for 090 (`IdentityContractTest::FIXTURES`):
- sign-in, root `test-root-secret-379`, `POST /api/gateway/site/identity/sign-in`, ts `1765800000`, nonce
  `0123456789abcdef0123456789abcdef`, actor `0`, body `{"email":"ana@example.test","password":"pw-379","client_ip":"203.0.113.7"}`:
  - body sha256 `db1812593ce4707f20e2228a550d7c03e670da2c94e0030432b47076653e7eb6`;
  - identity signature `1394f1cfaa3b8cd3dc5d14c26750e8200641c793929997b84333d39349786e92`;
  - the same request under the read key: `b4cfba36f297ab35bbb117ed5003aeee6eaf5f5d81db9c2671f2423c3d9e1225`.
- `GET users?page=2`, actor `12`: `0c6f61bdae56e35e476ff2bb7c46b7807d9b0aee4b33457b2fcdf8a8fdd77a32`.

### Existing tests changed

Each change follows amendment 379-1 (no password shown or echoed) or F (Admin in the role list); nothing else was loosened.
- `Accounts/CreateAccountTest`: the CEO's offered roles now include Admin after CEO (F.1).
- `Accounts/PasswordCopyTest`:
  - A2: the reset answers `{ok, id}`.
  - B1, B2, B3, D1 and D2 are renamed to say what they now check (for example `test_S_369_B1_a_copy_set_before_the_migration_is_sealed_and_never_shown`). They assert that the sealed copy is still written and that
    no page shows it (B1 to B3), or that the page loads without reading it (D1, D2).
  - B4, A1, A3 and D3 are unchanged.
- `Accounts/AccountCreatorTest`: the AR3 creator test is renamed `test_AR3_an_account_by_a_marketing_oic_is_on_owner_users_with_its_creator_and_no_password`. It asserts the creator is listed
  and the password is not.
- `Auth/OwnerPasswordChangeTest`, `Auth/EndOpenSessionsTest`: the reset answer has no `password`.
- `Company/368d/A/UsersAccessTest`: item 1, both tests: the password is no longer seen. The first test is renamed `…_and_no_password`.
- The three one-company SQL pins were re-recorded with their own switches:
  - `368d/A` (`S368D_RECORD_FIXTURE`), `368l` (`S368L_RECORD_FIXTURE`), `368d/M` (`S368D_M_RECORD_FIXTURE`);
  - each diff was read before re-recording, and the only changes are on `/owner/users`;
  - the list has no `password_plain` and one fewer column check;
  - the reset gains one read of the target's role (the CEO protection), and its update writes the same columns in another order;
  - the nav settings screen lists one more link id (Org Chart).

### Runs

Red lines: each tests commit run before its code.

| Slice | Tests commit | Result there |
|---|---|---|
| F + amendment | `9cd375c9` | AdminRoleTest 8 errors; PasswordCopy 6, AccountCreator 1, CreateAccount 1, OwnerPasswordChange 1, EndOpenSessions 2 failures |
| A, C, E + contract | `d4e33fbc` | SignIn 14/14, People 28/28, GoogleLink 6/6 fail; IdentityContract 12 failures + 2 errors of 14 |
| B (ruling 3) | `dfb9476a` | LoginUnchanged 1 failure of 5 (B.1 to B.3 already pass: `/login` is unchanged) |
| D | `05d9938d` | ChartApi 9 failures + 1 error of 10, OrgChartPage 6/6, ChartRules 6 errors |
| Inactive report | `3bc3a582` | 1 error |
| SQL pins (after F code, before re-record) | full run 1 | `368d/A` OneCompanySql + 2 UsersAccess, `368l` OneCompanySql, `368d/M` OneCompanyScreensSql |

Green:
- `tests/Feature/SiteIdentity`: OK, 98 tests.
- `tests/Feature/Accounts`: OK, 79 tests. `tests/Feature/Auth`: OK, 58 tests.
- `Company/368d/A`: OK, 26. `368l`: OK, 13. `368d/M`: OK, 13.
- Every changed PHP file passes `php -l`.

Full suite on `265541d1` (`C:\tools\likha-prun.sh`, 396 groups, 12 at a time; the tree to merge, plus this doc and
`qa/stories.md`): **10,422 tests, 7 failing, 28 skipped** (272,352 assertions in the logs).

The 7 failures, none from this branch:
- 3 known (372 result): `ExampleTest`, `ItemTableFitScriptTest`, `SharedPagesBasePinTest` `/owner/private`.
- 4 parallel flakes that pass alone on the same tree, all in timing or bulk tests this branch does not touch:
  - `Chatblast/BigBroadcastTest` S_167_1: 10 tests pass, 1 PHPUnit deprecation;
  - `Chatblast/SequencePoolThroughputTest` BP_2_H: OK, 18;
  - `MetaAds/MetaAdsAdLinkTest` S1: OK, 24;
  - `NightRun/AstraAddressRulesTest` S_26_18: OK, 100.

The first full run (before the SQL pins were re-recorded) also had 5 other flakes that passed alone:
`Company/368c/S4/AdPagesUploadTest` (OK 16), `368d/C/JntCompanyGapsTest` (OK 7), `368f/ChatPerCompanyTest` (OK 12),
`Jnt/JntLabelsAheadTest` (OK 20) and `SequencePoolThroughputTest`.


## Round 4 (code review)

**Who `CompanyNoOwner::isOwner` matched before the fix:** not one fixed account. It is any user whose profile role is
exactly `CEO` and whose company is the server's default company (`config('company.default')`, from `APP_COMPANY`),
which includes a CEO with no `company.user.<id>` row. So on each server every CEO of that server's own company had the
cross-company reset (`/owner/users`), the company picker on `/accounts` and the cross-company `/assign-roles`. I did
not count those accounts on production (no production access from here); a read-only count for the reviewer:
`SELECT COUNT(*) FROM employee_profiles ep WHERE LOWER(TRIM(ep.role)) = 'ceo' AND ep.user_id NOT IN (SELECT CAST(SUBSTRING(s.\`key\`, 14) AS UNSIGNED) FROM app_settings s WHERE s.\`key\` LIKE 'company.user.%' AND s.value <> '<server company>')`.

| Item | Commit | Red before the fix | Change |
|---|---|---|---|
| 1. Owner's cross-company power | `c724231c` | `PlatformOwnerTest` 4 errors + 1 failure of 5 | `CompanyNoOwner::isPlatformOwner`: the owner as before, active, and named by the app_settings row `platform.owner_user_id`. Used by `/owner/users` reset, `/accounts` company picker and `/assign-roles`; anyone else is bound to `Company::ofUser(Auth::user())`, and a posted `company` naming another company is refused (it was silently ignored). The API was already bound for everyone. |
| 2. Switch off = `e53f4590` | `c73bef05` | `SwitchOffTest` 3 failures + 1 error of 5 (the no-password case already passed) | `/org-chart` 404 when off; the Org Chart link is created inactive and `site-identity:switch on/off` flips the row and the link together; `AccountRoles::adminLive()` gates Admin: not offered on `/accounts` or `/assign-roles`, and an Admin account opens nothing while off. |
| 3. OIC role change | `1b8dbd5c` | 1 of 2 | The new role must pass `mayActOn` too, so an OIC moves people only among its three target roles. |
| 4. Sign-in timing | `64f0b4c8` | 1 failure (2 hash operations for an unknown email on a worker's first call) + 1 error | `SignInCheck::DUMMY_HASHES`: fixed bcrypt hashes for costs 4, 10 to 14; the one at `hashing.bcrypt.rounds` is checked for an unknown email. The test counts hash operations through the facade: one each for an unknown email, a wrong password and a right one. |
| 5. Rate limits | `a3581914` | 4 of 4 (the 121st sign-in in a minute was 429) | Actor 0 has no actor bucket. Per address: refused calls capped at `site_identity.unsigned_per_minute` (300), signed calls at `site_identity.signed_per_minute` (6,000), both config. 150 sign-ins a minute from different client IPs pass. |
| 6. Chart size | `e350bacd` | 1 failure + 1 error of 2 | `OrgChart::checked()` (every change, and an import) refuses past `MAX_BYTES` = 60,000 encoded bytes with 422 `chart_too_large`; nothing stored, version unchanged; the page answers the same. No column change. |
| 7. Last-CEO check | `0cf03682` | 1 failure + 1 error of 2 | `People::activeCeosQuery` reads every active CEO row of the company `lockForUpdate`, the actor's own included, inside the deactivate and role-change transactions. Locking only the other CEOs would let two CEOs deactivate each other at once. The test checks the read runs inside the transaction and that MySQL compiles it `for update`. |
| 8. Deactivation ends sessions | `95ab757a` | 1 of 1 (the token was rotated, not cleared) | API deactivate deletes the person's sessions and sets `remember_token` to NULL. `/owner/users` has no deactivate action on this branch, so the API is the only deactivation path it touches. Sessions are deleted only with the database session driver (the default in `config/session.php`); another driver keeps open sessions until they expire. |
| 9. Missing tests | `8e8943d2` | passed on the first run (the rule was already there); a mutation run without the CEO check fails it | An Admin reactivating a CEO is 403 `ceo_protected`; an OIC reactivating an Admin or a peer OIC is 403. The owner checks are in item 1 and `/org-chart` with the switch off in item 2. |

Existing tests changed in round 4:
- `Accounts/CreateAccountTest`: back to its `e53f4590` text, plus one helper. Its CEO role lists come from
  `offOffered()` (every role but Admin) because the switch is off there; the Admin data set is gone (78 tests, was 79).
- `Company/368d/A/UsersAccessTest`:
  - the owner's cross-company reset and company picker now first set the `platform.owner_user_id` row, and check the
    refusal before it;
  - a non-owner's `company` field naming another company is now refused (it was ignored).
- `Company/368d/A/AssignRolesCompanyTest`: the owner sets the row first; the one-company check ignores the single
  `site_identity.enabled` read.
- `Company/368d/A/fixtures/one-company-sql.json`: re-recorded (`S368D_RECORD_FIXTURE`); the only change is that read,
  on the `/accounts` step.

Round 4 runs:
- `tests/Feature/SiteIdentity`: OK, 123 tests. `Accounts`: OK, 78. `Auth`: OK, 58. `Company/368d`: OK, 118.
- Full suite on `8e8943d2` (396 groups, 12 at a time): **10,446 tests, 7 failing**. 3 known (`ExampleTest`,
  `ItemTableFitScriptTest`, `SharedPagesBasePinTest` `/owner/private`). 4 parallel flakes that pass alone:
  `SequencePoolThroughputTest` (OK 18), `368c/S4/AdPagesUploadTest` (OK 16), `368d/C/JntCompanyGapsTest` (OK 7) and
  `AstraReplayCommandTest` (OK 19; also on the 372 result's flake list).

Accepted unchanged (the reviewer's call): the API password minimum stays 6; actor-0 sign-in may be signed by either
company's key (the key holder is the bot itself); an Admin may act on another Admin.

## Amendment 379-2 (no password copy)

| Item | Commit | Red before the fix | Change |
|---|---|---|---|
| Stop writing the copy | `2069b7ed` | `NoPasswordCopyTest` 3 of 4 (create on `/accounts`, create on the API, reset on `/owner/users` and the API) | `AccountController::store` and `People::create` write only the hash; `People::setPassword` (the `/owner/users` reset and the API reset) writes the hash and sets `password_plain` to NULL, so a reset also clears an old copy. A name, email or role change never touched the column (tested). |
| Clear the stored copies | `3592d346` | 4 of 4 (no migration yet) | `2026_12_15_379200_clear_password_copies`: `password_plain` to NULL in batches of 5,000 existing ids (keyset by id, so a moved company's ids near 1,000,000,000 cost no empty passes), 0.2 s between batches, `whereNotNull` so a rerun changes nothing. No other column is touched (`password`, `remember_token` and `updated_at` are compared before and after). The column stays. `down()` restores nothing. |
| Remove every reader | `75de602c` | `PasswordCopyNotMovedTest` 2 of 3 (the move carried the copy and needed the source key for it); `NoPasswordCopyTest` code check 1; `PasswordCopyMigrationTest` C7 1 (the 369 `down()` decrypted copies back to readable text) | `App\Support\PasswordCopy` is deleted. The move tool's catalog marks `users.password_plain` as `never`: written as NULL on the target, never decrypted or re-encrypted, and no longer a reason to need the source key or a "held" line. The 369 migration now changes only the column type, in both directions; it never reads, seals or opens a value. No page, export or view reads the column (`/owner/users` already did not). |

Tests asked for, and where:
- no code path writes a non-NULL copy after create, reset, change and import: `SiteIdentity/NoPasswordCopyTest` (create
  on `/accounts` and the API, reset on `/owner/users` and the API, a name, email and role change). No import creates
  users or sets a password: the org chart import holds titles only, and the move tool is tested below.
- the migration leaves zero non-NULL copies and does not touch the hashes: `SiteIdentity/ClearPasswordCopiesTest`
  (also: about 12,000 rows plus one id above 1,000,000,000 clear in 3 or 4 updates, each covering at most 5,000
  rows; a second run; `down()`).
- a person still signs in with their unchanged password after the migration: `ClearPasswordCopiesTest` (`/login` and
  the bot's sign-in).
- the move tool and `company:check` pass with the column NULL: `CompanyMove/PasswordCopyNotMovedTest` (setup,
  `--verify` and `company:check`; a source copy without the source key). The CompanyMove folder passes whole (147).

Existing tests changed: `Accounts/PasswordCopyTest` (A1 to A3 assert no copy; B1 runs the clearing migration; D3, which
tested the deleted class, is removed), `Accounts/PasswordCopyMigrationTest` (C1 to C6 rewritten for a type-only
migration, C3 and C4 removed, C7 added), `CreateAccountTest` AR-2, `AccountCreatorTest` AR-3, `PeopleTest` C-9 (renamed
`test_C_9_a_reset_sets_the_hash_only_ends_sessions_and_never_returns_the_password`), `AdminRoleTest`,
`CompanyMove/HoldEncryptedTest` (no `users.password_plain` line; the other three encrypted columns still refuse or are
held), `CompanyMove/SetupPhaseTest` (the moved user has NULL). Tests that seeded a copy now use `Crypt` directly. The
368d/A SQL pin is re-recorded: the account step's `update users set password_plain = ?, created_by = ?` becomes
`update users set created_by = ?`, and its two column checks (`hasColumn('users', 'password_plain')`) are gone.

Runs on `75de602c`:
- `SiteIdentity` OK (132), `Accounts` OK (76: D3, C3 and C4 removed, C7 added), `Auth` OK (58), `Company/368d` OK (118),
  `Company/378` OK (58), `CompanyMove` OK (147), `Boardroom` OK (80, 3 skipped as before).
- Full suite (396 groups, 12 at a time): **10,456 tests, 7 groups failing**. 3 known (`ExampleTest`,
  `ItemTableFitScriptTest`, `SharedPagesBasePinTest` `/owner/private`). 4 parallel flakes that pass alone:
  `SequencePoolThroughputTest` (OK 18), `368c/S4/AdPagesUploadTest` (OK 16), `368d/C/JntCompanyGapsTest` (OK 7) and
  `MetaAds/AdsUploadVideoColumnsTest` (OK 19). The last one is new on the flake list: it failed in the same run as
  `AdPagesUploadTest`, on the same ads upload path, which 379 does not touch.

**Irreversible.** Once the migration runs, the copies are gone from the database; nothing can show a password again.
RDS automated backups and snapshots taken before the release still hold the copies until they expire: encrypted with
that server's app key in backups after the 369 release, readable text in older ones. A restore of such a backup brings them back, and the migration then has to run again.

**Dry-run count** (read-only, the reviewer runs it on each production database before the release):

```sql
SELECT COUNT(*) AS copies, MIN(id) AS first_id, MAX(id) AS last_id,
       (SELECT COUNT(*) FROM users) DIV 5000 + 1 AS batches
FROM users
WHERE password_plain IS NOT NULL;
```

`copies` is the number of rows the migration changes, `batches` the number of updates (one per 5,000 users, about 0.2 s
apart); after it, `copies` must be 0.

## Release review (round 6)

| Item | Commit | Red before the fix | Change |
|---|---|---|---|
| 1. Rollback with two migrations | `fd589cce` | doc | "Rollback": both 379 migrations are rolled back first, newest first, by `--path` (`--step=2` only while they are the last run), then the code is reverted. `379200`'s `down()` restores nothing. |
| 2. No range lock on users | `08da6e33` | `CeoRaceTest` lock shape 1 error, lock scope 1 failure | The active CEO ids are read without a lock (`People::activeCeoIdsQuery`), then `People::lockUsersQuery` locks `users WHERE id IN (the CEOs and the target) ORDER BY id FOR UPDATE`: primary-key record locks only. The profiles of those ids are then read with a locking read (`employee_profiles.user_id` has the foreign-key index, so record locks too). |
| 3. Re-read the target under the lock | `08da6e33` (same code as item 2) | `CeoRaceTest` 3 failures: a deactivation and a role change of someone made CEO just before the write passed (200), an Admin deactivated someone made CEO just before (200) | Deactivation and role change take the decision from the locked read: the target's role and status as committed now, the other active CEOs among the locked rows (`last_ceo`), and `mayActOn` again (an Admin on someone just made CEO: `ceo_protected`). A fourth case (the other CEO deactivated just before) was already safe; it stays as a guard. |
| 4. Admin hidden with the switch off | `78b7147c` | `SwitchOffTest` 2 failures (`/roles` listed Admin; `/owner/nav-settings` had an Admin column) | `/roles` leaves the Admin row out while off (filtered after the same `roles` read). `NavSettingsController::roles()` is the list before 379 while off (page, save, reset, new link, view-as); a save while off leaves the Admin rows untouched. `ROLES` keeps all six for the cache reset. The 368d/M SQL pin is re-recorded: two switch reads (the page and the save); the 368e/E2 pin, one on `/roles` (`a78c6ad6`). |
| 5. Refusal text | `269ccc20` | `PlatformOwnerTest` 1 failure | A non-owner naming another company on `/accounts` gets "You can make accounts only in your own company." (no list is shown to them). |
| 6. Spec text | `fd589cce` | doc | The spec is left as written; its stale C.9 line is noted under "Story changes". |

Merge with main (two merges; nothing pushed):
- `d74e8d59` merges `a8e6c490` (380 and 381's index); `363de7a1` was not on GitHub yet. Only conflict: `qa/stories.md`,
  both sections kept.
- `6c6a9580` merges `363de7a1` (381) once it was on GitHub. Conflict: `RoleAssignmentController::ownCompany`. 381 L23
  made `/assign-roles` own-company for everyone ("not an owner screen"); 379 had let the platform owner cross. Kept
  381's rule: it is stricter and still means nobody but the platform owner reaches another company anywhere. 379's
  Admin filter on that page stays. `PlatformOwnerTest` now expects 404 for the owner on another company's person there,
  200 in its own company.
- 381's route guard (`Company/381/EveryGetRouteTest`) flagged 379's `/owner/users` list for the default company: its
  scope is `UserCompanies::scope`'s NOT IN form, which the guard cannot read (the same harness limit 381 lists for the
  staff lists). The allow entry for the old `"u"."password_plain"` query, which 379 removes, is replaced by one for
  379's query with that reason.

Runs on the merge (`6c6a9580`, then `a78c6ad6`):
- `SiteIdentity` OK (140), `Accounts` OK (76), `Auth` OK (58), `Company/368d` OK (118), `Company/378` OK (58),
  `Company/380` OK (41), `Company/381` OK (94), `CompanyMove` OK (147), `Company/CompanyScanTest` OK (6).
- Full suite on `6c6a9580` (398 groups, 12 at a time): **10,601 tests, 5 groups failing**:
  - 3 known (`ExampleTest`, `ItemTableFitScriptTest`, `SharedPagesBasePinTest` `/owner/private`);
  - `AstraReplayCommandTest`, a parallel flake that passes alone (OK 19);
  - `Company/368e/E2/OneCompanySqlTest`: the `roles_index` step gains the switch read of item 4 (switch off and on), as
    expected. Re-recorded in `a78c6ad6` (`S368E_E2_RECORD_FIXTURE`; only those two lines change); `Company/368e` then
    OK (69).

  No other new failure.

## Release runbook (this release: the switch stays off)

Releases the branch with `site_identity.enabled` unset. What changes for people at the push: no password is shown
anywhere, the stored password copies are cleared, an Admin never acts on a CEO, and only the platform owner reaches
another company's people on `/owner/users` and `/accounts` (`/assign-roles` is own-company for everyone since
381). Everything else behind the switch stays off.

1. **Before the push**, read-only, on each production database (production has 3 copies today, per the coordinator):

   ```sql
   SELECT COUNT(*) AS copies, MIN(id) AS first_id, MAX(id) AS last_id,
          (SELECT COUNT(*) FROM users) DIV 5000 + 1 AS batches
   FROM users
   WHERE password_plain IS NOT NULL;
   ```

   Also confirm the switch is unset (no row):
   ``SELECT value FROM app_settings WHERE `key` = 'site_identity.enabled';``
2. **Push.** The Incepxion hook runs `php artisan migrate --force`, so both 379 migrations run at the push:
   `2026_12_15_379100_site_identity_google_subject_and_admin_role` (the nullable `google_subject` column, the Admin role
   and its nav rows, an inactive Org Chart link) and `2026_12_15_379200_clear_password_copies` (irreversible). The
   Likha hook does not migrate: run `php artisan migrate --force` there right after its push.
3. **After the push**, on each database: the same count gives `copies = 0`; `php artisan migrate:status` shows both 379
   migrations ran; `php artisan company:check` passes.
4. **Insert the platform owner row** on each server, with the user id the coordinator gives (read-only check first:
   the id is an active CEO of that server's company):

   ```sql
   INSERT INTO app_settings (`key`, `value`, `created_at`, `updated_at`)
   VALUES ('platform.owner_user_id', '<user id>', NOW(), NOW());
   ```

   Until it is in, no one resets, creates or changes the role of another company's people (each company's CEOs keep
   their own). It is read on each request, with no cache, so it takes effect at once.
5. **The switch stays unset.** Do not run `site-identity:switch on`: the identity API and `/org-chart` answer 404, the Org
   Chart link stays hidden, and Admin is listed nowhere (`/accounts`, `/assign-roles`, `/roles`, `/owner/nav-settings`).
   Turning it on later is the "Turn-on steps" below, from step 3.
6. Smoke, as the owner on each site: `/owner/users` shows no password column values and only "Reset password";
   `/roles` and `/owner/nav-settings` list no Admin; `GET /api/gateway/site/identity/roles` answers 404.

Rollback: "Rollback" below. The cleared copies never come back.

## Turn-on steps

Nothing is on until step 5. The migration alone adds a nullable column, the Admin role, its nav rows and an inactive
Org Chart link; the API answers 404, `/org-chart` is 404, and Admin is offered nowhere.
1. **At deploy, before anyone needs another company's people:** set the app_settings row `platform.owner_user_id` to the
   platform owner's user id on each server (review item 1). Until it is set, no one resets, creates or changes the role
   of another company's people on `/owner/users` or `/accounts`; each company's CEOs keep their own (`/assign-roles` is
   own-company for everyone, spec 381).
   Read-only check first: `SELECT id FROM users WHERE id = <the id>` and that its profile role is CEO of the server's company.
2. Run the dry-run count of amendment 379-2 (read-only, below) on each server, then deploy, then `php artisan migrate`. The
   Likha hook does not migrate, so run it on each server. This migrate clears every stored password copy for good,
   whatever the switch says.
3. `php artisan site-identity:inactive-report` on each server. Every person listed loses `/login` at step 5: reactivate
   them first if they still work.
4. Check that each company that will call has its incepxionbot (or forbeast) site secret: `ForbeastSite::secret` per
   company, `company:check`. The bot (090) must sign with `HMAC-SHA256(that secret, "forbeast-site-identity-v1")`.
5. `php artisan site-identity:switch on` on each server: it sets `site_identity.enabled` = `1` and activates the Org
   Chart link in one transaction. Use the command, not a hand edit of the row, so the link follows.
6. Smoke: an unsigned `GET /api/gateway/site/identity/roles` answers 401 (not 404); the bot's sign-in works for a test
   account of the test database first.

Optional config (defaults shown): `SITE_IDENTITY_UNSIGNED_PER_MINUTE=300` (refused calls per address),
`SITE_IDENTITY_SIGNED_PER_MINUTE=6000` (signed calls per address). The same values go to Likha and Incepxion.

## Rollback

- Fast: `php artisan site-identity:switch off`. Every identity route answers 404 again, `/org-chart` is 404 and its link
  hidden, Admin is offered nowhere and an Admin account opens none of the CEO-and-Admin pages, and `/login` stops
  refusing deactivated people. The chart rows, the Admin role and `google_subject` stay and harm nothing.
- Full: spec 379 has two migrations. Roll them back **before** reverting the code (the code is what holds their
  `down()`), newest first, by path, so a later migration of another spec is never rolled back by mistake:
  1. Move any Admin to another role first: the Admin nav rows go with the role.
  2. `php artisan migrate:rollback --path=database/migrations/2026_12_15_379200_clear_password_copies.php`. Its `down()`
     restores nothing: the cleared password copies are gone for good (see "Amendment 379-2").
  3. `php artisan migrate:rollback --path=database/migrations/2026_12_15_379100_site_identity_google_subject_and_admin_role.php`.
     Its `down()` drops `google_subject` and the Admin role, its nav rows and the Org Chart link.
  4. Then revert the branch's commits and deploy.

  `php artisan migrate:rollback --step=2` does the same only while these two are the last migrations run on that
  server; after any later release, use the paths. The `platform.owner_user_id`, `site_identity.enabled` and chart rows in
  app_settings stay and are read by nothing after the revert.
- The `/owner/users` change (no password shown) is the owner's decision (amendment 379-1). It goes live with the
  deploy, not with the switch.

## Merge danger

- **Door**: two-way for everything behind the switch. With `site_identity.enabled` off the site behaves as at
  `e53f4590` (review item 2, tested in `SwitchOffTest`), except for three changes that apply from the deploy on:
  - no password is shown anywhere (the owner's rule);
  - an Admin never acts on a CEO (the owner's rule; with the switch off an Admin acts on no one);
  - only the platform owner reaches another company's people (review item 1). This one is the visible change at deploy:
    any other CEO of the server's company loses the cross-company reset and create until the
    `platform.owner_user_id` row names them (the cross-company role change is gone for everyone since 381).

  One SQL difference with the switch off: `/accounts` (for a CEO), `/assign-roles`, `/roles` and `/owner/nav-settings`
  (page and save) read the `site_identity.enabled` row once, to decide whether Admin is listed. One-way in effect: once people are made Admin or charts are saved, a
  code revert leaves those rows (harmless). The cleared password copies cannot come back (amendment 379-2).
- **Blast radius**:
  - `/owner/users`, `/accounts`, `/assign-roles` for every CEO (no passwords; cross-company only for the platform owner,
    on `/owner/users` and `/accounts`);
  - `/login`, only while the switch is on;
  - `AccountRoles` (Admin offered only while the switch is on; an OIC's targets are narrower on the API);
  - `NavSettingsController::ROLES` (one more column);
  - `SiteReadGuard::roots()` (visibility only).
  - `CompanyNoOwner::isOwner` is unchanged and still decides the other owner screens (no-company rows, nav settings,
    allowed IPs, chat access, page settings); only the three account paths use the new `isPlatformOwner`.
  - The read API is otherwise untouched (`SiteReadAccessTest` passes).
- **Revert**: the two migration rollbacks above first, then `git revert` the 379 commits in reverse order. The 379100 migration rewrites no data; 379200 clears the password copies, which no rollback brings back.
- **Merge**: touches `routes/api.php`, `routes/web.php`, `OwnerUsersController`, `owner/users.blade.php` and
  `LoginController`. A branch that also changes `/owner/users` or the SQL pin fixtures will conflict on those fixtures:
  re-record them with their switches.

## Accepted findings

- The reviewer's round-1 points, all taken (rulings 1 to 10 above).
- Amendment 379-1, taken whole. One reading to confirm: the OIC's limits apply to edits and deactivation too (ruling above).
- Found while building, accepted:
  - a box not in the chart is 404 on delete as well (ruling above);
  - Laravel's `TrimStrings` would change a signed body, so the API reads the raw bytes;
  - any exception inside an identity call is a 503 that logs only the class, so no SQL binding (an email) reaches the log.

## Not fixed (deferred minors)

- `Company::loadRows` reads every `company.%` row, so the stored charts (`company.<slug>.org_chart`, up to about 60 KB
  each) are loaded with the company rows and cached for 600 s. They are ignored there. A narrower read is a one-line
  change in `Company`, left for a later slice because it is shared code.
- `google_email` sent with a link is validated and dropped. If the bot wants it shown later, it needs a column.
- `/org-chart` is a list-style tree (indented), not the bot's drawn chart. It has the same actions and rules.
- No browser run of `/org-chart`: the page tests check the HTML, the JSON calls and the 409 branch of its script. A
  click-through on the test database is a QA step.
