# 431 — Lighter ads sync: three days per run, the full seven once a day

## Why
Every `meta-ads:sync` run (scheduled times plus each "Sync now") re-reads the last 7 days of ad-level insights for every account, one request per account and day plus ad details. On a busy day that is 5–8 runs, and it is the main load on the company's Meta app, which keeps hitting Meta's request limit (code 4, subcode 1504022). Measured on live data: in one hour only today and yesterday changed (and ₱6 on the day before); over several days, most late changes land within 2–3 days of the date and a few rows (about 1–5%, mostly results/purchases) still change 4–6 days later. Reading today and the two days before on every run, and all 7 days once a day, keeps the numbers current while cutting most runs' insight requests by more than half.

## Stories
- 431-1: the first sync of the day (Manila date) for a company — scheduled or Sync now — reads all 7 days as today.
- 431-2: any later sync that day, once a full 7-day sync of that company has finished successfully (status done) that day, reads only today, yesterday and the day before (3 days).
- 431-3: if that day's full sync ended Partial or failed, the next sync reads all 7 days again (until one full sync is done that day).
- 431-4: each company decides on its own runs (the other company's full sync does not count).
- 431-5: the run's upload_logs row shows which range it read (e.g. in its existing message/meta: "7 days" or "3 days"), so staff can tell; the Ads sync screen/history wording that says "last 7 days" (if any) stays true or is updated to say what that run read. Find the existing upload_logs fields and screen text (Sync.php ~456-463 wording, the sync history UI) and reuse them; no migration.
- 431-6: a manual backfill/date-range run (if the command has --from/--to or similar) is unchanged.
- 431-7: the created-ads list and account-health steps follow the same range as the run (they must not ask more than the run's days) — check what they read today and keep them consistent; if one of them needs the full range for correctness, say so and leave it.
Also check everything that assumes the sync rewrites 7 days each run (data-health, compare, CPP/Adspent reads, "missing days" warnings) and confirm nothing breaks when most runs read 3 days.

## Constants
Put the day counts in named constants on Sync (FULL_DAYS = 7, RECENT_DAYS = 3), not settings.

## Done when
- Tests for 431-1..431-7 (fail before where behaviour changes, pass after); existing tests in tests/Feature/MetaAds pass (update any that asserted 7 days on a later run, and say why).
- Full suite adds no new failures vs 44179c40.
- `git diff 44179c40 --stat` lists only needed files, tests, spec, result.

## Out of scope
Hourly job, page names (spec 430), reach-refusal rule, Sync now cooldown, ad-detail caching, throttle headers, settings, migrations.
