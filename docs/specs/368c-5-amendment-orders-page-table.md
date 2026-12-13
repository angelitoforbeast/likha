# Amendment 368c-5 (slice 3, orders)

Part of spec 368c (`docs/specs/368c-company-shared.md`, which is not edited after its first commit). It replaces amendment
368c-3 (`docs/specs/368c-3-amendment-orders-page-id.md`). Saved verbatim as received from the coordinator on 2026-12-11.

---

Amendment 368c-5 (slice 3, orders). It replaces 368c-3. Save it verbatim, then build it.

| Change | Who, why |
|---|---|
| Your option (a): a side table, `macro_output_pages`, with one row per order: `macro_output_id` (unique), the Facebook page id, the company and `created_at`. It follows the `macro_output_telesms` precedent. `macro_output` itself is not altered, because of its FULLTEXT index. | Owner, 2026-12-11: "Kailangan yun ... Sige". He chose the side table after being told why the column can't be added in place. |
| The row is written in the same transaction as the order, in all four creation paths you found: the live encode (`LiveOrder::create`), the flow's Upload to macro (`LiveOrder::insertRaw` via `Upload::insert`), the macro sheet import and the Likha sheet import. The live encode and Upload to macro take the page id from the chat or ticket they run for. The owner asked explicitly that Upload to macro in the main flow include the page id. The sheet imports resolve the page id from the page name through page settings (`botcake/page_id`). The company comes from the page at that moment, or from the importing user's company. | Owner: "yung upload to macro ... pwede i-include yung page ID dun. Kasi page name lang na-upload dun". |
| Orders are never refused or dropped. This replaces the refusal in 368c-3. An imported order whose page name doesn't resolve to a page id is saved with a NULL page id and the importer's company, and it is listed on the import screen and on the owner's `/owner/no-company` page as "Page not in your page list", so the page can be added. | Owner, 2026-12-11, on the same question for ads: "hindi pwede laktawan, dapat maayos yun". |
| Old orders get no row. A missing row means the server's own company, which keeps the night import guard and the one-note-per-address rule intact (your question 1). Reads that need an order's company join the side table and fall back to the PAGE name rule when there is no row. Convert only the reads in slice 3's own files, and list the other reads (about 115 in about 60 files) in your result for a follow-up; don't edit files outside your slice. With one company, SQL and screens must stay exactly as today (SQL-log test). The migration is a plain CREATE TABLE, safe to rerun. | Reviewer. |

Your other questions: 2. TeleSMS pause per company: yes, do it if it's in your files, otherwise list it. 3. `--company` must refuse an inactive company: use `Company::runAs` (it throws `CompanyInactive`). 4. The `astra:dry-run` check that looks across all companies: accepted, because the conservative choice is fine. 6. Superseded by the "never refused" row above.
Commit, update your result file and report the head sha. Stop only processes you started yourself.
