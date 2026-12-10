# Plan 371: Move a company's keys to another server, sealed

Spec: `docs/specs/371-company-config-transfer.md`. Base: `ab532e9b` (368's company key on live main).
`app/Support/Company.php` and `CompanyConfig.php` stay unchanged; the names are `CompanyConfig::MOVED` (the 37 that
`company:import-env` covers), row keys `CompanyConfig::rowKey()`. PHP has `sodium`.

## Shape
- `App\Support\ConfigTransfer` (new): the transfer folder `storage/app/company-transfer/` (0700; files 0600, written
  under `umask 0077`), the key pair (`keypair` file, base64 of `sodium_crypto_box_keypair()`; `public.key` beside it),
  the fingerprint (first 16 hex of sha256 of the raw public key), seal/open of a bundle, and the value read for export.
- Bundle file (text, three lines):
  `likha-company-config 1` / `recipient <fingerprint>` / base64 of `sodium_crypto_box_seal(json)`.
  JSON: `{"v":1,"company":slug,"made_at":ISO time,"values":{config key: string}}`. The clear `recipient` line only picks
  the error message (another key vs. changed file); the sealed box itself is authenticated, so any change fails to open.
- Export value of a name, the read order of `CompanyConfig`: the company's own row (for the server's default company only
  with `APP_COMPANY_ROWS` on), else for the default company today's env value; another company never borrows env.
  SHARED and FALLBACK values are not exported (the receiver resolves them itself). Switches become `1`/`0` as in
  `company:import-env`. A row that cannot be decrypted is reported by name and left out. Only `MOVED` names, so never
  `APP_KEY` or a KEPT name.
- Commands (new, `app/Console/Commands`):
  - `company:transfer-key [--rotate] [--forget]`: creates the pair once and prints the public key and its fingerprint; a
    second run keeps the pair and prints the same public key; `--rotate` makes a new pair; `--forget` deletes every file
    in the transfer folder (key pair, received or written bundles) and the folder.
  - `company:export-config <slug> --recipient=<public key> [--out=<file>]`: listed company only; prints the included
    names (env name, row/env), counts, the bundle's sha256 and the recipient fingerprint. Default out:
    the transfer folder, `<slug>-config.bundle`. Nothing to export = error, no file.
  - `company:import-config <file> [--dry-run] [--sha256=<hex>]`: opens with this server's private key; refuses a company
    not in the list, a bundle for another key, a changed file, an unknown format, or a sha256 that differs (optional
    check against the sender's printed hash; addition, see result). Writes `rowKey(key, slug)` rows (secrets
    `Crypt::encryptString` with this server's key) in one transaction: `set` / `same` / `skip (unknown name)`, as
    import-env. Any write error rolls back and prints only the exception class.
- No command logs anything, prints a value, or lets an exception (whose SQL could carry a value) reach the handler.

## Steps (test first, one commit each)
1. S-371.A `ConfigTransferKeyTest`: create, keep on second run, rotate, forget (folder gone), private key never in
   output, files 0600 (non-Windows). Then `ConfigTransfer` key part + `company:transfer-key`.
2. S-371.B `ConfigExportTest`: env-only value in, row value in (non-default company and default with rows on), empty
   left out, no value substring in the bundle bytes, sha256 printed equals the file's, unlisted slug and bad recipient
   refused, no KEPT name in the bundle. Then seal + `company:export-config`.
3. S-371.C `ConfigImportTest`: dry run lists would set and writes nothing; import writes rows readable with the
   receiver's app key (a second fake key) and not with the sender's; second run all same; wrong key, tampered,
   unlisted slug, wrong sha256 refuse and write nothing. Then `company:import-config`.
4. S-371.D `ConfigTransferLeakTest`: known fake values; output of all three commands (success and every error path,
   including a forced insert failure) and the log file contain none of them.
5. `php -l`, Company group, full suite vs ab532e9b, result file with the run order for moving Likha's keys.
