# 323 — The ads sync runs every hour from the last sync, and the CPP page shows when it last synced

**Project:** Likha (Laravel): Meta Ads API sync into ads_manager_reports, read by /ads_manager/cpp.
**Shape:** change · **Weight:** bounded · **Risk tier:** medium (a scheduler change on a trusted path; Meta rate limits)

## Why
The scheduled Meta ads sync (`meta-ads:sync --scheduled`) runs only at the exact Manila times in the setting `meta_ads.schedule`, for example `01:00,10:00,15:00,18:45`. The owner wants it every hour, counted from the last sync, whether that sync was manual ("Sync now" on /ads_manager/report) or automatic.

Example: a sync at 5:05 makes the next automatic one 6:05. A "Sync now" at 5:40 makes it 6:40.

The CPP page's line "Ads spend as of …" is MAX(ads_manager_reports.updated_at). A sync that finds no changed rows does not move it, so staff cannot see that the spend was just synced. The page must show the last sync's time.

## Stories
Add these to `qa/stories.md` under `## Slice 323 – Ads sync every hour from the last sync, CPP shows the last sync`, in the slice 315 format, with case IDs `S-323.N.M`.

### S-323.1 The automatic sync runs one interval after the last sync, manual or automatic (P1)
The new setting is `meta_ads.interval_minutes`. Read and write it like the other `meta_ads.*` settings, and edit it on /ads_manager/report next to the schedule (CEO only, like the schedule).
- If it is empty or 0, the exact-time `meta_ads.schedule` works as today.
- If it is set (allowed 15–1440), it replaces the time list.

"The last sync" is the newest `upload_logs` row of type `ads_manager_api`, by its start time (created_at), whatever started it (scheduled or Sync now).

| Case | Type | Given / When / Then |
|---|---|---|
| S-323.1.1 | happy | Given interval 60 and the last sync started at 05:05, when the scheduler ticks at 06:04, then no sync starts; at 06:05, one sync starts. |
| S-323.1.2 | happy | Given interval 60, a scheduled sync at 05:05 and a "Sync now" at 05:40, then the next automatic sync starts at 06:40, not 06:05. |
| S-323.1.3 | happy | Given interval 60 and no sync row yet, then the first tick starts a sync. |
| S-323.1.4 | negative | Given a sync still running (its log not finished, younger than the withoutOverlapping window), then no second one starts. |
| S-323.1.5 | negative | Given the last sync failed or was rate-limited, then the next one still waits the interval from that start, so Meta is not hit every minute. Record your choice under Rulings. |
| S-323.1.6 | negative | Given write mode is off or no ad account is checked, then nothing runs, as today. |
| S-323.1.7 | edge | Given interval empty or 0, then the exact-time schedule works exactly as today (existing tests stay green). |
| S-323.1.8 | edge | Given an invalid interval saved on the page (text, under 15, over 1440), then it is refused with a message and the old value is kept. |
| S-323.1.9 | edge | Given a long sync, for example 3 minutes, then the next run counts from its start, so the gap between starts is the interval. |
| S-323.1.10 | edge | Given the account-health refresh that follows each scheduled sync (spec 284), then it still runs after each interval sync. |

### S-323.2 /ads_manager/report shows the interval (P2)
| Case | Type | Given / When / Then |
|---|---|---|
| S-323.2.1 | happy | Given interval 60, then the schedule area shows "Every 60 min from the last sync" and the next automatic time in Manila, for example "next ~06:40". |
| S-323.2.2 | happy | Given the "Last sync" box, then it says whether the last run was scheduled or Sync now (today's wording kept). |

### S-323.3 The CPP page shows when the ads were last synced (P1)
| Case | Type | Given / When / Then |
|---|---|---|
| S-323.3.1 | happy | Given a sync finished at 06:05 that changed no rows (MAX(updated_at) is still 05:05), then the CPP freshness line shows the 06:05 sync time, for example "Ads spend as of Nov 29, 6:05 AM (last sync)", for pages whose ad accounts are synced. |
| S-323.3.2 | happy | Given a page whose spend comes only from uploads (its account is not synced), then its time stays MAX(updated_at) of its rows, as today. |
| S-323.3.3 | negative | Given the last sync failed, then the line uses the last successful sync time and adds "(last sync failed HH:MM)". |
| S-323.3.4 | edge | Given a date range that ends before the sync's from date, then the sync time does not apply to those dates (the sync did not cover them). |
| S-323.3.5 | edge | Given the tooltip on Amount Spent (cppFreshTip), then it uses the same time as the line. |
| S-323.3.6 | edge | Given the "ads spend behind orders" warning, then it measures against the new time. |
| S-323.3.7 | edge | Given the times, then they are the Manila wall clock as today (no viewer time-zone shift). |

**Tests:** write one failing test per case first, named after its case ID, at the seam the case describes (the command with a frozen Carbon clock, the controller JSON or view data, the rendered page). Expected values come from the case, never recomputed the way the code does it. If the code shows a gap that no case covers, write it under Rulings and ask before building it.

## Constraints
**Decisions already made** (settled with the owner; do not reopen):

| Topic | Decision |
|---|---|
| Interval basis | From the last sync's start, manual or automatic, as shown in "Last sync" on /ads_manager/report. |
| Interval | 60 minutes. The owner sets it on the page after release. The code default stays off (empty), so nothing changes at deploy. |
| CPP | Shows the last sync time, so staff can see that the spend was updated. |
| Both sites | Same code and setting on Likha and Incepxion. |

**Threat model.**
- Untrusted: the interval text from the page form. Validate it as an integer in range.
- Trusted: settings, the repo.
- Meta API limits: never more than one sync per interval, and never two running at once.

**Rules**
- No migration (upload_logs and app settings already exist). If one is truly needed, it is additive only and listed under Rulings.
- Same stack and style as recent specs. Nothing site-specific.

## Allowed commands
composer install; vendor/bin/phpunit with Herd's PHP (targeted, then the full suite in the background); vendor/bin/pint --test on changed files if the repo uses pint; git add, git commit, git push -u origin fix/323-ads-sync-interval-and-cpp-freshness.

## Budget
Attempts: at most 2 tries at the same failing step, then stop and report. Size: medium job, about 2 hours.

## Done when
1. A test for every case passes, each named after its case ID. The full suite adds no new failures against 0c9c0cce. Run it there first, state the base count, and list any red test.
2. The result has a red line (test name, first failure line) per slice, watched before the code.
3. `qa/stories.md` has the slice with "Last run" filled.
4. The branch is pushed. The result's Merge danger section covers:
   - no migration;
   - the new setting and its default off;
   - after the release, set the interval to 60 on both sites (the page or `Sync` setter);
   - what staff see change;
   - how to revert (interval empty, then the revert commit);
   - the files the Incepxion cherry-pick touches;
   - a read-only check for after the release: the upload_logs ads_manager_api starts about 60 min apart, and the CPP line shows the last sync.

## Out of scope
- The hourly breakdown job (meta-ads:hourly) and the hourly timeline.
- Which ad accounts are checked.
- Upload imports.

## Report back
Fill in the result, commit it, and push the branch. Then report: what shipped, the full suite base vs branch, every ruling (`Ruling: <decision> — <why> — <cost if wrong>`), and the merge danger.
