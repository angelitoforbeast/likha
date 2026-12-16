# 415 Close the pages every company still shares

Base: `5d4ff033` (specs 410, 411, 413). Work branch: `feat/415-company-isolation`.
Save this text as `docs/specs/415-company-isolation.md` in your first commit; fill `docs/specs/415-company-isolation.result.md` at the end.

## Why

Spec 414 walked every page as a newly approved company and found pages that show Likha's and Incepxion's data to every company. Before sign-up opens to anyone, each company must see only its own data, and inside a company the org chart's page access (spec 411 amendment 3 switch) applies where data is by page.

Found by the walk (`docs/specs/414-company-signup.result.md` on branch `feat/414-company-signup`, read it with `git show feat/414-company-signup:docs/specs/414-company-signup.result.md`): `/boardroom/api/agents`, `/boardroom/api/bootstrap` (Boardroom has no company key), `/chatbot/sequences`, `/chatbot/sequences/{id}`, `/chatbot/sequences/{id}/subscribers` (subscriber list shows other companies' page names), `/chatblast/campaigns/data`, `/chatblast/sequence/data`, `/order-encode/final`. Also check spec 381's allow list (`tests/Feature/Company/scan-allow.php` and the 381 page walk) for any other shared page.

## Decisions already made (do not reopen)

| Decision | Why |
|---|---|
| Every page and read is per company. Where its data is by page, the team filter of spec 389/411 applies too (when the company's "Page access follows the org chart" switch is on). | Owner, 2026-12-17: "per company, pero org/team na nga to diba?" |
| Chatbot **flows** stay shared by every company (list, editor, field names). | Owner: flows of one company are visible and usable by all companies, on the site only. |
| Sequence **subscribers** are never shown to another company. Sequences themselves become per company; if a sequence is used by pages of more than one company today, report it with counts and keep it working for both (no message to a customer may stop or double). | Subscribers are customer data. |

## What to build

1. A company key or company rule for each shared page's data (follow the 368/381 patterns: `Company::scope`, page-name rule, company rows); Boardroom gets a company key (migration allowed; existing rows go to the server's own company, Likha, unless their content says otherwise; say how you decided).
2. The team filter on the by-page ones (Chatblast campaigns and sequence data, sequences' subscribers, order-encode final) when the switch is on.
3. Extend the company page walk test (the 414 isolation walk) so it fails on any page that shows another company's rows, and run it for a new company, Likha and Incepxion.

## Constraints

- Site repo only. No customer message may be lost, stopped or sent twice: running campaigns and sequences keep sending exactly as before.
- Migrations with plain `migrate`; online-safe on big tables (or `later/` with the 410 pattern).
- Commit messages: no attribution lines, no personal names; the spec number is allowed. Never bare `git stash`. Never open `.env`.
- Risk tier: high (data isolation, live sends).

## Done when

1. The page walk shows no page with another company's rows (flows excepted), for a new company, Likha and Incepxion.
2. Tests for each closed page per company and per team (switch on/off); sends unchanged (existing Chatblast and sequence tests pass).
3. The full suite adds no new failures against 5d4ff033 (runner `bash C:/tools/likha-prun.sh <worktree> <outdir> 12`; known failures: ExampleTest, ItemTableFitScriptTest, SequencePoolThroughputTest, AstraReplayCommandTest, MarketingSummaryPerfTest S_395_1/S_395_3, Read395PinTest data-marketing/daily-ceo, timing tests under parallel load). `npm run build` passes.

## Budget

Large job. Two attempts per failing step, then stop and report.
