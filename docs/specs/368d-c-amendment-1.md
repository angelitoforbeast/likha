# Amendment 368d-C1

Reviewer's ruling on the open questions of `368d-c.result.md`. Applies on `feat/368d-c`.

| # | Change | Decided by, why |
|---|---|---|
| Q1 | Nullable `host_scope` on the J&T sender-name and J&T account mapping tables (368a way: NULL = server company, INSTANT/INPLACE, no copy). Reads and writes on those screens scope by company; a channel name can then be saved per company. | Reviewer. The J&T shop-name check is already same-company only (D10), so mappings are per company too. |
| Q3 | "Delete all" also empties `macro_output_pages` for the same orders. One company: one added statement; list it in the one-company SQL test as allowed. | Reviewer. A stale company row on a reused order id would mis-stamp a new order. |
| Q5 | Macro import lock per company: the server company keeps today's lock name, other companies a suffixed name. | Reviewer. One company's import must not block the other's. |
| Q2, Q4, Q6, Q7 | No change. List them in the result under follow-ups. | Reviewer. Keep the one-company SQL as it is; keep this slice to the gaps. |

Same rules and budget (2 attempts per step). Tests: Company, OrderEncode, Orders, Jnt. No edits to
`app/Support/Company*.php`, `CompanySetting` or `routes/console.php`.
