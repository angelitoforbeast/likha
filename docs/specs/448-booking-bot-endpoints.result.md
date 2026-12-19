# 448 Booking API for the bot (views, block time, raw data): result

Branch `feat/448-booking-bot-endpoints` from `236cf613` (release/443-447). No migration, no table, no setting, no
deploy. The new routes sit in the bot's existing booking group of the identity API (spec 412): the same
`SiteIdentityGuard` (signature, nonce, per-actor limit, body size), the same `BookingsIdentityController::run()`
(actor re-read with `Actor::of`, work inside `Company::as($actor->company)`, `BookingError` answered as
`{error, message, ...}` with its status, anything else `unavailable` 503), the same `BookingDesk` rights.

## New endpoints (for the bot developer)

Prefix `/api/gateway/site/identity/bookings`, signed as every identity call. GET takes the query; POST takes a JSON
object body (a list or broken JSON: 422 `invalid`).

| Method | Path | Mirrors (site web) | Input | Answer |
|---|---|---|---|---|
| GET | `/schedule` | `GET /bookings/data/schedule` | `page`, `date` | Day view (columns, rows, cards) |
| GET | `/list` | `GET /bookings/data/list` | `page`, `from`, `to` (at most 93 days), `q`, `staff`, `service`, `status`, `source`, `sort` | List view (cards, total, shown, from, to) |
| GET | `/attention` | `GET /bookings/data/attention` | `page` | Needs attention: `groups` (count, label, cards), `total`, `today` |
| GET | `/slots` | `GET /bookings/data/slots` | `page`, `date`, `service`, `staff` (blank = any) | morning, afternoon, next (within 31 days), message |
| POST | `/blocks` | `POST /bookings/blocks` | `page`, `staff`, `date`, `start`, `end`, `whole_day`, `reason` | **201** `{booking: card}`; 409 `taken`, 422 `invalid` |
| GET | `/raw` | `GET /bookings/raw` | `page`, `tab` (raw, fields, json), `from`, `to`, `q` | the screen's data (below) |
| POST | `/raw/fields` | `POST /bookings/raw/fields` | `page`, `action` (preview, save, reset), `name`, `date`, `time`, `service`, `staff`, `card` (list), `from`, `to` | the screen's data with `notice` / `draft` / `previewing`; **422** with `errors` and `errors445` when a check fails; save and reset 403 `forbidden` but for the CEO and the Owner |
| POST | `/raw/preview` | `POST /bookings/raw/preview` | `page`, `json` (the pasted text, a string), `from`, `to` | the screen's data with `preview` and `pasted`; never writes |

Calendar fields read = `GET /raw?tab=fields` (as the site's screen). The Raw data answers are the exact data the site's
`bookings.raw` view is drawn from, as JSON: `tab`, `page`, `pages`, `company`, `canSave`, `data` (rows with `values`,
`flags`, `valid`, `link`; `columns`, `total`, `shown`, `flagged`, `capped`, `search`, `from`, `to`, `map`), `map`,
`saved`, `known`, `sample`, `errors445`, `maxBytes`, `maxRows`, plus the action's keys. The four views and the block are
the same JSON as the site's own JSON endpoints, byte for byte in the tests.

Refusals, as on the site: not an Appointments company, a page that is not one of the person's pages (the org chart's
team pages), or another company's page: 404 `not_found`; no Bookings right in the permission map: 403 `forbidden`; a
deactivated person: 403 `forbidden` (`Actor::of`); unsigned: 401. The site's screen answers the same statuses (its
Raw data screen as HTML 404/403).

Two differences from the site's web input, both as for every identity call since 412: the JSON body is taken as sent
(no TrimStrings / empty-to-null of the site's web middleware; the bot's own Laravel already does both on the screen's
form before it forwards), so Preview JSON's `pasted` echoes the text untrimmed (its check is the same); and the site's
per-route web throttles are not copied (they would key on the bot server's one address for every person), the guard's
per-actor limit (120 a minute) covers the calls.

Body size: Preview JSON takes up to 1 MiB of pasted text (`BookingJsonPreview::MAX_BYTES`), so
`SiteIdentityGuard::maxBody` allows 4 MiB (`BOOKINGS_PREVIEW_BODY`) for the POST of `site-identity.bookings.raw-preview`
only; a bigger body is 413 `too_large`. Every other booking route keeps 256 KiB. The bot should send the body with
`JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES` (or as the screen's `JSON.stringify`) so a 1 MiB paste stays inside
4 MiB.

## Same code, no second copy

- `BookingDesk::schedule|list|attention|slots` (new): the guard, the page pick (a page with bookings for the reads, an
  Appointments page for the slots) and the `BookingDeskViews` call that `BookingDeskViewsController` did inline. The
  web controller and the identity controller both call them.
- `BookingRawScreen` (new, `app/Services/Bookings/BookingRawScreen.php`): `show`, `fields`, `preview`, the data
  `BookingRawController::screen()` built (moved, not copied), answered as `[data, status]`. The web controller draws
  `bookings.raw` with it (404/403 on a refusal, as before); the identity controller answers it as JSON.
- Block time: the identity controller calls `BookingDesk::block`, as the web's `BookingsController::block`.

## Files

- `app/Services/Bookings/BookingDesk.php` (view reads; `BookingDeskViews` injected)
- `app/Services/Bookings/BookingRawScreen.php` (new)
- `app/Http/Controllers/BookingDeskViewsController.php`, `app/Http/Controllers/BookingRawController.php` (use the above)
- `app/Http/Controllers/SiteIdentity/BookingsIdentityController.php` (8 actions; `run()` takes a success status and the
  `[data, status]` answers)
- `app/Http/Middleware/SiteIdentityGuard.php` (`BOOKINGS_PREVIEW_BODY`)
- `routes/api.php` (8 routes in the bookings group)
- Tests: `tests/Feature/Bookings448/` (`Bot448TestCase`, `BotViews448Test` 5, `BotBlock448Test` 3, `BotRaw448Test` 4,
  `BotAccess448Test` 4); `tests/Feature/SiteIdentity/IdentityContractTest.php` (the 8 routes added to the contract list)

## Tests and checks

- Red first: the 16 new tests failed on the routes (404) before any code (commit `501d14a9`).
- Every view, block and raw case calls the site's web endpoint and the bot's for the same person and input and asserts
  the same status and the same JSON (for Raw data: the API JSON = the view's data, the layout's task counts left out).
- `tests/Feature/Bookings448`: 16 tests OK. Bookings412 102 OK, Bookings443 12 OK, Bookings444 46 OK, Bookings446 34 OK,
  Bookings447 30 OK, SiteIdentity 168 OK, TeamFilter419 27 OK.
- Full suite (`C:\tools\likha-prun.sh`, 456 units, on `04e8c48c`): the failures are release/443-447's known ones
  (ChatbotDataSpeed S_207_9, CopyValuesScreen S_343_4, CopyValuesServer S_343_3, ExampleTest, ItemTableFitScript,
  AstraReplayCommand S_31_3, MarketingSummaryPerf S_395_3 / S_395_1, Read395Pin) plus two parallel-run flakes that pass
  alone on the branch: SequencePoolThroughput BP_2_H (18/18 OK alone, a throughput timing test) and ChatPerCompany
  368f_3 (17/17 OK alone; in the run a file on the shared fake public disk was gone, another process's cleanup). Neither
  touches bookings or the identity API. No new failure.

## Not done

The bot screens (a bot spec after this); deploy. Release with or before the bot spec that uses these routes (the bot
has no caller yet, so the site can go first).
