# 333 - Page settings: reads use the page_name index, the image check stops adding rows, and one process fills the cache

**Project:** Likha (Laravel), page settings, chatbot and chatblast. The same code will also run on Incepxion.
**Shape:** bug (performance) · **Weight:** bounded · **Risk tier:** high (almost every chatbot reply reads page settings, and `set()` writes them)

## Why
On the larger site, page_settings has about 388,000 rows, and only about 16,400 are active. Its database has reached 98-99% CPU. Facts from production:
- `PageSettings::pageQuery()` filters by LOWER(TRIM(page_name)), which can't use the index that starts with page_name. `map()` then reads the whole table each time a page's cache is empty: about 255 ms at a quiet time, up to 15 page_settings queries at once. Production plans estimate 388,790 rows for it today, against 154 for the tested page when it is found by its plain page_name through the existing index (page_name, provider, key, active).
- A second slow family has the same filter plus provider IN (...) and GROUP BY. It matches `ChatbotPageCheck::prints()` for one page: 191 logged queries of 2 s or more in 7 minutes, 5.2 s on average.
- `ImageFlow::write()` saves the result of each image-flow check with a new time, so each check adds a row, even when nothing else changed. That is about 2,000 rows an hour. Each row clears the page's settings cache, and it changes the page's print in `prints()`, so the page check counts as out of date.
- `CheckImageFlow` runs after a failed image flow. Its comment says a burst of failures asks Botcake once, and it sets a unique time of 900 s. But ShouldBeUnique releases that lock when the job ends, and the job starts after 120 s, so a page with regular failures is checked every few minutes.
- In the live data, no page has more than one spelling among the distinct page_name values. The column's collation ignores case, accents and trailing spaces, but not leading spaces.

## Decisions already made (do not reopen)
| Topic | Decision |
|---|---|
| Finding a page | `pageQuery()` and every other filter on page_settings by page finds rows by stored page_name values (`page_name IN (...)` or `=`), never by a function around the column. It must find the same rows as today: ignoring case, and spaces at the start and end. Spellings may be looked up with a distinct read of page_name only, which can use the page_name index. If you keep that list for a while, a page added or renamed in another process must still be found at once. Use the present code as the standard for repeated spaces inside a name and for accents; write down what it does on MySQL and SQLite. |
| Writes | `set()`, `deactivate()` and their locks still protect against two writers of the same page and key, including a key or page that does not exist yet. Reading fewer rows also means locking fewer, so check this carefully: if today's whole-table locking is what prevents two active rows for a new key, replace that protection in an equally safe way (for example, a short cache lock per page and key) without a migration. |
| Filling the cache | When a page's cache is empty, one process reads it from the database, and the others wait briefly (at most 2 s in total) for its result. After that, they read it themselves, so a reply never fails because of the lock. The spec 316 rules stay exactly: the generation, no put inside a transaction, and no old value coming back after a write. Inside a transaction, nobody waits for the lock. |
| Image check | When the new result has the same content as the stored one (everything except the times), `ImageFlow` saves nothing to page_settings and clears nothing. The time of the last check is kept in the cache, and the screens show the newer of that time and the stored time. A different result (or a different error, or an error that went away) is saved as today. A lost cache only shows the older stored time. |
| How often it re-checks | After a failed image flow, a page is re-checked at most once every 15 minutes, as the job's 900 s intends, however the last check ended. Manual and nightly checks always run. `markFailed()` still works at once. Choose a safe way, and cover a job that dies or never starts: the page must be checked again later. |
| Old rows | Delete and change no old rows. No migration and no new index. |

## Threat model
Page names can come from staff and imports, and are always passed as bindings. Secrets in settings stay encrypted in the table and cache, as today, and never appear in logs, lock names or errors (hash the page in lock names). No new route or permission.

## Stories
**S-333.1 Reads**
- 1.1 happy: `get()`, `all()`, `allWithIds()`, `preload()`, `pagesWith()` and `pageQuery()` give the same rows as a copy of the old code (kept in the test only), over a seeded set of pages, spellings, providers, keys, secrets, and active and inactive rows.
- 1.2 edge: case, leading, trailing and repeated spaces, accents, an empty name, the all-pages name, and the reserved site pages.
- 1.3 edge: a page or spelling added by another process (a new PageSettings object and direct inserts) is found by the next read once its cache is cleared as today.
- 1.4 the SQL of every page_settings read by page has no function around page_name. The spelling lookup reads page_name only.
- 1.5 the list of every place that filters page_settings by page (PHP and raw SQL) is in the result, each marked changed or "no change needed, because...".

**S-333.2 Writes**
- 2.1 happy: `set()` (created, replaced, unchanged), `deactivate()` and their history behave as today, including the saved spelling of a page.
- 2.2 edge: two writers of the same page and key leave exactly one active row, for an existing key and a new one. Show how you tested it, what SQLite can't show, and your reasoning for MySQL at its default isolation level.
- 2.3 every spec 316 test passes unchanged.

**S-333.3 Cache filling**
- 3.1 happy: with the cache empty and another process filling it, a reader gets that result without its own whole-page query.
- 3.2 edge: the filler dies or is slow. The reader reads for itself within 2 s. A failing lock store never stops a read.
- 3.3 edge: a write while the cache is being filled. The old value is never stored or returned after that write.
- 3.4 edge: inside a transaction, a read neither waits nor stores.

**S-333.4 Image check**
- 4.1 happy: ten checks with the same result add no row, clear no settings cache, and don't change `prints()`. The screens show the newest check time.
- 4.2 each change of ok, flow_id, field_id, reasons or error (a new error, a different one, and one that went away) is saved once. The order of the JSON keys alone isn't a change.
- 4.3 markFailed() still saves at once, and the next good check saves the recovery.
- 4.4 edge: the cached time is lost. The stored time is shown, nothing fails, and sending works the same.

**S-333.5 Re-checks**
- 5.1 happy: 50 failed image flows on one page in 15 minutes start one re-check. A failure after 15 minutes starts another. Other pages aren't affected.
- 5.2 edge: a job that fails, times out or never starts doesn't block re-checks for more than about 15 minutes.
- 5.3 a manual check and the nightly check always run. They don't cause an extra automatic check soon after.

**S-333.6 Page check**
- 6.1 `ChatbotPageCheck::prints($page)` gives the same prints as today for the same rows, with a plain page_name filter. Its whole-site form is unchanged.

## Constraints
- Keep the change small and in the shared code, so most callers need no edit. Do not change `ChatblastReady` (spec 331) or the chatblast problems screen (spec 330). Their reads improve through pageQuery().
- No new package, setting, route or migration.
- Don't slow down the normal path: a cache hit makes no more cache calls than today, and a cache miss makes at most one small spelling lookup, one lock, and the page's own read. Give the numbers before and after.

## Done when
1. Every case has a passing test. The result says which were red first.
2. All tests that cover PageSettings, spec 316, ImageFlow, ChatbotPageCheck, the chatbot's Connections and failover, page-settings screens and the chatblast ready check pass. State the counts.
3. The result has the final SQL of each changed read (placeholders only), the index it is meant to use, the list for 1.5, and the numbers of database and cache calls before and after.
4. The result explains the write protection for 2.2 in plain words, with what is not proven.
5. qa/stories.md has the S-333 stories. `git diff 30efeeca --stat` is in the result and shows no migration and no unrelated file.
6. The branch is pushed, and the result gives the final commit. Merge danger covers a mixed release (old and new code running for a few minutes), reverting, queued CheckImageFlow jobs from the old code, and the read-only checks before release (plain EXPLAIN, and an old-against-new comparison of the active settings of every page: counts and hashes only, no values).

## Out of scope
Deleting old rows, new indexes, why images fail on Botcake, the settings screens' design, and other tables.
