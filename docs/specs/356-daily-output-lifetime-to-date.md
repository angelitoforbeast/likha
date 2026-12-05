# 356: Daily output: Lifetime counts up to the latest day, not the day picked

## Why
`/ads_manager/daily-output?day=D` (`AdsDailyOutputController`, spec 351 "Araw/Lifetime results") shows each ad set's results for the day D, with a gray "Lifetime (hanggang D)" line under each value.

Because Lifetime stops at D, a "New" ad on D always shows the same Lifetime as its day: one day. On the Dec 2 page, for example, Xavia Aquino's new ad shows ₱774.77 for both Araw and Lifetime, though it has run since.

The owner: "lifetime nga e". Lifetime means the ad set's whole life to date.

## Decisions already made (the owner, 2026-12-05; don't reopen)
| Topic | Decision |
|---|---|
| Lifetime window | From the ad set's first day of data to the **latest day that has data** (today's synced data, if any), whatever day D is picked. |
| Araw (the day value) | Unchanged: still the day of the list, as today (D, or D-1 for Turned off). |
| Label | The header reads "Lifetime (hanggang <latest day>)", with the real end date, for example "hanggang Dec 5". |
| All sections | New, Turned off, Back on, Budget up and Budget down use the same Lifetime rule. |
| Metrics | The same columns as now (Spend, Messages, Orders, Purchases (Meta), CPP (Orders), CPP (Meta), CPM), with each ratio worked out from the summed lifetime totals, as today. |
| Speed | The page must not get noticeably slower. Reuse the existing one-pass query, bounded as it is today. |

## Stories
- **S-356.1 (P1).**
  - Given an ad set that started on D and kept running to D+2, when the D page is opened, then Lifetime is the D through D+2 totals, and the label says "hanggang <D+2>".
  - Edge: an ad set with data only on D shows the same Lifetime as its day.
  - Edge: viewing today shows Lifetime up to today.
- **S-356.2 (P1).** A Turned off ad set's Lifetime covers its whole life to the latest day (normally ending the day it last spent), and its Araw stays D-1.
- **S-356.3 (P1).** The ratios are worked out from the lifetime sums, never averaged, and a divide by zero shows "—" as today.
- **S-356.4 (P2).** Back on and Budget rows follow the same rule.
- **S-356.5 (P1).** Nothing else on the page changes: the Araw numbers, the counts and the lists.

## Constraints
- Use TDD: the tests must fail on `3b62b709`.
- Make the smallest change, in `AdsDailyOutputController`, its query or service, and the view label.
- Threat model: no new inputs. The day parameter keeps its current validation.
- Risk tier: low. The page is read-only.
- Done when:
  - every case has a passing test;
  - the full suite adds no new failures (the known 3);
  - the result shows a before and after number for one real-shaped fixture;
  - the result includes a screenshot of the Dec 2-like case made with the repo's browser-check method on made-up data.
- Budget: small job, 2 attempts per step.

## Out of scope
- Other ads pages.
- Release.

## Report back
- The commits.
- Each case with its tests.
- The suite totals.
- Parity.
