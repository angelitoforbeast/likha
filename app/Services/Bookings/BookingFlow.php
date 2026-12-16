<?php

namespace App\Services\Bookings;

use App\Models\ChatbotFlow;
use App\Services\Chatbot\ChatbotPage;
use App\Services\Chatbot\FlowGraph;
use App\Services\Chatbot\TableSettings;
use App\Services\Chatbot\TableSources;
use App\Services\PageSettings;
use App\Support\BusinessType;
use App\Support\Company;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 412: the ready-made pieces of the booking flow.
 *
 * Sources: the three API sources of the flow API (BookingFlowApiController), internal, on the company's own site address
 * (added to "Trusted internal API hosts" when missing), with the company's booking key as their key (X-Booking-Key):
 * - "Bookings: open times" (GET, lookup only, so the Test tab calls it): Get row by `lookup` = "{{page_name}} |
 *   {{booking_date}} | {{booking_service}}" (a fourth piece, the staff member, is optional); fields lookup, date, date_label, day, service, staff,
 *   times, count, first;
 * - "Bookings: book" (POST): Insert row with page, psid, customer_name, phone, service, staff, date, time, notes and the
 *   custom field keys of the company's services (a key added later is a new line in the source's Fields);
 * - "Bookings: change" (POST): Update row by id or psid with page, action (reschedule, cancel, confirm), date, time, staff,
 *   reason.
 * A source of that name already there is updated (link and key), never doubled.
 *
 * The booking flow: existing step types only (AI, Get row, Condition, Send message, Insert row), for one page. Create
 * never replaces a page's flow: a page that has one is refused.
 */
class BookingFlow
{
    public const NAMES = ['open' => 'Bookings: open times', 'book' => 'Bookings: book', 'change' => 'Bookings: change'];
    public const OPEN_FIELDS = ['lookup', 'date', 'date_label', 'day', 'service', 'staff', 'times', 'count', 'first'];
    public const BOOK_FIELDS = ['page', 'psid', 'customer_name', 'phone', 'service', 'staff', 'date', 'time', 'notes', 'id', 'status'];
    public const CHANGE_FIELDS = ['id', 'psid', 'page', 'action', 'date', 'time', 'staff', 'reason', 'status'];
    public const LOOKUP = '{{page_name}} | {{booking_date}} | {{booking_service}}';

    public function __construct(private TableSources $sources, private TableSettings $tables, private BookingSettings $settings, private BookingSetup $setup,
        private PageSettings $pageSettings, private ChatbotPage $chatbotPage)
    {
    }

    /**
     * Make (or refresh) the three sources for $co. A new company key is made when the company has none.
     * @return array{open: string, book: string, change: string} source ids
     */
    public function ensureSources(string $co, ?int $userId): array
    {
        if (!BusinessType::appointments($co)) throw new BookingError('not_found', 'Bookings are for Appointments companies.');

        return Company::as($co, function () use ($co, $userId) {
            $base = rtrim(Company::siteUrl($co), '/');
            $host = TableSources::host($base . '/x');
            if (!str_starts_with(strtolower($base), 'https://') || $host === '') throw BookingError::invalid('The site address (' . $base . ') must be an https:// address for the flow to call it.');
            $hosts = $this->tables->apiHosts();
            if (!in_array($host, $hosts, true) && ($e = $this->tables->saveHosts(implode("\n", [...$hosts, $host]), $userId))) throw BookingError::invalid($e);
            $key = $this->settings->apiKey($co);
            if ($key === '') $key = $this->settings->newApiKey($co, $userId);

            $custom = [];
            foreach ($this->companyServiceKeys($co) as $k) if (!in_array($k, self::BOOK_FIELDS, true)) $custom[] = $k;
            $want = [
                'open' => ['name' => self::NAMES['open'], 'kind' => 'api', 'url' => $base . '/api/bookings/flow/open-times?q={{value}}', 'method' => 'GET', 'internal' => '1',
                    'auth_header' => 'X-Booking-Key', 'fields' => implode("\n", self::OPEN_FIELDS), 'lookup_only' => '1'],
                'book' => ['name' => self::NAMES['book'], 'kind' => 'api', 'url' => $base . '/api/bookings/flow/book', 'method' => 'POST', 'internal' => '1',
                    'auth_header' => 'X-Booking-Key', 'fields' => implode("\n", array_slice([...self::BOOK_FIELDS, ...$custom], 0, TableSources::MAX_FIELDS))],
                'change' => ['name' => self::NAMES['change'], 'kind' => 'api', 'url' => $base . '/api/bookings/flow/change', 'method' => 'POST', 'internal' => '1',
                    'auth_header' => 'X-Booking-Key', 'fields' => implode("\n", self::CHANGE_FIELDS)],
            ];
            $have = [];
            foreach ($this->sources->all() as $s) $have[$s['name']] ??= $s['id'];
            $ids = [];
            foreach ($want as $k => $in) {
                $r = isset($have[$in['name']]) ? $this->sources->update($have[$in['name']], $in, $key, false, $userId) + ['id' => $have[$in['name']]] : $this->sources->add($in, $key, $userId);
                if ($r['error'] !== null) throw BookingError::invalid($in['name'] . ': ' . $r['error']);
                $ids[$k] = (string) $r['id'];
            }

            return $ids;
        });
    }

    /** The custom field keys of the company's services (every page), for the book source's fields. @return list<string> */
    private function companyServiceKeys(string $co): array
    {
        $q = \App\Models\BookingService::query()->select('fields');
        $keys = [];
        foreach (Company::scopeHost($q, 'host_scope', $co)->limit(1000)->get() as $s) foreach ((array) ($s->fields ?? []) as $f) if (!empty($f['key'])) $keys[$f['key']] = true;

        return array_keys($keys);
    }

    /** The page's flow (chatbot.flow_id), or null. */
    public function pageFlow(string $page): ?ChatbotFlow
    {
        $id = trim((string) $this->pageSettings->get($page, 'chatbot', 'flow_id'));

        return ctype_digit($id) ? ChatbotFlow::find((int) $id) : null;
    }

    /**
     * "Create booking flow": the sources, then a new published flow from the template, linked to the page. Refused when
     * the page already has a flow (never replaced).
     */
    public function create(string $co, string $page, ?int $userId): ChatbotFlow
    {
        if ($this->pageFlow($page) !== null) throw BookingError::invalid('This page already has a flow; the booking flow is not put in its place. Pick it on the page settings if you want it.');
        $ids = $this->ensureSources($co, $userId);
        $services = array_map(fn ($s) => (string) $s->name, $this->setup->services($co, $page, true));
        try {
            $graph = FlowGraph::clean(self::graph($ids, $services));
            if ($problem = FlowGraph::publishProblems($graph)) throw new \InvalidArgumentException($problem);
        } catch (\InvalidArgumentException $e) {
            throw BookingError::invalid('The booking flow could not be made: ' . mb_substr($e->getMessage(), 0, 200));
        }
        $base = 'Booking – ' . mb_substr($page, 0, 80);
        $name = $base;
        for ($i = 2; ChatbotFlow::where('name', $name)->exists(); $i++) $name = $base . ' (' . $i . ')';

        return DB::transaction(function () use ($name, $graph, $page, $userId) {
            $flow = ChatbotFlow::create(['name' => $name, 'graph' => $graph, 'updated_by' => $userId]);
            $flow->forceFill(['published_at' => now()] + (Schema::hasColumn('chatbot_flows', 'published_by') ? ['published_by' => $userId] : []))->save();
            if (Schema::hasTable('chatbot_flow_versions')) {
                DB::table('chatbot_flow_versions')->insert(['flow_id' => $flow->id, 'graph' => json_encode($graph), 'note' => 'Booking flow (spec 412)', 'published_by' => $userId, 'created_at' => now()]);
            }
            $this->chatbotPage->link($page, $flow, $userId);

            return $flow->fresh();
        });
    }

    /**
     * The template graph. $ids: the three source ids; $services: the page's service names (put in the AI's instructions).
     */
    public static function graph(array $ids, array $services): array
    {
        $list = $services ? implode(', ', $services) : '(no services yet)';
        $node = fn (string $id, string $type, int $x, int $y, array $c) => ['id' => $id, 'type' => $type, 'x' => $x, 'y' => $y, 'config' => $c];
        $ai = fn (string $system, string $saveTo, string $user = '{{last_input}}', int $tokens = 60) => ['model' => 'gpt-4o-mini', 'system' => $system, 'user' => $user,
            'history' => 10, 'max_tokens' => $tokens, 'save_to' => $saveTo, 'send' => false];
        $open = fn () => ['source' => $ids['open'], 'column' => 'lookup', 'value' => self::LOOKUP, 'pick' => 'newest', 'match' => 'exact',
            'save' => [['column' => 'date', 'field' => 'booking_date'], ['column' => 'date_label', 'field' => 'booking_day'], ['column' => 'times', 'field' => 'booking_times'],
                ['column' => 'count', 'field' => 'booking_count'], ['column' => 'first', 'field' => 'booking_first']]];

        $nodes = [
            $node('n1', 'start', 0, 0, []),
            $node('n2', 'ai', 260, 0, $ai("Today is {{current_date}} (Manila). Read the date the customer asks for an appointment and answer with that date only, as YYYY-MM-DD. If they give no date, answer with today's date.", 'booking_date')),
            $node('n3', 'ai', 520, 0, $ai('The services are: ' . $list . '. Answer with the one service the customer wants, written exactly as in the list. If it is not clear, answer with the first service.', 'booking_service')),
            $node('n4', 'get_row', 780, 0, $open()),
            $node('n5', 'condition', 1040, 0, ['rows' => [['variable' => 'booking_count', 'rule' => 'is', 'value' => '0']]]),
            $node('n6', 'send', 1300, -160, ['items' => [['type' => 'text', 'value' => 'Sorry, there are no open times for {{booking_service}} on {{booking_day}}. Which other date works for you?']], 'wait' => false]),
            $node('n7', 'ai', 1300, 80, $ai('You book appointments for this page. Tell the customer, in their language, the open times for {{booking_service}} on {{booking_day}}: {{booking_times}}. Ask which time they want. Keep it short.', 'booking_answer', '{{last_input}}', 200)),
            $node('n8', 'send', 1560, 80, ['items' => [['type' => 'text', 'value' => '{{booking_answer}}']], 'wait' => true, 'save_to' => 'booking_reply']),
            $node('n9', 'ai', 1820, 80, $ai('The open times are: {{booking_times}}. Answer with the one time the customer picked, exactly as written in the list (e.g. 9:00 AM). If they did not pick one, answer with {{booking_first}}.', 'booking_time')),
            $node('n10', 'insert_row', 2080, 80, ['source' => $ids['book'], 'values' => [
                ['column' => 'page', 'value' => '{{page_name}}'], ['column' => 'psid', 'value' => '{{psid}}'], ['column' => 'customer_name', 'value' => '{{full_name}}'],
                ['column' => 'service', 'value' => '{{booking_service}}'],
                ['column' => 'date', 'value' => '{{booking_date}}'], ['column' => 'time', 'value' => '{{booking_time}}'],
            ]]),
            $node('n11', 'send', 2340, 0, ['items' => [['type' => 'text', 'value' => "You're booked: {{booking_service}} on {{booking_day}} at {{booking_time}} (Manila time). We'll send you a reminder before your appointment."]], 'wait' => false]),
            $node('n12', 'get_row', 2340, 240, $open()),
            $node('n13', 'ai', 2600, 240, $ai('The time the customer picked was just taken. Say so briefly, in their language, and offer these open times for {{booking_service}} on {{booking_day}}: {{booking_times}}. Ask which one they want.', 'booking_answer', '{{last_input}}', 200)),
            $node('n14', 'send', 2860, 240, ['items' => [['type' => 'text', 'value' => '{{booking_answer}}']], 'wait' => true, 'save_to' => 'booking_reply']),
            $node('n15', 'send', 1040, 240, ['items' => [['type' => 'text', 'value' => "Sorry, I couldn't check the schedule right now. Please try again in a few minutes."]], 'wait' => false]),
        ];
        $edges = [
            ['from' => 'n1', 'port' => 'next', 'to' => 'n2'], ['from' => 'n2', 'port' => 'success', 'to' => 'n3'], ['from' => 'n3', 'port' => 'success', 'to' => 'n4'],
            ['from' => 'n4', 'port' => 'found', 'to' => 'n5'], ['from' => 'n4', 'port' => 'not_found', 'to' => 'n15'], ['from' => 'n4', 'port' => 'failed', 'to' => 'n15'],
            ['from' => 'n5', 'port' => 'row_1', 'to' => 'n6'], ['from' => 'n5', 'port' => 'no', 'to' => 'n7'], ['from' => 'n7', 'port' => 'success', 'to' => 'n8'],
            ['from' => 'n8', 'port' => 'reply', 'to' => 'n9'], ['from' => 'n9', 'port' => 'success', 'to' => 'n10'],
            ['from' => 'n10', 'port' => 'next', 'to' => 'n11'], ['from' => 'n10', 'port' => 'failed', 'to' => 'n12'],
            ['from' => 'n12', 'port' => 'found', 'to' => 'n13'], ['from' => 'n12', 'port' => 'not_found', 'to' => 'n15'], ['from' => 'n12', 'port' => 'failed', 'to' => 'n15'],
            ['from' => 'n13', 'port' => 'success', 'to' => 'n14'], ['from' => 'n14', 'port' => 'reply', 'to' => 'n9'],
        ];

        return ['nodes' => $nodes, 'edges' => $edges];
    }
}
