# 462 result: Company settings page, header buttons, nav link and identity API (with amendment 462-1)

Base 8693fa1f. Branch feat/462-company-settings. Not pushed, not deployed.

Amendment 462-1 (the owner, 2026-12-22): S8 added. /jnt/accounts (with /jnt/accounts/mapping and /jnt/settings),
/jnt/fee-settings and /import_gsheet/settings open only for the Owner, a CEO, or a role with that screen's nav link
visible. The line "Adding role checks to /jnt/accounts, /jnt/fee-settings, /import_gsheet/settings" is no longer out of
scope. It ships as its own test and fix commits, so it can be reverted alone.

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
| (this commit) | docs(specs): 462 result and screenshots |

To revert 462-1 alone, revert b9f8348e and 3cf7a24e.

## What changed

- `GET /company/settings` (`CompanySettingsController`, `resources/views/company/settings.blade.php`). The page has:
  - a company card with the logo (or initials) and the profile form;
  - five sections of cards, built by `app/Support/CompanySettingsHub.php`. A card shows only if the person can open its
    screen, and every status line is a company-scoped count.
- `GET /company/logo/{company}`: the stored logo, reachable only through a temporary signed URL (60 minutes).
- `app/Support/CompanyProfileForm.php`: the profile save rules, shared by the page and the API.
  - `GET /company/profile` now redirects to /company/settings. Other roles still get 403 there.
  - `POST /company/profile` saves and redirects to /company/settings with "Company profile saved.".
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

## Stories and tests (tests/Feature/Settings462, 49 tests, 513 assertions, all pass)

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
| S8 (462-1) | ScreenAccess4621Test (each runs for all three screens where it applies): test_S8_owner_and_ceo_open_the_screen, test_S8_a_role_with_the_nav_link_visible_opens_the_screen, test_S8_admin_without_the_nav_link_and_other_roles_get_403, test_S8_jnt_account_writes_by_a_role_not_allowed_are_refused_and_change_nothing, test_S8_fee_writes_by_a_role_not_allowed_are_refused_and_change_nothing, test_S8_gsheet_settings_writes_by_a_role_not_allowed_are_refused_and_change_nothing, test_S8_an_allowed_role_still_saves | pass |

The S8 tests failed before the fix (6 failures: 200 or 302 where 403 was expected) and pass after it.

## Full suite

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
- tests/Feature/SiteIdentity/IdentityContractTest.php: the two company-settings routes added to ROUTES.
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

- POST /api/gateway/site/identity/company-settings/profile with `{industry, industry_other, profile, business_type?}`
  uses the same rules as the page.
  - Success: 200 with the fresh GET payload.
  - Invalid input: 422 `{error:"invalid", message, errors:{field:[msg]}}`.
  - A business_type change by someone who is not a platform admin (can_change_type false): 403
    `{error:"forbidden", message}`, where message is the platform-only text. Nothing is saved.
- The signed person must be the Owner or a CEO of the company, else 403 `{error:"forbidden", ...}`.
- The guard answers as for the other identity routes: 404 not_found while the switch is off, 401 unsigned.
- `logo_url` is a temporary signed URL (60 minutes) to /company/logo/{slug}, or null when no logo is stored.
- `people.count` is the active people of the company.
- `platform.pending_signups` is null unless the person is a platform admin.
- The payload has no AI keys, Botcake, J&T accounts, Meta app, image host or Astra values or statuses.

## Screenshots (docs/specs/462-screens/)

Each page was rendered by the app in a test harness, signed in as the role, then captured full page with headless
Chrome at a true viewport width (CDP device metrics).
- 462-owner-1440.png, 462-owner-390.png: the Owner, Likha.
- 462-owner-saved-1440.png: after saving the profile.
- 462-ceo-platform-1440.png, 462-ceo-platform-390.png: a CEO who is a platform admin on the platform host, with the
  Platform section.
- 462-marketing-header-1440.png, 462-marketing-header-390.png: a Marketing person (not Owner): no Users or Settings in
  the top bar. /company/settings returns 403 for them.

Looks: section titles are plain sentence-case headings (not small caps), the status dot aligns to the first line of
the status, and card spacing was adjusted. The Impeccable detector reports no findings on the view.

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
