# Plan 338: buttons that always show and work, with or without "Wait for the reply"

Design only. No product code or test is written. Spec: `docs/specs/338-buttons-without-wait.md`. Code read at `1c935051` (Likha), `e8d6ab00` (Incepxion, read-only) and `0e1646cb` (Forbeast, read-only). No test was run because vendor isn't in this folder.

Labels: **confirmed** = read in the code or in a named test (the test was read, not run). **likely** = follows from the code, but one link wasn't read. **unconfirmed** = no evidence in the repo. Line numbers are Likha's. Short names: `Engine` = `app/Services/Chatbot/FlowEngine.php`, `Graph` = `FlowGraph.php`, `Runner` = `ChatbotRunner.php`, `Outbox` = `BotcakeOutbox.php`, `Event` = `app/Jobs/HandleGatewayEvent.php`, `editor` = `resources/views/chatbot/editor.blade.php`.

## 1. Recommendation

Three small releases per site. Each can be reverted to the one before it.

| Release | What changes | What staff see | What a tap does |
|---|---|---|---|
| **1. Show** | Editor only. R1, every button and quick reply on the card, and a message that names any wire that was removed | With Wait off, each button is a row on the card with **no connector** | Exactly what it does today |
| **2a. Read** | Server only. It understands a signed reference in a tap, checks it and follows it. **It never sends one** | Nothing new, except the new Publish check (it can't apply to a Wait-off button until 2b) | Exactly what it does today, because no message carries a reference yet |
| **2b. Turn on** | Messages carry the reference. The connectors appear on Wait-off cards. The 640 cut moves (R7) | Every postback and quick reply has an exit. Publish says what isn't followed | Follows the exit of the exact message (R4, R5), within the limits in section 4 |

Release 1 alone meets the owner's literal rule: staff can always add a button, and it always shows. Nothing on the card can be connected until it works.

2a must be live on a site, with its queue workers **and** send pools restarted, before 2b goes out there. Two reasons:
- **Going back:** 2b can go back to 2a without breaking taps on messages already sent.
- **Mixed code during a release:** an engine on the new code can hand a message to a pool still running the old code. The old `wire()` removes only `cut` from a button (`Outbox:38`, confirmed). It also doesn't cut the text to 640.

No table, column, migration, setting, package, job, scheduled task or gateway change. Nothing is written to the database per message sent.

### Rulings needed before 2a (release 1 needs none)

| # | Conflict or choice | Recommended |
|---|---|---|
| D1 | **R4 against R8.** If a Wait-off button leads straight to an order step, following it would create an order because of this change | R8 wins. Publish blocks that path and names the button and step. Staff put a Wait step between them. The server checks again at the tap |
| D2 | **R4 against R6, Wait-on step in the main flow, tapped after its wait ended.** S-229.8.2 and S-237.2.6 say "a new message" | R6 wins. Those tests keep their expected results |
| D3 | **R4 against R6, Wait-on step sent by a sequence.** Staff could connect its exits since 237, but they never worked. After 2b they would work on new messages, without a new Publish | R4 wins. This is the setup staff reported. Before 2b, list the published flows this affects (section 9) |
| D4 | **Product limit for the owner:** a button in a sequence message can lead to messages, conditions, fields, Clear AI memory, sequence steps and End. It can't lead to a step that waits, uses AI or writes an order | Accept for now. The button is still added and shown, and the customer's next typed message goes to the main flow. Anything more means changing how runs resume (section 4.2) |

D1 to D3 are for the reviewer. **D4 is the one question for the owner.** It's needed before 2b, not before release 1.

## 2. What the code does today

| # | Fact | Evidence |
|---|---|---|
| F1 | Adding a postback or quick reply, or changing a button's type, turns Wait on. Turning Wait off never removes a button | confirmed, `editor:635, 658, 674-675, 702` |
| F2 | A Wait-off send step has only the `continue` port on both sides, and saving refuses any other wire. So **no saved graph can have a tap wire on a Wait-off step today** | confirmed, `Graph:61, 152`; `editor:216`; `ChatbotButtonPortsTest` S-237.1.5 |
| F3 | Done removes the wires of ports that no longer exist, without saying which | confirmed, `editor:1001-1002` |
| F4 | `resumePoint()` clears `__wait` **before** it checks which flow it belongs to. Clearing it also deletes the skip timer and the "not delivered" mark | confirmed, `Engine:134-135`; `CustomerFields::clear` |
| F5 | A run skips `resumePoint()` only when it resumes after the AI or a send, or when a sequence started it | confirmed, `Engine:52-57` |
| F6 | **A tap on a Wait-off message doesn't always start from Start.** If the customer is waiting at another step of the main flow, the tap is the answer to *that* step: its title is saved in that step's field. If the payload matches, it even takes that step's button exit | confirmed, `Engine:127-171` |
| F7 | A sequence step never waits. It ends the run and records that | confirmed, `Engine:471-474` |
| F8 | The next message always runs the flow the page (or the customer's ad group) uses now | confirmed, `Runner:62`; `ChatbotPage::flow` |
| F9 | The AI, encode and Botcake send resumes drop the run if that current flow isn't the ticket's flow ("the flow changed"). The skip timer does the same | confirmed, `Runner:262-264, 163-165` |
| F10 | Main-flow AI uses the pool when the pool is alive. Sequence AI doesn't. Botcake replies use the send pool. Gateway replies are sent directly | confirmed, `ChatbotAiQueue::async`; `BotcakeSendQueue::async` |
| F11 | A run with a chat and no `startedBy` sends as RESPONSE. A sequence step sends as UPDATE | confirmed, `Outbox:66` |
| F12 | Upload to macro prevents duplicates **only within one run**. Two runs can insert two order rows | confirmed, `Upload.php:35, 78-84` |
| F13 | Step ids are reused: a new step gets the highest number + 1, so deleting the last step frees its id. Duplicating a step copies its button ids | confirmed, `editor:545, 1005-1009` |
| F14 | Button ids are random, 8 characters. They're given when a button is added or a graph is loaded, and saved at the next save. The server never makes them | confirmed, `chatbot-buttons.js` `newId`, `withIds`; `Graph:262` |
| F15 | A Set step with "clear all" also clears `__wait`. Sequence pins and `__ai_since` stay | confirmed, `CustomerFields::clearAll` |
| F16 | Only a chat with `payload.source = gateway` can be a tap. Botcake's webhook can put up to 50 of its own params in the payload and doesn't remove `source` or a param named `_tap` | confirmed, `Runner:104-111`; `BotcakeChatController:146-155`; S-237.2.8 |
| F17 | The stored reply is also used to send again: the failover sends `reply->content` through Botcake, and the heal command replays it to the gateway with its old `client_ref` | confirmed, `GatewayFailover:346-348`; `ChatbotHealSendConfirmations:56-58` |

F4 and F8 together answer the question about `flow:node`:
- **If a sequence flow's graph is simply run for the tap,** `resumePoint()` clears the customer's main-flow wait and its timer. A customer halfway through the order form loses their place.
- **If that run parked `<sequence flow>:<node>`,** the next typed message would run the main flow. `resumePoint()` would clear that wait and start from Start. The answer is never saved to the step that asked for it.

So the tap must not go through `resumePoint()`, and **a path in a sequence flow must never park a wait**.

## 3. Question 1: how a tap knows its message

### Options

| | (a) Signed reference in the payload | (b) Save recent buttons per customer | (c) Use a message id from the gateway |
|---|---|---|---|
| Finds the exact message's step and button | Yes: flow, sequence, step and button | No. The same payload in two saved buttons still looks the same. `chatbot_replies` already has flow, node and content, but has the same problem | No. A tap carries no id of the tapped message |
| What comes back | The gateway sends the site's payload to Meta unchanged and returns the payload it gets (confirmed: `Outbound:778-789`, `OutboundMessage:139-154`, `EventNormalizer` `tapPayload`; S-049.3.1, .2 and .7). Meta returning the same text: **unconfirmed** live | The payload only | `quick_reply_payload`, `postback.title/payload` and `mid`. `reply_to_mid` is read only from `message.reply_to`, never from a postback. `send_status` has `message_ids`, which the site doesn't keep (`Event:86`). Nothing in a tap points back to them. Whether `postback.mid` is the tap's own id or the tapped message's is **unconfirmed** |
| Database writes | None per message sent | One per message sent, about 94,000 an hour on one site | Saving `message_ids` for every send, and it still can't match a tap |
| Tampering and privacy | The server checks the signature and the current graph. No name, phone, PSID or order data in it | Server-side | Not applicable |
| Old messages | No reference, so today's path | Not recorded, so today's path | Not applicable |
| Verdict | **Use this** | Rejected: can't meet R5 | Rejected: can't meet R4 or R5, and would need more than exists today |

Option (a) needs no new table or column, so the spec's stop condition doesn't apply.

### The format

```
<staff payload>#b1.<flow id>.<sequence id, or 0>.<step id>.<button id>.<signature>
ORDER_NA#b1.41.7.n12.k3f9a0xz.<32 hex characters>
```

- **Signature:** the first 32 hex characters of HMAC-SHA256 over `site|page id|PSID|flow|sequence|step|button`. The key is derived from the app key with its own context text. This is the same approach as Forbeast's `PostbackPayload`. `site` is the existing `ChatbotSequences::site()`, a hash of `app.url`.
- **Binding:** the page and the PSID are in the signature but not in the text, so a reference copied to another customer, page or site fails. If the app key is empty, no reference is sent.
- **The sequence id** says which sequence sent the message. The same flow can be both a page's main flow and a sequence step. It also selects the customer's saved ad group for that sequence (`AdGroups::forSequence`), so prices don't change between the message and the tap.
- **Wait isn't in the reference.** The server reads it from the current published graph.
- **The gateway's own flows ignore it:** it doesn't start with `fb1.`, and the gateway doesn't run its own flows on a page an external system answers (confirmed: S-049.3.4; `Triggers:78`).
- **Trimming:** the gateway doesn't trim API request strings (confirmed: its `bootstrap/app.php:63`, `api/*`). The site trims the whole payload when it arrives. With a reference at the end, a staff payload's own trailing space is no longer at the end, so the clean payload is trimmed again after the reference is removed. This keeps S-237.2.9 working.

### Length

- The reference is at most 83 characters with 10-digit ids. Publish blocks a payload over 900 characters on a Wait-off button that's connected. The form shows the same note. Other payloads aren't blocked (R6).
- If payload plus reference would be over 1,000, the button is sent with its payload only, and its tap does what it does today. So a connected Wait-off button can't be published in that state. An old, long payload on a Wait-on step can be, and keeps today's behavior.
- 1,000 is the limit the gateway enforces, counted in characters (confirmed: `MessageRules::payload`, `ProcessMetaWebhook:56`). Whether Meta counts characters or bytes is **unconfirmed**. A long payload with many accents or emoji is the only case it could matter for, and that needs a live test.

### Where it's added, removed and checked

1. **Added:** `Engine::taps()` puts the finished reference in a server-only `ref` key on each postback and quick reply with a valid id. `Outbox::wire()` adds it to the payload **only where buttons are sent**, and always removes the key. The key survives in the queued messages, so both pools work. Links never get one.
2. **Not recorded:** `Outbox::recordRow()` removes `ref` before it saves the reply, so `content` stays the same as today. Failover and heal send the buttons without a reference if they use that content. The gateway returns the old send for a repeated `client_ref` even if the body is different (its 049 result says so; its controller wasn't read for this).
3. **Removed on arrival:** in `Event::message()`, which runs in the job, not only in `fields()`. A job that was queued before 2a is then cleaned as well. The staff payload goes back into `payload.postback` or `payload.quick_reply`, and the reference goes into `payload._tap`. A missing title then falls back to the clean payload. Any correctly shaped reference at the end is removed, even if its signature is bad. It's only removed once.
4. **Checked:** in `Runner`, just before the run, and only when `payload.source` is `gateway`. The check uses the stored page id and PSID. Because of F16, a Botcake param named `_tap` still needs a valid signature to do anything. The run then reads the current flow, sequence, step, button and wire.

The customer's text, AI memory, conditions, Inbox, order conversation and Results use the title or the clean payload, never the reference. `payload._tap` is internal. The views don't show it (confirmed for the Inbox, which reads named keys: `Inbox:438-445, 535, 598`).

**On Forbeast's side,** the full payload is in its own message rows and webhook events, as site payloads are today. It has only internal ids and a signature.

## 4. Questions 2 to 5

### 4.1 Which path a tap takes

The customer's run lock, the LAST_CHAT check, and the paused, too-old and page On checks all happen first, as today. Then:

1. **No reference, or a bad one:** today's path, with the clean payload.
2. **Valid reference to the step the customer is waiting on now** (same current flow, Wait still on): `resumePoint()` as today, including `save_to` and asking again if the question wasn't delivered. The exit is matched by **button id**, not payload. If that exit isn't connected, or the button is gone, it leaves by `reply`.
3. **Sent by the main flow** (sequence 0): followed only if the flow is still the one the runner chose for this customer, and that step still has Wait off.
4. **Sent by a sequence:** followed, with Wait on or off, only if the sequence still exists and is active, one of its **active** steps still runs that flow, and the flow is published. If that flow is also the customer's current main flow, it runs as main. Otherwise it runs as the sequence's flow.
5. **In cases 3 and 4**, the step must still be a Send step, the button must still be on it as a postback or quick reply, its exit must be connected, and the path must pass the check below.
6. **Otherwise,** today's path. A valid reference to a different step or button **never matches by payload** against the step the customer is waiting on. It leaves by that step's `reply`. This is the one difference from today's unconnected tap, and R5 requires it.

When a tap is followed, the run starts at the exit's target. `startedBy` stays null and `resumePoint()` isn't called. The first path entry is the tapped step, with its `tap_<id>` port, and the run starts with `tapped "Order na"`. A `tap_skipped` event says why a valid reference wasn't followed ("the sequence is paused", "the path reaches AI step n9"). It only has ids and fixed text.

### 4.2 Question 2: what each step does

**The main flow keeps its normal rules. A sequence's flow can follow only paths that finish in one run.** The whole path is checked **before anything is sent**. Stopping halfway could leave a customer with "Your order is placed" but no order.

The check starts at the exit's target and follows every wire, whichever way a condition would go.

| Step on the path | Main flow, direct tap | Sequence's flow |
|---|---|---|
| Send without Wait, Condition, Condition + Set field, Clear AI memory, End | Runs | Runs |
| Set field | Runs. If the customer is waiting on another step, a path with "clear all" isn't followed (F15) | Runs. A path with "clear all" is never followed |
| Send with Wait | Asks and waits as usual. The check stops here, because later steps need the customer's reply | Not followed (F4, F8) |
| AI | Uses the pool and resumes normally: the flow is the same (F9, F10) | Not followed. A pooled answer would be dropped (F9), and waiting for it would hold a reply worker |
| Upload, either Encode order, Sheet, Webhook, or any step with "Counts as an order" | Not followed unless a Send with Wait comes first (R8) | Not followed |
| Sequence: unsubscribe | Runs | Runs |
| Sequence: subscribe | Runs. Not followed if that sequence, or one it subscribes to, can reach an order step | Same |

- **Why Sheet counts as an order step:** it can be what starts an order's encoding (`Engine::sheet`, `FlowHook`).
- **Why subscribe is checked:** otherwise a tap could create an order later, through a follow-up. The check uses cached sequences and flows and remembers what it has visited. If it reaches 50 flows, the path isn't followed.
- **Main-flow path with "clear all" while the customer isn't waiting:** it runs as staff set it up. It may clear customer fields, as the same step does today.

Other effects:
- **Next typed message:** after a sequence path, it continues any main-flow wait that was already open. If there wasn't one, it starts the customer's current main flow from Start. After a main-flow path that reached Wait, it answers that new question.
- **AI memory:** the tap is the customer's turn, shown as its title, as today (S-229.9.4). The messages sent follow "Show this message to the AI". Clear AI memory works as usual.
- **Results and replies:** the replies belong to this chat, flow and step, with `sequence_id` left empty. If it were filled in, `sentSince()` could take the tap's reply for the scheduled step's message and skip that step (confirmed, `ChatbotSequences::sentSince`). `MarkChatbotReplied` still counts the tap as the customer's reply to earlier messages. Tags come from the tap run's own templates.
- **Inbox:** the title as the customer's message, the run and its start reason, and the replies. Never the reference.
- **Reply window:** RESPONSE, because the run has a chat and no `startedBy` (F11). The tap counts as the customer's message, as any tap does today.
- **"Exit when the customer replies":** it happens before the run, as today (confirmed, `ChatbotInbound::afterStore`). This doesn't stop the button from working: a sequence the customer left can still own the message. A sequence staff **paused or deleted** does stop it, so pausing a sequence also stops its buttons.
- **Other scheduled steps:** unchanged. A tap doesn't move, send or finish a step. It shares the customer lock with them.
- **Page moved to Botcake between the tap's arrival and its run:** a sequence path doesn't use the Botcake reply pool. The pool would resume it in the wrong flow and drop the rest (F9). It sends directly instead, as replies do when that pool is down.
- **A button in a message sent by the tapped path:** in a sequence path, its reference keeps the same sequence id, so the next tap works by the same rules. In a main path, the sequence id is 0.
- **Ad group values:** a sequence path uses `AdGroups::forSequence` for that sequence. A main path uses `forCustomer`, as today. If the sequence has no saved group, `forSequence` saves one, as the first sequence step does today.

**Resuming a Wait or AI step in a sequence's flow isn't part of this.** It would mean choosing the flow differently in the runner's chat, skip, AI and send resumes, and in missed replies. It would also need a marker that separates this wait from one left over after a page changed flows. The old code would clear those waits after a release is reverted. It's possible without a table, but it's a larger change to how every customer's conversation continues. See D4.

### 4.3 Question 3: the customer is already waiting elsewhere

**Keep the open wait. Replace it only if the tapped main-flow path actually asks a new question.**

| Option | What happens to a customer in the order form |
|---|---|
| Clear the old wait | They lose their place even if the button only sent a price. Rejected |
| Today's behavior | "Magkano?" is saved as the form's answer and the flow goes on, possibly to an order. Rejected for taps we can follow |
| Always keep the old wait, even after a new question | The answer to the new question is saved in the order form. Rejected |
| **Keep it unless a new question is asked** | Use this |

- **Nothing new is asked:** the wait, its "not delivered" mark, its skip timer, the customer's fields and any open order row stay as they are. The tap's title isn't saved as the form's answer. This covers every sequence path.
- **A main-flow path asks a question:** that Wait replaces the old one, as a new Wait does today, with its own timer. Fields and order rows stay, except where a step on the path changes a named field. The place in the old form isn't kept, because `__wait` holds one value. **This is the remaining cost:** the next answer goes to the newest question, and later form text starts a new run. Keeping both would need a stack of waits.
- **A path that clears all fields isn't followed while the customer is waiting elsewhere.** That tap falls back to today's path, which can save its title as the waiting step's answer (F6). Publish says which paths this affects.
- **The AI or a send is still pending:** the runner returns `locked`, and the tap runs afterwards, as today (`Runner:44`).

### 4.4 Question 4: changes after the message was sent

Always use the **current published graph**, never a draft and never an old version. `chatbot_flow_versions` keeps only a limited number of versions, and an old one could have an old price or a removed order path. `BotConfigCache` has a 60 s lifetime and is cleared for a changed flow or sequence. The runner uses one graph for the whole run, until a pooled AI answer resumes it.

| Change | What the tap does |
|---|---|
| Republished, with the same step and button ids | Uses the new wire and content |
| Wire removed | Today's path, without matching by payload |
| Step or button deleted, button changed to a link, or a new button with the same title | Today's path. A reused step id isn't enough: the random button id must match too (F13) |
| Title or payload changed | Still follows the same button id |
| Wait turned on or off in the main flow | Off: follow. On: only if the customer is waiting on that step |
| Page or ad group now uses a different main flow | A main-flow message: today's path in the current flow. A sequence message can still be followed if its sequence is active |
| Page or bot is Off, or the customer is paused | No run, as today |
| Page moved between Bot 1 and Bot 2 on the same site | Still valid: the signature doesn't depend on the bot. Bot 2 running this gateway code is **likely**, not checked |
| Page now on Botcake | Gateway events don't run there (confirmed, `Event:152-156`). Nothing is followed |
| Page moved between Likha and Incepxion | `site` fails, so the reference is removed and today's path runs. This needs the two sites to have different `app.url` values or app keys. I didn't open `.env`, so that's **likely** |
| Page id or app key changed | The signature fails. Today's path, without an error |
| Flow unpublished or deleted | A sequence message: today's path. The main flow: whatever the page does today |
| Republished while the AI is answering a tap | Resumes in the new graph, as today. A direct tap path that reaches an order step can't be published, but a different part of the new graph might. This is a narrow remaining risk (section 10) |

A reference has no expiry. An old button uses today's content, and the path check runs again. An active sequence is needed for sequence buttons. Republish or remove the wire to change what an old button does. Pause the sequence to stop all its buttons.

### 4.5 Question 5: quick replies

- Spec 229 says Messenger shows quick replies only on the last message (decision 9). It gives no Meta source.
- That they disappear after a tap, or when a newer message arrives, is **unconfirmed** in the repo. The search found no Meta documentation for it.
- With Wait off and `continue` connected, the next message may go out right away. The bot can't promise that a customer will see them, and neither can R2, which is about the card.

Still allow them, and don't add a delay. When a step has quick replies and Wait is off, the form says:

> Quick replies can disappear when the next message arrives. If this step goes on right away, use buttons so the customer can still tap them.

The same sentence is in the Publish notice when `continue` is connected. It doesn't say Messenger always hides them. Reference, routing and double-tap rules are the same for both.

## 5. Double taps and orders (R8)

**Repeated event:** unchanged. The `mid` or event id still lets one chat in, across both gateways (confirmed: `Event:163-183`, S-237.2.7). Because the reference is removed after that check, it doesn't affect it.

**Two real taps on one button:** Meta could send two events, each with its own id. Whether it does is **unconfirmed**. A direct tap isn't run again when all of these are true:
- an earlier gateway chat from the same page and customer has the same valid reference;
- the two chats were received at most 60 seconds apart;
- that earlier chat has a `send` reply with status `sent`.

The second tap then gets a `tap_skipped` event and nothing more. It doesn't start the main flow. If the first reply failed, or the first tap couldn't run, the second tap still runs. After 60 seconds the same button can be used again. Two different buttons both run. The 60 seconds is a code constant, not a setting.

The check happens under the customer's lock. It reads a bounded set of the customer's chats from the last 60 seconds, using `botcake_chats_page_psid_id_index` as `ChatbotSequences::lastChat()` does, then `chatbot_replies` by `chat_id`, which has an index. It reads only for a direct tap, writes nothing and doesn't depend on the cache. It must not take a fixed number of rows without the time limit: several quick messages could hide the first tap.

`ForbeastWatch::rerunFailed()` copies the whole payload, including `_tap`, only when no reply was sent (confirmed, `ForbeastWatch:1020-1055`). Its copy still follows the exit, because the first one has no `sent` reply.

**Orders:** this limit isn't what stops duplicate orders. The path check is. Because F12 stops duplicates only within one run, a direct tap can't be allowed to reach an order step at all.

**What isn't covered:** a direct tap can run AI, Set fields or subscribe without sending a message. With no `sent` reply, a second tap within 60 seconds runs those again. Subscribe answers "already" while active, but Append could add the text twice. Also, if a send got no answer from the gateway, it may have gone out but be recorded as failed. The second tap would then send it again. That's the same trade-off as today: a lost reply is worse. Neither case can create an order.

## 6. Changes by file

### Release 1 (2 product files)

| File | Change |
|---|---|
| `editor` | Remove `tapAdded` and its message. With Wait off, show `continue`, then every button and quick reply as a row without a dot: `Order na · tap = normal message`. Links show `Site · link`. Wait-on cards keep their exits and show links as rows. Below the Wait box, when Wait is off and something can be tapped: "Wait is off: the flow goes on right away. A tap counts as a normal message: it answers the question the bot is waiting on, or starts the page's main flow." Add the quick reply note. Done works out which wires it removes and shows each one in its own message box, which autosave doesn't overwrite: `Removed wire: n2 "Order na" → n5`. Undo restores them |
| `public/js/chatbot-buttons.js` | `tapRows(items)`: every button and quick reply in form order, with its title (or "(no title)") and its port, or none for a link. `droppedWires(edges, from, ports)`. `needsWait` stays and only controls the note. The script link already changes with its content (`editor:180`) |

In release 1, turning Wait off really does remove the tap exits, so Done removes their wires and names them. Turning Wait on does the same for `continue`. From 2b on, changing Wait keeps every tap wire.

### Release 2a (8 product files)

| File | Change |
|---|---|
| `app/Services/Chatbot/ChatbotTap.php` (new) | Makes, splits and checks references (`make`, `split`, `read`), chooses the path (`route`), checks the whole path, including subscribed sequences (`blocked`), and finds a double tap (`repeated`). One place for everything that handles untrusted tap data |
| `app/Jobs/HandleGatewayEvent.php` | `message()` removes the reference and stores it in `_tap`. `_tap` is never copied from the incoming event |
| `app/Services/Chatbot/ChatbotRunner.php` | `handle()` only: read the reference, choose the path after today's checks, build the run with that flow and ad group, and check for a double tap. `skip()`, `resumeAi()`, `resumeSend()` and `resume()` don't change |
| `app/Services/Chatbot/FlowRun.php` | Next to `tap`, not next to Likha's `encodeWait`: `tapRef` (checked parts), `tapGo` (the exit to start from) and `tapSequence` (set only for a sequence path) |
| `app/Services/Chatbot/FlowEngine.php` | Start from `tapGo` without `resumePoint()`. With a valid reference, `resumePoint()` matches by button id. **It doesn't add references in this release** |
| `app/Services/Chatbot/FlowGraph.php` | `ports()` returns `continue` and the tap ports for a Wait-off step. Publish blocks a connected Wait-off button whose path isn't allowed in the main flow, or whose payload is over 900 characters. The text for an unconnected one stays "does not wait for the reply…" |
| `app/Services/Chatbot/BotcakeOutbox.php` | `wire()` adds and removes `ref`, and cuts a button's text to 640 only where buttons are sent. `recordRow()` removes `ref`, and cuts and marks the stored text only if that route got the buttons. Before 2b these change nothing |
| `app/Services/Chatbot/BotcakeSendQueue.php` | `async()` returns false when `tapSequence` is set |

`ChatbotFlowController` needs no change: it already calls `publishProblems()` and `publishNotice()` (`:234, 245`). For the path check, `FlowGraph` calls `ChatbotTap::blocked()`, as it already calls `WebhookDestinations`. A path that "clear all" makes conditional gets a notice, not a block, because it works when the customer isn't waiting.

`ChatbotSequences.php`, `ChatbotAiQueue.php`, `GatewayProvider.php`, both pools, `GatewayFailover.php`, `ForbeastWatch.php` and `MissedReplies.php` don't change. `GatewayProvider` already passes its route to `wire()`, and the other paths pass none.

### Release 2b (7 product files)

| File | Change |
|---|---|
| `FlowEngine.php` | `taps()` adds `ref` (using the run's sequence id, then `tapSequence`, then 0). `send()` stops cutting to 640 and keeps up to 2,000 characters |
| `FlowGraph.php` | Remove the "same payload" notice. The unconnected-button notice now names the buttons, and covers old buttons without an id. The quick reply notice appears when `continue` is connected |
| `editor` | `ports()` gives a Wait-off step `continue` and its tap exits. Rows with exits get dots. The form explains the path rules, the 900-character limit and the limits in sequences |
| `chatbot-buttons.js` | The 900-character note, only for a connected Wait-off button |
| `app/Http/Controllers/ChatbotFlowController.php` | Adds a notice, for a flow used by an active sequence step, for each connected exit that won't be followed there, with the button and step. Also gives the form the names of those sequences. Uses one query on sequence steps, on page load and Publish only |
| `app/Http/Controllers/ChatbotTabsController.php` | The Test tab checks the reference for PSID 0 against the chosen draft or published flow, then uses the same engine path |
| `resources/views/chatbot/test.blade.php` | A click also sends the reference. Typed text doesn't |

Sequence limits can't block Publish. A flow may also be a page's main flow, where Wait and AI are fine, or be added to a sequence later. Publish shows a notice for the flow's current sequences, the form shows the rules, and the tap check records why a path wasn't followed. **If the flow is added to a sequence after Publish, staff don't get a notice until the flow is next published.** That's a remaining gap.

### R7: the 640-character limit

Today `Engine:308-310` cuts the text before the route is known (confirmed). A Botcake page can get a text cut to 640 without its button. It only happens when variables make the text longer, because saving refuses a template over 640 with buttons (`Graph:276`).

From 2b on, a route that sends buttons gets and records at most 640 characters, and its record has `text_cut`. Botcake and gateway routes without buttons get and record up to 2,000. Quick replies without buttons were never cut to 640. Failover still uses the stored gateway message, so its Botcake copy stays cut, **as today**. Sending the full text there would mean storing text that wasn't sent, so I left it. The Test tab, which has no route, shows up to 2,000 characters. AI text (`ai_text`) doesn't change. If the reviewer reads R7 as covering failover too, leave the cut as it is today instead.

Moving the cut is safe only after every pool runs 2a. Otherwise an old pool could send 2,000 characters with buttons, and the gateway would refuse it.

## 7. Question 6: what else is affected

| Place | What happens |
|---|---|
| Card, outline, wires | Covered above. The outline sorts by `ports()` (`editor:476`), so the new exits appear in order |
| Server validation | Accepts tap wires on Wait-off steps from 2a. Still refuses links, unknown or badly formed ids, two wires on one port, and wires to the same step |
| Publish | Blocks, notices and their limits: above. Saving a draft isn't blocked by the new Publish checks |
| Undo, redo, Discard, Restore | The same snapshots. Ids are still added before the first snapshot |
| History and versions | Stored as graph JSON. An old version has old ports, and restoring it doesn't change messages already sent: their tap uses the published graph |
| Duplicate step, copy flow, template code | Duplicating a step copies button ids but no wires, and the step id is different. Copied flows have a different flow id. A template code sets the flow for a page and changes no graph or button (likely; its own code wasn't read) |
| Test tab | Same engine, reference and checks. It can't act as a sequence, be a Botcake route or check the double-tap limit |
| Conditions | **No condition reads the payload today** (confirmed, `FlowRun::vars`). They read `last_input` or the saved field, which are the title. Neither changes |
| Inbox, AI text, order conversation | Use the title. A missing title falls back to the clean payload |
| Results, reply times, MarkChatbotReplied | Use the existing fields. `sequence_id` stays empty for a tap reply. Results by graph version use the flow that ran |
| Missed replies | Never had a tap (confirmed, `MissedReplies:408`), so a missed tap still runs the main flow with its title. This doesn't change, so a replay doesn't follow R4 |
| Failover, retry, heal | Failover and heal use stored content without `ref`. Pool tickets keep `ref`, so a pooled retry keeps it until it's sent. Failover to Botcake has no buttons |
| Re-run after a failed send (watcher) | Copies `_tap` and checks it again. This is the only re-run that keeps it. Standby copies come from Botcake and have none |
| Botcake reply pool, sequence pool | Keep `ref` in the queued messages. `wire()` removes it. The gateway path adds it to the payload |
| Image flow | Images can have quick replies but not buttons. Its Botcake call to `wire()` has no route, so nothing is added |
| Chatblast | Doesn't use this flow engine's button messages. Its gateway messages go through `wire()` and have no `ref`, so they don't change (likely; the code for each one wasn't read) |
| Page check, problems panel | Use published graphs but not tap ports (confirmed by search). They don't change |
| Skip timers | The same for Wait-on steps. A direct path keeps the open timer unless it asks a new question |
| Gateway | No change. It already carries payloads of up to 1,000 characters, and removes keys it doesn't know (confirmed, `SendController::storedMessage`) |

### Tests whose expected results change

No other expected results are planned to change. If another test fails, stop and compare it with the rules first.

| Test | Release and rule | Change |
|---|---|---|
| `ChatbotButtonsEditorTest` `test_S_229_4_5_a_postback_or_quick_reply_turns_wait_on…` | 1, R1 | The old text and `tapAdded` are gone, and the Wait-off note is there. The `needsWait` values stay the same |
| `ChatbotButtonPortsEditorTest` `test_S_237_1_4_editor…` | 1, R3 | Checks which wires are removed, not the old one-line filter |
| `ChatbotButtonPortsTest` `test_S_237_1_5…`, row "a step that does not wait" | 2a, R2 | Moves to a happy case. The other seven refusals stay |
| `ChatbotButtonPortsEditorTest` `test_S_237_1_1_editor…` | 2b, R2 | The new `ports()` line. If release 1 changes that line, the test changes then, under the same rule |
| `ChatbotButtonPortsTapTest` `test_S_237_2_10…` | 2b, R5 | The gateway's payloads may differ only by a valid reference. Everything else in the body, and all the stored content, stays byte for byte the same |
| `ChatbotButtonPortsTest` `test_S_237_3_5_two_messages_of_one_step…` | 2b, R5 | No "first one's exit" notice. The **tap** test with the same number doesn't change: it covers payloads without a reference |
| `ChatbotButtonPortsTestTabTest` `test_S_237_3_2_page…` | 2b, R4 | The click also sends the reference |

S-229.2.7 keeps its 640-character gateway text and `text_cut`. S-229.4.5's Publish warning, S-229.8.x and S-237.2.1 to 2.9 also stay the same. Update the matching rows of slices 229 and 237 in `qa/stories.md`, so it says the same as the tests.

## 8. Stories and tests

Add slice 338 to `qa/stories.md` at build time. One test per case, named `test_S_338_<story>_<case>_…`. **Run each test on the code before its change, and see it fail for the reason in the last column.** A case marked "guard" passes on today's code. For those, break the new code on purpose once, see the test fail, then restore it. That keeps the guards from being counted as red tests.

Test files: `ButtonsWithoutWaitEditorTest` (1 and 2b, with node), `ButtonsWithoutWaitGraphTest`, `ChatbotTapRefTest`, `ChatbotTapMainTest`, `ChatbotTapSequenceTest`, `ChatbotTapSafetyTest` and `ChatbotTapSendTest`, all in `tests/Feature/Chatblast`.

### S-338.1 Adding a button doesn't turn Wait on (R1)

| Case | Release | Type | Given and expected result | Red because |
|---|---|---|---|---|
| .1 | 1 | happy | Add a postback, then a quick reply on another step, with Wait off → Wait stays off | `tapAdded` turns it on |
| .2 | 1 | happy | Turn Wait on, then off → the same buttons, titles, payloads and ids | guard |
| .3 | 1 | negative | The form never says "Wait turned on" | the text is there |
| .4 | 1 | edge | Change a Link to Postback → Wait stays off | `tapAdded` runs on a type change |

### S-338.2 Every button shows (R2)

| Case | Release | Type | Given and expected result | Red because |
|---|---|---|---|---|
| .1 | 1 | happy | Wait off, two postbacks and a link → three rows and no tap connector | the rows aren't there |
| .2 | 2b | happy | Wait off → `continue`, then an exit for each postback or quick reply, in form order, the same in JS and PHP | only `continue` |
| .3 | 1 | happy | Wait on → `reply`, tap exits and `skipped` as today, plus a row for the link | the link row isn't there |
| .4 | 1 | edge | A button with no title → "(no title)" | the row isn't there |
| .5 | 2a | negative | A wire from a link, an unknown id, or a badly formed id on a Wait-off step → refused | guard |
| .6 | 2a | happy | A wire from a postback on a Wait-off step → saved and reloaded | refused |
| .7 | 2b | edge | Three long titles at 390 × 844 → the rows shorten with no sideways scroll (markup; the real look needs a browser) | no exit rows |

### S-338.3 Continue and wires (R3)

| Case | Release | Type | Given and expected result | Red because |
|---|---|---|---|---|
| .1 | 2b | happy | A Wait-off step with a connected button → `continue` runs right after sending | the graph is refused |
| .2 | 2b | happy | Turn Wait on and off → every tap wire stays | off removes them |
| .3 | 1 | happy | A change removes `continue` or `reply` → the message names the step, exit and target | no message |
| .4 | 1 | negative | Delete a connected button → only its wire is removed, and it's named | no message |
| .5 | 1 | edge | Undo after a wire was removed → it comes back | guard |
| .6 | 1 | edge | Autosave finishes after Done → the removed-wire message is still there | no message |

### S-338.4 A tap in the main flow (R4)

| Case | Release | Type | Given and expected result | Red because |
|---|---|---|---|---|
| .1 | 2b | happy | Wait off, connected postback → its exit, not Start, as RESPONSE | Start |
| .2 | 2b | happy | The same for a quick reply | Start |
| .3 | 2a | negative | Wait off, exit not connected, customer not waiting → Start, as today | guard |
| .4 | 2a | happy | The path asks a question with Wait → the typed reply continues from it and is saved | a direct tap isn't followed |
| .5 | 2a | happy | The path reaches a pooled AI step → the answer resumes it in the main flow | not followed |
| .6 | 2a | edge | Wait on and the wait has ended, with a valid reference → a new message, as in S-237.2.6 (D2) | guard |
| .7 | 2b | happy | Test tab, draft and published → a click follows the exit, and typed text doesn't | no reference is sent |
| .8 | 2a | edge | Waiting on that step → its exact button, and `save_to` gets the title | exit matched by payload |

### S-338.5 A tap on a sequence message (R4)

| Case | Release | Type | Given and expected result | Red because |
|---|---|---|---|---|
| .1 | 2b | happy | A sequence step's connected button → its exit in that flow, as RESPONSE, with empty `sequence_id` on the reply | main flow |
| .2 | 2a | happy | Text typed after that → the main flow from Start | not followed |
| .3 | 2a | happy | Waiting in the main flow's order form → wait, timer, fields and open row stay the same, and the next text answers the form | the wait is used up |
| .4 | 2a | negative | A path with AI, Wait or "clear all" → today's path and a `tap_skipped` event that names the step; nothing from the path is sent | no event |
| .5 | 2a | negative | Sequence paused or deleted, its step inactive, or its flow removed or unpublished → today's path and the reason | no event |
| .6 | 2a | edge | The customer's newest ad is in another group → the sequence's saved group is used | not followed |
| .7 | 2b | edge | A button in the tapped path's message → its exit, with the same sequence id | no reference |
| .8 | 2a | edge | Other scheduled steps keep their time and position; "Exit when the customer replies" works first, and the button still works | not followed |
| .9 | 2a | happy | A Wait-on sequence step → its exit is followed (D3) | main flow |
| .10 | 2a | edge | Page moves to Botcake before the run → every message on the path is sent, and no reply ticket is dropped | not followed |
| .11 | 2b | happy | A flow used by an active sequence has an exit to AI → Publish shows a notice with the button and step, and the form shows the rule | no notice |
| .12 | 2a | edge | The sequence's flow is also the current main flow → Wait and AI follow the main rules | not followed |

### S-338.6 The exact message (R5)

| Case | Release | Type | Given and expected result | Red because |
|---|---|---|---|---|
| .1 | 2b | happy | Two steps with the same title and payload → each tap goes to its own exit | no reference |
| .2 | 2b | happy | The same in a main flow and a sequence flow → each goes to its own | no reference |
| .3 | 2a | negative | Waiting at B, and A has the same payload but no wire → B's `reply`, not B's button exit | B's button exit |
| .4 | 2b | edge | Two messages in one Wait step with the same payload → the button that was tapped | the first one's exit |
| .5 | 2a | negative | Each part of the reference changed, and another customer's, page's or site's reference → today's path, no error | no reading of references |
| .6 | 2a | edge | A reused step id or a duplicated step → never the wrong exit | no reading of references |
| .7 | 2b | edge | Payload plus reference of exactly 1,000 characters works. At 1,001, only the payload is sent. Publish blocks a connected Wait-off payload over 900 | no reference |
| .8 | 2b | edge | No app key → no reference and no error | guard for the code that adds references |

### S-338.7 Old messages and changes (R6)

| Case | Release | Type | Given and expected result | Red because |
|---|---|---|---|---|
| .1 | 2a | happy | Payloads without a reference → today's result for Wait, `reply`, an unknown payload, and Start | guard, plus all 229 and 237 tap tests |
| .2 | 2a | happy | A postback or quick reply with a reference → clean payload and message, including with no title. The AI and Inbox never show it | stored as it arrived |
| .3 | 2a | edge | A gateway job queued before 2a that has a reference → cleaned when it runs | stored as it arrived |
| .4 | 2a | edge | A graph whose buttons have no ids → the body and the record are byte for byte the same | guard |
| .5 | 2a | happy | Republished with a different wire → the new target, never the draft's | not followed |
| .6 | 2a | negative | Step or button deleted, or button changed to a link, or replaced by one with the same title → today's path, never a different button | no reading of references |
| .7 | 2a | negative | Page Off, customer paused, or tap too old → no run; another page or ad group flow → today's path in that flow | guard for no run, new for the reference |
| .8 | 2a | edge | `save_to` and a title condition on a normal Wait reply → the same as today | guard |
| .9 | 2a | negative | Botcake params `source=gateway`, `postback` and `_tap` with a changed reference → not a direct tap | guard for the signature check |
| .10 | 2a | edge | Wait turned on or off, then republished → the current setting decides | no reading of references |

### S-338.8 Botcake pages and 640 characters (R7)

| Case | Release | Type | Given and expected result | Red because |
|---|---|---|---|---|
| .1 | 2b | happy | Botcake page, 700 characters after variables, with buttons → all 700 and no button, sent and recorded; the pools too | cut to 640 |
| .2 | 2b | negative | Gateway with buttons off → the same as Botcake | cut to 640 |
| .3 | 2a | edge | 700 characters and buttons, gateway with buttons on → 640 sent and recorded, with `text_cut` | guard; mutation in `wire()` and `recordRow()` |
| .4 | 2b | edge | A text of up to 640 and other messages → the Botcake body doesn't change | guard |
| .5 | 2a | edge | Failover's Botcake copy → its text is what the gateway record has, as today, with no buttons or reference | guard |

### S-338.9 No double sends or orders (R8)

| Case | Release | Type | Given and expected result | Red because |
|---|---|---|---|---|
| .1 | 2a | happy | One event twice, and through both gateways → one run | guard, with a reference |
| .2 | 2a | negative | Two events with the same reference within 60 seconds, first reply sent → one set of messages and one skip event, even with other messages between them and after a cache clear | today's path runs twice |
| .3 | 2a | edge | The first reply failed, or the second tap came after 60 seconds, or it's a different button → it runs | not followed |
| .4 | 2a | negative | Publish: a Wait-off exit reaches each order step, or "Counts as an order", on any branch, including a loop → blocked with the button and step; the draft saves | refused by saving, not by this Publish check |
| .5 | 2a | negative | The same graph, put in the database directly → nothing from the path is sent, and no order, sheet row, webhook or order event is made by the path | no reading of references |
| .6 | 2a | negative | A path subscribes to a sequence that can reach an order step, directly or through another → not followed, and blocked at Publish. At 50 flows, the check says no | no path check |
| .7 | 2a | happy | A Wait step before the order step → allowed; the tap alone makes no order, and the customer's reply runs the normal flow | not followed |
| .8 | 2a | edge | A tap while an AI answer or another run is pending → it waits, then runs once | guard, with a reference |
| .9 | 2a | edge | The watcher re-runs a failed direct tap → the same exit, once | runs Start |
| .10 | 2a | negative | Waiting elsewhere, and the path has "clear all" → the path isn't followed and its steps don't run. Publish shows a notice | no path check |
| .11 | 2a | edge | Waiting elsewhere, and the main-flow path asks a new question → the new wait and timer replace the old ones, with the same fields and order row | the tap answers the old question |

### S-338.10 Release and going back

| Case | Release | Type | Given and expected result | Red because |
|---|---|---|---|---|
| .1 | 2a | happy | A queued message with `ref` and 700 characters → 2a sends one valid reference and at most 640 characters where buttons are on | `ref` is sent as a key, and the text isn't cut |
| .2 | 2a | happy | 2a's engine → no reference, and the body is byte for byte the same as before 2a | guard |
| .3 | 2a | edge | A graph saved by 2b → 2a can save, publish and run it, and a tap on a message 2b sent is still followed | refused |
| .4 | 2b | negative | A failed, queued and recorded send → the stored content never has `ref` | guard for the code that adds references |

**The stories have 75 cases:** 17 in release 1 or 2b's editor and graph cases for R1 to R3, and 58 for tap behavior, sending, safety and release. Some use a data provider, so there will be more test runs than cases.

Also run, one file at a time, on each site: all `ChatbotButton*Test` files, `ChatbotWaitSkipTest`, `ChatbotSequenceEngineTest`, `SequenceHandoffTest`, `SequenceSafetyTest`, `SequenceDurabilityTest`, `ChatbotProviderTest`, `CustomerReachInboundTest`, `AdOpenWaitTest`, the failover, watcher, missed-replies, Upload and Webhook tests, and `tests/js/flow-editor.cjs` through the PHP tests that use it. Then run the chatbot tests and the full suite. Use local test databases only, never the MySQL on port 3306.

## 9. Likha, Incepxion and release

### Differences between the two

I compared the files, ignoring line endings. The number is the count of changed lines in the diff, not the size of a patch.

| File | Difference | Effect on this change |
|---|---|---|
| `FlowEngine.php` (18) | Likha can wait for the encode result (`EncodeWait`) | `steps()`, `resumePoint()`, `send()` and `taps()` are the same. Don't copy Likha's encode code or its import |
| `FlowGraph.php` (12) | Likha has the encode limits, its `timeout` port and its saved options | Change only the Send line in `ports()`, which is next to the encode line. Keep Incepxion's encode line. The path check follows the saved wires, so it doesn't need `timeout` |
| `FlowRun.php` (2) | Likha has `encodeWait` | Add the new fields next to `tap` |
| `ChatbotRunner.php` (13) | **It isn't the same, though the spec says it is.** Only the import and `resumeAi()` differ | Change only `handle()`. Keep each site's `resumeAi()` |
| `ChatbotSequences.php` (124) | Likha has the encode wait and resume | No change on either site |
| `editor.blade.php` (28) | The labels, ports, text and forms for the encode step, and one Webhook note | Change only the Send parts. Keep Incepxion's encode parts |
| `ChatbotAiQueue.php` (16) | Also different, though not in the spec's list: the encode timeouts | No change |
| `EncodeWait.php` | Only on Likha | Not used by this change |
| `qa/stories.md` (33) | Different slices | Add slice 338 by hand |
| `HandleGatewayEvent.php`, `BotcakeOutbox.php`, `BotcakeSendQueue.php`, `ChatbotTabsController.php`, `test.blade.php`, `chatbot-buttons.js`, and the button, wait and sequence tests that I compared | Same | The same change on both. The new file is also the same. |
| `ChatbotFlowController.php` (2) | Likha has help text for one more order variable (`order_missing`). Not in the spec's list | `publish()` and `edit()` are the same. Don't copy that help text |

Build each release on Likha first. For Incepxion, start a new branch from its live commit **at that time** (`e8d6ab00` today), and make the same small changes by hand or with `git cherry-pick --no-commit`. Read the whole diff, including parts that merged without a conflict. Check that it adds no `EncodeWait`, `encodeWait`, `wait_result` or `timeout`. Run every new red test on Incepxion's own code before the change, then the tests above. Review and approve it separately. Passing on Likha doesn't prove that it works on Incepxion.

### Release order

Each one needs its own go-ahead and follows the site's saved deploy steps.

1. **Release 1** on each site. It's only the editor, so there's no migration. Check it in a browser at desktop size and 390 × 844.
2. **2a** on each site. Restart the web process if that's part of its steps, every queue worker and all long-running pools, so each one loads the new code. Check the running code. Run the ordinary tap tests with a test customer.
3. Before 2b, someone with access runs a read-only, limited check for: flows with a connected exit on a Wait-on step and an active sequence step (D3), exits that won't be followed, and payloads over 900 characters. Show the reviewer how many there are and which flows. Check how many 2a pools and workers are running, and that no process still runs the old code.
4. **2b** on one site, then test with one staff page and test customer. Cover a postback and a quick reply, in both the main flow and a sequence; a late tap and two fast taps; the same title on two messages; the order form staying open; and a Botcake page. Then do the same on the other site. "One staff page" is where the live test is done. It doesn't limit 2b to that page: 2b affects the whole site. If that's too much, the reviewer must ask for a smaller rollout before the build, because there's no setting for it.

Browsers get the new JavaScript because its link has a content hash (confirmed, `editor:180`). An editor opened before 2b keeps its old page code. Draft version checks stop it from overwriting a newer save without asking (`ChatbotFlowController:208-216`), but if it's the first to save, its Done can remove that step's new tap wires. Ask staff to reload before they edit.

### Going back

| Go back | New messages | Messages with a reference that are already in chats | Saved graphs and queues |
|---|---|---|---|
| **2b → 2a** (normal) | No reference, so Wait-on taps and other taps work as they do today. Wait-off wires aren't followed | Still checked and followed, with the same limits | 2a can save Wait-off tap wires and send 2b's queued messages. The 2a editor doesn't show those wires' connectors. **Done on that step removes them and says which.** Ask staff not to edit those steps until 2b is back |
| 2a → release 1 **before 2b was ever live** | Today's behavior | None | Normal |
| **Anything older than 2a after 2b was live. Don't do this** | Today's behavior | The old code compares the whole text, so a tap on the Wait-on step that's still waiting leaves by **`reply`**, not its button's exit. The title is still saved. Other taps usually start from Start or answer the current wait. If the title is missing, the reference shows as the message | Published graphs still run, because the engine ignores unknown wires, but Wait-off tap wires can't be saved. Queued text over 640 with buttons can fail. The gateway removes the extra `ref` key |
| Release 1 → before it | The old editor, which turns Wait on again | No effect | Normal |

After 2b, **2a is the oldest safe version**, for as long as messages with a reference could still be tapped. Messages don't have an end date, so that doesn't expire. A problem in the reader itself has to be fixed forward, or by going back to 2a after checking that 2a doesn't have the same problem. There's no setting to turn it off. If someone has to go back further, stop new sends and empty the queues first, with separate approval. That still can't fix messages already in customers' chats.

## 10. Risks and what can't be tested here

| Risk | What limits it | What remains |
|---|---|---|
| A tap makes or changes an order | The whole-path check, including sequences, at Publish and at the tap | Editing a flow or sequence between the check and a scheduled step or AI answer. Today's path can still reach an order the way it does today |
| A customer loses their place in the order form | No `resumePoint()`, no Wait in sequence paths, and "clear all" isn't followed | A new main-flow question replaces the old one. A tap that isn't followed can still answer the old question, as today |
| The wrong customer, message or step | The signature includes the page and customer. The flow, step, random button id and current graph are checked too | Someone who can get the app key, or a problem with the sites' `app.url` or key settings |
| Two messages for two taps | The event id check and the 60-second check, both in the database. The event id is also kept in the cache | Runs with no sent reply, and sends with an unknown result |
| A connected exit that doesn't work | Release 1 has no connectors. Publish shows blocks and notices, and each skipped tap has a reason | A flow added to a sequence after Publish, and going from 2b back to 2a |
| A busy site | No database read or write per button sent, only signing. Extra reads happen only on valid taps | The size of signing cost hasn't been measured. Measure it at build, before 2b |
| Old wired exits start to work (D3) | A list before 2b, and the same path check | They start to work on messages sent after 2b, without a new Publish |

**These need the live site or a controlled Messenger test.** Nothing in this plan proves them:
- Meta returns `#`, dots, accents and a payload of close to 1,000 characters unchanged, for both postbacks and quick replies, through both bots.
- What `postback.mid` is. If it's the **tapped message's** id, the current event check would drop a second tap, even on another button of that message. Check this before 2b. If it's true, stop: it needs its own fix and review, and changing that check affects R8.
- Whether Messenger sends one event or two for a fast double tap, and whether an old postback button can still be tapped.
- When quick replies disappear, and how long titles look on real phones.
- The live sites' environment values, flows, number of affected exits, pool versions and load. I checked none of these.

## 11. Size

- **Product files:** 2 in release 1, 8 in 2a and 7 in 2b. Several are the same file, so that's 13 different files, one of them new. Roughly 500 to 650 changed lines. It's an estimate, not a measurement.
- **Tests:** 7 new files, 75 cases, and 7 existing tests with changed expected results.
- Then the same work and test run again on Incepxion's code. 2a is the largest and riskiest. Release 1 is small.

## 12. Rule check

| Rule | Covered by | Note |
|---|---|---|
| R1 | Release 1, S-338.1 | Met |
| R2 | Release 1 (shown) and 2b (exits), S-338.2 | Met after 2b |
| R3 | Release 1 (named wires) and 2b (kept wires), S-338.3 | Met after 2b |
| R4 | 2a and 2b, S-338.4 and .5 | **Partly met:** D1, D2, D4 and the checks in section 4. Missed-reply replays don't follow it. The reviewer must accept those limits |
| R5 | 2a and 2b, S-338.6 | Met for a valid reference. Old messages, buttons without an id, references that don't fit in 1,000 characters, and buttons sent again from stored content use today's matching |
| R6 | S-338.7 and the 229 and 237 tests | Met, except D3 and what R5 requires for new messages |
| R7 | 2a and 2b, S-338.8 | Met for normal sends. Failover's Botcake copy stays cut, as today |
| R8 | 2a, S-338.9 | Orders and repeated events are covered. Section 5 lists the remaining double-tap cases. If the reviewer needs "nothing sent twice" to cover those as well, that has to be settled before the build |

## 13. Corrections to the spec

1. `ChatbotRunner.php` **isn't** the same on both sites. `resumeAi()` and an import differ. `ChatbotAiQueue.php` also differs.
2. A tap on a Wait-off step doesn't always start from Start. If the customer is waiting elsewhere, it answers that question and can even take the wrong button's exit (F6).
3. There are no conditions on the payload today. They use the title.
4. "The page's own flow" can be the customer's ad group flow.
5. R4 conflicts with R6 and R8 in the cases in D1 to D3. Releasing R1 to R3 with connectors but without R4 would also break the spec's own rule on showing exits that don't work. That's why release 1 has rows without connectors.
