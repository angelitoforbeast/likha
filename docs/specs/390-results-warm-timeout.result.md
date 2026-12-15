# Spec 390 result: the unsubscribed-step lookup reads one page at a time

Branch `fix/390-results-warm-timeout`, base `239fe36d` (live).

## What changed

| Commit | What |
|--------|------|
| `5a3da0c8` | The spec, saved as given. |
| `36735139` | `ChatbotResults::bySequenceStep` reads the unsubscribers' sequence sends through `sequenceSends()`: one statement per page of the chunk (`page_id = ?` and that page's psids). `onePage()` is the page guard. Tests in `tests/Feature/Company/390/ResultsUnsubLookupTest.php`. |
| `0f03a3cb` | The page guard also keeps page id 0 for the default company on MySQL, as `Company::scope`'s `page_id = ''` does there (MySQL compares the integer column with `''` as 0). |
| (this commit) | This result and qa slice 390. |

No migration, no new index, `ChatbotResultsWarm::STATEMENT_SECONDS` unchanged.

## Statement shapes

Before: one statement per 1000-subscriber chunk, every page of the company OR'ed with the empty page id:

```sql
select page_id, psid, sequence_id, sequence_step, sent_at from chatbot_replies
where (page_id in (~250 ids) or page_id is null or page_id = '')
  and psid in (≤1000) and sequence_id is not null
  and sent_at >= ? and sent_at < ?
order by sent_at
```

After: one statement per page that has unsubscribers in the chunk (at most 1000 psids in all across a chunk's statements):

```sql
select page_id, psid, sequence_id, sequence_step, sent_at from chatbot_replies
where page_id = ? and psid in (that page's psids, ≤1000)
  and sequence_id is not null
  and sent_at >= ? and sent_at < ?
order by sent_at, id
```

An equality on `page_id` followed by an IN list on `psid` matches `page_id_psid_sent_at`, so each statement reads only that page's psids. The number of statements per chunk is the number of pages with unsubscribers in it (the chunk's subscriptions come from the company's own pages, so at most the company's page count, usually far fewer).

## The line-444 finding (not changed)

Line 444 on the live file is `$allOrders = $this->orders($f, $start, $end);` in `build()`, so those 20 failures on 12-15 are the orders statement:

```sql
select id, page_id, psid, flow_id, created_at, detail from chatbot_events
where (page_id in (…) or page_id is null or page_id = '')   -- Company::scope, default company with two active
  and type = 'order' and created_at >= ? and created_at < ?
order by id
```

It has the OR'ed company scope but no psid list, so it is not the same shape. Indexes on `chatbot_events`: `type_created_at`, `page_id_psid_created_at`, `created_at`. The likely bad plan is a walk of the PRIMARY key for `order by id` instead of a range on `type_created_at`. That is a guess: no EXPLAIN was run on production. Splitting it per page would not use `page_id_psid_created_at` well without a psid, and the spec says to fix it only if it is the same shape. So it is left as it is. If it keeps failing after this release, the next step is an EXPLAIN on production of this statement (read-only), then a follow-up spec. Possible fixes are an index hint on `type_created_at`, or sorting in PHP instead of `order by id`.

Also checked in `ResultsPieces` (lines 316, 381, 425, 446): those statements read day ranges by `sent_at`/`received_at`, with the company scope and no psid list. They are not the same shape, so none of them was changed.

## Spec notes

- S-390.1: the test keeps the lookup of before verbatim and compares it with the report's by-step unsubscribed counts. It does this for Likha and for Incepxion while both are active, and for a one-company server. The fixture has 1,150 unsubscribers per company (two chunks), 3 pages per company side (counting the empty page id) plus an unmapped page, subscriptions that left before any send, sends after the exit, another sequence, the same psid on another company's page and on the empty page id, and sends older than the 92-day look-back.
- NULL page rows: `chatbot_replies.page_id` and `chatbot_sequence_subscriptions.page_id` are `NOT NULL` (MySQL and the test schema), so a NULL page row cannot exist and is not in the fixture. The empty page id `''` is in it (SQLite stores it).
- S-390.2 is a query-log test: every lookup statement is `where "page_id" = ? and "psid" in (`, with no ` or `, page_id named once in the where, and 1 to 1000 psids. Each company's statements name only its own page ids. EXPLAIN was not used: SQLite's planner says nothing about MySQL's.
- S-390.3: `warm()` builds "default" and "incepxion default" with no failure on the chunked fixture.
- S-390.4: these tests pass unchanged: ChatbotResults, ChatbotResultsBackground, ChatbotResultsByPage, ChatbotResultsPageList, ChatbotRepliesVia, RunEventRow, ForbeastStandbyHidden, Company 368b/368g/381 Results, BackgroundPerCompany, the SiteRead Results/Actor/Fields/Samples/TeamScope/WantIfRoom tests, and CompanyScanTest.

## Correctness notes

- **Same numbers.** A send counts for an unsubscriber only through the key `page_id:psid:sequence_id`, so only sends of the subscription's own page can match. The old statement read every page of the company; the sends of other pages were grouped under other keys and never looked up. Reading page by page drops nothing that was counted.
- **Order within a key.** Before, ties on `sent_at` were in no fixed order. Now `id` breaks them, so the "last step before the exit" is deterministic. Counts change only where one person had two steps of one sequence sent in the same second. Before, that case gave an arbitrary answer.
- **Company guard.** The page ids come from the subscriptions, which are still read under `Company::scope`. Each per-page statement also goes through `onePage()`. It applies `Company::scope(…, 'id')`'s rule to that one id and keeps the statement free of OR:
  - the default company with one active company keeps every id that is not another company's;
  - the default company with two active companies keeps its own ids and `''`;
  - any other company keeps only its own ids.

  Anything else gets `1 = 0`. A test checks that, for every page id in the fixture, `onePage()` keeps exactly the rows `Company::scope` keeps.
- **Page id 0 (MySQL).** When two companies are active, the old scope's `page_id = ''` matched page id 0 on MySQL, in both the subscriptions and the sends. `onePage('0')` keeps it there for the default company (`0f03a3cb`), so a subscription on page 0, if one exists, still counts as before. SQLite does not compare that way, and the guard follows it.
- **The empty page id.** A subscription with page id `''` reads `page_id = ''`, as the old OR did. That is possible in SQLite only; MySQL's bigint column cannot hold `''`.
- **Binding.** A numeric page id is bound as an integer, so MySQL compares an integer column with an integer.
- **Cost on live.** For each chunk, one short statement per page instead of one statement over ~250 pages. Each statement walks `page_id_psid_sent_at` for at most 1000 psids. Rows read are the same sends as before minus other pages' sends of the same psids. A page with many unsubscribers in one chunk still gets one statement with up to 1000 psids.

## Tests

- New: `tests/Feature/Company/390/ResultsUnsubLookupTest.php`, 5 tests, 101 assertions, pass.
- A mutation check during development: when the empty page id rule was dropped from `onePage()`, S-390.1 failed.
- Full suite (`likha-prun.sh`, on `36735139`): 406 units, 10,758 tests, 4 failing units:
  - known: `ExampleTest`, `ItemTableFitScriptTest`, `AstraReplayCommandTest` (parallel-only);
  - not on the known list: `PageSettings/FlowNamesTest::test_S_052_7_a_refresh_with_the_same_answers_writes_no_new_row` (11 rows, not 10). The file passes alone (21 tests) and the whole `tests/Feature/PageSettings` folder passes alone (342 tests). It touches no Results code, so it is load flakiness under the parallel run, not this change.
- After `0f03a3cb` (one line in the guard, MySQL only): the 390 tests, ChatbotResultsTest, ChatbotResultsCompanyTest, CompanyScanTest and SiteReadResultsTest were rerun; all pass.

## Release and check

1. Merge to main and deploy to Likha and Incepxion as usual (both read GitHub main; after a Likha push stop botcake-send/reply/chatbot-ai if the site is frozen). No migration.
2. Within 5 minutes after the deploy, on each server: `grep "chatbot:results-warm" storage/logs/laravel.log | tail` shows a "chatbot:results-warm built …" line naming both "default" and the second company's default copy, with no "failed".
3. The MySQL 3024 errors (`Query execution was interrupted, maximum statement execution time exceeded`) from results-warm stop in the log. Watch for an hour; if 3024 errors remain, check their stack. A frame at `build` line ~444 (`orders()`) is the separate finding above.
4. /chatbot/results shows a fresh "built at" time for both companies.

## Way back

Revert the fix commits on main and deploy. There are no data or schema changes to undo. The copy just goes back to failing as before.
