# 415 plan: close the pages every company still shares

Base `5d4ff033`, branch `feat/415-company-isolation`. Spec: `docs/specs/415-company-isolation.md`.

## What the walk shows at base

The 414 walk, ported as `tests/Feature/Company415/CompanyIsolationWalkTest.php` and made strict (any marker of another
company is a leak; run as a new company's Owner, a Likha CEO and an Incepxion CEO, id routes with both companies' ids),
fails at base on: `/boardroom/api/agents`, `/boardroom/api/bootstrap`, `/chatblast/campaigns/data`,
`/chatblast/sequence/data`, `/chatbot/sequences`, `/chatbot/sequences/{id}`, `/chatbot/sequences/{id}/subscribers`,
`/order-encode/final`, `/chatbot/flows/{id}/graph` (its sequence list), and for the Likha CEO `/chat/{conversation}`
(spec 368f F2: the server company's CEO oversees every company's chats; by design, listed as a decision).

## The rule for each closed table (368 patterns, no new table)

| Table | Company key | Old rows | Reads |
|---|---|---|---|
| `br_agents`, `br_groups` | `host_scope` (NULL = the server's own company), `BelongsToCompany` | NULL (the server's company). On a server with more than one active company: an agent used in meetings of one other company's people only goes to that company; a group follows the agents in it when they are all of one other company. | Every page read through the model scope. The background meeting work (orchestrator, turn runner, presenter by id) reads by id without the scope, so a running meeting never loses its agents. Handle unique per company. Credentials follow their agent. |
| `chatblast_messages` | `host_scope` | NULL; with several companies: a message used only by one other company's sequences goes to it. | A company sees its own messages plus the messages its own sequences use (a message used by two companies' sequences keeps working for both and is listed for both). Sending reads by id, unchanged. Name unique per company. |
| `chatbot_sequences` | `host_scope` | NULL; with several companies: by the companies whose pages have its subscribers. One company: it. Several: the server's company if among them, else the one with the most subscribers; each other company gets the id in the shared list row `chatbot.sequences.shared` (JSON company => ids), with the counts reported by `chatbot:sequence-companies`. | A company sees its own sequences plus its shared ones; subscribers always only on its own pages. Sending reads by id, unchanged. Name unique per company. |

## Team filter (spec 389/411, only when the company's "Page access follows the org chart" switch is on)

`TeamScope::byChartNames()`: the signed-in person's team page names when the switch is on, else null (no narrowing).
Applied to: `/chatblast/campaigns/data` (sent counts, page list), `/chatblast/sequence/data` (counts, page list),
`/chatbot/sequences` (counts), `/chatbot/sequences/{id}/subscribers` (rows, page filter list), `/order-encode/final`
(orders, page list).

## Steps (tests first, a commit each)

1. Walk test ported (fails at base), per-page tests per company and per team (fail at base).
2. Boardroom: migration, models, controllers, background reads by id.
3. Chatblast messages: migration, visible rule, writes stamp the company.
4. Chatbot sequences: migration and shared list, visible rule in the list, editor, subscribers, flow editor, inbox,
   order-encode final; report command.
5. Team filter on the by-page reads.
6. Walk green for the three companies; scan and 381 allow lists updated with reasons; full suite against base; build.
7. Result file.
