SPEC 345: text from orders and settings can't run as code on the CPP page

Goal: on /ads_manager/cpp, names and other text from data are always shown as plain text, never as HTML or script.

Why: the item filter's populateItemDropdown() puts item names into the page as raw HTML. In a browser test with a made-up item name, code in the name ran when the page opened. From reading the code, page names, the main items in page rows and TOTAL, the item in the table title, and the items and CODs in the one-page view also aren't escaped. Whether someone outside the company can get such a name into an order hasn't been checked. Nothing shows that this has happened.

Stories
S-345.1 Every place in the CPP view that puts data into the page is listed: item names, page names, CODs, labels, titles, dates, attributes, chart labels and tooltips, error and status text, and data placed inside the script by the server. Each is either shown safely for the place where it's used (text, attribute, script data or URL), or shown to be unable to carry outside text, with the reason.
S-345.2 Choosing an item or page in the filters still uses the exact original value, including &, quotes, <, >, accents, emoji and spaces. Search, selection, the multiple-page choice, the address, date changes and the filter results work as they do today.
S-345.3 With ordinary text, the screen shows the same thing as today. The same goes for every number, sort order, the charts, both Copy buttons, the snapshot, the ad group rows and "Show other items". Copied text has the original names, not &amp; or &lt;.
S-345.4 Data placed inside the script can't end the script early (for example </script>, <!-- or Unicode line separators) and reads back exactly the same.

Decisions: only resources/views/ads_manager/cpp.blade.php changes in the product, along with its tests and docs. If a public/js file this page uses has the same problem, report it and stop for that part. No data clean-up, no blocking of names when orders are saved, and no content security policy, package, route or table change. Risk: medium (a security fix on a page staff use every day).
Trusted: the page's own code. Untrusted: all text from orders, pages, ad groups, ad data, settings and the address.

Done when: tests that run the real page script fail on the base and pass after, for each unsafe place, with item, page, ad group, COD and address values that contain tags, event attributes, quotes, & and </script>; tests show S-345.2 and S-345.3 with ordinary and special text; undoing each fix on purpose makes a test fail (restore the code each time); and all of tests/Feature/CPP shows no new failures compared with the base. If a browser is already installed and no live service or library download is needed, check with made-up data that nothing runs when the page opens, when the filters open and are used, and when the table is drawn or copied. Otherwise, say it wasn't checked.
Out of scope: the CPP timeline and other pages (report the same kind of problem if you come across it, but don't search the whole app), how item names get into orders, and releasing.
