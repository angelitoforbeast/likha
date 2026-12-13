# 368c amendment 2 (slice 4, ads)

Sent by the coordinator on 2026-12-11, saved verbatim. The spec file `368c-company-shared.md` stays unchanged.

Amendment 368c-2 (slice 4, ads). Save it verbatim as part of your spec, list it in your result and apply it.

| Change | Who, why |
|---|---|
| `ad_catalog`, `ad_campaign_creatives` and `ads_manager_reports` (and any other ad row table the Meta sync or the ads upload writes) get two nullable columns: the Facebook page id and the company (368a `host_scope` pattern). Both are stamped at write time. The Meta sync already reads the page id (`MetaAds\Insights::pageId()`: object_story_spec.page_id, actor_id, effective_object_story_id) and today only uses it to look up the name: store it. The company comes from the run's company (the uploading user's, or the account/token owner's for the sync), never from the page name. | Owner, 2026-12-11: "isave na yes". Ads rows hold only a page name today; on Incepxion 771 daily-spend rows sit under 11 page names that aren't in the page list, and on Likha 293 creatives carry a person's name instead of a page. |
| Uploads require the page id. Every row of an ads upload must resolve to a page id: from the file if it has one, otherwise through its ad id (ad_catalog / ad_campaign_creatives, then the Meta API for that ad if the company has a token). A page id that is not in the company's page list counts as unresolved too. Unresolved rows are NOT saved. The upload screen shows them before the save: each row's page name or ad id and the reason ("no page id", "page not in your page list"), with the count, so staff can add the page and upload again. Rows that resolve are saved as usual. | Owner, 2026-12-11: "irequire na din sa pag-uupload". Staff will see refused rows for pages missing from the page list until those pages are added; that is intended. |
| Old rows: nothing is backfilled. NULL company = the server's own company; NULL page id is allowed on old rows. With one company the screens stay as today, except the new refusal on upload (test it). Migrations: `ADD COLUMN … NULL, ALGORITHM=INSTANT`. Put any index in its own migration (`INPLACE, LOCK=NONE`) and estimate its time (`ads_manager_reports` is about 1.28M rows on Incepxion). | Reviewer: no updates of millions of live rows. |

Everything else in your brief and in 368c-1 stays.
