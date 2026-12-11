# 369: Encrypt the stored copy of user passwords

## Why
`users.password_plain` keeps a readable copy of each password set from /owner/users or made at
/accounts/create, so the CEO can see it again on /owner/users. Anyone who gets the database or a backup can
read every one of them. The owner keeps the CEO view but wants the stored copy protected.

## Facts (2026-12-11)
- Written by `AccountController` (account create, ~line 66) and `OwnerUsersController::updatePassword`
  (~line 95); read only by `OwnerUsersController::index` (~line 49) for `resources/views/owner/users.blade.php`
  (~lines 101–102, plus the warning note ~line 129). Login, macros and APIs never read it.
- Likha has about 20 users, Incepxion about 37. Column today: `string(255) nullable` (migration
  2026_05_20_160000).

## Decisions
| Decision | Reason |
|---|---|
| Keep the CEO view on /owner/users exactly as it looks today | Owner, 2026-12-11: fix it, keep the feature |
| Store the copy encrypted with Laravel `Crypt` (the app key); the column keeps its name and becomes `text` | Encrypted values are longer than 255; same name keeps the change small |
| A migration encrypts every existing non-null value once; a value that already decrypts is left alone (safe to run twice); `down()` decrypts back so a code rollback still shows readable values | Release and rollback safety |
| A value that can't be decrypted (wrong key) shows "—" on the page, never an error | The later database merge moves rows between servers with different app keys |
| Non-CEO users still never receive the value (unchanged) | Existing rule |

## Stories
- **S-369.A Stored encrypted.** Creating an account or setting a password from /owner/users stores an
  encrypted copy; the raw column never equals the password. Cases: create; CEO sets a new password.
- **S-369.B CEO still sees it.** /owner/users shows the same readable password as before for the CEO.
  Cases: value set before the migration (encrypted by it) and after; non-CEO gets 403/404 as today and the
  response holds no password.
- **S-369.C Migration.** Existing plain values become encrypted; running it twice changes nothing; `down()`
  restores readable values; null stays null.
- **S-369.D Unreadable value.** A value encrypted with another key shows "—", the page still loads.

## Threat model and tier
Untrusted: anyone holding a database dump or backup without the app key. Trusted: the CEO session, the app
key in the server env. Tier: high (passwords). The value must never appear in logs, exceptions, JSON for
non-CEO users or test output.

## Done when
1. S-369.A–D cases have tests and pass, with the existing Accounts and OwnerUsers tests.
2. `git grep -n "password_plain" -- app resources` shows every write going through the encrypting path and
   the one read through the decrypting path (listed in the result).
3. `php -l` passes on every changed PHP file.
4. Full suite: no new failures versus 0dedd97c (known: ExampleTest, ItemTableFitScriptTest,
   SharedPagesBasePinTest; parallel flakes must pass alone).
5. Result `docs/specs/369-encrypt-plain-passwords.result.md`: files changed, the migration's behaviour on
   each server (Likha's deploy hook does not run migrations: say so), the rollback, and the note for the
   later database merge (Likha's values need Likha's key, e.g. `APP_PREVIOUS_KEYS`, or re-encryption during
   the move).

## Out of scope
Removing the feature, changing login or password rules, the company key (spec 368), deploying, editing any
.env.
