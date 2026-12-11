<?php

namespace Tests\Feature\Company;

use App\Support\Company;
use Illuminate\Support\Facades\DB;

/**
 * Spec 368c D6: a company other than the server's default is served only when its `company.<slug>.active` row says so.
 * The test helpers that tag a page or user with a company activate it first, as the owner would before the tag.
 */
final class ActiveCompanies
{
    public static function activate(string ...$companies): void
    {
        foreach ($companies as $co) {
            $co = mb_strtolower(trim($co));
            if ($co === '' || $co === Company::default() || !Company::valid($co)) continue;
            DB::table('app_settings')->updateOrInsert(['key' => Company::activeKey($co)], ['value' => '1']);
        }
        Company::flush();
    }

    /** Back to one active company (the server's default): every other company's active row removed. */
    public static function onlyDefault(): void
    {
        DB::table('app_settings')->where('key', 'like', 'company.%.' . Company::ACTIVE)->delete();
        Company::flush();
    }
}
