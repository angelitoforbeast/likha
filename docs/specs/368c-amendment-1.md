# 368c amendment 1 (slice 4)

Sent by the coordinator on 2026-12-11, saved verbatim. The spec file `368c-company-shared.md` stays unchanged.

Amendment 368c-1 (slice 4). Save it verbatim as part of your spec, list it in your result, and apply it.

| Change | Who, why |
|---|---|
| J&T waybill rows carry their company directly. Add a nullable company column (the 368a `host_scope` pattern) to `from_jnts` and to every other J&T waybill table the upload and v2 pipelines write (find them: uploads, winners, from_jnts2, etc.). The company is stamped when the row is written: an upload gets the uploading user's company; an API/track-sync write gets the company of the J&T account used; a v2 pipeline merge gets its upload's company. The sender mapping no longer decides ownership. It stays as a check only: unmapped senders still appear in the owner's "No company" list as a reminder to map them. | Owner, 2026-12-11. Some uploads come from the J&T dashboard with a shop name that is not saved in the sender mapping, and with D10 two companies may use the same shop name, so the shop name can't tell whose waybill it is. |
| Reads of these tables scope by the column. A NULL value means the server's own company (existing rows; no backfill). With one company on a server, SQL and screens stay exactly as today (SQL-log test). | Reviewer: "nothing changes with one company"; no update of millions of rows on live tables. |
| Migration: `ALTER TABLE … ADD COLUMN … NULL, ALGORITHM=INSTANT` (`from_jnts` has about 1.1M rows on Likha and 2.6M on Incepxion). Put any index on the new column (for example `(host_scope, submission_time)`) in a SEPARATE migration file using `ALGORITHM=INPLACE, LOCK=NONE`, and in the result estimate its build time, so it can be run on its own. Both must be safe to rerun and use `lock_wait_timeout` 5. | Reviewer: keep the release safe on the largest tables. |
| If the scope needs a change in `app/Support/Company*.php`, don't make it. Write the exact method you need in your result, and tell me in your status message so slice 1 can add it. | Slice 1 owns those files. |

Everything else in your brief stays as it is.
