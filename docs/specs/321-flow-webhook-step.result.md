# Result: spec 321 A Webhook step in the flow builder

**Status:** done (pending the reviewer's check; nothing deployed)
**Date:** 2026-11-29
**Branch / PR:** `feat/321-flow-webhook-step` (cut from 0c9c0cce, pushed) and `release/incx-321` (cut from c849243a, pushed) / PR: not opened (the spec asks for none)

## Summary

**The step.** The flow has a new step type **Webhook** (`webhook`, config `{destination}`, ports `next` and `failed`). It posts the run's order row: the row Upload to macro saved in this run (`Upload::ofRun`), or else the customer's open row (`LiveOrder::openRow`), the same two that Encode order takes. No row: `next` "No order row", nothing posted. Test tab: never posts; the note is "Test: would post order <ref> to <name>: fields …". A missing destination (deleted, unknown or none): `failed` "Destination missing".

**TeleSMS (built in).** `TelesmsOrders::sendFromStep()` takes the order with the same guard as every other path: the INSERT of a new `queued` state, or the conditional UPDATE `waiting → queued` (so the step releases a spec 319 order at once, and the backstop, the encode result and the sweep then find nothing waiting). Then the existing `send()` posts it in the step: the body is exactly `payload()`, and `accepted` or `duplicate` is `sent`. An order that already has any other state is never posted again by the step. `send()` now accepts a page whose switch is off when the order was taken by the step (its `flow_webhook_sends` row). So the job retry, the probe and Resend of a step order work on an off page, while a page that is off and has no step still sends nothing.

**Saved destinations.** On `/chatbot/webhooks` (CEO only), as `page_settings` rows on the reserved page `_all`, provider `webhooks` (`d<id>.info` JSON and `d<id>.secret` encrypted), like the AI key pool. Format **Order JSON** (13 fields, every key there) or **TeleSMS order** (`payload()` to the destination's own link). One try, 10 s (5 s to connect), Bearer key, JSON, no redirect, the connection pinned to the address the safety check passed. Each (order row, destination) is posted at most once on success (`flow_webhook_sends`, unique pair, conditional claim). The record keeps the state, HTTP code, a cleaned reason of at most 80 characters, the flow, the node and the times, never the body.

**Safety.** At save and at send: https only, no user or password in the link, and every address the host resolves to must be globally routable (`FILTER_FLAG_GLOBAL_RANGE`, no private, no reserved, no 100.64/10, IPv4-mapped IPv6 checked as IPv4, IP literals checked without a look-up). A host that does not resolve is refused. The key is never shown (`•••• last4`), never in the editor, never logged, never in a run's path or events.

## Progress

- Stage 0 (spec, result template, plan): done, b4003522.
- Tests (red): done, 47e3ccae. The red lines are under Tests.
- Build: done, ba746a43.
- Editor script fix and its guard test: done, 967a978b (found by a `node --check` of the rendered editor, see Tests).
- Revert-proof: done (S-321.3 red with the two load-bearing lines taken out, green again).
- Stories and result: written. Full suite base vs branch: done, no new failures (counts under Tests).
- Incepxion port: done, `release/incx-321` pushed (counts under "Incepxion port").
- Process slip: one command started with an environment variable against the constraint: `GIT_EDITOR=true git cherry-pick --continue` in the Incepxion worktree. It only set the editor for that cherry-pick's message; later ones used `git -c core.editor=true`.
- result updated: done

## What changed

- `app/Services/Chatbot/FlowWebhook.php` (new): the step: destination, Test tab, replies switch, the order row, and the port and note of each outcome.
- `app/Services/Chatbot/WebhookDestinations.php` (new): the destinations as `page_settings` rows (add, edit with the key kept when blank, delete wipes the key), the built-in TeleSMS, the editor list (id, name, format only).
- `app/Services/Chatbot/WebhookSender.php` (new): the post to a saved destination (Order JSON or TeleSMS order).
- `app/Services/Chatbot/WebhookSends.php` (new): the send record (claim, mark, finish, byStep).
- `app/Services/Chatbot/WebhookUrl.php`, `WebhookHosts.php` (new): the URL safety check and the DNS look-up.
- `app/Services/OrderEncode/TelesmsOrders.php`: `sendFromStep()`; `send()` accepts an off page for an order the step took, and its answer carries the HTTP code (`code`), which no caller read before.
- `app/Services/Chatbot/FlowEngine.php`: the `webhook` arm of the match.
- `app/Services/Chatbot/FlowGraph.php`: the type, its ports, its config, and the publish check (no destination, or one that no longer exists).
- `app/Services/Chatbot/ChatbotEvents.php`: the line of the `webhook` event in the conversation.
- `app/Http/Controllers/ChatbotWebhookController.php`, `resources/views/chatbot/webhooks.blade.php` (new), `routes/web.php` (4 routes under `/chatbot`, auth and allowed IP as the group), `resources/views/chatbot/index.blade.php` (a "Webhooks" button next to "AI keys", CEO only).
- `app/Http/Controllers/ChatbotFlowController.php`: `webhooks` in the graph JSON.
- `resources/views/chatbot/editor.blade.php`: the Webhook button, label, colour, ports, summary, default and form.
- `database/migrations/2026_11_29_100000_create_flow_webhook_sends_table.php` (new).

## Rulings

1. **Destination storage: rows in `page_settings`, no new table.** Page `_all`, provider `webhooks`, `d<id>.info` (JSON: name, url, format, last4, added_at, deleted) and `d<id>.secret` (`is_secret`, encrypted by `PageSettings::set`). This is the AI key pool's shape (spec 210): the secret flag, encryption, a history row for each change, and a reserved page that page lists already skip. `app_settings` was not used: it has no secret flag and no history. Delete marks the info deleted and sets the value of every secret row of it to null, as the AI pool does.
2. **One new table, `flow_webhook_sends`**, the per-send record of S-321.4: one row per (order row, destination), a unique pair as the guard. That is not the shape of a setting. Additive, no foreign key, no change to `macro_output` or `macro_output_telesms`.
3. **Who manages destinations: the CEO only**, the same check as `/chatbot/ai-keys` and `/order-encode/telesms` (`role === 'CEO'`). There is no separate admin role in the code. Anyone who can edit flows sees only the destinations' names and formats in the editor.
4. **The built-in TeleSMS step respects the go-live and the 24 h age (`fresh()`).** They guard against calling customers about old orders. Not new: `next` "Not posted to TeleSMS: the order is not new". Saved destinations have no go-live, so the rule does not apply to them.
5. **TeleSMS "did not answer" (404/408/429/5xx/timeout) in the step:** the step goes `failed` "TeleSMS did not answer: retrying in the background", and the order goes to the existing send job with the row's 6 h window, so the customer still gets one call. A 401/403 pauses the order as today, `failed`; the probe sends it later.
6. **An order TeleSMS already has a state for is never posted again by the step.** `sent` → `next` "Already posted"; `queued`, `waiting` (only if not taken) or `paused` → `next` "Already queued"; `skipped:*` → `next`; `failed:*` and `gave_up` → `failed` (Resend on /order-encode/telesms stays the way to post them again).
7. **Page switch off:** the step's own record marks the order, and `send()` accepts that order on an off page. Nothing else changes for off pages: no state, no automatic send.
8. **A saved destination in TeleSMS order format** posts `payload()` to its own link (as given, no path added), with the Order JSON headers. Success is 2xx with `status` `accepted` or `duplicate`, and `ignored` is a skip. An order with no valid phone or no name is skipped, because the contract needs them. Its guard is `flow_webhook_sends`, not `macro_output_telesms`, which belongs to the built-in TeleSMS.
9. **Order JSON has no skip rules:** the order is posted as it is, and the flow author places the step. Blank fields are `null`; `details` is `{}` when there is none.
10. **Test tab:** it never posts and writes no record. With no row in the test run (Upload to macro saves nothing in Test), the note says "(no order row in this test)" and lists every field of the format. A missing destination is `failed` in Test too.
11. **Destination missing** at run time: `failed` "Destination missing". Publish is refused when a Webhook step has no destination or one that no longer exists. A draft still saves.
12. **Replies switched off** (`BotcakeOutbox::enabled()` false): `next` with the same note as Upload to macro and Encode order, nothing posted.
13. **Limits:** name 1–60 characters, link up to 500, key 8–500 printable characters with no spaces, at most 20 destinations.
14. **The answer's reason:** only a string `message`, `error` or `reason` of a JSON answer, with whitespace folded and anything but letters, digits and ` _.,:()-` removed, at most 80 characters. Nothing else of the body is kept or shown.
15. **A "sending" record older than 2 minutes** (a crash between the claim and the answer) may be taken again. A crash after the receiver took the order can then post it twice; `external_id` lets the receiver drop the copy.
16. **The connection is pinned** (`CURLOPT_RESOLVE`) to the first address the send-time check passed, so a DNS change between the check and the connection cannot reach an inside address. A link with an IP is not pinned (no look-up).
17. **Sequence steps:** the Webhook step works there with the same rules (same engine).

## Migrations

- `2026_11_29_100000_create_flow_webhook_sends_table.php`: creates `flow_webhook_sends`. **Additive only**: a new table, `if (Schema::hasTable(...)) return;` on a second run, `down()` drops only that table. No change to any existing table. Destinations need no migration (rows in the existing `page_settings`).

## Tests

**Red, watched before the code** (the 4 new files on 0c9c0cce app code): 39 tests, 39 errors, 0 assertions.
- `Error: Class "App\Services\Chatbot\WebhookHosts" not found` (13: the destinations and builder files, whose fake resolver extends it).
- `FileNotFoundException: File does not exist at path …/2026_11_29_100000_create_flow_webhook_sends_table.php` (26: the engine and migration files).
- There is no older behaviour to show: the type, the destinations and the record did not exist.

**Revert-proof:** with the build in place, two lines of `TelesmsOrders` were taken out: the off-page check for a step order (`&& !WebhookSends::byStep(...)`) and the `waiting → queued` claim. `--filter s_321_3` gave 10 tests, 6 failures:
```
S-321.3.4: -'sent' +'skipped:page_off'
S-321.3.3, 3.5, 3.6: -'sent' / -'failed:422:customer_phone' +'waiting'
S-321.3.1, 3.2: Failed asserting that actual size 0 matches expected size 1.
```
Restored: green.

**Found after the first green, fixed in 967a978b:** the editor's summary line for the step had a raw line break inside a JavaScript string, which would stop the whole editor script. PHP tests that read the rendered page did not see it. New test `test_s_321_2_6_the_rendered_editor_script_is_valid_javascript` renders the editor and runs `node --check` on each inline script (skipped when node is missing, as the 237 editor tests do). It was red on ba746a43 (`SyntaxError: Invalid or unexpected token` at the summary line) and is green on the fix.

**Green on the branch:**
- The 4 new files: 40 passed (375 assertions).
- `--filter Telesms tests/Feature`: 108 passed (904 assertions).
- `tests/Feature/OrderEncode`: 1351 passed (4593 assertions), run before the editor guard test was added (the full suite below has it).
- `tests/Feature/Chatblast` and `tests/Feature/PageSettings`: 2546 passed, 2 skipped (80615 assertions).

**Test changes to fix the harness, not the rule:**
- The rendered-editor text check uses `assertSee(…, false)`, because the text has apostrophes, which `assertSee` escapes.

**Full suite, base 0c9c0cce vs branch:**

| Run | Tests | Assertions | Failures | Skipped | Time |
|-----|-------|------------|----------|---------|------|
| Base 0c9c0cce (separate detached worktree, the same vendor; removed after) | 6835 | 110769 | 3 | 15 | 20:47 |
| Branch 967a978b | 6875 (+40, the 4 new files) | 111144 | 3 | 15 | 21:38 |

The same 3 known failures on both, no new ones:
- `ExampleTest::test_the_application_returns_a_successful_response`
- `ItemTableFitScriptTest::test_every_catalog_column_id_has_a_minimum_width_and_a_place_in_the_drop_order`
- `SharedPagesBasePinTest::test_S_42_4_… with data set "/owner/private"`

## Cases

See `## Slice 321` in `qa/stories.md`. In brief, 40 tests:
- S-321.1.1–1.5;
- S-321.2.1 (×2), 2.2, 2.3, 2.4, 2.5, 2.6 (×3);
- S-321.3.1, 3.2 (×3), 3.3, 3.4 (×2), 3.5, 3.6, 3.7;
- S-321.4.1, 4.2, 4.3, 4.4 (×2), 4.5, 4.6, 4.7;
- S-321.5.1 (×2), 5.2 (×2), 5.3;
- S-321.6.1, 6.2, 6.3.

## Set-up

Nothing to set for the step to exist. After deploy, run `php artisan migrate` (one new table).

**Add a destination** (CEO): Chatbot → Page settings → **Webhooks** (`/chatbot/webhooks`). Under "Add a destination", fill in:
- **Name**: what the flow editor shows.
- **Link**: https only, and its host must resolve to a public address.
- **Format**: Order JSON, or TeleSMS order for another TeleSMS-contract receiver.
- **Key**: sent as `Authorization: Bearer <key>`.

To edit, change the fields and press **Save**. A blank key keeps the old one. Delete wipes the key; a step that still names the destination then goes `failed` "Destination missing". The built-in TeleSMS is read-only there; its link and key are `TELESMS_URL` and `TELESMS_ORDER_FEED_KEY`.

**Move a page from the automatic TeleSMS send to the step**, one page at a time:
1. In the page's flow, add a **Webhook** step with destination **TeleSMS** where the order should go. On Likha, the owner's placement is after **Encode order** with "Wait for the result (and Astra)": wire both its `next` and its `timeout` to the Webhook step. Wire the Webhook's `failed` to whatever should follow a failed post. Publish.
2. On the page settings grid, set the page's `telesms.order_calls` to **off**.
3. Check `/order-encode/telesms` and the page's Chats: the step's line reads "Webhook step nX → sent (TeleSMS), row N".
- Order matters only a little: between steps 1 and 2 both paths are on, and the guard still makes one post per order (S-321.3.2).
- To go back, set the switch on again. The step can stay; an order is still posted once.

## Merge danger

- **A page with the switch on and a Webhook TeleSMS step:** the step posts the order when the run reaches it. That can be earlier than the 319 send would have been, for example a step placed before Encode order, or the Encode order wait timing out. TeleSMS keeps only the first copy, so placement decides which address it gets. Exactly once still holds.
- **Incepxion has no "wait for the result" (spec 315).** There, a step right after Encode order posts the row before the encode result. Keep Incepxion pages on the automatic send (switch on, no step) until 315 is ported, or place the step later, for example in a sequence step after a delay.
- **`send()` answers carry a `code` key now.** No caller read the exact array before; `SendOrderToTelesms` reads only `result`.
- **`telesms:orders-recheck-skipped` still skips pages whose switch is off**, so a step order on an off page that was `skipped:invalid_phone` is not re-queued by it. Resend on /order-encode/telesms does not cover `skipped:*` either.
- **The step's record for TeleSMS** keeps the step's own outcome (for example `retry`); the order's TeleSMS state is still `macro_output_telesms` and the /order-encode/telesms page.
- **Outbound calls from the flow worker:** a saved destination is a synchronous post of up to 10 s (plus the DNS look-up) inside the run, on the worker that runs the flow. A slow receiver slows that customer's run, not others.
- **The editor reads `webhooks` from the graph JSON.** An older cached editor page without it shows no destinations until reloaded.
- **Merging into a line without 315** (like Incepxion) conflicts on `FlowGraph::ports`, `cleanConfig`, the editor's `ports()` and `LABEL`, and `ChatbotEvents`; the Incepxion branch shows the resolution.

## Incepxion port

`release/incx-321`, cut from c849243a (Incepxion's live line), worktree `C:/mira/mira/projects/likha-incx321`, vendor copied with robocopy (the same `composer.lock`).

- The 4 Likha commits were cherry-picked: c8d9d2a6 (docs), 67fe84ac (tests), 932c6e86 (build), a193f6a0 (editor fix). Then one adaptation commit, 03cd9a6c.
- Conflicts, all from the missing spec 315 (Encode order's "Wait for the result"), resolved by keeping Incepxion's lines and adding only the Webhook lines:
  - `FlowGraph::ports`: Incepxion's `'sheet', 'encode_order', 'upload_macro', 'encode_macro'` arm gets `'webhook'`.
  - `FlowGraph::cleanConfig`: Incepxion's `encode_macro` config stays as it is; the `webhook` line is added.
  - The editor's `LABEL`, `PORT_LABEL` and `ports()`: Incepxion's lines, with `webhook` added; no `timeout` label.
  - `ChatbotEvents`: no `encode_wait` line; the `webhook` line is added.
- Adaptations (03cd9a6c):
  - The editor help no longer says to place the step after "Wait for the result". It says that Encode order runs in the background here, so a step right after it posts the row before the encode result.
  - Tests: the graph helper's Encode order has no wait and no `timeout` wire.
  - S-321.3.2 on the real runner is now "Upload → Encode order (background) → Webhook: one POST at once, and the encode result adds none".
  - The builder tests expect Incepxion's ports line and no `timeout` port for Encode order.
- No redesign was needed. The step reads only `Upload::ofRun`, `LiveOrder::openRow` and the 319/320 `TelesmsOrders`, which Incepxion has.

| Run on `release/incx-321` | Tests | Assertions | Result |
|-----|-------|------------|--------|
| The 4 new 321 files | 40 | 373 | OK |
| `--filter Telesms tests/Feature` | 108 | 904 | OK |

Incepxion's full suite was not run (the spec asks for the 321 tests and the Telesms filter there).
