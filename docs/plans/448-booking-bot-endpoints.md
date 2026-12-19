# 448 plan: booking API for the bot (views, block time, raw data)

Base `236cf613` (release/443-447). Branch `feat/448-booking-bot-endpoints`.

## Pattern followed

The bot reaches bookings through the signed identity API (spec 412, bot spec 106/111):
`/api/gateway/site/identity/bookings/*`, `SiteIdentityGuard` (signature, nonce, body size, per-actor limit),
`BookingsIdentityController::run()` (actor re-read with `Actor::of`, `Company::as($actor->company)`, `BookingError` →
`{error, message, ...}` with its status, anything else → `unavailable`). The new routes go in the same group and the
same controller, through the same `run()`.

## Shared code (no second copy)

- `BookingDesk` gets `schedule`, `list`, `attention`, `slots` ($uid, $role, $co, $q): the guard, the page pick and the
  `BookingDeskViews` call that `BookingDeskViewsController` did inline. The web controller and the identity controller
  both call them.
- New `BookingRawScreen` (`show`, `fields`, `preview`): the screen data that `BookingRawController::screen()` built for
  the view (guard, page, the Calendar fields action with its CEO/Owner limit, the raw rows, map, sample, preview), as
  `[data, status]`; access refusals as `BookingError`. The web controller renders `bookings.raw` with the data (404/403
  on a refusal, as before); the identity controller answers the same data as JSON.
- Block time: the identity controller calls `BookingDesk::block` (as the web `BookingsController::block`), 201.

## Routes (identity API, prefix `/api/gateway/site/identity/bookings`)

| Method | Path | Mirrors (site web) |
|---|---|---|
| GET | `/schedule` | `GET /bookings/data/schedule` |
| GET | `/list` | `GET /bookings/data/list` |
| GET | `/attention` | `GET /bookings/data/attention` |
| GET | `/slots` | `GET /bookings/data/slots` |
| POST | `/blocks` | `POST /bookings/blocks` |
| GET | `/raw` (`tab` = raw, fields, json) | `GET /bookings/raw` |
| POST | `/raw/fields` | `POST /bookings/raw/fields` |
| POST | `/raw/preview` | `POST /bookings/raw/preview` |

Literal paths are registered before `/{id}` (PATCH only, so no clash, but kept first anyway).

## Size limit

Preview JSON takes up to `BookingJsonPreview::MAX_BYTES` (1 MiB) of pasted text; the guard's `MAX_BODY` is 256 KiB.
`SiteIdentityGuard::maxBody` gets a larger limit for the POST of `site-identity.bookings.raw-preview` only (4 MiB: the
1 MiB text JSON-encoded inside the body, with room to answer "too big" for a text just over 1 MiB), as 421-4 did for
page settings upload/save. Everything else keeps 256 KiB.

## Tests (tests/Feature/Bookings448, red first)

- Views: schedule, list (filters, search, sort, 93-day cap 422), attention, slots (next open date, bad service): API
  status and JSON equal to the web endpoint's for the same person and query.
- Block: API 201 with the web's card; overlap 409 `taken`, bad input 422, equal to the web.
- Raw: GET raw (search, range, flags) equal to the web view's data; tab fields; POST fields preview / save / reset,
  staff save and reset 403 `forbidden`, staff preview OK, 422 errors with the screen; Preview JSON equal, read only,
  1 MiB + 1 text "too big", 2001 rows "Too many", a body over the route's limit 413.
- Access: nav denied → 403 forbidden; another company → 404 not_found; a team member's non-team page → 404; status
  equal to the web for every new endpoint.

## Checks

Bookings412/443/444/446/447 folders, then the full suite (`C:\tools\likha-prun.sh`) on the branch vs the known
failures of release/443-447.
