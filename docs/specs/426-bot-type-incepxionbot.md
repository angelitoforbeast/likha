# 426: Bot type reads Botcake or IncepxionBot

## Why
On Page settings (/chatbot/pages) the new "Bot type" column and its filter show "Botcake" and "Forbeast". The owner's bot is IncepxionBot; "Forbeast" must not appear there. The choices must be exactly Botcake and IncepxionBot.

## Stories
- S-426.1 Page settings list: the Bot type column shows "IncepxionBot" for every page connected to our bot, whichever gateway it uses (forbeast or incepxionbot), and "Botcake" for Botcake pages; a page on both shows both.
- S-426.2 The Bot type filter offers exactly two choices, "Botcake" and "IncepxionBot"; picking IncepxionBot lists every page on either gateway.
- S-426.3 Same on the bot's Page settings list (incepxionbot.com).
- S-426.4 Nothing else changes: internal values (forbeast / incepxionbot gateway keys, stored settings, the "via" values in logs), routing of replies, Health/Speed/Live/Replies/Results pages behave as today. If a shared constant (ChatbotConnections::BOTS, Gateways::LABELS) is compared as a string elsewhere (BotHealth, ResponseSpeed, MetaReplySpeed, health.blade.php), change only the Page settings display, or update every comparison consistently with tests — your call, explain it in the result.

## Done when
- Tests for S-426.1–426.4 pass; the full suite adds no new failures versus 2df5cfef (known failing at base: CopyValuesServer S_343_3, CopyValuesScreen S_343_4, ChatbotDataSpeed S_207_9, ItemTableFitScript, ExampleTest, Read395Pin; some others fail only under load and pass alone — rerun alone to confirm).
- No migration, no env change.
- Result file docs/specs/426-bot-type-incepxionbot.result.md (and the bot's if changed): files changed, tests, suite counts, and a screenshot-free description of what the column and filter now show.

## Out of scope
Renaming "Forbeast" on other pages, moving pages between gateways, domains or servers.
