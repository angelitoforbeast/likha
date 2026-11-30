# Result: spec 337 chatbot pages list shows first

**Status:** in progress
**Date:** 2026-12-01
**Branch:** `fix/337-pages-list-fast` (cut from 4bb74a00)

## Plan

What the code says first:
- **Saved prints: the list of writers came before any change, and it points to a stop.** Every live writer except `csv:import` ends in `forget()`. But `forget()` clears one exact `pageKey`, while MySQL's `GROUP BY page_name` puts spellings with and without accents in one group, under one of their names. A write to the other spelling never touches the key of that name. Both points are proven on MySQL first. If they hold, `prints()` stays as it is (S-337.5 isn't built), and the result gives the options.
- **`newUnassigned()` only reads the database and cache.** The Meta lookup is in `match(..., true)`, which it never calls. A test proves that it makes no HTTP call.
- **A timeout must not be hidden.** `parentsMany()` treats every `QueryException` as a missing table, and would save a wrong answer for 300 s. While a time limit is set, a timeout is thrown on.
- **A snapshot must not keep what an open transaction wrote.** A map read in a transaction that started after the snapshot isn't kept in it, so a rollback leaves nothing wrong behind.
- **`data()` keeps its empty parameter list,** because the 336 tests and speed script call it directly.
- **The row cache builds a row again when `check` or `ad_new` changes.** Both must now change without that, so a later part changes only its own cells.

Build:
1. Prove or reject the prints problem on a throwaway MySQL. Write the list and the result.
2. Failing tests first, one per case.
3. `PageSettings::snapshot()`, used by the list and the extra parts. The `SELECT DISTINCT key` result is kept only in an open snapshot, and `forget()` clears it.
4. `?first=1`, then `GET /chatbot/data/extra`: `stats` and `checks`, and `new_ads` with one lock per page, the 3 s start limit, one 10 s budget per page and the 60 s timeout mark. Then the slow-part log line.
5. The page: a marked block that loads the parts, tested in Node as the real code, and painting that changes only the affected cells.
6. The related tests against the base, then the speed and load runs one at a time, the plans, and the browser checks.
7. Stories, result, clean-up.

## What shipped

## Evidence per done-when item

## Story changes

## Rulings

## Merge danger
