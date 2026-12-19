# 436 Booking setup by page: result

Branch `fix/436-booking-setup-by-page` from `5dd926e2` (live). No migration; no new table or key beyond the existing
`business_type` rows (written as before, by fewer paths).

## Cause

The site's web Setup already showed the sections for an Appointments page of an Orders company (it read
`PageType::companyHasAppointments`), but it always showed the company "Business type" box on top, and the setup data
(`GET bookings/setup`, web and identity API) gave the company's `business_type`. The bot's Setup (bot
`resources/js/pages/bookings/setup.tsx`: `appointments = businessType === 'appointments'`) decided by that field, so on
Likha (an Orders company) an Appointments page showed only the Business type box. Saving Appointments there (or on
Integrations, or on Company profile) changed the whole company.

## Changes (file:line)

- `app/Services/Bookings/BookingDesk.php`
  - :30 `ORDERS_PAGE` = "This page takes orders. Set its Type to Appointments in Page settings to take bookings."
  - :142 `setupOf`: the page's type decides. Appointments page: the data with `page_type: "appointments"`; no
    `business_type` / `business_types`. Orders page of the person's, or no Appointments page: 404 `not_found` with the
    line as `message` plus `page`, `page_type: "orders"`, `pages`. A named page that is not the person's, or a person
    who sees no page of the company: 404 "Pick one of your pages." as before.
  - :168 `setupTarget` (shared by the web page and the API), :185 `ordersPage`.
  - :223 `saveSettings`: a `business_type` in the body is refused 403 (before anything is saved) unless platform admin;
    the answer gives `page_type` instead of `business_type`.
  - :236 `setBusinessType(int $userId, ...)`, :245 `mayChangeBusinessType`: `PlatformAdmins::is`, else 403
    `forbidden` with `BusinessType::ONLY_PLATFORM`.
- `app/Support/BusinessType.php:26` `ONLY_PLATFORM` = "Only the platform admins can change a company's business type."
- `app/Services/Bookings/BookingPages.php:97` `seenBy`: every page of the company the person sees (any type).
- `app/Http/Controllers/BookingsController.php:51` `setup`: uses `setupTarget`; :122 `businessType`: platform admins only.
- `resources/views/bookings/setup.blade.php`: Business type box and its script removed; :39 "No pages yet" (the
  person sees no page of the company); :41 the plain line (`id="bks-orders"`); :22 picker of Appointments pages with a
  "Appointments pages" placeholder when an Orders page is open; :101 picker script moved above the early return.
- `app/Http/Controllers/CompanyProfileController.php:42` `update`: a business type different from the current one is
  403 for anyone but a platform admin (nothing saved); with none sent the type is kept (the Industry suggestion no
  longer changes it). `app/Support/CompanyProfile.php:133` writes `business_type` only when given (sign-up still
  gives it). `resources/views/company/profile.blade.php:34` the type shown as text; the select only for a platform
  admin; the industry-to-type script removed.
- `resources/views/owner/integrations.blade.php:27` Business type shown only, with the ONLY_PLATFORM line; the select,
  Save and its script removed. `IntegrationsController.php:52` comment.
- Platform admins (436-5): `routes/web.php:146` `POST /platform/companies/{slug}/business-type`,
  `PlatformCompaniesController.php:93` `businessType` (unknown company 404, wrong type back with an error, logged
  `COMPANY_BUSINESS_TYPE_CHANGED`); `resources/views/platform/companies.blade.php:146` a select and Change button per
  company in the Companies table. Identity API for the bot's platform screen: `routes/api.php:127`
  `POST platform/companies/{company}/business-type`, `SiteIdentityController.php:484` `platformBusinessType` (404 for
  non-admins as every platform route; 422 `invalid` for a wrong type; answer `{company}` in the shape of
  `GET platform/companies` `companies[]`). `CompanySignup.php:235` `company($slug)`.
- Sign-up / New company / approve: unchanged (they still set the type).

## Tests

- New `tests/Feature/Bookings412/BookingSetup436Test.php` (10 tests): 436-1 web :75, identity :103; 436-2 Orders page
  :115, no Appointments page :135; 436-3 :149; 436-4 every path :162, sign-up still sets it :191; 436-5 :199; 436-6
  :222; 436-7 :235. Against `5dd926e2` (the file copied into a base worktree): 8 of 10 fail (page_type missing, the box
  present, 200 where 403, no platform route, no ORDERS_PAGE); the sign-up and 436-6 tests pass there (guards).
- Updated, with why:
  - `BookingScreensTest::test_who_opens_the_screens`: asserted the Orders company's CEO sees the Business type box and
    switches the type (422 / 200); now no box ("No pages yet": Incepxion has no page in that test) and 403 with the
    platform line.
  - `IdentityBookingsTest::test_rights_per_role`: asserted `business_type` in the settings answer; now `page_type`.
  - `Signup414/IndustryTest::test_the_owner_or_ceo_edits_the_company_profile`: asserted the Owner changes the type on
    Company profile; now 403 for another type, and a save without one keeps Orders.
  - `SiteIdentity/IdentityContractTest`: the new route in ROUTES, `{company}` filled in the 404/401 loops;
    `Signup425/IdentityWalk425Test`: `{company}` filled with each company (the new company's Owner gets 404, nothing
    of Likha or Incepxion changes).
  - `Company/scan-allow-381.php`: two reviewed NO-READ entries for the new request field; the `setupOf@setting` entry
    removed (it no longer reads the type); the `saveSettings@setting` reason updated.
- Bookings412 folder 59 tests OK; Chatblast PageType424 (9) and PageType424Script (2) OK; IdentityContract 14 OK;
  Signup414 52 OK; Signup425 17 OK; NightRun AstraReplay alone 19 OK.
- Full suite (likha-prun, 448 groups, 11751 tests) on `2514a288`: non-zero groups ChatbotDataSpeed S_207_9, CopyValues
  S_343_3 / S_343_4, ExampleTest, ItemTableFitScript, Read395Pin S_395_1 (all known), NightRun S_31_3 (known flaky,
  passes alone), OwnerPrivate MarketingSummaryPerf (skipped, listed as risky), and CompanyScanTest (the two new
  methods; fixed by the scan-allow change above in `18ae4b8d`: CompanyScanTest 6 OK and ScanAllow424Test OK alone on
  it). No new failure.

## Story changes and decisions

- 436-2: a company where the person sees no page at all keeps "No pages yet" instead of the orders line (the line
  speaks of "this page"); the API keeps "Pick one of your pages." for that case, as before.
- 436-6 kept as 424: the setup API still answers 404 for an Orders page; the 404 body now carries `page_type`, `page`,
  `pages` and the line, so the bot can decide the same way without a 200.
- A named page that is not one of the person's: the web page opens the first Appointments page (as before); the API
  answers "Pick one of your pages." (as before).
- Platform admins may also change the type through `POST /bookings/setup/business-type`, the settings `business_type`
  and Company profile (the rule is "platform admins only", on every path); the screens show the control only on
  /platform/companies (and Company profile for a platform admin).
- Added the identity route for the platform change so the bot's platform screen can copy the control (436-5).

## What the bot copy must change

1. `GET bookings/setup` (identity) answer:
   - removed: `business_type`, `business_types`;
   - added: `page_type` (`"appointments"` on every 200).
   - 404 for an Orders page, or a company/person with no Appointments page: `{error: "not_found", message: "This page
     takes orders. Set its Type to Appointments in Page settings to take bookings.", page: <name or null>, page_type:
     "orders", pages: [{key, name}, ...]}` (`pages` = the person's Appointments pages, maybe empty).
   - 404 "Pick one of your pages." stays for a page not of the person's, or a person who sees no page (bot: "No pages
     yet").
   - The old 404 message "Bookings are for pages that take appointments." is no longer given by setup (the calendar and
     other APIs still give it): remove it from the setup handling in `BookingsController::first()` (ORDERS_COMPANY_MESSAGES)
     and treat a 404 with `page_type: "orders"` as "show the line", not a 404 page and not another page-less call.
2. `PUT bookings/setup/settings` answer: `business_type` removed, `page_type` added. A body with `business_type` is
   403 `{error: "forbidden", message: "Only the platform admins can change a company's business type."}` unless the
   actor is a platform admin.
3. Setup screen (`resources/js/pages/bookings/setup.tsx`, `site-screens/bookings/bookings-setup.js`,
   `BookingsController::screen()`):
   - decide by `page_type`, not `businessType` (drop the `businessType` / `types` props);
   - remove the "Business type" section (`#bks-type`, `#bks-type-select`, "Save business type", `#bks-type-msg`) and
     its script; remove the bot route `POST bookings/setup/business-type` and `BookingsController::businessType`;
   - Orders page / no Appointments page: no sections, one box `<div class="bk-card-box bk-empty" id="bks-orders"><p>`
     with the message text; the page picker lists `pages` with a first disabled option "Appointments pages" when an
     Orders page is open (with one Appointments page and an Appointments page open: the plain page name, as before);
   - "No pages yet" only when the site answers "Pick one of your pages." page-less.
4. The bot's Integrations / company profile copies (if any): Business type shown as text with "Only the platform admins
   can change a company's business type."; no select or Save.
5. Platform companies screen (`resources/js/pages/platform/companies.tsx`): in the Companies table, a select (Orders /
   Appointments, `aria-label="Business type of <name>"`) and a "Change" button per company, calling
   `POST platform/companies/{company}/business-type {business_type}`; 200 `{company: {slug, name, active,
   business_type, industry, owner_user_id}}`, 422 `invalid` "Business type: Orders or Appointments.", 404 for an unknown
   company or a non-admin. Sub line: "The companies of this site. The business type is the type of every page without
   its own Type; only platform admins change it."
