# 330 - Chatblast "Needs setup": show sent, failed and the percentage of each page, and which pages need a fix now

**Project:** Likha (Laravel), chatblast. The same code will also run on Incepxion.
**Shape:** change · **Weight:** bounded · **Risk tier:** low (a read-only staff screen). The one real risk is database load: see Constraints.

## Why
The red "Needs setup" box lists pages as "Send failed · 62 unsent" with a "Fix" link. Staff can't tell which pages really have a problem:
- There is no total and no percentage.
- One label covers every error.
- A page stays listed for up to 3 days after it starts sending again, although the text says the line goes away once it does.
- "Fix" only opens the page's settings. It fixes nothing.
In one real case, 15 pages were listed as "Send failed" after an outage, but only 2 were still failing in the last 24 hours.

## Decisions already made (settled with the owner unless marked "design"; do not reopen)
| Topic | Decision |
|---|---|
| Numbers | Each page shows how many messages were sent, how many failed, and the failed percentage, for the last 3 days and the last 24 hours. The status uses the 24 hours, not the 3 days. |
| What counts (design) | The code's present definitions. Tries = sent + unknown + failed + field_mismatch, not test. Failed = failed and field_mismatch without the customers Meta can't reach (`isUnreachable()`, #551/#100). Percentage = failed / tries. The unreachable customers are in the tries, as today, and have their own count. They never make a page need a fix. Messages that were never tried (no_config, skipped, ready, queued, no_psid) are in neither number. All counts use created_at, as today. |
| Text of the numbers | `24 h: 14 of 16 failed (87.5%) · 2 sent` and `3 days: 48 of 66 failed (72.7%) · 18 sent`. When there are unreachable customers, add ` · 4 can't be reached`, and when there are unknown ones, ` · 2 not confirmed`. Show one decimal, and `0%` for zero. A percentage that is not zero never shows as 0% (use `<0.1%`), and one under 100 never rounds up to 100% (use `99.9%`). With no tries, show `no tries` instead of a percentage. |
| Statuses | In this order, the first that fits. Constants hold the limits: 5 tries, 10%. **Fix now:** an invalid token (the present rule); or at least 5 tries in the last 24 h and at least 10% failed; or at least 5 tries in the last hour and all of them failed. **Not enough data:** fewer than 5 tries in the last 24 h, and either a failure in the last 24 h or no sent message after the last failure. **Watch:** a failure in the last 24 h. **Recovered:** no failure in the last 24 h, and a message was sent after the last failure. Anything else: **Not enough data**. |
| Which pages are shown (design) | "Send failed": the pages listed today, plus any page that is Fix now and is not listed today (for example, 10% in the last 24 h but under 10% over 3 days). "Not set up": every other reason of the present list (no_config), with the count and reason as today. A page can be in both. |
| Heading (design) | The collapsed heading says what to do: `Chatblast problems: 2 pages to fix` with the red style. Use `1 page to fix` for one page. With none to fix, use `Chatblast problems: no page to fix now` with a calm style (no red). Add the other counts in smaller text, leaving out the zeros: `1 not enough data · 2 to watch · 11 recovered · 30 not set up`. Count distinct pages by the page key (`PageSettings::pageKey`), each in one Send failed status. A page that is also not set up is counted in both. The box stays closed until clicked, as today. With nothing to show, there is no box, as today. |
| Inside the box | Fix now first, then Not enough data, then Watch. Recovered and Not set up each have their own collapsed list with a count. Within a status: the highest 24 h percentage first (pages without one last), then the most 24 h failures, then the most 3-day failures, then the name. Each Send failed page has its name, a status label (words, not just a colour), both number lines, the main error and what to do, `Last failed`, and `Last sent`. |
| Times | `Last failed` = the newest updated_at of the failed rows. `Last sent` = the newest sent_at of the sent rows. Both only look at messages created in the last 3 days: when there is none, show `none in 3 days`. Times are Manila, `Y-m-d H:i`. "Sent after the last failure" compares them with the full stored time. |
| Main error | The most common error of the page's failed rows in the last 24 h, or of the 3 days when there is none in the last 24 h. On a tie, use the newest. Read it from the stored step answers and the reason. Show one fixed label and one fixed action from the table below: never the raw answer, a token, a customer name, id or message. |
| The link | The "Fix" link becomes `Open settings` and goes to the same place. Remove the sentence that says a line goes away once the page sends again. The new text under the heading: `Messages created in the last 3 days. The status uses the last 24 hours. "Open settings" only opens the page's settings; it changes nothing.` |

| Error found in the answer or reason (first match) | Label | What to do |
|---|---|---|
| The reason starts with `Token invalid` or `Stopped: token invalid` | `Token is invalid` | `Fix the token in the page's settings, then test it.` |
| `(#2022)` | `Meta blocked the page from sending (#2022)` | `Check the page in Meta Business Support. Sending again does not fix it.` |
| `pages_utility_messaging` | `The page's Facebook permission is missing (pages_utility_messaging)` | `Check the page's Facebook permissions in Botcake. It may need to be reconnected.` |
| `limit of free messages` (any case) | `Botcake's free message limit was reached` | `Check the page's Botcake plan and the messages left. Ask before paying or upgrading.` |
| `(#` plus a number not in this table | `Meta error (#<number>)` | `Open History for this page to see the error.` |
| status field_mismatch | `The message field did not save the right text` | `Check the message field in the page's settings, then test it.` |
| Anything else | `Other send error` | `Open History for this page to see the error.` |

For Recovered pages, show the label but not the action. Add `The page is sending again.`

## Threat model
Trusted: signed-in staff who can open these pages today (no new route, no new permission). Untrusted: stored Botcake answers and reasons, and page names. They are only matched against fixed patterns, and only a number of at most 6 digits is ever copied into a label. Everything shown is escaped by Blade.

## Stories (one failing test per case first, named after its case ID)
**S-330.1 Numbers**
- 1.1 happy: a page's sent, failed, unreachable, unknown and field_mismatch rows give the right 24 h and 3-day lines, percentages included.
- 1.2 edge: test rows, broadcasts, and rows that were never tried are handled as today (write down what "as today" is for broadcasts, and keep it). Name variants of one page (case and spaces) are counted together.
- 1.3 edge: rows just inside and just outside the 24 h and 3-day limits. 0 tries. The rounding cases (0, under 0.1%, 10.0% exactly, 99.96%, 100%).
- 1.4 edge: an unreachable customer is in the tries and in its own count, never in the failed count.

**S-330.2 Status**
- 2.1 happy: one page for each status, and each limit at its edge (4 and 5 tries; 9.9% and 10%).
- 2.2 edge: an invalid token is Fix now even with few tries, and 5 of 5 failed in the last hour is Fix now even when the 24 h percentage is under 10%.
- 2.3 edge: a page at 36% over 3 days with no failure in 24 h and sends after its last failure is Recovered. A page that sent once after its last failure but has 14 of 16 failed in 24 h stays Fix now.
- 2.4 edge: an old failure, then only unreachable customers or unknown results: Not enough data, never Recovered.
- 2.5 edge: a page at 10% or more in 24 h but under 10% over 3 days is shown as Fix now.
- 2.6 unchanged: which pages `list()`, `unreachable()` and needs-setup.json return, and the exact JSON shape. Only the two screens get the new data, through a new method.

**S-330.3 Error**
- 3.1 each row of the error table gives its label and action, including when the answer is a JSON string and when it is an array, and when the error is in a step other than the flow step.
- 3.2 the most common error in 24 h wins, then the 3 days, and a tie goes to the newest. A Recovered page shows its label without the action.
- 3.3 negative: an answer holding made-up customer data, a token, a URL, HTML or a very long number shows none of it on the page.

**S-330.4 Screen**
- 4.1 both screens show the box closed, with the new heading, and the red style only when at least one page needs a fix.
- 4.2 the order inside the box, the collapsed Recovered and Not set up lists, `Open settings`, the times, and the new text. The old "Fix" label and the old sentence are gone.
- 4.3 nothing to show: no box. The "can't be reached" line below the box is unchanged.
- 4.4 the box works with the keyboard (buttons or details elements with correct aria state), fits a phone screen without horizontal scrolling, and doesn't use colour alone for the status.

**S-330.5 Database load**
- 5.1 one build runs a fixed number of queries, whatever the number of pages (compare 1 and 30 pages). It adds at most 2 queries to the present count. State both counts.
- 5.2 every new or changed query on botcake_messages is limited by created_at on the plain column, with no function around a column in WHERE. Grouping may use the plain page_name; spellings are merged in PHP. The test checks the SQL.
- 5.3 a second view within the cache time runs none of these queries. When several requests find the cache empty at the same time, one builds it. The others use the last built result for up to 10 minutes. If there isn't one, they wait for a short, fixed time and then show the page without the box. Test this with a lock that is already held. A failed build never breaks the page.
- 5.4 when the cached data has the old shape (from before this change), it is never read as the new shape.

## Constraints
- **Database load comes first.** botcake_messages has about 900,000 rows on one site, and that site's database has run out of CPU. Never filter by LOWER() or TRIM() of a column, never read rows older than 3 days, never run a query per page, and never read `steps` of rows that did not fail. Read `steps` in chunks, keeping only counts and labels in memory. Prefer one grouped query with conditional sums over one query per time range.
- Keep the 60 s cache or make it longer (up to 120 s), never shorter.
- Do not change the sender, the page-ready check, History, "Retry failed", the routes or the permissions.
- No migration, no new table, no new setting, no new package. If the present indexes are not enough, say so in the result and don't add one.
- Keep the change small, with the calculation in the service (or one small class next to it) and only display code in Blade. Reuse `isUnreachable()` and the page-name merging.

## Allowed commands
vendor/bin/phpunit (targeted tests, then the full suite); php -l; git status, diff, add, commit, log, show and grep; git push -u origin feat/330-chatblast-failed-percent. Budget: medium. Make at most 2 attempts at the same failing step, then stop and report.

## Done when
1. Every case above has a passing test, and the result says which tests were red first.
2. The full suite adds no new failures against 30efeeca. State both counts and name any test that fails on both. If you did not run the base suite yourself, say so and give the evidence you have.
3. The result gives the number of queries for one build before and after, and the SQL of each new or changed query (placeholders only).
4. A rendered example for the screen check is saved as docs/specs/330-preview.html: static, made-up data only, the real partial's HTML with the styles it needs, showing every status, a Recovered page, a Not set up page and a phone-width copy. The result says whether you looked at it in a browser.
5. `git diff 30efeeca --stat` is in the result and shows no migration and no unrelated file.
6. qa/stories.md has the S-330 stories.
7. The branch is pushed, and the result gives the final commit. Merge danger covers: how to revert, what happens to the cached data on release and on revert, what staff will see change, the files the Incepxion cherry-pick touches, and a read-only check for after the release.

## Out of scope
Fixing any page, sending or retrying anything, changing which messages are sent, the slow page-ready query, page settings, indexes, alerts, other reports, and the Incepxion cherry-pick.

## Report back
Fill in the result, commit and push. Then report: the final commit, what shipped, test counts (base and branch), the query counts, rulings, story changes, merge danger, and anything not verified.
