# 368c amendment 4 (slice 4, ads)

Sent by the coordinator on 2026-12-11, saved verbatim. The spec file `368c-company-shared.md` stays unchanged.

Amendment 368c-4 (slice 4, ads). It replaces the "unresolved rows are NOT saved" part of 368c-2 for ad rows. Save it verbatim and list it in your result.

| Change | Who, why |
|---|---|
| Ad rows are never dropped. In the Meta sync (`MetaAds\Sync::withPageNames` and `Insights`) and in any ads upload, a row whose page id is not in the company's page list is still saved, with its page id and its company. The company comes from the run (the account or token owner, or the uploading user), never from the page. The page name is the page list's name when the page id is known. Otherwise it is the name borrowed from an earlier row of the same ad. Otherwise it is a fixed placeholder, `Page <page id>`, because `page_name` is NOT NULL. The run log and the upload screen list every such page id with its row count under "Page not in your page list: add it in page settings". The owner's `/owner/no-company` page (slice 1) and the ads screens show these as missing pages. When the page is added to the page list, reads by page id show the right name, and the next sync run rewrites `page_name` on that page's rows from the last 60 days in bounded batches. A row with no page id at all (an upload file without one, whose ad id can't be resolved) is saved with NULL page id and listed the same way. | Owner, 2026-12-11: "hindi pwede laktawan, dapat maayos yun". Spend must never disappear; a missing page is something to fix, not a reason to drop data. |
| The skip in `Sync::withPageNames` ("No page name, skipped") goes away. Test that an ad of an unmapped page is saved with its page id and company and is listed, and that it gets renamed after the page is added. Keep the one-company SQL check for mapped pages. | Same. |

Everything else in 368c-1 and 368c-2 stays.
