# 438 — A page's type is read in the page's own company

Why: one app serves two companies: incepxion (the server default) and likha (company rows). Likha's page "Tech Flask Ph"
has `chatbot.page_type = appointments` (a Likha row). Asking `PageType::of('Tech Flask Ph')` from the command line
(default company incepxion) answers **orders**: the lookup reads only the current company's rows, misses the Likha row and
falls back to Likha's business type (Orders). On the website (Likha context) it reads appointments correctly. Any job,
queue worker, scheduled command, webhook handler or API that runs under the default company and asks a page's type (or a
booking/type-dependent field set) without first switching to the page's company would treat a Likha Appointments page as
Orders.

Stories:

- 438-1 Investigate first, write the list in the result: every caller of PageType::of / BusinessType checks per page /
  booking page pickers / field used_for filtering / reminders (bookings:remind) / Generate / webhook or gateway reply
  paths / identity API / scheduled commands — and for each, which company context it runs in (web request, queue job,
  scheduled command with --company per routes/console.php, webhook) and whether it can get the wrong answer.
- 438-2 Fix at the root, once: a page's type resolves from the page's own company (the company that owns the page row, as
  the code already knows for company rows — see how other per-page settings resolve a page's company, e.g.
  Company::ofPage / page company mapping / APP_COMPANY_ROWS), not the current context; keep the per-company fallback to
  that page's company business type.
- 438-3 Tests: a Likha Appointments page asked under the incepxion context (CLI, queue job, scheduled command, webhook
  path) answers appointments; an Incepxion page under the likha context answers its own type; pages with no row fall back
  to their own company's business type; company isolation unchanged (no company sees or changes another's rows).
- 438-4 Everything else unchanged (orders pages, bookings, 424/436 tests).

Done when: tests fail before / pass after; PageType424, Bookings412, BookingSetup436, Company/368*, SiteIdentity tests
pass; full suite no new failures; result file docs/specs/438-page-type-company.result.md with the 438-1 list, file:line
changes, evidence, suite totals.

Out of scope: anything not about reading page type/company; the bot.

Constraints: no migrations (stop and report if needed).
