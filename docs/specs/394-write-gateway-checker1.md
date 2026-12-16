# 394 / 097 Section 2: the signed site write gateway, and Checker 1 in the bot

## Scope
1. Build the shared contract's WRITE side in full: SiteWriteGuard (own key, body-hash signature, nonce, Idempotency-Key 24 h, switch `site_writes.enabled` default off, rate limit per site user), POST /api/gateway/site/writes/{action}, config/site_page_writes.php, PageWrite, running as the real site user through the same services the web controllers call; bot SitePages::write() with idempotency keys and confirm dialogs for bulk actions. Bot env for the write key: FORBEAST_SITE_WRITES_KEY (name the site env key alike); never logged.
2. Checker 1 (/encoder/checker_1, MacroOutputController index ~:1096, updateField ~:1527, bulkUpdate ~:1686, validate; MacroCheckerController; routes web.php ~914-950): read keys for the grid (paged — the read response cap is 1 MB), its filters and counts; write actions update-field, bulk-update, validate with the web controller's exact validation and side effects; optimistic concurrency: each row write carries the row's updated_at and is refused ("This row was changed by someone else — reload") if it moved. Also read keys for Encoder Checker 1 Idle Summary (/encoder/checker_1/idle-summary) and AI Checker Logs (/encoder/checker_1/ai-checker/logs). The browser-driven AI run-row loop stays on the site: the bot shows a button "Run AI check on the site" that opens the site page (sign-on link from spec 095 when present, else a plain link).
3. Bot screens: an editable grid matching the site's Checker 1 columns, inline edits saving per row, bulk update with confirm, validate; Idle Summary and AI Checker Logs screens.

## Stories (cases become tests)
- S-394.1 Write guard: good signature → action runs as the site user; bad/expired signature, replayed nonce, switch off, unknown action → refused; same Idempotency-Key twice → one effect, same answer.
- S-394.2 update-field/bulk-update/validate give the same row changes and audit as the web controller for the same input (pin tests); a role the site menu hides Checker 1 from → refused; other company's rows → refused; stale updated_at → refused with the message.
- S-394.3 Grid read pages correctly, matches the site page's rows/counts for made-up data.
- S-097.1 Linked encoder edits a cell → saved on the site; conflict message on a stale row; bulk update asks to confirm; double-click sends one write.
- S-097.2 Idle Summary and AI Checker Logs screens match the site.
- S-097.3 Site error/timeout → error state; no data kept in the bot DB (assert no new tables/rows).
