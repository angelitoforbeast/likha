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

## Amendment: the owner's rulings after Phase 1

These replace the stage list, the colours and the Promo (AI) sort order above.

### Stages (7, in journey order)

1. **Ad**: the copy of the page's ads active on the latest report day (spend or both deliveries active), from the
   ad creatives (by ad, else the campaign's), else the report's own headline and text.
2. **Main flow**: `main_flow` and `main_flow_2`, with `{{variables}}` filled from the page's botfields.
3. **Fill-up form**: `fill_up_form`, its own line between Main flow and Loop 1.
4. **Loop 1, Loop 2, Loop 3**: the prompt that runs in each `CHAT STATUS = LOOP N` branch of the page's published flow
   graph (the first AI step after the branch names a Prompt botfield). When the graph cannot be resolved, Prompt N
   is taken for Loop N and the hover says "(assumed)".
5. **Loop 3 form**: `loop_3_form`. This **is** the order confirmation (hover: "order confirmation"); there is no
   separate Confirmation stage.

### Colours and order

- Green: Ad, Main flow. Amber: Fill-up form, Loop 1, Loop 2. Red: Loop 3, Loop 3 form, or never shown.
- Promo (AI) sorts by the first-SF stage in that order (ascending: never, Loop 3 form, Loop 3, Loop 2, Loop 1,
  Fill-up form, Main flow, Ad). Pages not analysed yet, or failed, are last both ways.
- "Price differs" counts any difference (298 vs 299). Ruling (review): totals first. When two or more stages state a
  total (or a price and an SF) and they all agree, there is no line, whatever the prices say; prices are compared only
  when fewer than two stages have a total.

### Ad groups (Ad-based pages)

The cell shows the page's own values, and the sort uses them. Each active ad group whose values change a non-ad
stage is analysed too (with its own ads), and the cell gets one more line, "+N ad groups: SF first shown …", with
each group's first-SF stage in the hover. The line is red when a group shows the SF later than the page.

### Storage and runs (as approved)

- One `page_settings` row per page: provider `analyst`, key `promo_ai`, a JSON value (status, hashes, first stage,
  promo, stages with quotes, groups, time). The AI answers are logged with their cost in `chatbot_content_answers`
  (kind `promo`); the same text is answered from that log, not asked again.
- AI: the existing content-check client (`ContentAi`, gpt-4o-mini, JSON mode), with the page's company's key.
- `chatbot:promo-analyse`: daily at 03:10 Manila for pages with the bot On (ads included); every 2 minutes a save
  sweep that does nothing unless a botfield, an ad group or a flow graph was saved at least 90 s earlier, and then
  only re-asks pages whose non-ad text changed.
- Re-analyse (CEO only): per row, or "Re-analyse promos" for every page of the viewer's company; queued, and it
  asks again even when nothing changed.

### Review fixes

- A quote that is not in its stage's text (case-insensitive, spaces collapsed) is not shown: the hover says "(quote not
  found in text)"; the stage's marks and numbers stay.
- The save sweep takes pages with the bot On that already have a result (no backfill: a new page waits for the daily
  run or a Re-analyse), reads the ads only when some page's non-ad text changed, and starts no AI call after 600 s, so
  it always ends inside its 15-minute lock (one call is at most 45 s). Queued runs stop starting calls after 1300 s.
- The latest ad day is read newest-first with one row, not with MAX over the company's rows.
- Promo answers are not inputs of the page Check. A Re-analyse writes its answer as a row of its own and never
  overwrites the shared answer of the same text.
- Flow sorts by the label its cell shows ("Not linked: …"; "No flow" is empty, last).
- After a deploy: `php artisan chatbot:promo-analyse --queue` queues one full analysis (the daily run).
