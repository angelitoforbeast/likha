# 331 - result

## Plan

What the code says first:
- `last_send` has one reader: `PageSettingsGrid::build()` puts it in `info.last_send`, and the settings page's script uses it in `tested()`. The browser asks that question again after a live change (Test, a save, the poll). Those answers bring cells, never a new `last_send`. Example: a page has an X for its template at page load and a real send after its setup. Test clears the X, and the page must then show Ready by that send. So the screen needs `last_send` for pages with an X too. `Chatblast::missingByPage()` reads only `tested`.
- The flow and field rows are never written with a `source`, so the script's "set by the check" is the same as the server's. A Ready page never needs `last_send` on the screen.
- On MySQL (utf8mb4_unicode_ci) `LOWER(TRIM(page_name)) = ?` also matches accents ("Nina" = "Niña"). `DISTINCT page_name` returns only one of the spellings the collation calls equal. Filtering that list in PHP alone could lose a real send that counts today and block a Ready page. So the page key itself, with the leading spaces seen in the list, also goes into the IN list, and the collation does the matching as before.

Build:
1. Red tests in `ChatblastReadyReadTest`, one or more per case, with the old logic in `Support/BaseChatblastReady.php`. The mixed data runs twice: on plain SQLite, and with a collation on `page_name` that acts like production's.
2. `ChatblastReady::fresh()`: the answer without the send first. Only on NOT_TESTED with a setup change: one DISTINCT read of `page_name`, then one EXISTS on `page_name IN (...)` with `queued_at >=` the change.
3. `ChatblastReady::states(bool $screen = false)`: the same rule. One DISTINCT read and one grouped read for the pages that need it. `$screen` (used only by `PageSettingsGrid`) also includes pages blocked by another reason.
4. Related tests, stories, result, push.

## What shipped

Commits: c28aabc4 (spec, template), 5572724f (plan), 15a839a1 (red tests, the old logic), 77b1263d (the code), then this result and the stories.

- **`ChatblastReady::fresh()`** (behind `reason()` and `tested()`): works out the answer without the last send. Only when that is NOT_TESTED and there is a setup change does it read `botcake_messages`: one DISTINCT read of `page_name`, then one EXISTS. The 60 s cache, its key and everything that clears it are unchanged.
- **`ChatblastReady::states(bool $screen = false)`**: the same rule. One DISTINCT read and one grouped read for all the pages that need it, or none. `last_send` is null for the other pages.
- **`spellings()`**: the IN list. It has each stored spelling with the page's key (for `fresh()`: spaces cut at both ends and lower case; for `states()`: `pageKey()`), and the key itself with every number of leading spaces found in the stored names (normally none). On MySQL the collation then matches the spellings DISTINCT merged. The bindings are always text.
- **`PageSettingsGrid::build()`** calls `states(true)`, which also finds the last send of pages blocked by another reason. This is the only other app file changed (see the readers below).

## Evidence per done-when item

**1. Every case has a passing test.** `ChatblastReadyReadTest`: 24 tests, 2212 assertions, all pass.

On the old code (15a839a1) 12 of the 24 were red and 12 were green:
- Red because the old code read when it didn't need to, or had another query: 1.1, 1.2 (one lookup and one read), 1.3 (both tests), 1.5 (both tests), 1.6 (digits as text), 2.1 and 2.2. 2.1 was red only for the form of the query: the old code was cached for 60 s too.
- Red for `last_send` only: 1.7 (both data sets). The old code returns it for every page. Their answers were already the same.
- Red for a reason that is not a production bug: 1.6 on the collation like production's. SQLite does not carry a column's collation through `LOWER(TRIM())`, MySQL does. The test's copy of the old logic names the collation, so it is the measure there.
- Green (they protect today's behaviour): 1.2 (no stored message), 1.4, and the 10 spellings of 1.6.

Check that the collation test can fail: with the key left out of the IN list (only the DISTINCT spellings), `test_S_331_1_6_on_the_production_collation_*` fails ("Page not ready: needs a test send" instead of Ready). The change was undone.

**2. Related tests.**

| Run | Result |
|---|---|
| `tests/Feature/Chatblast` (includes the 24 new tests) | 2494 tests, 83694 assertions, 0 failures, 0 errors, 2 skipped (older tests that need a Redis or a MySQL server: `QueueRedisHorizonTest` S-088.4 with redis, `SequenceReRunTest` 14), on 77b1263d |
| `tests/Feature/PageSettings` | 164 tests, 1294 assertions, pass |
| `BotcakePsidPageIdTest`, `BotcakeWindowReadTest`, `EncodeOrderNodeTest`, `TelesmsPageTest`, `AnalystRtsTest` (the other files that use the settings screen) | 27 + 21 + 26 + 5 + 8 = 87 tests, pass |

The full suite was not run (working rules).

**3. SQL, index, readers.** MySQL form (backticks), placeholders only. The text was captured from the query log on SQLite.

`reason()`, only when a real send decides:
```sql
select distinct `page_name` from `botcake_messages`
select exists(select * from `botcake_messages` where `page_name` in (?, ...) and `status` = ? and `is_test` = ? and `kind` <> ? and `queued_at` is not null and `queued_at` >= ?) as `exists`
```
`queued_at >= ?` is left out when the newest setup row has no `created_at` (an empty time). Any real send is proof then, as before. MySQL can refuse a comparison with an empty time.

`states()`, only when at least one page needs it:
```sql
select distinct `page_name` from `botcake_messages`
select page_name, MAX(queued_at) AS last from `botcake_messages` where `page_name` in (?, ...) and `status` = ? and `is_test` = ? and `kind` <> ? and `queued_at` is not null group by `page_name`
```

Intended indexes (both reads need no new one):
- DISTINCT: any index that starts with `page_name`, read from the index only (a loose index scan is expected).
- EXISTS and the grouped read: `botcake_messages_page_name_status_sent_at_index` (`page_name`, `status`, `sent_at`). `botcake_messages_page_name_status_updated_at_index` has the same first two columns. `is_test`, `kind` and `queued_at` are not in them, so MySQL reads the rows of the page that were sent. For a page with many old sends and no proof, the EXISTS reads all of that page's sent rows, at most once every 60 s per page.
- On SQLite the test checks the plan: `page_name=? AND status=?`. **Not checked on MySQL or on production-size data.** The reviewer checks the MySQL plans before any release, with a busy page that has no proof, and the IN list of all the pages for `states()` and `states(true)`.

Every reader of `last_send`:
| Reader | Uses it for a page that doesn't need the read? |
|---|---|
| `ChatblastReady::blocker()` | No. The answer is worked out first without it |
| `PageSettingsGrid::build()`, as `info.last_send` | It only passes it on |
| The page settings script, `tested()` (its only use in the browser) | **Yes**, for a page with an X. The browser works out Ready again after Test, a save or the poll. Those bring new cells, never a new `last_send`. A Ready page doesn't need it: a test at or after the change stays valid, and no code writes the flow or field row with a `source`, so "set by the check" is the same in the browser and on the server |

`Chatblast::missingByPage()` (the build) reads only `tested`. No other code reads `states()`.

**4. Stories and files.** `qa/stories.md` has the S-331 stories. `git diff 30efeeca --stat`:
```
 app/Services/ChatblastReady.php                    | 103 +++--
 app/Services/PageSettingsGrid.php                  |   3 +-
 docs/specs/331-chatblast-ready-check.md            |  50 +++
 docs/specs/331-chatblast-ready-check.result.md     | 157 +++++++
 qa/stories.md                                      |  19 +
 tests/Feature/Chatblast/ChatblastReadyReadTest.php | 472 +++++++++++++++++++++
 .../Chatblast/Support/BaseChatblastReady.php       | 135 ++++++
 7 files changed, 914 insertions(+), 25 deletions(-)
```
No migration and no unrelated file.

**5. Pushed.** Branch `fix/331-chatblast-ready-check`. The code is 77b1263d; the final commit (this result and the stories) is in the report. The read-only check is under Merge danger.

## Story changes

Added S-331.1.1 to 1.7 and S-331.2.1 to 2.2. 1.3 also has the settings screen, 1.5 a setup with no time, and 1.6 the accents and the digits name. No earlier story changed.

## Rulings

1. **The settings screen keeps `last_send` for pages with an X** (`states(true)`). Without it, a page whose X is cleared by Test could say "Needs a test send" until a reload, while the server says Ready. The build uses `states()`, so it doesn't read the sent rows of those pages.
2. **The key is in the IN list, not only the DISTINCT spellings.** On MySQL DISTINCT returns one spelling of each group that is equal in the collation. A filter in PHP alone could lose a send that counts today. Adding the key with stored leading spaces gives the same match as `LOWER(TRIM(page_name)) = ?` for the spellings tested.
3. **`reason()` and `states()` treat these spellings differently, as before:**
   - Repeated spaces inside the name, or a tab at the end: they count in `states()`, not in `reason()`.
   - Another accent ("Niña Shop" for "Nina Shop"): on MySQL it counts in `reason()` (collation), not in `states()` (page key), when it is the only spelling.
   - A page with an X but no setup row: `states()` gives the X, `reason()` gives NOT_TESTED.
4. **Where "exactly the same" can't be proven:**
   - When spellings with different accents were both sent, MySQL's GROUP BY chooses which one `states()` sees. The old code had the same free choice, and a new plan may choose another one.
   - `states()` can miss a spelling that has both irregular inner spaces and another accent, if DISTINCT hides it behind an equal one. `Chatblast::build()` saves names with single spaces, so only older or hand-made rows could have this.
   - Characters the collation ignores (such as a zero-width space) before a leading space could match one more row than before. Not tested.
5. **Plain SQLite only:** its `LOWER()` changes A to Z only, so the old `reason()` missed "NIÑA" for "niña" there. The new code lowers it in PHP and counts it, as MySQL already did.
6. `ChatblastSetupCheck::storedNames()` (the delivered check) filters a DISTINCT list in PHP only, so it has the weakness in ruling 2. Not changed (outside this spec).

## Merge danger

- **Risk:** medium. The check decides whether a message may be sent. If it wrongly finds no send, the page's messages become `no_config`, "needs a test send". If it wrongly finds one, the page may send.
- **On release:** no migration, setting or data change. The cache key and value have the same form, so old cached answers stay valid for at most 60 s. Queued jobs have the same payload. Workers that are already running keep the old code until they restart.
- **Revert:** `git revert 77b1263d`, then restart the workers. There is no data to repair and the cache needs no clearing. The slow read comes back. To keep the suite green, also remove `ChatblastReadyReadTest` and `Support/BaseChatblastReady` (15a839a1), or revert both commits, newest first.
- **Files in the Incepxion cherry-pick:** `app/Services/ChatblastReady.php`, `app/Services/PageSettingsGrid.php`, `tests/Feature/Chatblast/ChatblastReadyReadTest.php`, `tests/Feature/Chatblast/Support/BaseChatblastReady.php` (15a839a1 and 77b1263d). The docs and `qa/stories.md` are in their own commits; `qa/stories.md` may conflict at its end. `BaseChatblastReady` is a copy of this site's old code: if the other site's `ChatblastReady` was different, compare the two first.
- **Read-only check after release, all pages at once.** Run the script below in `php artisan tinker`, on each site, at a quiet time.
  - It reads the messages with the old grouped query **once**, works out the old answer of every page from that result, and compares it with the new `fresh()` and `states()`. The new code makes its own short reads, at most two per page that needs them. It doesn't use or fill the Ready cache and writes nothing.
  - Expected: `"different":[]`. Any entry is `[page, reason or states, old, new]`. Run it again before judging one: a send or a setup change between the reads can make a difference. For accents, see rulings 3 and 4.
  - The one big read stops after 15 s on MySQL (`MAX_EXECUTION_TIME`). If it stops, there is no result: don't raise the limit on a busy server; run it on a copy of the database. The limit doesn't cover the new short reads, so check their plans first.
  - Tried on SQLite with made-up data: no difference on 4 pages (also with repeated spaces), no write, and one old grouped read. With `fresh()` made wrong on purpose, it listed the three pages that should have been Ready. Not run on MySQL.

```php
$ready = app(App\Services\ChatblastReady::class);
$settings = app(App\Services\PageSettings::class);
$call = fn (string $m, ...$a) => (new ReflectionMethod($ready, $m))->invoke($ready, ...$a);
$keys = [...$ready::CONFIG, 'test_ok', ...$ready::CHECK_KEYS];
// The one read of the messages: the old grouped read, joined to the page settings with the old comparison.
$sent = DB::table('botcake_messages')->where('status', 'sent')->where('is_test', false)->where('kind', '<>', App\Services\Broadcast::KIND)
    ->whereNotNull('queued_at')->groupBy('page_name')->selectRaw('page_name, MAX(queued_at) AS last');
$pages = DB::table('page_settings')->where('active', true)->where('provider', 'botcake')->whereIn('key', $keys)->select('page_name AS page');
$rows = DB::query()->fromSub($sent, 'g')->leftJoinSub($pages, 's', fn ($j) => $j->whereRaw('LOWER(TRIM(s.page)) = LOWER(TRIM(g.page_name))'))
    ->selectRaw('/*+ MAX_EXECUTION_TIME(15000) */ g.page_name, g.last, s.page')->get();
$byReason = $byState = [];
foreach ($rows as $r) {
    $p = $settings->pageKey($r->page_name);
    $byState[$p] = max($byState[$p] ?? '', $r->last);
    if ($r->page === null) continue;
    $k = $settings->pageKey($r->page);
    $byReason[$k] = max($byReason[$k] ?? '', $r->last);
}
$n = 0;
$bad = [];
foreach ($ready->states() as $pk => $now) {
    $n++;
    $s = $call('blank');
    foreach ($settings->pageQuery((string) $pk)->where('active', true)->where('provider', 'botcake')->whereIn('key', $keys)->orderBy('id')->get() as $row) {
        $args = [&$s, $row];
        (new ReflectionMethod($ready, 'add'))->invokeArgs(null, $args);
    }
    $old = fn ($last) => $call('blocker', ['last_send' => $last] + $s);
    $oldReason = $s['changed'] === null ? $ready::NOT_TESTED : $old($byReason[$pk] ?? null);
    $newReason = $call('fresh', (string) $pk);
    if ($oldReason !== $newReason) $bad[] = [$pk, 'reason', $oldReason, $newReason];
    if ($old($byState[$pk] ?? null) !== $now['blocker']) $bad[] = [$pk, 'states', $old($byState[$pk] ?? null), $now['blocker']];
}
echo json_encode(['pages' => $n, 'different' => $bad], JSON_UNESCAPED_UNICODE), PHP_EOL;
```
