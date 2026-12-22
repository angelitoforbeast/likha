# 462 result: Company settings page, header buttons, nav link and identity API (with amendments 462-1, 462-2 and 462-3)

Base 8693fa1f. Branch feat/462-company-settings. Not pushed, not deployed.

Amendment 462-1 (the owner, 2026-12-22): S8 added. /jnt/accounts (with /jnt/accounts/mapping and /jnt/settings),
/jnt/fee-settings and /import_gsheet/settings open only for the Owner, a CEO, or a role with that screen's nav link
visible. The line "Adding role checks to /jnt/accounts, /jnt/fee-settings, /import_gsheet/settings" is no longer out of
scope. It ships as its own test and fix commits, so it can be reverted alone.

Amendment 462-2 (the owner, 2026-12-22, after seeing the page): the company card becomes a profile shown first, like a
social profile, with Edit profile opening the form in place. The Owner or a CEO sets the company name and the logo
there, and the bot's API gets the same. Design review addition: the profile band is one flat brand blue.

Amendment 462-3 (2026-12-22, replaces the logo API part of 462-2; saved as handoff AMENDMENT-3.md): no separate
identity logo routes. The bot sends the logo in the same signed JSON profile POST (`logo_base64` or `remove_logo: true`),
all or nothing. The logo limit is the sign-up's 1 MB, on the page too. The guard's body limit for that one route fits the
logo as base64 plus 64 KB.

## Commits

| sha | subject |
|---|---|
| 13adae5d | docs(specs): 462 company settings spec |
| c6c92903 | test(settings): 462 company settings page, header, nav link and identity API cases |
| b11e58df | feat(settings): 462 company settings page, header buttons, nav link and identity API |
| 3cf7a24e | fix(access): 462-1 tests for role checks on J&T accounts, J&T fees and sheet settings |
| 500c5b4c | test(settings): 462 keep layout pins, nav fixtures and route registries in step |
| b9f8348e | fix(access): 462-1 J&T accounts, J&T fees and sheet settings for the owner, CEOs and roles with the nav link |
| fe4e93e1 | test(settings): 462 keep the settings tests' fake disk to their own process |
| fb40a067 | docs(specs): 462 result and screenshots |
| 3d87ef25 | test(settings): 462-2 company profile view, edit, name, logo and their API |
| cd987151 | test(settings): 462-2 read the whole profile card tag and the people list's company cell |
| 15035cf2 | feat(settings): 462-2 company profile shown first, edit in place, company name and logo |
| c0d94930 | test(settings): 462-2 the profile band is one flat brand blue |
| 1895f28d | fix(settings): 462-2 one flat brand-blue profile band, no gradient |
| decf8b48 | test(settings): 462-3 logo in the signed profile POST, the sign-up's 1 MB limit |
| 497372ae | test(settings): 462-3 the guard's body limit fits the logo on the profile POST only |
| 9241dede | feat(settings): 462-3 the bot's logo goes in the signed profile POST, the sign-up's 1 MB limit |
| (this commit) | docs(specs): 462-2 and 462-3 result and screenshots |

To revert 462-1 alone, revert b9f8348e and 3cf7a24e.

## What changed

- `GET /company/settings` (`CompanySettingsController`, `resources/views/company/settings.blade.php`). The page has:
  - a company card with the logo (or initials) and the profile form;
  - five sections of cards, built by `app/Support/CompanySettingsHub.php`. A card shows only if the person can open its
    screen, and every status line is a company-scoped count.
- `GET /company/logo/{company}`: the stored logo, reachable only through a temporary signed URL (60 minutes).
- `app/Support/CompanyProfileForm.php`: the profile save rules, shared by the page and the API.
  - `GET /company/profile` now redirects to /company/settings. Other roles still get 403 there.
  - `POST /company/profile` saves and redirects to /company/settings with "Saved." ("Company profile saved." before 462-2).
  - `company/profile.blade.php` is deleted.
- Layout top bar: Users and Settings buttons before the avatar for Owner and CEO, by actual role. Below 640px they are
  icon-only with an aria-label. The avatar menu has "Company settings" above Profile.
- Nav: the `company_settings` row (CEO), first in Settings. It is in `NavLink::defaultData()` and `NavSections`, and
  migration `2026_12_22_462000_add_company_settings_nav_link.php` adds it.
- Identity API: `CompanySettingsIdentityController` behind SiteIdentityGuard (contract below).
- 462-1: `app/Http/Middleware/NavAccessOnly.php` (Owner and CEO always; otherwise `NavAccess::allows(role, urls)`).
  - Wraps every /jnt/accounts* and /jnt/settings route, every /jnt/fee-settings route, and GET and POST
    /import_gsheet/settings.
  - The check runs before the controller, so a refused write saves nothing.
- Migration: `database/migrations/2026_12_22_462000_add_company_settings_nav_link.php`. It only INSERTs.
  - It adds the link if missing, with sort_order one below the first Settings link.
  - It adds visibility rows: CEO visible; the other existing and standard roles hidden, following the precedent of
    migration 298100.
  - `down()` removes the link and its rows.
  - No new table, no ALTER.
- 462-2:
  - The company card (`data-company-card`):
    - View first: a colour band (one flat colour: `var(--lk-accent)` = `#2563eb`, Tailwind blue-600, the Save button's
      blue; no gradient), the logo at 96 px (or initials) over the band, the name, Industry and Business type
      chips, the short profile ("No short profile yet" in muted italics when empty), and Edit profile (full width under
      the name on phones).
    - Edit profile turns the card into the form (Alpine `editing`, no reload): logo preview with Change logo and Remove
      logo, Company name, Industry, Your industry (when Other), Business type, Short profile, Cancel and Save.
    - Cancel resets the form and shows the view. A failed save comes back with the form open, the field errors under each
      field and the typed values. A good save shows the view and "Saved.".
  - `CompanyProfileForm::submit()` checks everything first (name when sent, the fields, the logo file). With any error
    nothing is saved and a just-stored logo file is deleted.
  - Name: `Company::setName()` writes only `company.<slug>.name` and clears the company rows cache. It is trimmed, inner
    spaces are collapsed, and it must be 2 to 80 characters (the sign-up's `CompanyProfile::checkName`).
  - Logo: `app/Support/CompanyLogo.php`.
    - Same checks, place and serving as the sign-up logo (`SignupLogo`: PNG, JPEG or WebP by the bytes, redrawn as a PNG
      on the private disk, served by the signed link). The limit is the sign-up's: 1,048,576 bytes (462-3).
    - Replacing deletes the old file and Remove logo deletes it, except a file a sign-up request still points at (see
      Unsure).
  - Identity API: `name` on the profile POST.
- 462-3:
  - The bot's logo rides in POST `company-settings/profile` as `logo_base64` (decoded and checked by the sign-up's
    `SignupLogo::fromBase64`) or `remove_logo: true`. `CompanyProfileForm::submit` checks every field and the logo first;
    any error answers 422 with all errors and saves nothing (a just-stored file is deleted).
  - The separate POST/DELETE `company-settings/logo` routes from 462-2 are gone (never released).
  - `CompanyLogo::MAX_BYTES = SignupLogo::MAX_BYTES` (1,048,576). The sign-up's limit is under 2 MB, so per the
    amendment it is kept and the page uses it too ("PNG, JPG or WebP, up to 1 MB.").
  - SiteIdentityGuard: the profile POST (route `site-identity.company-settings.profile`) may have a body of
    `ceil(1,048,576 x 4 / 3) + 65,536` = 1,463,638 bytes. Every other identity route keeps MAX_BODY 262,144.

## Stories and tests (tests/Feature/Settings462, 68 tests, 827 assertions, all pass)

| Story | Tests | Result |
|---|---|---|
| S1 | CompanySettingsPageTest: test_S1_the_owner_and_a_ceo_open_company_settings, test_S1_any_other_role_gets_403_and_a_guest_goes_to_sign_in, test_S1_the_sections_in_order_for_an_owner, test_S1_no_card_links_to_a_screen_that_answers_403_or_404, test_S1_every_card_has_an_icon_a_title_a_description_and_is_one_link | pass |
| S1a | test_S1a_the_company_card_holds_the_profile_form_with_a_read_only_business_type, test_S1a_a_platform_admin_gets_the_business_type_select, test_S1a_the_logo_is_the_stored_one_else_the_initials, test_S1a_saving_the_profile_comes_back_to_the_page_with_the_message | pass |
| S1b | test_S1b_people_cards_and_their_counts, test_S1b_the_org_chart_card_is_hidden_while_the_identity_switch_is_off | pass |
| S1c | test_S1c_connections_and_keys_when_nothing_is_set, test_S1c_connections_and_keys_count_the_companys_own | pass |
| S1d | test_S1d_jnt_and_money | pass |
| S1e | test_S1e_access_cards | pass |
| S1f | test_S1f_the_platform_section_is_for_platform_admins_on_the_platform_host_only | pass |
| S2 | test_S2_no_key_secret_token_or_last_4_on_the_page; CompanySettingsApiTest::test_S6_the_payload_holds_no_key_or_status_of_keys | pass |
| S3 | test_S3_get_company_profile_redirects_to_company_settings, test_S3_other_roles_still_get_403_on_company_profile | pass |
| S4 | HeaderAndNavTest: test_S4_owner_and_ceo_get_users_and_settings_before_the_avatar, test_S4_other_roles_do_not_get_them, test_S4_the_buttons_follow_the_actual_role_not_view_nav_as | pass |
| S5 | test_S5_the_migration_adds_the_link_for_the_ceo_only, test_S5_the_migration_is_idempotent_and_down_removes_the_link, test_S5_first_in_settings_for_the_owner_and_found_by_ctrl_k, test_S5_other_roles_do_not_see_the_link, test_S5_the_defaults_and_the_inventory_know_it | pass |
| S6 | CompanySettingsApiTest: test_S6_the_payload_has_exactly_the_contract_keys, test_S6_a_platform_admin_gets_the_pending_count_and_may_change_the_type, test_S6_the_logo_url_is_a_working_signed_link, test_S6_post_saves_with_the_pages_rules_and_answers_the_fresh_payload, test_S6_invalid_fields_answer_422_with_errors_by_field, test_S6_only_a_platform_admin_changes_the_business_type, test_S6_any_other_role_gets_403, test_S6_behind_the_identity_guard, test_S6_the_payload_holds_no_key_or_status_of_keys | pass |
| S7 | screenshots below | done |
| S1a (462-2) | Profile4622Test: test_S1a2_the_profile_shows_first_and_the_form_waits_for_edit_profile, test_S1a2_the_band_is_one_flat_brand_blue_and_no_purple_or_cyan_on_the_page, test_S1a2_an_empty_profile_says_so_and_no_chip_for_an_unset_industry, test_S1a2_a_good_save_shows_the_view_with_saved, test_S1a2_a_failed_save_reopens_the_form_with_the_errors_and_the_typed_values | pass |
| Name (462-2) | test_S1a2_the_owner_renames_the_company_and_only_the_name_row_changes (slug, user companies, allowed-IP keys, every other row and the other company unchanged; new name on the page, the initials, /owner/users and the API), test_S1a2_the_name_must_be_2_to_80_characters | pass |
| Logo (462-2) | test_S1a2_upload_png_jpg_and_webp_each_replacing_the_last_and_deleting_its_file, test_S1a2_the_logo_limit_is_the_sign_ups_1_mb (462-3), test_S1a2_remove_logo_deletes_the_file_and_shows_the_initials, test_S1a2_another_type_or_a_file_over_1_mb_is_a_field_error_and_nothing_is_saved | pass |
| Who (462-2) | test_S1a2_any_other_role_gets_403_on_the_save_and_nothing_changes | pass |
| S6 (462-2, 462-3) | test_S6_2_the_profile_post_takes_the_name_with_the_same_rules, test_S6_3_the_profile_post_saves_the_name_and_the_logo_together, test_S6_3_remove_logo_drops_it, test_S6_3_a_bad_logo_is_422_and_nothing_is_saved (bad type, bad base64, empty, one byte over 1 MB, and a good logo with a bad name: nothing saved, no file kept), test_S6_3_the_guard_takes_a_logo_at_the_limit_on_the_profile_post_only (a logo of exactly 1,048,576 bytes passes and saves; a body over 1,463,638 is 413; users/roles still 413 over 256 KB), test_S6_3_there_are_no_separate_logo_routes, test_S6_2_any_other_role_gets_403_on_name_and_logo | pass |
| S8 (462-1) | ScreenAccess4621Test (each runs for all three screens where it applies): test_S8_owner_and_ceo_open_the_screen, test_S8_a_role_with_the_nav_link_visible_opens_the_screen, test_S8_admin_without_the_nav_link_and_other_roles_get_403, test_S8_jnt_account_writes_by_a_role_not_allowed_are_refused_and_change_nothing, test_S8_fee_writes_by_a_role_not_allowed_are_refused_and_change_nothing, test_S8_gsheet_settings_writes_by_a_role_not_allowed_are_refused_and_change_nothing, test_S8_an_allowed_role_still_saves | pass |

The S8 tests failed before the fix (6 failures: 200 or 302 where 403 was expected) and pass after it. The 462-2 tests
failed before the feature (13 failures, 1 error; only the 403 case already held) and pass after it. The band test failed
before its fix (the gradient). The 462-3 tests failed before the change (6 failures, 1 error, then 1 error for the guard
test) and pass after it.

## Full suite

After 462-3 (head 9241dede), `C:/tools/likha-prun.sh`, 12 processes: 474 units, 12373 tests, 8 units with failures, all
known base failures: ChatbotDataSpeed, CopyValuesScreen, CopyValuesServer, SequencePoolThroughput, ExampleTest,
ItemTableFitScript, NightRun AstraReplayCommand, OwnerPrivate (MarketingSummaryPerf, Read395Pin "data-marketing" and
"daily-ceo"). No new failures. After 462-2 (head 15035cf2): 12369 tests, 7 units, the same base failures without
SequencePoolThroughput.

Earlier run, before 462-2:

Run with `C:/tools/likha-prun.sh`, 12 processes: 474 units, 12354 tests, 8 units with failures. All of them are the
known base failures:
- ChatbotDataSpeed, CopyValuesScreen, CopyValuesServer, ExampleTest, Item (ItemTableFitScript), NightRun
  (AstraReplayCommand);
- OwnerPrivate: MarketingSummaryPerf, and Read395Pin "data-marketing" and "daily-ceo". On origin/main 8693fa1f
  Read395Pin also fails these same 2.

There was one other failure:
- Settings462 test_S1a_the_logo_is_the_stored_one_else_the_initials failed under load with a 404 and passed alone 3 out
  of 3.
- Cause: Signup414TestCase's `Storage::fake('local')` shares one folder, which every process empties in its setUp.
- Fixed in fe4e93e1: the settings tests use a disk folder of their own process.
- Rerun alongside two concurrent Signup414 runs: 3 out of 3 pass.

An earlier full run, before 500c5b4c, also showed failures caused by this branch. Each was traced and fixed:
- Chatblast query counts (ChatbotLiveJarvis, ChatbotLiveNetwork, ChatbotResultsBackground) and OneCompanyOrderSql:
  - Cause: the settings tests left the Meta app marker file `storage/framework/meta-app-rows` in shared storage.
  - Fix: a per-test marker, as MetaTestCase does. All of them pass again.
- Layout byte pins (CppPagePin388, MarketingPagesPin, Read395Pin logs-*, SharedPagesBasePin column settings):
  - With origin/main's layout swapped in, each passes as on base.
  - Re-pinned through each test's record switch, following 59adc30c.
  - The pin diffs are only the S4 top-bar lines and the avatar menu item.

## Existing tests changed

URL change only (/company/profile now redirects to /company/settings):
- tests/Feature/Signup414/IndustryTest.php
  - test_the_owner_or_ceo_edits_the_company_profile now does GET /company/settings, and its redirects now expect
    /company/settings (5 places).
- tests/Feature/Bookings412/BookingSetup436Test.php
  - The business-type test around lines 168-184: two redirect targets and the "screens show it" GET now use
    /company/settings.

Kept in step with the new nav row, route and header (commit 500c5b4c):
- tests/Feature/Nav/ChatResetTest.php: `company_settings` added to LATER, beside `bookings`.
- tests/Feature/Company/368d/M/fixtures/one-company-screens-sql.json: nav-visibility IN list gains id 55, as 412 did.
- tests/Feature/SiteIdentity/IdentityContractTest.php: the two company-settings routes added to ROUTES (the 462-2 logo
  routes were added, then removed again in 462-3).
- tests/Feature/Company/381/GetRouteWalk.php: PARAMS entry for `company/logo/{company}`. An unsigned call gets 403
  before anything is read.
- tests/Feature/Owner385/OwnerMenusTest.php
  - `sidebarUrls()` leaves out `<header class="lk-topbar">`.
  - Reason: the header buttons follow the actual role (spec S4), so while "view nav as" is on they are not part of the
    sidebar being measured.
- Re-pinned renders:
  - tests/Feature/CPP/fixtures/388-pin.json;
  - tests/Feature/OwnerPrivate/fixtures/395/logs-ceo.json, logs-ceo-filtered.json, logs-moic.json;
  - tests/Feature/SiteRead/Pages/pins/daily-output-dec4.html, daily-output-today.html, retrieve-last7.html,
    retrieve-range.html;
  - the column-settings hash in tests/Feature/OwnerPrivate/SharedPagesBasePinTest.php, with a note in its comment.

## S6 contract (for the bot)

- GET /api/gateway/site/identity/company-settings returns 200 with:

  `{company:{name,slug,logo_url|null}, profile:{industry,industry_other,profile,business_type}, options:{industries:{value:label}, types:{value:label}, appointment_industries:[...]}, can_change_type:bool, people:{count:int}, platform:{is_admin:bool, pending_signups:int|null}}`

- POST /api/gateway/site/identity/company-settings/profile, a signed JSON body:

  `{name?, industry, industry_other, profile, business_type?, logo_base64?, remove_logo?}`

  It uses the same rules as the page. One call is all or nothing: every field and the logo are checked first.
  - `name` (462-2): optional; when sent it is trimmed, inner spaces are collapsed, and it must be 2 to 80 characters.
    Otherwise 422 with `errors.name`. Without it the name stays.
  - `logo_base64` (462-3): optional; the picture's bytes, base64 (standard alphabet, as the sign-up's `logo_base64`).
    PNG, JPEG or WebP by its bytes, at most **1,048,576 bytes decoded**, longest side at most 4000 px. It is redrawn as a
    PNG and replaces the old logo (the old file is deleted). Otherwise 422 with
    `errors.logo: ["The logo must be a PNG, JPG or WebP picture of at most 1 MB."]`.
  - `remove_logo: true` (462-3): optional; drops the logo (`company.logo_url` null, the file deleted). If both are sent,
    the new logo wins.
  - The whole body may be up to 1,463,638 bytes on this route (the logo limit as base64 plus 64 KB); over that the guard
    answers 413 `too_large`. Every other identity route keeps 262,144 bytes.
  - Success: 200 with the fresh GET payload.
  - Invalid input: 422 `{error:"invalid", message, errors:{field:[msg]}}`, with every field's error; nothing is saved.
  - A business_type change by someone who is not a platform admin (can_change_type false): 403
    `{error:"forbidden", message}`, where message is the platform-only text. Nothing is saved.
- There are no separate logo routes (462-3 dropped 462-2's POST/DELETE `company-settings/logo`, never released).
- GET keys are unchanged by 462-2 and 462-3.
- On every route the signed person must be the Owner or a CEO of the company, else 403 `{error:"forbidden", ...}`.
- The guard answers as for the other identity routes: 404 not_found while the switch is off, 401 unsigned.
- `logo_url` is a temporary signed URL (60 minutes) to /company/logo/{slug}, or null when no logo is stored.
- `people.count` is the active people of the company.
- `platform.pending_signups` is null unless the person is a platform admin.
- The payload has no AI keys, Botcake, J&T accounts, Meta app, image host or Astra values or statuses.
- Band colour for the bot's twin: one flat `#2563eb` (Tailwind blue-600, the site's `--lk-accent`), no gradient.

### Server body limits for the logo (462-3, nothing changed on any server)

A full logo call is at most 1,463,638 bytes (about 1.4 MB): a 1 MB logo is about 1.33 MB as base64, plus the fields.
- PHP: the repo's `public/.user.ini` sets `post_max_size = 200M` and `upload_max_filesize = 200M`. That covers it, as
  long as the servers' PHP-FPM reads `.user.ini` (it does by default). The page's own multipart upload (at most 1 MB
  file) is also within both.
- nginx: not in the repo. Its default `client_max_body_size` is 1m, which would refuse a logo call over 1 MB (413 from
  nginx, before Laravel), and the page's upload of a near-1 MB file too. Both servers need `client_max_body_size` of at
  least 2m. The 421 result already asked for 16 MB on both sites for the page-settings uploads; if that was done, the
  logo fits.
- Not checked on the servers (no SSH from this task).

## Screenshots (docs/specs/462-screens/)

Each page was rendered by the app in a test harness, signed in as the role, then captured full page with headless
Chrome at a true viewport width (CDP device metrics). The logo's signed link was replaced by the same picture inline,
since a saved file page cannot call the app. The 462 owner shots were replaced by the 462-2 ones; the CEO shots were
taken again with the new card.
- 462-2-view-1440.png, 462-2-view-390.png: the Owner's profile in view mode (logo, name, chips, short profile, Edit profile).
- 462-2-edit-1440.png, 462-2-edit-390.png: the same after Edit profile (shot by clicking the button in the browser).
  All 462-2 shots and the CEO shots were taken again after the flat band and the 1 MB note.
- 462-2-error-1440.png: a failed save (a one-letter name, Other without the text): the form open, the errors under
  the fields, the typed values kept.
- 462-2-saved-1440.png: after a good save ("Saved.").
- 462-ceo-platform-1440.png, 462-ceo-platform-390.png: a CEO who is a platform admin on the platform host, with the
  Platform section.
- 462-marketing-header-1440.png, 462-marketing-header-390.png: a Marketing person (not Owner): no Users or Settings in
  the top bar. /company/settings returns 403 for them.

Looks: section titles are plain sentence-case headings (not small caps), the status dot aligns to the first line of
the status, and card spacing was adjusted. In 462-2, the logo slot no longer shrinks on phones in edit mode, and every
field with an error gets a red border. The Impeccable detector reports no findings on the view.

## Unsure

- The new nav row is hidden for every other role. That follows the 298100 precedent; the menu settings can open it per
  role.
- GET /company/profile keeps its 403 for other roles instead of redirecting everyone.
- logo_url is a signed URL rather than a public file. The bot can show it as long as it fetches within 60 minutes of
  the GET.
- Integrations, Column settings, Menu access, J&T setup and Default flow have no status line; there was no cheap,
  meaningful count for them.
- The Meta pages count counts the company's page token rows.
- People counts exclude inactive people.
- Pending sign-ups are counted from at most 300 rows.
- 462-1:
  - /jnt/accounts/mapping opens with either the /jnt/accounts or the /jnt/accounts/mapping nav link.
  - /jnt/settings (a POST on the J&T accounts screen) follows /jnt/accounts.
  - Admin is treated like any other role: allowed only with the link visible.
- 462-2:
  - The bot's logo: settled by 462-3 (base64 in the profile POST, see the contract).
  - **No company name in the top bar.** The amendment says the new name shows in "the top bar/company label". The top
    bar has no company label, and the sidebar mark "Likha" is the product name, hard-coded in
    `components/sidebar.blade.php`. I left it alone. The new name shows on the page, in the initials, in the people list's
    company column (/owner/users) and in the API. Putting the company name in the sidebar mark would change every page and
    need a re-pin of the layout pins.
  - **A logo file is kept when a sign-up request still points at it.** An approved company starts with its request's
    file, and the platform admins' Companies screen still shows it. Every other replaced or removed file is deleted.
  - A one-character name gets the sign-up's message "Type the company name." (the same check, `checkName`).
  - After a failed save, Cancel resets the form to the values just typed (the form's own values), not the saved ones.
    The view always shows the saved values.
  - `Company::setName` inserts `company.<slug>.name` if the row is missing. Both live servers have these rows; on a
    database with none, the first insert would take precedence over the `config('company.list')` fallback.
- 462-3:
  - **The logo limit is 1,048,576 bytes, not 2 MB.** The amendment said to keep the sign-up's limit if it is under 2 MB.
    The bot uses 2,097,152 now and must change to 1,048,576 to match.
  - `remove_logo` with a new `logo_base64` in the same call: the new logo wins (no error).
  - `remove_logo` takes `true`, `1`, `"1"` or `"true"`; anything else is ignored.
  - A logo body between 256 KB and 1,463,638 bytes is only accepted on the profile POST; the bot must not send a logo
    elsewhere.
  - The servers' nginx limit was not checked (see "Server body limits").
