# 400 J&T page mapping saves again

The mapping page lists every page with the company's orders, but the save refused any page whose name belongs to no company, so one such page made every save answer 404.

Fix: a page is accepted on save when it is the company's by name (today's check) OR the company has orders with that exact page name (OrderPages::scope on macro_output, where PAGE = the page, exists — one indexed lookup per such page; only for pages that fail the name check). A page that is neither (another company's page, or a name with no orders of the company) is skipped, not saved, and the rest of the form saves; the success message then says how many pages were skipped. Never save or delete another company's mapping.

Stories: S-400.1 a page whose name is of no company but whose orders are the company's: listed, and its mapping saves. S-400.2 a form that includes such a page saves all the other pages too (no 404). S-400.3 another company's page posted by hand: not saved, its existing mapping untouched, others save, message notes 1 skipped. S-400.4 one-company server: unchanged behaviour. S-400.5 an account id of another company: still refused as today.

Risk: low-medium (company boundary on a write). Way back: revert.
