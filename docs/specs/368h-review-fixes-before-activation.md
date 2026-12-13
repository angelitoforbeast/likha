# 368h: the 368g review's fixes before a second company

Branch `feat/368h` from `8187bee9` (the reviewed head of `feat/368g`). Read `docs/specs/368g-orders-by-id-chats-per-company.md`
and `docs/specs/368g.result.md`: same decisions, G2 (an order's company is decided by its order id via `OrderPages`, never
its page name), and the same rules (one company: SQL exactly the base's, proved by one-company SQL fixture tests like
`tests/Feature/Company/368g/OneCompanyOrderSqlTest`; a two-company test that fails before each fix).

## Fix the release review's findings

1. `app/Services/BotcakePsidMatcher.php:69`, `:72` (`orderQuery`, used by the UPDATE at about :238 and by :155): wrap the
   exact and case-insensitive order matches in `OrderPages::scope(..., 'PAGE')`. Scenario: a shared page name; one
   company's PSID sheet row must never write a PSID onto the other company's order.
2. `app/Http/Controllers/OwnerPrivateController.php` order reads with no company clause (about :709, :794, :822, :3914,
   :4452, :4480, :5025, :5061, :5069, :5135): scope by order id (`OrderPages::scope` / `whereSql`). `/owner/private` is
   open to CEO, Marketing and Marketing - OIC (see `ItemController.php:23`), so another company's CEO must see only their
   orders; the owner sees all.
3. `app/Http/Controllers/JntSupplyController.php` (about :217, :242, :291, :309, :324, :337, :362, :480): hold, velocity
   and proceed counts per company by order id.
4. `app/Services/NavBadgeService.php:55, :71, :87`: with more than one company only, cache `counts()` per company for
   about 60 seconds, keyed with `Company::cacheSuffix()`. With one company: no cache change, same SQL.
5. `app/Services/BotcakeCustomerMatcher.php:85`, `:130`: same as 1 (order-id clause on writes).
6. `app/Http/Controllers/BotcakeCustomersController.php:91`: order counts per company by order id.
7. `app/Support/CompanyOwnTags.php:~171`: make the G4 `--from-id` shared-name check run whenever any order has a non-NULL
   `macro_output_pages.host_scope`, not only when another company has a page or user row.
8. Two companies only: the `BotcakePsidMatcher` UPDATE (~:312) and the SummaryOverall `_mo_norm` CREATE TEMPORARY TABLE …
   SELECT (`SummaryOverallController` ~:317) must not read `macro_output_pages` inside a locking statement: select the ids
   first (plain SELECT), then update/insert by id, as `BotcakeCustomerMatcher` does. One company: unchanged SQL.

Do NOT change chat direct-message behaviour (an open question for the owner).

## Tests

Run the new tests on the base ("fails before") and on the branch ("pass after"). Run `tests/Feature/Company`, Chat,
OrderEncode, Orders, Checklist, Chatblast folders and the full suite (known base failures: ExampleTest,
ItemTableFitScriptTest, SharedPagesBasePinTest `/owner/private`; parallel flakes: Chatblast speed files,
AstraReplayCommandTest, file-serving 404s in Chat/MessagesTest and Chat/VoiceTest when another run shares the machine).
Don't run two suites at once.

## Rules

Never touch servers, production databases, `.env` or secrets; no push. Commits: conventional style, no attribution lines,
no person or assistant names. No migrations. Page text in English; no company name in app code. At most 2 attempts at a
failing step; stop and report if stuck or if a fix would change one-company SQL.

## Done when

`docs/specs/368h.result.md` committed (each fix with file:line, tests failed-before/pass-after, one-company SQL proof,
folder and full-suite counts).
