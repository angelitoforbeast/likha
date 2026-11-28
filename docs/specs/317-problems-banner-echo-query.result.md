# Result 317: the problems banner never slows a page, and its echo query stays small

**Status:** in progress
**Branch:** `fix/317-problems-banner-echo-query`, cut from origin/main 2ed68f27
**Amendment:** 317-1 (7-day look-back for the older CBB echo check), applied; see Rulings.

## Plan

Risk tier: medium (spec). No migration, no new table, no new index.

**G1. Background banner (PB-1, PB-3)**
- `ProblemsPanel::warm()` computes every source of the banner (sends, Meta codes, echoes, ForbeastWatch events, slow,
  quiet, AI, setup, same IDs, CPU steal) and stores the raw lines in the cache (`chatbot:problems-panel:store:v1`,
  15 min TTL) with the time of each part. A part that fails keeps the lines of the previous run (with its own age);
  one warning line per run names the failed parts.
- Before the lines it runs `ChatEchoes::warm()` (stores `health()`'s result, 15 min TTL) and refreshes
  `BotHealth::problems()`, so the banner and /chatbot/health read the same fresh echo numbers.
- `ProblemsPanel::panel()` (layout, ack-all) only reads the store and applies the acks (page settings, as today), so an
  Acknowledge/Done still shows at once. No store yet: a neutral "Checking for problems…" bar and one warning log per
  15 min. Store older than 3 min: the banner says "as of HH:MM".
- `ChatEchoes::health()` only reads its store (empty until the first run); `BotHealth` and `/chatbot/health` read it.
- New command `chatbot:problems-warm`, every minute, `withoutOverlapping(15)`, `onOneServer()`, `runInBackground()`,
  plus a `Cache::lock` inside (manual runs too) and the 60 s statement limit of `chatbot:results-warm` (MySQL).
- The ack controller no longer forgets the banner cache (the acks are applied at render).

**G2. Bounded echo query (PB-2, amendment 317-1)**
- The older CBB echo check reads only `ECHO_LOOKBACK_DAYS = 7` days before the window start, one query per page with that
  page's own new customers, in chunks of 200 psids: `page_id = ? AND psid IN (...) AND created_at >= ? AND created_at < ?`,
  the (page_id, psid, created_at) index.

**G3.** Tests for every H/N/E case; the existing banner/echo tests warm the store first; full suite vs base 2ed68f27.

## What shipped

## Evidence per done-when item

## Story changes

## Rulings

## Merge danger
