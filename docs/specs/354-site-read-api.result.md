# Result: spec 354 Signed read API for Replies, Results and nav

> Replace every placeholder below. Write "n/a" if a section doesn't apply. Committed beside
> the spec: name no people and no decision ids.

**Status:** partial (plan written and waiting for review; build not started)
**Date:** 2026-12-05
**Branch / PR:** `feat/354-site-read-api`, from `3b62b709` (Likha live, spec 353). No PR.
**Preview or run link:** n/a

## Summary

Plan in `docs/plans/354-site-read-api.md`. Product code waits for the reviewer's go.

## Case table

To be filled after the build.

## Story changes

To be filled after the build.

## Done-when checklist

To be filled after the build.

## How to run

To be filled after the build.

## Rulings

Answers to the plan's questions, given before the build:
1. Site identity is the exact `APP_URL` host map (`likhaaitech.com`, `incepxion.pro`, with or without `www.`); any other
   host gives 503. Before launch, each site's live `APP_URL` host is confirmed (name only).
2. `chat_id` is an internal row number (`botcake_chats.id`), not a customer identifier, so it is not masked in the text:
   masking short numbers would damage prices and quantities. The row's psid forms are masked as the spec says.
3. The local query check uses 1,000,000 rows in one day and 3,000,000 around it, on a throwaway local MySQL 8.0,
   removed after.
4. Wire details shared with the client: row `status` may also be `partial`; `kind` is `send`, `manual`, `sheet` or
   `other`; Replies `data` is `rows` and `next`; Results `data` is the 8 keys, or `status` on 202; Nav `data` is `links`
   with `label`, `path`, `section`, `order`. The plan file is the wire source of truth.
5. Actor: positive, no leading zero, at most 19 digits, in the header and in the row.
6. A CORS preflight `OPTIONS` answered 204 by the framework (no data) and a plain `OPTIONS` answered 405 is acceptable;
   405s aren't logged.
7. Error mapping as proposed: `Botcake did not answer (HTTP 0)` → `unknown`; the gateway's `"unreachable: …"` answers
   and `Forbeast sent n of m…` → `gateway_refused`.
8. Results keep `median_reply_seconds`, `changed_on` and `versions[].id`, and drop `active` and every other id.
9. `Cache-Control: no-store, private` is acceptable.
10. Option (a) (`wantIfRoom()` under the same lock, `requestId()` public) and the scoped `bootstrap/app.php` change are
    accepted, each with its own tests.

Choices made in the plan:
- Results queueing: option (a), `ChatbotResults::wantIfRoom()` under the same lock, never pushing out an entry and
  never writing without the lock; `requestId()` made public.
- One middleware runs checks 1 to 9 in the spec's order; the actors row is read on every request, with no cache, so
  nothing but the two rate-limit counters is written before the signature passes.
- The framework's `TrimStrings` and `ConvertEmptyStringsToNull` skip the three read paths, because both read a JSON body
  before any route middleware.
- Refusals are logged only while the IP's counter for the minute is at most 10, using the counter step 2 already writes.

## Deferred minors

None yet.

## Merge danger

To be filled after the build.

## Conflicts with CLAUDE.md

None found yet.

## Tests

To be filled after the build.

## Open questions

From `docs/plans/354-site-read-api.md` section 13. The build waits for these and the go.

1. **Site identity:** the exact host of `APP_URL` (`likhaaitech.com`, `incepxion.pro`, each with or without `www.`),
   anything else → 503. Not a new env setting. OK?
2. **`chat_id`** on these sites is `botcake_chats.id` (an internal row number), not a Meta or joined chat ID. Matching it
   as an ID blanks old rows whose id has fewer than 6 digits and replaces any equal digit run in the text. Keep it?
3. **Volume for the local query check:** rows on the busiest day of each line? Default if unknown: 1,000,000 in one day
   and 3,000,000 around it.
4. **Contract details both specs must share:** row `status` includes `partial` (written by the send-status receipt);
   `kind` is `send`, `manual`, `sheet` (anything else `other`); `data` keys: Replies `rows` and `next`, Results 200 the 8
   listed keys, Results 202 `status`, Nav `links` with `label`, `path`, `section`, `order`.
5. **Actor length:** at most 19 digits in the header and the row.
6. **Methods:** a CORS preflight `OPTIONS` is answered 204 by the framework's global CORS middleware before routing (no
   data); a plain `OPTIONS` gets 405. 405s aren't logged.
7. **Error mapping:** `Botcake did not answer (HTTP 0)` → `unknown`; the gateway's `"unreachable: …"` answers →
   `gateway_refused`; `Forbeast sent n of m…` → `gateway_refused`.
8. **Results fields:** keep `median_reply_seconds`, `changed_on`, `versions[].id`; drop `active` and every id.
9. **Cache-Control** is sent as `no-store, private` (the framework adds `private`). Acceptable?

## Signing test vectors (computed before the build)

Two independent ways (PHP `hash_hmac` with its own canonical query; Node `crypto` with a separate byte-level one;
`openssl dgst -hmac` agrees on K). Secret `test-root-secret`, `GET`, `/api/gateway/site/reads/replies`, timestamp
`1764547200`, nonce `00112233445566778899aabbccddeeff`, actor `42`, empty body.

- K = `3795fc397f3ed97d7d3d4f004346781bfb389a4fa25c980cdf9008445b4d4946`
- `status=sent&date=2026-12-01` → canonical `date=2026-12-01&status=sent`, signature
  `9a353a00d833e135bcf4bb2fab05f5ff3383556aa5a91ea5bebb35c3c8758626`
- empty query → `52b6be56f4563a46c696bdbcf3f238e3495d06f3dc720dd2bca09e6380c3e0a5`
- `date=2026-12-01&status=%C3%B1` (and `%c3%b1`) → canonical `date=2026-12-01&status=%C3%B1`, signature
  `cb0fcb7ea556ea0f7a025340ef962e935005807a74c5f087e5e6c65abf65919a`
- `date=2026-12-01&status=%2B` and `date=2026-12-01&status=+` → canonical `date=2026-12-01&status=%2B`, signature
  `1a61fdd97f7de2937fe468dd1360d2ba58fcd7ba9ad39d9cd12badb2d2714cfe`

## Process suggestions

None yet.

## Proposed tasks

None yet.

## Suggested next steps

Reviewer reads the plan and the test-vector values, then sends go.
