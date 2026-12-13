<?php

namespace App\Services\Chatbot;

use App\Models\BotcakeChat;
use App\Support\Company;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * /chatbot/live: ang ginagawa ng bot ngayon, para sa scoreboard sa TV. Dalawang bahagi:
 * - ang mga bilang ngayong araw (Manila) at sa huling 5 minuto: mensahe, sagot na kumpirmado ng Meta (at ang naipadala
 *   pero hindi pa kumpirmado), follow-up (sequence), sagot ng AI at order; ang pumasok at lumabas kada bot, ang aktibong
 *   chat, ang average na reply time ng Forbeast at ang huling order; hanggang 10 segundo ang tanda, kada page filter;
 * - ang mga bagong event mula sa cursor na ipinadala ng page, kada pinagmulan: id ng botcake_chats (message), id ng
 *   chatbot_replies (follow_up), id ng chatbot_events na order (order), at (oras, id) ng kumpirmasyon ng Meta (confirmed)
 *   at ng sagot ng AI (ai), dahil ang dalawang iyon ay nangyayari pagkatapos maisulat ang row.
 * Ang event ay type, oras, pangalan ng page, id at bot lang: walang pangalan o mensahe ng customer. Bawat query ay may id o
 * oras na naka-index, sa huling 15 minuto lang; hanggang 200 event kada poll, ang sobra ay bilang lang ("+N more").
 *
 * Spec 368b: every count and event keeps the current company's pages (Company::scope on page_id; no clause with one
 * company), and the running totals are per company (Company::cacheSuffix: today's keys for the default company).
 */
class LiveFeed
{
    public const CACHE_SECONDS = 10;
    public const RECENT_SECONDS = 300;
    /** Ang event ay hinahanap sa mga row ng huling 15 minuto lang (ang lumang cursor ay hindi nagbabasa ng buong table). */
    public const WINDOW_SECONDS = 900;
    public const CAP = 200;
    /** Ang kumpirmasyon ng Meta at ang sagot ng AI ay ibinibigay kapag 5 segundo na ang lumipas mula sa oras nito. */
    public const LAG_SECONDS = 5;
    /** Ang id cursor ay hindi hihigit sa ganitong layo mula sa pinakamataas na id (mas marami kaysa sa 15 minuto ng anumang table). */
    public const MAX_ID_BACK = 20000;
    public const TYPES = ['message', 'confirmed', 'follow_up', 'ai', 'order'];
    /** Ang cursor ng bawat pinagmulan: id lang, o oras|id. */
    public const CURSORS = ['chat' => 'id', 'seq' => 'id', 'order' => 'id', 'ok' => 'moment', 'ai' => 'moment'];
    /** Ang mga bot sa scoreboard (ang pumasok at lumabas kada bot); ang hindi makilala ay unknown. */
    public const BOTS = [Gateways::FORBEAST, Gateways::INCEPXIONBOT, ChatbotProvider::BOTCAKE];
    /** Ang row na ganito na katanda ay naayos na: kasama sa running total, hindi na binibilang bawat poll. */
    public const SETTLE_SECONDS = 900;
    /** Ang hangganan ng naayos na bahagi ay sumusulong nang 10 minuto bawat hakbang. */
    public const BUCKET_SECONDS = 600;
    /** Ang naayos na bahagi ay binibilang ulit nang buo kada 30 minuto (ang huling kumpirmasyon at sagot ay maisasama). */
    public const RECOUNT_SECONDS = 1800;
    /** Ang notes ng bawat bot: ilang pinakabagong customer ang ipinapakita, at ilan ang itinatabi (para eksakto ang 4 na iyon). */
    public const NOTE_CUSTOMERS = 4;
    public const NOTE_KEEP = 30;
    /** Ilang encode ang sabay na binabasa ng encodes(). */
    private const LOAD = 500;
    /** Ang radar ng bawat bot: hanggang ganito karaming tuldok (ang pinakabago); ang eksaktong bilang ay nasa notes. */
    public const RADAR_CAP = 150;

    /** Ang mga order ng araw (mula sa listahan ng order-value ng huling refresh): id => page_id, psid, at, run, bot, amount. */
    private array $dayOrders = [];

    /** Ang page filter: page ID na digits lang, o null (lahat). */
    public static function page(array $q): ?string
    {
        $p = $q['page_id'] ?? null;

        return is_string($p) && ctype_digit($p) && strlen($p) <= 30 ? $p : null;
    }

    /** Ang bot filter: isa sa mga bot ng scoreboard, o null (lahat; pati ang "all" at ang hindi kilala). */
    public static function bot(array $q): ?string
    {
        $b = $q['bot'] ?? null;

        return is_string($b) && in_array($b, self::BOTS, true) ? $b : null;
    }

    /** Ang buong sagot ng endpoint: bilang, mga bagong event mula sa cursor, ilan pa ang hindi isinama, at ang bagong cursor. */
    public function feed(array $q): array
    {
        $page = self::page($q);
        $bot = self::bot($q);
        [$events, $more, $cursor] = $this->events($page, is_array($q['cursor'] ?? null) ? $q['cursor'] : [], $bot);

        return ['counts' => self::narrow($this->counts($page), $bot), 'events' => $events, 'more' => $more, 'cursor' => $cursor, 'now' => now()->format('H:i:s')];
    }

    /** Sa bot filter: ang pumasok at lumabas, at ang notes, ng napiling bot lang (ang iba ay 0 at walang customer); ang kabuuan ay sa page pa rin. */
    private static function narrow(array $counts, ?string $bot): array
    {
        if ($bot === null) return $counts;
        foreach (['in', 'out'] as $dir) {
            foreach ($counts['bots'][$dir] as $b => $n) if ($b !== $bot) $counts['bots'][$dir][$b] = 0;
        }
        foreach ($counts['notes'] ?? [] as $b => $note) {
            if ($b === $bot) continue;
            // Ang order ng hindi napiling bot ay "Other" na sa card ng vault, kaya tugma pa rin ang kada bot + other = kabuuan.
            if (isset($counts['order_split'])) $counts['order_split']['other'] += $note['orders'];
            $counts['notes'][$b] = self::noteZero($note['linked']);
        }
        foreach ($counts['radar'] ?? [] as $b => $dots) if ($b !== $bot) $counts['radar'][$b] = [];

        return $counts;
    }

    /** Ang walang laman na notes ng isang bot (ang hindi naka-link, o ang hindi napili sa bot filter). */
    private static function noteZero(bool $linked): array
    {
        return ['linked' => $linked, 'chatting' => 0, 'ai' => 0, 'avg' => null, 'orders' => 0, 'value' => 0, 'last' => null, 'customers' => []];
    }

    // â”€â”€ mga bilang â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€

    /**
     * Ang mga bilang ngayong araw at sa huling 5 minuto, kada page, iisa para sa lahat ng nanonood: sariwa nang 5 segundo;
     * mula 5 hanggang 10 ay ibinibigay pa ang luma habang kinukuwenta ang bago pagkatapos ng sagot (Cache::flexible), kaya
     * ang poll kada 5 segundo ay halos hindi naghihintay sa pagbilang; lampas 10 ay kinukuwenta muna.
     */
    public function counts(?string $page): array
    {
        return Cache::flexible('chatbot-live:v5:' . ($page ?? 'all') . Company::cacheSuffix(), [intdiv(self::CACHE_SECONDS, 2), self::CACHE_SECONDS], fn () => $this->buildCounts($page),
            ['seconds' => 15]); // ang lock ng refresh ay may expiry: ang namatay na worker ay hindi humaharang nang habambuhay
    }

    /**
     * Ang bilang ng araw = ang naayos nang bahagi (mula hatinggabi hanggang sa hangganan, 15 minuto o higit pa ang tanda;
     * running total na naka-cache, dinadagdagan lang ng mga bagong naayos na row) + ang buhay na bahagi (mula sa hangganan
     * hanggang ngayon, binibilang bawat refresh). Kaya ang bawat poll ay hindi nagbabasa ng buong araw. Ang naayos na bahagi
     * ay binibilang ulit nang buo kada 30 minuto, para ang kumpirmasyon na dumating nang lampas 15 minuto ay maisama rin.
     */
    private function buildCounts(?string $page): array
    {
        $now = now();
        $f = fn ($t) => $t->format('Y-m-d H:i:s');
        $start = $f($now->copy()->startOfDay());
        $end = $f($now->copy()->startOfDay()->addDay());
        $recent = $f($now->copy()->subSeconds(self::RECENT_SECONDS));
        // Ang naayos na bahagi ay lampas din sa standby window ng gateway watch: ang chat na itinataas o inuulit doon ay may lumang
        // received_at, kaya hindi pa ito dapat ituring na naayos habang puwede pang dumating ang ganoong row.
        $settle = max(self::SETTLE_SECONDS, (int) config('services.gateway.auto_switch.standby_minutes', 15) * 60 + 60);
        $edge = max($start, $f($now->copy()->setTimestamp(intdiv($now->getTimestamp() - $settle, self::BUCKET_SECONDS) * self::BUCKET_SECONDS)));

        $key = 'chatbot-live:settled:v3:' . ($page ?? 'all') . Company::cacheSuffix();
        $settled = Cache::get($key);
        if (!is_array($settled) || ($settled['day'] ?? null) !== $start || ($settled['to'] ?? '') > $edge || ($settled['full_at'] ?? 0) < $now->getTimestamp() - self::RECOUNT_SECONDS) {
            $settled = ['day' => $start, 'to' => $start, 'full_at' => $now->getTimestamp(), 'n' => self::tallyZero()];
        }
        if ($settled['to'] < $edge) {
            $settled['n'] = self::tallyAdd($settled['n'], $this->tally($page, $settled['to'], $edge, $settled['to'], $edge)['today']);
            $settled['to'] = $edge;
        }
        Cache::put($key, $settled, 86400);

        // Ang buhay na bahagi: ang ngayong araw ay mula sa hangganan; ang huling 5 minuto ay hindi pinuputol ng hatinggabi.
        $live = $this->tally($page, min($edge, $recent), $end, $edge, $recent);
        $day = self::tallyAdd($settled['n'], $live['today']);
        $pair = fn (string $k) => ['today' => $day[$k], 'recent' => $live['recent'][$k]];
        $sum = fn (string $k, string $part) => array_sum($part === 'today' ? $day[$k] : $live['recent'][$k]);

        // Ang order-value muna: ang mga order ng araw ang nagsasabi kung aling tuldok ng radar ang ginto.
        $orderValue = $this->orderValue($page, $start, $end, $recent);
        [$active, $chatting, $radar] = $this->active($page, $start, $recent, $end);
        $replyTime = app(MetaReplySpeed::class)->todayAverage($page);
        $linked = [Gateways::FORBEAST => Gateways::setUp(Gateways::FORBEAST), Gateways::INCEPXIONBOT => Gateways::setUp(Gateways::INCEPXIONBOT)];

        return [
            'messages' => ['today' => $sum('in', 'today'), 'recent' => $sum('in', 'recent')],
            'confirmed' => ['today' => $sum('out', 'today'), 'recent' => $sum('out', 'recent')],
            'unconfirmed' => $pair('unconfirmed'),
            'follow_ups' => $pair('follow_ups'),
            'ai' => $pair('ai'),
            // Ang sagot ng AI sa huling minuto, kada 10 segundo (pinakabago muna): ang hex ay may ilaw agad pagbukas ng page.
            'ai_minute' => $live['minute'],
            'orders' => $pair('orders'),
            // Kada bot: ang pumasok ayon sa gateway na naghatid, ang lumabas ayon sa chatbot_replies.via.
            'bots' => ['in' => $day['in'], 'out' => $day['out']],
            'active' => $active,
            'reply_time' => $replyTime,
            'last_order' => $this->lastOrder($page, $start, $end),
            'order_value' => $orderValue,
            'sequences' => $this->topSequences($day['seqs']),
            'linked' => $linked,
            'notes' => $this->notes($page, $start, $end, $settle, $linked + [ChatbotProvider::BOTCAKE => true], $chatting, $day['ai_bots'], $replyTime),
            // Ang order na walang bot sa screen at ang walang halaga, para ang kada bot + other = ang kabuuan sa card ng vault.
            'order_split' => $this->orderSplit($linked + [ChatbotProvider::BOTCAKE => true]),
            // Ang radar ng bawat bot: ang mga customer na nag-message sa huling 5 minuto; ang hindi naka-link ay walang tuldok.
            'radar' => array_map(fn ($bot) => ($linked + [ChatbotProvider::BOTCAKE => true])[$bot] ? ($radar[$bot] ?? []) : [], array_combine(self::BOTS, self::BOTS)),
            'as_of' => $now->format('H:i:s'),
        ];
    }

    /**
     * Ang notes ng bawat bot ngayong araw: ilang customer ang nag-message sa bot sa huling 5 minuto, ilang sagot ng AI (ang bot
     * ng chat na nagpatakbo nito), ang average na reply time (Forbeast lang ang may sukat), ang order at ang alam na halaga nito
     * (ang listahan ng order-value), ang huling ginawa ng bot, at ang 4 na pinakabagong customer nito na may pangalan at tag.
     * Ang hindi naka-link na bot ay walang laman.
     * @param array<string, bool> $linked
     * @param array<string, int> $chatting
     * @param array<string, int> $ai
     */
    private function notes(?string $page, string $start, string $end, int $settle, array $linked, array $chatting, array $ai, array $replyTime): array
    {
        $state = $this->customerState($page, $start, $end, $settle);
        $orders = $this->dayOrders;
        $pages = BotcakeChat::pageMap();
        $top = [];
        foreach (self::BOTS as $bot) {
            $list = $state['bots'][$bot] ?? [];
            uksort($list, fn ($a, $b) => [$list[$b], $a] <=> [$list[$a], $b]);
            $top[$bot] = array_slice($list, 0, self::NOTE_CUSTOMERS, true);
        }
        [$names, $aiLast] = $this->customerFacts($top, $start, $end, $pages);
        $ordered = [];
        foreach ($orders as $o) $ordered[$o['bot'] . '|' . $o['page_id'] . '|' . $o['psid']] = true;

        $out = [];
        foreach (self::BOTS as $bot) {
            if (!$linked[$bot]) {
                $out[$bot] = self::noteZero(false);
                continue;
            }
            $mine = array_filter($orders, fn ($o) => $o['bot'] === $bot);
            $last = $state['last'][$bot] ?? null;
            $customers = [];
            foreach ($top[$bot] as $key => $at) {
                $tag = isset($ordered[$bot . '|' . $key]) ? 'ORDERED' : (($aiLast[$bot . '|' . $key] ?? false) ? 'AI' : 'CHATTING');
                $customers[] = ['name' => $names[$key], 'tag' => $tag, 'at' => substr($at, 11, 5)];
            }
            $out[$bot] = [
                'linked' => true,
                'chatting' => $chatting[$bot] ?? 0,
                'ai' => $ai[$bot] ?? 0,
                'avg' => $bot === Gateways::FORBEAST ? $replyTime['seconds'] : null,
                'orders' => count($mine),
                'value' => self::number(array_sum(array_map(fn ($o) => (float) $o['amount'], $mine))),
                'last' => $last === null ? null : ['type' => $last['type'], 'page' => $pages[$last['page_id']] ?? 'Page ' . $last['page_id'], 'at' => substr($last['at'], 11, 5)],
                'customers' => $customers,
            ];
        }

        return $out;
    }

    /**
     * Ang mga customer ng bawat bot ngayong araw (page|psid => oras ng huling event) at ang huling ginawa ng bawat bot, naka-cache
     * kada page filter at araw. Bawat refresh ay binabasa lang ang mga row mula 16 minuto bago ang huling basa (ang event na
     * naisulat nang huli, gaya ng chat na itinaas mula sa standby), apat na naka-grupong query sa naka-index na oras: ang
     * mensahe (bot ng gateway na naghatid), ang naipadalang sagot o follow-up (via), ang order (detail.via) at ang sagot ng AI
     * (bot ng chat nito). Ang pagsasama ay ang pinakahuling oras kada customer; NOTE_KEEP lang kada bot ang itinatabi (ang 4
     * na pinakabago ay eksakto pa rin: ang natanggal ay may 30 na mas bago, at ang bagong event nito ay ibinabalik ito). Ang
     * unang basa ng araw (o kapag nawala ang cache) ay ang buong araw, minsan, gaya ng listahan ng order-value.
     * @return array{day: string, to: string, bots: array<string, array<string, string>>, last: array<string, array{type: string, page_id: string, at: string}>}
     */
    private function customerState(?string $page, string $start, string $end, int $settle): array
    {
        $key = 'chatbot-live:customers:v1:' . ($page ?? 'all') . Company::cacheSuffix();
        $s = Cache::get($key);
        $fresh = !is_array($s) || ($s['day'] ?? null) !== $start;
        if ($fresh) $s = ['day' => $start, 'to' => $start, 'bots' => [], 'last' => []];
        $since = $fresh ? $start : max($start, date('Y-m-d H:i:s', strtotime($s['to']) - $settle - 60));
        $pid = fn (Builder $q, string $col, bool $text = false) => Company::scope($page === null ? $q : $q->where($col, $text ? $page : (int) $page), $col, null, 'id');
        $g = DB::connection()->getQueryGrammar();
        $rows = [];

        // Ang mensahe: hindi ang standby na kopya at hindi ang pagbukas ng ad lang (spec 204).
        $via = self::chatVia();
        foreach ($pid(DB::table('botcake_chats'), 'page_id', true)->where('received_at', '>=', $since)->where('received_at', '<', $end)->whereNull('payload->_standby')
            ->whereNull('payload->' . ChatbotInbound::AD_OPEN)
            ->selectRaw($via . ' AS bot, page_id, psid, MAX(received_at) AS at')->groupByRaw($via . ', page_id, psid')->get() as $r) $rows[] = [$r, 'message'];

        $seq = 'CASE WHEN sequence_id IS NULL THEN 0 ELSE 1 END';
        foreach ($pid(DB::table('chatbot_replies'), 'page_id')->where('sent_at', '>=', $since)->where('sent_at', '<', $end)->where('kind', 'send')
            ->whereIn('status', SendStatus::DELIVERED)->whereIn('via', self::BOTS)
            ->selectRaw("via AS bot, page_id, psid, {$seq} AS seq, MAX(sent_at) AS at")->groupByRaw("via, page_id, psid, {$seq}")->get() as $r) $rows[] = [$r, $r->seq ? 'follow_up' : 'reply'];

        $ov = $g->wrap('detail->via');
        foreach ($pid(DB::table('chatbot_events'), 'page_id')->where('type', 'order')->where('created_at', '>=', $since)->where('created_at', '<', $end)
            ->selectRaw("{$ov} AS bot, page_id, psid, MAX(created_at) AS at")->groupByRaw("{$ov}, page_id, psid")->get() as $r) $rows[] = [$r, 'order'];

        $cv = self::chatVia('c.');
        $aiLo = date('Y-m-d H:i:s', strtotime($since) - self::WINDOW_SECONDS);
        foreach ($pid(DB::table('chatbot_ai_requests as a'), 'a.page_id')->join('botcake_chats as c', 'c.id', '=', 'a.chat_id')
            ->where('a.created_at', '>=', $aiLo)->where('a.created_at', '<', $end)->where('a.answered_at', '>=', $since)->whereNull('a.error')
            ->where('a.model', '<>', \App\Services\OrderEncode\FlowEncode::MODEL)
            ->selectRaw("{$cv} AS bot, a.page_id AS page_id, a.psid AS psid, MAX(a.answered_at) AS at")->groupByRaw("{$cv}, a.page_id, a.psid")->get() as $r) $rows[] = [$r, 'ai'];

        foreach ($rows as [$r, $type]) {
            // Walang PSID (sirang row): hindi customer na maipapakita.
            if (!in_array($r->bot, self::BOTS, true) || $r->at === null || (string) $r->psid === '' || (string) $r->page_id === '') continue;
            $at = substr((string) $r->at, 0, 19);
            $k = (string) $r->page_id . '|' . (string) $r->psid;
            if ($at > ($s['bots'][$r->bot][$k] ?? '')) $s['bots'][$r->bot][$k] = $at;
            if ($at > ($s['last'][$r->bot]['at'] ?? '')) $s['last'][$r->bot] = ['type' => $type, 'page_id' => (string) $r->page_id, 'at' => $at];
        }
        foreach ($s['bots'] as $b => $list) {
            arsort($list);
            $s['bots'][$b] = array_slice($list, 0, self::NOTE_KEEP, true);
        }
        $s['to'] = now()->format('Y-m-d H:i:s');
        Cache::put($key, $s, 86400);

        return $s;
    }

    /**
     * Ang pangalan ng bawat customer sa listahan at kung sagot ng AI ang huling sagot ng bawat bot sa kanila, sa ilang basa para
     * sa lahat (hindi kada customer). Ang pangalan: ang pinakabagong may laman na botcake_chats.name ngayong araw (isinusulat sa
     * bawat mensahe: ang full name mula sa Botcake, o ang mula sa botcake_psids / naunang chat sa gateway); kung wala, ang
     * fb_name sa botcake_psids ng parehong page (gaya ng gateway); kung wala pa rin, "Customer · <page>" (hindi kailanman ang
     * PSID). Ang sagot ng AI: ang huling naipadalang sagot ng bot ngayong araw ay may "ai_text" (ang marka ng mensaheng gawa sa
     * sagot ng AI, sa ating talaan lang).
     * @param array<string, array<string, string>> $top bot => page|psid => oras
     * @return array{0: array<string, string>, 1: array<string, bool>}
     */
    private function customerFacts(array $top, string $start, string $end, array $pages): array
    {
        $keys = [];
        foreach ($top as $list) foreach ($list as $k => $at) $keys[$k] = explode('|', $k, 2);
        if (!$keys) return [[], []];
        $pageIds = array_values(array_unique(array_column($keys, 0)));
        $psids = array_values(array_unique(array_column($keys, 1)));

        $names = [];
        foreach (DB::table('botcake_chats')->whereIn('page_id', $pageIds)->whereIn('psid', $psids)->where('received_at', '>=', $start)->where('received_at', '<', $end)
            ->whereNotNull('name')->where('name', '<>', '')->orderBy('id')->get(['page_id', 'psid', 'name']) as $r) {
            $k = $r->page_id . '|' . $r->psid;
            if (isset($keys[$k]) && ($short = self::shortName($r->name)) !== null) $names[$k] = $short;
        }
        $settings = app(\App\Services\PageSettings::class);
        $unnamed = array_diff_key($keys, $names);
        $known = [];
        // Ang row na may page id ay sa page id lang hinahanap; ang wala pa ay sa pangalan ng page (gaya ng dati). Lahat ng
        // column: kasama ang page_id kapag mayroon na, nang walang dagdag na tanong sa schema kada poll.
        foreach (DB::table('botcake_psids')->whereIn('psid', array_values(array_unique(array_column($unnamed, 1))))->where('fb_name', '<>', '')->orderBy('id')
            ->get() as $r) {
            $own = trim((string) ($r->page_id ?? ''));
            $known[($own !== '' ? 'id:' . $own : 'name:' . $settings->pageKey((string) $r->page)) . '|' . $r->psid] = (string) self::shortName($r->fb_name);
        }
        foreach ($unnamed as $k => [$pageId, $psid]) {
            $pageName = $pages[$pageId] ?? null;
            $names[$k] = ($known['id:' . $pageId . '|' . $psid] ?? ($pageName !== null ? ($known['name:' . $settings->pageKey($pageName) . '|' . $psid] ?? '') : ''))
                ?: 'Customer · ' . mb_strimwidth($pageName ?? 'Page ' . $pageId, 0, 18, '…');
        }

        $lastIds = DB::table('chatbot_replies')->whereIn('page_id', array_map('intval', $pageIds))->whereIn('psid', array_map('intval', $psids))
            ->where('sent_at', '>=', $start)->where('sent_at', '<', $end)->where('kind', 'send')->whereIn('status', SendStatus::DELIVERED)->whereIn('via', self::BOTS)
            ->groupBy('via', 'page_id', 'psid')->selectRaw('via, page_id, psid, MAX(id) AS id')->get();
        $content = DB::getDriverName() === 'pgsql' ? 'CAST(content AS TEXT)' : 'content';
        $isAi = DB::table('chatbot_replies')->whereIn('id', $lastIds->pluck('id')->map(fn ($v) => (int) $v)->all())
            ->selectRaw("id, CASE WHEN {$content} LIKE ? THEN 1 ELSE 0 END AS ai", ['%"ai_text"%'])->pluck('ai', 'id');
        $aiLast = [];
        foreach ($lastIds as $r) $aiLast[$r->via . '|' . $r->page_id . '|' . $r->psid] = (int) ($isAi[$r->id] ?? 0) === 1;

        return [$names, $aiLast];
    }

    /** Ang walang laman na bilang: kada bot ang pumasok at lumabas, at ang iba ay isang numero. */
    private static function tallyZero(): array
    {
        $bots = array_fill_keys([...self::BOTS, 'unknown'], 0);

        return ['in' => $bots, 'out' => $bots, 'unconfirmed' => 0, 'follow_ups' => 0, 'ai' => 0, 'orders' => 0, 'seqs' => [], 'ai_bots' => $bots];
    }

    private static function tallyAdd(array $a, array $b): array
    {
        foreach ($b as $k => $v) {
            if (is_array($v)) foreach ($v as $bot => $n) $a[$k][$bot] = ($a[$k][$bot] ?? 0) + $n;
            else $a[$k] += $v;
        }

        return $a;
    }

    /**
     * Ang mga row ng [$lo, $hi) ayon sa naka-index na oras ng bawat table, binilang sa dalawang marka: ang may oras na >=
     * $today (ang bahagi ng araw) at >= $recent (ang huling 5 minuto; ang sagot ng AI ay ayon sa oras ng sagot, kaya mas
     * maaga ang simula ng range nito). $hi ay ang dulo ng araw o ang hangganan ng naayos na bahagi.
     * @return array{today: array, recent: array}
     */
    private function tally(?string $page, string $lo, string $hi, string $today, string $recent): array
    {
        $out = ['today' => self::tallyZero(), 'recent' => self::tallyZero()];
        $int = fn ($v) => (int) ($v ?? 0);
        $marks = fn (string $col) => [sprintf('SUM(CASE WHEN %s >= ? THEN 1 ELSE 0 END) AS today, SUM(CASE WHEN %1$s >= ? THEN 1 ELSE 0 END) AS recent', $col), [$today, $recent]];
        $bot = fn ($v) => in_array($v, self::BOTS, true) ? $v : 'unknown';

        // Ang pumasok: hindi ang standby na kopya at hindi ang pagbukas ng ad (hindi mensahe); ang bot ay ang marka ng gateway na naghatid (chatVia).
        [$sql, $bind] = $marks('received_at');
        foreach (Company::scope(DB::table('botcake_chats'), 'page_id', null, 'id')->where('received_at', '>=', $lo)->where('received_at', '<', $hi)->whereNull('payload->_standby')->whereNull('payload->' . ChatbotInbound::AD_OPEN)
            ->when($page !== null, fn ($q) => $q->where('page_id', $page))
            ->selectRaw(self::chatVia() . ' AS bot, ' . $sql, $bind)->groupByRaw(self::chatVia())->get() as $r) {
            $out['today']['in'][$bot($r->bot)] += $int($r->today);
            $out['recent']['in'][$bot($r->bot)] += $int($r->recent);
        }

        // Ang sagot ng bot (hindi sequence) na kumpirmado ng Meta (confirmed_status sent/partial na may oras: ang Botcake ay
        // kumpirmado na sa padala, ang Forbeast at Incepxionbot ay sa send_status), ang naipadala pero hinihintay pa ang
        // kumpirmasyon, at ang naipadalang sequence step (follow-up). Ayon sa sent_at (naka-index), kada via.
        $delivered = "status IN ('" . implode("','", SendStatus::DELIVERED) . "')";
        $conds = [
            'out' => "sequence_id IS NULL AND {$delivered} AND confirmed_status IN ('" . implode("','", SendStatus::DELIVERED) . "') AND confirmed_at IS NOT NULL",
            'unconfirmed' => "sequence_id IS NULL AND {$delivered} AND confirmed_status IS NULL",
            'follow_ups' => "sequence_id IS NOT NULL AND {$delivered}",
        ];
        // Ang lumabas kada bot ay isang SUM kada bot (walang GROUP BY): ang range ng sent_at ang laging basa, hindi ang index
        // na nagsisimula sa via.
        $known = "'" . implode("','", self::BOTS) . "'";
        $cols = ['unconfirmed' => $conds['unconfirmed'], 'follow_ups' => $conds['follow_ups']];
        foreach (self::BOTS as $b) $cols['out_' . $b] = $conds['out'] . " AND via = '{$b}'";
        $cols['out_unknown'] = $conds['out'] . " AND (via IS NULL OR via NOT IN ({$known}))";
        $sql = [];
        $bind = [];
        foreach ($cols as $k => $cond) {
            $sql[] = "SUM(CASE WHEN {$cond} AND sent_at >= ? THEN 1 ELSE 0 END) AS {$k}_today, SUM(CASE WHEN {$cond} AND sent_at >= ? THEN 1 ELSE 0 END) AS {$k}_recent";
            array_push($bind, $today, $recent);
        }
        $r = Company::scope(DB::table('chatbot_replies'), 'page_id', null, 'id')->where('kind', 'send')->where('sent_at', '>=', $lo)->where('sent_at', '<', $hi)
            ->when($page !== null, fn ($q) => $q->where('page_id', (int) $page))->selectRaw(implode(', ', $sql), $bind)->first();
        foreach (['today', 'recent'] as $part) {
            foreach ([...self::BOTS, 'unknown'] as $b) $out[$part]['out'][$b] = $int($r->{'out_' . $b . '_' . $part});
            $out[$part]['unconfirmed'] = $int($r->{'unconfirmed_' . $part});
            $out[$part]['follow_ups'] = $int($r->{'follow_ups_' . $part});
        }

        // Ang follow-up kada sequence (para sa top 3 ng araw): isang naka-grupong basa ng parehong range ng sent_at.
        foreach (Company::scope(DB::table('chatbot_replies'), 'page_id', null, 'id')->where('kind', 'send')->where('sent_at', '>=', $lo)->where('sent_at', '<', $hi)->whereNotNull('sequence_id')
            ->whereIn('status', SendStatus::DELIVERED)->when($page !== null, fn ($q) => $q->where('page_id', (int) $page))
            ->selectRaw('sequence_id, SUM(CASE WHEN sent_at >= ? THEN 1 ELSE 0 END) AS today', [$today])->groupBy('sequence_id')->get() as $s) {
            if ($int($s->today) > 0) $out['today']['seqs'][(int) $s->sequence_id] = $int($s->today);
        }

        // Ang sagot ng AI: ang tawag na may sagot (answered_at, walang error), hindi ang hinihintay ng Encode order. Ang
        // araw ayon sa created_at (naka-index); ang huling 5 minuto ayon sa oras ng sagot (kasama ang tawag na hanggang 15
        // minuto bago nito ginawa). Kada bot: ang bot ng chat na nagpatakbo ng AI (primary key ng botcake_chats; walang chat = unknown).
        $aiLo = $recent < $hi ? min($lo, date('Y-m-d H:i:s', strtotime($recent) - self::WINDOW_SECONDS)) : $lo;
        $cv = self::chatVia('c.');
        // Ang huling minuto sa anim na hati ng 10 segundo (m0 = pinakabago), sa parehong query: ang hex ng AI ay may ilaw agad
        // pagbukas ng page (bago pa ang unang event), walang dagdag na query. Nagsisimula LAG_SECONDS bago ngayon: ang mas bago
        // ay darating bilang event sa unang poll (ang cursor ng AI), kaya hindi dalawang beses umiilaw.
        $nowTs = strtotime($recent) + self::RECENT_SECONDS - self::LAG_SECONDS;
        $mSql = $mBind = [];
        for ($i = 0; $i < 6; $i++) {
            $mSql[] = "SUM(CASE WHEN a.answered_at >= ? AND a.answered_at < ? THEN 1 ELSE 0 END) AS m{$i}";
            array_push($mBind, date('Y-m-d H:i:s', $nowTs - 10 * ($i + 1)), date('Y-m-d H:i:s', $nowTs - 10 * $i));
        }
        $out['minute'] = array_fill(0, 6, 0);
        foreach (Company::scope(DB::table('chatbot_ai_requests as a'), 'a.page_id', null, 'id')->leftJoin('botcake_chats as c', 'c.id', '=', 'a.chat_id')
            ->where('a.created_at', '>=', $aiLo)->where('a.created_at', '<', $hi)->whereNotNull('a.answered_at')->whereNull('a.error')
            ->where('a.model', '<>', \App\Services\OrderEncode\FlowEncode::MODEL)->when($page !== null, fn ($q) => $q->where('a.page_id', (int) $page))
            ->selectRaw("{$cv} AS bot, SUM(CASE WHEN a.created_at >= ? THEN 1 ELSE 0 END) AS today, SUM(CASE WHEN a.answered_at >= ? THEN 1 ELSE 0 END) AS recent, "
                . implode(', ', $mSql), [$today, $recent, ...$mBind])
            ->groupByRaw($cv)->get() as $a) {
            $out['today']['ai'] += $int($a->today);
            $out['recent']['ai'] += $int($a->recent);
            $out['today']['ai_bots'][$bot($a->bot)] += $int($a->today);
            for ($i = 0; $i < 6; $i++) $out['minute'][$i] += $int($a->{'m' . $i});
        }

        // Ang order na naitala ng bot ("Counts as an order"), gaya ng Results at Bot Health.
        [$sql, $bind] = $marks('created_at');
        $o = Company::scope(DB::table('chatbot_events'), 'page_id', null, 'id')->where('type', 'order')->where('created_at', '>=', $lo)->where('created_at', '<', $hi)
            ->when($page !== null, fn ($q) => $q->where('page_id', (int) $page))->selectRaw($sql, $bind)->first();
        $out['today']['orders'] = $int($o->today);
        $out['recent']['orders'] = $int($o->recent);

        return $out;
    }

    /**
     * Ang bot na naghatid ng chat, bilang SQL: ang marka (payload._via, mula nang itinatala ito); ang mas lumang row ay ayon
     * sa dating payload (ang galing sa gateway ay may source, at ang galing sa Incepxionbot ay may gateway; ang iba ay
     * Botcake, ang parehong tuntunin ng ChatbotProvider at ResponseSpeed); walang payload = unknown. Laravel ang bahala sa
     * JSON path ng mysql, pgsql at sqlite.
     */
    private static function chatVia(string $t = ''): string
    {
        $g = DB::connection()->getQueryGrammar();
        [$via, $source, $gateway, $payload] = [$g->wrap($t . 'payload->_via'), $g->wrap($t . 'payload->source'), $g->wrap($t . 'payload->gateway'), $g->wrap($t . 'payload')];
        $known = "'" . implode("','", self::BOTS) . "'";

        return "(CASE WHEN {$via} IN ({$known}) THEN {$via} WHEN {$source} = 'gateway' THEN (CASE WHEN {$gateway} = '" . Gateways::INCEPXIONBOT . "' THEN '"
            . Gateways::INCEPXIONBOT . "' ELSE '" . Gateways::FORBEAST . "' END) WHEN {$payload} IS NOT NULL THEN '" . ChatbotProvider::BOTCAKE . "' ELSE 'unknown' END)";
    }

    /**
     * Ang aktibong chat at ang radar: ilang customer (page + PSID) ang nag-message sa huling 5 minuto (hindi ang pagbukas ng ad
     * lang, spec 204; hindi rin ito mensahe sa tanong kung bago siya), kada bot (ang customer na
     * dumaan sa dalawang bot ay nasa dalawa, pero isa lang sa kabuuan), at ang bawat isa bilang tuldok ng radar ng bot. Iisang
     * naka-grupong basa pa rin, kahit ilan ang customer: kada customer ang oras ng huling mensahe, isang pangalan, kung may
     * sagot ng AI sa kanya sa huling 5 minuto, at kung bago siya ngayong araw (walang mensahe bago ang 5 minuto). Ang dalawang
     * huli ay EXISTS sa naka-index na (page_id, psid) ng chatbot_ai_requests at (page_id, psid, received_at) ng botcake_chats.
     * Ginto (order) ang customer na may order ng parehong bot ngayong araw (ang listahan ng order-value).
     * @return array{0: int, 1: array<string, int>, 2: array<string, array<int, array{k: string, ago: int, s: string, new: bool, name: ?string}>>}
     */
    private function active(?string $page, string $start, string $recent, string $end): array
    {
        $g = DB::connection()->getQueryGrammar();
        $via = self::chatVia('c.');
        // Ang page_id at psid ng chatbot_ai_requests ay numero, ang sa botcake_chats ay text: cast para magamit ang index.
        $int = fn (string $col) => match (DB::getDriverName()) {
            'pgsql' => "CAST({$col} AS BIGINT)", 'mysql', 'mariadb' => "CAST({$col} AS UNSIGNED)", default => "CAST({$col} AS INTEGER)",
        };
        $ai = "CASE WHEN EXISTS (SELECT 1 FROM chatbot_ai_requests a WHERE a.page_id = {$int('c.page_id')} AND a.psid = {$int('c.psid')}"
            . ' AND a.answered_at >= ? AND a.error IS NULL AND a.model <> ?) THEN 1 ELSE 0 END';
        $new = "CASE WHEN EXISTS (SELECT 1 FROM botcake_chats p WHERE p.page_id = c.page_id AND p.psid = c.psid AND p.received_at >= ? AND p.received_at < ?"
            . ' AND ' . $g->wrap('p.payload->_standby') . ' IS NULL AND ' . $g->wrap('p.payload->' . ChatbotInbound::AD_OPEN) . ' IS NULL) THEN 0 ELSE 1 END';
        $ordered = [];
        foreach ($this->dayOrders as $o) if ($o['bot'] !== null) $ordered[$o['bot'] . '|' . $o['page_id'] . '|' . $o['psid']] = true;
        $now = now()->getTimestamp();
        $all = [];
        $bots = [];
        $radar = [];
        foreach (Company::scope(DB::table('botcake_chats as c'), 'c.page_id', null, 'id')->where('c.received_at', '>=', $recent)->where('c.received_at', '<', $end)->whereNull('c.payload->_standby')
            ->whereNull('c.payload->' . ChatbotInbound::AD_OPEN)
            ->when($page !== null, fn ($q) => $q->where('c.page_id', $page))
            ->selectRaw("{$via} AS bot, c.page_id AS page_id, c.psid AS psid, MAX(c.received_at) AS at, MAX(c.name) AS name, {$ai} AS ai, {$new} AS fresh",
                [$recent, \App\Services\OrderEncode\FlowEncode::MODEL, $start, $recent])
            ->groupByRaw("{$via}, c.page_id, c.psid")->get() as $r) {
            $all[$r->page_id . '|' . $r->psid] = true;
            $bots[$r->bot] = ($bots[$r->bot] ?? 0) + 1;
            // Walang PSID (sirang row): binibilang, pero hindi tuldok.
            if (!in_array($r->bot, self::BOTS, true) || (string) $r->psid === '' || (string) $r->page_id === '') continue;
            $fresh = (int) $r->fresh === 1;
            $radar[$r->bot][] = ['k' => self::customerKey((string) $r->page_id, (string) $r->psid), 'ago' => max(0, $now - strtotime(substr((string) $r->at, 0, 19))),
                's' => isset($ordered[$r->bot . '|' . $r->page_id . '|' . $r->psid]) ? 'order' : ((int) $r->ai === 1 ? 'ai' : 'chat'),
                'new' => $fresh, 'name' => $fresh ? self::shortName($r->name) : null];
        }
        foreach ($radar as $b => $dots) {
            usort($dots, fn ($x, $y) => [$x['ago'], $x['k']] <=> [$y['ago'], $y['k']]);
            $radar[$b] = array_slice($dots, 0, self::RADAR_CAP);
        }

        return [count($all), $bots, $radar];
    }

    /** Ang tanda ng customer sa radar: hindi PSID, hindi maibabalik sa PSID (HMAC ng app key), pero pareho bawat poll. */
    private static function customerKey(string $pageId, string $psid): string
    {
        return substr(hash_hmac('sha256', $pageId . '|' . $psid, (string) config('app.key')), 0, 12);
    }

    /**
     * Ang pangalan sa TV: unang pangalan at inisyal ng huling salita ("Maria Dela Cruz" → "Maria C."); walang laman = null.
     * Ang tag (hal. <b>) ay tinatanggal muna; ang iba ay text pa rin (textContent / fillText lang sa page).
     */
    private static function shortName(mixed $name): ?string
    {
        $words = preg_split('/\s+/u', trim(strip_tags((string) $name)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (!$words) return null;
        $first = mb_strimwidth($words[0], 0, 16, '…');

        return count($words) > 1 ? $first . ' ' . mb_strtoupper(mb_substr(end($words), 0, 1)) . '.' : $first;
    }

    /** Ang huling order ngayong araw: page, oras (HH:MM) at bot. Walang halaga ang order ng bot, kaya wala rito. */
    private function lastOrder(?string $page, string $start, string $end): ?array
    {
        $o = Company::scope(DB::table('chatbot_events'), 'page_id', null, 'id')->where('type', 'order')->where('created_at', '>=', $start)->where('created_at', '<', $end)
            ->when($page !== null, fn ($q) => $q->where('page_id', (int) $page))
            ->orderByDesc('created_at')->orderByDesc('id')->first(['page_id', 'created_at', 'detail->via as bot']);
        if ($o === null) return null;

        return ['page' => BotcakeChat::pageMap()[(string) $o->page_id] ?? 'Page ' . $o->page_id, 'at' => substr((string) $o->created_at, 11, 5),
            'bot' => in_array($o->bot, self::BOTS, true) ? $o->bot : null];
    }

    /** Ang top 3 na sequence ngayong araw ayon sa naipadalang follow-up (pangalan at bilang); ang kulang sa 3 ay kung ano ang meron. */
    private function topSequences(array $seqs): array
    {
        if (!$seqs) return [];
        $names = Schema::hasTable('chatbot_sequences') ? DB::table('chatbot_sequences')->whereIn('id', array_keys($seqs))->pluck('name', 'id')->all() : [];
        $list = [];
        foreach ($seqs as $id => $n) $list[] = ['name' => (string) ($names[$id] ?? 'Sequence #' . $id), 'n' => $n];
        usort($list, fn ($a, $b) => [$b['n'], $a['name']] <=> [$a['n'], $b['name']]);

        return array_slice($list, 0, 3);
    }

    /**
     * Ang kabuuang halaga ng order ngayong araw at sa huling 5 minuto: ang alam na halaga lang ng bawat order event. Ang
     * mga order ng araw ay itinatabi (kada page filter) kasama ang halaga nito; bawat refresh ay binabasa lang ang order ng
     * huling 15 minuto (ang bago, pati ang naisulat nang huli) at hinahanapan ulit ng halaga ang wala pa, sa isang basa. Ang
     * may halaga na ay hindi na binabago, kaya iisang beses lang nabibilang ang bawat order.
     */
    private function orderValue(?string $page, string $start, string $end, string $recent): array
    {
        // Ang bot ng order (detail.via) ay itinatabi rin: ang order at halaga kada bot sa notes, at ang tag na ORDERED.
        // Binabasa mula 15 minuto bago ang huling basa (to), hindi bago ngayon: kapag walang nanonood nang higit sa 15 minuto, ang
        // mga order sa pagitan ay naiiwan noon sa listahan (nasa kabuuan, pero wala sa kahit anong bot at sa piso). v3: ang lumang
        // listahan na may butas ay binubuo ulit.
        $key = 'chatbot-live:order-value:v3:' . ($page ?? 'all') . Company::cacheSuffix();
        $s = Cache::get($key);
        $fresh = !is_array($s) || ($s['day'] ?? null) !== $start || !isset($s['to']);
        if ($fresh) $s = ['day' => $start, 'to' => $start, 'orders' => []];
        $since = $fresh ? $start : max($start, date('Y-m-d H:i:s', strtotime($s['to']) - self::WINDOW_SECONDS));
        $s['to'] = now()->format('Y-m-d H:i:s');
        foreach (Company::scope(DB::table('chatbot_events'), 'page_id', null, 'id')->where('type', 'order')->where('created_at', '>=', $since)->where('created_at', '<', $end)
            ->when($page !== null, fn ($q) => $q->where('page_id', (int) $page))->get(['id', 'page_id', 'psid', 'created_at as at', 'detail->run as run', 'detail->via as bot']) as $o) {
            $s['orders'][(int) $o->id] ??= ['page_id' => (string) $o->page_id, 'psid' => (string) $o->psid, 'at' => (string) $o->at, 'run' => $o->run,
                'bot' => in_array($o->bot, self::BOTS, true) ? $o->bot : null, 'amount' => null];
        }
        $open = array_filter($s['orders'], fn ($o) => $o['amount'] === null);
        foreach ($this->amounts($open) as $id => $amount) $s['orders'][$id]['amount'] = $amount;
        Cache::put($key, $s, 86400);
        $this->dayOrders = $s['orders'];

        $sum = fn (string $from) => self::number(array_sum(array_map(fn ($o) => $o['at'] >= $from ? (float) $o['amount'] : 0.0, $s['orders'])));

        return ['today' => $sum($start), 'recent' => $sum($recent)];
    }

    /**
     * Ang hati ng mga order ng araw para sa card ng vault: ang "other" ay ang order na walang bot na nasa screen (walang via sa
     * event, o bot na hindi naka-link dito), at ang "no_amount" ay ang order na wala pang COD na numero (wala sa piso na kabuuan).
     * Mula sa parehong listahan ng order-value, kaya walang dagdag na query.
     * @param array<string, bool> $linked
     */
    private function orderSplit(array $linked): array
    {
        $other = $none = 0;
        foreach ($this->dayOrders as $o) {
            if ($o['bot'] === null || !($linked[$o['bot']] ?? false)) $other++;
            if ($o['amount'] === null) $none++;
        }

        return ['other' => $other, 'no_amount' => $none];
    }

    /**
     * Ang halaga ng bawat order event: ang COD ng na-encode na order ng parehong customer (page + PSID). Ang encode ng order
     * ay ang order_encodes row ng parehong takbo (run id: Upload to macro, o ang sheet step na live encode), at kung wala,
     * ang pinakaunang encode ng customer mula 10 minuto bago ang order hanggang 24 oras pagkatapos. Ang na-encode na order
     * ay ang row na iyon kapag tapos (done) at may macro row; kung hindi pa, ang tapos na encode ng parehong macro row sa
     * susunod na takbo (Encode order). Ang COD ay ang nasa macro row (kasama ang ayos ng staff); walang tapos na encode o
     * walang COD na numero = null. Ang "second order not accepted" ay hindi kasama (row iyon ng ibang order). Isang basa
     * para sa lahat ng order (encodes), hindi kada order.
     * @param array<int, array{page_id: string, psid: string, at: string, run: ?string}> $orders id => order
     * @return array<int, int|float|null>
     */
    private function amounts(array $orders): array
    {
        $out = array_fill_keys(array_keys($orders), null);
        $names = BotcakeChat::pageMap();
        $pages = array_values(array_unique(array_filter(array_map(fn ($o) => $names[$o['page_id']] ?? null, $orders))));
        if (!$pages || !Schema::hasTable('order_encodes')) return $out;
        $from = date('Y-m-d H:i:s', strtotime(min(array_column($orders, 'at'))) - 600);
        $rows = $this->encodes($pages, $from, array_values(array_unique(array_map(fn ($o) => (int) $o['psid'], $orders))));

        // Ang mga takbong may sariling order event (ang encode nila ay hindi ipinapahiram sa ibang order), mula 24 oras bago: ang
        // encode ng naunang order ay maaaring dumating pagkatapos ng susunod na order.
        $runs = DB::table('chatbot_events')->whereIn('page_id', array_values(array_unique(array_map(fn ($o) => (int) $o['page_id'], $orders))))
            ->whereIn('psid', array_values(array_unique(array_map(fn ($o) => (int) $o['psid'], $orders))))
            ->where('type', 'order')->where('created_at', '>=', date('Y-m-d H:i:s', strtotime($from) - 86400))->pluck('detail->run as run')->filter()->values()->all();
        foreach ($orders as $id => $o) {
            $lo = date('Y-m-d H:i:s', strtotime($o['at']) - 600);
            $hi = date('Y-m-d H:i:s', strtotime($o['at']) + 86400);
            $mine = $rows->filter(fn ($e) => (string) $e->psid === $o['psid'] && $e->page === ($names[$o['page_id']] ?? null)
                && (string) $e->created_at >= $lo && (string) $e->created_at <= $hi)->values();
            // Walang encode ang sariling takbo: ang encode lang na ginawa sa o pagkatapos ng order, at hindi takbo ng ibang order.
            $own = $mine->first(fn ($e) => $o['run'] !== null && $e->run_id === $o['run'])
                ?? $mine->first(fn ($e) => (string) $e->created_at >= $o['at'] && !in_array($e->run_id, $runs, true));
            if ($own === null) continue;
            $done = fn ($e) => $e->status === 'done' && $e->macro_output_id !== null;
            $encoded = $done($own) ? $own : ($own->macro_output_id === null ? null
                : $mine->first(fn ($e) => $done($e) && (int) $e->macro_output_id === (int) $own->macro_output_id && (string) $e->created_at >= (string) $own->created_at));
            if ($encoded !== null) $out[$id] = self::peso($encoded->cod);
        }

        return $out;
    }

    /**
     * Ang mga live na encode ng mga customer sa mga page mula $from, ayon sa created_at at id, kasama ang COD ng macro row;
     * wala ang "second order not accepted". Ang mga id lang muna ang pinagsusunod-sunod, saka binabasa ang mga row ayon sa id,
     * 500 bawat basa (spec 335): hindi kasama sa sort ng MySQL ang JSON na input (ang row na hindi kasya sa sort buffer ay
     * error 1038). Ang nabura sa pagitan ng dalawang basa ay wala sa resulta.
     * @param array<int, string> $pages
     * @param array<int, int> $psids
     */
    private function encodes(array $pages, string $from, array $psids): \Illuminate\Support\Collection
    {
        $ids = DB::table('order_encodes')->where('mode', 'live')->whereIn('page', $pages)->where('created_at', '>=', $from)->whereIn('psid', $psids)
            ->orderBy('created_at')->orderBy('id')->pluck('id');
        $found = [];
        foreach ($ids->chunk(self::LOAD) as $chunk) {
            $rows = DB::table('order_encodes as e')->leftJoin('macro_output as m', 'm.id', '=', 'e.macro_output_id')->whereIn('e.id', $chunk)
                ->get(['e.id', 'e.page', 'e.psid', 'e.run_id', 'e.status', 'e.macro_output_id', 'e.created_at', 'e.input->not_accepted as not_accepted', 'm.COD as cod']);
            foreach ($rows as $e) if ($e->not_accepted === null) $found[$e->id] = $e;
        }

        return $ids->map(fn ($id) => $found[$id] ?? null)->filter()->values();
    }

    /** Ang COD bilang piso: numero lang (may kuwit o ₱ man), higit sa 0; ang iba ay null. Hindi kailanman tinatantiya. */
    private static function peso(mixed $cod): int|float|null
    {
        $v = str_replace([',', '₱', ' '], '', trim((string) $cod));
        if (!preg_match('/^\d{1,9}(\.\d{1,2})?$/', $v) || (float) $v <= 0) return null;

        return self::number((float) $v);
    }

    /** Ang buong piso ay int, ang may sentimo ay may 2 decimal. */
    private static function number(float $n): int|float
    {
        $n = round($n, 2);

        return floor($n) === $n ? (int) $n : $n;
    }

    // â”€â”€ mga event â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€

    /**
     * Ang mga pinagmulan ng event: type, ang query (may page filter at sa huling 15 minuto), ang column ng oras ng event,
     * at ang bot (SQL): ang gateway na naghatid ng chat, ang via ng sagot, ang via ng order; ang AI ay walang bot.
     * @return array<string, array{0: string, 1: Builder, 2: string, 3: string}>
     */
    private function sources(?string $page, string $since): array
    {
        $pid = fn (Builder $q) => Company::scope($page === null ? $q : $q->where('page_id', $q->from === 'botcake_chats' ? $page : (int) $page), 'page_id', null, 'id');
        $delivered = SendStatus::DELIVERED;

        return [
            'chat' => ['message', $pid(DB::table('botcake_chats')->where('received_at', '>=', $since)->whereNull('payload->_standby')->whereNull('payload->' . ChatbotInbound::AD_OPEN)), 'received_at', self::chatVia()],
            'seq' => ['follow_up', $pid(DB::table('chatbot_replies')->where('sent_at', '>=', $since)->where('kind', 'send')->whereNotNull('sequence_id')->whereIn('status', $delivered)), 'sent_at', 'via'],
            'order' => ['order', $pid(DB::table('chatbot_events')->where('type', 'order')->where('created_at', '>=', $since)), 'created_at',
                DB::connection()->getQueryGrammar()->wrap('detail->via')],
            'ok' => ['confirmed', $pid(DB::table('chatbot_replies')->where('sent_at', '>=', $since)->where('kind', 'send')->whereNull('sequence_id')->whereIn('status', $delivered)
                ->whereIn('confirmed_status', $delivered)->whereNotNull('confirmed_at')), 'confirmed_at', 'via'],
            'ai' => ['ai', $pid(DB::table('chatbot_ai_requests')->where('created_at', '>=', $since)->whereNotNull('answered_at')->whereNull('error')
                ->where('model', '<>', \App\Services\OrderEncode\FlowEncode::MODEL)), 'answered_at', 'NULL'],
        ];
    }

    /**
     * Ang mga event pagkatapos ng cursor, ayon sa oras. Ang cursor na wala o sira ay ang dulo ngayon, walang event (ang unang
     * poll ay walang event, ang susunod lang). Ang (oras, id) ay hanggang LAG_SECONDS bago ngayon lang: ang kumpirmasyon ng
     * Meta na dumating nang ilang segundo pagkatapos ng oras nito, o hindi sunod-sunod, ay nahuhuli pa; ang oras na lampas
     * ngayon ay hinihintay. Kada pinagmulan: hanggang CAP + 1 na row; kapag lampas, ang bilang ng lahat at ang pinakabagong
     * CAP. Kapag lampas sa CAP ang lahat ng event, ang pinakabagong CAP ang ibinabalik at ang iba ay nasa $more. Sa bot filter:
     * ang event ng bot na iyon lang (ang AI ay walang bot, kaya wala). Ang order ay may amount (ang COD ng na-encode na order,
     * o null), hinahanap sa isang basa para sa lahat ng order ng poll.
     * @return array{0: array<int, array{type: string, at: string, page: string, id: int, bot: ?string, amount?: int|float|null}>, 1: int, 2: array<string, string>}
     */
    private function events(?string $page, array $in, ?string $only = null): array
    {
        $now = now();
        $since = $now->copy()->subSeconds(self::WINDOW_SECONDS)->format('Y-m-d H:i:s');
        $upTo = $now->copy()->subSeconds(self::LAG_SECONDS)->format('Y-m-d H:i:s');
        $names = BotcakeChat::pageMap();
        $events = [];
        $more = 0;
        $out = [];
        $orders = [];
        foreach ($this->sources($page, $since) as $key => [$type, $q, $at, $bot]) {
            $byId = self::CURSORS[$key] === 'id';
            [$cursor, $given] = self::cursor($key, $in[$key] ?? null, $q->from, $upTo);
            $out[$key] = $cursor;
            if (!$given) continue;
            if ($only !== null) $bot === 'NULL' ? $q->whereRaw('1 = 0') : $q->whereRaw($bot . ' = ?', [$only]);
            $after = fn () => self::after(clone $q, $byId, $cursor, $at, $upTo);
            $cols = ['id', 'page_id', $at . ' as at', DB::raw($bot . ' AS bot'), ...($type === 'order' ? ['psid', 'detail->run as run'] : [])];
            $rows = $after()->orderBy($byId ? 'id' : $at)->orderBy('id')->limit(self::CAP + 1)->get($cols);
            if ($rows->count() > self::CAP) {
                $more += $after()->count() - self::CAP;
                $rows = $after()->orderByDesc($byId ? 'id' : $at)->orderByDesc('id')->limit(self::CAP)->get($cols)->reverse()->values();
            }
            if ($last = $rows->last()) $out[$key] = $byId ? (string) $last->id : $last->at . '|' . $last->id;
            foreach ($rows as $r) {
                $events[] = ['type' => $type, 'at' => (string) $r->at, 'page' => $names[(string) $r->page_id] ?? 'Page ' . $r->page_id, 'id' => (int) $r->id,
                    'bot' => in_array($r->bot, self::BOTS, true) ? $r->bot : null];
                if ($type === 'order') $orders[(int) $r->id] = ['page_id' => (string) $r->page_id, 'psid' => (string) $r->psid, 'at' => (string) $r->at, 'run' => $r->run];
            }
        }
        if ($orders) {
            $amounts = $this->amounts($orders);
            foreach ($events as $i => $e) if ($e['type'] === 'order') $events[$i]['amount'] = $amounts[$e['id']];
        }
        usort($events, fn ($a, $b) => [$a['at'], array_search($a['type'], self::TYPES, true), $a['id']] <=> [$b['at'], array_search($b['type'], self::TYPES, true), $b['id']]);
        if (count($events) > self::CAP) {
            $more += count($events) - self::CAP;
            $events = array_slice($events, -self::CAP);
        }

        return [$events, $more, $out];
    }

    /**
     * Ang cursor na ipinadala, na-check, at kung galing sa page (true) o ang dulo ngayon (false: wala o sira). Id: digits,
     * hindi lampas sa pinakamataas na id ng table; ang napakaluma ay itinataas sa MAX_ID_BACK bago ang pinakamataas (para
     * maliit na range lang ng primary key ang mababasa, kahit ano ang piliin ng MySQL). Oras|id: "Y-m-d H:i:s|id" na totoong
     * petsa at oras, hindi lampas sa $upTo. Ang dulo: ang pinakamataas na id, o $upTo|0.
     * @return array{0: string, 1: bool}
     */
    private static function cursor(string $key, mixed $v, string $table, string $upTo): array
    {
        if (self::CURSORS[$key] === 'id') {
            $max = (int) DB::table($table)->max('id');
            if (!is_string($v) || !ctype_digit($v) || strlen($v) > 18 || (int) $v > $max) return [(string) $max, false];

            return [(string) max((int) $v, $max - self::MAX_ID_BACK), true];
        }
        if (is_string($v) && preg_match('/^(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})\|(\d{1,18})$/', $v, $m) && $m[1] <= $upTo
            && ($d = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $m[1])) && $d->format('Y-m-d H:i:s') === $m[1]) return [$m[1] . '|' . (int) $m[2], true];

        return [$upTo . '|0', false];
    }

    /** Ang mga row pagkatapos ng cursor: id > cursor, o (oras, id) > cursor at ang oras ay hanggang $upTo. */
    private static function after(Builder $q, bool $byId, string $cursor, string $at, string $upTo): Builder
    {
        if ($byId) return $q->where('id', '>', (int) $cursor);
        [$t, $id] = explode('|', $cursor);

        return $q->where($at, '<=', $upTo)->where(fn ($w) => $w->where($at, '>', $t)->orWhere(fn ($x) => $x->where($at, '=', $t)->where('id', '>', (int) $id)));
    }
}
