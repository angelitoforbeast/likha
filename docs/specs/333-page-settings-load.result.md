# Result: spec 333 page settings load

**Status:** in progress
**Branch:** `fix/333-page-settings-load` (cut from 30efeeca)

## Plan

What the code says first:
- **One query on a miss is pinned.** `SupplyCornerReadBackTest` (spec 316) and S-098.1 count every query that names `page_settings`, and allow exactly one when a page (or a `preload()`) is read with an empty cache. A separate spelling lookup would make two. So the lookup and the page's own read go in **one statement** (`UNION ALL`). A second query runs only when the lookup finds a matching spelling that the first part didn't ask for.
- **The spec 316 non-breaking space case is pinned too.** It replaces SQLite's `LOWER` to act like MySQL. The new reads never call `LOWER`, so on SQLite the PHP comparison itself must treat a non-breaking space like MySQL does.
- **MySQL does the comparison itself.** On the column's collation, `page_name = key` already ignores case, accents and trailing spaces. The only thing `TRIM` adds is leading spaces. So on MySQL the values are the page key, plus the key behind n spaces for each number of leading spaces found in stored names. Only names that start with a space need to be read. On SQLite and Postgres the values are the stored names that match in PHP (`LOWER` on SQLite changes ASCII letters only, so PHP does the same).
- **The spelling list is never kept**, so a new or renamed page is found by the next read.
- **Today's write locks.** `set()` reads its current row `FOR UPDATE` with equality on provider, key and active, so MySQL can use the index (provider, key, active), or scan the whole table. Either way it locks rows of other pages. With the page index it locks only the entries of this page and key, plus the gap where a new one would go.
- **`set()` opens its read view at its first plain read.** A spelling lookup inside the transaction, before the locking read, would open the view before the lock wait, so a spelling saved by the writer it waited for would not be seen. The lookup therefore runs before the transaction.
- **`ImageFlow` must compare against the database, not the memo.** `get()` can be 2 s old. If another process called `markFailed()` in that time, a good check would look "unchanged" and the recovery would not be saved.
- **`ShouldBeUnique` can't give the 15 minutes.** The lock is released when the job ends, and it stays after a worker dies. Kept beside a second marker with the same time, it could also drop the first dispatch after the marker ends, and cost another 15 minutes.

Build:
1. Red tests first, one per case, with a copy of the old reads kept in the tests as the standard.
2. `PageSettings`: `spellings(keys)` (the stored values of page keys), `pageQuery()` with `whereIn`, one `activeRows()` for `map()` and `preload()`, the fill lock, the write lock.
3. **Fill:** outside a transaction, on a miss: take the page's fill lock, look at the cache once more, read, check the generation again, put, release. If another process holds the lock, look at the cache every 50 ms for up to 2 s, try the lock each time, then read without it. Inside a transaction: read only. A lock store that fails counts as no lock.
4. **Write locks:** a short cache lock per page, provider and key, from before the spelling lookup until after the commit. It is skipped inside an open transaction: nobody waits there while holding row locks, and a database cache store would be part of that same transaction. MySQL's row and gap locks stay underneath in every case.
5. `ImageFlow`: compare with the active row without the times; save only a real difference. The last check time goes in the cache (30 days), and the Chatbot pages list and the page settings grid show the newer time.
6. `CheckImageFlow`: one cache marker per page instead of the unique lock. `soon()` adds it for 900 s (`queued`), and every check that starts sets it to `checked` for 900 - 120 s, because an automatic check starts 120 s after its failure. A queued job that finds `checked` skips, because a newer check already ran. The marker always ends by itself.
7. The other filters by page: `PsidCoverageController::apiPageName()` and `AdsDailyOutputController::pictures()`. `ChatbotPageCheck::prints()` uses `pageQuery()` and now builds it once.
8. If possible, check the plans, the collation and the locks on a throwaway local MySQL with made-up rows, stopped afterwards.

## What shipped

## Evidence per done-when item

## Story changes

## Rulings

## Merge danger
