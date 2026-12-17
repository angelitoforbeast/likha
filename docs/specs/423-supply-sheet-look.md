# Spec 423: Supply Finance list like the owner's sheet, sticky header, site read for the bot

Project: Likha (Laravel 11, Blade, Alpine, Tailwind, MySQL; full suite `bash C:/tools/likha-prun.sh`). Shape: change. Weight: architectural. Risk: medium.
Commit this text as docs/specs/423-supply-sheet-look.md in the first commit. Names no people.

## Why
The owner reads supplier orders in a sheet: one row per item, with a Paid column. The site's Transactions list:
- shows one row per order ("3 items");
- has no paid/unpaid state per order;
- has a header row that scrolls away: it is position static inside an overflow-hidden wrapper;
- sits in a narrow column.

"Mark delivered" also stamps today's date. The bot will show the page view-only, so the site needs a site read.

## Decisions (do not reopen)

**Rows**
- One row per order item line: Date | Item | Supplier | Qty | Boxes | Pcs/box | Price/pc | Total | Status | Payment.
- A row click opens the order detail, as today.

**Chips**
- All = lines and payments together.
- Orders = lines.
- Payments = payments.
- Not counted = lines of delivered orders that are not counted.
- The summary strip is unchanged.

**Paging**
- 50 orders per page.
- An order's lines are never split across pages.

**Header**
- Sticky under the top bar.
- The table is full width.
- Phones keep stacked rows; the breakpoint stays xl.
- Anchors and forms are not hidden under the header.

**Payment state**
- Allocation is per supplier.
- A tagged payment (same company only) pays its order first; any excess goes to the pool.
- Untagged money pays the opening balance first, then delivered/counted orders oldest first (order_date, then id).
- Labels: Paid in green, Partial "₱x left" in amber, Unpaid in red.
- An order still "ordered" takes only tagged money; otherwise it shows a grey "Not due yet".
- Extra money shows as "Credit ₱x" on the supplier page.
- Compare at 2 decimals.
- Deleted rows are ignored.
- The state is computed from all of the supplier's rows, not only the page shown.
- It must agree with balanceMap().
- Every line shows its order's state.

**Pcs/box**
- One nullable unsigned int column `pcs_per_box` on supply_item_settings, company-scoped, matched by item key (record a ruling).
- Encode access and up can set it from the order detail.
- It is a current setting: changing it changes old rows too.
- Boxes = Qty ÷ Pcs/box, at most 2 decimals, blank when unset.
- Reject 0, negative and non-integer values.

**Delivered date**
- "Mark delivered" asks for the date (default today in Manila, never a future date) and stores it in delivered_at.
- Full and CEO can edit delivered_at on the order edit form.
- The order detail shows the date.

**Other rows and pages**
- Variance: a counted order keeps "received / ordered ±n".
- An order with no lines shows one "(no items)" row.
- The supplier page shows the same table without the Supplier column, plus an "Opening balance ₱x left" or "Credit ₱x" line.

**Site read**
- New key `finance-supply` in config/site_page_reads.php, as a PageRead.
- It returns, already computed: summary, filters echo, the page of rows, supplier options and pagination.
- Allowed params: type, supplier, from, to, page.
- The person needs SupplyAccess view or higher, else 403 actor.
- navPath() handling for the guard: record a ruling.
- No writes, and file names only (no URLs).
- It uses the same service as the page.

**Text and schema**
- English text.
- No new table; the one new column is approved.

## Stories (qa/stories.md, Slice 423)

**S-A1 Rows**
- 2-line order gives 2 rows.
- Detail and supplier link work.
- Pcs/box blank when unset.
- 30/12 = 2.5.
- Discount line shows correctly.
- "(no items)" row.
- −4 variance.
- Escaping and long names.
- Paging by order.
- Dec 31 filter.

**S-A2 Sticky header**
- Sticky below the bar.
- Full width at 2276.
- No clipping.
- Works with a tall detail open.
- Count is not hidden.
- Phone at 390.
- 1024 wide.

**S-A3 Payment state**
- 100/200/300 + 250 gives Paid / Partial ₱50 / Unpaid.
- Lines share the order's state.
- Tagged payment goes first.
- Tagged excess goes to the pool.
- Credit.
- Opening balance first; sums equal the Suppliers balance.
- Not due yet.
- Deleted payment.
- Deleted order.
- Show deleted gives "—".
- 2 decimals.
- Zero or early payment.
- Reload after changes.
- Filters don't change the state.
- No sharing between suppliers.

**S-A4 Pcs/box**
- Set once.
- View 403.
- Bad values refused.
- Matched by item key.
- Companies isolated.
- A change updates old rows.

**S-A5 Unchanged parts**
- Payments chip.
- All.
- Summary.
- Not counted.
- URL filters.
- Supplier page.
- Other company 404.
- Junk params.
- Errors.
- Anchor.

**S-A6 Access**
- View: no actions.
- Encode rights.
- Full/CEO rights, including delivered date edit.
- No grant gives 404.
- View posts give 403.
- Companies isolated.
- Foreign tag ignored.

**S-A7 Delivered date**
- Past date is stored.
- Default today.
- Future refused.
- Full can edit; Encode cannot.
- "Last delivery" uses it.

**S-A8 Read**
- Same states as the page.
- No access gives 403.
- Bad params give 422.
- Companies isolated.
- No file URLs or writes.
- Caps.

## Rules
- Plan first, and talk to the reviewer only.
- No attribution lines.
- Additive migration only.
- No .env, no live server, no deploy, no push to main.
- Test users and invented data only.
- Everything company-scoped.

Budget: 2 attempts per step. Large job.

## Done when
- Every case has a named test.
- The full suite adds no new failures.
- Screenshots at 1440, 390 and sticky.
- The read's JSON documented.
- qa/stories.md updated.
- Result file with rulings and merge danger.

Out of scope: the bot screen, balance rules, live data edits, files, the Stock-in and Settings tabs.
