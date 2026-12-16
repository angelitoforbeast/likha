# 401 Chatbot event clean-up by date, and the send-health query

The daily clean-up of chatbot events older than the retention window (ChatbotEvents::prune, ~line 62, called from
BotcakeChat::pruneDaily inside chatblast:auto and from botcake:prune-chats) walks the table in id order (ORDER BY id
LIMIT 5000). ids are not in time order (moved-in rows sit above 1e9), so each batch reads ~160M rows to find under 5,000;
one run took 12 hours and held the database. Separately, RealSendTime::firstConfirmed (~line 62) runs MIN(sent_at) with
`via IN (two gateways)`, which scans ~45M index entries every ~9 minutes.

Changes:
1. prune walks by date: candidate rows found through the created_at index (created_at < cutoff, oldest first, LIMIT
   5000, excluding the kinds kept today e.g. type 'order' — keep exactly today's keep rules and retention), still one
   pass per company with today's company filter, so no company's rows are touched by another company's pass. If the
   planner would not use the created_at index with the company filter, walk created_at ranges (e.g. one hour at a time)
   and filter the company's rows inside each range. Each batch must read a bounded number of rows.
2. The prune leaves chatblast:auto: chatblast:auto no longer calls pruneDaily (its sends must not wait behind the
   prune). botcake:prune-chats does the prune, runs in the background (runInBackground, withoutOverlapping), with a time
   budget per run (default 10 minutes, setting or option) and a short pause between batches; schedule it hourly so the
   backlog (~13M rows past retention, ~5M new per day) is worked down over days. Report how you chose these.
3. firstConfirmed: one MIN per via value (each an index lookup), the smaller taken; a found non-null result cached long
   (it cannot change except by new earlier rows, which do not happen), a null result cached as today.

Stories:
- S-401.1 prune deletes exactly the rows today's prune would delete (same retention, same kept kinds, same company),
  test with rows of both companies and ids out of time order.
- S-401.2 each batch query uses created_at (assert the SQL shape; no ORDER BY id over the table).
- S-401.3 the time budget stops a run and the next run continues.
- S-401.4 chatblast:auto runs no prune.
- S-401.5 firstConfirmed returns the same value as today for mixed via rows, and runs one MIN per via.

Risk: medium (deletes on a live table; same rows as today). Way back: revert.
