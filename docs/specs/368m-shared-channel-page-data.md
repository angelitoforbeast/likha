# 368m: shared channel names, page-level data per company

Base: `feat/368l` at `2d0c8c6b`. Branch `feat/368m`.

## The owner's rulings

- Shared channel names (TELE, 4RO, FF, …) keep the same name in both companies.
- The company recorded on each order decides who sees the order.
- Each company sees only its own data.

## Problem

Spec 372 found that after the Likha move, the page-level tables with no company column would show a Likha viewer
Incepxion's rows on a shared channel name, or hide them both ways. The owner's ruling needs both companies to keep the
name and each to see only its own notes, exclusions, snapshots and settings for it.

## Scope

1. Page-level tables get a company column, the 368l way:
   - An additive nullable `host_scope` column. NULL means the server's company.
   - Unique keys are widened with `host_key = COALESCE(host_scope, '')`.
   - Every read and write goes through one helper, `App\Support\PageRows`. For Eloquent models this is the trait
     `HasPageRows`.

   | Table | Unique key widened | Readers and writers |
   |---|---|---|
   | `page_day_actions` | (page_key, ts_date) | OwnerPrivateController: summary, breakdown, save, logs |
   | `page_day_action_logs` | none | as above |
   | `page_day_claude_actions` | (page_key, ts_date) | PageDayClaudeActionService |
   | `page_day_claude_action_logs` | none | as above |
   | `page_day_ceo_actions` | (page_key, ts_date) | PageDayCeoActionService |
   | `page_day_ceo_action_logs` | none | as above |
   | `cpp_snapshots` | (snapshot_date, snapshot_bucket, page_name) | CPPController snapshot save and timeline reads, MetaAds HourlySpend and HourlyTimeline |
   | `supply_excluded_pages` | (page_name) | `SupplyExcludedPage` model: `excludedSet()`, the excluded-pages screen |
   | `conversation_flow_contents` | (page_name, flow_name) | `ConversationFlowContent` model (replaces its page-name scope) |
   | `page_settings` | none (one active row per page, provider and key is kept in code) | PageSettings: read by name, cache, write, the cell save |

2. **Shared channel ownership.** A page name tagged to company T (its `site/company` row) that is a channel in T's
   list and in company C's list (`company.<slug>.orders.channel_prefixes`, `OrderChannels`, the definition 372 and the
   368g G3 check use) counts as C's own page too:
   - `Company::ownsPage(page, co)` is the new rule.
   - `ensurePage` and `BelongsToCompanyPage::ownsPage` use it.
   - `pageNameTaken` does not refuse a shared channel.
   - A name that is not a channel in both lists stays single-owner and is still refused.
3. **`page_settings` on a shared channel.** These reads and writes are kept to the viewer's company:
   - the reads by name (`get`, `all`, `allWithIds`, `preload`);
   - the cache keys (per company; the server's company keeps today's keys);
   - `pageQuery`;
   - `set()`.

   Pages that are not shared channels read and write as before.
4. **`pancake_id`.** A Pancake page id is one Facebook page and cannot belong to two companies, so it keeps its
   page-name company. The two unscoped reads now take the page-name scope the mapping screen already uses:
   - the conversation list dropdown;
   - `PancakeChat::pageId`.

## Rules

- One company: byte-identical SQL and cache keys (fixture `tests/Feature/Company/368m/OneCompanySqlTest.php`).
- Migrations:
  - INSTANT `ADD COLUMN`s, `lock_wait_timeout` 5.
  - The unique swaps are `ALGORITHM=INPLACE, LOCK=NONE`; an index build cannot be INSTANT.
  - With more than one company, `up()` tags the NULL rows of another company's page (`Company::tagOf`), as 368l does.
  - `down()` refuses while any row is tagged.
- Tests (each fails before):
  - Two companies sharing TELE: each sees only its own notes, exclusions, CPP snapshots, flows and settings, and writes
    go to its own.
  - Non-channel shared names are still refused.
