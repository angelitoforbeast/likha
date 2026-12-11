# Plan 369: Encrypt the stored copy of user passwords

Spec: `docs/specs/369-encrypt-plain-passwords.md`. Base: `0dedd97c` (GitHub `main`, live on both sites).

## Shape
- `App\Support\PasswordCopy`: `seal(string)` = `Crypt::encryptString` (the app key); `open(?string)` = the readable
  value, or `null` when the stored value is empty or cannot be decrypted (`DecryptException` caught, nothing logged;
  Laravel also tries `app.previous_keys`).
- Writes: `AccountController::store` and `OwnerUsersController::updatePassword` store `PasswordCopy::seal(...)`.
- Read: `OwnerUsersController::index` opens each row's value; a row whose value cannot be opened gets
  `password_unreadable = true` and shows "—" (a value never set keeps "— not set via this page —").
  The page keeps its look; only the footnote under the table stops saying "Plaintext".
- Migration `2026_12_11_369000_encrypt_password_plain_on_users`: column `string(255)` → `text` (same name, nullable),
  then every non-empty value that does not already decrypt is encrypted (twice = no change). `down()` decrypts
  every value that decrypts, leaves the rest as they are, and returns the column to `string(255)` only when every
  value fits (so nothing is ever cut).

## Steps (test first, one commit each)
1. **S-369.C migration.** `PasswordCopyMigrationTest`: plain → encrypted (decrypts back to the same text), text
   column, run twice = same raw values, `down()` = readable values and `string` column, null and empty stay.
   Then the migration and `PasswordCopy`. `AccountsTestCase` runs the new migration.
2. **S-369.A writes.** `PasswordCopyTest`: create account and CEO set password store a raw value ≠ password that
   opens to it. Then both controllers seal. The two existing raw-value assertions in `AccountCreatorTest` /
   `CreateAccountTest` read through `PasswordCopy::open`.
3. **S-369.B and D read.** CEO sees the value set before the migration (encrypted by it) and after; non-CEO 404 on
   GET and POST, no password in the body; a value sealed with another key shows "—", page 200, value not in the body,
   nothing logged. Then `index` + the view.
4. qa stories (Slice 369), `php -l`, targeted run, full suite vs 0dedd97c, result file.
