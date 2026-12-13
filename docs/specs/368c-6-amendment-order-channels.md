# Amendment 368c-6 (slice 3, orders)

Part of spec 368c (`docs/specs/368c-company-shared.md`, which is not edited after its first commit). It builds on amendment
368c-5 (`docs/specs/368c-5-amendment-orders-page-table.md`). Saved word for word as received from the coordinator on
2026-12-11.

---

Amendment 368c-6 (slice 3, orders). Save it word for word, list it in your result and build it on feat/368c-s3.

| Change | Who, why |
|---|---|
| Some order "page" names are order channels, not Facebook pages: telesales, resellers and manual entry. They need no page id and must not be listed as "Page not in your page list". Which names are channels is data, not code. Add a per-company setting (a `CompanySetting` key the 368a way, or an app_settings row like the other per-company keys), `orders.channel_prefixes`: a comma-separated list of name prefixes, matched after `Company::pageKey()` normalisation with a following space or end of string. Seed each server's own company with `4ro,tele,tcp,rid`, written only when the setting is missing. Orders from a channel still get their `macro_output_pages` row, with a NULL page id and the importer's (or creating user's) company. They don't show in `OrderPages::unlisted()` or on the import screen's missing-page line. | Owner, 2026-12-11: "Hindi Facebook page siya mga yun, yung mga for RO, Tele, TCP, RID." On Incepxion, 161 order page names in the last 60 days have no page id; most are these channels (rid 76, tcp 26, tele 16, 4ro 12). |
| The owner can see and edit the prefix list. If an existing settings screen for the company's order settings fits, add the field there, in English: "Order channels (not Facebook pages)". If none fits, list the setting in your result and the merge will add it to `/owner/no-company`. | Owner wants every input shown and editable. |
| `ff` and `manual` are not in the list yet. The owner hasn't said whether they are channels. | Pending. |

With one company, nothing else changes. Test both cases (a channel order and a real unlisted page) and the one-company SQL check. Commit and report the head sha. Stop only processes you started.
