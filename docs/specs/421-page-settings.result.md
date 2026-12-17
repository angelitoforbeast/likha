# 421 Page settings redesign + Generate: result

Branch `feat/421-page-settings` on base `ae487ce9`. Not pushed, deployed or merged. Bot side: spec 109, branch
`feat/109-page-settings` (see `109-page-settings.result.md` in the bot repo).

## Commits

| Phase | Commit | What |
|---|---|---|
| brief | `ed29503a` | spec |
| 1 | `ae3fdecf` | list, one-page editor, one save model, Copy/Paste values, page access, system keys hidden, identity route for the bot, Replace upload to the Image Host |
| 2 | `ce32dd57` | Generate (texts with the company's AI keys, pictures from templates, Was/New review, Regenerate per field, bulk Generate) |
| fix | `2f533438` | list shows the product name; Add step stays on one line on a phone |
| docs | this file | |

Migrations: **none**. New values are `page_settings` rows (`chatbot.product_name`, `selling_points`, `who_buys`,
`product_photos`, `promo`). New app setting key `image_host.api_key` (per company, encrypted; marked `company` in
`database/company_move/settings.php`).

## Where every old feature lives now

| Old feature | Now |
|---|---|
| The wide grid (all columns, inline edit, Edit modal, column pins, filters) | Tools → Table view = `/chatbot/pages/table` (unchanged; system keys hidden). Old links `/chatbot/pages?changes=…`, `?connections=`, `?adgroups=`, `?open=` redirect there |
| Copy (whole row) | Editor action bar "Copy values"; list row Copy button; bulk bar "Copy values" (one TSV line per page, old order) |
| Paste a Google Sheets row, "Starting at field", blanks keep/clear | Editor "Paste values" → tab "Paste a row" (preview with ticks, "Apply N changes" into the draft); bulk bar "Paste into selected" |
| Paste from another page | Editor "Paste values" → tab "From another page" (page picker + groups Product, Messages, Follow-ups, After order, Comments, AI, Images) |
| History per field | Each field's History (with "Use this version"); editor "History" (page) |
| Changes | Tools → Changes |
| Preview | Editor "Preview"; list row ⋯ → Preview |
| Connections (Botcake / Forbeast / incepxionbot) | List row ⋯ → Connections (opens the Table view's Connections for that page) |
| Ad groups | Editor Overview card → Ad groups (Table view's dialog) |
| + Page | List toolbar "+ Page" |
| + Column | Tools → + Column |
| AI default, Compare AI, AI keys, Webhooks, Table steps, Re-analyse promos | Tools menu (each as before; CEO-only ones only for CEO/Owner) |
| Bot on/off, Replies via | Editor header switch and Overview card; bulk bar Bot on / Bot off / Replies via |
| Problems banner | Chip "Has problems N" with severity ▾ (banner hidden on the two new screens only) |
| Team filter | Chip "Team ▾" (team pages through `TeamScope::byChart`) |

## API

Site: `/chatbot/pages-api/{action}` (GET `list`, `page`, `values`, `row`, `history`, `preview`, `changes`,
`connections`, `ad-groups`, `generate-status`; POST `save`, `active`, `provider`, `cells`, `column`, `upload`,
`generate`, `generate-estimate`), `PageSettingsApi`. The list loads summaries only; the editor loads one page.

Bot: one new signed identity route `GET|POST /api/gateway/site/identity/page-settings/{action}` (`SiteIdentityGuard`,
same signing, answer `{status, body}`), running the same `PageSettingsApi` as the actor in the actor's company. Added
to the identity contract test.

Page access: every read goes through `ChatbotPageList` = company scope + `TeamScope::names(TeamScope::byChart(), …)`
(the 419 helper only; TeamPages/TeamScope/role code untouched). Screen right stays `NavAccess` `/chatblast`.

## Generate

- Form: product name, price options (up to 10), quantity, item name in J&T, product photos 1-5, selling points, who
  buys, promo, language (Taglish default). Prefilled from the page.
- One AI question per run (JSON answer) with the company's AI key pool (`ChatbotAiKeys`), the page's own provider
  (Anthropic / DeepSeek when the page uses them and keys exist, else OpenAI `gpt-4.1-mini`, `CHATBOT_GENERATE_MODEL`).
  A failing key is marked as the pool marks it and the next one is tried (up to 3).
- Texts written: Main flow, Main flow 2, Fill-up form, Loop 3 form, Follow-up 1..N (N = steps the page uses, else 8),
  After order 1-4, Comment reply 1-3, Comment PM, Prompt 1-3.
- Pictures: Picture, Follow-up image 1..N, After order image 1-4, 1080×1080 PNG made with GD from a template: product
  photo (cropped) or a colour ground, dark band, step badge, the AI's 2-6 word title and a short line. Uploaded to the
  Image Host (spec 162 part A) into the page's folder (Meta page ID). Product photos are read only from the Image Host's
  host (or `services.image_host.photo_hosts`). Missing key: texts still written, each picture says
  "Not uploaded: Image Host key missing".
- Review: Was / New per field (text diff, picture thumbnails, click to enlarge), tick per field, filters All / Text /
  Images, Regenerate per field, "Use N selected" puts them in the draft; nothing is saved before Save (then History).
- Runs after the answer (`terminating` + `set_time_limit(600)`): `generate` returns a token at once; the screen reads
  `generate-status` every 2.5 s. Result kept 2 h for the person who started it only. Rate: 30 starts per 10 min per
  person. `CHATBOT_GENERATE=false` hides and refuses it.
- Bulk: tick pages → bulk bar "Generate": one page at a time from its saved product; each result has "Review" that
  opens that page's editor with the result (`?generate=<token>`).
- Note 421-3 kept: no image library, no Image Host browsing, no botcake.pro link. Replace uploads through the site.

### AI cost

Estimated (shown in the dialog before it runs), full page with 8 follow-ups (23 texts, 13 pictures), gpt-4.1-mini:
**about $0.011 (₱0.63) per page**. A measured cost from a real provider was not taken: the brief forbids calling a
real AI here. The dialog shows the measured cost from the provider's token counts after each run (`ChatbotAiCost`).
Pictures cost no AI (GD on the server).

## Tests

New: `tests/Feature/Chatblast/PageSettings421Test.php` (list summaries, one page per editor, save with history and
conflicts, copy order identical to the old Copy, system keys hidden, team access switch off/on, Replace upload with
fake Image Host incl. missing key, real follow-up timing, refusals, 124-page speed), `PageGenerate421Test.php` (fake
AI + fake Image Host: every field Was/New, nothing saved, uploads into the page folder, outside photo never fetched,
missing key, Regenerate only asked fields, form checks, owner-only result, AI failure, switch off),
`tests/Feature/Org389/PageSettingsIdentity421Test.php` (bot route: own company only, save as actor, 403 in envelope,
Generate through the bot). Updated: 42 old tests that open the old grid now open `/chatbot/pages/table`; route walks
(`GetRouteWalk` params), identity contract (new route).

Full suite, parallel runner (`likha-prun.sh`, 12 jobs), base `ae487ce9` vs head `2f533438`:

| | units | tests counted | failing tests |
|---|---|---|---|
| base | 425 | 10,755 (+ OwnerPrivate unit crashed, 557 tests not counted) | 11 |
| head | 427 | 11,328 (OwnerPrivate 557 counted; +16 new 421 tests) | 13 |

- No new failure of the 421 code. Head failures not in base: BigBroadcastTest::S_167_1, AstraReplayCommandTest::S_31_3,
  SiteReadLimitsTest::357_12, MarketingSummaryPerfTest (2, risky), Read395PinTest::S_395_1: all pass when run
  alone at head except Read395PinTest, which fails the same way at base when run alone (an extra
  site_identity.enabled read; order-dependent pin), i.e. load/order effects of the parallel run.
- Base failures fixed at head: OwnerRouteWalkTest::S_385_A_1, NewCompanyWalkTest (2), ChecklistTextTest::s_270_4.
- Still failing as at base: ChatbotDataSpeedTest::S_207_9, CopyValuesScreenTest::S_343_4, CopyValuesServerTest::S_343_3,
  SequencePoolThroughputTest::BP_2_H, ExampleTest, ItemTableFitScriptTest, AstraAddressRulesTest::S_26_18.

Speed: list of 124 pages with long prompts and messages (7 long fields of ~11 KB each per page): **47.9 KB, 20
queries, 50 ms** on sqlite in one request (`test_the_list_of_124_pages_with_long_prompts_is_one_small_request`, limit
300 KB). The editor reads one page.

`npm run build`: OK (site and bot).

## Screenshots

Folder: `C:/Users/Forbeast/AppData/Local/Temp/claude/2e760ef270dbe960/2fb52c53-4be0-43eb-aa8a-499578a21e95/scratchpad/shots421/`

- Site: `site-list-1440`, `site-list-390`, `site-tools-1440`, `site-editor-messages-1440/390`,
  `site-editor-followups-1440/390`, `site-editor-product-1440`, `site-editor-after-order-1440`, `site-paste-row-1440`,
  `site-paste-other-1440`, `site-generate-form-1440`, `site-generate-result-1440/390`.
- Bot: the same names with `bot-`.
- Pairs vs mockups: `pair-{site,bot}-{list-1440,page-1440,followups-1440,followups-390}.png`.

Local made-up data only. Site shots are the viewport (the chatblast layout scrolls inside); bot shots are full page.
The site rig swaps the layout's Tailwind CDN for a local build of the same classes (no outside host reachable). The
bot rig replaces only the signed identity hop with a local forward to the site's own `/chatbot/pages-api`.

## Open decisions / notes

1. Bot menu: `/chatbot/pages` works on the bot but is not in the bot's menu (amendment 104-3 hides the site chatbot
   section). Add it?
2. Image Host key has no settings screen: set `IMAGE_HOST_KEY` in env or the encrypted app setting
   `image_host.api_key` per company. Without it Replace says "Not uploaded: Image Host key missing" and Generate
   gives texts only.
3. Picture font: GD uses `services.image_host.font` or the first of DejaVu Sans Bold / Liberation Sans Bold / Arial
   Bold found; with none it falls back to GD's built-in font (rough). Install `fonts-dejavu-core` on the servers.
4. Generate runs after the answer in the PHP-FPM worker: the pool's `request_terminate_timeout` must allow ~2 minutes.
5. Follow-up timing shows only when the page's flow subscribes a sequence; otherwise the steps show order only (no
   timing setting invented). "Preview as Messenger" toggle on the timeline left out.
6. Bot uploads (Replace) go as base64 in the identity body (up to ~13 MB for a 10 MB photo): the site's
   nginx/PHP body limits must allow it.
7. Production uses the Tailwind v3 CDN on this layout; all classes used work in v3.
8. The bot carries copies of the five site scripts (`resources/js/site-screens/page-settings`): any change to the
   site's scripts must be copied there.
