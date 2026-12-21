<?php

namespace App\Services\Chatbot;

use App\Models\BotcakeChat;
use App\Models\PageSetting;
use App\Services\ChatbotFields;
use App\Services\PageSettings;
use App\Support\BusinessType;
use App\Support\Company;
use App\Support\PageType;
use App\Support\OrgChart\OrgChartStore;
use App\Support\OrgChart\TeamPages;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Spec 421: the data of the new /chatbot/pages screens, shared by the site's own screens and the bot's (through the
 * identity API, PageSettingsApi): the list's summaries (one small row per page, never the long texts), one page's editor
 * (every value of that page only), its one save (every change of a draft in one transaction, through PageSettings::set,
 * so the history keeps every version with who wrote it), and the Copy values row (the old grid's column order).
 *
 * Every page goes through ChatbotPageList: the viewer's company and, with the org chart switch on, their team's pages.
 * Keys only the system writes (PageSettings::isSystemKey) are never a field here.
 */
class PageSettingsScreen
{
    /** The fields new in 421, saved as page_settings rows like every other value (no new table). */
    /** The Generate inputs (amendment 421-4: editor fields only, never grid or Sheets columns, ChatbotFields::INPUT_KEYS). */
    public const EXTRA_KEYS = ChatbotFields::INPUT_KEYS;
    public const MAX_PHOTOS = 5;
    /** Messenger's own limit for one text: shown as a count under the message cards (the save takes up to MAX_VALUE). */
    public const MESSAGE_LIMIT = 2000;
    public const MAX_CHANGES = 400;
    public const TODAY_CACHE = 'chatbot:pages-screen:today';

    public const GROUPS = ['overview' => 'Overview', 'product' => 'Product', 'messages' => 'Messages', 'followups' => 'Follow-ups',
        'after_order' => 'After order', 'comments' => 'Comments', 'ai' => 'AI'];

    private const LABELS = [
        'price' => 'Price', 'quantity' => 'Quantity', 'item_name_in_jnt_dashboard' => 'Item name in J&T', 'picture' => 'Picture (main image)',
        'main_flow' => 'Main flow', 'main_flow_2' => 'Main flow 2', 'fill_up_form' => 'Fill-up form', 'loop_3_form' => 'Loop 3 form',
        'comment_pm' => 'Comment PM', 'selling_points' => 'Selling points', 'who_buys' => 'Who buys', 'product_photos' => 'Product photos',
        'promo' => 'Promo', 'shop_details' => 'Shop details', 'product_name' => 'Product name',
        'gen_inputs' => 'Generate inputs', 'gen_business_name' => 'Business name', 'gen_business_services' => 'Services', 'gen_business_location' => 'Location', 'gen_business_hours' => 'Hours',
    ];

    /** Spec 424: the tabs of an Appointments page (the same groups, its own words). */
    public const APPOINTMENT_GROUPS = ['product' => 'Services', 'after_order' => 'After booking'];

    /** Spec 424: the hints of an Appointments page where they differ. */
    private const APPOINTMENT_HINTS = [
        'main_flow' => 'First reply to a new message: the services and a question that asks which one they want.',
        'main_flow_2' => 'Asks for the booking details: name, mobile number, the service and the preferred date and time.',
        'fill_up_form' => 'The booking form: name, mobile number, service, preferred date and time, notes.',
        'loop_3_form' => 'Sent on the 3rd try if booking details are still missing.',
        'picture' => 'Sent with the first message of the Main flow.',
        'product_photos' => 'Up to 5 photos of the place or the services. Used by Generate and the AI replies.',
    ];

    private const HINTS = [
        'price' => 'Use " / " between options. The bot quotes these exactly.',
        'quantity' => 'One per price option.',
        'item_name_in_jnt_dashboard' => 'Must match the item name in the J&T dashboard.',
        'picture' => 'Sent with the first message of the Main flow.',
        'product_name' => 'The product as customers know it. Used by Generate.',
        'product_photos' => 'Up to 5 photos. Used by Generate and the AI replies.',
        'selling_points' => 'One per line. Used by Generate and the AI replies.',
        'who_buys' => 'Who the product is for. Used by Generate.',
        'promo' => 'The promo running now. Used by Generate.',
        // Spec 456: the form of the last Generate (price mode, shipping fee step, product details, photo picks).
        'gen_inputs' => 'The last Generate form of this page, saved with Save. Generate starts from it.',
        'gen_business_name' => 'The business as customers know it. Used by Generate.',
        'gen_business_services' => 'One per line: name - minutes - price. Used by Generate.',
        'gen_business_location' => 'The address or branch customers go to. Used by Generate.',
        'gen_business_hours' => 'The days and hours open. Used by Generate.',
        'main_flow' => 'First reply to a new message. Sent with the main image.',
        'main_flow_2' => 'Sent after the customer picks a quantity.',
        // Spec 450: what the main flow does with them.
        'fill_up_form' => 'Sent with the first messages and after every Prompt 1 reply, until the customer sends a mobile number.',
        'loop_3_form' => 'Sent once the order is placed: the order confirmed message with the order details.',
        'comment_pm' => 'The private message sent to someone who comments.',
    ];

    public function __construct(private PageSettings $settings, private ChatbotFields $fields, private ChatbotPageList $list)
    {
    }

    // ---- Fields ----

    /** The group (tab) of a key. */
    public static function group(string $key): string
    {
        return match (true) {
            in_array($key, ['price', 'quantity', 'item_name_in_jnt_dashboard', 'picture', 'shop_details', ...self::EXTRA_KEYS], true) => 'product',
            in_array($key, ['main_flow', 'main_flow_2', 'fill_up_form', 'loop_3_form'], true) => 'messages',
            (bool) preg_match('/^seq(_img)?_\d+$/', $key) => 'followups',
            (bool) preg_match('/^after_order(_img)?_\d+$/', $key) => 'after_order',
            (bool) preg_match('/^comment_(reply_\d+|pm)$/', $key) => 'comments',
            (bool) preg_match('/^prompt_\d+$/', $key) => 'ai',
            default => 'overview',
        };
    }

    /** The English, sentence-case label of a key; a column added by staff keeps its own label. */
    public static function label(string $key, ?string $own = null): string
    {
        if (isset(self::LABELS[$key])) return self::LABELS[$key];
        if (preg_match('/^seq_img_(\d+)$/', $key, $m)) return 'Follow-up ' . $m[1] . ' image';
        if (preg_match('/^seq_(\d+)$/', $key, $m)) return 'Follow-up ' . $m[1] . ' text';
        if (preg_match('/^after_order_img_(\d+)$/', $key, $m)) return 'After order ' . $m[1] . ' image';
        if (preg_match('/^after_order_(\d+)$/', $key, $m)) return 'After order ' . $m[1] . ' text';
        if (preg_match('/^comment_reply_(\d+)$/', $key, $m)) return 'Comment reply ' . $m[1];
        if (preg_match('/^prompt_(\d+)$/', $key, $m)) return 'Prompt ' . $m[1];

        return $own ?? ucfirst(str_replace('_', ' ', $key));
    }

    public static function kind(string $key): string
    {
        return $key === 'product_photos' ? 'images' : ChatbotFields::kind($key);
    }

    /**
     * Every field of the editor, in the old grid's order (ChatbotFields::columns, without FLOW and the system keys), then
     * the 421 fields that no page uses yet. shop_details is read-only (built from Price, Quantity and the item name).
     * @return array<int, array{key: string, label: string, kind: string, group: string, hint: ?string, max: int, editable: bool}>
     */
    public function fields(): array
    {
        $out = [];
        $seen = [];
        $map = $this->fields->usedForMap();
        foreach ($this->fields->columns() as $c) {
            $key = $c['key'];
            if ($key === 'flow' || PageSettings::isSystemKey(ChatbotFields::PROVIDER . '.' . $key)) continue;
            $out[] = $this->field($key, $c['label'], $map);
            $seen[$key] = true;
        }
        foreach (self::EXTRA_KEYS as $key) if (!isset($seen[$key])) $out[] = $this->field($key, null, $map);

        return $out;
    }

    /**
     * Spec 424: the fields as a page of $type reads them: every field (used_for says which the editor shows), with the
     * words of an Appointments page (After booking, the booking form). Orders: as fields().
     */
    public function typedFields(string $type): array
    {
        $out = $this->fields();
        if ($type !== BusinessType::APPOINTMENTS) return $out;
        foreach ($out as &$f) {
            $k = $f['key'];
            if (preg_match('/^after_order_img_(\d+)$/', $k, $m)) $f['label'] = 'After booking ' . $m[1] . ' image';
            elseif (preg_match('/^after_order_(\d+)$/', $k, $m)) {
                $f['label'] = 'After booking ' . $m[1] . ' text';
                $f['hint'] = ['', 'Sent after the booking: the confirmation.', 'A reminder before the appointment.', 'A reminder on the day.', 'After the visit: thanks and a review.'][(int) $m[1]] ?? 'Sent after the booking.';
            }
            if (isset(self::APPOINTMENT_HINTS[$k])) $f['hint'] = self::APPOINTMENT_HINTS[$k];
            if ($k === 'product_photos') $f['label'] = 'Photos';
        }
        unset($f);

        return $out;
    }

    /** Spec 424: the tabs of a page of $type. */
    public static function groups(string $type): array
    {
        return $type === BusinessType::APPOINTMENTS ? array_replace(self::GROUPS, self::APPOINTMENT_GROUPS) : self::GROUPS;
    }

    private function field(string $key, ?string $own, ?array $map = null): array
    {
        $group = self::group($key);
        $hint = self::HINTS[$key] ?? match ($group) {
            'followups' => str_contains($key, '_img_') ? null : 'Sent in order when the customer stops replying.',
            'after_order' => str_contains($key, '_img_') ? null : 'Sent after the order is uploaded.',
            'comments' => 'A public reply to a comment (one of the filled ones, picked at random).',
            'ai' => 'Instructions for the AI replies of this page.',
            default => null,
        };
        $kind = self::kind($key);

        return ['key' => $key, 'label' => self::label($key, $own), 'kind' => $kind, 'group' => $group, 'hint' => $hint,
            'max' => in_array($group, ['messages', 'followups', 'after_order', 'comments'], true) && $kind !== 'image' ? self::MESSAGE_LIMIT : ChatbotFields::MAX_VALUE,
            'editable' => $key !== ShopDetails::KEY, 'used_for' => $this->fields->usedFor($key, $map)];
    }

    /**
     * The columns of Copy values and of "Paste a row", in the old grid's order: the page's name, its page ID, the bot
     * (ON/OFF) and FLOW (never pasted), then every botfield as the old Edit paste and Copy take them (ChatbotFields
     * columns without FLOW and the system keys, SHOP DETAILS included as it is built).
     * @return array<int, array{key: string, label: string, kind: string}>
     */
    public function rowColumns(): array
    {
        return [['key' => '_page', 'label' => 'Page name', 'kind' => 'meta'], ['key' => '_page_id', 'label' => 'Page ID', 'kind' => 'meta'],
            ['key' => '_active', 'label' => 'Bot', 'kind' => 'meta'], ['key' => 'flow', 'label' => 'Flow', 'kind' => 'meta'], ...$this->copyColumns()];
    }

    /**
     * Amendment 421-4: the columns of Copy values, exactly the old grid's row (its columns without FLOW, in its order,
     * SHOP DETAILS where it is): no page name, page ID, bot or flow in front, so a copied row pastes into the old grid and
     * Sheets as before. @return array<int, array{key: string, label: string, kind: string}>
     */
    public function copyColumns(): array
    {
        $out = [];
        foreach ($this->fields->columns() as $c) {
            if ($c['key'] === 'flow') continue;
            $out[] = ['key' => $c['key'], 'label' => self::label($c['key'], $c['label']), 'kind' => self::kind($c['key'])];
        }

        return $out;
    }

    // ---- The list ----

    /**
     * The list: one small row per page (no long text), the filter counts and the teams. One read of the settings that
     * the rows need, one of the last edits, one of today's chats (cached a minute), the stored problems panel and the chart.
     */
    public function summaries(array $params = []): array
    {
        $pages = $this->list->pages();
        $keys = ['active', 'flow_id', 'provider', Gateways::KEY, 'price', 'quantity', 'item_name_in_jnt_dashboard', 'picture', 'product_name'];
        // Spec 457: the stored Promo (AI) analysis (its pricing check) comes in the same read; never an AI call here.
        $rows = Company::scope(PageSetting::query(), 'page_name')->where('active', true)
            ->where(fn ($q) => $q->where(fn ($a) => $a->where('provider', ChatbotFields::PROVIDER)->whereIn('key', $keys))
                ->orWhere(fn ($b) => $b->where('provider', 'botcake')->where('key', 'page_id'))
                ->orWhere(fn ($c) => $c->where('provider', PromoAi::PROVIDER)->where('key', PromoAi::KEY)))
            ->orderBy('id')->get(['id', 'page_name', 'provider', 'key', 'value', 'is_secret']);
        $by = [];
        foreach ($rows as $s) $by[$this->settings->pageKey($s->page_name)][$s->provider . '.' . $s->key] = (string) $s->plainValue();

        $flows = Schema::hasTable('chatbot_flows') ? \App\Models\ChatbotFlow::pluck('name', 'id') : collect();
        $edits = $this->lastEdits($pages);
        $today = $this->todayChats();
        $problems = $this->problems();
        $teams = $this->teams();

        $types = PageType::ofPages($pages, Company::current()); // the listed pages are the company's: one read, no per-page company lookup
        $out = [];
        foreach ($pages as $page) {
            $k = $this->settings->pageKey($page);
            $v = $by[$k] ?? [];
            $flowId = (int) ($v['chatbot.flow_id'] ?? 0);
            $flow = $flowId ? ($flows[$flowId] ?? null) : null;
            $pageId = $v['botcake.page_id'] ?? null;
            $provider = ($v['chatbot.provider'] ?? '') === ChatbotProvider::GATEWAY ? ChatbotProvider::GATEWAY : ChatbotProvider::BOTCAKE;
            $out[] = [
                'page' => $page, 'page_id' => $pageId, 'active' => ($v['chatbot.active'] ?? '1') !== '0',
                'replies_via' => $provider === ChatbotProvider::GATEWAY ? Gateways::label(Gateways::resolve($v['chatbot.' . Gateways::KEY] ?? null)) : 'Botcake',
                // Spec 421b: the "Bot type" column, what answers for the page. Spec 426: Botcake or IncepxionBot, whichever
                // gateway (forbeast or incepxionbot) carries a gateway page.
                'bot_type' => self::botType($provider),
                // Spec 424: Orders or Appointments.
                'page_type' => $types[$page],
                'flow' => $flow,
                'status' => self::status($problems[$k] ?? [], $flow),
                'product' => self::product($v['chatbot.product_name'] ?? '', $v['chatbot.price'] ?? '', $v['chatbot.item_name_in_jnt_dashboard'] ?? ''),
                'today' => (int) ($today[(string) $pageId] ?? 0),
                'edited' => $edits[$k] ?? null,
                'team' => $teams[Company::pageKey($page)] ?? null,
                // Spec 457: the "Pricing (AI)" column: price, SF, misc fee, total, where first shown, the red checks.
                'pricing' => PromoAi::pricing(self::json($v[PromoAi::PROVIDER . '.' . PromoAi::KEY] ?? null), $v['chatbot.price'] ?? ''),
            ];
        }

        $teamNames = array_values(array_unique(array_filter(array_column($out, 'team'))));
        sort($teamNames, SORT_NATURAL | SORT_FLAG_CASE);
        // Spec 421b: the column filters, applied here to the list's own small rows (never each page's values).
        $filters = self::filterParams($params);
        $facets = self::facets($out);

        return ['pages' => self::filterPages($out, $filters), 'total' => count($out), 'filters' => $filters, 'facets' => $facets, 'teams' => $teamNames, 'levels' => array_keys(ProblemsPanel::LEVELS),
            'row_columns' => $this->rowColumns(), 'providers' => ['botcake' => 'Botcake'] + (ChatbotProvider::gatewayReady() ? ['gateway' => 'Forbeast gateway'] : []),
            'can_set_up' => $this->canSetUp(), 'page_types' => PageType::TYPES];
    }

    /** Spec 421b: the column filters a list call may carry (f_<name>), lists comma-joined with each item URL-encoded. */
    public const FILTER_LISTS = ['type', 'flow', 'team'];
    public const FILTER_ONE = ['active', 'page_type', 'status', 'product', 'today_min', 'today_max', 'by', 'since'];
    public const NONE = '(none)';

    /**
     * Spec 426: the Bot type column and filter, exactly these two, by the page's provider. Display only: the gateway keys,
     * stored settings, "via" values and Gateways::LABELS / ChatbotConnections::BOTS (Health, Speed, Replies) are unchanged.
     */
    public const BOT_TYPES = [ChatbotProvider::BOTCAKE => 'Botcake', ChatbotProvider::GATEWAY => 'IncepxionBot'];
    /** Spec 426: Bot type filter values in addresses saved before 426 (lower case), read as today's. */
    public const OLD_BOT_TYPES = ['forbeast' => 'IncepxionBot', 'incepxionbot' => 'IncepxionBot', 'botcake' => 'Botcake'];

    public static function botType(?string $provider): string
    {
        return self::BOT_TYPES[$provider === ChatbotProvider::GATEWAY ? ChatbotProvider::GATEWAY : ChatbotProvider::BOTCAKE];
    }

    /** The column filters of a list call, cleaned: unknown names, empty and malformed values left out. @return array<string, mixed> */
    public static function filterParams(array $params): array
    {
        $out = [];
        foreach ([...self::FILTER_ONE, ...self::FILTER_LISTS] as $name) {
            $raw = $params['f_' . $name] ?? null;
            if (!is_string($raw) || trim($raw) === '') continue;
            if (in_array($name, self::FILTER_LISTS, true)) {
                $list = array_values(array_unique(array_filter(array_map(fn ($x) => mb_substr(trim(rawurldecode($x)), 0, 200), explode(',', $raw)), fn ($x) => $x !== '')));
                if ($name === 'type') $list = array_values(array_unique(array_map(fn ($x) => self::OLD_BOT_TYPES[mb_strtolower($x)] ?? $x, $list)));
                if ($list) $out[$name] = array_slice($list, 0, 50);
                continue;
            }
            $v = mb_substr(trim($raw), 0, 200);
            $ok = match ($name) {
                'active' => in_array($v, ['on', 'off'], true),
                'page_type' => isset(PageType::TYPES[$v]),
                'today_min', 'today_max' => ctype_digit($v),
                'since' => (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $v),
                default => true,
            };
            if ($ok) $out[$name] = $v;
        }
        $order = array_flip(['active', 'page_type', 'type', 'flow', 'status', 'product', 'team', 'today_min', 'today_max', 'by', 'since']);
        uksort($out, fn ($a, $b) => $order[$a] <=> $order[$b]);

        return $out;
    }

    /** The values each column filter offers, from the list's rows. @return array<string, array<int, string>> */
    public static function facets(array $rows): array
    {
        $pick = function (string $key, bool $none = false) use ($rows) {
            $v = array_values(array_unique(array_filter(array_map(fn ($r) => $r[$key] ?? null, $rows), fn ($x) => is_string($x) && $x !== '')));
            sort($v, SORT_NATURAL | SORT_FLAG_CASE);
            if ($none && array_filter($rows, fn ($r) => ($r[$key] ?? null) === null || ($r[$key] ?? '') === '')) $v[] = self::NONE;

            return $v;
        };
        $by = array_values(array_unique(array_filter(array_map(fn ($r) => $r['edited']['by'] ?? null, $rows))));
        sort($by, SORT_NATURAL | SORT_FLAG_CASE);

        // Spec 426: Bot type offers exactly Botcake and IncepxionBot, whichever the listed pages use.
        return ['type' => array_values(self::BOT_TYPES), 'flow' => $pick('flow', true), 'team' => $pick('team', true), 'by' => $by,
            'status' => ['ready', 'problem', 'no_flow', ...array_keys(ProblemsPanel::LEVELS)]];
    }

    /** The rows that pass every filter (filterParams). */
    public static function filterPages(array $rows, array $f): array
    {
        $in = fn (?string $v, array $list) => in_array($v === null || $v === '' ? self::NONE : $v, $list, true);
        $low = fn (?string $v) => mb_strtolower((string) $v);

        return array_values(array_filter($rows, function (array $r) use ($f, $in, $low) {
            if (isset($f['active']) && ($f['active'] === 'on') !== (bool) $r['active']) return false;
            if (isset($f['type']) && !$in($r['bot_type'] ?? null, $f['type'])) return false;
            if (isset($f['page_type']) && ($r['page_type'] ?? 'orders') !== $f['page_type']) return false;
            if (isset($f['flow']) && !$in($r['flow'] ?? null, $f['flow'])) return false;
            if (isset($f['team']) && !$in($r['team'] ?? null, $f['team'])) return false;
            if (isset($f['status'])) {
                $st = $r['status'] ?? [];
                $levels = array_column($st['lines'] ?? [], 'level');
                $ok = match ($f['status']) {
                    'ready' => ($st['count'] ?? 0) === 0 && ($r['flow'] ?? null) !== null,
                    'problem' => ($st['count'] ?? 0) > 0,
                    'no_flow' => ($r['flow'] ?? null) === null,
                    default => in_array($f['status'], $levels, true),
                };
                if (!$ok) return false;
            }
            if (isset($f['product'])) {
                $p = $r['product'] ?? [];
                if (!str_contains($low(($p['name'] ?? '') . ' ' . ($p['price'] ?? '') . ' ' . ($p['item'] ?? '')), $low($f['product']))) return false;
            }
            if (isset($f['today_min']) && (int) $r['today'] < (int) $f['today_min']) return false;
            if (isset($f['today_max']) && (int) $r['today'] > (int) $f['today_max']) return false;
            if (isset($f['by']) && ($r['edited']['by'] ?? null) !== $f['by']) return false;
            if (isset($f['since']) && substr((string) ($r['edited']['at'] ?? ''), 0, 10) < $f['since']) return false;

            return true;
        }));
    }

    /**
     * The status of a page: its worst open problem from the stored problems panel, else "No flow picked", else Ready.
     * @param array<int, array{level: string, text: string}> $lines
     */
    public static function status(array $lines, ?string $flow): array
    {
        if ($lines) {
            $levels = array_keys(ProblemsPanel::LEVELS);
            usort($lines, fn ($a, $b) => array_search($a['level'], $levels, true) <=> array_search($b['level'], $levels, true));

            return ['level' => $lines[0]['level'], 'text' => self::shortText($lines[0]['text']), 'count' => count($lines),
                'lines' => array_map(fn ($l) => ['level' => $l['level'], 'text' => self::shortText($l['text'], 200)], array_slice($lines, 0, 5))];
        }
        if ($flow === null) return ['level' => 'yellow', 'text' => 'No flow picked', 'count' => 1, 'lines' => [['level' => 'yellow', 'text' => 'No flow picked']]];

        return ['level' => 'ok', 'text' => 'Ready', 'count' => 0, 'lines' => []];
    }

    private static function shortText(string $text, int $max = 60): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text));

        return mb_strlen($text) > $max ? rtrim(mb_substr($text, 0, $max - 1)) . '…' : $text;
    }

    /** Spec 457: a stored JSON value decoded, or null. */
    private static function json(?string $v): ?array
    {
        $a = $v === null || $v === '' ? null : json_decode($v, true);

        return is_array($a) ? $a : null;
    }

    /**
     * The list's product cell: the product name, else the item (as staff wrote it in J&T, in title case), and the first price option
     * ("1 box - 499" → "1 box ₱499") with the number of options.
     */
    public static function product(string $name, string $price, string $item = ''): array
    {
        $name = trim($name);
        $item = trim($item);
        $parts = array_values(array_filter(array_map('trim', explode('/', $price)), fn ($p) => $p !== ''));
        $first = $parts[0] ?? '';
        // Spec 450: Generate writes the amount first ("₱499 - 1 box"): a part that starts with the peso sign is read so,
        // whatever its label ends with.
        if (preg_match('/^(?:₱|php)\s*([\d][\d,.]*)\s*[-–:=]\s*(.*\S)$/iu', $first, $m)) $first = trim($m[2]) . ' ₱' . $m[1];
        elseif (preg_match('/^(.*?)\s*[-–:=]\s*(?:₱|php|p)?\s*([\d][\d,.]*)$/iu', $first, $m) && trim($m[1]) !== '') $first = trim($m[1]) . ' ₱' . $m[2];
        elseif (preg_match('/^(?:p)?\s*([\d][\d,.]*)\s*[-–:=]\s*(.*\S)$/iu', $first, $m)) $first = trim($m[2]) . ' ₱' . $m[1];

        return ['name' => $name !== '' ? self::shortText($name, 40) : ($item === '' ? null : self::shortText(mb_convert_case(mb_strtolower($item), MB_CASE_TITLE), 40)),
            'price' => $first === '' ? null : self::shortText($first, 30), 'options' => count($parts)];
    }

    /** @return array<string, array{at: string, by: string}> page key => the newest change by a person or the bot, and who */
    private function lastEdits(array $pages): array
    {
        if (!$pages) return [];
        // The bot switch and the flow are people's edits too; the other system keys (acks, restrictions, AI…) are not.
        $system = array_values(array_diff(array_map(fn ($k) => substr($k, strlen(ChatbotFields::PROVIDER) + 1),
            array_filter(PageSettings::SYSTEM_KEYS, fn ($k) => str_starts_with($k, ChatbotFields::PROVIDER . '.'))), ['active', 'flow_id']));
        // One statement: the newest row of each listed page (the newest id per page name, joined back for who and when),
        // so no id list is ever read by itself. Amendment 421-4: only the listed pages' rows (they are the viewer's
        // company and team), by their stored spellings on the page_name index (page_name, provider, key, active): no
        // LOWER(TRIM()) on the filtered column.
        $want = array_flip(array_map(fn ($p) => $this->settings->pageKey((string) $p), $pages));
        $names = $this->settings->spellings(array_keys($want));
        if (!$names) return [];
        $newestIds = PageSetting::query()->whereIn('page_name', $names)->where('provider', ChatbotFields::PROVIDER)
            ->whereNotIn('key', $system)->where('key', 'not like', 'problem_ack.%')->whereNotIn('page_name', Company::allPages())
            ->groupBy('page_name')->selectRaw('MAX(id) AS newest_id');
        $rows = PageSetting::query()->joinSub($newestIds, 'newest', 'newest.newest_id', '=', 'page_settings.id')
            ->get(['page_settings.id', 'page_settings.page_name', 'page_settings.created_at', 'page_settings.created_by', ...(Schema::hasColumn('page_settings', 'source') ? ['page_settings.source'] : [])])
            ->filter(fn ($s) => isset($want[$this->settings->pageKey((string) $s->page_name)]))
            ->sortByDesc('id')->unique(fn ($s) => $this->settings->pageKey((string) $s->page_name));
        if ($rows->isEmpty()) return [];
        $names = \App\Models\User::whereIn('id', $rows->pluck('created_by')->filter()->unique())->pluck('name', 'id');
        $out = [];
        foreach ($rows as $s) {
            $by = $s->created_by ? (string) ($names[$s->created_by] ?? 'user #' . $s->created_by) : (PageValues::by($s->source ?? null) ?? 'system');
            $out[$this->settings->pageKey($s->page_name)] = ['at' => $s->created_at?->toIso8601String(), 'by' => $by];
        }

        return $out;
    }

    /** @return array<string, int> page ID => today's chats (Manila), the company's pages, cached a minute */
    private function todayChats(): array
    {
        if (!Schema::hasTable('botcake_chats')) return [];

        return Cache::remember(self::TODAY_CACHE . Company::cacheSuffix(), 60, fn () => Company::scope(BotcakeChat::active(), 'page_id', null, 'id')
            ->where('received_at', '>=', now('Asia/Manila')->startOfDay()->timezone(config('app.timezone')))
            ->whereNotNull('page_id')->selectRaw('page_id, COUNT(*) AS n')->groupBy('page_id')->pluck('n', 'page_id')
            ->mapWithKeys(fn ($n, $id) => [(string) $id => (int) $n])->all());
    }

    /** @return array<string, array<int, array{level: string, text: string}>> page key => its open problems (stored panel) */
    private function problems(): array
    {
        try {
            $panel = app(ProblemsPanel::class)->panel();
        } catch (Throwable $e) {
            report($e);
            return [];
        }
        $out = [];
        foreach (($panel['pages'] ?? []) as $p) {
            foreach ($p['lines'] ?? [] as $l) $out[$this->settings->pageKey((string) $p['page'])][] = ['level' => (string) $l['level'], 'text' => (string) $l['text']];
        }

        return $out;
    }

    /** @return array<string, string> page key (Company::pageKey) => the name of the team holding it in the org chart */
    private function teams(): array
    {
        try {
            $co = Company::current();
            [$chart] = OrgChartStore::read($co);
            if ($chart === null || !$chart->hasOrg()) return [];
            $out = [];
            foreach ($chart->teamPages(TeamPages::companyPages($co)) as $box => $pages) {
                $name = $chart->meta((string) $box)['team']['name'] ?? null;
                if ($name === null) continue;
                foreach (array_keys($pages) as $k) $out[(string) $k] = (string) $name;
            }

            return $out;
        } catch (Throwable $e) {
            Log::warning('page settings: teams not read', ['exception' => $e::class]);
            return [];
        }
    }

    // ---- One page ----

    /** A listed page by its page ID (digits) or its name; null when the viewer can't see it. */
    public function find(string $ref): ?string
    {
        $ref = trim($ref);
        if ($ref === '') return null;
        if (preg_match('/^\d{1,30}$/', $ref)) {
            // Amendment 421-4: the page ID to its page with one read of that ID's rows, not every page's settings.
            // The company's rows only (Company::scope), found by the ID on the (provider, key, active) index.
            $named = Company::scope(PageSetting::query(), 'page_name')->where('provider', 'botcake')->where('key', 'page_id')->where('active', true)->where('value', $ref)
                ->whereNotIn('page_name', Company::allPages())->orderByDesc('id')->limit(20)->pluck('page_name');
            foreach ($named as $name) if ($p = $this->list->listed((string) $name)) return $p;
        }

        return $this->list->listed($ref);
    }

    /**
     * The Botcake page ID of each of $pages (listed pages, so the viewer's company and team), with one read of the
     * page_id rows of those pages only (the page_name index). @return array<string, string> page key => page ID
     */
    private function pageIds(array $pages): array
    {
        if (! $pages) {
            return [];
        }
        $names = $this->settings->spellings(array_map(fn ($p) => $this->settings->pageKey((string) $p), $pages));
        $out = [];
        foreach (array_chunk($names, 500) as $chunk) {
            foreach (PageSetting::whereIn('page_name', $chunk)->where('provider', 'botcake')->where('key', 'page_id')->where('active', true)
                ->whereNotIn('page_name', Company::allPages())->orderBy('id')->get(['id', 'page_name', 'key', 'value', 'is_secret']) as $r) {
                $out[$this->settings->pageKey((string) $r->page_name)] = trim((string) $r->plainValue());
            }
        }

        return $out;
    }

    /** The editor of one page: every field with its value, the page's state, and the names of the other pages (switcher). */
    /** The page's Meta page ID (Botcake page_id), '' when it has none. */
    public function pageId(string $page): string
    {
        return trim((string) $this->settings->get($page, 'botcake', 'page_id'));
    }

    public function editor(string $page): array
    {
        $values = $this->settings->all($page, ChatbotFields::PROVIDER);
        $secret = $this->secretKeys($page);
        $type = PageType::of($page);
        $fields = [];
        $generated = $this->generatedKeys($page);
        foreach ($this->typedFields($type) as $f) {
            $isSecret = isset($secret[$f['key']]);
            // Spec 450: whether the saved value came from a Generate result (the screen shows "From Generate").
            $fields[] = $f + ['value' => $isSecret ? '' : (string) ($values[$f['key']] ?? ''), 'secret' => $isSecret, 'generated' => isset($generated[$f['key']])]
                + ($isSecret ? ['editable' => false] : []);
        }
        foreach ($fields as &$f) if ($f['key'] === ShopDetails::KEY) $f['value'] = ShopDetails::build($page, $values);
        unset($f);

        $flowId = (int) ($values['flow_id'] ?? 0);
        $flowNames = Schema::hasTable('chatbot_flows') ? \App\Models\ChatbotFlow::orderBy('name')->pluck('name', 'id') : collect();
        $flow = $flowId ? ($flowNames[$flowId] ?? null) : null;
        // Spec 441 (amendment 441-4): the page's own flow, and whether a default linked it when the page was new; or none.
        $inUse = $this->safely(fn () => DefaultFlows::inUseFor($page, (string) ($values['flow_id'] ?? '')), ['source' => DefaultFlows::NONE, 'flow_id' => null, 'name' => null, 'from_default' => null]);
        $provider = ChatbotProvider::name($page);
        $pageId = trim((string) $this->settings->get($page, 'botcake', 'page_id'));
        $problems = $this->problems()[$this->settings->pageKey($page)] ?? [];
        $edits = $this->lastEdits([$page]);
        $canSetUp = $this->canSetUp();

        $others = [];
        $listed = $this->list->pages();
        $ids = $this->pageIds($listed);
        foreach ($listed as $p) $others[] = ['page' => $p, 'page_id' => ($ids[$this->settings->pageKey($p)] ?? '') ?: null];

        return [
            'page' => [
                'page' => $page, 'page_id' => $pageId ?: null, 'active' => ($values['active'] ?? '1') !== '0',
                'provider' => $provider, 'replies_via' => $provider === ChatbotProvider::GATEWAY ? Gateways::label(Gateways::active($page)) : 'Botcake', 'bot_type' => self::botType($provider),
                'flow' => $flow, 'flow_text' => $flow === null && trim((string) ($values['flow'] ?? '')) !== '' ? (string) $values['flow'] : null,
                'flow_in_use' => $inUse,
                'status' => self::status($problems, $flow), 'team' => $this->teams()[Company::pageKey($page)] ?? null,
                'today' => (int) ($this->todayChats()[$pageId] ?? 0), 'edited' => $edits[$this->settings->pageKey($page)] ?? null,
                'connected' => $this->safely(fn () => app(ChatbotConnections::class)->connected($page), []),
                'ai' => $this->safely(fn () => app(ChatbotAiSettings::class)->row($page), null),
                'reply_mode' => $this->safely(fn () => app(AdGroups::class)->adBased($page), false) ? AdGroups::MODE_AD : 'page',
                'can_set_up' => $canSetUp,
                // Spec 424: the page's type, and its booking services (Generate's services of an Appointments page).
                'page_type' => $type,
                'booking_services' => $type === BusinessType::APPOINTMENTS ? $this->safely(fn () => $this->bookingServices($page), []) : [],
            ],
            'fields' => $fields,
            'groups' => self::groups($type),
            'page_types' => PageType::TYPES,
            'flows' => $flowNames->values()->all(),
            'providers' => ['botcake' => 'Botcake'] + (ChatbotProvider::gatewayReady() ? ['gateway' => 'Forbeast gateway'] : []),
            'row_columns' => $this->rowColumns(),
            'pages' => $others,
            'followup_timing' => (object) $this->followupTiming($page),
        ];
    }

    /** Spec 424: the page's active booking services, as Generate fills them in. @return array<int, array{name: string, minutes: int, price: string}> */
    private function bookingServices(string $page): array
    {
        if (!Schema::hasTable('booking_services')) return [];
        $co = Company::ofPage($page) ?? Company::current();
        $out = [];
        foreach (app(\App\Services\Bookings\BookingSetup::class)->services($co, $page) as $s) {
            if (!$s->active) continue;
            $price = $s->price === null ? '' : (fmod((float) $s->price, 1.0) === 0.0 ? (string) (int) $s->price : (string) $s->price);
            $out[] = ['name' => (string) $s->name, 'minutes' => (int) $s->duration_min, 'price' => $price];
        }

        return $out;
    }

    /**
     * The real send timing of each follow-up step (spec 421-2): the follow-ups are sent by the sequence steps that the
     * page's flow subscribes to; a step whose flow uses {{Seq N}} or {{Seq Img N}} sends follow-up N after its delay.
     * @return array<int, string> N => "After 3 hours" (only the follow-ups a sequence step sends)
     */
    public function followupTiming(string $page): array
    {
        try {
            $flow = app(FlowFields::class)->pageFlow($page);
            if ($flow === null || !Schema::hasTable('chatbot_sequence_steps')) return [];
            $seqIds = [];
            foreach ((array) (($flow->graph ?? [])['nodes'] ?? []) as $n) {
                $c = (array) ($n['config'] ?? []);
                if (($n['type'] ?? '') === 'sequence' && ($c['action'] ?? '') === 'subscribe' && (int) ($c['sequence_id'] ?? 0) > 0) $seqIds[] = (int) $c['sequence_id'];
            }
            if (!$seqIds) return [];
            $byName = [];
            foreach ($this->fields->columns() as $c) {
                if (!preg_match('/^seq_(?:img_)?(\d+)$/', $c['key'], $m)) continue;
                $byName[ChatbotVars::norm($c['key'])] = (int) $m[1];
                $byName[ChatbotVars::norm($c['label'])] = (int) $m[1];
            }
            $steps = \App\Models\ChatbotSequenceStep::whereIn('sequence_id', $seqIds)->where('active', true)->whereNotNull('flow_id')->orderBy('sequence_id')->orderBy('position')->get();
            $flows = \App\Models\ChatbotFlow::whereIn('id', $steps->pluck('flow_id')->unique())->get()->keyBy('id');
            $out = [];
            foreach ($steps as $s) {
                $f = $flows[$s->flow_id] ?? null;
                if ($f === null) continue;
                foreach (ChatbotPageCheck::names(is_array($f->graph) ? $f->graph : []) as $name) {
                    $n = $byName[$name] ?? null;
                    if ($n === null || isset($out[$n])) continue;
                    $amount = max(0, (int) $s->delay_amount);
                    $unit = rtrim((string) $s->delay_unit, 's');
                    $out[$n] = $amount === 0 ? 'Right away' : 'After ' . $amount . ' ' . $unit . ($amount === 1 ? '' : 's');
                }
            }
            ksort($out);

            return $out;
        } catch (Throwable $e) {
            report($e);
            return [];
        }
    }

    /** The page's values for "From another page" of Paste values: every editable field that is not secret, key => value. */
    public function values(string $page): array
    {
        $values = $this->settings->all($page, ChatbotFields::PROVIDER);
        $secret = $this->secretKeys($page);
        $out = [];
        foreach ($this->fields() as $f) {
            if (!$f['editable'] || isset($secret[$f['key']])) continue;
            $out[$f['key']] = (string) ($values[$f['key']] ?? '');
        }

        return ['page' => $page, 'values' => $out];
    }

    /**
     * Copy values: the page's row exactly as the old grid's Copy gives it (copyColumns), as one tab-separated line for
     * Google Sheets. A secret value is left blank (never copied, as the old Copy).
     */
    public function row(string $page): array
    {
        $values = $this->settings->all($page, ChatbotFields::PROVIDER);
        $secret = $this->secretKeys($page);
        $columns = $this->copyColumns();
        $cells = [];
        foreach ($columns as $c) {
            $cells[] = match ($c['key']) {
                ShopDetails::KEY => ShopDetails::build($page, $values),
                default => isset($secret[$c['key']]) ? '' : (string) ($values[$c['key']] ?? ''),
            };
        }

        return ['page' => $page, 'columns' => array_column($columns, 'key'), 'cells' => $cells, 'text' => self::tsv([$cells])];
    }

    /** Tab-separated rows as Google Sheets reads them (the old ChatbotPaste.toTsv). */
    public static function tsv(array $rows): string
    {
        return implode("\n", array_map(fn ($r) => implode("\t", array_map(function ($v) {
            $v = (string) $v;
            return preg_match('/[\t\n\r"]/', $v) ? '"' . str_replace('"', '""', $v) . '"' : $v;
        }, $r)), $rows));
    }

    /** @return array<string, true> the keys whose active row on the page is secret (never shown, copied or changed here) */
    private function secretKeys(string $page): array
    {
        $out = [];
        foreach ($this->settings->pageQuery($page)->where('provider', ChatbotFields::PROVIDER)->where('active', true)->where('is_secret', true)->pluck('key') as $k) $out[(string) $k] = true;

        return $out;
    }

    /**
     * Spec 450: the keys whose saved value (the newest active row) was saved from a Generate result: its row's source is
     * PageGenerate::SOURCE. One read of the page's active rows' key and source. @return array<string, true>
     */
    public function generatedKeys(string $page): array
    {
        if (!Schema::hasColumn('page_settings', 'source')) return [];
        $out = [];
        foreach ($this->settings->pageQuery($page)->where('provider', ChatbotFields::PROVIDER)->where('active', true)->orderBy('id')->get(['id', 'key', 'source']) as $r) {
            if ((string) $r->source === PageGenerate::SOURCE) $out[(string) $r->key] = true;
            else unset($out[(string) $r->key]);
        }

        return $out;
    }

    /**
     * Spec 456: the keys "written by hand": only values a person edited after the last Generate. The last Generate is the
     * page's newest row saved from a Generate result (PageGenerate::SOURCE); a key is hand-written when its newest active
     * row came after it, is not from Generate, and was saved by a person (created_by). A page never saved from Generate
     * has none. @return array<string, true>
     */
    public function handKeys(string $page): array
    {
        return $this->handInfo($page)['hand'];
    }

    /**
     * Spec 456 with amendment 456-4: per key, whether Generate ever wrote it (a row with source 'generate'), and, for those,
     * whether a person saved it after that key's own last Generate (written by hand). A key Generate never wrote is the
     * team's own (421b-2: the caller compares it with the new value).
     * @return array{generated: array<string, true>, hand: array<string, true>}
     */
    public function handInfo(string $page): array
    {
        if (!Schema::hasColumn('page_settings', 'source')) return ['generated' => [], 'hand' => []];
        $rows = $this->settings->pageQuery($page)->where('provider', ChatbotFields::PROVIDER)->orderBy('id')->get(['id', 'key', 'source', 'created_by', 'active']);
        $last = [];
        $newest = [];
        foreach ($rows as $r) {
            $key = (string) $r->key;
            if ((string) $r->source === PageGenerate::SOURCE) $last[$key] = max($last[$key] ?? 0, (int) $r->id);
            if ($r->active) $newest[$key] = $r;
        }
        $hand = [];
        foreach ($newest as $key => $r) {
            if (isset($last[$key]) && (int) $r->id > $last[$key] && (string) $r->source !== PageGenerate::SOURCE && (int) $r->created_by > 0) $hand[$key] = true;
        }

        return ['generated' => array_fill_keys(array_keys($last), true), 'hand' => $hand];
    }

    // ---- Save ----

    /**
     * The one Save of the editor: every change of the draft in one transaction, all or nothing. $changes: key =>
     * {value, was}: `was` is the value the editor loaded; a field someone changed since is a conflict (409, nothing
     * saved) unless $force. An empty value clears the field. $flow (when the draft changed it): a flow name, or '' for
     * none. Every write is PageSettings::set or deactivate with the person's id, so History has every version.
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function save(string $page, mixed $changes, mixed $flow, bool $force, mixed $flowWas = null, mixed $pageType = null, mixed $pageTypeWas = null): array
    {
        if (!is_array($changes) || array_is_list($changes) && $changes !== []) return [422, ['error' => 'The changes could not be read. Reload the page.']];
        if (count($changes) > self::MAX_CHANGES) return [422, ['error' => 'At most ' . self::MAX_CHANGES . ' fields per save.']];
        $byKey = [];
        foreach ($this->fields() as $f) $byKey[$f['key']] = $f;
        $secret = $this->secretKeys($page);
        $current = $this->settings->all($page, ChatbotFields::PROVIDER);

        $todo = [];
        $errors = [];
        $conflicts = [];
        $fromGenerate = [];
        foreach ($changes as $key => $c) {
            $key = strtolower((string) $key);
            // '' arrives as null (the app turns empty strings into null): both are an empty value.
            $text = fn (string $k) => is_array($c) && array_key_exists($k, $c) && (is_string($c[$k]) || $c[$k] === null) ? self::lines((string) $c[$k]) : null;
            $value = $text('value');
            $was = $text('was');
            $f = $byKey[$key] ?? null;
            if ($f === null || !$f['editable'] || isset($secret[$key])) { $errors[$key] = 'This field cannot be changed here.'; continue; }
            if ($value === null || $was === null) { $errors[$key] = 'The value must be text.'; continue; }
            if ($key === 'product_photos') $value = implode("\n", array_values(array_filter(array_map('trim', explode("\n", $value)), fn ($l) => $l !== '')));
            if ($error = $this->valueError($key, $value)) { $errors[$key] = $error; continue; }
            // Amendment 421-4: the stored value read as the editor shows it (CRLF as LF, the same trim), so a value saved
            // with Windows line ends is no conflict.
            $now = self::lines((string) ($current[$key] ?? ''));
            if ($now === $value) continue; // already so: nothing to write, never a conflict
            if (!$force && $now !== $was) $conflicts[] = ['key' => $key, 'label' => $f['label'], 'current' => $now];
            $todo[$key] = $value;
            // Spec 450: a value put in from a Generate result carries its token; it is marked as Generate's only when
            // that result (the person's own, this page) wrote exactly this value. Anything else is the person's own.
            $token = is_array($c) && is_string($c['generate'] ?? null) ? $c['generate'] : '';
            if ($token !== '' && $value !== '' && app(PageGenerate::class)->wrote($token, $page, $key, $value)) $fromGenerate[$key] = true;
        }
        $flowName = null;
        if ($flow !== null) {
            $flowName = is_string($flow) ? trim($flow) : null;
            $names = Schema::hasTable('chatbot_flows') ? \App\Models\ChatbotFlow::pluck('name')->all() : [];
            if ($flowName === null || ($flowName !== '' && !in_array($flowName, $names, true))) $errors['flow'] = 'Pick a flow from the list.';
            // Amendment 421-4: the same conflict check as the fields: the flow the editor loaded (flow_was) is still the
            // page's flow. An answer without flow_was is not checked.
            $had = (int) ($current['flow_id'] ?? 0);
            $hadName = $had && Schema::hasTable('chatbot_flows') ? (string) \App\Models\ChatbotFlow::whereKey($had)->value('name') : '';
            if ($flowName !== null && !$force && is_string($flowWas) && trim($flowWas) !== $hadName && $flowName !== $hadName) {
                $conflicts[] = ['key' => 'flow', 'label' => 'Flow', 'current' => $hadName];
            }
        }
        // Spec 424: the page's type from Overview (Orders or Appointments), saved with the rest.
        $typeTo = null;
        if ($pageType !== null) {
            $typeTo = is_string($pageType) ? mb_strtolower(trim($pageType)) : '';
            $typeNow = PageType::of($page);
            if (!isset(PageType::TYPES[$typeTo])) $errors['page_type'] = 'Pick Orders or Appointments.';
            elseif ($typeTo === $typeNow) $typeTo = null;
            // Amendment 424-1: the same conflict check as the flow: the type the editor loaded (page_type_was) is still
            // the page's type. An answer without page_type_was is not checked.
            elseif (!$force && is_string($pageTypeWas) && mb_strtolower(trim($pageTypeWas)) !== $typeNow) {
                $conflicts[] = ['key' => 'page_type', 'label' => 'Type', 'current' => PageType::TYPES[$typeNow] ?? $typeNow, 'value' => $typeNow];
            }
        }
        if ($errors) {
            return [422, ['error' => count($errors) . (count($errors) === 1 ? ' field' : ' fields') . ' cannot be saved, so nothing was saved.',
                'errors' => array_map(fn ($k, $e) => ['key' => (string) $k, 'label' => $byKey[$k]['label'] ?? (string) $k, 'error' => $e], array_keys($errors), $errors)]];
        }
        if ($conflicts) {
            return [409, ['error' => 'Someone else changed ' . count($conflicts) . (count($conflicts) === 1 ? ' field' : ' fields') . ' since you opened this page. Nothing was saved.',
                'conflicts' => $conflicts]];
        }

        $saved = 0;
        // Amendment 421-4: the fields and the flow in one transaction, all or nothing.
        DB::transaction(function () use ($page, $todo, &$saved, $flowName, $current, $typeTo, $fromGenerate) {
            if ($typeTo !== null) {
                $this->settings->set($page, ChatbotFields::PROVIDER, PageType::KEY, $typeTo, false, Auth::id());
                $saved++;
            }
            foreach ($todo as $key => $value) {
                if ($value === '') {
                    $actives = $this->settings->pageQuery($page)->where('provider', ChatbotFields::PROVIDER)->where('key', $key)->where('active', true)->get();
                    foreach ($actives as $s) $this->settings->deactivate($s, Auth::id());
                    $saved += $actives->isNotEmpty() ? 1 : 0;
                } else {
                    $saved += $this->settings->set($page, ChatbotFields::PROVIDER, $key, $value, false, Auth::id(), false, isset($fromGenerate[$key]) ? PageGenerate::SOURCE : null)['status'] !== 'unchanged' ? 1 : 0;
                }
            }
            if ($flowName !== null) {
                $model = $flowName === '' ? null : \App\Models\ChatbotFlow::where('name', $flowName)->first();
                if (($model?->id ?? 0) !== (int) ($current['flow_id'] ?? 0)) {
                    app(ChatbotPage::class)->link($page, $model, Auth::id());
                    $saved++;
                }
            }
        });
        PageSettings::forget($page);
        if ($saved) Cache::forget(ChatbotFields::LABELS_CACHE);
        if ($typeTo !== null) BusinessType::syncNav();

        return [200, ['saved' => $saved, 'editor' => $this->editor($page)]];
    }

    /** A text value as the editor compares and writes it: CRLF and CR as LF, trimmed (amendment 421-4). */
    private static function lines(string $value): string
    {
        return trim(str_replace(["\r\n", "\r"], "\n", $value));
    }

    /** The checks of one value: the old grid's (ChatbotFields::valueError), and up to MAX_PHOTOS links for product photos. */
    public function valueError(string $key, string $value): ?string
    {
        if ($key === 'product_photos') {
            if ($value === '') return null;
            $lines = explode("\n", $value);
            if (count($lines) > self::MAX_PHOTOS) return 'At most ' . self::MAX_PHOTOS . ' product photos.';
            foreach ($lines as $l) {
                if (!(filter_var($l, FILTER_VALIDATE_URL) && in_array(strtolower((string) parse_url($l, PHP_URL_SCHEME)), ['http', 'https'], true))) {
                    return 'Use photo links that start with http:// or https://, one per line.';
                }
            }

            return null;
        }

        return ChatbotFields::valueError($key, $value);
    }

    /** The set-up roles (as the old grid): the bot switch, Replies via, Connections and + Page. */
    public function canSetUp(): bool
    {
        $role = preg_replace('/\s+/u', ' ', trim((string) (Auth::user()?->employeeProfile?->role ?? Auth::user()?->role ?? '')));

        return \App\Support\AccountRoles::isCeoOrOwner($role) || in_array($role, \App\Http\Controllers\ChatbotController::SETUP_ROLES, true);
    }

    private function safely(\Closure $read, mixed $fallback): mixed
    {
        try {
            return $read();
        } catch (Throwable $e) {
            report($e);
            return $fallback;
        }
    }
}
