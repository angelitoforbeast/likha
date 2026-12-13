# Amendment 368c-3 (slice 3, orders)

Part of spec 368c (`docs/specs/368c-company-shared.md`, which is not edited after its first commit). Saved verbatim as
received from the coordinator on 2026-12-11.

---

Amendment 368c-3 (slice 3, orders). Save it verbatim as part of your spec. List it in your result. Apply it after your current suite run.

| Change | Who, why |
|---|---|
| `macro_output` (orders) gets two nullable columns: the Facebook page id and the company (368a `host_scope` pattern). Both are stamped when the order row is created, from the page the order came from (the chat or ticket's page id, or the page settings' `botcake/page_id` of the order's page) and from that page's company at that moment. Today an order's company is worked out from the `PAGE` name text, so a renamed page loses its old orders. With the stamp, the company no longer depends on the name. Reads that scope orders by company use the column when it is set. A NULL value means the server's own company: existing rows, no backfill. | Owner, 2026-12-11: "isave na yes". |
| Imports and uploads that create orders require the page id. Each row must resolve to a page id that is in the importing company's page list: from the file, or by its page name through the page settings. Unresolved rows are not saved. The screen lists them with the page name and the reason ("no page id", "page not in your page list") and the count, so staff can fix the page and import again. Rows that resolve are saved as usual. Find every order import or upload path (sheet import, `LiveOrder` import, others) and list them in your result. | Owner, 2026-12-11: "irequire na din sa pag-uupload". In the last 60 days 1 Likha order and 20 Incepxion orders had a page that isn't in the page list (including a numeric id and a test row). |
| With one company, SQL and screens stay as they are today, except for the new refusal on import (test it). Migration: `ADD COLUMN … NULL, ALGORITHM=INSTANT` (`macro_output` has about 470k rows in 60 days on Incepxion). Put any index in its own migration (`INPLACE, LOCK=NONE`), with an estimated time. Rerun-safe, `lock_wait_timeout` 5. | Reviewer. |

Everything else in your brief stays.
