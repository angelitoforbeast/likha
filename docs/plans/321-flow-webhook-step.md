# Plan 321: a Webhook step in the flow builder

## What is there

- The engine (`FlowEngine::execute`) matches the node type to one private method per type. `FlowGraph` holds the type list, the ports per type (`ports()`), the config allow-list (`cleanConfig()`) and the publish checks (`publishProblems()`). The editor (`resources/views/chatbot/editor.blade.php`, one inline script) repeats the ports in JS (`ports()`), has a `LABEL`, a `summary()`, a `DEFAULTS` entry and a form function per type, and reads its lists (variables, sequences) from `GET /chatbot/flows/{id}/graph`. The Test tab shows each step's `note` in the Path list, so a step's Test behaviour is its note.
- The run's order row: `FlowEncode::start` takes `Upload::ofRun($run)` (the row "Upload to macro" saved in this run) and else `LiveOrder::openRow(page, psid)` (the customer's open row). The Webhook step uses the same two, in the same order.
- `TelesmsOrders` keeps one row per order in `macro_output_telesms`: an INSERT on the primary key, then every write is conditional on the old state. `send($rowId)` posts only a `queued` row, reads the row then, builds `payload()`, and maps the answer (`accepted`/`duplicate` = sent, 401/403 = paused, 404/408/429/5xx/timeout = retry, other 4xx = `failed:<code>`).
- Global secrets precedent: the AI key pool (spec 210, `ChatbotAiKeys`) keeps each key as `page_settings` rows on the reserved page `_all` (`k<id>.secret` with `is_secret`, `k<id>.info` as JSON), with history rows, CEO only (`ChatbotAiKeyController::allowed()`), and never sends a key to the browser. `app_settings` is the plain global key/value store (no secret flag, no history).

## Design

### Destinations (S-321.1)

- New service `App\Services\Chatbot\WebhookDestinations`, modelled on `ChatbotAiKeys`: rows in `page_settings`, page `_all`, provider `webhooks`:
  - `d<8 hex>.info`: JSON `{name, url, format, last4, added_at, deleted}`;
  - `d<8 hex>.secret`: the key, `is_secret` (encrypted by `PageSettings::set`).
  - Edit writes new rows (history). Delete marks `info` deleted and nulls the value of every secret row of it, as the AI pool does.
- The built-in `telesms` destination is not stored: name "TeleSMS", format TeleSMS order, URL and key from `services.telesms.*` (env). It is listed first and read-only.
- New page `/chatbot/webhooks` (`ChatbotWebhookController`): list, add, edit, delete. Server-rendered form, redirect with a status line. CEO only. A "Webhooks" button next to "AI keys" on `/chatbot` for the CEO.

### The step (S-321.2)

- Type `webhook`, config `{destination: 'telesms' | 'd<8 hex>' | ''}`, ports `next`, `failed`.
- `FlowEngine::webhook()` hands the node to `App\Services\Chatbot\FlowWebhook::run($run, $nodeId, $destinationId)`, which returns the port and note, and records a `webhook` event.
- Order: destination missing → `failed` "Destination missing"; replies switched off → `next` (as Upload and Encode); Test → `next` with the would-post note; no order row → `next` "No order row"; else the format's send.
- Editor: "Webhook" add button, label, colour, ports, summary (the destination's name, "Pick a destination" or "a deleted destination"), a form with one select of the destinations (`webhooks` in the graph JSON: id, name, format label only).

### TeleSMS format, built-in destination (S-321.3)

`TelesmsOrders::sendFromStep(MacroOutput $row, int $flowId, string $nodeId)`:
1. Not configured → `failed` "TeleSMS is not set up". Table not ready → `failed`. Not `fresh()` (go-live, 24 h age) → `next` "Not posted: the order is not new".
2. Claim the order in `macro_output_telesms`: INSERT `queued` (no row yet), or the conditional UPDATE `waiting → queued` (spec 319: the step releases it now; the backstop and `encoded()` then find no `waiting` row and do nothing).
3. Not claimed: the state that is there decides, no POST. `sent` → `next` "Already posted"; `queued` or `paused` → `next` "Already queued"; `skipped:*` → `next`; `failed:*` or `gave_up` → `failed` (Resend stays on /order-encode/telesms).
4. Claimed: a `flow_webhook_sends` row (`telesms`) marks the order as the step's, then the existing `send()` posts it now, in the step. `sent` (accepted or duplicate) → `next`; `skipped` → `next`; `failed` → `failed`; `paused` → `failed` (the probe sends it later); `retry` → the normal send job with the row's 6 h window, and `failed` "TeleSMS did not answer: retrying in the background".
- `send()` today gives `skipped:page_off` when the page switch is off. It now accepts a page that is on **or** an order the step claimed (its `flow_webhook_sends` row), so the job retry, the probe and Resend of a step order work on a page whose switch is off.

### Order JSON and custom destinations (S-321.4)

`App\Services\Chatbot\WebhookSender`:
- Body (Order JSON): the TeleSMS field names, every key always there: `external_id, source, shop_name, customer_name, customer_phone, item, cod_amount, province, city, barangay, address, details, ordered_at` (null when blank, `details` `{}` when none). Built from `TelesmsOrders::payload()`, so the cleaning and the ITEM/PRICE/QUANTITY details are the same code.
- Headers `Authorization: Bearer <key>`, `Content-Type: application/json`, `Accept: application/json`. Connect 5 s, total 10 s, redirects off, connection pinned to the checked address. One try.
- Guard: `flow_webhook_sends` row per (order row, destination), `unique`. Claim by INSERT `sending`, or the conditional UPDATE from `failed` (or a `sending` older than 2 minutes: a crash) to `sending`. `sent` → `next` "Already posted to <name>"; a fresh `sending` → `next` "Already being posted".
- 2xx → `sent` (+ HTTP code, `sent_at`) → `next`. Anything else → `failed` (+ HTTP code, cleaned reason) → `failed`. The body is never stored.

### Safety (S-321.5)

`App\Services\Chatbot\WebhookUrl::problem(string $url): ?string` is used at save and at send:
- `https` only, a host, no user or password in the URL, at most 500 characters;
- the host (or IP literal) resolves (A and AAAA) to at least one address, and every address is globally routable (`FILTER_FLAG_GLOBAL_RANGE`, plus no private and no reserved range; IPv4-mapped IPv6 is checked as IPv4). So 10/8, 172.16/12, 192.168/16, 127/8, 169.254/16, 100.64/10, 0/8, ::1, fc00::/7 and fe80::/10 are refused, and `localhost` with them;
- the resolver is its own class (`WebhookHosts`), so tests replace it.
At send, the checked address is pinned with `CURLOPT_RESOLVE`, so a DNS change between the check and the connection cannot reach an inside address.

## Rulings

1. **Destination storage: rows in `page_settings`, no new table.** Page `_all`, provider `webhooks`, `d<id>.info` and `d<id>.secret`, exactly the AI key pool's shape (spec 210). This gives the secret flag, encryption, history and the reserved page that page lists already skip. `app_settings` was not used: it has no secret flag and no history.
2. **One new table: `flow_webhook_sends`**, the per-send record of S-321.4: one row per (order row, destination), written at each send, with state, HTTP code, a short reason and times, never the body. Its shape (one row per order × destination, a unique pair as the guard) is not a setting. Additive, no foreign key, no change to `macro_output` or `macro_output_telesms`.
3. **Who manages destinations: the CEO only**, the same check as `/chatbot/ai-keys` and `/order-encode/telesms` (`role === 'CEO'`); there is no separate admin role in the code. Anyone who can edit flows sees only the destinations' names and formats in the editor.
4. **The built-in TeleSMS step respects the go-live and the 24 h age (`fresh()`)**, which guard against calling customers about old orders. Custom destinations do not: they have no go-live.
5. **TeleSMS "did not answer" in the step:** the step goes `failed`, and the order is handed to the existing send job (its 6 h retry window from the row), so the customer still gets one call. A 401/403 pauses it as today; the probe sends it later.
6. **An order TeleSMS already has a state for is never posted again by the step**, whatever the state. `failed:*` and `gave_up` go out `failed`; Resend stays the way to post them again.
7. **Page switch off:** the step's own send-log row marks the order, and `send()` accepts that order on an off page. Nothing else changes for off pages: no row, no automatic send.
8. **A custom destination in TeleSMS order format** posts `payload()` to its own URL (as given, no path added), with the Order JSON headers, success when 2xx and `status` is `accepted` or `duplicate`, and skips an order with no valid phone or no name (the contract needs them). Its guard is `flow_webhook_sends`, not `macro_output_telesms`, which belongs to the built-in TeleSMS.
9. **Order JSON has no skip rules:** the order is posted as it is; the flow author places the step.
10. **Test tab:** never posts and writes no send record. The note is "Test: would post order <ref> to <name>: fields <names>". With no row in the test run (Upload to macro saves nothing in Test): "Test: would post order (no order row in this test) to <name>: fields <names>". A missing destination is still `failed` in Test.
11. **Destination missing** (deleted, unknown id, or none picked): `failed` "Destination missing" at run time. Publish is refused when a Webhook step has no destination or one that no longer exists; a saved draft is not.
12. **Replies switched off** (`BotcakeOutbox::enabled()` false): `next` with the same note as Upload to macro and Encode order; nothing is posted.
13. **Limits:** name 1–60 characters, URL up to 500, key 8–500 printable characters with no spaces, at most 20 destinations.
14. **The response reason:** only a string `message`, `error` or `reason` in a JSON body, cleaned to letters, digits and `_ .,:()-`, at most 80 characters. Nothing else of the body is read.
15. **Sequence steps:** the Webhook step works there too, with the same rules (it runs in the same engine).

## Tests (red first)

- `tests/Feature/OrderEncode/FlowWebhookTest.php` (TelesmsTestCase: fake TeleSMS, real FlowEngine): S-321.2, S-321.3, S-321.4, S-321.5 send-time, S-321.6 engine cases.
- `tests/Feature/Chatblast/WebhookDestinationsTest.php`: the controller (S-321.1, S-321.5 save-time and access).
- `tests/Feature/OrderEncode/FlowWebhookBuilderTest.php`: the graph cleaning, ports, publish check and the rendered editor.
- `tests/Feature/Telesms/FlowWebhookMigrationTest.php`: the table up and down.

## Size check

The editor needs one more type in the same pattern as Sequence (a select from a list in the graph JSON). No redesign.
