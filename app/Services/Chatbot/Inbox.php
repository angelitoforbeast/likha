<?php

namespace App\Services\Chatbot;

use App\Models\BotcakeChat;
use App\Models\BotcakePsid;
use App\Models\ChatbotFlow;
use App\Models\ChatbotReply;
use App\Models\ChatbotSequence;
use App\Models\ChatbotSequenceSubscription;
use App\Models\User;
use App\Services\ChatbotFields;
use App\Services\PageSettings;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Ang /chatbot/inbox: ang listahan ng usapan ng isang page, ang usapan ng isang customer (papasok mula sa
 * botcake_chats, palabas mula sa chatbot_replies, at ang executed actions mula sa chatbot_events kapag hiningi) at ang
 * panel ng customer. Pang-~1M chat kada araw:
 * - listahan: kada table, binabasa ang index (page_id, received_at) / (page_id, sent_at) mula sa pinakabago at humihinto
 *   kapag sapat na ang customer (hindi ang buong window: milyon ang 30 araw ng malaking page), saka ang MAX(id) at MAX(oras)
 *   ng mga iyon lang ((page_id, psid, oras)); ang mga detalye ay ayon sa id lang. Hanggang LIST_SECONDS lang ang pagbuo;
 *   lampas doon ay InboxTooSlow (hindi hinahawakan ang PHP worker na kasalo ng webhook ng bot);
 * - usapan: 50 kada basa ayon sa id ng bawat table ((page_id, psid, id)), pinagsasama ayon sa oras; ang mga event ay
 *   sa parehong saklaw ng oras lang ((page_id, psid, created_at)).
 */
class Inbox
{
    public const WINDOWS = ['24h' => 24, '7d' => 168, '30d' => 720];
    public const LIST_LIMIT = 200;   // pinakamaraming usapan sa listahan
    public const GROUP_LIMIT = 500;  // pinakamaraming customer kada table bago pagsamahin
    public const PAGE_SIZE = 50;     // laman ng usapan kada basa
    public const EVENT_LIMIT = 300;  // pinakamaraming event kada basa
    public const REPLY_WINDOW_HOURS = 24; // Messenger: send_content lang sa loob ng 24 oras mula sa huling mensahe ng customer
    public const OUT_KINDS = ['send', 'manual'];
    /** Ang echo na ganito kalapit (segundo) sa sagot ng Likha na may parehong text ay ang echo ng sagot na iyon. */
    private const ECHO_MATCH_SECONDS = 120;
    public const LIST_SECONDS = 8;        // pinakamatagal na pagbuo ng listahan; lampas dito: InboxTooSlow
    public const LIST_CACHE_SECONDS = 15; // ang parehong listahan (page + filter) ay iisang pagbuo para sa lahat ng tab at user
    public const SLOW_CACHE_SECONDS = 60; // ang "too slow" ay hindi inuulit sa bawat poll
    public const TOO_SLOW = 'The list is taking too long. Pick a shorter time (24h or 7d) or fewer filters.';
    /** MySQL: ang query na pinutol ng max_execution_time (3024), o na-interrupt (1317). */
    private const TIMEOUT_CODES = [3024, 1317];

    /** Ilang row ang unang basa ng scan na pinakabago muna; dumodoble hanggang SCAN_CHUNK_MAX habang kulang pa. */
    protected int $scanChunk = 1000;
    protected const SCAN_CHUNK_MAX = 16000;
    private float $deadline = INF;

    public function __construct(private PageSettings $settings)
    {
    }

    /** Ilang segundo ang pagbuo ng listahan (napapalitan sa test). */
    protected function budget(): float
    {
        return self::LIST_SECONDS;
    }

    /**
     * Bago ang bawat query ng listahan: lampas na sa budget → InboxTooSlow; sa MySQL, ang natitirang oras ang
     * max_execution_time ng session para pati ang isang mabagal na SELECT ay huminto nang kusa.
     */
    protected function tick(): void
    {
        $left = $this->deadline - microtime(true);
        if ($left <= 0) throw new InboxTooSlow(self::TOO_SLOW);
        if ($this->deadline !== INF && DB::getDriverName() === 'mysql') DB::statement('SET SESSION max_execution_time = ' . max(1, (int) ceil($left * 1000)));
    }

    public static function isTimeout(\Throwable $e): bool
    {
        return $e instanceof QueryException && in_array((int) ($e->errorInfo[1] ?? 0), self::TIMEOUT_CODES, true);
    }

    /** Ang oras bilang ISO 8601 sa Manila (para sa relative time at mga araw sa browser). */
    public static function iso($at): ?string
    {
        return $at ? Carbon::parse($at)->timezone('Asia/Manila')->toIso8601String() : null;
    }

    /** Wala pang chatbot_events hangga't hindi pa nami-migrate: walang executed actions, hindi error. */
    private function hasEvents(): bool
    {
        return Schema::hasTable('chatbot_events');
    }

    /**
     * Alin sa mga customer na ito ang naka-pause ang bot (tao ang sumasagot). Ayon sa psid lang (index (page_id, psid,
     * key)), hindi lahat ng customer ng page.
     * @param array<int, string> $psids
     * @return array<int, string>
     */
    public function pausedPsids(string $pageId, array $psids): array
    {
        $paused = [];
        foreach (array_chunk(array_values(array_filter($psids, 'ctype_digit')), 500) as $chunk) {
            $paused = array_merge($paused, DB::table('chatbot_customer_values')->where('page_id', (int) $pageId)->whereIn('psid', array_map('intval', $chunk))
                ->where('key', CustomerFields::BOT_PAUSED)->where('value', '1')->pluck('psid')->map(fn ($p) => (string) $p)->all());
        }

        return $paused;
    }

    /**
     * Ang mga usapan ng page sa loob ng window, pinakabagong galaw muna. tab: '' (lahat), 'bot' o 'human' (naka-pause).
     * @return array<int, array{psid: string, name: string, preview: string, from: string, at: ?string, waiting: bool, human: bool}>
     */
    public function conversations(string $pageId, string $window = '7d', string $q = '', string $tab = '', string $status = '', array $conditions = []): array
    {
        return $this->listWithCounts($pageId, $window, $q, $tab, $status, $conditions)['rows'];
    }

    /**
     * Ang listahan at ang bilang ng bawat status (Ordered, Loop 1-3, Reply failed, Phone no order) sa parehong page, window,
     * tab at hanap. Isang query kada uri ng status para sa mga customer ng listahan (hanggang GROUP_LIMIT x 2), walang N+1.
     * Ang $conditions (InboxFilters::parse) ay dagdag na AND sa lahat; ang total ay ang bilang ng tumugma bago ang LIST_LIMIT.
     * Hanggang LIST_SECONDS lang (sa MySQL, pati ang bawat SELECT); lampas doon: InboxTooSlow.
     * @return array{rows: array<int, array>, counts: array<string, int>, total: int}
     * @throws InboxTooSlow
     */
    public function listWithCounts(string $pageId, string $window = '7d', string $q = '', string $tab = '', string $status = '', array $conditions = []): array
    {
        $this->deadline = microtime(true) + $this->budget();
        try {
            return $this->buildList($pageId, $window, $q, $tab, $status, $conditions);
        } catch (QueryException $e) {
            if (self::isTimeout($e)) throw new InboxTooSlow(self::TOO_SLOW, 0, $e);
            throw $e;
        } finally {
            $this->deadline = INF;
            // Ang ibang query ng request ay walang limit gaya ng dati. Kapag patay na ang koneksyon, wala nang ibabalik (at
            // hindi dapat matakpan ng error na ito ang orihinal na error).
            try {
                if (DB::getDriverName() === 'mysql') DB::statement('SET SESSION max_execution_time = DEFAULT');
            } catch (QueryException) {
            }
        }
    }

    private function buildList(string $pageId, string $window, string $q, string $tab, string $status, array $conditions): array
    {
        $filters = new InboxFilters();
        $since = now()->subHours(self::WINDOWS[$window] ?? 168);
        $q = trim($q);
        $like = '%' . strtr(mb_strtolower($q), ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';

        $inQ = BotcakeChat::active()->where('page_id', $pageId)->where('received_at', '>=', $since)
            ->when($q !== '', fn ($w) => $w->where(fn ($o) => $o->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$like])->orWhere('psid', 'like', strtr($q, ['%' => '', '_' => '']) . '%')));
        $in = $this->latest($inQ, 'received_at', false, !$conditions ? null : fn (array $ids) => BotcakeChat::where('page_id', $pageId)->whereIn('id', $ids)
            ->tap(fn ($w) => $filters->apply($w, $conditions, 'botcake_chats.psid', true, (int) $pageId, $since))->pluck('psid'));
        // May hanap: ang mga customer na tugma sa papasok lang (ang pangalan ay nasa botcake_chats), at ang papasok lang ang
        // batayan ng preview at oras. Gaya ng dati: ang dating $out->only() ay sa Eloquent Collection, na pumipili ayon sa id
        // ng model (wala sa GROUP BY), kaya walang palabas na natitira kailanman; hindi na rin binabasa ang palabas.
        $outQ = ChatbotReply::where('page_id', (int) $pageId)->where('sent_at', '>=', $since)->whereIn('kind', self::OUT_KINDS);
        $out = $q !== '' ? collect() : $this->latest($outQ, 'sent_at', true, !$conditions ? null : fn (array $ids) => ChatbotReply::where('page_id', (int) $pageId)->whereIn('id', $ids)
            ->tap(fn ($w) => $filters->apply($w, $conditions, 'chatbot_replies.psid', false, (int) $pageId, $since))->pluck('psid'));

        $all = $in->keys()->merge($out->keys())->unique();
        $this->tick();
        $paused = array_flip($this->pausedPsids($pageId, $all->map(fn ($p) => (string) $p)->all()));
        $rows = [];
        foreach ($all as $psid) {
            $human = isset($paused[(string) $psid]);
            if (($tab === 'human' && !$human) || ($tab === 'bot' && $human)) continue;
            $r = ['in' => $in[$psid] ?? null, 'out' => $out[$psid] ?? null, 'human' => $human];
            if (InboxFilters::hasLastMessage($conditions) && !InboxFilters::lastMessageOk($conditions, (string) max($r['in']->last_at ?? '', $r['out']->last_at ?? ''))) continue;
            $rows[$psid] = $r;
        }
        $sets = $this->statusSets((int) $pageId, array_map('strval', array_keys($rows)), $since);
        $counts = array_map('count', $sets);
        if (isset($sets[$status])) $rows = array_intersect_key($rows, $sets[$status]);
        uasort($rows, fn ($a, $b) => strcmp((string) max($b['in']->last_at ?? '', $b['out']->last_at ?? ''), (string) max($a['in']->last_at ?? '', $a['out']->last_at ?? '')));
        $total = count($rows);
        $rows = array_slice($rows, 0, self::LIST_LIMIT, true);

        $inIds = array_values(array_filter(array_map(fn ($r) => $r['in']->last_id ?? null, $rows)));
        $outIds = array_values(array_filter(array_map(fn ($r) => $r['out']->last_id ?? null, $rows)));
        $this->tick();
        $lastIn = $inIds ? BotcakeChat::whereIn('id', $inIds)->where('page_id', $pageId)->get(['id', 'psid', 'name', 'message', 'received_at'])->keyBy('id') : collect();
        $lastOut = $outIds ? ChatbotReply::whereIn('id', $outIds)->where('page_id', (int) $pageId)->get(['id', 'psid', 'kind', 'content', 'status', 'sent_at'])->keyBy('id') : collect();
        // Ang pangalan ng customer na wala pang chat sa window (bot lang): mula sa botcake_psids.
        $page = BotcakeChat::pageMap()[$pageId] ?? null;
        $noName = array_map('strval', array_keys(array_filter($rows, fn ($r) => !$r['in'])));
        $names = $noName && $page ? BotcakePsid::whereIn('psid', $noName)->get(BotcakePsid::withPageId(['page', 'psid', 'fb_name']))
            ->filter(fn ($p) => $p->onPage($pageId, $page))->pluck('fb_name', 'psid') : collect();

        $list = [];
        foreach ($rows as $psid => $r) {
            $i = $r['in'] ? $lastIn[$r['in']->last_id] ?? null : null;
            $o = $r['out'] ? $lastOut[$r['out']->last_id] ?? null : null;
            $lastIsOut = $o && (!$i || $o->sent_at >= $i->received_at);
            $name = trim((string) ($i->name ?? $names[(string) $psid] ?? ''));
            $list[] = [
                'psid' => (string) $psid,
                'name' => $name !== '' ? $name : 'PSID …' . mb_substr((string) $psid, -4),
                'preview' => $lastIsOut ? ($o->kind === 'manual' ? 'You: ' : 'Bot: ') . self::outPreview((array) $o->content) : mb_substr((string) ($i->message ?? ''), 0, 120),
                'from' => $lastIsOut ? 'out' : 'in',
                'at' => self::iso($lastIsOut ? $o->sent_at : $i?->received_at),
                // Naghihintay ang customer: ang huli ay sa kanya, o ang huling sagot natin ay hindi naipadala.
                'waiting' => !$lastIsOut || $o->status !== 'sent',
                'human' => $r['human'],
            ];
        }

        return ['rows' => $list, 'counts' => $counts, 'total' => $total];
    }

    /**
     * Ang GROUP_LIMIT na customer na may pinakabagong row sa $query (page, window at ang mga filter ng row), pinakabago
     * muna, bawat isa ay may MAX(id) at MAX($at): ang parehong sagot ng dating GROUP BY psid ... ORDER BY MAX($at) DESC
     * LIMIT. Ang unang GROUP_LIMIT na magkakaibang psid kapag binasa ang mga row mula sa pinakabago ay sila ring may
     * pinakabagong MAX($at), kaya binabasa ang index (page_id, $at) pabalik nang paunti-unti (cursor ($at, id)) at humihinto
     * kapag sapat na, sa halip na i-group ang buong window. $keep: ang mga psid na pasok sa mga kondisyon ng filter
     * builder (pang-customer ang lahat), sinusuri minsan kada bagong customer sa isang row id nito.
     * @return Collection<string, object{psid: mixed, last_id: int, last_at: string}>
     */
    protected function latest($query, string $at, bool $intPsid, ?callable $keep): Collection
    {
        $found = $seen = [];
        $cursor = null;
        $chunk = $this->scanChunk;
        [$col, $id] = [DB::getQueryGrammar()->wrap($at), DB::getQueryGrammar()->wrap('id')];
        $index = $this->pageTimeIndex((clone $query)->toBase()->from, $at);
        do {
            $this->tick();
            $rows = (clone $query)->toBase()->when($index, fn ($w) => $w->forceIndex($index))->select(['id', 'psid', $at])
                ->when($cursor, fn ($w) => $w->where($at, '<=', $cursor[0])->whereRaw("NOT ({$col} = ? AND {$id} >= ?)", $cursor))
                ->orderByDesc($at)->orderByDesc('id')->limit($chunk)->get();
            $new = [];
            foreach ($rows as $r) {
                $p = (string) $r->psid;
                if (!isset($seen[$p])) $new[$p] = $seen[$p] = (int) $r->id;
            }
            if ($new && $keep) {
                $this->tick();
                $new = array_intersect_key($new, array_flip(array_map('strval', $keep(array_values($new))->all())));
            }
            foreach (array_keys($new) as $p) if (count($found) < self::GROUP_LIMIT) $found[] = (string) $p;
            $last = $rows->last();
            $cursor = $last ? [$last->{$at}, (int) $last->id] : null;
            $full = $rows->count() === $chunk;
            $chunk = min($chunk * 2, self::SCAN_CHUNK_MAX);
        } while ($full && count($found) < self::GROUP_LIMIT);
        if (!$found) return collect();

        // Ang eksaktong MAX(id) at MAX($at) ng mga nahanap lang (index (page_id, psid, $at)), gaya ng dating GROUP BY.
        $this->tick();
        $agg = (clone $query)->toBase()->whereIn('psid', $intPsid ? array_map('intval', $found) : $found)
            ->selectRaw("psid, MAX({$id}) AS last_id, MAX({$col}) AS last_at")->groupBy('psid')->limit(self::GROUP_LIMIT)->get()->keyBy(fn ($r) => (string) $r->psid);

        return collect($found)->mapWithKeys(fn ($p) => isset($agg[$p]) ? [$p => $agg[$p]] : []);
    }

    /**
     * Ang index (page_id, $at) ng table kung mayroon (naka-cache isang araw). Pinipilit ito ng scan: kung hindi, pinipili
     * ng MySQL ang index ng oras lang (received_at / sent_at) para sa malaking page, na bumabasa rin ng mga row ng ibang page.
     */
    private function pageTimeIndex(string $table, string $at): ?string
    {
        $name = "{$table}_page_id_{$at}_index";

        return Cache::remember('chatbot.inbox.index.' . $name, 86400, fn () => Schema::hasIndex($table, $name)) ? $name : null;
    }

    public const STATUSES = ['ordered', 'loop1', 'loop2', 'loop3', 'failed', 'phone'];

    /**
     * Alin sa mga customer na ito ang pasok sa bawat status (key = psid). Ordered: may chatbot_events type order sa window
     * (gaya ng Results). Loop: ang CHAT STATUS field. Failed: ang huling padala ng bot sa window ay pumalya. Phone: may GPT PHONE
     * NUMBER at hindi Ordered.
     * @param array<int, string> $psids
     * @return array<string, array<string, true>>
     */
    private function statusSets(int $pageId, array $psids, Carbon $since): array
    {
        $sets = array_fill_keys(self::STATUSES, []);
        $psids = array_values(array_filter($psids, 'ctype_digit'));
        $chatKey = ChatbotVars::norm('CHAT STATUS');
        $phoneKey = ChatbotVars::norm('GPT PHONE NUMBER');
        $phones = [];
        foreach (array_chunk($psids, 500) as $chunk) {
            $this->tick();
            $ids = array_map('intval', $chunk);
            if ($this->hasEvents()) {
                foreach (DB::table('chatbot_events')->where('page_id', $pageId)->whereIn('psid', $ids)->where('type', 'order')->where('created_at', '>=', $since)->distinct()->pluck('psid') as $p) $sets['ordered'][(string) $p] = true;
            }
            foreach (DB::table('chatbot_customer_values')->where('page_id', $pageId)->whereIn('psid', $ids)->whereIn('key', [$chatKey, $phoneKey])->get(['psid', 'key', 'value']) as $v) {
                if ($v->key === $phoneKey) {
                    if (trim((string) $v->value) !== '') $phones[(string) $v->psid] = true;
                } else {
                    $loop = preg_replace('/\s+/u', '', mb_strtolower((string) $v->value));
                    if (in_array($loop, ['loop1', 'loop2', 'loop3'], true)) $sets[$loop][(string) $v->psid] = true;
                }
            }
            $last = ChatbotReply::where('page_id', $pageId)->whereIn('psid', $ids)->where('kind', 'send')->where('sent_at', '>=', $since)
                ->selectRaw('MAX(id) AS last_id')->groupBy('psid')->limit(500)->pluck('last_id')->all();
            if ($last) foreach (ChatbotReply::where('page_id', $pageId)->whereIn('id', $last)->where('status', 'failed')->pluck('psid') as $p) $sets['failed'][(string) $p] = true;
        }
        $sets['phone'] = array_diff_key($phones, $sets['ordered']);

        return $sets;
    }

    private static function outPreview(array $content): string
    {
        foreach ($content as $m) if (($m['type'] ?? '') === 'text' && trim((string) ($m['text'] ?? '')) !== '') return mb_substr((string) $m['text'], 0, 120);

        return $content ? '[Photo]' : '';
    }

    /**
     * Ang usapan: ang pinakabagong 50 (o mas luma kaysa sa $before, o mas bago kaysa sa $after), sunod-sunod sa oras.
     * Ang cursor: {"in": id, "out": id, "ev": id, "at": oras}. Ang executed actions ay kasama lang kapag $events.
     */
    public function thread(string $pageId, string $psid, ?array $before = null, ?array $after = null, bool $events = false): array
    {
        $events = $events && $this->hasEvents();
        $inQ = fn () => BotcakeChat::active()->where('page_id', $pageId)->where('psid', $psid);
        $outQ = fn () => ChatbotReply::where('page_id', (int) $pageId)->where('psid', (int) $psid);
        // Ang echo (ChatEchoes) ay hindi executed action: hiwalay, ipinapakita bilang padala ng page.
        $evQ = fn () => DB::table('chatbot_events')->where('page_id', (int) $pageId)->where('psid', (int) $psid)->where('type', '<>', ChatEchoes::TYPE);
        $hasEcho = $this->hasEvents();
        $echoQ = fn () => DB::table('chatbot_events')->where('page_id', (int) $pageId)->where('psid', (int) $psid)->where('type', ChatEchoes::TYPE);

        if ($after !== null) {
            $in = $inQ()->where('id', '>', (int) ($after['in'] ?? 0))->orderBy('id')->limit(self::PAGE_SIZE)->get();
            $out = $outQ()->where('id', '>', (int) ($after['out'] ?? 0))->orderBy('id')->limit(self::PAGE_SIZE)->get();
            $ev = $events ? $evQ()->where('id', '>', (int) ($after['ev'] ?? 0))->orderBy('id')->limit(self::EVENT_LIMIT)->get() : collect();
            $echo = $hasEcho ? $echoQ()->where('id', '>', (int) ($after['echo'] ?? 0))->orderBy('id')->limit(self::PAGE_SIZE)->get() : collect();
            // Ang sagot ng Likha na naipakita na: para hindi maging pangalawang bubble ang echo nito.
            $shown = $echo->isEmpty() ? collect() : $outQ()->where('id', '<=', (int) ($after['out'] ?? 0))
                ->where('sent_at', '>=', Carbon::parse($echo->min('created_at'))->subSeconds(self::ECHO_MATCH_SECONDS))->get();
            $newer = ['in' => (int) ($in->max('id') ?? ($after['in'] ?? 0)), 'out' => (int) ($out->max('id') ?? ($after['out'] ?? 0)),
                'ev' => (int) ($ev->max('id') ?? ($after['ev'] ?? 0)), 'echo' => (int) ($echo->max('id') ?? ($after['echo'] ?? 0))];

            $items = $this->merge($in, $out, $ev);
            $this->echoes($items, $echo, $shown);

            return ['items' => array_map([self::class, 'strip'], $items), 'older' => null, 'newer' => $newer, 'has_older' => null];
        }

        $in = $inQ()->when($before, fn ($w) => $w->where('id', '<', (int) ($before['in'] ?? 0)))->orderByDesc('id')->limit(self::PAGE_SIZE + 1)->get();
        $out = $outQ()->when($before, fn ($w) => $w->where('id', '<', (int) ($before['out'] ?? 0)))->orderByDesc('id')->limit(self::PAGE_SIZE + 1)->get();
        $all = $this->merge($in, $out, collect());
        $hasOlder = count($all) > self::PAGE_SIZE;
        $items = array_slice($all, -self::PAGE_SIZE);
        $shownIn = array_filter($items, fn ($x) => $x['src'] === 'in');
        $shownOut = array_filter($items, fn ($x) => $x['src'] === 'out');
        $oldestAt = $items ? $items[0]['raw'] : null;

        // Ang mga event sa parehong saklaw ng oras: mula sa pinakalumang naipakita (o mula pa noong una kapag wala nang
        // mas luma) hanggang sa dating pinakaluma (kapag "Load older") o hanggang ngayon.
        // Ang pinakabagong event ay binabasa bago ang listahan: ang takbong naisulat sa pagitan ay lalabas pa sa polling.
        $evMax = !$before && $events ? (int) ($evQ()->max('id') ?? 0) : 0;
        $echoMax = !$before && $hasEcho ? (int) ($echoQ()->max('id') ?? 0) : 0;
        $range = fn ($q) => $q->when($hasOlder && $oldestAt, fn ($w) => $w->where('created_at', '>=', $oldestAt))
            ->when($before && !empty($before['at']), fn ($w) => $w->where('created_at', '<', Carbon::parse($before['at'])));
        $ev = $events ? $range($evQ())->orderByDesc('id')->limit(self::EVENT_LIMIT)->get() : collect();
        $echo = $hasEcho ? $range($echoQ())->orderByDesc('id')->limit(self::EVENT_LIMIT)->get() : collect();
        $items = array_values(array_merge($items, $this->merge(collect(), collect(), $ev)));
        $this->echoes($items, $echo, collect());
        usort($items, [self::class, 'order']);

        return [
            'items' => array_map([self::class, 'strip'], $items),
            // Ang mas luma: mula sa pinakalumang naipakita ng bawat table. Kapag walang naipakita ang isang table, ang lahat ng
        // nakuha rito ay mas luma pa, kaya kasama sila sa susunod (pinakamalaking id + 1); kung wala, ang dating cursor.
            'older' => ['in' => $shownIn ? min(array_column($shownIn, 'id')) : ($in->isNotEmpty() ? (int) $in->max('id') + 1 : (int) ($before['in'] ?? 0)),
                'out' => $shownOut ? min(array_column($shownOut, 'id')) : ($out->isNotEmpty() ? (int) $out->max('id') + 1 : (int) ($before['out'] ?? 0)),
                'at' => $oldestAt ? Carbon::parse($oldestAt)->toIso8601String() : ($before['at'] ?? null)],
            // Ang polling ng event ay mula sa pinakabagong event ng customer, hindi sa naipakita (para hindi bumalik ang mga luma).
            'newer' => $before ? null : ['in' => (int) ($in->max('id') ?? 0), 'out' => (int) ($out->max('id') ?? 0), 'ev' => $evMax, 'echo' => $echoMax],
            'has_older' => $hasOlder,
        ];
    }

    /**
     * Ang mga echo ng usapan (ChatEchoes): ang echo ng sagot ng Likha (parehong text, o larawan, sa loob ng
     * ECHO_MATCH_SECONDS) ay label lang ng sagot na iyon ("sender"); ang iba (Botcake, tao, ibang app) ay sariling padala ng
     * page. Ang echo ng sagot na naipakita na ($shown, sa polling) ay hindi na ipinapakita.
     */
    private function echoes(array &$items, Collection $echo, Collection $shown): void
    {
        if ($echo->isEmpty()) return;
        $sig = fn (array $messages) => array_map(fn ($m) => ($m['type'] ?? '') === 'image' ? 'image' : ChatEchoes::hash((string) ($m['text'] ?? '')), $messages);
        $outs = [];
        foreach ($items as $i => $x) {
            if ($x['src'] === 'out' && isset($x['messages']) && empty($x['echo'])) $outs[$i] = [Carbon::parse($x['raw'])->getTimestamp(), $sig($x['messages']), $x['via'] ?? null];
        }
        $known = $shown->map(fn ($r) => [Carbon::parse($r->sent_at)->getTimestamp(), $sig((array) $r->content), $r->via ?? (is_array($r->tags) ? ($r->tags['via'] ?? null) : null)])->all();
        foreach ($echo->sortBy('id') as $e) {
            $d = json_decode((string) $e->detail, true) ?: [];
            $at = Carbon::parse($e->created_at);
            // Ang echo mula sa ibang address ng forbeast gateway (GATEWAY_APP_IDS) ay forbeast din, may label ng address.
            [$sender, $label] = ChatEchoes::who($d);
            // Ang sagot ng Likha ay sa daan nito (via forbeast o botcake = ang app ng echo); ang lumang row na walang via: alinman.
            $fits = fn ($o) => abs($o[0] - $at->getTimestamp()) <= self::ECHO_MATCH_SECONDS && ($o[2] === null || $o[2] === $sender)
                && (in_array($d['hash'] ?? '', $o[1], true) || (($d['text'] ?? '') === '[Image]' && in_array('image', $o[1], true)));
            $i = collect($outs)->filter($fits)->keys()->first();
            if ($i !== null) {
                $items[$i]['sender'] ??= $label;
                continue;
            }
            if (collect($known)->contains($fits)) continue;
            $items[] = ['key' => 'echo-' . $e->id, 'src' => 'echo', 'id' => $e->id, 'side' => 'out', 'at' => self::iso($at), 'raw' => $at->format('Y-m-d H:i:s'),
                'status' => 'sent', 'error' => null, 'messages' => [['type' => 'text', 'text' => (string) ($d['text'] ?? '')]], 'manual' => false,
                'by' => $label, 'via' => null, 'sender' => $label, 'echo' => true];
        }
        usort($items, [self::class, 'order']);
    }

    private static function order(array $a, array $b): int
    {
        $rank = ['in' => 0, 'ev' => 1, 'out' => 2, 'echo' => 2];

        return [$a['raw'], $rank[$a['src']], $a['ord'] ?? $a['id']] <=> [$b['raw'], $rank[$b['src']], $b['ord'] ?? $b['id']];
    }

    private static function strip(array $x): array
    {
        unset($x['raw'], $x['ord']);

        return $x;
    }

    /** Pagsamahin ayon sa oras (papasok, saka event, saka palabas kapag pareho ang segundo). */
    private function merge(Collection $in, Collection $out, Collection $ev): array
    {
        $users = User::whereIn('id', $out->where('kind', 'manual')->pluck('user_id')->filter()->unique()->values())->pluck('name', 'id');
        $items = [];
        foreach ($in as $c) {
            $img = $c->message === ChatMessageCleaner::PHOTO ? ($c->payload['image_url'] ?? null) : null;
            $items[] = ['key' => 'in-' . $c->id, 'src' => 'in', 'id' => $c->id, 'side' => 'in', 'at' => self::iso($c->received_at), 'raw' => Carbon::parse($c->received_at)->format('Y-m-d H:i:s'),
                'text' => (string) $c->message, 'like' => $c->message === ChatMessageCleaner::LIKE,
                'image_url' => is_string($img) && preg_match('#^https?://#i', $img) ? $img : null,
                // Ang bot na naghatid: gateway = Forbeast, ang iba (default_reply, api) = Botcake.
                'via' => ChatbotProvider::via('', $c),
                // Hindi sinagot ng bot: attachment lang (ChatAttachments), ang uri.
                'ignored' => is_string($c->payload['_ignored'] ?? null) ? $c->payload['_ignored'] : null];
        }
        foreach ($out as $r) {
            $base = ['key' => 'out-' . $r->id, 'src' => 'out', 'id' => $r->id, 'at' => self::iso($r->sent_at), 'raw' => Carbon::parse($r->sent_at)->format('Y-m-d H:i:s'),
                'status' => $r->status, 'error' => $r->error];
            if ($r->kind === 'sheet') {
                $text = match ($r->status) { 'sent' => 'Order row written to sheet', 'failed' => 'Order row failed: ' . $r->error, default => 'Order row skipped: ' . $r->error };
                $items[] = $base + ['side' => 'system', 'text' => $text, 'link' => ChatbotSheet::rowLink((array) $r->content)];
                continue;
            }
            $messages = array_values(array_filter(array_map(fn ($m) => ($m['type'] ?? '') === 'image'
                ? (preg_match('#^https?://#i', (string) ($m['url'] ?? '')) ? ['type' => 'image', 'url' => (string) $m['url']] : null)
                : ['type' => 'text', 'text' => (string) ($m['text'] ?? '')], (array) $r->content)));
            // Spec 366: a message of another sender (a person, another app) is its own row, shown once with its label.
            if ($r->kind === 'echo') {
                $label = ChatEchoes::label((string) $r->sender, $r->route ?? null);
                $items[] = $base + ['side' => 'out', 'messages' => $messages, 'manual' => false, 'by' => $label, 'via' => null, 'sender' => $label, 'echo' => true,
                    'life' => ReplyLife::status($r)];
                continue;
            }
            // Spec 366: our reply that Meta echoed carries who sent it, as the old echo label did.
            $echoed = ChatbotReply::hasLife() && $r->echoed_at !== null
                ? ['sender' => ChatEchoes::label($r->via === ChatbotProvider::BOTCAKE ? 'botcake' : ($r->via === Gateways::INCEPXIONBOT ? Gateways::INCEPXIONBOT : Gateways::FORBEAST), $r->route)] : [];
            $items[] = $echoed + $base + ['side' => 'out', 'messages' => $messages, 'manual' => $r->kind === 'manual', 'life' => ReplyLife::status($r),
                'by' => $r->kind === 'manual' ? ($users[$r->user_id] ?? 'You') : 'Bot',
                // Ang bot na nagdala (via); ang lumang row na wala nito: ang via ng Results (tags), kung mayroon.
                'via' => $r->via ?? (is_array($r->tags) ? ($r->tags['via'] ?? null) : null)]
                // Ang address na dinaanan (hal. "Incepxion") kapag hindi ang default.
                + ChatbotProvider::viaLabelColumn($r->via, $r->route);
        }
        $flows = $ev->isEmpty() ? [] : ChatbotFlow::whereIn('id', $ev->pluck('flow_id')->filter()->unique()->values())->pluck('name', 'id')->all();
        foreach ($ev as $e) {
            $d = json_decode((string) $e->detail, true) ?: [];
            $line = fn (string $key, string $type, $at, float $ord, array $detail) => ['key' => $key, 'src' => 'ev', 'id' => $e->id, 'ord' => $ord, 'side' => 'event', 'type' => $type,
                'at' => self::iso($at), 'raw' => Carbon::parse($at)->format('Y-m-d H:i:s'), 'text' => ChatbotEvents::text($type, $e->node_id, $detail + ['flow' => $e->flow_id], $flows)];
            // Ang `run` (isang row kada takbo): ang dalawang linya gaya ng dating run_started at run_ended. Ang simula ay bago
            // ang mga event ng takbo ("events": ilan ang nauna rito sa iisang insert), ang dulo ay sa puwesto ng row.
            if ($e->type === 'run') {
                $items[] = $line('ev-' . $e->id . '-start', 'run_started', $d['started_at'] ?? $e->created_at, $e->id - (int) ($d['events'] ?? 0) - 0.5, ['reason' => $d['start'] ?? 'new']);
                $items[] = $line('ev-' . $e->id, 'run_ended', $e->created_at, $e->id, $d);
                continue;
            }
            $items[] = $line('ev-' . $e->id, $e->type, $e->created_at, $e->id, $d);
        }
        usort($items, [self::class, 'order']);

        return $items;
    }

    /** Ang huling mensahe ng customer sa page na ito (para sa 24 oras ng Messenger), o null. */
    public function lastIncomingAt(string $pageId, string $psid): ?Carbon
    {
        $at = BotcakeChat::active()->where('page_id', $pageId)->where('psid', $psid)->orderByDesc('id')->value('received_at');

        return $at ? Carbon::parse($at) : null;
    }

    public function insideWindow(string $pageId, string $psid): bool
    {
        $at = $this->lastIncomingAt($pageId, $psid);

        return $at !== null && $at->gt(now()->subHours(self::REPLY_WINDOW_HOURS));
    }

    /**
     * Ang panel ng customer: sino, ang lagay ng bot, ang mga field, ang mga botfield ng page, ang flow, at ang mga
     * seksyon gaya ng CBB (executed flows, error logs, media).
     */
    public function panel(string $pageId, string $page, string $psid): array
    {
        $first = BotcakeChat::active()->where('page_id', $pageId)->where('psid', $psid)->orderBy('id')->first(['name', 'payload', 'received_at']);
        $last = BotcakeChat::active()->where('page_id', $pageId)->where('psid', $psid)->orderByDesc('id')->first(['name', 'payload', 'received_at']);
        $record = BotcakePsid::where('psid', $psid)->get(BotcakePsid::withPageId(['page', 'fb_name', 'source', 'ad_id', 'first_seen_at', 'subscribed_at']))
            ->first(fn ($p) => $p->onPage($pageId, $page));
        $fields = new CustomerFields((int) $pageId, (int) $psid);
        $wait = (string) $fields->get(CustomerFields::WAIT);
        $values = $fields->fields();
        ksort($values);

        // Ang ad group ng customer (Ad-based na page): ang flow at mga value nito ang ipinapakita, gaya ng ginagamit ng takbo.
        $groups = app(AdGroups::class);
        $group = $groups->forCustomer($pageId, $psid, $page, false); // screen lang: walang tawag sa Meta
        $own = $group !== null ? ($groups->groups($page)[$group]['values'] ?? []) : [];
        $flowId = trim((string) $this->settings->get($page, ChatbotFields::PROVIDER, 'flow_id'));
        $flow = ctype_digit($own['flow_id'] ?? '') ? ChatbotFlow::find((int) $own['flow_id'], ['id', 'name']) : null; // na-delete: ang flow ng page
        $flow ??= ctype_digit($flowId) ? ChatbotFlow::find((int) $flowId, ['id', 'name']) : null;
        $botfields = [];
        $labels = array_column(app(ChatbotFields::class)->columns(), 'label', 'key');
        foreach ($this->settings->pageQuery($page)->where('provider', ChatbotFields::PROVIDER)->where('active', true)->orderBy('id')->get() as $s) {
            if (in_array($s->key, ChatbotFields::RESERVED, true) || $s->key === ShopDetails::KEY) continue; // ang lumang tina-type: hindi na binabasa
            $botfields[$s->key] = ['label' => $labels[$s->key] ?? $s->key, 'value' => (string) $s->plainValue()];
        }
        foreach ($own as $key => $value) {
            if (!in_array($key, ChatbotFields::RESERVED, true)) $botfields[$key] = ['label' => $labels[$key] ?? $key, 'value' => (string) $value];
        }
        $botfields[ShopDetails::KEY] = ['label' => $labels[ShopDetails::KEY] ?? ShopDetails::LABEL, 'value' => ShopDetails::build($page, array_map(fn ($b) => $b['value'], $botfields))];

        return [
            'name' => trim((string) ($last->name ?? $record->fb_name ?? '')) ?: 'PSID …' . mb_substr($psid, -4),
            'psid' => $psid,
            'ad_id' => $record->ad_id ?? ($last->payload['ad_id'] ?? ($first->payload['ad_id'] ?? null)),
            'source' => $record->source ?? null,
            'first_seen' => self::iso($record->first_seen_at ?? $record->subscribed_at ?? $first?->received_at),
            'chat_status' => $values['chat status'] ?? null,
            'waiting' => $wait !== '' ? 'Waiting for reply at step ' . (explode(':', $wait, 2)[1] ?? $wait) : null,
            'bot_paused' => $fields->get(CustomerFields::BOT_PAUSED) === '1',
            'fields' => array_map(fn ($k, $v) => ['key' => (string) $k, 'value' => $v], array_keys($values), $values),
            'botfields' => array_values($botfields),
            'flow' => $flow ? ['name' => $flow->name, 'url' => url('/chatbot/flows/' . $flow->id)] : null,
            'last_incoming' => self::iso($last?->received_at),
            'can_reply_window' => $this->insideWindow($pageId, $psid),
            'runs' => $this->runs($pageId, $psid),
            'errors' => $this->errors($pageId, $psid),
            'media' => $this->media($pageId, $psid),
        ] + $this->sequences($pageId, $psid);
    }

    /** Ang mga sequence ng customer (index (page_id, psid)) at ang lahat ng sequence para sa Subscribe. */
    private function sequences(string $pageId, string $psid): array
    {
        if (!Schema::hasTable('chatbot_sequence_subscriptions')) return ['sequences' => [], 'all_sequences' => []];
        $all = ChatbotSequence::ofCompany()->orderBy('name')->limit(500)->get(['id', 'name']);
        $mine = ChatbotSequenceSubscription::with('sequence:id,name')->where('page_id', (int) $pageId)->where('psid', (int) $psid)->limit(100)->get()
            ->map(fn ($s) => ['id' => (int) $s->sequence_id, 'name' => (string) ($s->sequence?->name ?? '#' . $s->sequence_id), 'status' => $s->status,
                'step' => (int) $s->current_step, 'next_send' => self::iso($s->next_send_at)])
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values()->all();

        return ['sequences' => $mine, 'all_sequences' => $all->map(fn ($s) => ['id' => $s->id, 'name' => $s->name])->all()];
    }

    /** Ang huling 20 takbo: oras, flow, ang dinaanan na mga step at ang resulta. */
    private function runs(string $pageId, string $psid): array
    {
        if (!$this->hasEvents()) return [];
        $ends = DB::table('chatbot_events')->where('page_id', (int) $pageId)->where('psid', (int) $psid)->whereIn('type', ['run', 'run_ended', 'skipped'])
            ->orderByDesc('id')->limit(20)->get();
        $flows = ChatbotFlow::whereIn('id', $ends->pluck('flow_id')->filter()->unique()->values())->pluck('name', 'id');

        return $ends->map(function ($e) use ($flows) {
            $d = json_decode((string) $e->detail, true) ?: [];
            return ['at' => self::iso($e->created_at), 'flow' => $flows[$e->flow_id] ?? null, 'path' => array_values((array) ($d['path'] ?? [])),
                'result' => $e->type === 'skipped' ? 'Skipped: ' . ($d['reason'] ?? '') : (string) ($d['reason'] ?? '')];
        })->values()->all();
    }

    /** Ang mga pumalyang padala at pumalyang AI step, pinakabago muna. */
    private function errors(string $pageId, string $psid): array
    {
        $sends = ChatbotReply::where('page_id', (int) $pageId)->where('psid', (int) $psid)->where('status', 'failed')->orderByDesc('id')->limit(20)
            ->get(['kind', 'error', 'sent_at'])->map(fn ($r) => ['at' => self::iso($r->sent_at), 'raw' => (string) $r->sent_at,
                'text' => ($r->kind === 'sheet' ? 'Sheet row failed: ' : 'Send failed: ') . $r->error]);
        $steps = !$this->hasEvents() ? collect() : DB::table('chatbot_events')->where('page_id', (int) $pageId)->where('psid', (int) $psid)->whereIn('type', ['ai', 'sequence'])->orderByDesc('id')->limit(50)->get()
            ->filter(fn ($e) => in_array('failed', [json_decode((string) $e->detail, true)['result'] ?? '', json_decode((string) $e->detail, true)['op'] ?? ''], true))
            ->map(fn ($e) => ['at' => self::iso($e->created_at), 'raw' => (string) $e->created_at, 'text' => ChatbotEvents::text($e->type, $e->node_id, json_decode((string) $e->detail, true) ?: [])]);

        // toBase: ang walang laman na Eloquent collection ay hindi puwedeng pagsamahin sa mga array.
        return $sends->toBase()->merge($steps)->sortByDesc('raw')->take(20)->map(fn ($x) => ['at' => $x['at'], 'text' => $x['text']])->values()->all();
    }

    /** Ang mga larawang ipinadala ng customer (payload.image_url ng [Photo]), pinakabago muna. */
    private function media(string $pageId, string $psid): array
    {
        return BotcakeChat::active()->where('page_id', $pageId)->where('psid', $psid)->where('message', ChatMessageCleaner::PHOTO)->orderByDesc('id')->limit(30)
            ->get(['payload', 'received_at'])->map(fn ($c) => ['url' => $c->payload['image_url'] ?? null, 'at' => self::iso($c->received_at)])
            ->filter(fn ($m) => is_string($m['url']) && preg_match('#^https?://#i', $m['url']))->values()->all();
    }
}
