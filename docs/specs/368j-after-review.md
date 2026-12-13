# 368j: follow-ups after the 368i review

Branch `feat/368j` from `ceba26a1` (368i round 2, released by review). Not pushed, merged or deployed. No migration.

## Rules

- One company on the server: the same SQL and the same cache keys written (`tests/Feature/Company/368i/OneCompanySqlTest.php`
  and its fixture are not touched and must pass).
- Each item has a two-company test that fails before and passes after.
- Page text in English. No company names in app code.

## Items

1. **Campaign preview, mine or not** (`AdsManagerCampaignsController::creativePreview`): decided by the viewer's view
   (`CompanyView::ads(…, CompanyView::of(user))`, by the row's company, host_scope; NULL = the server's), not by page name.
   The owner sees every company's preview; staff get 404 on another company's ad, ad set or campaign even on a page name
   both companies use.
2. **Campaign list and history** (`index` page list, `history` page list, `historyData` reads): by the same rule as
   `data()`. The owner sees every company's pages and rows; staff only their own company's rows, also on a shared name.
3. **Day entries follow the number of companies**: the `/owner/private` day entries (`SummaryDays`) are renewed
   (`touchAll(PARTS)`) whenever the server moves from one company to more, or back: activation, deactivation on a real
   active→inactive change, and `APP_COMPANY_ROWS` turned on or off after a company was activated. Runbook line: renew the
   day entries after turning `APP_COMPANY_ROWS` on.
4. **`touchAll` reports success**: it returns whether it wrote; `company:activate` / `company:deactivate` print a warning
   instead of "renewed" when it failed.
5. **`owner-private:warm` exits non-zero** when any view failed (after running the other views).

## Held (owner decision pending, not built)

- The page-range / item-summary primary item and price computed from every company's orders on a shared page name.
- The owner's all-company view priced with the server company's costs.
