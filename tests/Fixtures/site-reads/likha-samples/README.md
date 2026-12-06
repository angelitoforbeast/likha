# Likha site read API samples (spec 354)

These files are answers of the running code, not hand-written examples. `tests/Feature/SiteRead/SiteReadSamplesTest.php`
sends signed requests through the real routes, guard and reads, using made-up rows in a test database (clock fixed at
2026-12-05 10:00 Manila, site `likha`, actor `forbeast:42`). It fails whenever the code's answer differs from a file
here, so the samples can't drift from the code.

- Each `*.json` file (other than `index.json`) is the exact response body, byte for byte.
- `index.json` lists, for each file, the request (method, path, raw query) and the answer's status, `Content-Type` and
  `Cache-Control`.
- Covered: Replies with every kind, status (including `partial`) and `error_reason`, a cut text, a page with `next`, the
  last page from that cursor, and an empty day; Results 200 and both 202 answers (`building`, `try_later`); Nav with
  and without sections; one of each error envelope (401, 403, 404, 405, 413, 422, 429, and the three 503 codes).
- The `next` cursor here is signed with a test-only secret and expires relative to the fixed clock; it opens nothing
  on a real site.

To write the files again after a deliberate change to the answers:
`SITE_READ_WRITE_SAMPLES=1 php vendor/bin/phpunit --filter SiteReadSamplesTest`, then review the diff.
