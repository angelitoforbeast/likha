# 421b Page settings fixes: result

Site branch `fix/421b-page-settings` on base `4987b481`; bot branch `fix/109b-page-settings` on base `93f53aee`. Not
pushed, deployed or merged. Migrations: **none** (new keys only in the list call's query: `f_<name>`).

## Commits

| Part | Site | Bot |
|---|---|---|
| Bug 4: every control opens only its own thing | `fb89859d` | `42ea56cd` |
| Text boxes grow, no Add step | `ffec4dd0` | `42ea56cd` |
| Full width, Bot type column, column filters | `4ab86746` | `42ea56cd` |
| Generate fills own fields | `87ae4349` | (site only) |
| Amendment 2 | `6efd4915` | `4aa3c74f` |

## Bug 4 cause

The editor's own box `#cbp-editor` carries `data-generate="1"` (a setting). Its click handler used
`t.closest('[data-generate]')`, which matches that box for any click not caught earlier, so dropdowns, Copy values,
Save and the rest opened Generate (which then took focus and closed the dropdown). `CbUi.hit()` never matches the
screen's own box; the editor and the list use it for every click.

## Tests

| Check | Result |
|---|---|
| `--filter "PageSettings\|PageGenerate\|Identity421"` (site) | 399 OK |
| `tests/browser/page-settings-controls-421b.mjs` (every control, every tab) | Generate never opens; dropdowns keep their value |
| `tests/browser/page-settings-long-text-421b.mjs` (14,000-character Prompt 1; list columns) | no inner scroll, no shrink, no jump, caret in view; no cut column at 1440 on site and bot |
| Site full suite (`likha-prun.sh`) | fails only where base `4987b481` fails alone: CopyValuesServer S_343_3, CopyValuesScreen S_343_4, ChatbotDataSpeed S_207_9, ItemTableFitScript, ExampleTest, Read395Pin (2). Load-only (pass alone): SequencePoolThroughput, BigBroadcast, NightRun, Company/381 |
| Bot full suite | 6695 OK (ShippingPages s_397_2 failed once under load; passes alone at base and head, 3 runs each) |
| Bot `tsc`, `npm run build`; site `npm run build` | pass |

## Release notes

- No migration, no setting. The bot needs the copied scripts only (byte-identical to the site's five).
- Generate: own fields cost one more AI call per 15 fields.
