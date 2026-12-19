# 441 — Default flow per business type (replaces 437's text defaults)

## Why
The owner wants, per business type (Orders, Appointments), ONE flow from the flow editor chosen as the default: a page with no flow of its own runs its type's default flow. 437 built default TEXT of page fields instead; that is not what was asked and none of it was used (no default set on production).

## Decisions already made (do not reopen)
| Decision | Reason |
|---|---|
| Per business type, the platform admin picks one published flow (from the flow editor's flows) as the default, with an Effective from date (Manila, from 00:00), scheduled ahead allowed, every change kept as History, a scheduled one can be cancelled, the default can be removed. | The owner's words: per type, select the default flow, effective date, editable on incepxion.pro. |
| A page with its own linked flow (chatbot.flow_id active) keeps it. A page with no linked flow uses the default flow of its type (its own Type, else its company's business type, read in the page's own company — PageType::companyOf). No page row is written or changed. | The owner: existing flows stay; defaults only for pages without. |
| Only platform admins see and change it, on the site (incepxion.pro / likhaaitech.com) only; company users get 404. | The owner: platform owners/admins only, on incepxion.pro. |
| Replace 437: the /platform/page-defaults screen becomes "Default flow" (Orders / Appointments tabs or two rows: flow select, Effective from, Save, History, Cancel scheduled, Remove). Remove 437's text-default resolution (PageDefaults filling page fields in replies, the editor badges/placeholders, the "Content in use" card, the gateway API extra fields) — nothing was set, so nothing is lost; keep storage style (rows on the reserved `_all` page, provider page_default) with keys for the flow default (e.g. `<type>.flow.<yyyymmdd>`, value = flow id). | The owner said 437 is wrong. |
| Page settings Overview (site) shows the flow the page runs: "Own flow: <name>" or "Default flow (<type>): <name> · since <date>" or "No flow". | Show what is in use. |
| Appointments default must work on ANY Appointments page: add a "generic booking flow" — built like the booking template but page-independent: its AI prompts read the page's services, staff and (per chosen service) custom fields from the page's Setup at run time (e.g. new template variables filled by the engine/booking steps from BookingSetup for the running page, like {{page_services}}, {{page_staff}}, and a way to ask the chosen service's custom fields — a booking step that returns the next unanswered field, or similar; design it), using the same booking steps. The defaults screen's Appointments row offers "Create generic booking flow" (makes it once, published, named "Booking – default") so the admin can pick it. | A per-page booking flow has that page's names baked in; a shared default cannot. |
| English labels; Taglish customer texts in the generic flow. No migrations (stop and report if one seems needed). | Site rules. |

## Stories
- 441-1 Admin sets Orders default flow = X effective today: an Orders page with no linked flow replies with X (the engine and the gateway/API the bot uses resolve it); a page with its own flow still runs its own.
- 441-2 Scheduled default: before the date the previous default (or none) applies; from the date the new one.
- 441-3 Removing the default: pages without a flow have no flow again (as today).
- 441-4 Page type switch changes which default applies; type read in the page's own company (a Likha page under the incepxion context).
- 441-5 Company users cannot see or call the screen/API (404); only platform admins.
- 441-6 No page_settings row of any page changes when defaults are set/scheduled/removed (snapshot test).
- 441-7 437's text defaults are gone: page field values in replies equal the page's own values; editor shows no default badges; /platform/page-defaults shows the Default flow screen; old 437 keys (if any) ignored.
- 441-8 Generic booking flow: created once from the screen; on two different Appointments pages with different services/staff/custom fields, a flow-engine test (AI faked) books on each with its own services, asks the chosen service's custom fields, and refuses a service/staff of another page.
- 441-9 Overview shows Own flow / Default flow · since / No flow.
- 441-10 Deleting or unpublishing a flow that is a default: refused or the default stops applying with a clear message on the defaults screen (pick one, say which).

## Done when
Tests for 441-1..441-10 (fail before where new, pass after); Bookings412, BookingSetup436, PageType424, PageTypeCompany438, Chatblast, PageSettings, SiteIdentity, Signup414 groups pass (update 437's tests to the new behaviour, listing each change); full suite no new failures; result docs/specs/441-default-flow.result.md with file:line, evidence, suite, story changes, the API the bot reads for a page's flow (so the bot's Page settings can show Own/Default), "What the bot copy must change", and notes for merging with 440.

## Out of scope
The bot copy; choosing the actual default flows (the owner picks); changing any page's own flow.
