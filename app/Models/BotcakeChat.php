<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/** Isang mensahe ng customer mula sa JSON API block ng Botcake (/api/botcake/chat). */
class BotcakeChat extends Model
{
    public const KEEP_DAYS = 90;
    public const PRUNE_BATCH = 5000;      // row kada delete
    public const PRUNE_MAX_BATCHES = 40;  // hanggang 200k row kada takbo; ang sobra ay sa susunod na takbo
    public const PAGE_MAP_CACHE = 'botcake-chats:page-map';
    public const PAGE_IDS_CACHE = 'botcake-chats:page-ids';
    public const KEY_HASHES_CACHE = 'botcake-chats:key-hashes';
    public const CACHE_SECONDS = 600;

    public $timestamps = false;

    protected $fillable = ['page_id', 'page_name', 'psid', 'name', 'message', 'message_id', 'payload', 'received_at'];

    protected $casts = [
        'payload'     => 'array',
        'received_at' => 'datetime',
    ];

    /**
     * Ang mga chat na totoo: walang marka ng standby (payload._standby, ang kopya ng Botcake habang nasa Forbeast ang page;
     * ForbeastWatch lang ang gumagamit nito). Gamitin sa bawat basa na nagbibilang o nagpapakita ng chat. Gumagana rin sa
     * DB::table (ang parehong column): Laravel ang bahala sa JSON path ng mysql, pgsql at sqlite.
     */
    public function scopeActive($query)
    {
        return $query->whereNull('payload->_standby');
    }

    /**
     * botcake.page_id => pangalan ng page, mula sa active na page_settings (naka-cache 10 minuto; binubura ng
     * PageSettings kapag may nagbago na botcake.page_id).
     * @return array<string, string>
     */
    public static function pageMap(): array
    {
        return Cache::remember(self::PAGE_MAP_CACHE, self::CACHE_SECONDS, function () {
            $map = [];
            foreach (PageSetting::where('provider', 'botcake')->where('key', 'page_id')->where('active', true)->orderBy('id')->get() as $s) {
                $id = trim((string) $s->plainValue());
                if ($id !== '') $map[$id] = $s->page_name;
            }
            // Spec 454: a page connected to the server's Meta app is found by its Meta page id even with no botcake.page_id
            // row (a botcake.page_id row wins). Read only while the server's Meta app is set up: otherwise the same map and the
            // same queries as before.
            if (\App\Services\Meta\MetaApp::on()) foreach (PageSetting::where('provider', 'meta')->where('key', 'page_id')->where('active', true)->orderBy('id')->get() as $s) {
                $id = trim((string) $s->plainValue());
                if ($id !== '' && !isset($map[$id])) $map[$id] = $s->page_name;
            }
            return $map;
        });
    }

    /**
     * Spec 368c (#22): a screen's page picker, name => page id, the current company's pages only, sorted by name. With one
     * company this is every page of pageMap(), as before (no query beyond pageMap's cache).
     * @return array<string, int|string> name => page id (an all-digit id is an int key of pageMap, so an int here)
     */
    public static function pickerPages(): array
    {
        $co = \App\Support\Company::current();
        $pages = array_filter(array_flip(self::pageMap()), fn ($id, $name) => \App\Support\Company::ofPage((string) $name) === $co, ARRAY_FILTER_USE_BOTH);
        ksort($pages, SORT_NATURAL | SORT_FLAG_CASE);

        return $pages;
    }

    /**
     * sha256 ng chat.key => pangalan ng page, para sa mabilis na pagtanggi bago basahin ang body (naka-cache 10 minuto;
     * hash lang ang nasa cache, hindi ang key).
     * @return array<string, string>
     */
    public static function keyHashes(): array
    {
        return Cache::remember(self::KEY_HASHES_CACHE, self::CACHE_SECONDS, function () {
            $map = [];
            foreach (PageSetting::where('provider', 'botcake')->where('key', 'chat.key')->where('active', true)->orderBy('id')->get() as $s) {
                $key = (string) $s->plainValue();
                if ($key !== '') $map[hash('sha256', $key)] = $s->page_name;
            }
            return $map;
        });
    }

    /** Binubura ang naka-cache na mapa ng page at ng mga hash ng chat.key (kapag may nagbagong botcake.page_id o chat.key). */
    public static function forgetPageMap(): void
    {
        Cache::forget(self::PAGE_MAP_CACHE);
        Cache::forget(self::KEY_HASHES_CACHE);
    }

    /** Ang mga page_id na nasa chats (naka-cache 10 minuto): para sa page na wala sa page_settings. */
    public static function pageIds(): array
    {
        return Cache::remember(self::PAGE_IDS_CACHE, self::CACHE_SECONDS, fn () =>
            static::query()->whereNotNull('page_id')->distinct()->pluck('page_id')->map(fn ($id) => (string) $id)->all());
    }

    /**
     * Binubura ang mas luma sa 90 araw, 5000 row kada delete hanggang maubos (hanggang 40 batch kada takbo, para hindi
     * mahaba ang lock sa table); ilang row ang nabura (0 kapag wala pang table).
     */
    public static function prune(): int
    {
        if (!Schema::hasTable('botcake_chats')) return 0;

        $cutoff = now()->subDays(self::KEEP_DAYS);
        $deleted = 0;
        for ($i = 0; $i < self::PRUNE_MAX_BATCHES; $i++) {
            $ids = static::where('received_at', '<', $cutoff)->orderBy('id')->limit(self::PRUNE_BATCH)->pluck('id');
            if ($ids->isEmpty()) break;
            $deleted += static::whereIn('id', $ids)->delete();
            if ($ids->count() < self::PRUNE_BATCH) break;
        }

        return $deleted;
    }

    /**
     * Ang prune ng botcake_chats nang isang beses kada araw (Manila); null kapag nabura na ngayong araw. Spec 401: mula sa
     * botcake:prune-chats lang (kada oras), hindi na sa chatblast:auto; ang chatbot_events ay sa ChatbotEvents::prune.
     */
    public static function pruneDaily(): ?int
    {
        return Cache::add('botcake-chats:pruned:' . now('Asia/Manila')->toDateString(), true, now()->addDays(2)) ? static::prune() : null;
    }
}
