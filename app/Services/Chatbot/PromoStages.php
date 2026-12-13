<?php

namespace App\Services\Chatbot;

use App\Models\ChatbotFlow;
use App\Services\ChatbotFields;
use App\Services\PageSettings;
use App\Support\Company;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 377: the text of each stage of a page's customer journey, for the "Promo (AI)" column of /chatbot/pages. Read only:
 * page settings, the published flow graph and the saved ad copy; no AI and no call outside.
 * - Ad: the copy of the page's active ads (the latest report day, both deliveries active or spend > 0): the ad's row in
 *   ad_campaign_creatives, else its campaign's row, else the report's own headline and body.
 * - Main flow: Main Flow and Main Flow 2. Fill-up form: Fill-Up Form. Loop 3 form: Loop 3 Form, the order confirmation.
 * - Loop 1/2/3: the prompt the published graph runs in the CHAT STATUS = LOOP N branch ({{Prompt X}} in the first AI step
 *   reached); when the graph does not say, Prompt N, marked assumed.
 * {{Botfield}} references are filled the way the content check fills them (PageContentCheck::fill).
 */
class PromoStages
{
    public const STAGES = ['ad' => 'Ad', 'main_flow' => 'Main flow', 'fill_up_form' => 'Fill-up form', 'loop_1' => 'Loop 1', 'loop_2' => 'Loop 2',
        'loop_3' => 'Loop 3', 'loop_3_form' => 'Loop 3 form'];
    /** The hover note of a stage, after its source. */
    public const NOTES = ['loop_3_form' => 'order confirmation'];
    /** The botfields each fixed stage reads, in order. */
    public const FIELDS = ['main_flow' => ['main_flow', 'main_flow_2'], 'fill_up_form' => ['fill_up_form'], 'loop_3_form' => ['loop_3_form']];
    public const MAX_TEXT = 20000; // per stage, characters (a prompt is at most ChatbotFields::MAX_VALUE; the long ones are ~14k)
    public const MAX_ADS = 8;      // distinct ad copies per page or group
    public const MAX_AD_TEXT = 1500;
    private const MAX_WALK = 80;   // graph nodes looked at per loop branch

    /** @var array<int, ?array> flow id => published graph */
    private array $graphs = [];

    public function __construct(private PageSettings $settings, private ChatbotFields $fields, private ChatbotPage $page, private AdGroups $groups)
    {
    }

    /**
     * The stages of the page (or of one of its ad groups: the group's values over the page's, and the group's own ads).
     * $ads: from activeAds() for this page (null = read now).
     * @return array<string, array{text: string, source: string, assumed: bool}>
     */
    public function forPage(string $page, ?int $group = null, ?array $ads = null): array
    {
        $values = $this->page->botfields($page, $group);
        $vars = ChatbotVars::merge($values);
        $raw = fn (string $key) => trim((string) ($values[$key] ?? ''));
        $fill = fn (string $text) => mb_substr(trim(PageContentCheck::fill($text, $vars)), 0, self::MAX_TEXT);
        $labels = array_column($this->fields->columns(), 'label', 'key');
        $label = fn (string $key) => $labels[$key] ?? ucwords(str_replace('_', ' ', $key));

        $ads ??= $this->activeAds([$page])[$this->settings->pageKey($page)] ?? [];
        if ($group !== null) {
            $ids = array_flip($this->groups->groups($page)[$group]['ads'] ?? []);
            $ads = array_values(array_filter($ads, fn ($a) => isset($ids[$a['ad_id']]) || isset($ids[$a['ad_set_id']]) || isset($ids[$a['campaign_id']])));
        }
        $out = ['ad' => ['text' => self::adText($ads), 'source' => count($ads) . ' active ad' . (count($ads) === 1 ? '' : 's'), 'assumed' => false]];

        foreach (['main_flow', 'fill_up_form'] as $stage) $out[$stage] = $this->fixed($stage, $raw, $fill, $label);

        $loops = $this->loopPrompts($this->graph($page, $group), $labels);
        foreach ([1, 2, 3] as $n) {
            $keys = $loops[$n] ?? null;
            $assumed = $keys === null;
            $keys ??= ['prompt_' . $n];
            $parts = array_values(array_filter(array_map(fn ($k) => $fill($raw($k)), $keys), fn ($t) => $t !== ''));
            $out['loop_' . $n] = ['text' => mb_substr(implode("\n\n", array_unique($parts)), 0, self::MAX_TEXT),
                'source' => implode(', ', array_map($label, $keys)) . ($assumed ? ' (assumed)' : ''), 'assumed' => $assumed];
        }
        $out['loop_3_form'] = $this->fixed('loop_3_form', $raw, $fill, $label);

        return $out;
    }

    /** Has the stage anything to read. */
    public static function hasText(array $stage): bool
    {
        return $stage['text'] !== '';
    }

    private function fixed(string $stage, \Closure $raw, \Closure $fill, \Closure $label): array
    {
        $keys = self::FIELDS[$stage];
        $parts = array_values(array_filter(array_map(fn ($k) => $fill($raw($k)), $keys), fn ($t) => $t !== ''));
        $note = isset(self::NOTES[$stage]) ? ' (' . self::NOTES[$stage] . ')' : '';

        return ['text' => mb_substr(implode("\n\n", $parts), 0, self::MAX_TEXT), 'source' => implode(', ', array_map($label, $keys)) . $note, 'assumed' => false];
    }

    /** The published graph of the group's own flow, else the page's flow (On or Off), or null. */
    private function graph(string $page, ?int $group): ?array
    {
        if (!Schema::hasTable('chatbot_flows')) return null;
        $id = $group !== null ? trim((string) ($this->groups->groups($page)[$group]['values']['flow_id'] ?? '')) : '';
        if (!ctype_digit($id)) $id = trim((string) $this->settings->get($page, ChatbotFields::PROVIDER, 'flow_id'));
        if (!ctype_digit($id)) return null;
        if (!array_key_exists((int) $id, $this->graphs)) {
            $g = ChatbotFlow::whereKey((int) $id)->value('graph');
            $g = is_string($g) ? json_decode($g, true) : $g;
            $this->graphs[(int) $id] = is_array($g) ? $g : null;
        }

        return $this->graphs[(int) $id];
    }

    /**
     * The prompt botfields the graph runs in each CHAT STATUS = LOOP N branch: from the port of the condition row (or the
     * exit of a Condition + Set field row) that tests CHAT STATUS against LOOP N, the first AI step reached (breadth first,
     * not through another CHAT STATUS dispatch) whose system prompt names a prompt botfield. A loop the graph does not
     * resolve is left out (the caller assumes Prompt N).
     * @param array<string, string> $labels botfield key => label
     * @return array<int, array<int, string>> loop number => prompt botfield keys
     */
    public static function loopPrompts(?array $graph, array $labels): array
    {
        if (!$graph) return [];
        $prompts = [];
        foreach ($labels as $key => $label) {
            if (!preg_match('/^prompt_\d+$/', (string) $key)) continue;
            $prompts[ChatbotVars::norm((string) $key)] = (string) $key;
            $prompts[ChatbotVars::norm((string) $label)] = (string) $key;
        }
        $nodes = [];
        foreach ((array) ($graph['nodes'] ?? []) as $n) if (is_array($n) && isset($n['id'])) $nodes[(string) $n['id']] = $n;
        $next = [];
        foreach ((array) ($graph['edges'] ?? []) as $e) {
            if (is_array($e) && isset($e['from'], $e['to'], $e['port'])) $next[(string) $e['from']][(string) $e['port']][] = (string) $e['to'];
        }

        // The starts of each loop: [node, port].
        $starts = [];
        $dispatch = [];
        foreach ($nodes as $id => $n) {
            $type = $n['type'] ?? '';
            if ($type !== 'condition' && $type !== 'condition_set') continue;
            foreach (array_values((array) ($n['config']['rows'] ?? [])) as $i => $r) {
                if (!is_array($r) || ChatbotVars::norm(trim((string) ($r['variable'] ?? ''), "{} \t")) !== 'chat status') continue;
                $dispatch[$id] = true;
                if (!in_array($r['rule'] ?? 'is', ['is', 'contains', 'starts_with'], true)) continue;
                if (!preg_match('/^loop\s*([123])$/i', trim((string) ($r['value'] ?? '')), $m)) continue;
                $port = $type === 'condition' ? 'row_' . ($i + 1) : (($r['then'] ?? 'set') === 'exit' && is_string($r['id'] ?? null) ? 'exit_' . $r['id'] : null);
                if ($port !== null) $starts[(int) $m[1]][] = [$id, $port];
            }
        }

        $out = [];
        foreach ($starts as $loop => $list) {
            $queue = [];
            foreach ($list as [$id, $port]) array_push($queue, ...($next[$id][$port] ?? []));
            $seen = [];
            while ($queue && count($seen) < self::MAX_WALK) {
                $id = array_shift($queue);
                if (isset($seen[$id]) || !isset($nodes[$id]) || isset($dispatch[$id])) continue;
                $seen[$id] = true;
                $n = $nodes[$id];
                if (($n['type'] ?? '') === 'ai') {
                    $keys = [];
                    foreach (ChatbotPageCheck::names((string) ($n['config']['system'] ?? '')) as $name) if (isset($prompts[$name])) $keys[$prompts[$name]] = true;
                    if ($keys) { $out[$loop] = array_keys($keys); break; }
                }
                foreach (FlowGraph::ports($n) as $p) array_push($queue, ...($next[$id][$p] ?? []));
            }
        }
        ksort($out);

        return $out;
    }

    /**
     * The active ads of the pages (one read of the latest report day, the company's rows only), with their copy.
     * @param array<int, string> $pages
     * @return array<string, array<int, array{ad_id: string, ad_set_id: string, campaign_id: string, text: string}>> page key => ads
     */
    public function activeAds(array $pages): array
    {
        if (!$pages || !Schema::hasTable('ads_manager_reports')) return [];
        $has = fn (string $t, string $c) => Schema::hasColumn($t, $c);
        $base = fn () => Company::scope(DB::table('ads_manager_reports'), 'page_name');
        // The latest day by the (day, ...) index: newest first, one row, no MAX over the company's rows; then only that day
        // is read, scoped.
        $last = $base()->whereNotNull('day')->orderByDesc('day')->limit(1)->value('day');
        if ($last === null) return [];

        $byId = [];
        foreach ($pages as $p) {
            $id = trim((string) $this->settings->get($p, 'botcake', 'page_id'));
            if ($id !== '') $byId[$id] = $this->settings->pageKey($p);
        }
        $want = array_fill_keys(array_map(fn ($p) => $this->settings->pageKey($p), $pages), true);
        $cols = array_values(array_filter(['ad_id', 'ad_set_id', 'campaign_id', 'page_name', 'page_id', 'headline', 'body_ad_settings', 'welcome_message',
            'amount_spent_php', 'campaign_delivery', 'ad_set_delivery'], fn ($c) => $has('ads_manager_reports', $c)));
        $rows = $base()->where('day', $last)->get($cols);

        $ads = [];
        foreach ($rows as $r) {
            $on = ((float) ($r->amount_spent_php ?? 0)) > 0
                || (str_starts_with(strtolower(trim((string) ($r->campaign_delivery ?? ''))), 'active') && str_starts_with(strtolower(trim((string) ($r->ad_set_delivery ?? ''))), 'active'));
            if (!$on || trim((string) ($r->ad_id ?? '')) === '') continue;
            $key = $byId[trim((string) ($r->page_id ?? ''))] ?? $this->settings->pageKey((string) ($r->page_name ?? ''));
            if (!isset($want[$key])) continue;
            $ads[$key][(string) $r->ad_id] = $r;
        }
        if (!$ads) return [];

        $creatives = [];
        if (Schema::hasTable('ad_campaign_creatives')) {
            $adIds = array_merge(...array_map(fn ($a) => array_map('strval', array_keys($a)), array_values($ads)));
            $campaigns = array_values(array_unique(array_filter(array_map(fn ($r) => (string) ($r->campaign_id ?? ''), array_merge(...array_map('array_values', array_values($ads)))))));
            $ccols = array_values(array_filter(['ad_id', 'campaign_id', 'headline', 'body_ad_settings', 'welcome_message', 'quick_reply_1', 'quick_reply_2', 'quick_reply_3'],
                fn ($c) => $has('ad_campaign_creatives', $c)));
            foreach (array_chunk($adIds, 500) as $chunk) {
                foreach (DB::table('ad_campaign_creatives')->whereIn('ad_id', $chunk)->get($ccols) as $c) $creatives['ad:' . $c->ad_id] = $c;
            }
            foreach (array_chunk($campaigns, 500) as $chunk) {
                // Spec 254: the campaign's own row (no ad id) first, else its oldest row.
                foreach (DB::table('ad_campaign_creatives')->whereIn('campaign_id', $chunk)->orderByRaw('CASE WHEN ad_id IS NULL THEN 0 ELSE 1 END')->orderBy('id')->get($ccols) as $c) {
                    $creatives['campaign:' . $c->campaign_id] ??= $c;
                }
            }
        }

        $out = [];
        foreach ($ads as $key => $list) {
            ksort($list, SORT_STRING);
            foreach ($list as $ad => $r) {
                $c = $creatives['ad:' . $ad] ?? $creatives['campaign:' . ($r->campaign_id ?? '')] ?? null;
                $pick = fn (string $col) => trim((string) ((($c->{$col} ?? '') !== '' && $c !== null) ? $c->{$col} : ($r->{$col} ?? '')));
                $parts = array_filter([
                    'Headline' => $pick('headline'), 'Text' => $pick('body_ad_settings'), 'Welcome message' => $pick('welcome_message'),
                    'Quick replies' => implode(' | ', array_filter([trim((string) ($c->quick_reply_1 ?? '')), trim((string) ($c->quick_reply_2 ?? '')), trim((string) ($c->quick_reply_3 ?? ''))])),
                ], fn ($v) => $v !== '');
                $text = implode("\n", array_map(fn ($k, $v) => $k . ': ' . $v, array_keys($parts), $parts));
                $out[$key][] = ['ad_id' => (string) $ad, 'ad_set_id' => (string) ($r->ad_set_id ?? ''), 'campaign_id' => (string) ($r->campaign_id ?? ''),
                    'text' => mb_substr($text, 0, self::MAX_AD_TEXT)];
            }
        }

        return $out;
    }

    /** The ad stage text: each distinct copy once, at most MAX_ADS. */
    public static function adText(array $ads): string
    {
        $seen = [];
        foreach ($ads as $a) {
            if ($a['text'] === '' || isset($seen[$a['text']])) continue;
            $seen[$a['text']] = 'Ad ' . $a['ad_id'] . ":\n" . $a['text'];
            if (count($seen) >= self::MAX_ADS) break;
        }

        return implode("\n\n", $seen);
    }
}
