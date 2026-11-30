<?php

namespace Tests\Feature\PageSettings;

use App\Models\PageSetting;
use App\Services\ChatblastSetupCheck;
use App\Services\PageSettings;
use Illuminate\Support\Facades\DB;

/**
 * Ang mga basa ng PageSettings bago ang spec 333 (30efeeca), kinopya: ang pamantayan ng S-333.1 at S-333.6. Walang cache at
 * walang memo rito, ang mga query lang. Sa tests lang ito ginagamit.
 */
class OldPageSettingsReads extends PageSettings
{
    public function pageQuery(string $page)
    {
        $trim = DB::getDriverName() === 'pgsql' ? 'BTRIM' : 'TRIM';

        return PageSetting::whereRaw("LOWER($trim(page_name)) = ?", [$this->pageKey($page)]);
    }

    /** @return array<string, array{0: ?string, 1: bool, 2: int}> */
    public function oldMap(string $page): array
    {
        $map = [];
        foreach ($this->pageQuery($page)->where('active', true)->orderBy('id')->get(['id', 'provider', 'key', 'value', 'is_secret']) as $s) {
            $map[strtolower($s->provider) . '.' . strtolower($s->key)] = [$s->getRawOriginal('value'), (bool) $s->is_secret, (int) $s->id];
        }

        return $map;
    }

    /**
     * Ang inilalagay ng preload() sa memo: page key => map. Iisa ang kaibahan sa 30efeeca: ang page na puro numero ang pangalan
     * ay text ang binding dito (strval). Dati ay numero ito (ang key ng array ay nagiging int), kaya walang nakikita ang
     * preload() at ang get() ang nagbabasa ng page: pareho ang sagot ng get(), ibang query lang.
     */
    public function oldPreload(array $pages): array
    {
        $missing = [];
        foreach ($pages as $p) $missing[$this->pageKey($p)] = true;

        $trim = DB::getDriverName() === 'pgsql' ? 'BTRIM' : 'TRIM';
        $maps = [];
        foreach (array_chunk(array_map('strval', array_keys($missing)), 500) as $chunk) {
            $rows = PageSetting::selectRaw("LOWER($trim(page_name)) AS pk, id, provider, " . DB::getQueryGrammar()->wrap('key') . ', value, is_secret')
                ->whereRaw("LOWER($trim(page_name)) IN (" . implode(',', array_fill(0, count($chunk), '?')) . ')', $chunk)
                ->where('active', true)->orderBy('id')->get();
            foreach ($rows as $s) {
                $pk = mb_strtolower((string) $s->pk, 'UTF-8');
                if (isset($missing[$pk])) $maps[$pk][strtolower($s->provider) . '.' . strtolower($s->key)] = [$s->getRawOriginal('value'), (bool) $s->is_secret, (int) $s->id];
            }
        }

        return $maps;
    }

    /** @return array<int, string> */
    public function oldPagesWith(string $provider, array $keys): array
    {
        $keys = array_values(array_unique($keys));
        $rows = PageSetting::where('provider', $provider)->whereIn('key', $keys)->where('active', true)->where('page_name', '!=', ChatblastSetupCheck::ALL_PAGE)
            ->orderBy('id')->get(['page_name', 'key']);

        return $rows->groupBy(fn ($r) => $this->pageKey($r->page_name))
            ->filter(fn ($g) => $g->pluck('key')->unique()->count() === count($keys))
            ->map(fn ($g) => $g->first()->page_name)
            ->sort()->values()->all();
    }

    /** Ang lumang PsidCoverageController::apiPageName(). */
    public function oldApiPageName(string $pageKey): ?string
    {
        $trim = DB::getDriverName() === 'pgsql' ? 'BTRIM' : 'TRIM';

        return PageSetting::where('provider', 'botcake')->where('active', true)
            ->whereRaw("LOWER($trim(page_name)) = ?", [$pageKey])->orderBy('id')->value('page_name');
    }
}
