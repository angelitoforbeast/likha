# 437 — Default page content per business type, set on the platform

## Why
Pages of a business type (Orders or Appointments) need the same starting content: main flow, fill-up form, after-order/after-booking texts and the other page fields. The owner wants one table of defaults per business type, with an effective date, edited only by the platform owner/admins on incepxion.pro. A page's own content always stays as it is: the defaults are only used where a page has no value of its own.

## Decisions already made (do not reopen)
| Decision | Reason |
|---|---|
| Defaults are per business type (Orders, Appointments) and per page field (the fields of that type, per 424's used_for, plus Both fields). | The owner: a table of defaults by business type. |
| A page's own value always wins; a default only fills a field the page has no value for. Nothing in any existing page row is written, copied or changed by this spec. | The owner: "walang gagalawin sa mga existing flow". |
| Each default has an effective date (Manila, takes effect at 00:00 that day); one can be scheduled ahead; the one in use for a day is the latest with effective date ≤ today. Every save is kept as history. | The owner asked for an effective date. |
| Only platform admins (PlatformAdmins) can view and edit the defaults screen; it lives on the site only (incepxion.pro), under the platform menu. Company users cannot see or change it. | The owner: "sa incepxion.pro lang ma-set". |
| Page settings Overview (site) shows per field whether it uses "Default · since <date>", "Page's own", or "Empty"; the editor shows the default's text as a greyed placeholder for an empty field. The bot copy of the editor is built separately from this result. | Show which content is in use. |
| Storage: no new table if the existing per-page store or app settings can hold it (e.g. rows with a reserved page/provider and the key = type + field, value + effective date); check the precedent and use it. Stop and report before any migration. | Lean schema rule. |
| English page labels, buttons and errors. | Site rule. |

## Stories
- 437-1: Platform admin opens Platform → Default page content; tabs Orders / Appointments; rows per field of that type with the default in use (effective date) and any scheduled one; Edit opens a box with the text and an Effective from date; Save; History lists every saved version.
- 437-2: A company user (CEO, Owner, staff) cannot open the screen or call its API (403/404).
- 437-3: A page of that type with an EMPTY field gets the default in use today wherever the field is read for replies, Generate and the APIs the bot reads (find all readers; resolve in one place).
- 437-4: A page with its own value keeps it everywhere; no page row changes (test: snapshot of page_settings rows before/after saving and scheduling defaults is identical).
- 437-5: Scheduled default: before its date the previous one is used, from its date the new one (test with a fixed clock).
- 437-6: A page's type change (Orders↔Appointments) switches which defaults fill its empty fields.
- 437-7: Overview shows Default · since <date> / Page's own / Empty per field; the editor shows the default as placeholder for an empty field; saving a page value makes it "Page's own" (normal page save, unchanged).
- 437-8: Removing a default (or none set) = the field is empty as today.
- 437-9: Companies: defaults are platform-wide per business type (same for every company) unless the existing platform structure clearly scopes per company — say which you chose and why.

## Done when
Tests for 437-1..437-9 (fail before where new, pass after); PageType424/Chatblast/PageSettings/Bookings412/SiteIdentity tests pass; full suite no new failures; diff limited to needed files; result file docs/specs/437-default-page-content.result.md with file:line changes, evidence, suite totals, story changes, the API fields the bot reads (so the bot editor copy can show the badges), and a "What the bot copy must change" section.

## Out of scope
The bot copy of the editor, writing defaults into pages, the Generate prompts' content, actual default texts (the owner fills them in).

## Constraints
Conventional Commits; no Co-Authored-By / Generated-with lines; no names or decision ids. Budget: large; 2 attempts per failing step then report. Report: branch, final 40-hex sha, files, tests, suite, decisions made.
