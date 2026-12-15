# 393 / 096 Section 1: the generic site page read, and the order pages in the bot

## Scope
1. Build the shared contract's generic READ side in full (site endpoint, registry, PageRead, NavAccess + team checks, caps, envelope) and the bot side (SitePages client read(), /sites/{site}/p/{key} routes, site-table component, FORBEAST_SITE_PAGES switch). Not the write side.
2. Rate limits: SiteReadGuard today allows 60 per IP and 30 per actor per minute (app/Http/Middleware/SiteReadGuard.php ~36-37); all bot users share one IP, so add per-site-user buckets for reads that carry site_user (e.g. 60/min per site user) with a generous overall cap for the bot's signed actor (e.g. 1,200/min), keeping today's limits for calls without site_user. Tests for both.
3. Read classes + bot screens, same columns, filters, totals and order as the site page, for: Order Summary (/encoder/summary, MacroOutputController@summary), Pending Rate (/encoder/pending-rate, EncoderPendingRateController), Encoding Timetable (/encoder/timetable, Encoder/EncoderTimetableController), Address Search (/jnt/address, JntAddressController, search), Purchases (/ads_manager/pancake-subscription-checker, PancakeSubscriptionCheckerController), Macro Orders (/macro/orders, MacroOrdersController). Read the routes in routes/web.php for exact paths.

## Stories (cases become tests)
- S-393.1 Each key returns the same rows/totals as the site page for the same made-up data and filters (pin test per page); unknown key 404; role whose site menu hides the page → refused; other company's data never returned; caps and time limit enforced.
- S-393.2 Rate limits: per-site-user buckets; calls without site_user unchanged.
- S-096.1 Linked user whose role may see the page sees the bot screen with the same columns/filters/totals; others 404; switch off → 404.
- S-096.2 Site error/timeout → the screen shows an error state, never a crash.
- S-096.3 Phone layout: sticky header, sideways scroll.
