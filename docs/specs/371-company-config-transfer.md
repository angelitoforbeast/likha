# 371: Move a company's keys to another server without anyone seeing them

## Why
Spec 368 keeps each company's keys and per-company settings (J&T, TeleSMS, Forbeast/incepxionbot, Meta app,
AI keys, feeds, mail-from) as company rows, secrets encrypted with the server's app key. When Likha joins the
Incepxion.pro server, Likha's values must be written there, encrypted with Incepxion.pro's app key. The two
servers have different app keys, so rows encrypted on Likha's server cannot be read on Incepxion.pro, and
no person or assistant may read, print or copy an env file or a secret value on the way.

## Decisions
| Decision | Reason |
|---|---|
| Sealed transfer: the receiving server makes a key pair (`company:transfer-key`), keeps the private key in `storage/app/company-transfer/` (mode 600, never printed, never in the database or git) and prints only the public key | Only the receiving server can open the bundle |
| The sending server runs `company:export-config <slug> --recipient=<public key> --out=<file>`: it reads its own effective values for that company (the same names `company:import-env` covers, from its rows or env) and writes one bundle encrypted to the public key (libsodium sealed box, `sodium_crypto_box_seal`) | The bundle is useless to anyone without the receiver's private key; the server reads its own config as it does every day |
| The receiving server runs `company:import-config <file> [--dry-run]`: it opens the bundle with its private key and writes the company rows, secrets encrypted with its own app key; `--dry-run` prints only names and set / same / skip | Same rules as `company:import-env` |
| Every command prints names, counts and fingerprints of the bundle file only; never a value. The bundle and the private key are deleted by `company:transfer-key --forget` after the import | Secrets never appear in output, logs or chat |
| The bundle moves server to server with scp; it is ciphertext | No readable secret in transit |
| `APP_KEY` itself is never exported | Each server keeps its own |

## Stories
- **S-371.A Key pair.** `company:transfer-key` creates the pair once (refuses to overwrite unless `--rotate`),
  prints the public key, stores the private key 600; `--forget` deletes both and any received bundle.
- **S-371.B Export.** `company:export-config likha --recipient=<pub>` writes the sealed bundle with every
  per-company name that has a value; prints the list of names included and the bundle's sha256. Cases: a value
  only in env is included; a value in a row is included; nothing readable in the file (test: no value
  substring appears in the bytes).
- **S-371.C Import.** `company:import-config <file> --dry-run` lists names with set / same / skip; without
  `--dry-run` it writes the rows for the bundle's company (secrets encrypted with this server's app key) and
  is safe to run twice. Cases: wrong private key → clear error, nothing written; tampered bundle → error;
  import for a company slug not in the company list → refuses.
- **S-371.D No leaks.** Output, logs and exceptions of all three commands never contain a value (test with
  known fake values and grep of the captured output and log).

## Threat model and tier
Untrusted: anyone who sees command output, logs, chat, or the bundle file in transit. Trusted: the two servers'
own storage and app keys. Tier: high (secrets).

## Done when
1. S-371.A–D cases pass (fake values only in tests).
2. `php -l` passes on every changed PHP file.
3. Full suite: no new failures versus the base commit (known: ExampleTest, ItemTableFitScriptTest,
   SharedPagesBasePinTest; parallel flakes must pass alone).
4. Result `docs/specs/371-company-config-transfer.result.md`: commands, the exact run order for moving
   Likha's keys to Incepxion.pro (which server runs what, the scp line, the cleanup), and what the deployer
   checks (names and counts only).

## Out of scope
Moving any other data, deploying, editing any .env, incepxionbot changes, a screen for entering keys.
