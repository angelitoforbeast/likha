<?php

/*
 * Spec 379: limits of the identity API per calling address (REMOTE_ADDR, the bot's server). Refused calls (no or a bad
 * signature) are capped low; signed calls high, so the bot's normal load (every person signing in goes through one
 * address) is never throttled. Each person is still limited by the per-actor, per-email and per-client_ip limits.
 */
return [
    'unsigned_per_minute' => (int) env('SITE_IDENTITY_UNSIGNED_PER_MINUTE', 300),
    'signed_per_minute' => (int) env('SITE_IDENTITY_SIGNED_PER_MINUTE', 6000),
    // Spec 425: every identity call with an actor runs as the actor's company (Company::as). Not an env setting: the
    // tests turn it off to prove it changes no answer of Likha's or Incepxion's.
    'as_actor_company' => true,
];
