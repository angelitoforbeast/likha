# Spec 321: a Webhook step in the flow builder

**Project:** Likha (also Incepxion, same code).
**Shape:** build · **Weight:** architectural (new node type, editor UI, saved destinations) · **Risk:** high (outbound HTTP with a secret; customer data leaves the system).

Save this text as `docs/specs/321-flow-webhook-step.md` in your first commit, with `docs/specs/321-flow-webhook-step.result.md` beside it. Write `docs/plans/321-flow-webhook-step.md` before you build: the design, plus rulings for anything this spec leaves open.

## Background

Likha and Incepxion share one Laravel codebase. They have a chatbot flow builder:
- The engine is `app/Services/Chatbot/FlowEngine.php`. Node types are `start`, `end`, `condition`, `send`, `set`, `ai`, `clear_ai`, `sheet`, `encode_order`, `upload_macro`, `encode_macro` and `sequence`. The match is at about line 179.
- There is a flow editor UI. Find its blade and JS, and how a node type gets its config form, its ports and its Test-tab behaviour.
- "Encode order" can wait for its result (spec 315, `EncodeWait`).

Each new order is posted to TeleSMS for a confirmation call by `app/Services/OrderEncode/TelesmsOrders.php`:
- Its state lives in `macro_output_telesms`.
- The page switch `telesms.order_calls` turns it on per page.
- Specs 319 and 320 make it wait for the encode result, or 90 s for imports, with a backstop, and send exactly once.
- The URL and key come from env `TELESMS_URL` / `TELESMS_ORDER_FEED_KEY` (`config/telesms.php`).

The owner wants this sending available as a **step in the flow**. Then he chooses where in a page's flow it happens (for example after "Encode order" waits for its result), and the same step can later post orders to other systems ("flexible to any webhook").

## Stories (add `## Slice 321` to `qa/stories.md`)

- **S-321.1 Destinations.** The owner manages a list of webhook destinations on an owner/admin settings page. Find where similar global settings live. Each destination has:
  - a name;
  - a URL (https only, no private or local addresses);
  - a key, stored encrypted, shown masked, and kept when the field is left blank;
  - a format: **"TeleSMS order"** or **"Order JSON"**.
  A built-in destination "TeleSMS" uses the existing env URL and key and the TeleSMS order format. It is shown read-only.

  Storage: before adding a table, check the owner's rule "no new table unless needed". Look at the precedents: `page_settings` (page | provider | key | value | is_secret, with history rows) and any global key/value settings table. Prefer rows in an existing settings store. A small table is acceptable only for the per-send log of S-321.4, where the shape is truly different. Record the ruling.
- **S-321.2 The step.** The flow editor gets a step type **"Webhook"**. Its config is a destination, picked from the list. Ports: `next` on success or a skip, and `failed` when the post fails or is refused.
  - The step posts the run's order row: the same row "Encode order" and "Upload to macro" use in that run.
  - With no order row in the run, it goes to `next` with the note "No order row", and posts nothing.
  - In the Test tab it never posts. It shows "Test: would post order <ref> to <destination>" and the field names it would send.
- **S-321.3 TeleSMS format.**
  - The body is exactly `TelesmsOrders::payload()`, posted through the existing send path.
  - It uses the same `macro_output_telesms` guard, so an order is posted once whichever path fires first: the automatic send, the backstop, the import release, or this step.
  - When the step runs while the row is still 'waiting' (spec 319), the step releases it now; the encode result is the flow author's choice of placement.
  - When the page's automatic switch is off, the step still works for that page. This lets the owner move pages to the step one by one: switch off and step on.
  - TeleSMS's "duplicate" answer counts as success.
- **S-321.4 Order JSON format.**
  - A generic POST of the order: external_id, source site, page/shop name, customer name, phone (website form), item, cod_amount, province, city, barangay, address, details (the same ITEM/PRICE/QUANTITY lines as TeleSMS), and ordered_at (ISO 8601, Manila).
  - Headers: `Authorization: Bearer <key>` and `Content-Type: application/json`.
  - Timeout 10 s.
  - One try in the step. A failure goes out the `failed` port and is recorded.
  - Each (order row, destination) is posted at most once on success. A record of sends keeps the state, the HTTP code and the time, never the body.
  - The response body is untrusted: read the status code only, plus at most a short, cleaned reason.
- **S-321.5 Safety.**
  - Only http**s** URLs are allowed. Hosts resolving to private, loopback or link-local ranges are refused, both at save time and at send time.
  - Redirects are not followed.
  - Keys are never logged or shown.
  - The editor never exposes a key.
  - Only owner/admin roles can manage destinations, following how the code already gates settings pages.
- **S-321.6 Unchanged.**
  - The automatic sending (specs 314, 319 and 320) works exactly as now for pages with the switch on.
  - Existing flows and node types are unaffected.
  - A flow saved with a Webhook step whose destination was later deleted goes to `failed` with "Destination missing".

**Tests.** One failing test per case first, named with its case ID, at the real seams: the FlowEngine node, the HTTP fake, the destinations controller, the editor's rendered config, and the guard. Watch each one go red before the code. Include S-321.3 with both paths firing (the automatic send and the step) giving exactly one POST.

## Incepxion port (after Likha is done)

Incepxion's own line is live at c849243a. It lacks specs 312, 315, 317 and 318, so "Encode order" waiting may differ there.
1. Create the worktree with `git -C C:/mira/mira/projects/likha worktree add -b release/incx-321 C:/mira/mira/projects/likha-incx321 c849243a`.
2. Copy vendor with `robocopy.exe <src> <dst> /E /NFL /NDL /NJH /NJS /NP /MT:16`. Never link it.
3. Cherry-pick and adapt the 321 commits. Run the 321 tests and `--filter Telesms tests/Feature` there.
4. Push `release/incx-321`.
5. Record the counts in the result under "Incepxion port".

If the port needs real redesign, stop and report.

## Constraints

- **Decided by the owner, not to be reopened:**
  - It is a flow step.
  - It is flexible to any webhook.
  - TeleSMS is the first destination.
  - The automatic sending stays, so nothing changes until he moves a page.
- Make a migration only where needed. It must be additive only, and the result must say so.
- Commits carry no co-author, session or generator lines. Comments explain the reason and name no people and no decision ids.
- No commands that start with an environment variable.
- Push only `feat/321-flow-webhook-step` and `release/incx-321`, plainly. Don't push main, don't deploy, don't open a PR.
- Run the full suite on base 0c9c0cce and on the branch, one at a time. For the base, use a detached worktree with vendor copied in, and remove it after.
- At most 2 tries per step. This is a large job. If it turns out much bigger than this spec, for example if the editor UI needs a redesign, stop after the plan and write what you found in the result.

## Done when

- S-321.1 to S-321.6 pass, with tests named after their cases and the red lines recorded.
- The full suite adds no new failures, with both counts recorded.
- The Incepxion port is pushed, with its counts.
- The result has the rulings, the migration list, the set-up steps (how to add a destination and how to move a page to the step) and the merge danger.
- Both branches are pushed. Progress ends with "result updated: done".
