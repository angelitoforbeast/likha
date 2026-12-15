<?php

/*
 * Spec 394: the signed write gateway (POST /api/gateway/site/writes/{action}). The write key is the bot's
 * FORBEAST_SITE_WRITES_KEY (the same value on both sides); unset = no write is accepted. The switch is the app_settings
 * row site_writes.enabled (default off). Limits: refused calls per calling address, writes per site user, a minute each.
 */
return [
    'key' => env('FORBEAST_SITE_WRITES_KEY', ''),
    'unsigned_per_minute' => (int) env('SITE_WRITES_UNSIGNED_PER_MINUTE', 60),
    'per_user_per_minute' => (int) env('SITE_WRITES_PER_USER_PER_MINUTE', 60),
];
