# 436 — Booking setup follows the page's type; only platform admins change a company's business type

## Why
Spec 424 made the type per page (Orders or Appointments), but Booking setup still decides by the company's business type: on an Orders company (Likha) a page set to Appointments opens Setup with only the company "Business type" box and no Services, Staff, Hours or Settings. That box changes the whole company: saving Appointments there would turn every page without its own type into an Appointments page. The owner: a company must not be able to change it; only the platform owner/admins.

## Stories
- 436-1: Setup for a page whose type is Appointments (on an Orders company) shows Services, Staff, Hours and Settings for that page and saves them (web /bookings/setup?page=… and the identity API the bot uses).
- 436-2: Setup for an Orders page, or with no Appointments page: no setup sections; a plain line "This page takes orders. Set its Type to Appointments in Page settings to take bookings." (with the page picker listing only Appointments pages as 424 does). No ?page: the first Appointments page the person sees (as 424).
- 436-3: The company "Business type" box is removed from Setup (web and the data the bot gets). The setup API response gives the page's type (`page_type`) so the bot decides the same way.
- 436-4: Changing a company's business type is refused for everyone but platform admins, on every path that can change it after sign-up: POST /bookings/setup/business-type, the settings save's business_type, the identity API, Integrations, Company profile, any other found (grep). Refusal 403 with "Only the platform admins can change a company's business type." Sign-up/new company creation keeps setting it as today.
- 436-5: Platform admins can still change it where platform admins manage companies (find the existing platform companies screen; if it has no business type control, add a minimal one there; English labels).
- 436-6: Bookings menu, calendar, pickers and APIs keep working by page type as in 424; nothing changes for Incepxion and Likha Orders pages.
- 436-7: Each company only sees its own pages and settings (as today).

## Done when
Tests for 436-1..436-7 (fail before where new, pass after); Bookings/PageType/424/412 tests pass (update any that asserted the company box, saying why); full suite no new failures; diff limited to needed files. Result file docs/specs/436-booking-setup-by-page.result.md committed with file:line changes, evidence, suite totals, story changes, and an exact "What the bot copy must change" section (API response fields, texts, removed UI).

## Out of scope
Default flows per business type (separate), the bot copy (built from this), Team box (435).
