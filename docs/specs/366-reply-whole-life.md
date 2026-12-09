# 366 — One outgoing message, one row: sender, echo, delivered, seen, clicked, error code on `chatbot_replies`

**Project:** Likha / Incepxion.pro (same code). Chatbot replies keep their whole life in one row.
**Stack:** Laravel 11, PHP 8.3, MySQL 8.4 (RDS), Redis queues, Blade.
**Shape:** change · **Weight:** architectural · **Risk tier:** high. Gateway events are untrusted input, and the table has tens of millions of rows in production.

> Committed with the work as `docs/specs/366-reply-whole-life.md`. Names no people and no decision ids.

---

## Why

Today every message our bot sends is stored twice:
- once as a `chatbot_replies` row;
- again as an `echo` row in `chatbot_events` when Meta echoes it back.

**Measured on Incepxion.pro, 2026-12-09 20:50–22:26.** Echo rows by sender:

| Sender | Echo rows | What it is |
|---|---|---|
| forbeast | 42,170 | our own bot |
| botcake | 27,610 | our own bot (Botcake carries it on Botcake-route pages) |
| person | 898 | a person (about 1%) |

**What is missing on the site:**
- delivered and seen are not stored anywhere;
- the Meta error number of a failure exists only inside the error text.

**What the owner wants.** One outgoing message = one row in `chatbot_replies`, carrying its whole life: who sent it, sent or failed, echoed, delivered, seen, clicked, and the Meta error code.
- Echoes of our own sends stop creating rows.
- Messages from people and other apps become one `chatbot_replies` row each, with their sender.

**Why now.** This prepares the sites so that a later change can make the gateway (incepxionbot) keep no data of its own. The gateway will then forward delivery and read events, and this spec already accepts them.

## Stories

Add these to `qa/stories.md` under `## Slice 366 – One row per outgoing message`.

This spec changes some existing stories. Rewrite their cases for the new place and keep their numbers:
- S-183.1, .1b, .1c, .2, .3, .4, .6
- S-202.1a, .2a, .3a, .5a
- S-156.1
- S-163.1, .1b
- S-182.1
- S-184.2
- S-153
- S-155
- S-074.x
- S-149.24, .25
- S-117.14
- S-111.5

**S-366.A (P1). The reply row carries its whole life.** New columns on `chatbot_replies`: `sender`, `message_ids`, `echoed_at`, `delivered_at`, `seen_at`, `clicked_at` and `error_code`. Independent test: migrate, then read an old row.

| Case | Type | Given / When / Then |
|---|---|---|
| A1 | happy | After the migration, every old row has `sender = 'bot'` and the other new columns are null. The row count and all old values are unchanged. |
| A2 | negative | Running the migration again, or after a half-applied run, does not fail and adds no duplicate column. |
| A3 | edge | The migration adds columns with `ALGORITHM=INSTANT` and adds no index. If MySQL cannot add them instantly, the migration fails instead of copying the table. |
| A4 | edge | New code running before the migration still sends and still receives echoes, and writes nothing to missing columns. The existing column guards (`hasVia`, `hasRaw`) show the pattern. |
| A5 | edge | Every send our app makes stores `sender = 'bot'`: gateway, Botcake, Inbox manual, sequence, pool, failover, and chatblast through replies if any. `message_ids` is a JSON list of strings, never numbers. |

**S-366.B (P1). An echo of our own send marks the reply and adds no row.**

| Case | Type | Given / When / Then |
|---|---|---|
| B1 | happy | Given a gateway reply whose `message_ids` hold M, when an echo with mid M arrives, then that row's `echoed_at` is set to the echo's Meta time. No new row is added to `chatbot_replies`, and no echo row to `chatbot_events`. |
| B2 | happy | Given a Botcake-route reply (`via = botcake`, no mid), when a Botcake-app echo arrives for the same page and psid with the same `ChatEchoes::hash` within the match window, then `echoed_at` is set on that row and no row is added. |
| B3 | edge | Given the echo arrives before send_status (`message_ids` still null), then it is retried later, like send_status (`SEND_STATUS_RETRIES`). After send_status stores the mids, the retry sets `echoed_at`. |
| B4 | edge | Given there is still no match after the retries, then the echo is stored as one `chatbot_replies` row with `kind = 'echo'` and `sender` set to the app's sender value (for example `forbeast` or `botcake`). Nothing is lost. |
| B5 | negative | Given the same echo twice (same mid), then `echoed_at` keeps its first value and no row is added. |
| B6 | edge | Given two replies with the same text to the same customer on a Botcake page, when two echoes arrive, then each echo marks a different reply. One echo never marks two rows. |
| B7 | negative | Given the same hash but the reply was sent outside the window, or the same text for another customer or page, then there is no match. |
| B8 | edge | Differences in case, spacing and Filipino letters ("Maraming SALAMAT,  po!") still match through the hash. |
| B9 | edge | An image-only reply matches by mid on the gateway route. On the Botcake route it matches by the `[Image]` hash, or stays unmatched and is stored as in B4. |
| B10 | edge | Given a send with several mids, an echo of any one of them sets `echoed_at` on that row. The first echo wins. |
| B11 | negative | An empty mid, a psid equal to the page id, or bad ids get the existing `echo_no_id` handling. |

**S-366.C (P1). Another sender's echo becomes one row.**

| Case | Type | Given / When / Then |
|---|---|---|
| C1 | happy | A Page Inbox echo (app 263902037430900) becomes one `chatbot_replies` row with `kind = 'echo'`, `sender = 'person'`, `status = 'sent'`, the text, `sent_at` = Meta's time, `echoed_at` set and the mid in `message_ids`. No echo row is added to `chatbot_events`. |
| C2 | happy | Echoes from Chatbot Builder, from an unknown app, and from a Botcake send matching none of our rows each become one row, with sender `chatbot_builder`, `other` and `botcake`. |
| C3 | negative | The same mid twice gives one row. Two different echoes with the same text give two rows. |
| C4 | edge | Long text is stored in `content` in full, with the same limits as other replies, and Filipino characters stay intact. The hash covers the full text. |
| C5 | edge | An attachment-only echo is stored with content `[Image]` or similar, as today. It is stored even when the page is on Botcake or the bot is Off. |
| C6 | negative | A person's echo still does not pause the bot (S-183.2 holds). |
| C7 | edge | These rows are never counted as bot replies (see S-366.G). |

**S-366.D (P1). send_status keeps the message ids and the Meta error code.**

| Case | Type | Given / When / Then |
|---|---|---|
| D1 | happy | A send_status with `send.message_ids` [M1, M2] stores both in `message_ids`. The confirmed status and time work as before. |
| D2 | happy | A failed or partial send_status with `send.error_code` 551 sets `error_code = 551`. `error`, `status` and the failover are unchanged. |
| D3 | negative | A sent status with no code leaves `error_code` null. A non-numeric or out-of-range code also gives null, with no error, and the reply is still confirmed. |
| D4 | edge | A repeated or batched send_status leaves `message_ids` and `error_code` unchanged. |
| D5 | edge | `message_ids` with more than 20 entries or non-string items is cleaned and capped at 20 strings of at most 191 characters each. |
| D6 | edge | A Botcake failure with a known Meta code (a "(#551)" in the error, or a code field) stores `error_code`. An unknown code gives null. |
| D7 | edge | An echo waiting under B3 finds the row once send_status has stored the mids. |

**S-366.E (P1). Delivered and seen set their times once.** These are new gateway event types; the contract is under Constraints.

| Case | Type | Given / When / Then |
|---|---|---|
| E1 | happy | A delivery with mids [M1] sets `delivered_at` on the row holding M1. Other rows of that customer are not changed. |
| E2 | happy | A delivery with only a watermark sets `delivered_at` on every row of that customer on that page that was sent at or before the watermark and has no `delivered_at` yet. |
| E3 | happy | Given a read with watermark W, three replies sent before W and one after, then the three get `seen_at` (Botcake-route replies too) and the later one does not. |
| E4 | negative | A later read keeps the earlier `seen_at` values. The same event twice changes nothing and is counted as a repeat. |
| E5 | negative | A read for customer A never touches customer B, or A's rows on another page. |
| E6 | negative | An unknown page, a bad signature or a bad body gets the same response as other events, and nothing changes. A customer with no replies is accepted and counted as unknown, with no error. |
| E7 | edge | A watermark in milliseconds is converted to app time. A watermark equal to `sent_at` is included. |
| E8 | edge | Watermark events never wait or retry. A delivery with mids that match nothing gets the send_status retries, then is counted as unknown. Delivered or seen on a failed reply does not change its status. |
| E9 | edge | The update uses the `(page_id, psid, sent_at)` index and touches only rows whose target column is still null. Evidence: a query plan or a query-count test. |
| E10 | edge | Rows with `kind = 'echo'` (people and other apps) also get `delivered_at` and `seen_at` from the watermark. No bot count changes. |
| E11 | edge | On Botcake-route pages, delivery and read are applied, not dropped (S-111.5 is rewritten). |

**S-366.F (P2). A button or quick-reply tap marks the reply that offered it.**

Meta's tap carries no id of the message that held the button. The rule is therefore: mark the latest `sender = 'bot'` reply to that customer on that page that was sent before the tap and whose content offered a button or quick reply with exactly that payload.

| Case | Type | Given / When / Then |
|---|---|---|
| F1 | happy | Given a reply with button payload `P1`, a postback `P1` sets that row's `clicked_at` to the tap time. |
| F2 | happy | A quick reply tap (`quick_reply_payload`) works the same way. |
| F3 | negative | A later reply without that payload, and replies to another customer or page, are not touched. |
| F4 | negative | Given the same payload in an older and a newer reply, only the newest one sent before the tap is marked. |
| F5 | negative | A second tap keeps the first `clicked_at`. |
| F6 | negative | A payload that no reply offered (persistent menu, ad referral, old message) sets nothing and fails nothing. The flow runs as today. |
| F7 | edge | A tap timed before `sent_at` does not match. Payloads with Filipino letters, 1,000 characters or JSON match exactly. |

**S-366.G (P1). Every report gives the same answer.** Build the same data before and after the change, including person, botcake and other-app rows, and compare.

| Case | Type | Given / When / Then |
|---|---|---|
| G1 | happy | These give the same numbers as before: Bot Health tiles and who-answered, Results, ResponseSpeed, LiveFeed, MissedReplies, flow counts, sequences, tags (`replied_at`), the Replies tab and the signed read API (SiteRead). |
| G2 | negative | A person row is never used by FlowRun last reply, FlowEngine previous sends, ChatbotTags reply credit, MissedReplies "answered", the InboxFilters last status or the SendStatus near-time match. |
| G3 | happy | The Inbox thread shows each person or other-app row once with its label ("Person", "Chatbot Builder", "Botcake", "Other app"). Our own replies show as "Bot · via …", with no duplicate of our own sends (S-117.14). |
| G4 | happy | Bot Health unanswered (S-183.3), double reply (S-183.4, S-202.x) and ForbeastWatch evidence (S-183.6) give the same counts. Our own reply counts as an answer at `echoed_at`, else `confirmed_at`, else `sent_at`. |
| G5 | edge | `ChatEchoes::latest()` returns the same sender, time and text from the new place. |
| G6 | edge | S-202.5a: the query count is the same for 1 pair or 40. |
| G7 | edge | On the switch day, old echo rows still in `chatbot_events` (up to 30 days) and new rows in `chatbot_replies` both show, with no duplicates and no gap. |
| G8 | edge | The 30-day `chatbot_events` prune does not touch `chatbot_replies`. The 7-day CBB lookback reads the `sender = 'chatbot_builder'` rows. |
| G9 | edge | Counts grouped by `kind` never mix `kind = 'echo'` rows into the `send` counts. |
| G10 | edge | Bot Health and Results scan no more rows than before. Evidence: query plans on a seeded table. |

**S-366.H (P2). Both sites.**

| Case | Type | Given / When / Then |
|---|---|---|
| H1 | happy | Likha and Incepxion.pro have the same columns, defaults and behaviour. |
| H2 | edge | For Incepxion's second gateway (`incepxionbot`, `INCEPXIONBOT_APP_ID`), its echoes set `echoed_at`, the sender stays `bot`, and the route label "Bot (Incepxionbot)" still shows. |
| H3 | edge | All new page text is in English. |
| H4 | edge | After the 30-day overlap, nothing depends on `chatbot_events` echo rows. The result lists any remaining readers for a follow-up removal. |

**S-366.I (P2). Staff can see a message's status.**

| Case | Type | Given / When / Then |
|---|---|---|
| I1 | happy | In the Inbox thread, each outgoing message shows one status (Failed with the error code, Sent, Delivered or Seen), plus "Clicked" when set. The time shows on hover. |
| I2 | happy | The Replies tab detail of one reply shows the sender, the error code and every time: sent, confirmed, echoed, delivered, seen, clicked and replied. |
| I3 | edge | Old rows with null times show only what they have. No "Seen" is guessed. |

**Tests.**
- Write one failing test per case first, named with its case ID (`S-366.B2 …`), at the seam the case describes: the gateway event job, the service or the rendered page.
- Expected values come from the case, never recomputed the way the code computes them.
- If the code shows a gap that no case covers, ask the reviewer first, with a numbered question.

## Constraints

**Decisions already made.** These are settled with the owner; don't reopen them unless something is actually broken.

| Topic | Decision |
|---|---|
| Shape | Seven new columns on `chatbot_replies` and no new table. Existing rows get `sender = 'bot'`; the other new columns are not backfilled. |
| `sender` values | `bot` means every row our app creates. A row created from an echo carries the echo's `ChatEchoes::sender()` value: `person`, `botcake`, `chatbot_builder`, `other`, or `forbeast`/`incepxionbot` for an unmatched own echo. |
| Echo-created rows | `kind = 'echo'` and `status = 'sent'`; flow, node, chat, sequence, `via` and `user_id` are null. Existing `kind = 'send'` filters then ignore them. Readers that don't filter on `kind` add `sender = 'bot'`. |
| Own-bot echo | Updates `echoed_at` only. On the gateway route it matches by mid in `message_ids`. On the Botcake route, which returns no Meta id, it matches by page + psid + text hash within the window. It retries like send_status; if still unmatched after the retries, it becomes one row (B4). |
| Delivered and seen | Each is set once, and the first time wins. A read uses the watermark (everything at or before it). A delivery uses its mids when present, else the watermark. Watermark events are not retried. |
| Click | The payload-match rule in S-366.F. Meta gives no link to the original message. |
| error_code | Taken from send_status `send.error_code`, and from Botcake failures with a known Meta code. The `error` text stays as it is. |
| "Answered" time | `echoed_at`, else `confirmed_at`, else `sent_at`. |
| Old echo rows | Not migrated. Readers read both places until the old rows age out (30 days). Removing the old reader is a follow-up. |
| Gateway | Not changed here. The site accepts the delivery and read event shape below now; the gateway starts sending it in a later change. |
| Both sites | Same code, same migration and same behaviour on Likha and Incepxion.pro. |
| Page text | English. |

**Gateway event contract.** These are new types, with the same signature and envelope as the existing gateway events.
- `type: "delivery"`: `page_id`, `psid`, `watermark` (int, ms), and optionally `mids` (a list of strings; at most 100 are accepted).
- `type: "read"`: `page_id`, `psid` and `watermark` (int, ms).
- `send_status` already carries `send.message_ids` (a list of strings) and `send.error_code`. `HandleGatewayEvent::send()` must keep `message_ids`.
- Echoes may later carry the Send API `metadata`, which the gateway may set to `client_ref`. If it is present it may be used as the first match key, but the spec must work without it.

**Content and data.** Production volumes on Incepxion.pro, 2026-12-09. These are for sizing, not instructions.
- About 150,000 `chatbot_replies` rows in two evening hours: 92,594 via Botcake and 57,406 via the gateway.
- `chatbot_replies` is about 80 GB.
- The database is MySQL 8.4, so instant ADD COLUMN is available.

**Threat model.**
- **Untrusted:** every gateway event body (ids, mids, watermarks, payloads, texts, app ids), Botcake API responses and customer text. Validate lengths and types, treat them as data, and never build SQL from them.
- **Trusted:** repo files, config and env.
- **Risk is high:** untrusted input reaches writes on a very large live table, and a wrong UPDATE could mark thousands of rows or lock the table. Every UPDATE is therefore bounded by page_id + psid + a time range on the existing index, and touches only rows whose target column is null.
- A major finding needs a one-line realistic scenario. Fix loops stop after two.

**Rules**
- Don't start other Claude Code sessions; use subagents inside this session. Run developer and reviewer subagents in the foreground.
- Talk only to the reviewer. Plan first and save the plan as `docs/plans/366-reply-whole-life.md`. Send it, wait for the OK, then build.
- Commit messages and the PR body carry no `Co-Authored-By`, `Claude-Session` or "Generated with Claude Code" lines.
- Code comments explain the reason itself and never name people or decision ids. The spec number may appear in branch names and commits.
- No commands that start with an environment variable.
- Downloads: none.
- Database: never run anything against production. Tests use the local or test database only.
- Migration: use `ALGORITHM=INSTANT` for every added column. Add no index and no data UPDATE; the `sender` default covers the old rows.
- Keep context small: send long outputs to files and read only their last lines. Commit after every passing slice.
- UI cases behind sign-in use the seeded test user of the local app, never a real person's account.
- All page text is in English.

## Budget

- **Attempts:** at most 2 tries at the same step. Then stop and report what you tried and what you need.
- **Size:** large. Work in stages:
  1. columns and send_status;
  2. own-bot echo;
  3. other echoes and readers;
  4. delivered and seen;
  5. click;
  6. display.

  If it turns out much bigger, stop and report before going on.

## Done when

- [ ] Cases S-366.A1 to S-366.I3 pass, each with a test named after it. The rewritten cases of the existing stories listed above pass.
- [ ] The result has a red line (test name, first failure line) for every slice, watched before the code was written.
- [ ] The full test suite adds no new failures compared with the base branch.
- [ ] The migration is shown to be instant on a local MySQL 8.4 with a seeded `chatbot_replies` of at least 1M rows, with the time printed.
- [ ] The result lists the production pre-check for the deploy: `TOTAL_ROW_VERSIONS` of `chatbot_replies` in `INFORMATION_SCHEMA.INNODB_TABLES` must be below 57, because instant columns are limited to 64 row versions.
- [ ] The result lists every reader of `chatbot_replies` and of echo rows, what it counts, and what was changed in it (or why nothing was needed).
- [ ] `qa/stories.md` has this slice and the rewritten cases, with "Last run" filled from the review.
- [ ] `docs/specs/366-reply-whole-life.result.md` is filled in.

## Out of scope

- Any change in the gateway (incepxionbot): forwarding delivery and read, setting `metadata`, deleting its data.
- Deleting or moving old echo rows from `chatbot_events`, and removing the old echo reader (a follow-up after 30 days).
- Retention of `chatbot_replies` or of its `raw` column.
- Backfilling the new columns for old rows.
- New reports or dashboards beyond S-366.I.

## Report back

Fill in `docs/specs/366-reply-whole-life.result.md` from its template and commit it with the work. Include:
- every ruling you made (`Ruling: <decision> — <why> — <cost if wrong>`);
- the deferred minors.

Then message the reviewer that it's ready.

The PR body carries:
- what shipped;
- the final green output, naming any red test even if it was already red;
- accepted findings, with reasons;
- **Merge danger:** one-way or two-way door, blast radius, and how to revert. The columns can stay; the code can be reverted on its own.

Before opening the PR, confirm the base branch is `main` at the live commit, and run the full suite on the tree that will be merged.
