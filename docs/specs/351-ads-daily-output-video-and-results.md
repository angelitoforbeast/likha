Goal: on https://likhaaitech.com/ads_manager/daily-output (and the same page on Incepxion), every ad set row can open its ad's video, like /owner/private does. It also shows the ad set's spend, messages, orders, CPP and cost per message: for the row's day, and for its lifetime up to the chosen day.

Why
- Marketing uses this page to see what changed in the ads on a day (new, turned off, back on, budget up or down). The owner wants to judge each change on the same page: see the ad itself, and see whether it is paying off, without opening /owner/private or Ads Manager.
- Two CPPs side by side show how far Meta's count of purchases is from the orders we actually received.

What exists (live code, commit 23c32a21)
- `AdsDailyOutputController::index` builds `lists[kind][page][campaign]['rows']`, with one row per ad set: `ad_set`, `ads`, `prev_spend`, `spend` and the budgets. The row doesn't carry its `ad_set_id` or its ad ids yet. The day of each list is `$on`: D, except "Turned off", which uses D-1 (the ad's last spending day). The view is `resources/views/ads_manager/daily_output.blade.php`.
- `ads_manager_reports` (one row per day, campaign, ad set and ad; filter on `day` first, `ad_id` has index `ads_report_adid_idx`) holds `amount_spent_php`, `messaging_conversations_started` and `purchases` (filled by the Ads Manager sync and uploads).
- `macro_output.botcake_ad_id` (index `macro_output_botcake_ad_id_idx`, added 2026-10-17) is the ad id of an order. `OwnerPrivateController::adDelivery` and `App\Services\AdDeliveryStatus` already count orders per campaign, ad set and ad by it. Use the same rule for which orders count and for the order's date.
- The video: `/owner/private` opens `GET /ads_manager/creative-preview?level=adset&id=<ad_set_id>`, which returns every distinct creative of the ad set's ads (`creatives`, highest spend first). It shows them in a modal: a Facebook post/video embed from `ad_link` (`fbEmbedSrc()`), with the body, headline and Messenger preview beside it, and buttons to switch between ads. Both routes are in the same route group.
- `/ads_manager` campaigns already computes CPP = spend ÷ purchases (`AdsManagerCampaignsController`, ~line 1128). In /owner/private, CPP = spend ÷ all orders (every status), and "cpm" = spend ÷ messages.

Stories
S-351.1 Video. Every ad set row has a "Video" button. It opens the same creative preview as /owner/private, for that ad set (`level=adset`), with the same embed, the same ad buttons, the "Open on Facebook" link and the same empty and error states. Reuse the endpoint and the modal's behaviour. Don't copy the 3,000-line page: extract or share only what's needed (a Blade partial and a small script are fine). /owner/private must look and behave exactly as before. A row whose ad set has no `ad_set_id` shows no button.
S-351.2 Day columns, for the list's own day (D, or D-1 for "Turned off"), per ad set row:
  - Spend: the existing columns stay as they are. "Spend ngayon" is the day's spend.
  - Messages = SUM(`messaging_conversations_started`).
  - Orders = `macro_output` orders on that day whose `botcake_ad_id` is one of the ad set's ads, all statuses, by the adDelivery rule.
  - Purchases (Meta) = SUM(`purchases`).
  - **CPP (Orders)** = spend ÷ orders.
  - **CPP (Meta)** = spend ÷ purchases.
  - **CPM** = spend ÷ messages. Its header has a tooltip: "Cost per message = spend ÷ messaging conversations started".
  - A ratio with a zero or missing divisor shows "—", never 0 or an error.
S-351.3 Lifetime columns, per ad set row, from the ad set's first day up to and including the chosen day D (never past D, even for "Turned off"). They show the same seven values (spend, messages, orders, purchases, CPP (Orders), CPP (Meta), CPM), summed over every day ≤ D. Orders count every order of the ad set's ads dated ≤ D. Group the day and lifetime columns under two header labels ("Araw" and "Lifetime") so they can't be confused.
S-351.4 The ad set's ads are the ads of that ad set in `ads_manager_reports`/`ad_catalog`, not only the ads that changed that day. This holds even when the row lists only the ads that changed. Say in the result which set you used and why. The day and lifetime numbers must come from the same set.
S-351.5 A note under the table says: orders are counted by the ad id on the order, which has been recorded since 2026-10-17. For ads that ran before that, lifetime orders are low and lifetime CPP (Orders) is high. Orders without an ad id are not in any row. Every row whose ad set started before 2026-10-17 also has a small "since Oct 17" mark on its lifetime orders.
S-351.6 Speed. The extra data must come from a fixed number of grouped queries for all rows on the page (one each for the day and lifetime report sums, and the day and lifetime orders). Never use one query per row. Every query is bounded by the indexes above (`day` or `ad_id IN` on the reports, `botcake_ad_id IN` on macro_output) and is read-only. Measure the page with made-up data at live-like size: 66 pages, about 600 running ads, 60 days of reports, about 200k macro_output rows. Give the average and max of at least 3 runs for base and head, never the median.
S-351.7 Nothing else changes: the tiles, the 14-day table, the lists, the item, promo and picture, the access (CEO, Marketing, Marketing - OIC by nav settings) and the `day` input. The page works the same on Likha and Incepxion; nothing in it is site-specific.

Decisions: change only `AdsDailyOutputController`, its view, any partial or script you extract from /owner/private's creative modal (and /owner/private's view only to use that shared piece, with no visible change there), plus tests and docs. No new table, column, migration, cache, route, setting or Meta call without stopping to report first. Labels are "CPP (Orders)" and "CPP (Meta)", never a site name. Lifetime ends at D.
Trusted: signed-in staff with access to the page. Untrusted: the `day` input, and all stored ad names, links and creative text (escape them; the embed URL must stay limited to facebook.com plugins, as `fbEmbedSrc` does). Risk: low to medium (read-only report page, but marketing acts on its numbers).

Done when:
- Feature tests for S-351.1 to S-351.7 on made-up data. Cover: an ad set with several ads, where only one changed; "Turned off" with day D-1 and lifetime to D; zero orders, purchases and messages; orders with no ad id and orders of another ad set; orders after D (not counted); an ad set that started before 2026-10-17 (the mark); a row with no ad_set_id (no button); and the same page for D in the past.
- A test that /owner/private's creative modal markup and script still render.
- At least 8 deliberate breaks, one at a time in a scratch copy, each caught by a test (list them).
- Every test file for this page, /owner/private and the creative preview passes, run one file at a time and named. The full suite adds no new failures (known base failures: `ExampleTest` 200 vs 302, `ItemTableFitScriptTest` 45 vs 0, `SharedPagesBasePinTest` for `/owner/private` only, about 15 skipped); give the totals.
- The S-351.6 timings for base and head.
- Screenshots of the page with the new columns and with the video modal open, on made-up data.
Out of scope: changing how orders get their ad id, backfilling old orders, new Meta sync fields, other pages, releasing.
