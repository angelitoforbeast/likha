# 360: Signed site read takes a Page list, and a page-scoped mode for any gateway user

Pair: Forbeast spec 077 sends the list. Base: c0ea78b0 (Likha live). Incepxion live is `origin/release/incx-b28` (6a1141a0). Spec 357 (`docs/specs/357-site-read-api.md`, `docs/plans/357-site-read-api.md` and its result) is the API this changes. Its rules stand unless this spec changes them.

## Goal

Today the read API serves whole-site data to the exact accounts in `app_settings.site_read.actors`. Two changes:

- Add an optional, signed `pages` filter, so Replies and Results return only the listed Facebook Pages.
- Add a page-scoped mode. In it, any user of a named gateway may read, but only with a `pages` list.

Forbeast decides which Pages each person may see. This site makes sure a scoped request never gets data outside its list.

## Decisions (don't reopen unless one can't work)

| # | Decision |
|---|---|
| 1 | No new table or setting row. The existing `site_read.actors` row gains one more part form, `<gateway>:*`, which means "any actor of this gateway, page-scoped". Exact `gateway:id` pairs keep today's behaviour. A row with only exact pairs behaves exactly as today. |
| 2 | An actor allowed only through `*` must send `pages`. Without it, the request gets 422 `filters`. An exact pair may send `pages` or not. |
| 3 | A scoped request never gets site-wide numbers. If a section can't be computed per Page, return an error for that request; never return the unfiltered value. |
| 4 | Pages in the list that this site doesn't have are ignored. Their existence is never revealed. |
| 5 | Nav takes no `pages`; it gets 422 if sent. |

## Stories and cases (the done-when)

**P1. Replies scoped.**
- With `pages=A,B`, only rows of Pages A and B appear.
- Paging with the cursor keeps the same filter. A cursor from a different page list is refused.
- The `status` filter combines with it.
- An empty or malformed list gets 422.
- Any of these gets 422: an id with a leading zero, an id that isn't digits, an id over 20 digits, a duplicate, an unsorted list, or more than MAX ids.

**P1. Results scoped.**
- The totals and every section (funnel, via, page, message, step, ad, version) come only from the listed Pages.
- A test proves this: two Pages with known data, ask for one, and none of the other's numbers appear.
- The 202 `building`/`try_later` behaviour still works per filter set.

**P1. Page-scoped mode.**
- With `forbeast:*` in the row, a signed request from any valid actor works only with `pages`.
- With the row containing only `forbeast:28`, actor 29 gets 403 `actor`, as today.
- A malformed part still refuses everything.
- No row means off (404).

**P1. Unchanged.**
- Every existing 357 test still passes.
- Signing, nonce, skew, body and method rules are unchanged.

**P2. Logging.** Refusal warnings log the page count, never the list.

## Design notes for the plan

1. **Replies.**
   - Confirm what `chatbot_replies.page_id` holds: the Facebook `meta_page_id`, or an internal id. If internal, map the list through the pages table.
   - Add `page_id IN (...)` inside the existing day id-range query.
   - Show the index use on a local database with realistic volume, and say what happens to the `too_slow` path.
   - Bind the cursor to a hash of the page list.
2. **Results.** This is the hard part.
   - `ResultsRead` reads a cached report built elsewhere. It allows one want per filter set per 60 s and at most 5 new filter sets per rolling hour.
   - Find whether the existing report builder can filter by Page. If it can, the filter set gains a page-list hash. Then propose a cap that works for many viewers without letting them build reports without limit; show the worst-case builder load.
   - If the builder can't filter by Page at a bounded cost, say so in the plan and propose options. Never fall back to site-wide numbers.
3. **MAX ids and request size.**
   - The list rides in the GET query string. With ~17 characters per id plus `%2C`, the request line grows fast.
   - From the repo and any server config you can read locally, find the request-line and header limits on the path (nginx `large_client_header_buffers`, PHP-FPM), and set MAX so the largest request fits with margin. Aim for at least 300.
   - If you can't confirm the live limits, say so. I will have them checked read-only.
4. **Canonical query.**
   - The comma is sent as `%2C`. Decoding once and re-encoding under RFC 3986 gives `%2C` in the signed text.
   - Test vector, which must match spec 077's worker: root secret `test-root-secret`, method `GET`, path `/api/gateway/site/reads/replies`, raw query `pages=111%2C222&date=2026-12-01`, timestamp `1764547200`, nonce `00112233445566778899aabbccddeeff`, actor `42`, empty body.
   - Compute the canonical query, K, the signed text and the signature in two independent ways, and put the hex in the plan.
   - The literal-comma form `pages=111,222` must canonicalise the same way. Confirm that, or refuse it, and say which.
5. **Incepxion.**
   - Diff the files you touch between c0ea78b0 and `origin/release/incx-b28`. List any difference that changes how the patch must apply there.
   - Incepxion has its own nav and roles; don't assume they are the same.
   - Release is later and separate.

## Threat model and risk

**Untrusted:** every request and every header. Also any gateway actor id in page-scoped mode: it is trusted only as far as the gateway signature.

**Trusted:** the gateway's signature, which proves the request came from Forbeast. It does not prove the person may see a given Page; Forbeast decides that.

**Risk: high.** This is customer message text. A filter bug returns other Pages' customers.

## Done when

- Every case above has a test that passes.
- The full suite adds no new failures compared to c0ea78b0 (record the base numbers first).
- The vector hex is in the plan.
- The result lists:
  - changed files;
  - tests;
  - the Replies index evidence;
  - the Results approach and cap;
  - MAX and its basis;
  - the Incepxion differences.

## Out of scope

- Login with Likha.
- Nav or role changes.
- Any production change or turn-on.
- Push and deploy.
- New tables or setting rows.

## Budget

- Medium-to-large job.
- Plan, then stop.
- 2 attempts per failing step, then stop and report.
