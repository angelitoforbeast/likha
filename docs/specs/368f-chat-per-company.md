# 368f: Likha Chat per company

## Why

The app's staff chat ("Likha Chat": direct chats, group chats, their messages, files and management) lets any CEO
read and manage every conversation on the server. Once two companies are active on one server, one company's CEO
could read the other company's internal chats. 368d already limits the people pickers (chat people, direct chats,
group picks) to the viewer's company; the conversations themselves are not limited yet. Until this is live, no
second company is activated.

**With one company on a server, nothing may change**: same SQL, cache keys, broadcast channels, screens and
permissions, proved by a one-company SQL-log test.

## Decisions already made (do not reopen)

As in `docs/specs/368c-company-shared.md`, `docs/specs/368d-company-gaps.md` and their amendments: every user
belongs to one company; the owner (CEO of the server's own company) sees everything; another company's CEO, admins
and staff see and change only their own company.

| # | Decision | Why |
|---|---|---|
| F1 | A conversation belongs to the company of the user who created it. A conversation whose members span companies (only the owner can create one) is the owner's. | Reviewer, from D1/D12. |
| F2 | A member always sees a conversation they are a member of. A CEO's "manage all chats" power covers only their own company's conversations; the owner's covers all. | Reviewer: CEOs keep managing their own company. |

## Work

1. Find every chat route, controller, Livewire/Blade view, broadcast channel (`routes/channels.php`), job and command
   that lists, reads, searches, exports, downloads files of, posts to, edits, deletes or manages conversations or
   messages. List them in the result.
2. Lists and searches: a non-owner sees only conversations they are a member of, plus (for a CEO with the manage
   power) conversations of their own company. Owner: all.
3. Every conversation or message id route, file download and broadcast channel authorisation: 404 (or channel
   refusal) for a conversation the viewer may not see per item 2.
4. Creating a conversation or adding members: members must be of the creator's company, except for the owner.
5. Company of a conversation: computed from its creator (F1) through the existing user-company helpers; add a
   nullable `host_scope` column only if a query needs it for an indexed filter (INSTANT, no backfill, NULL = server
   company).
6. Unread counts, notifications and nav badges count only conversations the viewer may see.

## Rules
- Do not edit `app/Support/Company*.php`, `CompanySetting` or `routes/console.php`; list what you need. Reuse the
  368d/368e helpers (`UserCompanies::forViewer`, the owner check, `ViewerRows` if present on the base).
- Every item: a two-company test that fails before the fix, plus the one-company check.
- `php -l`; `tests/Feature/Company` and the chat test folders pass; the full suite adds no new failures (known:
  ExampleTest, ItemTableFitScriptTest, SharedPagesBasePinTest `/owner/private`).
- Page text in English. No company name in app code. No attribution lines and no person names in commits.

## Done when
- A second company's CEO cannot list, open, search, download from, post to, edit or delete a server-company
  conversation they are not a member of, and cannot subscribe to its broadcast channel; the owner still can.
- Members keep every conversation they are in.
- One company: SQL logs equal the base.

## Out of scope
Messenger/Facebook customer chats (Botcake), the staff feed, the data move (372).
