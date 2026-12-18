# 429 — Hide the six-pins note on the collapsed sidebar

## Why
When the sidebar is collapsed to its 64 px rail, every label hides, but the note "Six pins is the most. Unpin one to pin another." (resources/views/components/sidebar.blade.php:77) still shows and wraps into a tall, narrow block under the pinned icons. On the rail the pin buttons are hidden anyway, so the note has nothing to explain there; the pin button's title (sidebar.blade.php, "Six pins is the most; unpin one first") still covers the expanded sidebar.

## Story
As a staff member with six pins, the collapsed sidebar shows only the icons; the expanded sidebar still shows the note.
- 429-1: rail (html[data-nav-rail]) → the note is not displayed.
- 429-2: expanded sidebar with six pins → the note shows as today.
- 429-3: the pin error message (lk-pin-error) is unchanged in both states.

## Change
resources/views/components/layout.blade.php:191-192: add `html[data-nav-rail] .lk-pin-note` to the existing rail `display: none` rule (Alpine's x-show only removes its own inline display, so the stylesheet rule wins on the rail). Nothing else.

## Done when
- A test (following the existing sidebar/layout tests' style) asserts the rendered layout's rail rule hides `.lk-pin-note` and does not hide `.lk-pin-error`; it fails on 924815a4 and passes after.
- Existing sidebar/pin tests pass; no new failures.
- `git diff 924815a4 --stat` shows only layout.blade.php, the test, the spec and the result file.

## Out of scope
Any other sidebar, pin or text change; the bot (it has no such note).
