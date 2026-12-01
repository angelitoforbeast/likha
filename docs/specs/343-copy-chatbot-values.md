--- SPEC 343: copy a page's or ad group's values and paste them in the right columns ---
Goal: on /chatbot/pages, every page row and ad group has a Copy button. Pasting into the Edit paste box of another page or ad group puts each value in its own field, with no AI call.

The owner's decisions (don't reopen):
| Topic | Decision |
|---|---|
| Ad group copy | Only what's in that row: the group's own values. Never fill a blank with the page's value. |
| Blanks | A blank in the copy clears the target field. Always: there's no option to keep the target's value for this kind of paste. For a target ad group, clearing a field means it uses its own page's value. |
| What's copied | All of the row's content values, including item name, price, quantity and custom fields. |

Read in the code (check these before you rely on them): pages and groups share one Edit window and paste box (resources/views/chatbot/index.blade.php). Any change there starts an AI mapping call after 400 ms, even with a header (aiRow, pePaste, public/js/chatbot-paste.js). Grid Ctrl+V on page rows goes by position. Group code is in public/js/chatbot-adgroups.js and app/Services/Chatbot/AdGroups.php. Field checks for page cells, bulk saves and group saves are in app/Services/ChatbotFields.php (valueError). A page or group save is all-or-nothing, and the Edit window marks each change with "Was: ...".

Stories
S-343.1 Copy on a page row or ad group copies its saved own values, with no server call. If the row has unsaved changes on screen, it copies nothing and says to save or cancel them first. It confirms what was copied. If the clipboard is blocked, it says so plainly.
S-343.2 The copy holds exact field keys and values in one marked, versioned format. Every copyable field is included; a blank one is "". Newlines, tabs, quotes, emoji, Ñ and long text come back exactly as saved, apart from changes that already happen on save today.
S-343.3 Only the fields that can be edited in both a page's and an ad group's Edit window are copied: content, item, price, quantity and allowed custom fields. Never copied: page or group names and ids, tokens, secrets, connections, chat keys or blocks, ad, ad set and campaign IDs, flow links, provider, gateway, mode or AI settings, On/Off, statuses, hidden flags, check results, and the automatic SHOP DETAILS. Use an allowlist, never a whole row object. A value marked secret is never copied, whatever its field is called.
S-343.4 Marked text pasted into the Edit paste box is recognized before anything else runs. It never calls paste-map or any AI, and never uses header or position mapping. Each value goes only to the field with the same key. All four directions work: page or group to page or group. Fields the target doesn't have are skipped and listed, and no columns are created.
S-343.5 A blank in the copy clears the matching target field, whatever the existing "Paste blanks as empty" box says, and that box doesn't apply to this paste. Before Save, the window shows the old value of every change, the number of fields that will change and the number that will be cleared. Nothing is saved until the person presses Save. Closing or cancelling leaves everything as it was.
S-343.6 The existing check that warns when the item doesn't match also runs on this paste. Image links and all other field rules, limits and permissions are checked as they are today. The target must keep its own identity, connection, flow, ad and AI settings.
S-343.7 Broken, cut-off, too large, wrong-version or unknown marked text changes nothing and shows a clear message. It never falls back to the AI or to position mapping. Only known field keys with text values are accepted, so names such as __proto__ can't do anything. Text is always shown escaped.
S-343.8 Marked text can't be saved as a reply through any other paste spot: grid paste (it must not fill the selected cells), long-text and single-cell editors, group editors, individual Edit fields or any other editor on this page. Where it's pasted, a message says to use the Edit paste box. As a backstop, the server rejects a value that starts with the exact marker, ignoring leading spaces, when a page cell, bulk or group value is saved or restored. Ordinary text that only mentions the marker later on still saves as it does today.
S-343.9 Normal AI paste, header/position paste, grid copy and paste, saving, Undo, History, Restore and Changes work as they do today. The Copy button can be used with a keyboard and on phones, and adds no sideways scrolling.

Trusted: signed-in staff, for the values they can already edit. Untrusted: clipboard text, page and group names, custom field names and values. Risk: medium, because these values are live bot replies. No migration, table, setting, package, endpoint or AI change.

Done when: tests that run the real page scripts (in the style the repo already uses) and PHP tests fail on the base and pass after, and cover every story, all four directions, sparse ad groups, clears, Likha- or Incepxion-only custom fields, secrets, the excluded keys, every paste spot on this page (list them), and no AI or paste-map requests. All related chatbot page, paste, ad group and page-settings tests show no new failures compared with the base. Check it in a local browser at desktop and phone widths, with made-up data, if a browser is already installed and no live service is needed. Otherwise, say it wasn't checked.
Out of scope: copying between sites, pasting the marked copy into the grid, copying connections or flow, changing the AI paste, and releasing.
--- END SPEC ---
