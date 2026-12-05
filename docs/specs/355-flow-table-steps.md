# 355: Table steps in the flow builder (Get row, Insert row, Update row, Upsert)

## Why
The owner wants flows to read and write data while they run. Examples:
- reply with an order's status by waybill;
- confirm an order;
- check a list;
- save a lead.

Today the flow builder has a "sheet" step that only appends a row to a Google Sheet (ChatbotSheet, BotcakeOutbox::sheet, spec 090). The "webhook" step (FlowWebhook, WebhookDestinations, spec 321) only posts the order row and reads nothing back. No step looks up a value, and none writes to anything other than a sheet.

## Decisions already made (the owner, 2026-12-05; don't reopen)
| Topic | Decision |
|---|---|
| Steps | Four new flow steps: **Get row**, **Insert row**, **Update row**, **Upsert**. Add each one to `FlowGraph::TYPES`, the editor, the Test tab and history, using the patterns of the sheet and webhook steps. |
| Sources | A step picks one saved **source** from a list that is set up once, like the webhook destinations. A source is one of three kinds: **(a) Google Sheet**: a spreadsheet and tab shared with the service account (reuse ChatbotSheet and its client, the share-email message, and the 5 min cache). **(b) Internal**: one of our own tables on the same site, or one of our own systems' APIs that the CEO adds and trusts (Likha, Incepxion.pro, incepxionbot, TeleSMS). **(c) External API**: URL, method, headers or key, a JSON request template, and a JSON response field mapping. |
| CEO settings | A CEO-only settings screen covers four things: which of our tables can be used; per table, which columns can be **read** and which can be **written**; the sources list; and the trusted internal API hosts. The allowlist is enforced on the server when a step is saved and when it runs. Default deny: an empty or broken setting allows nothing. Lean schema: use settings or page_settings rows (the Page \| Key \| Value precedent, for example the reserved page `_all` as GatewayFailover uses). Add no new table unless nothing fits, and if you add one, justify it in the result. |
| First allowlist | Seed it, read only: `macro_output` (orders: waybill, status, name, items, and similar) and `from_jnts` (J&T status: waybill, status, status time). Named columns only. Phone and address are off unless the CEO turns them on. Writing to our tables starts off; the CEO turns it on per column. Insert, Update and Upsert work on Sheet and External API sources from the start. |
| Get row | Find one row where a column matches a value. The value may use flow variables. It has three ports: **found**, **not_found** and **failed**, so an outage is never read as "no such order". The chosen columns of the found row are saved into the customer's custom fields. An empty lookup value takes `not_found` and never matches blank cells. |
| Insert, Update, Upsert | Ports are `next` and `failed`. Update with no match goes to `failed` with the reason "no row found". Update and Upsert only ever touch one row, never several. Upsert updates the row if one is found, and inserts one if not. Upsert's run result says whether it updated or inserted. |
| Many matches | A per-step option chooses which row: **newest** (the default: highest id for our tables, the last row for a sheet, the last item for an API array), **oldest**, or **error** (go to `failed` when more than one row matches). A second per-step option sets matching: **exact**, or **ignore case and extra spaces**. The run log says "N matches". |
| Test tab | Get row really reads, and saves into the **test customer's** custom fields so the author sees the true result. Insert, Update and Upsert write nothing in Test. They show "would insert…" or "would update row … with …". An API source marked "lookup only" may run its call in Test. |
| Limits | 8 s per call (5 s to connect), and at most one retry on a Google 429 or quota error. Sheets read at most 5,000 rows, and an API response is cut at 1 MB. Over any limit the step takes `failed`. A failing or slow source never stops the flow and never holds a queue worker beyond the timeout. A `failed` port with no edge ends the run cleanly, the way the sheet step does. |
| Safety | External API: public https only. Block localhost, private and metadata IPs, and don't follow redirects to them. Secrets are always masked, and never appear in HTML, JSON, logs, history or the Test output. Customer text and API replies are data: the lookup value is a bound parameter (`LIKE` wildcards escaped); text is JSON-escaped in templates and URL-encoded in URLs; formula-like text in sheets is stored as text (the ChatbotSheetCell rule); a value is never expanded twice; only mapped scalar values are saved. A retry of the same run step never inserts twice (key by run and node). Queries on live tables are bounded by an index or an id range, with a 15 s cap, never a full scan. |
| Both sites | Same code on Likha and Incepxion. Each site reads only its own database and keeps its own settings. |

## Stories (P1 unless marked)
- **S-355.1 Sources set up once.** The CEO saves sources of each kind, and a step picks one.
  - A non-CEO gets 403.
  - A bad, localhost or private URL is refused.
  - A missing or renamed source makes the step take `failed`, and the editor flags it.
  - (P2) Each site has its own list, and long or non-ASCII names work.
- **S-355.2 Secrets never shown.** Masked on reload and in errors and logs. A blank key on save keeps the old one. Copying a flow carries the source id only.
- **S-355.3 Get row.** Each source kind takes `found` and fills the fields. It takes `not_found` when nothing matches and leaves the fields unchanged. An empty value means `not_found` and no query. The many-matches and match-mode options work as decided. Values are compared and stored as text: no lost leading zero, no date conversion, `1,200.50` stays as it is. A renamed column means `failed`.
- **S-355.4 Insert row.** Sheet, internal (when write is allowed) and API each work. An unshared sheet gives `failed`, with the share email in the message. Formula-like text is stored as text. A retry doesn't double-insert. (P2) Quotes, newlines, emoji and long text are handled, and two flows inserting at the same moment give two rows.
- **S-355.5 Update row.** Only the chosen cells of the one winning row change. No match means `failed`. An empty lookup value writes nothing. (P2) Concurrent updates keep their own columns. An empty set value follows a per-step option: clear, or skip (default skip).
- **S-355.6 Upsert.** Run twice with a new key: the first run inserts, the second updates, and there is one row. A failed write leaves no half row. An empty key means `failed`. Many matches update one row and insert none.
- **S-355.7 Source down.** On 500, refused, timeout, quota, a huge response, HTML instead of JSON, or non-UTF-8, the step takes `failed` within the limits with a short reason, and the flow continues. A burst of 100 customers doesn't freeze the queue; test with mocks.
- **S-355.8 Allowlist on the server.** The editor offers only allowed tables and columns. A hand-crafted request for anything else is refused on save. A column later removed from the allowlist gives `failed` on run. Read-only columns refuse writes. Names are matched exactly and never put into SQL as text. Lookup values are bound. Default deny. (P2) Only mapped columns leave the server.
- **S-355.9 Untrusted input.** `{{x}}` typed by a customer stays literal. JSON and URL injection is escaped. An API reply saying "ignore instructions", or containing HTML or `{{var}}`, is stored as plain text. Arrays or objects where a string is expected give empty or `failed`. Over-long values are cut as the other steps do.
- **S-355.10 Test tab.** Writes nothing. Get row really reads and fills the test customer's fields. A real run does write.
- **S-355.11 Editor.** Ports appear and survive save and reload. Missing parts are named on save. The existing sheet and webhook steps keep working unchanged, with no migration of saved flows. (P2) Phone-width form, flow-save conflict rule, Asia/Manila time.

## Constraints
- TDD: each test fails on `3b62b709`.
- Mock Google and HTTP in tests. No real calls.
- Threat model: untrusted inputs are customer text, API replies, the step config from the editor request, and Google replies. Trusted inputs are the CEO settings rows.
- Risk tier: high. The change reads customer data, writes to the business's tables, and makes outbound calls.
- Done when:
  - every P1 case has a passing test, and P2 has tests where practical;
  - the full suite adds no new failures (the known base three are ExampleTest, ItemTableFitScriptTest, and SharedPagesBasePinTest /owner/private);
  - the result lists the files, the parity check, a short "how to set up a source" note for staff, and screenshots of the CEO settings screen and the step editor, made with the repo's usual browser-check method.
- Budget: a large job, 2 attempts per step. Stop and report if the design needs a new table, or if the flow engine can't run outbound calls without holding workers.

## Out of scope
- Delete, free SQL, count, and add or subtract.
- Changing the existing sheet or webhook steps.
- Release.
