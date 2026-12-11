<?php

namespace App\Services\MetaAds;

use App\Models\BotcakeChat;
use App\Support\Company;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Spec 368c amendment 2: the Facebook page of an ad row, and the rule of the ads upload.
 *
 * Every row of an ads upload must resolve to a page id: the file's "Page ID" when it has one, else the page id stored
 * for its ad (ad_catalog, then ad_campaign_creatives), else Meta's answer for that ad when the company has a Meta
 * connection. A page id that is not in the company's page list (the active botcake.page_id rows of /page-settings whose
 * page is the company's) is unresolved too. Unresolved rows are not saved; the upload log lists them with the reason.
 *
 * The company of a row is the run's company (Company::current(): the uploader's, or the sync's), never its page name.
 */
class AdPages
{
    public const NO_PAGE_ID = 'no page id';
    public const NOT_IN_LIST = 'page not in your page list';

    /** Rows of one upload listed on its log (the count is always whole). */
    public const LIST_MAX = 200;

    /** Ads asked of Meta per upload at most (50 per call), so a file of unknown ads cannot keep the job on the API. */
    public const API_MAX = 1000;

    /** Meta's fields for an ad's page (as Insights::pageId reads them). */
    public const API_FIELDS = 'creative{object_story_spec,actor_id,effective_object_story_id}';

    /** @var \WeakMap<object, array<string, bool>>|null per database connection (its PDO): "table.column" => exists */
    private static ?\WeakMap $columns = null;

    /** @var array<string, string|false> ad id => page id (false: Meta was asked and had none) */
    private array $known = [];

    private int $asked = 0;

    /** @var list<string>|null the Meta tokens of the company, read once */
    private ?array $tokens = null;

    public function __construct(private ?Graph $graph = null, private ?Connections $connections = null)
    {
    }

    /**
     * Whether $table has $column (the amendment-2 columns exist only after migration 369450), read once per database
     * connection: a worker that reconnects (or a new test database) reads it again.
     */
    public static function has(string $table, string $column): bool
    {
        $pdo = DB::connection()->getPdo();
        self::$columns ??= new \WeakMap();
        $known = self::$columns[$pdo] ?? [];
        $key = $table . '.' . $column;
        if (!array_key_exists($key, $known)) {
            $known[$key] = Schema::hasTable($table) && Schema::hasColumn($table, $column);
            self::$columns[$pdo] = $known;
        }

        return $known[$key];
    }

    public static function flush(): void
    {
        self::$columns = null;
    }

    /**
     * The amendment-2 columns of a new row of $table: its page id (the key is always there when the table has the
     * column, so a batch insert has the same keys on every row) and its company (host()). Only the columns the table has.
     */
    public static function stamp(string $table, ?string $pageId, ?string $co = null): array
    {
        $out = self::has($table, 'page_id') ? ['page_id' => $pageId === '' ? null : $pageId] : [];

        return $out + self::host($table, $co);
    }

    /** The company of a new row of $table: none for the server's default company (the 368a pattern), else its slug. */
    public static function host(string $table, ?string $co = null): array
    {
        return self::has($table, 'host_scope') ? Company::hostColumns($co) : [];
    }

    /** A page id as text ("123", 123, 1.23E+14 from a spreadsheet cell; letters, digits, _ and - only), or null. */
    public static function clean(mixed $id): ?string
    {
        if (is_float($id)) $id = sprintf('%.0f', $id);
        $id = trim((string) $id);
        if ($id !== '' && preg_match('/^\d+(\.\d+)?E\+\d+$/i', $id)) $id = sprintf('%.0f', (float) $id);
        if (str_ends_with($id, '.0')) $id = substr($id, 0, -2);

        return preg_match('/^[A-Za-z0-9_-]{1,32}$/D', $id) ? $id : null;
    }

    /** @return array<string, string> page id => page name: the company's page list (default: the current company) */
    public static function pageList(?string $co = null): array
    {
        $co ??= Company::current();
        $out = [];
        foreach (BotcakeChat::pageMap() as $id => $name) {
            if (Company::ofPage((string) $name) === $co) $out[(string) $id] = (string) $name;
        }

        return $out;
    }

    /**
     * Splits upload rows into the rows that resolve (each with its page_id set) and the unresolved ones.
     * @return array{0: list<array>, 1: list<array{day: ?string, ad_id: string, page_name: ?string, page_id: ?string, reason: string}>}
     */
    public function resolve(array $rows, ?string $co = null): array
    {
        $co ??= Company::current();
        $list = self::pageList($co);

        $need = [];
        foreach ($rows as $i => $r) {
            $rows[$i]['page_id'] = self::clean($r['page_id'] ?? null);
            if ($rows[$i]['page_id'] === null) $need[(string) ($r['ad_id'] ?? '')] = true;
        }
        unset($need['']);
        if ($need) $this->lookUp(array_keys($need), $co);

        $kept = $bad = [];
        foreach ($rows as $r) {
            $ad = (string) ($r['ad_id'] ?? '');
            $page = $r['page_id'] ?? null;
            if ($page === null && ($this->known[$ad] ?? false) !== false) $page = $this->known[$ad];
            if ($page !== null && isset($list[$page])) {
                $r['page_id'] = $page;
                $kept[] = $r;
                continue;
            }
            $bad[] = [
                'day' => $r['day'] ?? null, 'ad_id' => $ad, 'page_name' => isset($r['page_name']) ? (string) $r['page_name'] : null,
                'page_id' => $page, 'reason' => $page === null ? self::NO_PAGE_ID : self::NOT_IN_LIST,
            ];
        }

        return [$kept, $bad];
    }

    /** The stored page ids of these ads, then Meta's for the rest (when the company has a Meta connection). */
    private function lookUp(array $adIds, string $co): void
    {
        $adIds = array_values(array_filter($adIds, fn ($a) => !array_key_exists($a, $this->known)));
        if (!$adIds) return;

        // Stored by an earlier sync or upload. An ad belongs to one page, so the stored page id is the ad's whatever
        // company wrote it; the page list check decides whether it is this company's.
        foreach (['ad_catalog', 'ad_campaign_creatives'] as $t) {
            if (!self::has($t, 'page_id')) continue;
            $left = array_values(array_filter($adIds, fn ($a) => !isset($this->known[$a])));
            foreach (array_chunk($left, 500) as $chunk) {
                foreach (DB::table($t)->whereIn('ad_id', $chunk)->whereNotNull('page_id')->pluck('page_id', 'ad_id') as $ad => $page) {
                    if (($page = self::clean($page)) !== null) $this->known[(string) $ad] = $page;
                }
            }
        }

        $left = array_values(array_filter($adIds, fn ($a) => !isset($this->known[$a]) && preg_match('/^\d+$/D', (string) $a)));
        $left = array_slice($left, 0, max(0, self::API_MAX - $this->asked));
        if (!$left || !$this->graph || !$this->connections) return;
        $tokens = $this->tokens ??= Company::as($co, fn () => $this->companyTokens());
        if (!$tokens) return;

        $this->asked += count($left);
        foreach (array_chunk($left, 50) as $chunk) {
            foreach ($tokens as $token) {
                $chunk = array_values(array_filter($chunk, fn ($a) => !isset($this->known[$a])));
                if (!$chunk) break;
                try {
                    $res = $this->graph->get('', ['ids' => implode(',', $chunk), 'fields' => self::API_FIELDS], $token, true, 1, 30);
                } catch (Throwable $e) {
                    Log::info('[AdPages] Meta lookup failed: ' . Graph::clean($e->getMessage()));
                    continue; // another connection may read these ads
                }
                foreach ($chunk as $ad) {
                    $page = isset($res[$ad]) && is_array($res[$ad]) ? self::clean(Insights::pageId($res[$ad])) : null;
                    if ($page !== null) $this->known[$ad] = $page;
                }
            }
            foreach ($chunk as $ad) $this->known[$ad] ??= false;
        }
    }

    /** @return list<string> the Meta tokens of the current company's connections */
    private function companyTokens(): array
    {
        $out = [];
        foreach ($this->connections->all() as $c) {
            $t = $this->connections->token($c);
            if ($t !== null && $t !== '') $out[] = $t;
        }

        return array_values(array_unique($out));
    }
}
