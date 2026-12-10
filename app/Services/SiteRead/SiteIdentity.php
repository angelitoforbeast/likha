<?php

namespace App\Services\SiteRead;

/**
 * Spec 357: which site this install is, for the read API's envelope and nonce keys. Taken only from the app's own
 * APP_URL, never from the request. An exact host list (the companies' url rows), because a guess from part of the host
 * would let a misconfigured install answer as the wrong site; an unknown host answers nothing (503).
 */
final class SiteIdentity
{
    /**
     * The company whose `url` row (spec 368-1, app_settings company.<slug>.url) has the host of APP_URL exactly (with or
     * without `www.`), or null when the host is no company's site.
     */
    public static function current(): ?string
    {
        return \App\Support\Company::ofOwnUrl();
    }
}
