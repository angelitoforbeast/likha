# 353: Botcake failover also covers "held: page_restricted" and sequence steps

## Why
The owner's rule for the incepxionbot gateway is: when a send fails on the gateway, send it on Botcake. When it keeps failing, move the page to Botcake, and return the page to the gateway once the gateway works again. Spec 324 built this, but it added two exceptions the owner never agreed to. Both stopped the rule from working.

1. **`held.page_restricted`.** It is seeded as class `page_block`: never tried on Botcake, never counted toward the switch, and it sets a known page block (PageRestriction, restricted_until 30 min, follow-ups held).
   - The gateway (incepxionbot, Forbeast spec 063) answers "held: page_restricted" for 60 minutes to every send on a page after a single Meta refusal of code 10 / subcode 1893063. That refusal can be for one customer only.
   - On 2026-12-04 on Incepxion, page "Super Saver Depot":
     - At 16:45:30, Meta refused one reply (10/1893063).
     - Its Botcake fallback at 16:45:35 was **sent**, which proves the block was gateway-only.
     - But the known block was already set at 16:45:32 from the held answers.
     - 61 flow replies after it failed "held: page_restricted" and were never tried on Botcake.
     - The page never auto-switched. Staff moved it by hand 13 times.
2. **Sequence steps.** `noFallback()` skips sequence rows ("UPDATE sequences stay as today").
   - In the last 7 days on Incepxion, 61,910 sequence-step gateway failures with #2022/1404132 got no Botcake try.
   - Botcake sent about 90% of the non-sequence failures of that same class.

## Decisions already made (the owner, 2026-12-04; don't reopen)
| Topic | Decision |
|---|---|
| held.page_restricted | Remove the exception. It becomes "Botcake decides", like #2022 and 10/1893063: try on Botcake once, and it counts toward the page switch. |
| Known page block | Only when Botcake itself refuses with #2022, "restricted" or "temporarily blocked" (as spec 324 already says for the gateway's own #2022). The gateway's "held: page_restricted" alone never sets PageRestriction or restricted_until, and never holds follow-ups. |
| Sequence steps | Remove the exception. A sequence step that finally fails on the gateway with a class that tries Botcake is sent once on Botcake, like a reply. |
| Customer-side classes | Unchanged: never tried. These are 551, 10.any, 10.2018278, 2018001, 2018108, unreachable.unavailable and unreachable.window_closed. Data shows Botcake fails them too. |
| Content class | Unchanged: 100/2018047 is never tried; it raises the image alert. |
| Inbox (manual) sends and test runs | Unchanged: not re-sent. A person sees the error. |
| 24-hour rule | Unchanged: no Botcake try when the customer's last message is older than 24 h. This also applies to sequence steps. Botcake never sent outside 24 h in a 9,235-send sample. |
| Page switch and return | Unchanged numbers: switch_after 5 same-error failures across switch_minutes 3; probe every 30 min; return after 3 probes in a row. Held failures now count toward these. |
| Both sites | The same code on Likha and Incepxion. |

## Stories and cases
**S-353.1. A held reply goes to Botcake.**
- Happy: a gateway reply fails with "held: page_restricted". It is sent once on Botcake (client_ref `likha-fb-<id>-1`). No PageRestriction or restricted_until is written for the held answer.
- Negative: Botcake answers #2022 / "restricted until <date>" / "temporarily blocked". The known page block is set, as today.
- Edge: the 10/1893063 refusal and the held answers of the same second (the Super Saver Depot sequence). The first reply goes to Botcake, and the following held ones go to Botcake too. No known block is set before or after Botcake's success.

**S-353.2. The page switches on held failures.**
- Happy: 5 held failures in a row of the same class across at least 3 minutes, with no gateway success between them, move the page to Botcake (condition send_failures).
- Return: the existing probe return works, and the probe's held failure restarts the probe count as today.
- Negative: a gateway success between them resets the run, as today.

**S-353.3. A failed sequence step goes to Botcake.**
- Happy: a sequence step fails on the gateway with a try class (#2022/1404132, held.page_restricted, no answer, timeout, unknown, and so on) while the customer's last message is within 24 h. The step is sent once on Botcake with the same content.
- Sequence behaviour: the sequence advances exactly as it would after a successful step. There is no second send of the same step and no skipped step. A Botcake failure leaves the step as failed, as today.
- Negative: a customer class, the content class, or a last message older than 24 h means no Botcake try, as today.
- Edge: a gateway timeout on a sequence step behaves like the reply timeout rule ("send on Botcake even if it doubles"). Say in the result whether sequence steps use the same path, and whether a double is possible.

**S-353.4. The rules screen.** `/chatbot/failover` shows `held.page_restricted` as "Botcake decides (#2022)", try yes, counts yes. A saved `failover.rule.*` row still overrides the seed (none exist live today).

**S-353.5. Nothing else changes.** Customer and content classes, Inbox, tests, chatblast and the broadcast pools all behave as before.

## Constraints
- Smallest change that does this. Read `GatewayFailover` (SEED, classify, afterFailure, noFallback, knownBlock, blocked), `SendOnBotcake`, `PageRestriction`, and the sequence sender path that marks a step failed and calls the failover. Find every place where "held: page_restricted" or the `page_block` class writes PageRestriction or restricted_until, and stop it for the gateway's held answer only.
- TDD: a test that fails on `2b9d1a67` and passes after, for each case above. Include a test that replays the Super Saver Depot order of events.
- Lean schema: no new table and no migration.
- **Threat model.** Untrusted: Meta's and the gateway's error texts, which are data. Trusted: the settings rows that CEO users write.
- **Risk tier:** medium. It changes live message routing on both sites, and a bug could double-send to customers or stop replies. Watch for doubles on sequence steps.
- Done-when:
  - every case has a passing test;
  - the full suite on the worktree adds no new failures (the known base failures are ExampleTest, ItemTableFitScriptTest and SharedPagesBasePinTest for /owner/private);
  - the result file lists each changed file, the parity check against `1a3f7f23`, and any story change.
- Budget: medium job, 2 attempts per step. Stop and report if the sequence path makes a double send impossible to rule out, or if the change grows past the failover and sequence-sender files.

## Out of scope
- Forbeast (incepxionbot) itself, including its 60-minute page hold.
- Changing any number, the probe logic, chatblast, broadcast and Inbox.
- Release commits. The coordinator asks for them after checking.
