# Spec 385: an Owner role above CEO, one per company

**Shape:** change · **Weight:** medium · **Risk tier:** high (access control for two companies; a mistake locks people out or lets one company see the other)

## Why

The owner wants each company to have one Owner account above its CEOs. The Owner is the company's account; its login on the bot side (incepxionbot.com, which signs in with these accounts) will be the company's Gmail. CEOs stay CEOs. Today the roles are `employee_profiles.role`: CEO, Marketing - OIC, Marketing, Data Encoder - OIC, Data Encoder (and the code compares these strings in about 158 places, `'CEO'` alone).

## Design (decided)

1. **New role `Owner`.** Add it wherever the role list is defined or offered (forms, validation, nav settings, any role list or config). Owner can do **everything a CEO can do, everywhere**, with no exception: every route, page, button, menu item, query scope and policy that allows `CEO` also allows `Owner`. Introduce one helper (for example on the user or employee profile: `isCeoOrOwner()`, or a role-rank helper) and use it in place of each direct `'CEO'` comparison that grants access. Comparisons that only *display* a role name keep the real name. Do not change what any other role can do.
2. **Only for Owner, on top of CEO:** only an Owner may give or take away the Owner role, and only within the Owner's own company; a CEO cannot create, edit, deactivate or change the password of an Owner. At most one active Owner per company (a second is refused with a clear message).
3. **Company scoping is unchanged**: an Owner sees only their own company, exactly like a CEO (specs 368b, 368c, 380, 381; `App\Support\Company`). Never decide a company by an id range.
4. **Data step (an artisan command, run at release, not a migration):** `users:set-owner` with:
   - `--user=<id>`: sets that existing user's role to Owner (refuses if the company already has another active Owner, or the user is deactivated);
   - `--company=<key> --email=<email> --name=<name>`: creates a new user in that company with role Owner and that email, with a random password nobody sees (never printed, never logged; store only the hash). If the app has a password-reset flow, say in the result how the Owner sets a password; if it has none, say so.
   - `--dry-run` prints what it would do and writes nothing. Idempotent: a second run changes nothing.
   - It never prints passwords, tokens or other users' emails.
   The release will run: `users:set-owner --user=1000000001` (Likha's owner, today a CEO) and `users:set-owner --company=incepxion --email=<the Incepxion company Gmail> --name="Incepxion Owner"` (the email is given at release time, not in the code).
5. **The site API that the bot reads** (the site-read / identity endpoints that serve users and roles to incepxionbot, if this repo has them; search for them): Owner is served as its own role name `Owner`, not folded into CEO. Report in the result which endpoints carry roles.

## Stories (add a slice 385 to `qa/stories.md`; each case a test named after its id)

- S-385.A Owner can do all a CEO can.
  - A.1 A route walk: for every GET route a CEO of a company gets 200 on (with seeded data), an Owner of the same company also gets 200; and every route a CEO gets 403/404 on, the Owner gets the same.
  - A.2 Every place that compared role to `'CEO'` for access now accepts Owner (a test that greps the app code for a direct access comparison to `'CEO'` outside the helper and fails if one remains, with a reviewed allow list for display-only uses).
  - A.3 Menus and buttons a CEO sees, the Owner sees (nav settings, sidebar).
- S-385.B Owner limits.
  - B.1 Only an Owner can grant or remove Owner; a CEO trying gets refused, and the row is unchanged.
  - B.2 A CEO cannot edit, deactivate or change the password of an Owner.
  - B.3 A second active Owner in a company is refused.
  - B.4 An Owner of Likha cannot see or change anything of Incepxion (404), and the other way round.
- S-385.C Other roles unchanged.
  - C.1 Marketing - OIC, Marketing, Data Encoder - OIC and Data Encoder keep exactly today's access (existing tests stay green).
- S-385.D The data command.
  - D.1 `--user` makes an existing CEO an Owner; `--dry-run` writes nothing; a second run changes nothing.
  - D.2 `--company --email --name` creates an Owner; the password is never in output or logs.
  - D.3 It refuses a second Owner, a deactivated user, an unknown company.
- S-385.E Site API.
  - E.1 The bot-facing user/role endpoints return `Owner` for an Owner.

## Constraints

- Read specs 368b, 368c, 380, 381 and their results for company scoping and the guard tests. The full suite takes about 7 minutes through `C:\tools\likha-prun.sh` (read it first; paratest doesn't work here).
- Done-when: the new tests pass; the full suite adds no new failures compared with main (3 known failures on main; tests sharing a log or upload file can fail in parallel and pass alone); `users:set-owner --dry-run` runs on a test database; the result file is committed.
- A migration only if a column or enum truly needs it (say why in the result); prefer none.
- Out of scope: the bot app (incepxionbot), Gmail linking, page assignments per person, any change to other roles.
- Budget: medium to large job; 2 attempts per failing step. If the design proves wrong in the code, stop and write it in the result instead of guessing.
