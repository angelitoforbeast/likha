# 331 - The chatblast page-ready check stops reading the whole botcake_messages table

**Project:** Likha (Laravel), chatblast. The same code will also run on Incepxion.
**Shape:** bug (performance) · **Weight:** bounded · **Risk tier:** medium (the check decides whether a chatblast message may be sent)

## Why
On the larger site, the database CPU has reached 98-99% while an hourly Delivering run sent chatblasts, and the chatbot's replies slowed on every page. The slow query log shows one query family with the most time in most of those windows: a read of botcake_messages that filters by LOWER(TRIM(page_name)) and reads up to 919,000 rows each time. It matches `ChatblastReady::fresh()`, which the sender asks before every chatblast message (cached for 60 s per page). Production plans estimate 497,089 rows for it today, and 9 for the tested page when it is found by its plain page_name through an existing index.

`ChatblastReady::blocker()` uses that last real send only at its last step, to decide between Ready and "needs a test send". When the setup check, the test send or another reason already decides the result, the read can't change it.

## Decisions already made (do not reopen)
| Topic | Decision |
|---|---|
| Result | The answer for every page stays exactly the same: Ready, or the same reason text. |
| Skip the read | `fresh()` works out the answer without the last send first. Only when that answer is "needs a test send" (NOT_TESTED) because no real send is known does it look for one. An early NOT_TESTED that a send can't change (for example, no setup at all, or the setup row of all pages) still needs no read. |
| The read that stays | Find the page by its stored page_name spellings (`page_name IN (...)`), never by a function around the column. Match spellings with the same page key as today. Get them in a way that can use an index whose first column is page_name (for example, a distinct read of page_name only). It only needs to know whether a real send was queued at or after the setup change, so an existence check is fine when it gives the same answer as the present MAX(queued_at), including the same second. |
| states() | The same rule: no read of the sent rows for pages whose answer doesn't need it. If some pages do need it, one grouped read for those pages only, by their stored spellings. Before changing it, find every reader of the returned `last_send`. If a screen or rule uses that value for a page that doesn't need the read, keep that use correct, and list it in the result. |
| Cache | Keep the 60 s cache per page and everything that clears it. |
| No new index | No migration. If the present indexes (listed in the migrations) can't serve the new read, stop and report it. |

## Threat model
Trusted: page settings saved by staff and by the system checks. Untrusted: page names from order imports, always passed as bindings. No new route or permission.

## Stories
**S-331.1 Same answer, less reading**
- 1.1 happy: a page Ready by its test send, and one Ready by the passed automatic check, are Ready with no query on botcake_messages (count the queries).
- 1.2 happy: a page whose only proof is a real send at or after the change is Ready, after one spelling lookup and one existence (or equal) read. A send in the same second as the change counts; a second before doesn't.
- 1.3 negative: each other reason in `blocker()` (failed check, other flow or field ID, none delivered) gives the same text as today, with no query on botcake_messages.
- 1.4 negative: test rows, broadcasts, rows that weren't sent, and rows with no queued_at are never proof.
- 1.5 edge: no setup at all, the all-pages name, and a missing botcake_messages table behave as today.
- 1.6 edge: spellings in other cases, with spaces at either end, and with repeated spaces. Use the present code as the standard for what counts. If `fresh()` and `states()` treat a spelling differently today, keep each one's behaviour and write it in the result.
- 1.7 data set: compare `reason()` and `states()` with a copy of the old logic (kept in the test only) over a seeded mix of every input. The answers are identical.

**S-331.2 Load**
- 2.1 sending 20 messages to one page in a row, with an empty cache, runs the new read at most once. Repeat this with the 60 s cache expired once.
- 2.2 the SQL of every botcake_messages query from ChatblastReady has no function around page_name, and states() runs at most 2 queries on that table whatever the number of pages.

## Constraints
- Change only ChatblastReady and its tests, unless a reader of `last_send` needs a change. Say why for any other file.
- Don't change the sender, the sequence of checks before a send, the pools, or any campaign.

## Done when
1. Every case has a passing test. The result says which were red first.
2. The related tests pass (tests/Feature/Chatblast, and anything that covers ChatblastReady). State the counts.
3. The result shows the final SQL of each changed query, the index it is meant to use, and the list of every reader of `last_send`.
4. qa/stories.md has the S-331 stories. `git diff 30efeeca --stat` is in the result and shows no migration and no unrelated file.
5. The branch is pushed, and the result gives the final commit. Merge danger includes a read-only check to compare the old and new answers for all pages on production, without running the old query once per page.

## Out of scope
Page settings reads (spec 333), the chatblast problems screen (spec 330), new indexes, worker or send limits, and pausing any campaign.
