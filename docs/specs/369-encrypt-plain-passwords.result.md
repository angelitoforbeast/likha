# 369 result: the stored copy of user passwords is encrypted

Branch `feat/369-encrypt-plain-passwords` from `0dedd97c` (GitHub `main`, live on both sites). Not pushed, not deployed.

## Commits

| Step | Commit |
|---|---|
| Spec | `7e2e80b5` |
| Plan | `ca6ad3b9` |
| S-369.C migration + `PasswordCopy` | `9d81c614` |
| S-369.A, B, D writes encrypted, CEO reads decrypted, "—" when unreadable | `e33c2bce` |
| qa stories | `fbeca03c` |
| This result | the commit after `fbeca03c` |

## Files changed (vs 0dedd97c)

| File | Change |
|---|---|
| `app/Support/PasswordCopy.php` (new) | `seal()` = `Crypt::encryptString` (app key); `open()` = readable value, or `null` for empty / cannot decrypt. Never throws, never logs. Laravel also tries `APP_PREVIOUS_KEYS`. |
| `database/migrations/2026_12_11_369000_encrypt_password_plain_on_users.php` (new) | `up()`: column `string(255)` → `text nullable` (same name, same place), then encrypts every non-empty value that does not already decrypt. `down()`: decrypts every value that decrypts, leaves the rest, returns to `string(255)` only when every value fits. |
| `app/Http/Controllers/AccountController.php` | `store` writes `PasswordCopy::seal($password)` |
| `app/Http/Controllers/OwnerUsersController.php` | `updatePassword` writes `PasswordCopy::seal($newPlain)` (the JSON answer to the CEO unchanged); `index` opens each row's value and marks `password_unreadable` when a stored value cannot be opened |
| `resources/views/owner/users.blade.php` | new `@elseif` branch: unreadable → `<span class="pw-empty">—</span>`; the footnote under the table no longer says "Plaintext" (now: kept encrypted with the app key; "—" means this server's key cannot read it). Readable and never-set cells are exactly as before. |
| `tests/Feature/Accounts/PasswordCopyTest.php`, `PasswordCopyMigrationTest.php` (new) | S-369.A–D, 16 tests |
| `tests/Feature/Accounts/AccountsTestCase.php` | runs the 369 migration too |
| `tests/Feature/Accounts/AccountCreatorTest.php`, `CreateAccountTest.php` | the two raw `password_plain === 'nina-pass-1'` checks now check it opens to that value |
| `qa/stories.md` | Slice 369 |

## Done when 2: every use of `password_plain` in app and resources

`git grep -n "password_plain" -- app resources` (comments left out):

| Place | Kind | Path |
|---|---|---|
| `AccountController.php:68` | write | `PasswordCopy::seal($validated['password'])` |
| `OwnerUsersController.php:106` | write | `PasswordCopy::seal($newPlain)` |
| `OwnerUsersController.php:51` | read (select) | raw value selected, then `:81` `PasswordCopy::open($stored)` before the view |
| `owner/users.blade.php:101–102` | display | gets only the opened value from `index` |
| `OwnerUsersController.php:42`, `AccountController.php:67`, `:105` | `Schema::hasColumn` checks | unchanged |

No other code reads or writes it (login, macros, APIs: none, as the spec said).

## Tests

- Targeted: `tests/Feature/Accounts`, `tests/Feature/Auth`, `tests/Feature/Boardroom`: 216 tests, 1801 assertions, all pass (3 skipped = Boardroom live smoke, off by design).
- New: 16 tests (S-369.A1–A3, B1–B4, C1–C6, D1–D3).
- Full suite on `e33c2bce` (serial): 9129 tests, 291767 assertions, 27 skipped, 3 failures, all three the known ones:
  `ExampleTest`, `ItemTableFitScriptTest`, `SharedPagesBasePinTest` `/owner/private`. Baseline (0dedd97c's code, run
  for 367 on `9b27a968`): 9113 tests, 27 skipped, the same 3 failures. +16 = the new tests; no new failure.
- `php -l`: clean on every changed PHP file.

## The migration on each server

What it does, the same on both: one `ALTER TABLE users MODIFY password_plain TEXT NULL` (about 20 rows on Likha, about
37 on Incepxion, instant), then one `UPDATE` per non-empty value. Nothing is printed or logged.

- **Likha (52.76.224.105): the deploy hook does not run migrations.** Run `php artisan migrate --force` right after the
  code is live. Until it runs:
  - every old (readable) value shows "—" on /owner/users (S-369.D2: the page never shows a raw value it cannot decrypt);
  - a new password of 32 characters or more cannot be saved there (its encrypted copy is 256+ characters and the column
    is still `varchar(255)`; MySQL strict mode refuses it, the account create / password set fails with an error).
    Passwords up to 31 characters fit (200–228 characters encrypted).
- **Incepxion (47.130.227.170):** same migration, same command. This repo has no deploy hook file, so whether its
  deploy runs migrations has to be checked there; if it does not, the same two points apply until it runs.
- The app key must be the server's real one when the migration runs: the values are encrypted with whatever
  `APP_KEY` the command sees. A server whose `APP_KEY` changes later loses the readable copies (they show "—")
  unless the old key goes in `APP_PREVIOUS_KEYS`.

## Rollback

1. `php artisan migrate:rollback --force --path=database/migrations/2026_12_11_369000_encrypt_password_plain_on_users.php`
   (only this file, even if another spec's migration ran in the same batch; it must be in the last batch) **before**
   putting the old code back: `down()` decrypts every value with the current key, so the old code shows readable passwords again, and the
   column returns to `varchar(255)`.
2. Then deploy `0dedd97c`.

If the old code goes back without the rollback, /owner/users shows the encrypted strings instead of passwords (nothing
breaks, login is untouched; password set still works). A value `down()` cannot decrypt is left as it is, and then the
column stays `text` so it is never cut.

## Note for the later database merge

The copies are encrypted with each server's own `APP_KEY`. Rows moved from Likha into the Incepxion database (or the
other way) show "—" on the receiving server until one of these is done:
- put the sending server's key in the receiving server's `APP_PREVIOUS_KEYS` (comma-separated; Laravel tries them when
  decrypting, S-369.D3); new saves then use the receiving key; or
- during the move, decrypt with the sending key and encrypt with the receiving key (a one-off script on the merge
  machine; values never written to a file or log).

Nothing is lost either way: the bcrypt `password` column, which login uses, does not depend on the app key.

## For the owner to decide

- Whether Likha's (and Incepxion's) migrate runs in the same release window as the code: until it runs, old copies
  show "—" and long passwords (32+) fail to save (see above).
- The footnote under the /owner/users table changed wording (it said "Plaintext passwords stored…"); the rest of the
  page looks exactly as before. Say if the old wording must stay.
