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

### Prints (S-337.5): STOPPED, nothing built, `ChatbotPageCheck` is unchanged

The spec says to stop if a saved print could stay wrong for longer than today because of a writer. It can, so `prints()` was not changed. This was decided before any product code was written.

**Every place that can insert, change or delete page_settings rows** (read in the code at 4bb74a00; a search found no `saveQuietly`, `withoutEvents` or raw SQL that writes to this table):

| Writer | How it writes | `forget()` |
|---|---|---|
| `PageSettings::set()`. Nearly all writes go through it: cells, paste, undo, restore, connections, tests, ad groups, AI settings, gateways, transfers, the API, imports, commands | model `update` and `create` in a transaction | the model's `saved` event for each row's stored name, now and after commit, then `forget($page)` for the name that was asked for |
| `PageSettings::deactivate()`. All clears and deletes of a value go through it (a cell, page values, ad group delete and mode, transfers, page settings) | model `update` | the `saved` event, **only for that row's stored name**. Some callers also call `forget($page)`, but clearing a cell doesn't |
| `ChatbotController::undoAdd()` | `deactivate()`, and model `update` back to active | the event, and `forget($page)` |
| `BotcakeAccounts::remove()` | `deactivate()`, and a bulk `update` (value only) | `forget('_all')` after commit |
| `ChatbotAiKeys::delete()` and `WebhookDestinations::delete()` | bulk `update` (active, replaced_at, value); ChatbotAiKeys also `deactivate()`s its health row | `forget('_all')` after commit |
| `BotcakeStressPage::cleanup()` (a command for 99… test pages) | bulk `delete` of every spelling that MySQL matches | `forget($page)`, **one name only** |
| `page-settings:import-botcake` (one-time command) | `set()` | as `set()` |
| `csv:import` (old command, not scheduled, nothing calls it) | `DB::table($table)->insert()`, where the table is the file's name | **none**. With the default disk, it lists files in `storage/app/private/csv` but reads them from `storage/app/csv`, so it needs a file in both folders. It wasn't run |
| Migrations | only create the table or add columns. None changes a row, and no seeder writes to it | not needed |
| A database restore, or SQL typed by hand | outside the code | none |

Restore and undo write through `set()`, `deactivate()` or `undoAdd()`. No code renames a page's stored name.

**Why the saved print would be wrong.** `forget()` clears the key of one exact `pageKey()` (PHP lower case, accents kept). On MySQL, `GROUP BY page_name` treats names with and without accents as the same (`utf8mb4_unicode_ci`), so their rows are one group under one of the names. A write to the other spelling changes the group's print, but not the generation of the name that the print would be saved under. Today the next call sees the change. A saved value would stay wrong for up to an hour, and the old Check would still look current.

**Proof on the throwaway MySQL 8.0.42** (REPEATABLE READ, the default): `php tests/perf/prints337.php`
1. **Live code can make both spellings.** A transaction had already started its view when another connection saved `Cafe Nova`. `set('Café Nova', 'chatbot', 'price', …)` in that transaction then saved a row named `Café Nova`. `set()` looks for the first stored name with a plain read of the old view, and the write lock's name has the exact `pageKey()`. The other connection's write was a direct insert followed by `forget()`, as `set()` does after commit. Two first writes at the same moment should do the same, but that wasn't run. Old rows may also have two spellings. Production wasn't checked.
2. **Then one ordinary clear is missed.** `deactivate()` on the `Café Nova` row (what clearing a cell calls) changed the print under `cafe nova` from `000000472007|` to `000000472007|2026-12-01 04:35:53`. The generation of `cafe nova` stayed at **2**, and the one of `café nova` went from 4 to 6.
3. **A direct insert** (what `csv:import` does) changed the print from `000000472008|` to `000000472009|`, and the generation stayed at 4.

**Why I didn't find a fix within the rules.** Refusing to save groups that have two spellings doesn't catch a second spelling that appears after the save. `forget()` would need to reach every name that MySQL treats as equal, but it may not query, and PHP has no function that matches this collation exactly. A site-wide marker, deleted when a name has special characters, would make every page be read again, which breaks "only that page is read again". A second cache call isn't allowed either.

**Options for the owner** (none was built):
1. **Keep `prints()` as it is.** The first answer no longer waits for it. Its cost moves to the `checks` part. Nothing can become wrong. This is what the branch does.
2. **Make one spelling per page a rule first.** Find and fix pages with two spellings, make `set()` unable to create a second one (a locking read and a lock that both spellings share), make `csv:import` refuse this table, and then save per page as planned. This needs a read-only check on both sites and a data fix.
3. **Save per page, plus a site-wide marker** that `forget()` deletes when a name has characters outside plain ASCII. After such a write, every page is read again, so 5.2 changes. `csv:import` still has to be handled.
4. **A new index that covers the query.** It would be smaller to read than the table but would still hold the history, and the spec doesn't allow a new index. It wasn't tested.
5. **Accept a print that can be up to an hour old in these cases.** This breaks the rule, so it isn't recommended.

## Story changes

## Rulings

## Merge danger
