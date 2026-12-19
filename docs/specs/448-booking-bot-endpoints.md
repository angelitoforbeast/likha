# 448 Booking API for the bot: views, block time, raw data

## Why
Same UI on incepxionbot and incepxion.pro, released together; the bot stores no data and reads/writes through the site's API. Site 445/446 and 444's new-block action are served only on the site's own web routes, so the bot cannot show Day/List/Needs attention, the slots strip, Raw data/Calendar fields/Preview JSON, or create a block.

## Stories (each case a test)
1. Through the existing bot-facing booking API (same auth, same company and page access as the bot's other booking calls), the bot can: GET schedule (Day view data), list (List view, with the same filters and 93-day cap), attention (Needs attention counts and lists), slots (available slots panel incl. next open date within 31 days); POST a new block (444 Block time); GET raw data (445, same search, date range, flags), GET/POST calendar fields (preview, save, reset; same CEO/Owner limit), POST Preview JSON (read-only, same size limits).
2. Each answer is the same data (same JSON shape and same errors/status codes) as the site's own web endpoint returns, produced by the same service code (no second copy of the logic).
3. Access: a page the bot user cannot see, or another company, gets the same refusal as the site's own endpoints.

## Decisions already made
- The owner's rule: same UI on bot and pro; bot stores no data.
- Reuse the services 444–446 built; only add API routes/controllers in the existing bot-facing pattern.

## Threat model / tier
Untrusted: requests from the bot (authenticated). Risk: medium. Review focus: the same auth, company and page checks as the existing bot booking API; no unbounded queries.

## Done when
- Every case has a passing test; Bookings412/443/444/446/447 and the full suite add no failures vs release/443-447.
- Result lists each new endpoint (method, path, the site web endpoint it mirrors) for the bot developer.

## Out of scope
The bot screens (a bot spec after this); deploy.
