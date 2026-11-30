# Result: spec 330 Chatblast "Needs setup": sent, failed and the percentage of each page

**Status:** in progress
**Date:** 2026-11-30
**Branch:** `feat/330-chatblast-failed-percent` (cut from 30efeeca)

## Plan

What the code says first:
- **Queries of one build today: 5.** `Schema::hasTable`, the grouped `no_config` / `failed` / `field_mismatch` query, all candidate failed rows with their `steps` (not in chunks), and the tries grouped twice (3 days, 1 hour). 4 of them are on `botcake_messages`.
- **Broadcasts today:** no query filters by `kind`, so broadcast rows (not test) are in the tries, the failures and the unreachable customers of their page. Kept.
- **`steps`:** a JSON list of steps (`write`, `read`, `flow`), each with the answer as text (cut at 1,500 characters). `sent_at` is set when a row becomes sent. Every change of a row moves `updated_at`. The app's time zone is Manila.
- **The read-back answer is customer data.** A `field_mismatch` row can hold a successful read-back answer: the customer's saved fields. A text such as "(#123)" in it is not a Meta error. An answer that says `success: true` is skipped, and so is a successful read-back answer that was cut off before its `success`.
- `Lock::block()` reads the clock to know when to stop, and tests freeze the clock. The short wait is a fixed number of cache reads with `Sleep` between them.

Build:
1. Base full suite on 30efeeca's app code in this worktree, started right after the spec commit. Only docs and test files change while it runs.
2. Red tests first, named after the case IDs, in a new `ChatblastFailedPercentTest`. The older tests of the box get the new heading. A test of `list()`, `unreachable()` and the JSON is run on the base code first (2.6).
3. `ChatblastNeedsSetup`:
   - The grouped `no_config` / `failed` / `field_mismatch` query stays as it is, so `list()` keeps its rows and names.
   - One pass over the failed rows and one over the field_mismatch rows, each in chunks of 1,000 in (created_at, id) order. Each pass has one status, so the (status, created_at) index gives the order without a sort, and MySQL has no reason to walk the primary key. Only counts, times and labels stay in memory.
   - One grouped query for sent and unknown, with conditional sums for 3 days, 24 h and 1 hour, and `MAX(sent_at)`. It replaces the two queries for tries.
   - Expected: 5 queries, the same as today, plus 1 for each further 1,000 failed (or field_mismatch) rows.
   - A new `screen()` gives the two screens the box and the "can't be reached" list from one build. `list()` and `unreachable()` keep what they return, for the JSON.
   - Cache: a new key with a version and the build time. It is fresh for 60 s and kept for 10 minutes. A lock lets one request build; the others use the kept result, or wait at most 2 s. After a failed build, nobody tries again for 60 s.
4. `ChatblastSendError` (a small class next to it): the error table only. It gives one fixed label and its fixed action.
5. The partial, and one line in each of the two controllers.
6. The preview from the real partial, the stories, targeted runs, the full suite, the result, push.

## What shipped

## Evidence per done-when item

## Story changes

## Rulings

## Merge danger
