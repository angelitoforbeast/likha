# 368e amendment 1: allowed IPs per company

Decided by the owner on 2026-12-12. Applied on `feat/368e` at the merge.

| # | Change | Decided by, why |
|---|---|---|
| 1 | **Allowed IPs are per company.** This replaces E2 item 4's "owner-only" rule for allowed IPs. Roles stay owner-only with two or more companies. Each company has its own allowed-IP list: add a nullable `host_scope` column to the allowed-IP table, the 368a way (INSTANT, no backfill, NULL = the server's company). A company's CEO and OICs (whoever may edit the list today) list, add, edit and delete only their own company's IPs; the owner sees and edits all of them. The login and IP gate checks a user against **their own company's** list only. With one company, nothing changes: same SQL, same people allowed, same gate. | Owner, 2026-12-12: "Allowed IP is CEO lang pwede mag-set nung company nila", and "allowed pa din OIC". |

Tests:
- Two companies: company B's CEO can't see, edit or delete company A's IPs. B's IP doesn't let A's staff log in, and
  A's IP doesn't let B's staff log in. An OIC of B can manage B's list.
- One company: SQL check for the list page and the login gate.

The login gate is a hot path: one indexed read, cached the way it is today if it is cached. List the migration and its
kind in `368e.result.md`, and note this amendment there.
