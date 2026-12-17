# 421 Page settings redesign + Generate (site) / 109 (bot)

Built in two apps so they look and behave the same: the site (pro, Laravel + Blade/vanilla JS, holds all data) and the
bot (incepxionbot, Laravel + React/Inertia, front end only, stores no data; its spec is 109-page-settings).

## Why
The owner finds the site's /chatbot/pages screen (each Facebook page's bot values) very ugly and hard to use, and wants
one Generate that fills every value of a page so staff only edit. Today: 72-column grid, ~2 rows per screen, 64 fields in
one long Edit modal, three different save behaviours, tiny image previews, Flow/On-Off/Connections not in Edit, every
value of every page loaded at once (~5 MB), mixed Tagalog/English labels, system keys (problem_ack.<hash>,
restricted_until, restricted_by) shown as columns, and anyone with access sees every page of the company. Code today:
routes/web.php ~:432, ChatbotController (index, data, extra, cell, cells), resources/views/chatbot/index.blade.php (the
#pe Edit modal), app/Services/ChatbotFields.php (defaults(), columns() which adds every in-use key except RESERVED),
PageSettings (isSystemKey), PageSettingsGrid, AdGroups, ShopDetails, the page values API of spec 162
(docs/specs/162-page-values-api.md).

## Design contract (approved by the owner)
Mockups to match: list (1440, tools, 390), editor (Messages tab at 1440), Follow-ups tab look (step cards), Product tab,
Paste values (both tabs), Generate, phone (390). Keep the app's existing top nav and colours; the mockups are the target
layout. All labels English, sentence case.

## Decisions already made (do not reopen)
| Decision | Why |
|---|---|
| Two routes, same URLs on site and bot: `/chatbot/pages` = list; `/chatbot/pages/{page}` = one page's editor (full width, "← Pages" + page switcher dropdown). | Owner: "mas okay na bagong route per page, dun mismo yung edit". |
| List: search (name, page ID, item), filter chips All / Bot on / Bot off / Has problems N (replaces the "pages with problems" banner and its colour chips; severity in a ▾) / Team ▾; default sort Bot on first, then page name A-Z; one compact row per page (avatar, name, ID, Bot pill, Flow, Status, Product short, Chats today, Last edited by); row actions Open, Copy values, ⋯ (Paste values into…, Preview, Connections, History); checkbox bulk bar (Bot on, Bot off, Replies via, Copy values, Paste into selected). Toolbar: "+ Page" and "⋯ Tools" (+ Column, Changes, AI default, Compare AI, AI keys, Webhooks, Table steps, Re-analyse promos, Table view). No description paragraphs (a "?" help). "Replies via" and "Paste blanks as empty" only in the bulk bar / Paste dialog. Paginated or virtualised; the list loads summaries only (no full texts). | Owner's notes on the mockup and today's screen. |
| Keep every existing feature: the old grid stays reachable as Tools → Table view (behaviour unchanged except hiding system keys), Copy (whole row), paste a Google Sheets row with "Starting at field" and blank handling, History per field, Changes, Preview, Connections (Botcake/Forbeast/Incepxionbot), ad groups, + Page, + Column, AI tools. Nothing removed; list in the result where each old feature now lives. | Owner: "yung features na dati". |
| Editor: header (name, ID, Bot on switch, status, Team), action bar Generate (primary), Copy values, Paste values, Preview, History; right side "N unsaved changes", Discard, Save. Tabs Overview (Flow, Replies via, Connections, AI provider, ad groups), Product (Price, Quantity, Item name in J&T, PICTURE big preview with Replace, product photos, Selling points, Who buys, Promo), Messages (Main flow, Main flow 2, Fill-up form, Loop 3 form as roomy cards with char count, per-field History/Regenerate), Follow-ups (Seq Img/Seq 1-20 as step cards image+text, "N of 20 used", add/reorder/delete), After order (1-4 cards), Comments (Comment reply 1-3, Comment PM), AI (prompts 1-3 and AI settings, same rights as today). ONE save model: everything is a draft until Save; unsaved-changes guard on leave; History keeps every change with who (existing history mechanism). The editor loads one page only. | Owner approved the mockup. |
| Paste values dialog: tab "Paste a row" (Sheets row or Copy values; Starting at field; Blank cells keep/clear; preview of only changed fields with checkboxes; "Apply N changes" puts them in the draft) and tab "From another page" (page picker + field groups Product, Messages, Follow-ups, After order, Comments, AI, Images). Copy values copies the whole row in the same column order the old Copy and the Sheets paste use. | Owner: "copy full line, iapaste sa existing". |
| Generate: a form (Product name, price options, Quantity, Item name in J&T, product photos 1-5, Selling points, Who buys, Promo, Language Taglish default) → AI writes every text value (Main flow, Main flow 2, Fill-up form, Loop 3 form, Seq 1-20 as needed, After order 1-4, Comment reply 1-3, Comment PM, Prompt 1-3) and makes every image value (PICTURE, Seq Img N, After order img N) from templates + the product photos with the step's text on the image (server-side render; no paid image AI). Result screen: Was vs New per field (text diff, image thumbnails), checkbox per field, Regenerate per field, "Use N selected" into the draft (still needs Save). Also Generate for several selected pages from the list (each page reviewed before Save, or a clear bulk review). New fields Selling points / Who buys / Product photos are stored as page_settings rows like other values (no new table). | Owner: "text and image, lahat ng nilagay na input, para wala na gagawin yung user, edit na lang"; reviewer: templates first, AI images later. |
| AI for text uses the company's existing AI keys/provider setup (the AI keys screen); no new account or key. Show the estimated cost per Generate in the dialog from the provider's token usage; report a measured cost per page in the result. Never call a real AI in tests (fake it). | Spending stays as today; owner sees the cost. |
| Images are uploaded to the existing Image Host (botcake.pro) through its upload API (spec 162 contract part A, company API key from config/settings, never hard-coded); the page values hold the returned URLs as today. Old botcake.pro links keep working. The site does not serve the images itself. If no key is configured, Generate still makes the text and shows images as "not uploaded: Image Host key missing" without failing. | Owner: "parang okay na hiwalay". |
| Page access: the list, the editor, Copy/Paste, Generate and every endpoint of these screens show only the pages the signed-in person may see: company scope as today plus team page access (TeamScope / TeamPages, following the company's "Page access follows the org chart" switch the same way Chatblast does today: byChart). Another spec (419) is changing page-access rules in parallel; call the TeamScope helper only, do not change TeamPages/TeamScope/role code. Screens a role may open stay as today (NavAccess). | Owner: "based pa din sa pwedeng iaccess na page". |
| Hide system keys everywhere on these screens (problem_ack.*, restricted_until, restricted_by and any PageSettings::isSystemKey) from columns, Copy, Paste and Generate. | Owner asked why "Problem Ack.xxxx" shows as columns. |
| Bot: same two routes and the same UI in React, reading and writing through the site's API (extend the spec 162 page values API or the site-read API the bot already uses; the site enforces the same page access for the bot's user). The bot stores no page data. | Owner: "viewable din sa bot"; bot stores no data. |

### Note 421-1 (reviewer)
1. The editor /chatbot/pages/{page} shows ONE page only, no list of other pages on the left (the left list in
   desktop-1440.png is from an older mockup; follow page-1440.png). Only the small page switcher dropdown in the breadcrumb.
2. The Follow-ups tab look (2-column grid of step cards) is to be replaced by amendment 421-2. Build the other tabs first
   and leave the Follow-ups tab for last.

## Done when
1. Both apps: list and editor match the mockups at 1440 and 390; all features above work; old features reachable (list
   where). Feature tests on the site (list summaries, editor load one page, save model with history, copy/paste mapping
   identical to the old Copy/Sheets order, system keys hidden, page access with switch off/on, Generate with fake AI and
   fake Image Host incl. missing key) and on the bot (API calls faked).
2. Speed: list response for 124 fake pages with long prompts under 300 KB and one request for the list data; editor loads
   one page. Report numbers.
3. Site full suite and the bot's suites add no new failures versus base; npm run build in both. Migrations listed
   (expected none or tiny).
4. Screenshots of both apps (list, Tools, editor tabs Messages/Follow-ups/Product, Paste both tabs, Generate result, phone
   list + editor), with side-by-side pairs vs the mockups.

## Constraints
Two committed phases on the same branches: phase 1 = list, editor, save model, copy/paste, access, system keys, bot
screens; phase 2 = Generate (text then images). Commit after each passing stage. Never call real servers, Botcake, Image
Host, AI providers, Google or Meta. Do not push, deploy or merge. Conventional Commits, no attribution lines, no personal
names. Results in 421-page-settings.result.md (site) and 109-page-settings.result.md (bot).
