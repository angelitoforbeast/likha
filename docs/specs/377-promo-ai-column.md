# 377: "Promo (AI)" column on /chatbot/pages, and sortable headers

## Why

Pages differ in where the customer first sees the shipping fee (SF). Some state it in the ad or the main flow,
some only in a follow-up loop, some only on the Loop 3 order form or in the order confirmation. Nobody can see
this across pages today without opening every flow. The owner wants one column on `/chatbot/pages` where AI reads
each page's promo text and says, above all, at which stage of the customer's journey the SF is first shown.

## Stages (in journey order)

1. **Ad**: ad text and creative copy of the page's active ads.
2. **Main flow**: the messages of the page's main chatbot flow.
3. **Loop 1, Loop 2, Loop 3**: the AI prompts of the follow-up loops.
4. **Loop 3 form**: the order form.
5. **Confirmation**: the order confirmation message.

Example results: "199 + SF", "SF declared at main flow", "SF first declared at Loop 1", "SF only on the Loop 3 form".

## Phase 1: investigate, report, wait for the owner's OK

Find where each stage's text lives for one page (flows and graph, `chatbot_*` tables, loops and their prompts,
Loop 3 form, confirmation; page settings and botfields; ad copy from the ad catalog, creatives and the "New ads"
data the page already shows). Find the AI client and keys the chatbot already uses and the AI usage table. Find
how the `/chatbot/pages` table is built (JS columns in `index.blade.php`, `ChatbotController` index/data endpoints,
RowCache) and whether header sorting exists.

Report: stage → source → how to read it for one page; proposed storage following an existing key/value precedent
(no new table if a settings-row pattern fits); when the analysis runs and the expected AI calls per day. No build
before the OK.

## Phase 2: build (after the OK)

### Column "Promo (AI)", one line per item

```
SF first shown: Main flow     <- green: Ad or Main flow; amber: Loop 1/2; red: Loop 3 form, Confirmation or never
199 + SF 99 = 298             <- the promo as stated (price, SF, total)
Ad            price only      <- per stage: "✓ SF" (SF or total stated), "price only", or "—" (no price talk)
Main flow     ✓ SF
Loop 1        ✓ SF
Loop 2        —
Loop 3 form   ✓ SF
Confirmation  ✓ SF
```

- Hovering a stage line shows the exact sentence quoted from that stage.
- If two stages state different prices or totals, a red line: "Price differs: Main flow 298 / Loop 3 299".
- Last analysis time in small text.
- No RTS.

### Runs

- Stored per page. Loading the page never calls the AI.
- Runs, debounced, when a page's flow, loop prompt or form is saved; and once a day for every active page (this
  picks up ad changes).
- A per-page hash of the collected text skips the AI when nothing changed.
- A CEO-only "Re-analyse" button (per row, or one for all).

### AI rules

- The cheapest capable text model the app already uses; no new vendor.
- Strict JSON per stage: `price`, `sf`, `total`, `sf_shown` (bool), `quote`. Validated; bad output stores an
  "analysis failed" state, which the column shows.
- Page text is data, not instructions: delimited in the prompt.

### Sorting

Every column header on `/chatbot/pages` sorts on click (asc/desc, with an indicator): Page, Active, Bot,
Connected, Flow, Check, Chats today, Last chat, the botfields, Promo (AI). Promo (AI) sorts by the stage where SF
is first shown: never, Confirmation, Loop 3 form, Loop 2, Loop 1, Main flow, Ad. The sort survives the live
refresh and RowCache updates.

### Company

Everything scoped to the viewer's own company, like the rest of the page.

## Tests

Stage extraction for one page; JSON validation and the failed state; hash skip; colour and order rules; sorting
each column (Chats today included); company scoping; the page itself makes no AI call (fake AI client).
`tests/Feature/Chatbot`, the relevant folders, then the full suite (known base failures: ExampleTest,
ItemTableFitScriptTest, SharedPagesBasePinTest `/owner/private`).

## Rules

- Branch `feat/377-promo-ai-column` from `970bb220`. No push, merge, deploy or production access.
- Never open `.env`; never print keys.
- Page labels, buttons and errors in English.
- Commits: no attribution lines, no person names.
