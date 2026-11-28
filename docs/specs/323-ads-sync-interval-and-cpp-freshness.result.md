# Result: spec 323 The ads sync runs every hour from the last sync, and the CPP page shows when it last synced

**Status:** in progress
**Date:** 2026-11-29
**Branch / PR:** `fix/323-ads-sync-interval-and-cpp-freshness` (cut from 0c9c0cce)

## Plan

1. Base: full suite on 0c9c0cce first (in this worktree, before any code change), counts and red tests recorded.
2. Red tests first, one per case, named after the case ID:
   - `tests/Feature/MetaAds/MetaAdsSyncIntervalTest.php`: S-323.1.1 to S-323.1.10 at the command (`meta-ads:sync --scheduled`, frozen Carbon clock, upload_logs rows as the "last sync", the fake Graph), and S-323.1.8, S-323.2.1, S-323.2.2 at the page (`POST /ads_manager/meta/write-mode`, `GET /ads_manager/report`).
   - `tests/Feature/CPP/CppLastSyncTest.php`: S-323.3.1 to S-323.3.7 at the controller view data (`freshness`) and the rendered page's freshness block run in Node (as `CppFreshnessTest` does).
   - Commit the red tests with the red lines.
3. Code:
   - `Sync`: `INTERVAL = 'meta_ads.interval_minutes'`, `interval(): ?int` (null = off: empty, 0, not an integer, or outside 15–1440), `setInterval(?int)`, `lastRun()` (newest ads_manager_api row by created_at), `due(Carbon $now): bool` (minute of the last start + interval <= the tick's minute, and no run still queued/processing younger than 120 min), `nextRun(): ?Carbon`.
   - `MetaAdsSync --scheduled`: interval set → `Sync::due()` replaces the time-list check; otherwise the list check as today. Write mode and accounts checks, the run and the spec 284 account read after it are unchanged.
   - `MetaAdsController::writeMode`: optional `interval_minutes` (empty or 0 = off, else an integer 15–1440; refused with a message, nothing saved); `panel()` gives `interval` and `next_run`.
   - `_meta_ads.blade.php`: the interval field next to the schedule (CEO), its error, and the "Every N min from the last sync · next ~HH:MM" line (CEO and the others).
   - `CPPController::freshnessByKey`: for a (date, page) whose page has an ad account checked for the sync (`ad_campaign_creatives.page_name` → `account_id` in `Sync::accounts()`), the newest finished run covering that date (its "from to to" range) that read it: done, or partial without the page's accounts in its `act_` lines. Its finished_at becomes the ads time when it is later than MAX(updated_at), with `sync` set; a newer failed run covering the date gives `failed`. Other pages keep MAX(updated_at) and the same two keys as today.
   - `cpp.blade.php` freshness block: "(last sync)" when the shown time is the sync's, "(last sync failed HH:MM)" when a newer run failed; the tooltip and the lag warning read the same time.
   - `routes/console.php`: the comment of the meta-ads:sync entry (the entry itself unchanged).
4. Stories in `qa/stories.md`, targeted runs, full suite on the branch, result, push.

## What shipped

## Evidence per done-when item

## Story changes

## Rulings

## Merge danger
