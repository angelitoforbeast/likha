<?php

namespace App\Services\MetaAds;

use App\Models\BotcakeChat;
use Carbon\Carbon;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * Ang Ads Manager report (per ad, per day) mula sa Marketing API, sa parehong mga column na pinupuno ng XLSX upload
 * (ProcessAdsManagerReportsUpload): isang row kada day + ad_id.
 */
class Insights
{
    public const FIELDS = 'account_id,ad_id,ad_name,adset_id,adset_name,campaign_id,campaign_name,reach,impressions,'
        . 'inline_link_clicks,spend,actions,cost_per_action_type,results,cost_per_result,attribution_setting,date_start,date_stop,'
        . 'video_thruplay_watched_actions,video_p50_watched_actions';

    /**
     * Spec 244. Each video number is the `video_view` entry of a list of {action_type, value}:
     * - 3-second plays: in `actions` (already requested), which is what Ads Manager calls "3-second video plays";
     *   `video_play_actions` / the `video_play` action count plays that merely started, so they are not used.
     * - ThruPlays: `video_thruplay_watched_actions` (15 seconds, or to the end of a shorter video). This is the
     *   "15 seconds" number because it is the one Ads Manager shows; `video_15_sec_watched_actions` is still in Meta's
     *   field list but is not requested, so the report has one 15-second number and it matches Ads Manager.
     * - 50% watched: `video_p50_watched_actions`.
     */
    public const VIDEO_VIEW = 'video_view';

    /** Rows per page of a one-day request (was 500 for a 7-day request): a smaller answer is less likely to time out at Meta. */
    public const DAY_LIMIT = 100;
    /** Async report job: poll every 5 s, at most 24 times (2 minutes) per account/day. */
    public const ASYNC_POLLS = 24;
    public const ASYNC_WAIT  = 5;
    public const HOURLY = 'hourly_stats_aggregated_by_advertiser_time_zone';

    /**
     * Spec 352: created_time (the day the ad was made, kept on ad_catalog) and the ad set's and campaign's names (for
     * the catalog row of an ad created but not yet spending, which has no insights row to name them).
     */
    public const AD_FIELDS = 'id,created_time,effective_status,'
        . 'adset{id,name,effective_status,daily_budget,lifetime_budget,start_time,end_time,optimization_goal},'
        . 'campaign{id,name,effective_status},creative{id,title,body,object_story_spec,page_welcome_message,actor_id,effective_object_story_id}';

    /** Spec 352: ads per page of the created-ads list, and at most this many pages per account and sync. */
    public const CREATED_LIMIT = 100;
    public const CREATED_PAGES = 20;

    public const MESSAGING = 'onsite_conversion.messaging_conversation_started_7d';
    /** Purchases: ang unang meron sa actions (dapat patunayan sa pilot kung alin ang tugma sa export). */
    public const PURCHASE_KEYS = ['omni_purchase', 'purchase', 'offsite_conversion.fb_pixel_purchase', 'onsite_web_purchase'];

    /**
     * Ang Result type ng export, mula sa optimization_goal ng ad set (walang sariling field ang API). Sa production
     * (Oct 26, 208 row): MESSAGING_PURCHASE_CONVERSION → "Meta purchases" kahit OUTCOME_SALES o OUTCOME_ENGAGEMENT ang
     * campaign; sa 30 araw ng upload ay "Meta purchases", "Messaging conversations started" at "Meta purchase
     * conversion value" lang ang lumalabas.
     */
    public const RESULT_TYPES = [
        'MESSAGING_PURCHASE_CONVERSION' => 'Meta purchases',
        'OFFSITE_CONVERSIONS'           => 'Meta purchases',
        'ONSITE_CONVERSIONS'            => 'Meta purchases',
        'VALUE'                         => 'Meta purchase conversion value',
        'CONVERSATIONS'                 => 'Messaging conversations started',
        'LINK_CLICKS'         => 'Link clicks',
        'LANDING_PAGE_VIEWS'  => 'Landing page views',
        'REACH'               => 'Reach',
        'IMPRESSIONS'         => 'Impressions',
        'POST_ENGAGEMENT'     => 'Post engagements',
        'THRUPLAY'            => 'ThruPlays',
        'LEAD_GENERATION'     => 'Leads',
    ];

    /**
     * effective_status ng ad set → ad_set_delivery ng export; ang iba (ARCHIVED, DELETED, WITH_ISSUES, IN_PROCESS, …)
     * ay not_delivering. Sa production (Oct 26): ACTIVE → active, PAUSED → inactive, CAMPAIGN_PAUSED → not_delivering.
     * Ang campaign_delivery ay active lang kapag ACTIVE ang campaign at ang ad set ng ad (ACTIVE campaign + PAUSED ad set
     * = not_delivering sa export); kung hindi, not_delivering. Ang bihirang campaign "inactive" ng export ay hindi ginagawa.
     */
    public const AD_SET_DELIVERY = ['ACTIVE' => 'active', 'PAUSED' => 'inactive'];
    public const NOT_DELIVERING = 'not_delivering';

    public const ATTRIBUTION = [
        '7d_click_1d_view' => '7-day click or 1-day view',
        '7d_click'         => '7-day click',
        '1d_click'         => '1-day click',
        '1d_click_1d_view' => '1-day click or 1-day view',
    ];

    public function __construct(private Graph $graph)
    {
    }

    /**
     * Ang mga row ng isang ad account sa from..to. $details = true: kasama ang ad set, campaign, creative at pangalan ng
     * page (kailangan sa pagsulat; ang Compare ay mga numero lang). @throws GraphException
     */
    public function rows(string $accountId, string $from, string $to, string $token, bool $details = true): array
    {
        $insights = $this->graph->all('act_' . $accountId . '/insights', [
            'level'          => 'ad',
            'time_increment' => 1,
            'time_range'     => json_encode(['since' => $from, 'until' => $to]),
            'fields'         => self::FIELDS,
            'limit'          => 500,
        ], $token);

        $ads = $pages = [];
        if ($details && $insights) {
            $ads   = $this->ads($accountId, array_values(array_unique(array_map(fn ($r) => (string) ($r['ad_id'] ?? ''), $insights))), $token);
            $pages = $this->pageNames($ads);
        }

        $out = [];
        foreach ($insights as $r) {
            $row = $this->map($accountId, $r, $ads[(string) ($r['ad_id'] ?? '')] ?? null, $pages);
            if ($row !== null) $out[] = $row;
        }

        return $out;
    }

    /**
     * One account, one day, mapped with details, for the sync. A 7-day ad-level request with these fields is heavy
     * enough that Meta answers code 1/2 for busy accounts; one day per request with a smaller page is light.
     * $adCache (ad id => detail) is kept by the caller across the days of one run, so each ad is asked once.
     * @throws GraphException
     */
    public function dayRows(string $accountId, string $day, string $token, array &$adCache): array
    {
        $insights = $this->dayInsights($accountId, $day, $token);
        $ids = array_values(array_unique(array_filter(array_map(fn ($r) => (string) ($r['ad_id'] ?? ''), $insights))));
        $new = array_values(array_diff($ids, array_map('strval', array_keys($adCache))));
        if ($new) $adCache += $this->ads($accountId, $new, $token, true);
        $pages = $this->pageNames(array_intersect_key($adCache, array_flip($ids)));

        $out = [];
        foreach ($insights as $r) {
            $row = $this->map($accountId, $r, $adCache[(string) ($r['ad_id'] ?? '')] ?? null, $pages);
            if ($row !== null) $out[] = $row;
        }

        return $out;
    }

    /**
     * The raw insights rows of one account and day. A transient failure (code 1/2, 5xx, no answer) is tried
     * Graph::TRANSIENT_TRIES times, then handed to Meta's async report job, which Meta runs without the time limit of
     * a direct request. A permanent error or a rate limit is thrown as it is. @throws GraphException
     */
    public function dayInsights(string $accountId, string $day, string $token): array
    {
        $query = [
            'level'          => 'ad',
            'time_increment' => 1,
            'time_range'     => json_encode(['since' => $day, 'until' => $day]),
            'fields'         => self::FIELDS,
            'limit'          => self::DAY_LIMIT,
        ];
        try {
            return $this->graph->retrying()->all('act_' . $accountId . '/insights', $query, $token);
        } catch (GraphException $e) {
            if (!$e->transient()) throw $e;
            $first = $e;
        }

        try {
            return $this->asyncReport($accountId, $query, $token);
        } catch (GraphException $e) {
            if ($e->tokenExpired() || $e->rateLimited() || $e->blocked()) throw $e;
            // The day's line keeps Meta's first answer, which is what staff can look up; the async reason follows it.
            throw new GraphException($first->getMessage() . '; async report: ' . $e->getMessage(), $first->graphCode, true, $first->httpStatus);
        }
    }

    /**
     * Meta's async insights report: POST the query, poll the job every ASYNC_WAIT seconds (ASYNC_POLLS times at most),
     * then read its rows. @throws GraphException
     */
    public function asyncReport(string $accountId, array $query, string $token): array
    {
        unset($query['limit']);
        $graph = $this->graph->retrying();
        $job = $graph->post('act_' . $accountId . '/insights', $query, $token);
        $id  = (string) ($job['report_run_id'] ?? '');
        if (preg_match('/^\d+$/D', $id) !== 1) throw new GraphException('no report id');

        for ($i = 0; $i < self::ASYNC_POLLS; $i++) {
            Sleep::for(self::ASYNC_WAIT)->seconds();
            $job    = $graph->get($id, ['fields' => 'async_status,async_percent_completion'], $token, Graph::TRIES, 60);
            $status = (string) ($job['async_status'] ?? '');
            if ($status === 'Job Completed') {
                return $graph->all($id . '/insights', ['limit' => self::DAY_LIMIT], $token);
            }
            if (in_array($status, ['Job Failed', 'Job Skipped'], true)) throw new GraphException(strtolower($status));
        }

        throw new GraphException('not finished after ' . (self::ASYNC_POLLS * self::ASYNC_WAIT) . ' s');
    }

    /**
     * Spend, impressions and messages per ad per hour (Asia/Manila when the ad account is set to it) of one account
     * and day, ads with spend only. One request (plus pages). A rate limit or block is not waited on: the hourly run
     * is skipped and the next hour tries again. @return list<array{ad_id: string, hour: int, spend: float, impressions: int, messages: int}>
     * @throws GraphException
     */
    public function hourly(string $accountId, string $day, string $token): array
    {
        $rows = $this->graph->retrying()->all('act_' . $accountId . '/insights', [
            'level'      => 'ad',
            'time_range' => json_encode(['since' => $day, 'until' => $day]),
            'breakdowns' => self::HOURLY,
            'fields'     => 'ad_id,spend,impressions,actions',
            'filtering'  => json_encode([['field' => 'spend', 'operator' => 'GREATER_THAN', 'value' => 0]]),
            'limit'      => 500,
        ], $token, 1);

        $out = [];
        foreach ($rows as $r) {
            $adId = trim((string) ($r['ad_id'] ?? ''));
            if ($adId === '' || !preg_match('/^(\d{1,2}):/', (string) ($r[self::HOURLY] ?? ''), $m) || (int) $m[1] > 23) continue;
            $out[] = [
                'ad_id'       => $adId,
                'hour'        => (int) $m[1],
                'spend'       => (float) (self::dec($r['spend'] ?? null) ?? 0),
                'impressions' => (int) (self::int($r['impressions'] ?? null) ?? 0),
                'messages'    => (int) (self::action(is_array($r['actions'] ?? null) ? $r['actions'] : [], [self::MESSAGING]) ?? 0),
            ];
        }

        return $out;
    }

    /**
     * Spec 352 S-352.2: the ads of one account created from the start of $from to the end of $to (Manila), with the
     * same fields as the detail call, from Meta's `act_<account>/ads` with a created-time filter, paged. Every answer is
     * checked: an ad outside the bounds means Meta did not apply the filter, so it is left out and no further page is
     * read (never a broad list). An ad without a valid id or time is left out.
     * @return array{ads: array<string, array>, honoured: bool, calls: int, capped: bool}
     * @throws GraphException
     */
    public function createdAds(string $accountId, string $from, string $to, string $token): array
    {
        $since = Carbon::parse($from . ' 00:00:00', CreatedDay::TZ)->getTimestamp();
        $until = Carbon::parse($to . ' 00:00:00', CreatedDay::TZ)->addDay()->getTimestamp();
        $page  = $this->graph->get('act_' . $accountId . '/ads', [
            'fields'    => self::AD_FIELDS,
            'filtering' => json_encode([
                ['field' => 'ad.created_time', 'operator' => 'GREATER_THAN', 'value' => $since - 1],
                ['field' => 'ad.created_time', 'operator' => 'LESS_THAN', 'value' => $until],
            ]),
            'limit'     => self::CREATED_LIMIT,
        ], $token, true, 1); // one try: a busy Meta skips the list this run, the next sync covers the same days
        $out = [];
        $honoured = true;
        $calls = 1;
        $seen = [];
        $capped = false;
        while (true) {
            foreach ($page['data'] ?? [] as $ad) {
                if (!is_array($ad)) continue;
                $t = CreatedDay::timestamp($ad['created_time'] ?? null);
                if ($t === null) continue;
                if ($t < $since || $t >= $until) { $honoured = false; continue; }
                $id = is_scalar($ad['id'] ?? null) ? trim((string) $ad['id']) : '';
                if (preg_match('/^[0-9A-Za-z_-]{1,64}$/D', $id) === 1) $out[$id] = $ad;
            }
            $next = $page['paging']['next'] ?? null;
            if (!$honoured || !is_string($next) || $next === '' || isset($seen[$next]) || empty($page['data'])) break;
            if ($calls >= self::CREATED_PAGES) { $capped = true; break; } // more pages left: not read (logged by Sync)
            $seen[$next] = true;
            $page = $this->graph->get($next, [], $token, true, 1); // a link to another host is refused by Graph
            $calls++;
        }

        return ['ads' => $out, 'honoured' => $honoured, 'calls' => $calls, 'capped' => $capped];
    }

    /**
     * Spec 352: the ad_catalog rows of created ads (createdAds()): ids, names, the account, the Likha page by the
     * pageNames() rule and the Manila creation day. An ad whose page is not in the company's page list is kept, named as
     * its report rows are (spec 368c amendment 4: AdPages::name). Names are cut to their columns.
     * @param array<string, array> $ads
     * @return list<array<string, ?string>>
     */
    public function createdRows(string $accountId, array $ads): array
    {
        $pages = $this->pageNames($ads);
        $cut = fn (mixed $v, int $n) => ($v = self::str($v)) === null ? null : mb_substr($v, 0, $n);
        $out = [];
        foreach ($ads as $id => $ad) {
            $day  = CreatedDay::day($ad['created_time'] ?? null);
            $page = $pages[(string) self::pageId($ad)] ?? null;
            if ($day === null) continue; // spec 368c amendment 4: an ad of a page not in the page list is kept (named below)
            $cr  = $ad['creative'] ?? [];
            $oss = $cr['object_story_spec'] ?? [];
            $out[] = [
                'ad_id'          => (string) $id,
                'ad_set_id'      => $cut($ad['adset']['id'] ?? null, 191),
                'ad_set_name'    => $cut($ad['adset']['name'] ?? null, 255),
                'campaign_id'    => $cut($ad['campaign']['id'] ?? null, 191),
                'campaign_name'  => $cut($ad['campaign']['name'] ?? null, 255),
                'page_name'      => $page === null ? null : mb_substr($page, 0, 255),
                'page_id'        => self::pageId($ad), // spec 368c amendment 2
                // The catalog's ad name is the headline, as the upload writes it.
                'ad_name'        => $cut($cr['title'] ?? ($oss['link_data']['name'] ?? ($oss['video_data']['title'] ?? null)), 500),
                'account_id'     => $accountId,
                CreatedDay::COLUMN => $day,
            ];
        }

        // Spec 368c amendment 4: a page not in the page list takes an earlier row's name or "Page <page id>".
        return $out ? AdPages::name($out)[0] : $out;
    }

    /** ad id => detalye, 50 kada tawag. */
    private function ads(string $accountId, array $adIds, string $token, bool $retry = false): array
    {
        $out = [];
        foreach (array_chunk(array_filter($adIds), 50) as $chunk) {
            $list = ($retry ? $this->graph->retrying() : $this->graph)->all('act_' . $accountId . '/ads', [
                'fields'    => self::AD_FIELDS,
                'filtering' => json_encode([['field' => 'ad.id', 'operator' => 'IN', 'value' => $chunk]]),
                'limit'     => 100,
            ], $token);
            foreach ($list as $ad) $out[(string) ($ad['id'] ?? '')] = $ad;
        }

        return $out;
    }

    /**
     * page id => pangalan ng Likha page: ang active na botcake.page_id sa page_settings (ang tanging Facebook page ID na
     * naka-tala sa Likha; pareho ng mapa ng Botcake chats). Hindi tinatanong ang Meta: ang Page name ay kailangan ng
     * pages_read_engagement, na wala sa app.
     */
    private function pageNames(array $ads): array
    {
        if (!$ads || !Schema::hasTable('page_settings')) return [];
        $map = BotcakeChat::pageMap();
        $out = [];
        // Spec 368b: only the pages of the company the work runs for; another company's page is not in this list (spec 368c
        // amendment 4: its rows are still saved for the run's company, named by AdPages::name). One company: every page.
        $co = \App\Support\Company::current();
        foreach ($ads as $ad) {
            $id = self::pageId($ad);
            if ($id !== null && isset($map[$id]) && \App\Support\Company::ofPage((string) $map[$id]) === $co) $out[$id] = (string) $map[$id];
        }

        return $out;
    }

    /** Ang page ng ad: object_story_spec.page_id, kung wala ay actor_id, kung wala ay ang <page id> ng "<page id>_<post id>". */
    public static function pageId(?array $ad): ?string
    {
        $cr = $ad['creative'] ?? [];
        foreach ([$cr['object_story_spec']['page_id'] ?? null, $cr['actor_id'] ?? null, explode('_', (string) ($cr['effective_object_story_id'] ?? ''))[0]] as $id) {
            $id = self::str($id);
            if ($id !== null) return $id;
        }

        return null;
    }

    /**
     * Spec 252/256/257. Ang link ng ad na nae-embed ng preview (fbEmbedSrc), para sa lahat ng ad, video man o hindi:
     * https://www.facebook.com/<page id>/posts/<post id>, mula sa effective_object_story_id ("<page id>_<post id>";
     * post plugin). Hindi ginagamit ang video_data.video_id: hindi iyon ang pampublikong reel id (spec 257).
     * Digits lang ang tinatanggap na id; ang wala o mali ang hugis ay null (hindi ginagalaw ng importer ang nakatabing
     * link).
     */
    public static function adLink(mixed $creative): ?string
    {
        if (!is_array($creative)) return null;

        $storyId = $creative['effective_object_story_id'] ?? null;
        if (!is_string($storyId) || !preg_match('/^(\d+)_(\d+)$/D', $storyId, $m)) return null;

        return 'https://www.facebook.com/' . $m[1] . '/posts/' . $m[2];
    }

    /** Isang insights row (+ detalye ng ad) → mga column ng ads_manager_reports, gaya ng normalizeRow ng upload. */
    public function map(string $accountId, array $r, ?array $ad, array $pages): ?array
    {
        $day  = (string) ($r['date_start'] ?? '');
        $adId = trim((string) ($r['ad_id'] ?? ''));
        if ($day === '' || $adId === '') return null;

        $spend   = self::dec($r['spend'] ?? null);
        $results = self::listValue($r['results'] ?? null);
        $cpr     = self::listValue($r['cost_per_result'] ?? null, true);
        if ($cpr === null && $results) $cpr = round((float) $spend / $results, 2);

        $row = [
            'day'                             => $day,
            'ad_id'                           => $adId,
            'account_id'                      => (string) ($r['account_id'] ?? $accountId),
            'campaign_id'                     => self::str($r['campaign_id'] ?? null),
            'campaign_name'                   => self::str($r['campaign_name'] ?? null),
            'ad_set_id'                       => self::str($r['adset_id'] ?? null),
            'ad_set_name'                     => self::str($r['adset_name'] ?? null),
            'amount_spent_php'                => $spend,
            'reach'                           => self::int($r['reach'] ?? null),
            'impressions'                     => self::int($r['impressions'] ?? null),
            'link_clicks'                     => self::int($r['inline_link_clicks'] ?? null),
            'video_plays_3s'                  => self::videoViews($r['actions'] ?? null),
            'video_thruplays'                 => self::videoViews($r['video_thruplay_watched_actions'] ?? null),
            'video_p50'                       => self::videoViews($r['video_p50_watched_actions'] ?? null),
            'messaging_conversations_started' => self::action($r['actions'] ?? [], [self::MESSAGING]),
            'purchases'                       => self::action($r['actions'] ?? [], self::PURCHASE_KEYS),
            'results'                         => $results,
            'cost_per_result'                 => $cpr,
            'attribution_setting'             => isset($r['attribution_setting']) ? (self::ATTRIBUTION[$r['attribution_setting']] ?? (string) $r['attribution_setting']) : null,
            'reporting_starts'                => $day . ' 00:00:00',
            'reporting_ends'                  => (string) ($r['date_stop'] ?? $day) . ' 00:00:00',
        ];

        if ($ad !== null) {
            $set = $ad['adset'] ?? [];
            $cr  = $ad['creative'] ?? [];
            $oss = $cr['object_story_spec'] ?? [];
            $goal = strtoupper((string) ($set['optimization_goal'] ?? ''));

            $row['page_id']            = self::pageId($ad); // spec 368c amendment 2: stored with the row (and the Sync's skipped list)
            // Spec 352: not a report column; the upsert keeps it on the ad's ad_catalog row (never replaces a stored day).
            $row['ad_created_day']     = CreatedDay::day($ad['created_time'] ?? null);
            $row['page_name']          = $pages[(string) $row['page_id']] ?? null;
            $row['ad_link']            = self::adLink($cr); // ad_campaign_creatives lang (spec 252/257)
            $row['ad_set_delivery']    = self::delivery($set['effective_status'] ?? null);
            $campaign                  = self::delivery($ad['campaign']['effective_status'] ?? null);
            $row['campaign_delivery']  = $campaign === null ? null
                : ($campaign === 'active' && $row['ad_set_delivery'] === 'active' ? 'active' : self::NOT_DELIVERING);
            $row['result_type']        = $goal === '' ? null : (self::RESULT_TYPES[$goal] ?? ucfirst(strtolower(str_replace('_', ' ', $goal))));
            [$row['ad_set_budget'], $row['ad_set_budget_type']] = self::budget($set);
            $row['starts']             = self::time($set['start_time'] ?? null);
            $row['ends']               = self::time($set['end_time'] ?? null);
            $row['headline']           = self::str($cr['title'] ?? ($oss['link_data']['name'] ?? ($oss['video_data']['title'] ?? null)));
            $row['body_ad_settings']   = self::str($cr['body'] ?? ($oss['link_data']['message'] ?? ($oss['video_data']['message'] ?? null)));
            [$row['welcome_message'], $row['quick_reply_1'], $row['quick_reply_2'], $row['quick_reply_3']] =
                self::welcome($cr['page_welcome_message'] ?? ($oss['link_data']['page_welcome_message'] ?? ($oss['video_data']['page_welcome_message'] ?? null)));
        }

        return $row;
    }

    /** Ang effective_status → salita ng export (AD_SET_DELIVERY, kung wala ay not_delivering); walang status = null. */
    private static function delivery(?string $status): ?string
    {
        if ($status === null || $status === '') return null;

        return self::AD_SET_DELIVERY[strtoupper($status)] ?? self::NOT_DELIVERING;
    }

    /** Ang budget ay nasa sentimo (minor unit) sa API; ang export ay piso. */
    private static function budget(array $set): array
    {
        if ((int) ($set['daily_budget'] ?? 0) > 0) return [round((int) $set['daily_budget'] / 100, 2), 'Daily'];
        if ((int) ($set['lifetime_budget'] ?? 0) > 0) return [round((int) $set['lifetime_budget'] / 100, 2), 'Lifetime'];

        return [null, 'Using campaign budget'];
    }

    /** Welcome message at hanggang 3 quick reply / ice breaker mula sa page_welcome_message (JSON). */
    private static function welcome(mixed $raw): array
    {
        $none = [null, null, null, null];
        if ($raw === null || $raw === '') return $none;
        $j = is_array($raw) ? $raw : json_decode((string) $raw, true);
        if (!is_array($j)) return [self::str($raw), null, null, null];

        $msg  = $j['text_format']['message'] ?? $j['message'] ?? [];
        $text = self::str($msg['text'] ?? null);
        $replies = [];
        foreach (array_merge($msg['ice_breakers'] ?? [], $msg['quick_replies'] ?? []) as $q) {
            $t = self::str(is_array($q) ? ($q['title'] ?? null) : $q);
            if ($t !== null) $replies[] = $t;
        }

        return [$text, $replies[0] ?? null, $replies[1] ?? null, $replies[2] ?? null];
    }

    /** Ang kabuuan ng values ng results / cost_per_result ([{indicator, values:[{value}]}]). */
    private static function listValue(mixed $list, bool $decimal = false): int|float|null
    {
        if (!is_array($list) || $list === []) return null;
        $sum = null;
        foreach ($list as $item) {
            foreach (($item['values'] ?? []) as $v) {
                if (isset($v['value']) && is_numeric($v['value'])) $sum = ($sum ?? 0) + (float) $v['value'];
            }
            if ($decimal) break; // isang cost per result lang ang may saysay
        }
        if ($sum === null) return null;

        return $decimal ? round($sum, 2) : (int) round($sum);
    }

    private static function action(array $actions, array $keys): ?int
    {
        foreach ($keys as $k) {
            foreach ($actions as $a) {
                if (($a['action_type'] ?? null) === $k && is_numeric($a['value'] ?? null)) return (int) round((float) $a['value']);
            }
        }

        return null;
    }

    /**
     * The `video_view` value of a Meta list, or null when there is none (an image ad) or the answer has an unknown
     * shape: the answer is untrusted, and 0 would read as a video nobody watched.
     */
    private static function videoViews(mixed $list): ?int
    {
        if (!is_array($list) || !array_is_list($list)) return null;
        foreach ($list as $a) {
            if (!is_array($a) || ($a['action_type'] ?? null) !== self::VIDEO_VIEW) continue;
            $v = $a['value'] ?? null;

            return is_numeric($v) && (float) $v >= 0 ? (int) round((float) $v) : null;
        }

        return null;
    }

    private static function time(?string $iso): ?string
    {
        if ($iso === null || $iso === '') return null;
        try {
            return Carbon::parse($iso)->timezone('Asia/Manila')->format('Y-m-d H:i:s');
        } catch (Throwable) {
            return null;
        }
    }

    private static function str(mixed $v): ?string
    {
        $v = is_scalar($v) ? trim((string) $v) : '';

        return $v === '' ? null : $v;
    }

    private static function int(mixed $v): ?int
    {
        return is_numeric($v) ? (int) round((float) $v) : null;
    }

    private static function dec(mixed $v): ?float
    {
        return is_numeric($v) ? round((float) $v, 2) : null;
    }
}
