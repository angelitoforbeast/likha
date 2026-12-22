# 459 result: Overview tab renders again; a long J&T reason is kept

Base: origin/main f6ee0b45 (spec 458). Branch fix/459-overview-jnt-reason. Not pushed, not deployed.

## What changed
1. **Overview tab** (`public/js/chatbot-page-editor.js`): `flowInUseLine` (outside `mount()`) now takes the shared
   escaper, `var esc = window.CbUi.esc;`, as `imageChoiceHtml` reads `window.CbUi`. One line.
   Other functions outside `mount()` checked for mount-only helpers (`esc`, `ic`, `D`, `U`, `P`, `st`, `cfg`, `api`, ...):
   `imageLinkError` (window.ChatbotPaste), `imageChoiceHtml` (its own `U = window.CbUi`), `imageChoice` (window.CbUi),
   `flowInUseText` (no helper). None other used a bare mount-only helper.
   The bot's copy of this screen mounts the same script: it needs this file too.
2. **J&T reason** (`jnt_shipments.reason`, varchar(80)): `JntShipment::REASON_MAX = 80` and
   `JntShipment::reasonText(?string)` (`mb_substr($reason, 0, 80)`, null stays null). Used at every write of a
   non-constant reason:
   - `app/Jobs/CreateJntOrder.php`: the booking write (J&T's answer) and `markFail()` (SENDER_NAME_NOT_FOUND, exceptions,
     no company).
   - `app/Jobs/ProcessJntCreateOrdersBatch.php`: the shipment create (J&T's answer) and `storeFail()`.
   - `app/Jobs/CancelJntOrder.php`: the cancel fail code from J&T's answer.
   The constant short reasons (NO_TX, EMPTY_CANCEL_PAYLOAD, EXCEPTION) are left as they are.
   **No migration, no ALTER**: the column stays varchar(80).

## Commits
- 9e0609e3 docs(specs): 459 overview tab and J&T reason length spec
- 1a03c7ad test(chatbot): 459 overview tab render and J&T reason length cases
- 67d29afe fix(chatbot): 459 overview tab renders again, the flow-in-use line uses the shared escaper
- 8c72cdfa fix(jnt): 459 keep the first 80 characters of a long shipment reason instead of failing the write

## Tests
- `tests/Feature/Chatblast/OverviewTab459ScriptTest.php` (2): mounts the real editor in node on #overview with
  `flow_in_use` set (own flow, name with `<X>`, from the default) and null; checks the tab renders, the
  `data-flow-in-use` line and its escaping.
- `tests/Feature/Jnt/JntReasonLength459Test.php` (4): jnt_shipments made with reason varchar(80) and two SQLite triggers
  that refuse a longer reason (as MySQL strict mode does). 112-character SENDER_NAME_NOT_FOUND through
  `CreateJntOrder::handle()`; a 114-character reason in J&T's answer (booking and batch job); a short reason and no
  reason saved unchanged.

On f6ee0b45 code: 6 tests, Errors 2, Failures 3 ("esc is not defined" x2; "Data too long for column reason" x2 on the
booking; the batch job saved `EXCEPTION` instead of the reason). The short/no-reason guard passes on both.
After: OK (6 tests, 27 assertions).

## Full suite
`likha-prun.sh C:/mira/mira/projects/likha-wt459 C:/t/p459 12`: 471 units, 12120 tests, 667970 assertions,
0 errors, 10 failures, 30 skipped, 2 risky.

| Failure | Class |
|---|---|
| ExampleTest (302) | known base |
| ItemTableFitScriptTest | known base |
| ChatbotDataSpeedTest S_207_9 (61 queries) | known base |
| CopyValuesScreenTest S_343_4 | known base |
| CopyValuesServerTest S_343_3 | known base |
| Read395PinTest S_395_1 (2 data sets) | known base |
| AstraReplayCommandTest S_31_3 | known base (flaky) |
| SequencePoolThroughputTest BP_2_H | known load-only flake |
| AstraAddressRulesTest S_26_18 | load-only timing: 30.5 s against its 25 s cap under 12 jobs; alone it passes in 15.9 s on this branch and on f6ee0b45 code. 459 touches no NightRun/Astra code. |

MarketingSummaryPerfTest (no MySQL) shows as skipped/risky. No new failure.
