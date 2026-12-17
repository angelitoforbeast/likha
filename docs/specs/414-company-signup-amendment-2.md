# 414 amendment 2: a platform admin makes a company and types its Owner's first password

Owner's choice, 2026-12-17. Builds on [414 company sign-up](414-company-signup.md).

## Why

Google sign-in is off on the live site (no `GOOGLE_SIGNIN_CLIENT_ID`), and there is no password reset. An Owner made by
Approve gets a random password nobody knows and signs in with Google only, so on the live site that Owner could not sign
in at all. The platform admin needs a way to make a company whose Owner can sign in at `/login` today.

## What

1. **New company** on `/platform/companies` (platform admins only; 404 for everyone else, as the rest of the screen).
   Fields: Company name, Business type (Orders / Appointments), Owner email, Owner password, Confirm password.
   - The password is typed by the admin and given to the Owner by the admin. At least 12 characters (up to 200), both
     fields the same. It is stored hashed only and never shown, logged, flashed back to the form or returned again.
   - It runs the same code as Approve (`NewCompany::create`): the company key, the company rows (name, url, ref prefix,
     `settings.own_only`), its profile with the business type, Active, then the Owner account (role Owner, status
     Active, tagged to the new company), and the Bookings menu link synced to the business types. One transaction.
   - Refusals, in English, nothing made: the server serves one company (Approve's rule, unchanged), the email is
     already an account, the name is already a company of this site, a field is missing or wrong.
   - No sign-up request row is made; the company has no `signup_request` row.
   - Rate limit: 30 per minute per admin, as the other admin changes.
2. **Approve** gets the same optional "Set a first password" (password + confirm). Empty: today's behaviour (a random
   password, Google sign-in only). Filled: the same checks as above, and the Owner can also sign in at `/login` with the
   Gmail and that password; the Google account stays linked.
3. The Owner signs in at `/login` with that email and password and lands in their own company only (company isolation
   as today). A test signs in that way and walks every GET route as the 414 route-walk test does; a test checks that the
   password is in no response, session, log line or settings row.

## Not changed

- Approve's server rule: approval (and New company) is refused unless `APP_COMPANY_ROWS` is on and 2 or more companies
  are active on the server. Such a server activates its second company with `company:activate` first.
- Approve still allows a name another company already has (spec 414: own key such as `likha-2`); only New company
  refuses a taken name.
- No password reset, no Google sign-in change.

## Done when

- The New company form makes a company whose Owner signs in at `/login` and sees nothing of the other companies on any
  GET route.
- The password never appears in a response, the session, a log line or a settings row; it is stored hashed.
- Non-admins get 404; the 31st try in a minute gets 429.
- 414, SiteIdentity and Company tests pass; the full suite has no new failures against the base.
