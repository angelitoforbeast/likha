# Result: spec 336 pages list timer

**Status:** in progress
**Date:** 2026-11-30
**Branch:** `feat/336-pages-list-timer` (cut from 2d2a3531)

## Plan

What the code says first:
- **One method, measured in place.** `data()` becomes one line that runs the old body (now `listData()`) inside the timer. The body keeps its order and indentation, so the difference stays short. `step('name')` ends one step and starts the next; `time('name', fn () => ...)` measures a part inside another step and then goes back to it. Every moment belongs to one step only, so nothing is counted twice.
- **JSON without encoding it twice.** `JsonResponse` encodes once, in its constructor. The array is built first and then passed to `response()->json()`, so the `json` step is that one encoding.
- **Removing only our own listeners.** Laravel's `forget()` removes every listener of an event. The timer reads the raw listeners, removes the event, and puts the others back in the same order. If it cannot read them, it adds none and measures nothing, because a line with 0 queries would mislead.
- **`Cache::many`.** Laravel sends `RetrievingManyKeys` and then a hit or a miss for each key. Only hits, misses and `KeyWritten` are counted, and only for the default store. A store that reads through another store sends the events of both, and the inner ones are not counted. `add()` on Redis and the database, `increment()`, and locks send no event, so they cannot be counted.
- **Exception class.** The class name of an anonymous class holds a file path, so it is cut at `@`.
- **Steps added to the list:** `access` (its query must not look unexplained) and `lists` (the flow names, gateway, bot and AI values that are read after the rows).

Build:
1. Red tests first, one per case, with a fake clock bound in the container.
2. `App\Services\Chatbot\PagesListTimer`: the steps, the per-page numbers, the listeners, the cache families in one constant, and one log line. Each of its own calls catches its own failure and stops measuring. The work's own exceptions are never caught, except to be thrown again unchanged.
3. The markers in `ChatbotController`.
4. Compare the answer byte for byte with a copy of the old body kept in the tests.
5. The related tests, compared with the base.
6. S-336.4 on a throwaway MySQL (own port, own folder), one run at a time, then delete it.

## What shipped

## Evidence per done-when item

## Story changes

## Rulings

## Merge danger
