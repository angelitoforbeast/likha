# 390 Results copy: the unsubscribed-step lookup times out on live volume

## Why (bug, cause found read-only on production)
`chatbot:results-warm` (every minute, withoutOverlapping) builds the stored copies of /chatbot/results. Since 2026-12-14 (the day the second company moved onto this server, doubling the pages in one query) every run fails for both companies: "built nothing; failed default, likha default" after ~170–185 s. 652 MySQL 3024 errors on 12-15, ~30/hour today. So the Results page (and the bot's signed Results read) shows a stale copy.
The failing statement (stack: ChatbotResultsWarm → ChatbotResults::warm → warmCompany → buildCopy → build → bySequenceStep, the `->get()` in the unsubscribed loop, app/Services/Chatbot/ChatbotResults.php ~lines 790–797):
`select page_id, psid, sequence_id, sequence_step, sent_at from chatbot_replies where (page_id in (~250 ids) or page_id is null or page_id = '') and psid in (≤1000) and sequence_id is not null and sent_at >= end-92d and sent_at < end order by sent_at` — repeated per 1000-sub chunk, over the command's 60 s per-statement cap (ChatbotResultsWarm::STATEMENT_SECONDS). chatbot_replies ≈ 84M rows, 105 GB; indexes include page_id_sent_at, page_id_psid_sent_at, psid. The OR'ed company scope plus a 92-day range likely makes the planner scan page_id_sent_at.

## Decisions (don't reopen)
| Decision | Why |
|---|---|
| Fix the lookup's shape, not the cap: query per page — for each page_id in the chunk, `page_id = ? and psid in (that page's psids)` with the same sequence_id/sent_at conditions, so it uses page_id_psid_sent_at. Rows are grouped by page_id:psid:sequence_id already, so a reply with another or empty page_id could never match a subscription of a real page — the numbers must stay identical (prove it with a test that compares old vs new on mixed data, including null/'' page rows and subscriptions of both companies). | Same numbers, an index-friendly statement. |
| Keep Company scoping: page ids come only from the company's own subscriptions (already scoped); still pass the query through Company::scope or an equivalent guard so another company's rows can never be read. | Two companies on one server. |
| No new index, no migration, no change to STATEMENT_SECONDS. | Index builds on a 105 GB live table slow live sends. |
| Look for the same OR-scope + wide psid IN pattern elsewhere in ChatbotResults (the diagnostic also saw 20 failures at line ~444 on 12-15, a different query): report it; fix it the same way only if it is the same shape and the fix is equally safe, in its own commit. | One release clears the copy. |
| Add an EXPLAIN-based or query-log test that the new statement has `page_id = ?` (no OR on page_id) and a bounded psid list. | Guard the shape. |

## Stories
- S-390.1 Old and new lookups return identical per-sequence-step unsubscribed counts on mixed fixtures (both companies, null/'' page rows, subs older than replies, 2 chunks).
- S-390.2 The statement for each page is `page_id = ?` + psid IN, never OR'ed page_id; another company's page never appears.
- S-390.3 results-warm builds a copy for both companies on fixtures sized to the chunking (≥2 chunks, ≥3 pages).
- S-390.4 Existing ChatbotResults / results-warm / site-read Results tests pass unchanged.

## Done when
Stories pass as tests; full suite adds no new failures vs the known list. Result lists: the old vs new statement shapes, the line-444 finding, and the release + check steps (after deploy: the scheduler log line "chatbot:results-warm built …" for both companies within 5 minutes; 3024 errors stop), way back (revert the commits).

## Threat model
Untrusted: nothing new (fixed queries). Risk: medium (live report numbers). Separate Spec and Correctness notes in the result.
