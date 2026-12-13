<?php

use App\Services\OrderEncode\OrderChannels;
use App\Support\Company;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 368d, decision D11: `ff` and `manual` order names are channels like `4ro`, `tele`, `tcp`, `rid` (data, not code).
 * The server's own company's list (`company.<slug>.orders.channel_prefixes`, 368c-6) gets them when they are missing:
 * appended to the list as it is (an owner's edit of the other prefixes is kept), or, with no row yet, the 368c-6 seed
 * plus these two. Rerun-safe: a prefix already in the list is not added again. down() leaves the row (it may hold the
 * owner's edits).
 */
return new class extends Migration
{
    public const ADD = ['ff', 'manual'];

    public function up(): void
    {
        if (!Schema::hasTable('app_settings')) return;
        $key = OrderChannels::settingKey(Company::default());
        $row = DB::table('app_settings')->where('key', $key)->first(['value']);
        $list = $row === null ? OrderChannels::SEED : (string) $row->value;
        $have = array_filter(array_map(fn ($p) => Company::pageKey($p), explode(',', $list)), fn ($p) => $p !== '');
        $missing = array_values(array_diff(self::ADD, $have));
        if ($row !== null && $missing === []) return;
        $value = implode(',', array_merge($have, $missing));
        if ($row === null) {
            DB::table('app_settings')->insert(['key' => $key, 'value' => $value, 'created_at' => now(), 'updated_at' => now()]);
        } else {
            DB::table('app_settings')->where('key', $key)->update(['value' => $value, 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
    }
};
