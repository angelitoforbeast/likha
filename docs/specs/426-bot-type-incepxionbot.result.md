# 426 result: Bot type reads Botcake or IncepxionBot

Branch `fix/426-bot-type-incepxionbot` on `2df5cfef`. Site only: the bot needs no change (see S-426.3).

## What the column and filter show now
- **Bot type column** (list, phone cards and the editor header): `IncepxionBot` for every page whose provider is the
  gateway, whichever gateway carries it (forbeast or incepxionbot); `Botcake` for Botcake pages. "Forbeast" no longer
  appears there.
- **Bot type filter**: always exactly two choices, `Botcake` and `IncepxionBot` (even when no listed page uses one).
  Picking IncepxionBot lists the pages on either gateway. An address saved before 426 with `f_type=Forbeast` or
  `f_type=Incepxionbot` reads as IncepxionBot (the chip and the answer's `filters` say IncepxionBot).

## Decision (S-426.4): display only
Bot type has its own label map, `PageSettingsScreen::BOT_TYPES` (provider => label), used by `botType()`, the list rows,
the editor row and the filter's choices. Nothing shared was renamed:
- `Gateways::LABELS` (Forbeast / Incepxionbot) and `ChatbotConnections::BOTS` (Botcake, Forbeast) are unchanged, so
  BotHealth, ResponseSpeed, MetaReplySpeed, health.blade.php and the Connected filter compare exactly as before.
- `replies_via` (the bulk bar's "Replies via", the editor's Replies via card) still names the gateway that answers
  (Forbeast / Incepxionbot / Botcake); the bulk bar's choice "Forbeast gateway" is unchanged (out of scope: other text).
- Stored settings (`chatbot.provider`, `chatbot.gateway`), routing and the "via" values are untouched.

## S-426.1 "a page on both shows both"
A page has one provider (`chatbot.provider` = botcake or gateway): Bot type is what answers for the page (spec 421b),
so no page can be answered by both and the column shows one value. Being *connected* to both (tokens on Botcake and a
gateway) is the editor's Connections / the Connected filter, which this spec does not change. If the owner wants Bot
type to list connections instead, that is a new decision (it needs a token read per listed page).

## S-426.3 bot (incepxionbot.com)
No bot change: the bot's Page settings (`forbeast-rel2` at `5df8bd8f`) passes every list/row call through to this
site's API (`App\Http\Controllers\Chatbot\PageSettingsController::api`, "The bot stores no page data"), and its copied
screens (`resources/js/site-screens/page-settings/chatbot-pages-list.js`, `chatbot-page-editor.js`) print
`bot_type` and `facets.type` from that answer; neither file contains "Forbeast" or "Incepxionbot". So the bot shows
IncepxionBot / Botcake once this site release is live.

## Files
- `app/Services/Chatbot/PageSettingsScreen.php`: `BOT_TYPES`, `OLD_BOT_TYPES`, `botType()`; list row, editor row,
  `facets()['type']`, `filterParams()` (old filter values).
- `tests/Feature/Chatblast/PageSettings426Test.php` (new, 4 tests).
- `tests/Feature/Chatblast/PageSettings421bTest.php`: labels updated to IncepxionBot; adds that Replies via still says
  Forbeast.

No migration, no env change.

## Tests
- `PageSettings426Test` + `PageSettings421bTest`: 9 tests, 76 assertions, OK. Against the base code (fix stashed) 3 of
  the 4 new tests fail (S-426.1, both S-426.2); S-426.4 passes at base and after (it guards the unchanged values).
- Tests load this worktree's code: `vendor/` is a real copy (not a junction); `ReflectionClass(PageSettingsScreen)`
  resolves to `C:\mira\mira\projects\likha-wt426\app\Services\Chatbot\PageSettingsScreen.php`.
- Full suite (`C:\tools\likha-prun.sh`, 12 jobs) on `af5c26e5`: 443 units, 11,657 tests, 9 units non-zero. Failing:
  the known base set (CopyValuesServer S_343_3, CopyValuesScreen S_343_4, ChatbotDataSpeed S_207_9,
  ItemTableFitScript, ExampleTest, Read395Pin x2) plus MarketingSummaryPerf S_395_1/S_395_3 and AstraReplayCommand
  S_31_3, which also fail in the earlier full run of the 425 merge (`2df5cfef`). Two more failed only under load and
  pass alone: ChatbotTestTab S_091_1 (OK, 1 test) and PageSettings4214Script (OK, 4 tests). No new failures.
