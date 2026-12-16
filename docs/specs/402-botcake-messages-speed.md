# 402 Chatblast checks on botcake_messages use an index

Chatblast::skipStale (~Chatblast.php:744) and the "requires On Delivery" check (~Chatblast.php:583), run by the hourly
chatblast:auto refresh per company and by the /chatblast refresh, read all ~2M rows (5 GB) of botcake_messages on every
call (avg 224–265 s, max ~600 s): there is no index on kind/status, and the company filter
LOWER(TRIM(COALESCE(page_name,''))) IN (...) defeats the page_name indexes. Also the delivering follow-up query
`select id, waybill, page_name, status, macro_output_id, created_at from botcake_messages where kind = 'delivering' and LOWER(TRIM(COALESCE(page_name,''))) in (...)`
(find its caller) repeats the same full read.

Changes: an online index that lets these queries read only the rows they need (e.g. (kind, status, is_test) or (kind,
status, created_at) — choose from the actual WHERE clauses, explain the choice), and the queries rewritten so the index
leads (kind/status first) while the company filter keeps exactly today's result (it may stay as a filter on the
already-narrowed rows). Same rows returned per company as today.

Stories:
- S-402.1 each changed query returns the same rows as today for rows of both companies (test).
- S-402.2 the SQL shape has kind/status conditions the new index can use, with no function on an indexed column used
  for narrowing.
- S-402.3 the migration is online and idempotent (skips if the index exists).

Risk: low-medium. Way back: revert; the index can stay.
