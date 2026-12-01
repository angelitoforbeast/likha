<?php

namespace App\Services\Chatbot;

use App\Services\PageSettings;
use Closure;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Ang bilang ng bagong ad ng ilang page, hiwalay sa listahan ng /chatbot/pages (spec 337): parehong kuwenta at cache ng
 * AdGroups::newUnassigned(), walang sariling cache ng bilang, at walang tawag sa labas. Isang proseso kada page (lock,
 * walang hintay), walang bagong page pagkatapos ng START_SECONDS (maliban sa una ng request: kahit gaano kabagal ang
 * preload(), nagsisimula ito, kaya may natatapos ang bawat request maliban kung naka-lock o pumalya ang una), at
 * PAGE_SECONDS ang lahat ng basa ng database ng isang page. Ang lumampas ay "failed" at hindi inuulit nang SLOW_SECONDS. Ang palya ng lock o cache ay "failed", hindi
 * kuwenta nang walang lock.
 */
class PagesNewAds
{
    public const MAX_PAGES = 5;
    public const START_SECONDS = 3;
    public const PAGE_SECONDS = 10;
    /**
     * Mas matagal sa PAGE_SECONDS, at mas maikli sa kabuuang hintay ng browser sa isang page na pending: 1 + 2 + 4 + 8 + 12 =
     * 27 s (ListParts.WAITS ng chatbot/index.blade.php; may test na nagkukumpara). Kaya ang lock na naiwan ng patay na proseso
     * ay tapos na bago ang huling subok, at ang page ay hindi nagiging Unavailable dahil dito.
     */
    public const LOCK_SECONDS = 25;
    public const SLOW_SECONDS = 60;
    public const STATUSES = ['ok', 'not_ad', 'pending', 'failed'];

    public function __construct(private AdGroups $groups, private PageSettings $settings)
    {
    }

    public static function lockKey(string $pageKey): string
    {
        return 'chatbot:new-ads:lock:' . sha1($pageKey);
    }

    /**
     * Ang settings ng mga page ay binabasa muna nang sabay (preload); kapag pumalya ito, failed ang lahat at walang kinukuwenta.
     * @param array<int, string> $pages mga page ng listahan, hanggang MAX_PAGES
     * @return array<string, array{status: string, ad_new?: int}> page => status (STATUSES), at ang bilang kapag ok
     */
    public function of(array $pages): array
    {
        $start = $this->clock();
        try {
            $this->settings->preload($pages);
        } catch (Throwable $e) {
            $this->report($e);

            return array_fill_keys($pages, ['status' => 'failed']);
        }
        $out = [];
        foreach ($pages as $page) $out[$page] = $this->clock() - $start >= self::START_SECONDS && $out !== [] ? ['status' => 'pending'] : $this->page($page);

        return $out;
    }

    /** Monotonic, sa segundo. Pinapalitan sa tests. */
    protected function clock(): float
    {
        return hrtime(true) / 1e9;
    }

    private function page(string $page): array
    {
        $key = $this->settings->pageKey($page);
        $slow = 'chatbot:new-ads:slow:' . sha1($key);
        $held = null;
        try {
            if (!$this->groups->adBased($page)) return ['status' => 'not_ad'];
            $lock = Cache::lock(self::lockKey($key), self::LOCK_SECONDS);
            if (!$lock->get()) return ['status' => 'pending'];
            $held = $lock;
            if (Cache::get($slow)) return ['status' => 'failed'];

            return ['status' => 'ok', 'ad_new' => $this->count($page)];
        } catch (Throwable $e) {
            if ($e instanceof NewAdsTooSlow || ResponseSpeed::isTimeout($e)) $this->quietly(fn () => Cache::put($slow, 1, self::SLOW_SECONDS));
            else $this->report($e);

            return ['status' => 'failed'];
        } finally {
            $this->quietly(fn () => $held?->release());
        }
    }

    /** Ang natitirang oras ng page ang hangganan ng bawat basa; ang dating hangganan ay laging ibinabalik (withBudget). */
    private function count(string $page): int
    {
        $until = $this->clock() + self::PAGE_SECONDS;

        return ResponseSpeed::withBudget(self::PAGE_SECONDS, fn () => $this->groups->newUnassignedWithin($page, function () use ($until) {
            $left = $until - $this->clock();
            if ($left <= 0) throw new NewAdsTooSlow('The new ads took too long.');
            if (DB::getDriverName() === 'mysql') DB::statement('SET SESSION max_execution_time = ' . max(1, (int) ceil($left * 1000)));
        }));
    }

    private function quietly(Closure $work): void
    {
        try {
            $work();
        } catch (Throwable $e) {
            $this->report($e);
        }
    }

    /** Ang class lang: ang mensahe ay maaaring may SQL, key o pangalan ng page. */
    private function report(Throwable $e): void
    {
        report(new \RuntimeException('Chatbot pages list: new ads failed (' . explode('@', $e::class)[0] . ')'));
    }
}
