<?php

namespace App\Services\Jnt;

use App\Support\Company;

/**
 * Spec 368c (#19): whether a J&T row's sender belongs to a company, for the writers of the uploaded parcels (v1
 * persistChunk, the v2 merges into from_jnts_2). Same rule as the FromJnt upload of 368b: a sender is matched through
 * page_sender_mappings → page → company, lower-cased and trimmed as Company::scope compares it.
 * - The default company writes every sender except the other companies' senders (an unmapped sender included).
 * - Another company writes only its own senders.
 * With one company on the server (Company::single()) there is no filter (null) and nothing is read.
 */
final class SenderOwner
{
    /** @return \Closure(?string): bool|null null = every sender is $co's (one company) */
    public static function filter(?string $co = null): ?\Closure
    {
        if (Company::single()) return null;
        $co ??= Company::current();
        $key = fn ($s) => mb_strtolower(trim((string) $s));
        if (Company::isDefault($co)) {
            $foreign = array_flip(Company::foreignSenders($co));

            return fn ($s) => !isset($foreign[$key($s)]);
        }
        $own = array_flip(Company::senders($co));

        return fn ($s) => isset($own[$key($s)]);
    }
}
