# 376: SET RTS% only from a setting at the exact price

Base: `970bb220` (live, same code as `aa30903f` for this screen). Branch: `fix/376-set-rts-exact-price`.

## Why

On `/owner/private` (`OwnerPrivateController`) the SET RTS% of a page + item row comes from `$pickSettingLenient`
(about lines 2315-2336, called about 2559). Profit per day comes from `$resolveRtsAsOf` (about 2341-2358). Both:

1. prefer a `page_item_settings` row whose `mode_cod_int` is within ±1 of the row's price;
2. otherwise take the latest setting of that page + item at any price. The cell then shows that other price's value
   with its "Updated"/"Placeholder" tag and its "Set by" hover, and nothing says it belongs to another price.

Seen on production: page Alyssa Aquino, 2 x BELLEZA SOAP. Its only setting is 70% at ₱298 (set Dec 10). From
2026-12-12 the price is ₱139, and the ₱139 row shows 70% "Updated". PROF.PROFIT (1D) and PROF(1D)-M were computed
with that 70%.

Owner's rulings:

- A different price is a different offer with its own RTS. ₱298 and ₱299 are different; price buckets are never
  merged (2026-10-18).
- 2026-12-13: a new price needs its own new value; when there is none, the value is null.

## Fix

1. **Exact price only.** The cell picker and the per-day resolver match `page_item_settings.mode_cod_int` to the
   row's (or the day's) price, rounded the same way it is rounded when saved. No ±1, no any-price fallback.
2. **No setting at that price = SET RTS% null.**
   - The cell says so in short English, e.g. "No setting for ₱139". The edit (pencil) control stays, so the value
     can be set for that price.
   - No "Updated"/"Placeholder" tag and no "Set by" hover taken from another price's row.
3. **Profit columns fed by Set RTS** (PROF.PROFIT (1D), the range profit, PROF(1D)-M, and every other column fed by
   `$rtsPct` or `$resolveRtsAsOf`): a day with no setting at that day's price is treated the way the code already
   treats a page + item with no RTS setting (profit not shown, never computed at 0%). Columns using Projected /
   Mira RTS do not change.
4. **Per day:** the latest setting on or before the day, at that day's exact price. The "back-fill the earliest
   setting" behaviour (`has_backfill`) may only back-fill from a setting of the same exact price. Report before and
   after.
5. **Other screens:** find every lenient price lookup of `page_item_settings` (±1, `abs(... - price) <= 1`, any-price
   fallback): PageExpectedItem, RtsProjection, AnalystRts, JntSupplyController, AdsDailyOutputController,
   CPPController, the campaign settings lookup, the chatbot, and the rest of OwnerPrivateController.
   - Apply the exact rule wherever a SET RTS value is shown or used for profit.
   - Leave a tolerance that serves another purpose (for example grouping J&T stats or the anchor streak) and list it
     for review.
   - If a change on another screen turns out large, stop and report first.
6. **Save side** (about 3076-3343): confirm it writes and updates by exact price only, so saving ₱299 never touches
   the ₱298 row. Make any ±1 lookup there exact.

## Tests

- Alyssa-like: a 298 setting, row price 139 → cell null, "No setting for ₱139", Set-RTS profit not shown; after
  saving a 139 setting the row shows that value.
- A 299 row with only a 298 setting → null.
- An exact match still works.
- Per day: a range across a price change uses each day's own exact-price setting.
- Save: saving 299 leaves the 298 row alone.
- New tests fail on `970bb220` and pass after. Existing tests that assumed ±1 or the fallback are updated and listed.

## Out of scope

No push, merge, deploy or production access.
