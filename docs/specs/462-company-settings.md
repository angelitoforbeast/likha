# 462 Company settings: one place for the company's values, a cleaner Company profile, Users and Settings in the header

## Why
The owner wants one central place where an Owner or CEO sees and sets every value of the company. Today the screens are scattered and several have no menu link at all: /company/profile, /chatbot/ai-keys, /platform/* are reachable only by typing the URL. After signing in the owner lands on the Dashboard and could not find the Company profile or where to add users. The owner asked: fix the Company profile's look, make one central settings place, and put Users near the top (header) for Owner/CEO.

## What exists (read these first)
- Company profile: routes/web.php:189 → app/Http/Controllers/CompanyProfileController.php, resources/views/company/profile.blade.php, app/Support/CompanyProfile.php (industry, industry_other, company_profile, business_type in app_settings company.<co>.*; business type editable only by platform admins, spec 436).
- Header: resources/views/components/layout.blade.php:256-322 (`lk-topbar`, avatar menu with "View nav as", Profile, Log out).
- Sidebar: app/Models/NavLink.php (defaultData, visibleFor), app/Support/NavSections.php (BY_URL → 'Settings' section), migration 2026_05_18_140000_create_nav_links_and_visibility_tables.php for how nav rows are seeded; <x-nav-palette> (Ctrl K).
- Roles: app/Support/AccountRoles.php (isCeoOrOwner, OWNER/CEO). Platform admin: app/Support/PlatformAdmins.php; platform host: app/Support/PlatformHost.php; Meta app on/off: MetaApp::on() / app/Services/Meta/MetaAppSettings.php.
- Existing hub pattern: /jnt/config (JntConfigHubController, resources/views/jnt/config_hub.blade.php): cards with icon, title, description, badge.
- Screens the hub links to (each keeps its own access checks): /owner/users, /accounts/create, /assign-roles, /org-chart, /chatbot/ai-keys (ChatbotAiKeys), /meta/pages, /chatbot/botcake-accounts (BotcakeAccounts), /jnt/accounts, /jnt/fee-settings (fee_settings table, host_scope = Company::current()), /jnt/config, /allowed-ips, /owner/nav-settings, /owner/column-settings, /owner/integrations, /platform/companies, /platform/page-defaults, /platform/meta-app.
- The bot (a separate app) proxies site screens through signed identity APIs: routes/api.php:88-146 (`/api/gateway/site/identity/...` behind SiteIdentityGuard), e.g. the users/chart/platform-companies routes. Copy that pattern for the new API below.

## Stories and done-when (each case gets a feature test)
S1. Settings page. GET /company/settings, Owner or CEO only (any other role: 403, same as /company/profile today; guests → login). Page title/heading "Company settings". Layout, top to bottom:
  a. Company card: logo (the company's stored logo if one exists, e.g. from its sign-up; else initials), company name, then the Company profile form inline (Industry, "Your industry" when Other, Business type — select for platform admins, read-only text otherwise —, Short profile, Save). Same validation and storage as today; success message on the same page.
  b. Section "People": cards Users (/owner/users), New account (/accounts/create), Roles (/assign-roles), Org chart (/org-chart) — each card shows a status line, e.g. "12 people".
  c. Section "Connections and keys": AI keys, Meta pages, Botcake accounts. Status lines: AI keys "2 keys, 2 on" / "No key yet"; Meta pages "3 pages connected" / "Meta app not set up on this server" (when MetaApp is off); Botcake "4 accounts" / "No account yet".
  d. Section "J&T and money": J&T accounts ("2 accounts"), J&T fees ("Set for today" / "Not set for today: Overall Summary can't compute" in a warning colour), J&T setup (/jnt/config).
  e. Section "Access": Allowed IPs ("5 addresses"), Menu access (/owner/nav-settings), Column settings (/owner/column-settings), Integrations (/owner/integrations).
  f. Section "Platform" only for platform admins (PlatformAdmins::is) when the platform screens are reachable on this host: Companies ("2 waiting for approval"), Default flow, Meta app ("Set" / "Not set").
  A card is shown only if the signed-in person may open its screen (reuse each screen's own check or NavAccess; never show a link that answers 403/404). Status lines are counts or set/not set only.
S2. Nothing sensitive on the page or in its HTML: no key, secret, token, password, verify token, or last-4 of anything. A test seeds an AI key, a Botcake token, a Meta app secret and asserts none of their values or last-4 appear in the response.
S3. /company/profile: GET redirects (302) to /company/settings; POST /company/profile still saves and redirects back to /company/settings with the success message. Old tests for the profile keep passing or are updated only where the URL changed (list every changed test in the result).
S4. Header (layout.blade.php topbar): for Owner/CEO (actual role, not "view nav as"), two buttons before the avatar: "Users" (icon fa-users, → /owner/users) and "Settings" (icon fa-gear, → /company/settings). Labels visible on wide screens, icon-only with aria-label on phones (<640px). Other roles don't see them. The avatar menu gets "Company settings" above Profile for Owner/CEO.
S5. Sidebar: a nav row key `company_settings`, label "Company settings", url /company/settings, icon fa-solid fa-gear, visible to CEO (Owner maps to CEO), placed first in the Settings section (NavSections BY_URL + order). Added through a migration that INSERTs the nav row and its CEO visibility row if missing (no new table, no ALTER), plus NavLink::defaultData. Ctrl K finds "Company settings".
S6. API for the bot (the bot will show the same page minus anything with keys): 
  - GET /api/gateway/site/identity/company-settings → 200 JSON `{company:{name,slug,logo_url|null}, profile:{industry,industry_other,profile,business_type}, options:{industries:{value:label}, types:{value:label}, appointment_industries:[...]}, can_change_type:bool, people:{count:int}, platform:{is_admin:bool, pending_signups:int|null}}`.
  - POST /api/gateway/site/identity/company-settings/profile with {industry, industry_other, profile, business_type?} → same rules as the page; 200 with the fresh GET payload, 422 `{errors:{field:[msg]}}`.
  - Both behind SiteIdentityGuard like the other identity routes; the signed person must be Owner/CEO of the company, else 403; business_type changes only when can_change_type.
  - The payload never contains AI keys, Botcake, J&T accounts, Meta app, Image host or Astra values or statuses. A test asserts the JSON keys are exactly the list above.
  - Write the contract into the result so the bot developer can match it.
S7. Looks: clean and consistent with the site (lk- topbar styles, existing card styles; Tailwind classes available in the layout). Max width ~960px, cards in a responsive grid (3 columns desktop, 1 on phone), each card: icon, title, one-line description, status line, whole card clickable. Use the impeccable skill if available (critique + polish); otherwise follow the existing /jnt/config hub look. Screenshots after building, signed in locally, at 1440px and 390px wide, as Owner and as a non-Owner role, into docs/specs/462-screens/.

## Constraints
- Page labels, buttons and errors in English.
- No new table, no ALTER. Only the nav-row INSERT migration.
- Don't change the linked screens or their access rules. Status queries are cheap counts (indexed, scoped to the current company).
- Every Owner/CEO check uses AccountRoles; every company-scoped value uses the existing CompanySetting/Company helpers (APP_COMPANY_ROWS servers keep company.<slug>.* keys).

## Out of scope
- The bot's screen (separate spec in the bot repo; it will use S6's API).
- Adding role checks to /jnt/accounts, /jnt/fee-settings, /import_gsheet/settings (known gap, separate fix).
- New settings values or moving any existing screen.

## Budget
Large job. Max 2 attempts per failing step; at the cap stop and report. 

## Report back (in the result file and your final message)
Commits (sha + subject), each story's test names and pass/fail, full-suite totals and any non-baseline failure with its alone-rerun result, the migration name, changed old tests, the S6 contract verbatim, screenshot paths, and anything you were unsure about.
