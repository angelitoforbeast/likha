# 432 — The Meta API sync saves Meta's numbers even when they go down

## Why
`ads_manager_reports` refuses a whole row when a new value of spend, impressions, reach or messaging is lower than the stored one (logged `ads_manager_refused`). The guard was made for staff Excel uploads, where a wrong file could overwrite good numbers. Through the Meta API sync, Meta's numbers are the source: Meta recomputes reach on older days and it normally goes down, so the second company had about 100 refused rows per sync (2,665 since Dec 15), and with the row refused, the late results, purchases and messaging Meta adds to those days were never saved either.

## Stories
- 432-1: Meta API sync (meta-ads:sync, scheduled, Sync now, manual --from/--to) writes a row whose reach (or any guarded number) is lower than stored → the row is saved with Meta's values, all columns; no refusal.
- 432-2: Excel/file upload of the ads report with a lower number than stored → refused exactly as today (same message/log).
- 432-3: the hourly job (meta_ads_hourly) — find whether the guard applies to its writes; keep its behaviour unless it writes ads_manager_reports through the same guarded path, in which case it follows 432-1 (Meta is the source) — say which in the result.
- 432-4: anything else that writes through the guarded path (find all callers) keeps today's behaviour unless it is a Meta API path.
- 432-5: the sync's counts on its upload_logs row stay correct (updated counts the rows now saved; no "refused" for them).
Find the guard (grep `ads_manager_refused`, "lower", the writer used by Sync.php and by the Excel upload) and add an explicit source/flag rather than duplicating the writer.

## Done when
- Tests for 432-1..432-5 (fail before where behaviour changes, pass after); existing ads/CPP/MetaAds/upload tests pass (update any that asserted refusal on an API write; say why).
- Full suite: no new failures vs 78ee320b.
- `git diff 78ee320b --stat` lists only needed files, tests, spec, result.

## Out of scope
Re-reading past days (a separate one-time run), settings, migrations, the hourly skip, page names, sync day range.

## Constraints
Conventional Commits, no Co-Authored-By / Generated-with lines, no names or decision ids; plain-reason comments in the file's style. Write and commit docs/specs/432-api-sync-lower-values.result.md (file:line changes, fail-before/pass-after evidence, suite totals, story changes).
