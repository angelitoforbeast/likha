# 459: The page editor's Overview tab loads again; a long J&T failure reason is kept

## Why
Two small bugs the owner hit on the live site (f6ee0b45):

1. **Overview tab never loads.** In the page editor (/chatbot/pages/{page}, `public/js/chatbot-page-editor.js`)
   `overview()` calls `flowInUseLine(pg.flow_in_use)` (spec 441-4). `flowInUseLine` is defined outside `mount()` and
   calls a bare `esc(...)`, which exists only inside `mount()`. Rendering the tab throws
   `ReferenceError: esc is not defined`, so the Overview tab stays blank for every page.
2. **J&T failure reason is lost.** `jnt_shipments.reason` is varchar(80). `CreateJntOrder::markFail()` and the booking
   write store the full text; J&T's SENDER_NAME_NOT_FOUND message is about 112 characters, so the write throws
   ("Data too long") and staff never see why the booking failed (the run does not count it either).

## Decisions
| Decision | Why |
|---|---|
| `flowInUseLine` uses the shared escaper `window.CbUi.esc`, the way `imageChoiceHtml` (also outside `mount()`) reads `window.CbUi`. Every other function outside `mount()` is checked for the same mount-only helpers. | Smallest change |
| Every write of `jnt_shipments.reason` cuts the text to the column length with `mb_substr($reason, 0, 80)` through one small helper (`JntShipment::reasonText`). | The reason shows; nothing else changes |
| No migration, no ALTER: the column stays varchar(80). | Owner's rule |

## Done when
- A node test renders the Overview tab (the real editor, mounted on a stub page) with `flow_in_use` set and null: it
  fails on f6ee0b45 with the ReferenceError and passes after; the flow line is escaped.
- A test books a shipment whose SENDER_NAME_NOT_FOUND reason is 112 characters on a varchar(80) column (SQLite made to
  refuse longer text, as MySQL strict mode does): it fails on f6ee0b45 and passes after, the saved reason is the first
  80 characters and the run counts the failure. The same for a long reason in J&T's answer (booking and batch job).
- Full suite adds no new failure against the known base failures.
- Result in docs/specs/459-overview-and-jnt-reason.result.md.
