<?php

namespace App\Services\Chatbot;

use Closure;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sukat lang ng /chatbot/data (spec 336): aling hakbang ang mabagal. Walang binabago sa sagot. Kapag SLOW_MS o higit ang
 * buong data(), isang linya sa log (MESSAGE, hanggang isa kada LOG_EVERY segundo sa buong site).
 *
 * - Bawat sandali ay sa iisang hakbang: ang step() ay nagtatapos sa nauna, at ang time() ay bumabalik sa hakbang na
 *   kinalalagyan nito, kaya walang nabibilang nang dalawang beses. Ang natira ay ang unexplained_ms.
 * - Ang mga listener ng query at cache ay nasa loob lang ng run(), at ang sarili lang nitong mga listener ang tinatanggal.
 * - Ang pagpalya ng sukat (orasan, listener, cache, log) ay hindi umaabot sa sagot: humihinto ang sukat at walang linya,
 *   dahil mali na ang mga bilang. Ang exception ng trabaho mismo ay ipinapasa nang walang bago.
 * - Sa log: mga nakatakdang pangalan (STEPS, FAMILIES), numero, at ang class ng exception. Walang page, ID, key, SQL,
 *   value o mensahe ng exception.
 */
class PagesListTimer
{
    public const MESSAGE = 'Chatbot pages list slow';
    public const SLOW_MS = 10000;
    public const LOG_EVERY = 60;
    private const LOG_KEY = 'chatbot:pages-list-slow';
    /** Ang bahaging kinukuha pagkatapos ng listahan (spec 337): sariling linya at sariling LOG_EVERY bawat isa. */
    public const PART_MESSAGE = 'Chatbot pages list part slow';
    public const PARTS = ['stats', 'checks', self::NEW_ADS];

    /** Ang mga hakbang kada page (may pinakamatagal na page at bilang ng mabagal na page), kabuuan ng lahat ng page. */
    public const PAGE_STEPS = ['cells', 'gateways', 'connections', 'forbeast', 'ai_row', 'ad_based', self::NEW_ADS, 'row_rest'];
    public const STEPS = ['access', 'columns', 'pages', 'settings_read', 'chat_stats', 'flows', 'preload', 'image_checks', 'check_prints',
        'cached_checks', 'keywords', 'ai_settings', 'facebook', 'routes', ...self::PAGE_STEPS, 'ai_load', 'lists', 'json'];
    /** Tumatakbo lang sa Ad-based na page, kaya ito ang bilang ng mga Ad-based na page. */
    private const NEW_ADS = 'new_ads';

    /** Ang simula ng cache key => pamilya (PageSettings, AdGroups, ChatbotController, ChatbotPageCheck); ang iba ay "other". */
    private const FAMILIES = [
        'page-settings:' => 'page_settings',
        'chatbot-adgroups:seen:' => 'ad_group_seen',
        'chatbot-adgroups:parents' => 'ad_parents', // parents: at parents-many:
        'chatbot-adgroups:status:' => 'ad_status',
        'chatbot:chat-stats' => 'chat_stats',
        'chatbot:page-check:' => 'page_check',
    ];

    private bool $on = false;
    private int $start = 0;
    private int $last = 0;
    private ?string $step = null;
    /** @var array<string, array<string, mixed>> hakbang => ns, queries, query_ms, query_max at cache (at ng kada page: max, over100, over1000) */
    private array $steps = [];
    /** @var array<string, int> hakbang => ns sa page na ginagawa ngayon */
    private array $page = [];
    private int $pages = 0;
    private int $adBased = 0;
    private ?string $store = null;
    /** @var array<class-string, Closure> ang mga listener na idinagdag ng takbong ito */
    private array $listeners = [];

    /** Patakbuhin ang $work (tinatanggap nito ang timer na ito) at ibalik ang sagot nito. */
    public function run(Closure $work): mixed
    {
        $this->begin();
        try {
            $answer = $work($this);
        } catch (Throwable $e) {
            $this->finish($e);
            throw $e;
        }
        $this->finish();

        return $answer;
    }

    /**
     * Isang bahagi (PARTS) ng listahan: ang sagot ng $work (page => laman), at isang linya kapag SLOW_MS o higit. Ang $work
     * ay tumatanggap ng function para sa bilang ng page nito. Gaya ng run(): hindi umaabot sa sagot ang palya ng sukat.
     */
    public function part(string $part, Closure $work): array
    {
        $pages = 0;
        $answer = $error = null;
        $start = $this->quiet(fn () => $this->clock());
        try {
            return $answer = $work(function (int $n) use (&$pages) { $pages = $n; });
        } catch (Throwable $e) {
            $error = $e;
            throw $e;
        } finally {
            $end = $start === null ? null : $this->quiet(fn () => $this->clock());
            if ($end !== null && $end - $start >= self::SLOW_MS * 1_000_000) {
                $this->quiet(fn () => $this->warnOnce(self::LOG_KEY . ':' . $part, self::PART_MESSAGE, ['part' => $part, 'total_ms' => round(($end - $start) / 1e6, 1), 'pages' => $pages]
                    + ($part === self::NEW_ADS ? ['statuses' => self::statuses($answer ?? [])] : [])
                    + ($error ? ['exception' => self::className($error)] : [])));
            }
        }
    }

    /** @return array<string, int> ilang page ang may bawat status; ang status na hindi text ay hindi binibilang */
    private static function statuses(array $answer): array
    {
        $count = array_count_values(array_filter(array_column($answer, 'status'), is_string(...)));

        return array_map(fn ($s) => $count[$s] ?? 0, array_combine(PagesNewAds::STATUSES, PagesNewAds::STATUSES));
    }

    private function quiet(Closure $work): mixed
    {
        try {
            return $work();
        } catch (Throwable) {
            return null;
        }
    }

    /** Mula rito, ang oras, query at cache ay sa hakbang na ito (null o wala sa STEPS = walang hakbang). */
    public function step(?string $step): void
    {
        if (!$this->on) return;
        try {
            $now = $this->clock();
            if ($this->step !== null) {
                $this->steps[$this->step]['ns'] += $now - $this->last;
                $this->page[$this->step] = ($this->page[$this->step] ?? 0) + $now - $this->last;
            }
            $this->last = $now;
            $this->step = $step !== null && isset($this->steps[$step]) ? $step : null;
        } catch (Throwable) {
            $this->on = false;
        }
    }

    /** Isang hakbang sa loob ng iba: ang sagot ng $work, saka balik sa hakbang bago nito. */
    public function time(string $step, Closure $work): mixed
    {
        $outer = $this->step;
        $this->step($step);
        try {
            return $work();
        } finally {
            $this->step($outer);
        }
    }

    /** Ang susunod na page, sa unang hakbang nito. */
    public function page(string $step): void
    {
        $this->step($step);
        $this->endPage();
        $this->pages++;
    }

    /** Monotonic, sa nanosecond. Pinapalitan sa tests. */
    protected function clock(): int
    {
        return hrtime(true);
    }

    private function begin(): void
    {
        try {
            $this->steps = array_fill_keys(self::STEPS, ['ns' => 0, 'queries' => 0, 'query_ms' => 0.0, 'query_max' => 0.0, 'cache' => [],
                'max' => 0, 'over100' => 0, 'over1000' => 0]);
            [$this->page, $this->pages, $this->adBased, $this->step] = [[], 0, 0, null];
            $this->store = Cache::getDefaultDriver();
            $this->listen();
            $this->start = $this->last = $this->clock();
            $this->on = true;
        } catch (Throwable) {
            $this->on = false;
        }
    }

    private function finish(?Throwable $e = null): void
    {
        $context = null;
        try {
            $this->step(null);
            $this->endPage();
            if ($this->on && $this->last - $this->start >= self::SLOW_MS * 1_000_000) $context = $this->context($e);
        } catch (Throwable) {
        }
        $this->on = false;
        $this->forget();
        if ($context !== null) $this->warnOnce(self::LOG_KEY, self::MESSAGE, $context);
    }

    private function warnOnce(string $key, string $message, array $context): void
    {
        try {
            if (!Cache::add($key, 1, self::LOG_EVERY)) return;
        } catch (Throwable) {
            // Pumalya ang cache: isinusulat pa rin ang linya.
        }
        try {
            Log::warning($message, $context);
        } catch (Throwable) {
        }
    }

    /** Ang pangalan ng anonymous class ay may path ng file pagkatapos ng @. */
    private static function className(Throwable $e): string
    {
        return explode('@', $e::class)[0];
    }

    /** Tapos na ang page: ang pinakamatagal at ang mga lampas 100 ms at 1 s, kada hakbang. */
    private function endPage(): void
    {
        if ($this->pages > 0) {
            foreach (self::PAGE_STEPS as $step) {
                $ns = $this->page[$step] ?? 0;
                if ($ns > $this->steps[$step]['max']) $this->steps[$step]['max'] = $ns;
                if ($ns > 100_000_000) $this->steps[$step]['over100']++;
                if ($ns > 1_000_000_000) $this->steps[$step]['over1000']++;
            }
            if (isset($this->page[self::NEW_ADS])) $this->adBased++;
        }
        $this->page = [];
    }

    /**
     * Hit, miss at sulat lang: ang Cache::many ay may sariling event (RetrievingManyKeys), saka isang hit o miss kada key.
     * Ang default store lang, kaya ang store na dumadaan sa iba ay hindi nabibilang nang dalawang beses. Ang add(),
     * increment() at lock ng Redis at database ay walang event, kaya wala sa bilang.
     */
    private function listen(): void
    {
        $events = app('events');
        $events->getRawListeners(); // kailangan ito ng forget(): kapag wala, walang idinadagdag na listener
        $this->listeners = [
            QueryExecuted::class => function ($e) { $this->query($e); },
            CacheHit::class => function ($e) { $this->cache($e, 'hits'); },
            CacheMissed::class => function ($e) { $this->cache($e, 'misses'); },
            KeyWritten::class => function ($e) { $this->cache($e, 'writes'); },
        ];
        foreach ($this->listeners as $event => $listener) $events->listen($event, $listener);
    }

    /** Ang forget() ng Laravel ay tinatanggal ang lahat ng listener ng event, kaya ibinabalik ang sa iba, sa dating ayos. */
    private function forget(): void
    {
        foreach ($this->listeners as $event => $listener) {
            try {
                $events = app('events');
                $all = $events->getRawListeners()[$event] ?? [];
                if (!in_array($listener, $all, true)) continue;
                $events->forget($event);
                foreach ($all as $other) if ($other !== $listener) $events->listen($event, $other);
            } catch (Throwable) {
            }
        }
        $this->listeners = [];
    }

    private function query($e): void
    {
        if (!$this->on || $this->step === null) return;
        try {
            $ms = (float) $e->time;
            $s = &$this->steps[$this->step];
            $s['queries']++;
            $s['query_ms'] += $ms;
            if ($ms > $s['query_max']) $s['query_max'] = $ms;
        } catch (Throwable) {
            $this->on = false;
        }
    }

    private function cache($e, string $what): void
    {
        if (!$this->on || $this->step === null) return;
        try {
            if (($e->storeName ?? $this->store) !== $this->store) return;
            $family = 'other';
            foreach (self::FAMILIES as $prefix => $name) {
                if (str_starts_with((string) $e->key, $prefix)) {
                    $family = $name;
                    break;
                }
            }
            $this->steps[$this->step]['cache'][$family] ??= ['hits' => 0, 'misses' => 0, 'writes' => 0];
            $this->steps[$this->step]['cache'][$family][$what]++;
        } catch (Throwable) {
            $this->on = false;
        }
    }

    /** Ang laman ng linya: mga nakatakdang pangalan at numero, at ang class ng exception. */
    private function context(?Throwable $e): array
    {
        $ms = fn (float $ns) => round($ns / 1e6, 1);
        $total = $this->last - $this->start;
        $steps = [];
        foreach (self::STEPS as $name) {
            $s = $this->steps[$name];
            $steps[$name] = ['ms' => $ms($s['ns']), 'queries' => $s['queries'], 'query_ms' => round($s['query_ms'], 1), 'query_max_ms' => round($s['query_max'], 1),
                'outside_query_ms' => round($s['ns'] / 1e6 - $s['query_ms'], 1)]
                + (in_array($name, self::PAGE_STEPS, true) ? ['page_max_ms' => $ms($s['max']), 'pages_over_100ms' => $s['over100'], 'pages_over_1s' => $s['over1000']] : [])
                + ($s['cache'] ? ['cache' => $s['cache']] : []);
        }

        return ['total_ms' => $ms($total), 'pages' => $this->pages, 'ad_based_pages' => $this->adBased,
            'peak_memory_mb' => round(memory_get_peak_usage(true) / 1048576, 1), 'unexplained_ms' => $ms($total - array_sum(array_column($this->steps, 'ns')))]
            + ($e ? ['exception' => self::className($e)] : [])
            + ['steps' => $steps];
    }
}
