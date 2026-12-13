# 372: Move one company's data into another company's database

## Why
Likha and Incepxion.pro will run as two companies on one server and one database (Incepxion.pro's). Spec 368
gave every row a company (pages, users, host_scope on small tables, company settings). This spec builds the
tool that copies all of Likha's rows from Likha's database into Incepxion.pro's database, safely and
repeatably, so it can be rehearsed on copies first and then run once for real.

## Facts (2026-12-10)
- Same schema on both databases (same code since 367). No Facebook page is shared (0 of 100 / 245).
- Ids overlap. An offset of +1,000,000,000 on every id of Likha's rows clears every table (largest id
  anywhere: chatbot_events 204,969,449; the plan's first figure, +205,000,000, left no room for growth, and the built
  offset is `config('company_move.offset')` = `COMPANY_MOVE_OFFSET`, 1,000,000,000).
- Collisions found: app_settings 38 same keys (16 differ); 25 chatbot flows with the same name (all differ);
  supply_settings 2 differ; item_class rules/thresholds 6 differ; chatblast_messages 15 identical; users.email
  1 shared (Ai1: renamed to +likha / +incepxion before the move); address_notes 23,980 shared keys.
- Combined data is about 300 GB; the target database grows by itself up to 500 GB.
- Ids stored inside other values that must be remapped are listed in docs/plans/368-company-key.md section
  2.7 (user ids in app_settings keys and values, flow_id rows, sequence/flow ids inside flow graphs,
  address_notes.order_ids, order refs `<site>-mo-<id>` sent to Forbeast/TeleSMS, role/nav ids by name).

## Decisions
| Decision | Reason |
|---|---|
| One artisan command family run on the target server, reading the source through a second, read-only database connection (`source`), writing in id batches | Resumable, repeatable, no dump files with personal data |
| Every source id (and every foreign key and stored id) gets +1,000,000,000; rows that are the same thing on both sides (roles, nav links, identical chatblast_messages) map to the target's row instead | No collision, no duplicates |
| Likha's per-company rows get the company `likha`: page rows through their page, small tables `host_scope = 'likha'`, users `company.user.<id> = likha`, differing settings as `company.likha.<key>` | Spec 368's model |
| Same-name flows: Likha's flow keeps its content and gets the name suffix " (Likha)"; page flow_id rows point to it | One shared flow library, no lost flow |
| Shared keys that collide (address_notes and others the plan finds) follow a written rule per table in the plan, reviewed before the build | No silent overwrite |
| Old order refs (`likha-mo-<old id>`) keep resolving: incoming callbacks with an old ref find the moved row | Forbeast and TeleSMS hold the old refs |
| The tool never deletes or changes source rows, never touches target rows of other companies, and refuses to run unless `--target-is-copy` or `--confirm-live=<token printed by --plan>` is given | Rehearsal first; the live run is deliberate |
| Verification after every table: row counts, id ranges and a checksum of chosen columns, source vs target | Proof the copy is complete |

## Stories
- **S-372.A Plan.** `company:move --plan` lists every table with row count, id range, strategy (copy with
  offset / map to existing / skip / special rule) and estimated time; nothing written.
- **S-372.B Copy.** Copies a table in id batches with the offset and remaps; resumes where it stopped; running
  it twice adds nothing.
- **S-372.C Remaps.** Every stored id in the 2.7 list is remapped; tests per item.
- **S-372.D Collisions.** Same-name flows, differing settings, shared keys follow their rule; tests per rule.
- **S-372.E Verify.** `company:move --verify` prints per table: counts, id ranges, checksum match.
- **S-372.F Safety.** No write to the source; no change to other companies' rows; the live guard works.

## Threat model and tier
Untrusted: nothing external; the risk is data loss or mixing. Tier: high. The plan (the table list and every
rule) is reviewed before code is written.

## Done when
1. A plan file `docs/plans/372-company-data-move.md` with the full table inventory (from migrations and
   models), each table's strategy and rule, the remap list, the order of tables, and the rehearsal steps.
   THIS FIRST RUN STOPS HERE for review.
2. (Build run, after review) S-372.A–F cases pass on two test databases.
3. `php -l` clean; full suite no new failures versus the base commit.
4. Result `docs/specs/372-company-data-move.result.md`: commands, rehearsal run order, timing estimate method,
   what to check after.

## Out of scope
Running against any real database, AWS snapshots or clones, deploying, DNS, incepxionbot, editing any .env.
