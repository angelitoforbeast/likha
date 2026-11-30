# Result: spec 332 /owner/private: no background work while the page is closed, and the J&T read starts from the date

**Status:** in progress
**Branch:** `fix/332-owner-private-load` (cut from 30efeeca)

## Plan

What the code says first:
- `owner-private:warm` always puts the default range first (`SummaryDays::warm()`), so every run reads the recent days older than `fresh_minutes` of that range whether or not anyone looks. Ranges a page asked for come after it (`wanted()`, `wanted_minutes`). Nothing else uses `defaultRange()` / `default_days`.
- item-summary asks for its range (`want()`) when days are still missing after `inline_seconds` (the 202) or when it served a past day older than `fresh_minutes`. It does not ask when it found a missing day and read it inside `inline_seconds`; that includes a J&T or projection read that failed (left empty, nothing kept), which only the default range's warm used to repair.
- Callers of item-summary: /owner/private (async=1), /item and /item/photo (no async: every missing day is read on the request).
- The J&T rows are used only as a lookup keyed by page, item and COD, summed in PHP, so their order does not matter.
- `from_jnts.submission_time` is DATETIME on MySQL (migration 2026_01_23_221803), so `>= from` and `< day after to` is exactly `DATE(submission_time) BETWEEN from AND to`.

Build:
1. Before any app change: the raw item-summary payloads of the ten spec 326 scenarios on 30efeeca, kept outside the repository, to compare byte for byte after the change.
2. Red tests, named after their case IDs: `JntDateFirstTest` (S-332.2.1 to 2.4; the 30efeeca query kept in the test only, on a hard data set) and `WarmOnlyWhenAskedTest` (S-332.1.1 to 1.5).
3. The J&T read first, compared with the old query before anything else: `SummaryDays::jntQuery()` groups from_jnts by day, stored sender, item and COD with the plain submission_time range as its condition, then joins page_sender_mappings (each duplicate mapping repeats the group, as it repeated each parcel) and sums to (day, page, item, COD). Without sender_norm the first group uses LOWER(TRIM(COALESCE(sender,''))). No hint, no forced order.
4. The warm: only `wanted()` ranges; with none, one log line and an immediate end, before any lock or read. `defaultRange()` and `default_days` go, as nothing else uses them.
5. The open: `load()` reports whether a past day was missing when it began; item-summary asks for its range when one was missing or old, after its own reads (so the warm never repeats a read /item is doing). A complete, fresh open asks for nothing.
6. The spec 326 tests that relied on the default range's warm or on the sender index plan are updated and listed. Stories, targeted runs, result, push.

## What shipped

## Evidence per done-when item

## Story changes

## Rulings

## Merge danger
