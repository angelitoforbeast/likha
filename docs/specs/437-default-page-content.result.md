# 437 Default page content per business type: result

Branch `feat/437-default-page-content`, from 33ed4031. No migration, no new table, no push or deploy.

## Storage (decision)

The defaults are `page_settings` rows of the server's reserved page `_all` (`Company::ALL_PAGE`), with provider `page_default`
and key `<type>.<field>.<yyyymmdd>` (for example `orders.fill_up_form.20261220`). The date is the effective date, Manila,
starting at 00:00. Each save of the same type, field and date retires the active row (`active=false`, `replaced_at`,
`replaced_by`) and adds a new one, so the history is the rows themselves.

Why: the rule is "no new table if the existing per-page store or app settings can hold it". Every page list, grid, Changes
screen and copy already leaves out `_all`. `PageSettings::validate` already refuses non-system writes to `_all`. The
page_settings rows already keep history (`replaced_at`, `replaced_by`, `created_by`).

437-9: the defaults are platform-wide per business type, the same for every company. The platform structure is
platform-wide: `PlatformAdmins` is one server list in app_settings, and `/platform/companies` spans companies. Nothing on
it is scoped per company.

## Changes (file:line)

- `app/Services/Chatbot/PageDefaults.php` (new, 360 lines). This is the one place defaults are resolved:
  - Keys and versions: `key`/`parse` :46/:52, `versions` :69.
  - What is in use: `inUse` :92 (the latest version with from <= today and a non-blank text), `scheduled` :109, `usable` :126 (filtered by the field's Used for, via `ChatbotFields::isFor`).
  - What fills a page: `filling` :150 (only fields where the page's own value is blank), `forPage` :165 (returns [] and makes no read of the page when no default is set), `typeOf` :185 (the page's own `page_type`, else its company's business type).
  - Badge source: `source` :194.
  - Check cache: `print` :205, which feeds the Check cache key.
  - Platform side: `fieldsFor` :223, `save` :241 (non-empty text, the field's own value check, a date of today or later, `unchanged` for the same text), `remove` :274, `history` :301.
- `app/Services/Chatbot/ChatbotPage.php:115`. `botfields()` fills empty fields with the defaults before the ad-group overlay. These are the values the replies use (flows, sequences, comments, Results). A default's version id is its own row.
- `app/Services/Chatbot/ChatbotPageCheck.php`:
  - :273-279: the Check's Missing counts a default as filled.
  - :139-150: `prints()['defaults']` joins the cache key only when defaults exist, so existing keys are unchanged.
- `app/Services/Chatbot/PageSettingsScreen.php`:
  - :557-566: `editor()` fields gain `source`, `default` and `default_since`, while `value` stays the page's own.
  - :693 `valuesInUse()`: the page's values with the defaults filling the empty fields.
  - `values()` and `row()` (Copy values, From another page) are unchanged and carry the page's own values only.
- `app/Services/Chatbot/PageGenerate.php`:
  - :171-181: `run()` sets `was` to what the page uses now, and ticks a field based on its own value.
  - :250: `plan()` counts steps and fields in use.
- `app/Services/Chatbot/FlowFields.php`:
  - :75-78, :123-155: gateway values fields gain `source`, `default_value` and `default_since`, while `value` stays the page's own.
  - :93: a field named inside a default text counts as needed.
  - `defaults()` is at the end of the file.
- `app/Services/PageSettings.php:358-359` refuses provider `page_default` with "Default page content is set by the platform admins.".
- `app/Http/Controllers/PageSettingController.php`: :394 the generic history route and :601 deactivate return 404 for these rows.
- `app/Http/Controllers/PlatformPageDefaultsController.php` (new) has `index` :34, `save` :52, `remove` :65 and `history` :76. Each returns 404 unless the user is a platform admin.
- `routes/web.php:151-158`: `/platform/page-defaults` (GET, POST, POST /remove, GET /history), behind auth, `PlatformAdminOnly` and `allowed_ip`, with throttle 60/min on the writes.
- `resources/views/platform/page-defaults.blade.php` (new):
  - Orders and Appointments tabs, with rows grouped like the editor.
  - Each row shows "Since <date>" with the text, or "None: pages without their own value leave it empty."
  - Scheduled versions show "From <date>" with Cancel.
  - Edit opens a box with the text, an Effective from date (min today) and Save. Remove is available, and so is History.
- `resources/views/platform/page-default-history.blade.php` (new) lists every version with In use / Scheduled / Replaced by a later date / Saved again / Removed.
- `resources/views/platform/_menu.blade.php` (new) and `companies.blade.php:58` add the platform menu: Companies | Default page content.
- `public/js/chatbot-page-editor.js`:
  - :28-32: helpers `def`, `uses`, `ph` and `useChip`.
  - Every text, message and step field shows the default as its placeholder. Pictures show the default image dimmed with a "Default · since" chip.
  - :308 `contentCard()`: the Overview card "Content in use" lists each field with Default · since <date> / Page's own / Empty. It uses the draft value, so a typed value shows as Page's own at once.
  - :951 `contentSource()`, exported on `window.CbPageEditor`.
- `tests/Feature/Company/scan-allow.php`: two reviewed entries (`PageDefaults::rows`, `::save`: the `_all` page with provider `page_default` only).

## Tests

New tests, 10 tests and 222 assertions:

| Test | Stories |
|---|---|
| `tests/Feature/Signup414/PageDefaults437PlatformTest.php` | 437-1, 437-2, 437-9 (and 437-3 through the bot's identity API) |
| `tests/Feature/Chatblast/PageDefaults437Test.php` | 437-3, 437-4, 437-5, 437-6, 437-7, 437-8 |
| `tests/Feature/Chatblast/PageDefaults437ScriptTest.php` | 437-7, the badges in node |

- Fail before: with the app, public, resources and routes of 33ed4031 checked out over the branch (then restored), the run gave `Tests: 10, Assertions: 8, Errors: 8, Failures: 2`. The errors are `Class "App\Services\Chatbot\PageDefaults" not found`. The 2 failures are the script test (`contentSource` missing) and the screen test (404).
- Pass after: `OK (16 tests, 230 assertions)` for the 3 new files plus CompanyScanTest.
- Evidence per story:
  - 437-1: saving, a schedule for tomorrow, a re-save, then a list showing Since / From. History states are `in_use, scheduled, replaced`, with the saver's name. Refused: a past date, an empty text, a field of the other type, an unknown type and a bad image link, with no row added for any of them.
  - 437-2: CEO, Owner, Admin and Staff of both companies get 404 on GET, POST, remove and history, and a guest is sent to /login. The page_settings rows are identical afterwards. `PageSettings::validate` refuses the provider. Only the 4 platform routes name page-default (none under api/).
  - 437-3: covered in each reader:
    - `botfields`, by key and by label.
    - The Results version id.
    - `PageValues::read`: `source`, `default_value`, `default_since`.
    - Generate: `plan` steps 1 and `run` was = the default.
    - The Check: Missing lists Loop 3 Form, not Fill-Up Form.
    - The bot's identity API `page-settings/page` (`fields[].source/default/default_since`).
  - 437-4: a snapshot of every non-default page_settings row is equal before and after saving, re-saving, scheduling, removing and reading. Copy values and From another page give own values only. The generic history and deactivate routes return 404.
  - 437-5: at 2026-12-21 23:59:59 Manila v1 is used, and at 2026-12-22 00:00:00 v2. History then reads `in_use, earlier`.
  - 437-6: switching the page type to Appointments takes the Appointments defaults and drops the Orders-only ones, and switching back restores them.
  - 437-7: the editor API gives own / default / empty. After a normal save the field is own and the default is unchanged; clearing the field brings back the default. In node, `contentSource` gives the three badges, including a whitespace-only draft.
  - 437-8: with none set the field reads as before. After Remove, botfields are identical to having no default at all. Cancelling a scheduled one means nothing starts on its date, and both versions show as removed.
  - 437-9: one save fills both the Likha page and the Incepxion page, and Luna's own Main flow stays its own.

## Related tests and suite

- Full suite (`C:\tools\likha-prun.sh`, 12 jobs): 451 units, 11,780 tests.
- The failures were the known ones: ChatbotDataSpeed S_207_9, CopyValues S_343_3 and S_343_4, ExampleTest, ItemTableFitScript, Read395Pin S_395_1 (2 data sets), and the known flaky BP_2_H. MarketingSummaryPerf was skipped.
- One new failure, `CompanyScanTest::test_no_new_unfiltered_read_of_a_company_table`, flagged `PageDefaults::rows` and `::save`. I fixed it with the two reviewed scan-allow entries, and it passes now.
- After the suite I made one more change: `typeOf` dropped its business-type memo, so a type change is seen at once.
- Re-run on the final code, folder by folder:

  | Folder | Result |
  |---|---|
  | Bookings412 (with PageType424Test) | OK, 59 tests |
  | PageSettings | OK, 342 tests |
  | SiteIdentity | OK, 168 tests |
  | Signup414 | OK, 55 tests |
  | Org389 | OK, 20 tests |
  | Chatblast (with PageType424Test and PageType424ScriptTest) | 3,392 tests. All pass apart from the known S_207_9 and S_343_3/4. |

- Running all of Chatblast in one process also fails the speed files on leftover state between files: ResponseSpeed, SequenceVisibility, SpeedMemory, SpeedPrewarm, SpeedPrecomputed, SpeedSequencesSame, ChatbotAiProviderPool and GatewaySendStalls. Each of those 8 files passes alone (105 tests), and they also pass in the parallel runner, which runs one file per process.

## Story changes

- 437-1: "Platform → Default page content" is a tab of a new platform menu shown on the platform screens (Companies | Default page content). The site has no nav row for Platform, and adding one would need a migration.
- 437-2: the answer is 404 (PlatformAdminOnly), not 403, so the screen is not revealed.
- 437-8: Remove on the default in use retires it together with every earlier version, so the field is empty as before (not the previous default). A scheduled version can be cancelled on its own and does not start.
- Content checks other than the Check's Missing (PageContentCheck, the AI checks) still read only the page's own values. A default is a platform text, not the page's content to review.
- After `company:move`, the `_all` rows move to `_all@<co>` (CompanyMove/Rows), so a moved server's defaults become inert. They are platform-wide and must be set on the target server.

## API fields the bot reads

- The identity API `page-settings/page` (also `save`'s `editor`) is the same as the site's `/chatbot/pages-api/page`. In `fields[]`:
  - `value`: the page's own value (unchanged).
  - `source`: `own` | `default` | `empty`. Secret fields are always `own`. `shop_details` has null.
  - `default`: the default text in use today for the page's type, or null.
  - `default_since`: its effective date, `Y-m-d`, or null.
- The gateway values API `/api/gateway/pages/{id}/values` (`PageValues::read`), per field: `value` (own) plus `source`, `default_value` and `default_since`. Read-only `shop_details` has nulls.
- No identity or bot route reaches the platform screen. Defaults are set on the site only.

## What the bot copy must change

- Copy `public/js/chatbot-page-editor.js` from this commit. The badges, placeholders, dimmed default pictures and the Overview "Content in use" card all come from the fields above. The bot needs no new route, proxy or store.
- Keep sending `value` back unchanged on save. A save never carries the default, so a default is never written into a page.
- The bot keeps no data. Nothing about defaults is stored or cached on the bot.
