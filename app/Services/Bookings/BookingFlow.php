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
 *   {{booking_date}} | {{booking_service}} | {{booking_staff}}" (the staff piece is optional; "any" = any staff member); fields lookup, date, date_label, day, service, staff,
 *   times, count, first;
 * - "Bookings: book" (POST): Insert row with page, psid, customer_name, phone, service, staff, date, time, notes and the
 *   custom field keys of the company's services (a key added later is a new line in the source's Fields);
 * - "Bookings: change" (POST): Update row by id or psid with page, action (reschedule, cancel, confirm), date, time, staff,
 *   reason.
 * A source of that name already there is updated (link and key), never doubled.
 *
 * The booking flow: existing step types only (AI, Get row, Condition, Send message, Insert row), for one page. Create
 * never replaces a page's flow: a page that has one is refused. Its customer fields (amendment 412-2) are CUSTOMER_FIELDS
 * and booking_<key> for each custom field of the page's services, made by its steps as every flow's customer fields are.
 */
class BookingFlow
{
    public const NAMES = ['open' => 'Bookings: open times', 'book' => 'Bookings: book', 'change' => 'Bookings: change'];
    public const OPEN_FIELDS = ['lookup', 'date', 'date_label', 'day', 'service', 'staff', 'times', 'count', 'first'];
    public const BOOK_FIELDS = ['page', 'psid', 'customer_name', 'phone', 'service', 'staff', 'date', 'time', 'notes', 'id', 'status'];
    public const CHANGE_FIELDS = ['id', 'psid', 'page', 'action', 'date', 'time', 'staff', 'reason', 'status'];
    public const LOOKUP = '{{page_name}} | {{booking_date}} | {{booking_service}} | {{booking_staff}}';
    /** The customer fields the flow saves (amendment 412-2), besides booking_<key> for each custom field of the services. */
    public const CUSTOMER_FIELDS = ['booking_date', 'booking_day', 'booking_service', 'booking_staff', 'customer_phone', 'booking_times', 'booking_count', 'booking_first',
        'booking_answer', 'booking_reply', 'booking_time'];
    /** At most this many custom fields are asked in the flow (the API refuses a booking whose required field is missing). */
    public const MAX_ASKED = 20;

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
     * the page already has a flow (never replaced). The flow's customer fields (the chatbot's custom fields of the page's
     * customers: CUSTOMER_FIELDS, and booking_<key> for each custom field of the page's services) are made by its steps
     * (save_to), as every flow's are, and show in the flow editor's field list.
     */
    public function create(string $co, string $page, ?int $userId): ChatbotFlow
    {
        if ($this->pageFlow($page) !== null) throw BookingError::invalid('This page already has a flow; the booking flow is not put in its place. Pick it on the page settings if you want it.');
        $ids = $this->ensureSources($co, $userId);
        $services = $this->setup->services($co, $page, true);
        $staff = array_map(fn ($s) => $s->label(), $this->setup->staff($co, $page, true));
        try {
            $graph = FlowGraph::clean(self::graph($ids, array_map(fn ($s) => (string) $s->name, $services), $staff, self::customFields($services)));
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
     * The custom fields of the services, once per key, with the services that ask for each (at most MAX_ASKED).
     * @param list<\App\Models\BookingService> $services
     * @return list<array{key: string, label: string, services: list<string>}>
     */
    public static function customFields(array $services): array
    {
        $out = [];
        foreach ($services as $s) {
            foreach ((array) ($s->fields ?? []) as $f) {
                $key = (string) ($f['key'] ?? '');
                if ($key === '') continue;
                $out[$key] ??= ['key' => $key, 'label' => (string) ($f['label'] ?? $key), 'services' => []];
                $out[$key]['services'][] = (string) $s->name;
            }
        }

        return array_slice(array_values($out), 0, self::MAX_ASKED);
    }

    /**
     * The template graph. $ids: the three source ids; $services and $staff: the page's names (in the AI's instructions);
     * $fields: customFields(). The steps, in order: the date, the service and the staff member the customer asks for (AI),
     * their mobile number and each custom field of their service (Send message and wait), the open times (Get row), the
     * offer and their pick (AI), then the booking (Insert row). A time just taken: the open times again and a new pick.
     */
    public static function graph(array $ids, array $services, array $staff = [], array $fields = []): array
    {
        $nodes = [];
        $edges = [];
        $n = 0;
        $x = 0;
        $add = function (string $type, array $c, int $y = 0) use (&$nodes, &$n, &$x): string {
            $id = 'n' . (++$n);
            $nodes[] = ['id' => $id, 'type' => $type, 'x' => $x, 'y' => $y, 'config' => $c];
            $x += 260;

            return $id;
        };
        $wire = function (string $from, string $port, string $to) use (&$edges) {
            $edges[] = ['from' => $from, 'port' => $port, 'to' => $to];
        };
        $ai = fn (string $system, string $saveTo, int $tokens = 60) => ['model' => 'gpt-4o-mini', 'system' => $system, 'user' => '{{last_input}}',
            'history' => 10, 'max_tokens' => $tokens, 'save_to' => $saveTo, 'send' => false];
        $ask = fn (string $text, string $saveTo) => ['items' => [['type' => 'text', 'value' => $text]], 'wait' => true, 'save_to' => $saveTo];
        $say = fn (string $text) => ['items' => [['type' => 'text', 'value' => $text]], 'wait' => false];
        $open = fn () => ['source' => $ids['open'], 'column' => 'lookup', 'value' => self::LOOKUP, 'pick' => 'newest', 'match' => 'exact',
            'save' => [['column' => 'date', 'field' => 'booking_date'], ['column' => 'date_label', 'field' => 'booking_day'], ['column' => 'times', 'field' => 'booking_times'],
                ['column' => 'count', 'field' => 'booking_count'], ['column' => 'first', 'field' => 'booking_first']]];
        $serviceList = $services ? implode(', ', $services) : '(no services yet)';
        $staffList = $staff ? implode(', ', $staff) : '(none)';

        $start = $add('start', []);
        $date = $add('ai', $ai("Today is {{current_date}} (Manila). Read the date the customer asks for an appointment and answer with that date only, as YYYY-MM-DD. If they give no date, answer with today's date.", 'booking_date'));
        $wire($start, 'next', $date);
        $service = $add('ai', $ai('The services are: ' . $serviceList . '. Answer with the one service the customer wants, written exactly as in the list. If it is not clear, answer with the first service.', 'booking_service'));
        $wire($date, 'success', $service);
        $who = $add('ai', $ai('The staff are: ' . $staffList . '. If the customer asks for one of them, answer with that name exactly as written in the list. Otherwise answer with: any', 'booking_staff'));
        $wire($service, 'success', $who);
        $phone = $add('send', $ask('May we have your mobile number, in case we need to reach you about your appointment?', 'customer_phone'));
        $wire($who, 'success', $phone);
        $pending = [[$phone, 'reply']]; // the ports the next step is wired from
        foreach ($fields as $f) {
            $q = $add('send', $ask('Please tell us your ' . mb_strtolower($f['label']) . '.', 'booking_' . $f['key']));
            $for = array_slice(array_values(array_unique($f['services'])), 0, FlowGraph::MAX_ROWS);
            if (count($for) < count($services)) {
                // Asked only when the service has the field; the others go on past it.
                $cond = $add('condition', ['rows' => array_map(fn ($s) => ['variable' => 'booking_service', 'rule' => 'is', 'value' => $s], $for)], 160);
                foreach ($pending as [$from, $port]) $wire($from, $port, $cond);
                foreach (array_keys($for) as $i) $wire($cond, 'row_' . ($i + 1), $q);
                $pending = [[$cond, 'no'], [$q, 'reply']];
                continue;
            }
            foreach ($pending as [$from, $port]) $wire($from, $port, $q);
            $pending = [[$q, 'reply']];
        }
        $find = $add('get_row', $open());
        foreach ($pending as [$from, $port]) $wire($from, $port, $find);
        $none = $add('condition', ['rows' => [['variable' => 'booking_count', 'rule' => 'is', 'value' => '0']]]);
        $wire($find, 'found', $none);
        $noTimes = $add('send', $say('Sorry, there are no open times for {{booking_service}} on {{booking_day}}. Which other date works for you?'), -200);
        $wire($none, 'row_1', $noTimes);
        $offer = $add('ai', $ai('You book appointments for this page. Tell the customer, in their language, the open times for {{booking_service}} on {{booking_day}}: {{booking_times}}. Ask which time they want. Keep it short.', 'booking_answer', 200));
        $wire($none, 'no', $offer);
        $offerSend = $add('send', $ask('{{booking_answer}}', 'booking_reply'));
        $wire($offer, 'success', $offerSend);
        $pick = $add('ai', $ai('The open times are: {{booking_times}}. Answer with the one time the customer picked, exactly as written in the list (e.g. 9:00 AM). If they did not pick one, answer with {{booking_first}}.', 'booking_time'));
        $wire($offerSend, 'reply', $pick);
        $values = [['column' => 'page', 'value' => '{{page_name}}'], ['column' => 'psid', 'value' => '{{psid}}'], ['column' => 'customer_name', 'value' => '{{full_name}}'],
            ['column' => 'phone', 'value' => '{{customer_phone}}'], ['column' => 'service', 'value' => '{{booking_service}}'], ['column' => 'staff', 'value' => '{{booking_staff}}'],
            ['column' => 'date', 'value' => '{{booking_date}}'], ['column' => 'time', 'value' => '{{booking_time}}']];
        foreach ($fields as $f) $values[] = ['column' => $f['key'], 'value' => '{{booking_' . $f['key'] . '}}'];
        $book = $add('insert_row', ['source' => $ids['book'], 'values' => $values]);
        $wire($pick, 'success', $book);
        $done = $add('send', $say("You're booked: {{booking_service}} on {{booking_day}} at {{booking_time}} (Manila time). We'll send you a reminder before your appointment."));
        $wire($book, 'next', $done);
        $again = $add('get_row', $open(), 260);
        $wire($book, 'failed', $again);
        $retry = $add('ai', $ai('The time the customer picked could not be booked. Say so briefly, in their language, and offer these open times for {{booking_service}} on {{booking_day}}: {{booking_times}}. Ask which one they want.', 'booking_answer', 200), 260);
        $wire($again, 'found', $retry);
        $retrySend = $add('send', $ask('{{booking_answer}}', 'booking_reply'), 260);
        $wire($retry, 'success', $retrySend);
        $wire($retrySend, 'reply', $pick);
        $sorry = $add('send', $say("Sorry, I couldn't check the schedule right now. Please try again in a few minutes."), 260);
        foreach ([[$find, 'not_found'], [$find, 'failed'], [$again, 'not_found'], [$again, 'failed']] as [$from, $port]) $wire($from, $port, $sorry);

        return ['nodes' => $nodes, 'edges' => $edges];
    }
}
