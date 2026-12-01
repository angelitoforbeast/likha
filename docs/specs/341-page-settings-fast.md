# SPEC 341: page settings opens fast

Goal: /chatblast/page-settings opens without waiting for the customer counts. Both sites (Likha and Incepxion) get the same behavior.

Why (facts are marked measured, or read in the code):
- Measured on Incepxion, server time for the HTML page: Dec 1, 6 loads, average 15.0 s, max 33.6 s, 3 over 10 s, 1 over 30 s. Nov 30, 5 loads, average 26.2 s, max 60.0 s (a 504), 3 over 10 s, 2 over 30 s, 1 that reached the 60 s limit. The HTML is about 4.7 MB. The /grid poll averages 0.5 s, max 2.2 s.
- Measured: the slow query log has a botcake_psids GROUP BY query using LOWER and TRIM, about 2.65 million rows examined, 12-54 s, at the times of slow loads. No EXPLAIN was run on live and its indexes weren't checked, so the link to these loads is likely, not proven. How much of each load it takes isn't proven either.
- Read in the code: this matches the uncached customer count in PageSettingsGrid::info(), which build() runs inside the page request. changes() also calls info() when a page has had a recent sync, and BotcakeSyncAll::plannedPages() uses build().
- The page is opened only about 6 times a day, so a plain 10-minute cache would nearly always be expired. A cache alone, where someone still waits for it to fill, is not the fix.

Stories
S-341.1 Opening the page, also with empty caches, doesn't run the botcake_psids count. Every row, cell, sort order, Ready state, last sync, next sync and the order counts are the same as before.
S-341.2 Customer counts load in a separate request after the page is drawn. Until then they show a clear "loading" state, never a false 0. A failed or timed-out load shows "unavailable" and a Retry. The rest of the page keeps working: edits, filters, sort, polling and the order in which rows are drawn.
S-341.3 The final counts match the current info() logic exactly: page id first, then name, rows left out when another page owns the id, trimming and case, unknown page ids, pages added while the request runs, and older databases with no page_id column.
S-341.4 Several people opening the page at once don't start the count several times. Reusing a recent result (up to 10 minutes old) is fine for this display. A lock or cache failure must not break the page, and a failed count is never stored as zeros. No one waits on a lock inside the first page request.
S-341.5 The new request has the same access rules as the page (auth, allowed_ip, checkAccess) and returns only page keys and counts. No settings, tokens or customer data.
S-341.6 A late answer never overwrites newer information or a row added since, and never resets an open editor, the focus, typing, the scroll position or the filters. Polling also never waits for the count: the sync details still update, and a poll without counts never replaces a known count with 0 or a blank.
S-341.7 Sync all plans the same pages in the same order as before, without running the customer count if it doesn't need it.

Decisions: no migration, index, new table, scheduled job, server setting or package. Don't reduce the 4.7 MB HTML; only measure and report what makes it large. Keep the settings save and write code as it is. The screen's layout stays the same apart from the loading and unavailable states.
Trusted: signed-in staff with page access, for viewing the counts. Untrusted: request input and page names (escape them, and don't accept a page list from the browser unless it's really needed). Risk: medium, because staff edit live settings on this page.

Done when: tests first fail on the base and then pass; comparison tests hold the old logic as the standard for S-341.1, S-341.3 and S-341.7; query tests prove the count doesn't run on open, on polls or in Sync all planning; access, simultaneous-request, failure, late-answer and polling tests pass. All related page-settings, Botcake sync and Chatblast tests show no new failures compared with the base (run the failing ones on the base too). Run the real page script in the test style the repo already uses, plus a browser check if one can run locally without live services. Also measure base and head, taking turns, on a throwaway local MySQL with about 2.65 million made-up botcake_psids rows, if a local MySQL is already installed and free disk space is enough. Use a private data folder and port, never an existing database, and stop and remove only what you created. Report the average first, then the max and counts over 10/30/60 s, never the median. If you can't measure this, say so. Also list every other query that's still slow on the page's first load, with its time.

Out of scope: speeding up the count query itself, other pages, the 4.7 MB, and releasing.
