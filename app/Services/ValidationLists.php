<?php

namespace App\Services;

use App\Models\AddressKeywordBlacklist;
use App\Models\FbnameBlacklist;
use App\Models\KeywordBlacklist;
use App\Models\PhoneWhitelist;
use App\Support\Company;

/**
 * The phone whitelist and the three blacklists of one company (host_scope = likha / incepxion), lower-cased and trimmed,
 * read once per company per instance. Spec 368: a row is checked with the lists of its page's company.
 */
class ValidationLists
{
    /** @var array<string, array{whitelist: array<string, int>, fbname: array, keyword: array, addrkw: array}> */
    private array $lists = [];

    /** @return array{whitelist: array<string, int>, fbname: array<int, string>, keyword: array<int, string>, addrkw: array<int, string>} */
    public function for(?string $co = null): array
    {
        $co = Company::valid($co) ? $co : Company::current();

        return $this->lists[$co] ??= [
            'whitelist' => array_flip(PhoneWhitelist::phonesFor($co)),
            'fbname' => self::lower(FbnameBlacklist::where('host_scope', $co)->pluck('fb_name')),
            'keyword' => self::lower(KeywordBlacklist::where('host_scope', $co)->pluck('keyword')),
            'addrkw' => self::lower(AddressKeywordBlacklist::where('host_scope', $co)->pluck('keyword')),
        ];
    }

    /** The lists of the page's company. */
    public function forPage(?string $page): array
    {
        return $this->for(Company::ofPage($page));
    }

    private static function lower($values): array
    {
        return $values->map(fn ($v) => mb_strtolower(trim((string) $v)))->filter(fn ($v) => $v !== '')->values()->all();
    }
}
