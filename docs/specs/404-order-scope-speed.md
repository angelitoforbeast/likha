# 404 Order pages and jobs read only the company's orders through an index

Many readers of macro_output use OrderPages::scope(), which puts `EXISTS macro_output_pages ... OR (NOT EXISTS ... AND LOWER(TRIM(COALESCE(PAGE,''))) IN (...))` inside an OR, so MySQL runs two subqueries per order and cannot use an index; several also wrap ts_date in DATE(). Each call reads 1–9M rows (avg 46–200 s). scopeParts() (spec 380) already gives the same orders as a UNION of two parts MySQL plans as joins.

Changes (same results per company as today):
1. Move these hot callers to scopeParts() (or an equivalent indexed form): ItemStockService ~879-901 (hold count per item, stock:warm) and ~1088-1093 (DISTINCT item_name), HoldService ~37, Encoder/Checker1SummaryController ~51-62, OrderEncode/Duplicates ~66-83 (runs per encoded order), NotesBuilder ~92-98, OwnerPrivateController pageRangeBreakdown ~4637 and ~4671, and the JntAccountController::mapping page list.
2. Date conditions: replace DATE(col) BETWEEN a AND b with col >= a AND col < b+1 day wherever these callers use it.
3. NotesBuilder: chunkById selecting only the columns it uses (no SELECT * with OFFSET).
4. Checker1Summary: its `status_logs`/`HISTORICAL LOGS` LIKE '%date%' over every order — narrow by an indexed column first (e.g. updated_at with an online index) ONLY if every write to those columns also updates that column; prove it from the code, else leave it and report.
5. The Supply search error on the live site: "Unknown column ITEM_NAME" (find the Supply search query in ItemStockService/Supply controller; the column name or alias is wrong for one of the parts) — fix it and add a test.
6. stock:warm: if its runs take longer than its interval, space it (report today's interval and your choice).

Stories: S-404.1 for each changed caller, the result for a dataset with orders of both companies (orders with and without a macro_output_pages row, page names of each company and of none) equals today's result (test per caller; compare old vs new query output). S-404.2 no changed query has the per-row OR subquery form or DATE() on ts_date. S-404.3 Supply search returns results instead of an error. S-404.4 company-leak tests still pass.

Risk: medium (company boundary on reads). Way back: revert.
