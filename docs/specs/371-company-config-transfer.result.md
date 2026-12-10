# 371 result: a company's keys move to another server sealed

Branch `feat/371-company-config-transfer` from `ab532e9b` (368's company key on top of live main). Not pushed, not
deployed. `app/Support/Company.php` and `app/Support/CompanyConfig.php` are unchanged; the names are
`CompanyConfig::MOVED` (the 37 of `company:import-env`), the row keys `CompanyConfig::rowKey()`, the write rules those
of `company:import-env`. PHP has `sodium` (checked with `php -m`; libsodium is bundled with PHP 8 on Ubuntu too).

## Commits

| Step | Commit |
|---|---|
| Spec (unchanged copy) | `64b70f46` |
| Plan | `0194d1e3` |
| S-371.A `company:transfer-key` | `60ab9d73` |
| S-371.B `company:export-config` | `04bc1e5d` |
| S-371.C `company:import-config` | `af338c84` |
| S-371.D no-leak test | `5595f0e7` |
| Amendment 371-1: `--with-app-key`, `SourceAppKey` | `b2fb9785` |
| First result | `954281f5` |
| Review: `--sha256` required | `98f54000` |
| Result with review answers | `24c98308` |
| Security review fixes | `3114b92b` |
| This result | the commit after `3114b92b` |

## Files (all new)

| File | What |
|---|---|
| `app/Support/CompanyTransfer/SourceAppKey.php` | amendment 371-1: reader of the source app key for the data move |
| `app/Support/ConfigTransfer.php` | transfer folder, key pair, fingerprint, `effectiveValues()`, `seal()`, `open()`, owner-only writes |
| `app/Console/Commands/CompanyTransferKey.php` | `company:transfer-key [--rotate] [--forget]` |
| `app/Console/Commands/CompanyExportConfig.php` | `company:export-config <company> --recipient=<public key> [--out=<file>]` |
| `app/Console/Commands/CompanyImportConfig.php` | `company:import-config <file> --sha256=<hex> [--dry-run]` |
| `tests/Feature/Company/ConfigTransferTestCase.php` | base: own storage folder per test, "become the other server" (other APP_COMPANY, other fake app key) |
| `tests/Feature/Company/ConfigTransferKeyTest.php`, `ConfigExportTest.php`, `ConfigImportTest.php`, `ConfigTransferLeakTest.php`, `ConfigSourceAppKeyTest.php` | S-371.A–D, 25 tests; amendment 371-1, 6 tests |

## Commands

**`company:transfer-key`** (receiving server). Makes a libsodium box key pair in `storage/app/company-transfer/`
(folder 0700, files 0600, written under umask 0077; `storage/app` is git-ignored; never in the database). Prints
`Public key: <44 base64 characters>` and `Fingerprint: <16 hex>`; the private key is never printed. A second run keeps
the pair and prints the same public key (exit 0, "kept"). `--rotate` makes a new pair (bundles made for the old one can
no longer be opened). `--forget` deletes every file in the transfer folder (key pair, `public.key`, any bundle) and the
folder, and prints how many files. `--rotate --forget` together is refused.

**`company:export-config <company> --recipient=<public key>`** (sending server). The company must be in the company
list. For each of the 37 names it takes the value the app uses, in `CompanyConfig`'s read order: the company's own row
(for the server's own company only with `APP_COMPANY_ROWS` on), else for the server's own company the env value; another
company never borrows env. Switches are `1`/`0`, empty values are left out (as `company:import-env`). For another
company than the server's own, SHARED (`BOTCAKE_INBOX_URL`, `JNT_LABEL_AFTER_BOOKING`) and FALLBACK (the two OpenAI
fallbacks) are exported only when it has its own row: the receiving server resolves the rest itself. A secret row that does not decrypt with this
server's key is named ("unreadable row, left out") and left out. Never `APP_KEY` or a kept name: only `MOVED` names.
Writes `storage/app/company-transfer/<company>-config.bundle` (or `--out`), 0600. Prints per name `ENV_NAME row|env`,
`Included: N, empty: N, unreadable: N`, the bundle path, `sha256: <hex>` and `Recipient fingerprint: <16 hex>`.
Nothing to export = error, no file.

Bundle: three text lines, `company-config-bundle 1`, `recipient <fingerprint>`, then base64 of
`sodium_crypto_box_seal({"v":1,"company":..,"made_at":..,"values":{config key: value}})`. Not even the names are
readable. The sealed box is authenticated: any changed byte fails to open. The clear `recipient` line only chooses the
error message (another key vs. changed file).

**`company:import-config <file> --sha256=<hex> [--dry-run] [--own] [--allow-served]`** (receiving server).
`--sha256` is required (reviewer): the `sha256:` line printed by the export. Refuses (exit 1, nothing written): a broken
APP_COMPANY (as `company:import-env`), no `--sha256` or not 64 hex, no file, a sha256 different from `--sha256`, no key
pair, an unknown format, a bundle for another key ("made for another transfer key (bundle: X, this server: Y)"), a
changed or damaged file, a company not in the list, and (security review, read-only checks before anything is written):
- this server's own company (`APP_COMPANY`) without `--own`;
- a company this server already serves, i.e. `Company::served()` has it because pages or users are assigned to it (not
  `Company::single()`), without `--allow-served`. Importing credentials must never make the server start that
  company's work. The line `Served on this server: incepxion (one company)` is printed before the check, dry run too.

Otherwise per name, as `company:import-env`: `set` / `would set` (dry run), `(encrypted)` for secrets (encrypted with
this server's app key), `same` (a row with the same value is left alone), `skip (unknown name)` for anything that is not
one of the 37 (never written). A different existing row is replaced. **A repeat import replaces changed values but does
not clear values the sender has emptied**: the export leaves empty names out, so a row the bundle does not carry is
kept and listed as `kept, not in bundle` (dry run and real run). Clearing such a row is a separate, deliberate step. All
rows in one transaction: any database error writes nothing and prints only the exception class (its SQL would carry a
value). Prints `Company: <slug>, bundle made <time>` (the time cleaned like the names: letters, digits and `. _ : + -`
only, at most 40), `sha256: <hex>`, `Served on this server: …`, one line per name (`ENV_NAME  row key  state`) and
`set: N, same: N, skip: N, kept (not in bundle): N`. Twice = `set: 0`.

Files (key pair, public key, bundle, source app key) are written owner-only: a new temp file beside the target (umask
0077, `chmod 0600` checked), then renamed over it, so an older file with wider modes is replaced, not written into; the
transfer folder's `chmod 0700` is checked too. Any failure is an error; no temp file stays.

No command logs anything of its own; no exception reaches Laravel's handler.

## Amendment 371-1: the source app key, for the data move (spec 372)

The amendment is saved, uncommitted, as `C:\mira\mira\projects\likha\handoff\371-company-config-transfer\AMENDMENT-1.md`.
It replaces the spec line "APP_KEY itself is never exported" for this one sealed, one-time use.

- `company:export-config <slug> --recipient=<key> --with-app-key` also puts the sending server's `config('app.key')`
  (as written, e.g. `base64:...`) in the sealed box as `app_key`, not among the values. It prints only
  `App key: included (sealed)`. Without the flag the bundle has no `app_key`.
- `company:import-config` with such a bundle keeps it only as the file
  **`storage/app/company-transfer/source-app-key-<slug>`** (0600 in the 0700 folder; e.g. `source-app-key-likha`).
  The line is `Source app key  storage/app/company-transfer/source-app-key-<slug>  would store | stored | same`. The file is
  written only after the rows are committed: a database error stores no key; if the file write fails, the rows stay
  and the command fails with "The rows were written; the source app key file could not be written (…)" (run it again
  after fixing the folder). Never in env, the database, output or logs; this server's own `app.key` is never changed.
- The reader for 372, **`App\Support\CompanyTransfer\SourceAppKey`**:
  - `SourceAppKey::for(string $slug): ?string`: the key as the source had it in config (`base64:...`), or null when the
    file is missing or empty, or `$slug` is not a slug (`[a-z0-9_-]+`, so no path tricks).
  - `SourceAppKey::forget(string $slug): bool`: deletes that file; true when there was one.
  - also `store(string $slug, string $key): void` (only the import calls it), `path(string $slug): ?string`,
    `PREFIX = 'source-app-key-'`.
  The key is only the key: 372 builds its own `Encrypter` with it and the cipher of `config('app.cipher')` (both servers
  use Laravel's default `AES-256-CBC`; if one ever differs, that is 372's check).
- `company:transfer-key --forget` deletes these files with the rest of the folder (`Deleted 4 files` on the receiver
  with a key file: key pair, public key, bundle, source app key).

## Moving Likha's keys to Incepxion.pro (run order, by the deployer)

Paths and user (confirmed by the reviewer): Likha app `/var/www/likha` (52.76.224.105), Incepxion.pro app
`/var/www/incepxion.pro` (47.130.227.170); artisan runs as `www-data`. Below, **`ARTISAN`** stands for
`sudo -u www-data env HOME=/tmp XDG_CONFIG_HOME=/tmp php artisan`, run inside that server's app folder. The transfer
folder is owned by `www-data` (0700), so the bundle goes through `ubuntu`'s home with `install` on each side. Paste
nothing from the output anywhere except the public key line and the sha256 line (neither is a secret).

Two phases (security review): the settings now, **without** the app key; the app key only in the session that runs
the data move (spec 372), and gone straight after it.

### Phase A: settings now (no app key)

1. **Incepxion.pro:** `cd /var/www/incepxion.pro && ARTISAN company:check` → must say `APP_COMPANY incepxion` and list
   `likha`.
2. **Incepxion.pro:** `ARTISAN company:transfer-key` → note the `Public key:` line and the `Fingerprint:`.
3. **Likha:** `cd /var/www/likha && ARTISAN company:export-config likha --recipient=<public key from step 2>`
   (no `--with-app-key`) → note `Included: N`, the list of names, `unreadable: 0`, the `sha256:` line, and check
   `Recipient fingerprint:` = the fingerprint of step 2.
4. **Likha:** `sudo install -o ubuntu -g ubuntu -m 600 /var/www/likha/storage/app/company-transfer/likha-config.bundle /home/ubuntu/likha-config.bundle`
5. **From the deployer's machine** (ciphertext; `-3` streams it through without keeping a copy):
   `scp -3 ubuntu@52.76.224.105:/home/ubuntu/likha-config.bundle ubuntu@47.130.227.170:/home/ubuntu/likha-config.bundle`
   then on Likha `rm /home/ubuntu/likha-config.bundle`.
6. **Incepxion.pro:** `sudo install -o www-data -g www-data -m 600 /home/ubuntu/likha-config.bundle /var/www/incepxion.pro/storage/app/company-transfer/likha-config.bundle && rm /home/ubuntu/likha-config.bundle`
7. **Incepxion.pro, dry run and the one-company check:**
   `ARTISAN company:import-config storage/app/company-transfer/likha-config.bundle --dry-run --sha256=<sha256 from step 3>`
   → **`Served on this server: incepxion (one company)`** (that is `Company::single()`; anything else, e.g.
   `incepxion, likha`, means likha's pages or users are already assigned here: the command refuses, stop and report),
   `would set: N` with N = `Included` of step 3, `skip: 0`, the same names, and `kept (not in bundle): 0` on a first
   import. Never use `--allow-served` or `--own` in this run order.
8. **Incepxion.pro:** the same without `--dry-run` → `set: N, same: 0, skip: 0` (some `same` on a repeat). Once more →
   `set: 0, same: N`.
9. **Cleanup, both servers, right away:** `ARTISAN company:transfer-key --forget` → Likha `Deleted 1 files` (its
   bundle), Incepxion.pro `Deleted 3 files` (key pair, public key, bundle). Check on both:
   `sudo ls <app>/storage/app/company-transfer` → "No such file or directory".

What phase A changes: only `company.likha.config.*` and `company.likha.mail_from_*` rows on Incepxion.pro's database.
Incepxion's own values are untouched (its company is the default there). The rows are read only for work running as
likha (a page or user with a likha company row); step 7 proved there is none, so nothing uses them until the data move.
If a Likha value changes before the cutover, repeat phase A: changed values are replaced; a value **emptied** on Likha
is not cleared on Incepxion.pro (the dry run lists it as `kept, not in bundle`; clearing it is a separate decision).

### Phase B: with the data move (only in the session that runs spec 372)

1. **Incepxion.pro:** `ARTISAN company:transfer-key` (a new pair) → `Public key:`, `Fingerprint:`.
2. **Likha:** `ARTISAN company:export-config likha --recipient=<public key> --with-app-key` → `App key: included
   (sealed)`, `sha256:`, fingerprint equal.
3. Copy it as in phase A steps 4–6.
4. **Incepxion.pro:** `ARTISAN company:import-config storage/app/company-transfer/likha-config.bundle --dry-run --sha256=<sha256>`
   → `Served on this server: incepxion (one company)`, `would set: 0` (or the values changed since phase A),
   `Source app key … would store`. Then without `--dry-run` → `Source app key … stored`.
5. **The data move (spec 372)** runs now; it reads the key with `SourceAppKey::for('likha')` (file
   `storage/app/company-transfer/source-app-key-likha`). Do the import of step 4 before 372 assigns any likha page or
   user on Incepxion.pro, or it refuses (served).
6. **Straight after the move, Incepxion.pro (last step):** `ARTISAN company:transfer-key --forget` → `Deleted 4 files`
   (key pair, public key, bundle, source app key). Checks:
   `sudo test -e /var/www/incepxion.pro/storage/app/company-transfer/source-app-key-likha && echo PRESENT || echo gone`
   → `gone`, and `sudo ls /var/www/incepxion.pro/storage/app/company-transfer` → "No such file or directory".
   **Likha:** `ARTISAN company:transfer-key --forget` → `Deleted 1 files`; the folder gone.

What the deployer checks and reports: names and counts only. `Included` (export) = `would set` (dry run) = `set`
(import) on a first import; the same names in both lists; `unreadable: 0`; fingerprint equal; the export's sha256
accepted by the import; `Served on this server: incepxion (one company)` before every import; second import `set: 0`;
phase A: both folders gone; phase B: `Source app key … stored`, then `source-app-key-likha` gone and both folders gone
straight after 372. Never a value, never `.env`, never `cat` of a file in the transfer folder.

## Tests

Sqlite `:memory:`, fake values only (`sk-fake-…`, `*.example.test`, generated fake app keys); the tests play both
servers in one process (another APP_COMPANY, another app key, own storage folder per test).

- New: 38 tests. S-371.A 6 (1 skipped on Windows: the 0600/0700 mode check, which runs on Linux), S-371.B 9,
  S-371.C 10 (including `--sha256` required), S-371.D 1 (every success and error path of the three commands, a forced
  database error included; the test also proves that error's message would carry a value), amendment 371-1 6,
  security review 6 (`ConfigImportGuardTest`: served guard, `--own`, kept rows, cleaned `made_at`, key file after
  commit, owner-only rewrite). The test base passes the file's sha256 to every import unless a test gives its own.
- Targeted: `tests/Feature/Company` at `3114b92b`: 162 tests, 816 assertions, 0 failures, 1 skipped (the mode check
  above). At `ab532e9b` the folder had 124 (368 result).
- Full suite at `3114b92b`, 36 groups, 4 at a time: 9,291 tests, 28 skipped, 5 failures: the known 3 (`ExampleTest`,
  `ItemTableFitScriptTest`, `SharedPagesBasePinTest` `/owner/private`) and 2 parallel flakes that pass alone
  (`NightRun\AstraReplayCommandTest` S-31-3 and `SiteRead\SiteReadLimitsTest` 357-12, "requests arrive together";
  the two files alone: 32 tests, OK). Earlier runs: `98f54000` 9,285 tests and `5595f0e7` 9,278 tests, each the known 3
  + 2 flakes that passed alone (`AstraAddressRulesTest`, `AstraReplayCommandTest`, `BigBroadcastTest`). Base
  `ab532e9b`: 9,253 tests with the same known 3 (368 result; not rerun here). 9,291 = 9,253 + 38.
- `php -l`: clean on every new and changed PHP file.
- `app/Support/Company.php`, `app/Support/CompanyConfig.php`, `company:import-env`, `company:check`: unchanged.

## Choices and the reviewer's answers (2026-12-11)

1. `--sha256` on the import: **required** (answer 1). The sealed box proves only that the bundle was made for this
   key, not by whom (anyone who sees the public key could make one); the hash from the export's output ties the file to
   that run. Without it, or with a value that is not 64 hex, the import refuses and writes nothing.
2. `company:transfer-key` run again when a pair exists keeps it and prints the same public key with exit 0: **kept**.
3. Dry run says `would set` (as `company:import-env`): **kept**. `--out` is optional (default the transfer folder),
   so `--forget` on the sending server cleans its bundle too.
4. For Likha (the sending server's own company) every name is exported as the app uses it today, env included, so
   the shared Botcake inbox link and the label switch go too and become `company.likha.config.*` rows on Incepxion.pro
   (for likha's work there they then win over Incepxion's env, which is the Likha behaviour): **kept**. A secret row
   that does not decrypt on the sending server is named and left out instead of failing the export.
5. Likha's app key sits on Incepxion.pro (owner-only file, outside the database and git) from the phase B import until the
   `--forget` right after 372: **kept**; that `--forget` is the last step of the run order, with a check that
   `source-app-key-likha` is gone. Anyone with root or `www-data` there can read it in that window.
6. Paths and user: **confirmed** and written into the run order (`/var/www/likha`, `/var/www/incepxion.pro`, artisan as
   `www-data` with `sudo -u www-data env HOME=/tmp XDG_CONFIG_HOME=/tmp php artisan …`).

## Security review of `24c98308` (2026-12-11), fixed in `3114b92b`

1. Run order split into phase A (settings, no app key, both folders cleaned right away) and phase B (export with
   `--with-app-key` only in the 372 session, `--forget` on Incepxion.pro straight after the move). 372 reads
   `SourceAppKey::for($slug)`; the file stays `source-app-key-<slug>`.
2. Served guard: the import refuses (dry run too) a company `Company::served()` has on this server unless
   `--allow-served`; the run order reads `Served on this server: incepxion (one company)` before every import.
3. A bundle for this server's own company is refused unless `--own`.
4. The source app key file is written after the rows commit; a file error says the rows were written.
5. Owner-only writes: temp file 0600 (checked) then rename over the target; transfer folder 0700 checked; loud failure.
6. A repeat import does not clear values emptied on the sender: `kept, not in bundle` lines and count.
7. `made_at` is cleaned like the names before printing.
Tests: `tests/Feature/Company/ConfigImportGuardTest.php` (6 tests, written first and seen failing except 5, whose mode
check runs on Linux only).
