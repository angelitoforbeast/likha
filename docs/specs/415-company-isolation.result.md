# 415 Company isolation: result

Branch `feat/415-company-isolation`, from 5d4ff033. Nothing pushed, merged or deployed. One migration, no new table, no
new npm dependency.

Commits: bfebacdf (spec), 1555d612 (walk test and plan), 81e8f69e (company key and the pages), b37a5f11 (tests per page,
company and team; the tagging; `company:shared-rows`), af2aa4ca (reads as before until the migration has run; scan and
route-guard entries), then this file.

## Pages closed and how

The walk on 5d4ff033 (every GET route as a new company's Owner, Likha's CEO and Incepxion's CEO, 437 calls each) found
the other companies' rows on these pages. All of them are closed now:

| Page | What leaked | How it is closed |
|---|---|---|
| `/boardroom/api/agents`, `/boardroom/api/bootstrap` | every company's roles (agents), groups and "has key" | `br_agents` and `br_groups` get `host_scope`. Both models carry the company scope (`BelongsToCompanyWhenMigrated`: spec 368's `BelongsToCompany`, which stays off until the column is there). The bootstrap's credentials are read for the company's own agents only. A role's handle is unique per company. A role or group of another company is a 404. |
| Boardroom background work (meetings, turns, presenter) | none, but it must keep working | It reads its agents by the ids the meeting already holds, with `withoutGlobalScope('company')`, so a meeting runs whatever company the worker runs as. On create, a group id must be the company's own. |
| `/chatbot/sequences`, `/chatbot/sequences/{id}` | every company's sequences | `chatbot_sequences.host_scope`. Pages read through `ChatbotSequence::ofCompany()`: the company's own sequences, plus the ones it shares (see below). Another company's sequence is a 404 on view, edit and update. The name is unique per company. |
| `/chatbot/sequences/{id}/subscribers` | every company's subscribers and page names | The subscribers are read on the company's own pages only (`Company::scope` on `page_id`). The page filter lists the company's own pages only (`ownPages`: `pageMap` filtered by `Company::ofPageId`). For a shared sequence each company sees only its own subscribers. |
| `/chatblast/campaigns/data`, `/chatblast/sequence/data` | every company's Chatblast messages | `chatblast_messages.host_scope`. `ChatblastMessage::ofCompany()` returns the company's own messages, plus the messages its own sequences send (a message sent by sequences of two companies before 415 is listed for both and keeps sending for both). Rename, duplicate, delete and edit of another company's message are a 404. Putting another company's message on a step is a 422. The name is unique per company. |
| `/chatbot/flows/{id}/graph` (the flow editor's sequence list), the inbox's sequence list and subscribe | the sequence list of every company | `ofCompany()`. The inbox's subscribe takes only a sequence the company sees. Flows stay shared (owner's decision). |
| `/order-encode/final` | the address question's sequence list | `ofCompany()`. Saving another company's sequence as the address question is refused. |

Sending is unchanged. The sequence tick, `BotConfigCache::sequence`, `Chatblast::resolve` and the send jobs read a
sequence or a message by id, without the scope. A shared sequence or message keeps sending for every company that uses
it, once, as before. Tests check this.

Spec 381's allow lists: the route guard's Boardroom entry (`br_agents|groups|group_agents|credentials`, "known, no
company key, follow-up") is narrowed to the link and key tables (`br_group_agents`, `br_credentials`), which are read by
the ids of the company's own agents and groups. Four scan entries were added, each with its reason: `ownPages`, plus the
migration's three one-time reads in `SharedRows`. No entry for the closed pages was left in the allow lists.

### The team filter (389/411 switch)

When the company's "Page access follows the org chart" switch is on and the person is not CEO or Owner, the by-page reads
of these pages are cut to the person's team pages (`TeamScope::byChart()` / `byChartIds()`, the same rule as 411):

- Sequence list counts and the subscribers page (rows and page filter).
- Chatblast campaigns and sequence data: sent counts and the pages list. A page outside the team can't be added to a
  sequence (a page already on it stays).
- Order-encode final: pages, tiles and rows.

With the switch off, or for the CEO and the Owner, nothing changes.

## Shared sequences and the company of the old rows

Old rows stay NULL (the server's own company). The migration then calls `SharedRows::tagAll()`. With one active company
on the server, `tagAll()` reads and writes nothing. Every live server serves one company today, so on Likha and
Incepxion the migration only adds the columns and indexes. No row changes there, and no sequence is shared.

On a server with two or more active companies, `tagAll()` decides each row by its use:

- Sequence: by the companies of the pages of its subscribers (`chatbot_sequence_subscriptions.page_id`, read in id
  chunks), the pages whose chatbot flow names it, and each company's address question.
  - Used by one company only: it goes to that company.
  - Used by several companies: it stays with the default company if that company is among them, otherwise with the
    company that has the most subscribers.
  - Every other company that uses it is put on the shared list (`app_settings` `chatbot.sequences.shared`,
    `{company: [ids]}`). It sees the sequence and its own subscribers only, and its subscribers keep moving.
  - The report gives counts per sequence and company: subscribers, active subscribers, flows, and whether it is the
    address question.
- Message: by the companies of the sequences that send it (`step_messages`). Only a message sent by one other company
  moves to that company. A message sent by several companies stays with the default company and is listed for each of
  them by use.
- Role (agent): by the companies of the people whose meetings it sat in. Only a role used by one other company moves.
- Group: moves to a company when all its roles are that company's.

To see the counts on a server before or after the release, run `php artisan company:shared-rows` (read only). It lists
every sequence used by more than one company, with its counts per company, and the shared list. With one active company
it prints "No sequence is used by more than one company."

How the Boardroom rows were decided (the spec asked for this): there is no company field in a role's or a group's
content. The only signal is who used them (meetings → people → company), so that is the rule. On today's single-company
servers every role and group stays the server's own.

## Migration

`2026_12_17_415000_add_host_scope_to_shared_company_tables.php`, which runs with plain `migrate`:

- `br_agents`, `br_groups`, `chatblast_messages`, `chatbot_sequences`: `ADD COLUMN host_scope VARCHAR(20) NULL,
  ALGORITHM=INSTANT` (metadata only; it fails rather than copy). Lock wait is capped at 5 s and the step is skipped when
  the column is there.
- Unique name or handle → unique (name, host_scope): `DROP INDEX …, ADD UNIQUE INDEX …, ALGORITHM=INPLACE, LOCK=NONE`.
  These tables have a few hundred rows at most.
- Then `SharedRows::tagAll()` (nothing on a one-company server).
- `down()` refuses while any row carries a company, and otherwise restores the old unique indexes and drops the columns.
- Code released before its migration (the Likha hook does not migrate) reads as before. `HostColumn::has()` checks the
  column once per connection, and the scopes add no clause until it is there.

## Walk result per company

`tests/Feature/Company415/CompanyIsolationWalkTest.php` builds three companies: Likha (default), Incepxion, and a new
company "walk-clinic" made the way sign-up makes one (spec 414's walk, ported). It seeds rows of each company, including
Boardroom roles and groups, sequences and messages for the new company. It then calls every GET route as each company's
top person, calling routes that take an id with the other companies' ids. It fails on any other-company marker in a
response, and on any 500.

| Company (as) | Calls | Other-company rows | 500s | Allowed |
|---|---|---|---|---|
| New company (Owner) | 437 | 0 | 0 | none |
| Likha (CEO) | 437 | 0 | 0 | `/chat/2` (see decisions) |
| Incepxion (CEO) | 437 | 0 | 0 | none |

On 5d4ff033 the same walk fails for all three companies (the pages in the table above).

## Tests

New: `tests/Feature/Company415/` has 19 tests and 204 assertions, all passing.

- `CompanyIsolationWalkTest` (3): the walk above.
- `ClosedPagesTest` (12): each closed page per company (Likha, Incepxion, the new company).
  - Name and handle unique per company.
  - A shared sequence's subscribers are each company's own.
  - Team switch off and on for the subscribers, the list counts, the Chatblast data and pages, the page add, and the
    order-encode pages and tiles.
  - The flow editor, inbox and order-encode sequence lists, and the address question save.
  - Sends unchanged: a sequence and a message read by id from another company's context; a meeting runs its roles by id.
- `SharedRowsTagTest` (4):
  - One company: nothing read or written.
  - Two and three companies: each row tagged by its use, a shared sequence with its counts, a second run unchanged, and
    the report command.
  - The migration's SQL and unique per company.
  - `down()` refuses.

Existing folders run alone on the head, all passing: Boardroom (80, 3 skipped as before), CompanyMove (147, Catalog
included), OrderEncode (1569), Org411 (13), Company/368b/A (117), Company/381 EveryGetRoute and L11SequenceNames,
CompanyScanTest, ChatblastPausePerCompany, Chatblast's Message, Campaign, SequenceSteps, SequencePages and
SequenceEngine tests.

Full suite (`C:/tools/likha-prun.sh … 12`; base is a `git archive` of 5d4ff033 with its own copy of vendor):

| Run | Units | Tests | Failing units |
|---|---|---|---|
| Base 5d4ff033 | 420 | 11178 | 7 |
| Head (before this file) | 421 | 11197 (+19, Company415) | 6 |

Failing in both (known): ExampleTest, ItemTableFitScriptTest, SequencePoolThroughputTest BP_2_H,
MarketingSummaryPerfTest S_395_1 and S_395_3, Read395PinTest data-marketing and daily-ceo.

Failing on base only (load): FreezeSentinelTest, ChatPerCompanyTest 368f_3, AstraAddressRulesTest S_26_18,
AstraReplayCommandTest S_31_3. All of them pass on head.

Failing on head only, both timing tests under the parallel load: BigBroadcastTest S_167_1 (5,000 messages) and
GatewaySendStallsTest S_383_A_4 (the drive gap under 50 ms). Run alone on head they pass (10/10 and 14/14).

No new failure from this work.

`npm run build` passes (vite, 8.96 s).

## Not done / decisions needed

1. **`/chat/{id}`: the owner sees every company's chats.** This is spec 368f F2: the default company's CEO is "the
   owner" and oversees all companies' chats. The walk allows it for Likha's CEO only, with that reason. If the owner
   should not see them, that is a change to 368f F2. I did not change it.
2. **CompanyMove's catalog matches `br_agents` by handle and `chatblast_messages` by name across companies.** Now that
   both carry `host_scope`, a move should match within the target company. Its tests pass, but the mapping ignores the
   company. Follow-up.
3. **The default company's names** (`host_scope` NULL) are unique by the pages' check only, because MySQL lets NULLs
   repeat in a unique index. The only gap is two saves at the same instant. Other companies are unique by the index.
4. **A new company has no Boardroom group** and no page to make one (groups were only ever seeded). It sees an empty
   Boardroom until one is added.
5. **A campaign's settings** (statuses, days, its own page list) are shown unfiltered to a team member when the switch
   is on. Only the counts and the page choices are cut to the team.
6. **`br_model_capabilities`** stays a shared registry of models. It holds no company data.
