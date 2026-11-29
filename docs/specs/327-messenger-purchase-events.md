# 327 — Each Messenger order is reported to Meta as a Purchase, so the ads learn which chats became orders

**Project:** Likha (Laravel), same code on Incepxion.
**Shape:** build · **Weight:** bounded · **Risk tier:** medium (sends business data to Meta; ads optimisation)

## Why
The owner wants orders "marked as purchase" so the click-to-Messenger ads can measure and optimise on purchases.

## Meta's method (from developers.facebook.com, Conversions API for Business Messaging, read 2026-11-29)
- Permission: `page_events` at Advanced access plus the Marketing API Access Tier. The docs say an app with Advanced `pages_messaging` gets `page_events` approved automatically. The request is the owner's step.
- Dataset: `POST https://graph.facebook.com/v27.0/{PAGE_ID}/dataset?access_token={PAGE_TOKEN}` returns the Page's dataset_id, creating it if none exists. There is one dataset per Page.
- Event: `POST https://graph.facebook.com/v27.0/{DATASET_ID}/events?access_token={TOKEN}` with data[] items:
  - `event_name`: "Purchase"
  - `event_time`: unix seconds
  - `action_source`: "business_messaging"
  - `messaging_channel`: "messenger"
  - `user_data`: `{ page_id, page_scoped_user_id }`, with the PSID unhashed
  - `custom_data`: `{ value, currency: "PHP" }`
- No ad id or click id is needed for Messenger. Meta attributes by Page and PSID.
- Meta does not deduplicate, so send each order once.
- Optional top-level `partner_agent`, if Meta assigned one.

## Decisions already made (settled with the owner; do not reopen)
| Topic | Decision |
|---|---|
| What counts | One Purchase per order the bot or staff confirms from a Messenger chat (the "order" event), with the order's total value in PHP. |
| Switch | Off by default (setting per site); the owner turns it on after page_events is approved. A per-page off switch too. |
| Both sites | Same code on Likha and Incepxion. |

## Stories
Add `## Slice 327 – Messenger purchase events` to qa/stories.md in the slice 315 format, case IDs S-327.N.M. One failing test per case first, named after its case ID.
- S-327.1.1 happy: an order from a Messenger chat on a page with the switch on → one Purchase event is queued with the fields above and the order's value. The HTTP call is faked and the payload asserted.
- S-327.1.2 negative: the switch is off (site or page) → nothing is sent.
- S-327.1.3 edge: the same order confirmed twice, or the job retried → only one event, through a per-order mark.
- S-327.1.4 edge: the first event of a page fetches and stores its dataset_id once, then reuses it.
- S-327.1.5 negative: Meta answers a permission error (e.g. #200 / page_events missing) → the event is kept as failed with the code. One alert per page per day. Sending to other pages is not blocked.
- S-327.1.6 edge: an order with no PSID (not from Messenger) is never sent.
- S-327.2.1 happy: a small panel, next to the page settings, shows per page: on/off, dataset id, events sent today and last error.

## Constraints
- Untrusted: Meta's answers. Trusted: settings and the repo.
- Never log the token. Store the PSID only where the app already stores it.
- Send from a queued job, never from the web request. Respect Meta rate limits with a retry on 4/17/32/613.
- Any migration is additive only, and listed under Rulings. Prefer the existing page_settings precedent for the dataset id and the switch.

## Allowed commands
composer install; vendor/bin/phpunit with Herd's PHP (targeted, then the full suite in the background); vendor/bin/pint --test on changed files if the repo uses pint; git add, git commit, git push -u origin feat/327-messenger-purchase-events.

## Budget
Attempts: at most 2 tries at the same failing step, then stop and report. Size: medium job.

## Done when
1. Phase 1's answer is in the result.
2. A test for every case passes, each named after its case ID. The full suite adds no new failures against 3e244072.
3. The result has a red line per slice, watched before the code.
4. qa/stories.md has the slice with "Last run" filled.
5. The branch is pushed. Merge danger covers:
   - the setting and its default (off);
   - what the owner must do first (page_events Advanced, and a reconnect if the token needs the new scope);
   - how to revert;
   - the files the Incepxion cherry-pick touches;
   - a read-only check after turning it on: events sent and failed per page in Events Manager and in the panel.

## Out of scope
Other events (AddToCart, InitiateCheckout, LeadSubmitted), WhatsApp and Instagram, and creating ads.

## Report back
Fill in the result, commit it, and push the branch. Then report: what shipped, the full suite base vs branch, every ruling (`Ruling: <decision> — <why> — <cost if wrong>`), and the merge danger.
