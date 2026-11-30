# 336 - A timer that shows which step makes the chatbot pages list slow

**Project:** Likha (Laravel), chatbot pages list. The same code will also run on Incepxion.
**Shape:** change (measurement only) · **Weight:** small · **Risk tier:** low-medium (runs in a screen request that staff use all day)

## Why
GET /chatbot/data on the larger site takes 44-54 s, even after spec 333. Two loads started about 77 s apart, and the second still took 43.6 s. The database's slow query log shows little at that time, so the time may be in many short queries, reading large cached values, or PHP work. The cause isn't known. The spec 207 speed test has 117 pages but no Ad-based page, so it never runs `AdGroups::newUnassigned()`. That method can query chats, customers and ad reports for each Ad-based page.

This spec only measures. It must not change what the page returns, or make it faster.

## Decisions already made (do not reopen)
| Topic | Decision |
|---|---|
| What is timed | Each step of `ChatbotController::data()`: the columns, pages, page settings read, chat stats, flows, preload, image check times, check prints, cached checks, keywords, AI settings, Facebook names and routes; then, added up over all pages, building the cells, gateways (including the comment permission and address), connections, Forbeast info, AI row, Ad-based check, new ads, and the rest of the row; then AI load, and making the JSON (if it can be measured without encoding it twice). Change the list if the code needs it, and say why. |
| Per step | Total ms; for per-page steps, also the maximum for one page and how many pages took over 100 ms and over 1 s. Also the number of queries, their total ms and the longest one. Show the time outside queries as the difference, which includes cache reads and PHP. |
| Cache | Per step, count cache hits, misses and writes by a fixed list of key families (page settings, ad group seen, ad parents, ad status, chat stats, page check, other). Never log a key. Take the families from the app's own key prefixes, in one place. |
| Log line | When the whole request takes 10 s or more, write **one** `warning` line, `Chatbot pages list slow`, with a small context array: total ms, the number of pages and of Ad-based pages, peak memory in MB, the steps, and the time that no step explains. Write it on an exception too, with the exception's class. Requests under 10 s log nothing. At most one line every 60 s per site (an atomic cache add). If the cache fails, write the line anyway. A failed log write or timer never changes the answer. |
| Privacy | The line holds only fixed step and family names and numbers. Never page names or IDs, user IDs, keys, SQL text, bindings, values, tokens, or an exception's message. |
| Cost | No extra database query. The only extra cache call is the one for the 60 s limit, and only on slow requests. Listeners exist only during this request's data() call and are removed afterwards, also on an exception. They can't stay behind in long-running processes or tests. |
| Result | The JSON, status and headers are exactly the same as before. |
| Off | No setting. A revert removes it. |

## Threat model
Page names, settings, keys and SQL can hold customer or secret data, so none of them reaches the log. Step and family names come only from the code. Tests check the whole logged context against a list of allowed keys and number types, using made-up data with sentinel secrets in page names, values, cache keys, bindings and exception messages. No new route, permission, package, setting or table.

## Stories
**S-336.1 Same answer**
- 1.1 happy: a fast request gives byte-for-byte the same JSON, status and headers (except headers that always change) as the code before this spec, and logs nothing.
- 1.2 happy: a slow request (with a fake clock) gives the same answer and logs one line. Boundary: 9,999 ms logs nothing, and 10,000 ms logs.
- 1.3 edge: a second slow request within 60 s logs nothing, and one after 60 s logs again. If the cache fails, the answer is the same and the line is still written.
- 1.4 negative: an exception in a step reaches the caller unchanged, the listeners are removed, and a slow request logs its class but not its message. If the log channel fails, the answer is the same.

**S-336.2 Right numbers**
- 2.1 happy: with known clock moves, queries and cache hits, misses and writes in several steps, every number belongs to the right step. Steps inside other steps aren't counted twice. All the steps plus the unexplained time equal the total (allowing for rounding).
- 2.2 happy: per-page sums, the maximum, and the numbers of pages over 100 ms and over 1 s, with 0, 1 and many pages, and with Ad-based and Page-based pages.
- 2.3 edge: query time is never counted twice if two listeners or connections exist. Queries outside the request aren't counted. `Cache::many` counts every key once, even when the cache driver sends a different event for it.
- 2.4 edge: two requests in one process (as in tests) don't share numbers or listeners.

**S-336.3 Privacy**
- 3.1 the logged line contains none of the sentinel secrets or names, and only allowed keys and value types.

**S-336.4 Cost and findings**
- 4.1 the timer's own cost: compare with the code before this spec, on the same made-up data, at least 20 loads each, in alternating order. Report the average, the maximum, and how many took over 10, 30 and 60 s, never a median. The timer may add at most 2% or 50 ms on average, whichever is larger. If it adds more, make it cheaper or report it.
- 4.2 extend the speed data with Ad-based pages, so that `newUnassigned()` runs. Use at least 180 pages, 60 of them Ad-based; 30 days of chats, with at least 300,000 rows that have ad ids in their JSON; matching customers; ad reports and ad catalogue rows; and page settings history of at least 400,000 rows. Run a cold load, a second load within 120 s, and one after the caches expire. Report the timer's full results for each. **This only shows what can be slow on made-up data. It doesn't prove the production cause.** Don't fix anything.
- 4.3 check the present query count test (spec 207) with Ad-based pages, and report what it finds. Don't change that test's limits.

## Local MySQL for S-336.4 only
Tests run on SQLite. For 4.1 and 4.2, use a throwaway MySQL from a version **already installed** on this computer (no downloads): 127.0.0.1 only, its own free port, its own data folder inside this worktree's ignored storage/framework/testing, and made-up data. Never connect to, stop or change any other MySQL, database or folder. Before starting, check that at least 30 GB of disk is free, and keep the data folder under 5 GB. At the end, shut down only your own server, delete only your own data folder, and confirm that the port is closed. Use a file or array cache store that serializes its values, as Redis does, and say how it differs. If no MySQL is installed, or a check blocks it, skip this part and report it. Heavy tests from other work may be running, so run these one at a time and say that their timing can be affected.

## Constraints
- Change only `ChatbotController::data()`, a small timer class, and the tests. Any other product file needs a reason in the result. Keep data() easy to read: short step markers, no new logic inside.
- No behaviour or cache changes, no new queries, no migration, package, route or setting.
- Use a monotonic clock (hrtime). Tests can replace it.

## Done when
1. Every case has a passing test. The result says which were red first.
2. The tests for ChatbotController, the chatbot pages list, ad groups, spec 207, spec 333 and the new class pass. Compare any failure with the base. Don't run the full suite: the reviewer does that.
3. The result has one full example of the log line with made-up numbers, the list of allowed fields, the timer's measured cost, and the results of 4.2 and 4.3.
4. Add the S-336 stories to qa/stories.md. `git diff 2d2a3531 --stat` is in the result and shows no migration and no unrelated file.
5. Merge danger covers: mixed code, log size, long-running processes, reverting, and the files to cherry-pick for Incepxion. It includes a safe command that reads only these lines from the log after the release and prints their fields, without other log content, for a normal open of the page by a person.
6. The branch is pushed, and the result gives the final commit.

## Out of scope
Making the page faster, changing any cache time or query, timing other pages, running anything on a server, and the cause of the slowness on production.
