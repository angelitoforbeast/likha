# 429 — Result

Branch `fix/429-pin-note-rail`, from 924815a4.

## Change
- resources/views/components/layout.blade.php:192: the rail rule now reads
  `html[data-nav-rail] .lk-empty p, html[data-nav-rail] .lk-pin-note { display: none; }`
  (the existing rail `display: none` rule that starts at line 191). Nothing else in the app changed.

## New test
tests/Feature/Nav/PinNoteRailTest.php (NavTestCase, renders `<x-layout>` at /nav-probe as the CEO and reads every
`{ display: none; }` selector of the rendered layout):
- 429-1: `html[data-nav-rail] .lk-pin-note` is among them.
- 429-2: the note element renders as before, and the rail selector is the only rule that hides `.lk-pin-note`.
- 429-3: the lk-pin-error element renders as before and no `display: none` rule names `.lk-pin-error`.

Fail before / pass after:
- layout.blade.php at 924815a4: `Tests: 3, Assertions: 8, Failures: 2` (429-1 and 429-2 fail; 429-3 passes, it guards the unchanged error).
- after: `OK (3 tests, 8 assertions)`.

## Byte pins re-pinned (outside the spec's file list)
Five existing tests pin whole rendered pages, layout included, so the one-line style change broke them. Each was
re-pinned with that line as the only diff:
- tests/Feature/OwnerPrivate/SharedPagesBasePinTest.php (first commit): `/owner/column-settings/owner-private` sha1
  6477145b... -> 4bb6455c...; on the base layout it is 6477145b... again (checked). Docblock note added like the
  earlier re-pins.
- tests/Feature/CPP/fixtures/388-pin.json (second commit): recorded with CPP_PIN_RECORD=1 on the base layout first,
  which reproduced the committed fixture byte for byte; recorded again after the change: only 6 `html_sha256` values
  differ.
- tests/Feature/SiteRead/Pages/pins/{daily-output-dec4,daily-output-today,retrieve-last7,retrieve-range}.html and
  tests/Feature/OwnerPrivate/fixtures/395/{logs-ceo,logs-ceo-filtered,logs-moic}.json (second commit): the one
  rail-rule string replaced, one occurrence per file.

Without these, the change adds 9 failures (SharedPagesBasePin 1, CppPagePin388 1, MarketingPagesPin 4, Read395Pin 3).
The re-pins are in their own commit (59adc30c) apart from SharedPagesBasePinTest, so `git diff 924815a4 --stat`
shows them in addition to layout.blade.php, the test, the spec and this file.

## Tests
- Nav and sidebar/pin set (tests/Feature/Nav, Chat/LayoutTest, NightRun/Checker1SidebarBarsTest,
  OwnerPrivate/SharedPagesBasePinTest, SiteIdentity/SiteMenuTest, Owner385/OwnerMenusTest): `Tests: 122`, all pass.
- Full suite, C:\tools\likha-prun.sh, 12 jobs, on the first commit: 445 units, 11694 tests. Failures:
  - known base failures: ChatbotDataSpeed S_207_9, CopyValues S_343_3 and S_343_4, ExampleTest, ItemTableFitScript
    widths, AstraReplayCommand S_31_3, Read395Pin S_395_1 (data-marketing, daily-ceo); MarketingSummaryPerf S_395_1/3
    are skipped/risky (MySQL only), same on base.
  - from the layout change, all byte pins: CppPagePin388 S_388_A_5, MarketingPagesPin S_396_1 x4, Read395Pin S_395_1
    (logs-ceo, logs-ceo-filtered, logs-moic). Each passes on the base layout (checked alone) and passes after the
    re-pin commit (CppPagePin388 OK 1/3, MarketingPagesPin OK 12/36, Read395Pin back to the 2 base failures).
- No new failures vs 924815a4.
