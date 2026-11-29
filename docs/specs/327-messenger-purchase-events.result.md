# Result: spec 327 Each Messenger order is reported to Meta as a Purchase

**Status:** stopped at phase 1. The site holds no Meta Page access token, for Incepxion Chat or any other Meta app. No stories, tests or code were written.
**Date:** 2026-11-29
**Branch / PR:** `feat/327-messenger-purchase-events` (cut from 3e244072) / PR: none

## Plan

1. Save the spec and this template (166c95a9).
2. Phase 1: find which Meta app's Page access token the site holds per page, where, and whether it can carry `page_events`.
3. If there is no Page token for Incepxion Chat (App ID 1509109847901848), stop: write what is missing and the smallest way to get it.
4. Otherwise: stories, red tests, the job, switch, per-order mark, dataset cache, alert, panel; then the full suite.

Step 3 applied. The build steps were not started.

## Phase 1 answer

**No. The site holds no Meta Page access token for any page, from any Meta app.** Every token it stores per page belongs to another system. The Meta Page tokens are kept by the Forbeast gateway, and the site reaches Messenger only through that gateway's own API.

Each token the site stores (read in code only; .env and the database were not opened):

| Where | What it is | Meta Page token? |
|---|---|---|
| `page_settings` provider `forbeast`, key `token` (secret, encrypted) | The page's **Forbeast gateway** token. It is the Bearer for the gateway's `/v1/pages/{botcake.page_id}` (messages, typing, comments, webhook). Tested by `ForbeastPageSetup::probe`. | No. It is a gateway credential. |
| `page_settings` provider `incepxionbot`, key `token` (secret) | The same for the second gateway (incepxionbot.com, the same Forbeast software with another Meta app; `services.incepxionbot`, `Gateways::INCEPXIONBOT`). | No |
| `page_settings` provider `botcake`, key `token` (secret) | The page's Botcake `public_token` (`BotcakeAccounts::pageTokens`, `integration_page/list_access_token` on botcake.io). | No. It is a Botcake API token. |
| `app_settings` `meta_ads.connection.<user>.<fb_user>` (token encrypted) | The Facebook **user** token of each staff member, from Connect Facebook on `/ads_manager/report` (`MetaAds\Connections`). The scope is `ads_read`, or a Login-for-Business `config_id`. The app is `meta_ads.app.app_id` / `META_ADS_APP_ID`. | No. It is a user token for ads reading. `MetaAds\Insights::pageNames` notes that this app does not even have `pages_read_engagement`. |
| `config/services.php` `gateway`, `incepxionbot`, `forbeast_site`, `meta_ads` | Site-wide gateway keys and secrets, the gateway's Meta app ids (`app_id`, `GATEWAY_APP_IDS`; used only to recognise echoes), and the Meta Ads app id and secret. | No |

What the site does know about the real Page token, all reported by the gateway on each page check (`GET /v1/pages/{id}`, untrusted, system-written rows):
- `<gateway>.permissions`: the scopes of the page's Meta token, as a JSON list. Once Meta grants `page_events` and the page is reconnected, `page_events` should appear here. The site can **read** whether the token carries the scope, but it cannot use the token.
- `<gateway>.apps`: for each Meta app on the gateway, `ok` or `reconnect_needed`.

The Graph calls are the other half of the evidence. `graph.facebook.com` is called only from `app/Services/MetaAds/Graph.php`, always with the user tokens above. Nothing in `app/` calls `/{page_id}/dataset` or `/{dataset_id}/events`, and nothing reads `/me/accounts` or stores a page token from Meta.

The Page token is on the gateway side (read-only look at the sibling repos; nothing was changed there). Forbeast's own spec 053 (`feat/053-capi-probe` in `projects/forbeast`) already loads a page's token for the `incepxion` app with `Page::metaToken('incepxion')`. Its `forbeast:capi-probe` command calls `POST /{page_id}/dataset` and `POST /{dataset_id}/events` with that token. The probe is a CLI on the gateway server, not an API the site can call, and its branch is not on Forbeast's develop or main in the local checkout. The `forbeast-gateway` checkout (main, 706622c) exposes only `POST pages/{pageId}/messages` in `routes/api.php`.

I could not tie App ID 1509109847901848 to a gateway key from the code, because the app ids live only in `.env` (`INCEPXIONBOT_APP_ID`, `GATEWAY_APP_IDS`). The `incepxion` app of the Forbeast gateway, or the incepxionbot gateway's app, is the likely match.

### What is missing

A way for the site to send one Purchase event with a Page token of the Incepxion Chat app that carries `page_events`. The site has neither the token nor a gateway endpoint that sends the event for it.

### The smallest way to get it

**A. One endpoint on the gateway. This is the smallest change, and no token is copied.** The Forbeast software already holds the Incepxion Page token per page, and in spec 053 it already makes the two Graph calls. Add, for example, `POST /v1/pages/{page_id}/purchase-events` with `{psid, value, currency, event_time, order_ref}`, authorised by the page's existing gateway token, like `/messages`. It looks up the dataset once (`POST /{page_id}/dataset`), caches it per page, posts the event and returns Meta's answer: code, events_received and dataset_id.

Spec 327 on the site then stays almost as written: the off-by-default switch per site and per page, the queued job, the per-order mark, retry on 4/17/32/613, the failed-with-code record, one alert per page per day, and the panel. Only the HTTP target changes: the page's active gateway (`Gateways::pageUrl`) instead of graph.facebook.com. The site never sees the Meta token. The dataset id can still be mirrored to `page_settings` for the panel from the gateway's answer.

This is a Forbeast change (the owner's code). The site half is a re-spec of 327 that points at that endpoint.

**B. The site gets its own copy of the Page token. This is bigger.** A second connect flow for the Incepxion Chat app: its app id and secret in the site, scopes such as `pages_show_list` and `page_events` (plus whatever Meta requires), a `/me/accounts` read, and a new secret `page_settings` row per page. That is a new OAuth flow, a second copy of a live token, and the app secret in two systems. Each page's token would also have to be kept in step with the gateway's reconnects. Not recommended.

Either way, the owner's steps come first: get `page_events` Advanced access on Incepxion Chat (with the Marketing API Access Tier), then reconnect each page so its Page token carries the new scope. After the reconnect, the gateway's page check should list `page_events` in `<gateway>.permissions`, and the site already stores that row.

## What shipped

Only documents: the spec (`docs/specs/327-messenger-purchase-events.md`) and this result. No code, stories or tests.

## Evidence per done-when item

1. Phase 1's answer is in the result: **yes**, above.
2. A test per case and the full suite: **not done**, because the stop came at phase 1, before any build.
3. A red line per slice: **not done**, for the same reason.
4. `qa/stories.md` slice 327: **not added**, for the same reason. The cases need a target (Graph or gateway) before they can be written.
5. The branch is pushed with this result. The merge danger is below.

## Story changes

None. One note for the re-spec: S-327.1.4 (fetch the dataset_id once and store it) moves to the gateway under way A. The site would store the dataset id only as the gateway reports it.

## Rulings

- Ruling: stop at phase 1 instead of building against a token that does not exist — every per-page token the site stores is a gateway, Botcake or user ads token, never a Meta Page token — cost if wrong: one round trip; nothing was built that would need undoing.
- Ruling: read the sibling Forbeast repos read-only to name the smallest way — the Page token lives there, and its spec 053 already makes the dataset and events calls — cost if wrong: none to either repo, nothing was written there.

## Merge danger

- Only two Markdown files are on the branch. No setting, migration or code change. Reverting means dropping the branch.
- For the Incepxion cherry-pick: the same two docs files only.
- For the re-spec, a conflict to settle: this spec says Meta does not deduplicate. Forbeast's spec 053 amendment sends an `event_id` "so Meta drops a later send of the same order". The per-order mark on the site is needed either way, but whether to also send `event_id` should be decided once.
