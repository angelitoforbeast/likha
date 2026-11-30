# 332 - Owner private: no background work while the page is closed, and the J&T read starts from the date

**Project:** Likha (Laravel), /owner/private. The same code will also run on Incepxion.
**Shape:** bug (performance) · **Weight:** bounded · **Risk tier:** medium (the owner's numbers; heavy reads on a large live table)

## Why
Spec 326 added `owner-private:warm`, which starts every minute and works even when nobody has the page open. On the larger site its J&T read takes 33-37 s on average at normal times, and up to 130 s when the database is busy. It examines up to 8.81 million rows each time, while from_jnts has about 2.48 million. This adds load to the database that the chatbot also uses. Production plans (estimates) show why:
- The query starts from all the rows of page_sender_mappings (about 7,600 by MySQL's estimate) and, for each one, finds that sender in from_jnts through idx_from_jnts_sender_norm_submission. Only sender_norm is used from that index. The date is checked after the rows are read, so 1, 7 and 31 days have the same plan.
- page_sender_mappings has 8,060 mappings with a page for 2,636 senders. 1,771 senders have exact duplicates (the same sender and page), so their parcels are read and counted more than once.
- A version that first groups from_jnts by date through idx_from_jnts_submission_time, and then joins the mappings, is estimated to read 15,114 rows for 1 day and 505,338 for 31 days, with a hash join to the mappings. Only forcing the join order, without grouping first, gives a plan with no hash join, so don't do that.

## Decisions already made (do not reopen)
| Topic | Decision |
|---|---|
| When it runs | The background warm works only on ranges that a page asked for, within the present wanted_minutes. It no longer adds the default range by itself. With nothing asked for, a run makes no query on orders, ads, J&T or projection tables, and ends at once. |
| Opening the page | Opening the page still shows saved days, "Calculating..." for missing days, and then fills in by itself. Make sure an open with any missing or old day asks for its range, so the warm takes it. The same goes for the pages that reuse the summary: list them and say what each one does. |
| J&T read | First group from_jnts by its own columns over the date range, with the date range as the condition that limits the read. Then join the mappings, then group to the same result as today. No forced join order. Use an index hint only if the result explains why it is needed and safe. |
| Same numbers | Every J&T number stays exactly the same as today, including the effect of duplicate mappings. Removing the duplicates changes numbers, so it is not part of this spec. |
| No sender_norm | Databases without the sender_norm column must still work, with the same results. |

## Threat model
Owner-only page, as today. Untrusted: imported sender, item, COD and status text, used only as data in the query. No new route or permission.

## Stories
**S-332.1 Background work**
- 1.1 happy: with nothing asked for, the warm runs no query on macro_output, ads_manager_reports, from_jnts or page_sender_mappings (count the queries), and its log line says there was nothing to do.
- 1.2 happy: after the page asks for its default range, the next run computes it. Once wanted_minutes have passed since the last request, the runs do nothing again.
- 1.3 edge: an open with complete, fresh days asks for nothing. An open with one missing day or one day older than fresh_minutes asks for its range. If present behaviour differs, the result says how, and the test shows the chosen one.
- 1.4 edge: several open ranges, a failed computation, and an overlapping run behave as today.
- 1.5 edge: without any background run, the page's own polling still completes a range with several missing days, in bounded steps.

**S-332.2 J&T read**
- 2.1 data set: the old query (kept in the test only) and the new one give the same rows for 1, 7 and 31 days. The data includes exact duplicate mappings, one sender with two pages, several senders on one page, case and spaces in senders and pages, empty or null senders, items, statuses and pages, COD values with symbols, commas, spaces or nothing, rows on the first and last second of each day, and every status the query counts.
- 2.2 edge: no from_jnts rows, no mappings, and a database without sender_norm.
- 2.3 the SQL: the date range on the plain submission_time column is inside the grouped from_jnts part, before the join. No function around submission_time is needed for the range to limit the read (the present extra DATE() check may stay only if it doesn't change the plan or the result).
- 2.4 the item-summary payload for the spec 326 fixtures is byte-for-byte the same as before.

## Constraints
- Change only what these decisions need: OwnerPrivateWarm, SummaryDays, config/owner_private.php, the schedule and the open request only if needed, and tests. Update any spec 326 tests that check the old behaviour, and list each one with its reason.
- No migration, no new table, no new index.
- Don't change what any number means, the other parts' reads, or the page's layout.

## Done when
1. Every case has a passing test. The result says which were red first.
2. All owner private, summary and J&T sender tests pass. State the counts.
3. The result has the final J&T SQL (placeholders only) for 1 and 31 days, the indexes it is meant to use, and a list of every place that starts background or on-open work, with what each does after the change.
4. qa/stories.md has the S-332 stories. `git diff 30efeeca --stat` is in the result and shows no migration and no unrelated file.
5. The branch is pushed, and the result gives the final commit. Merge danger covers: what the first open shows after the release, and a page that isn't opened for some days; a J&T run longer than the web server's 60 s limit; and the read-only checks before release (plain EXPLAIN for 1, 7 and 31 days, and an old-against-new comparison for one day in a quiet hour with a time limit).

## Out of scope
Making the first open instant, marking days as changed when J&T data changes, saving results outside the cache, a nightly fill (all spec 334), removing duplicate mappings, and other pages' J&T queries.
