<?php

namespace App\Services\Bookings;

use App\Models\ChatbotFlow;
use App\Services\Chatbot\ChatbotPage;
use App\Services\Chatbot\FlowGraph;
use App\Services\PageSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 412: the ready booking flow of an Appointments page. Amendment 412-3: it is made of the booking steps of the flow
 * editor (BookingSteps: "Booking: open times" and "Booking: book"), which read and write the site's booking tables
 * directly; no API source, no key. The other steps are the existing AI, Send message and Condition steps.
 *
 * Create never replaces a page's flow: a page that has one is refused. Its customer fields (amendment 412-2) are
 * CUSTOMER_FIELDS and booking_<key> for each custom field of the page's services, made by its steps as every flow's are.
 */
class BookingFlow
{
    /** The customer fields the flow saves (amendment 412-2), besides booking_<key> for each custom field of the services. */
    public const CUSTOMER_FIELDS = ['booking_date', 'booking_day', 'booking_service', 'booking_staff', 'customer_phone', 'booking_times', 'booking_count', 'booking_first',
        'booking_answer', 'booking_reply', 'booking_time', 'booking_id', 'booking_status', 'booking_staff_name', 'booking_error'];
    /** At most this many custom fields are asked in the flow (a booking whose required field is missing goes to "failed"). */
    public const MAX_ASKED = 20;

    public function __construct(private BookingSetup $setup, private PageSettings $pageSettings, private ChatbotPage $chatbotPage)
    {
    }

    /** The page's flow (chatbot.flow_id), or null. */
    public function pageFlow(string $page): ?ChatbotFlow
    {
        $id = trim((string) $this->pageSettings->get($page, 'chatbot', 'flow_id'));

        return ctype_digit($id) ? ChatbotFlow::find((int) $id) : null;
    }

    /**
     * "Create booking flow": a new published flow from the template, linked to the page. Refused when the page already has
     * a flow (never replaced). The flow's customer fields are made by its steps (save_to and the booking steps' outputs),
     * as every flow's are, and show in the flow editor's field list.
     */
    public function create(string $co, string $page, ?int $userId): ChatbotFlow
    {
        // Spec 424: the page's type decides (its own, else its company's).
        if (!\App\Support\PageType::appointments($page, $co)) throw new BookingError('not_found', 'Bookings are for Appointments pages.');
        if ($this->pageFlow($page) !== null) throw BookingError::invalid('This page already has a flow; the booking flow is not put in its place. Pick it on the page settings if you want it.');
        $services = $this->setup->services($co, $page, true);
        $staff = array_map(fn ($s) => $s->label(), $this->setup->staff($co, $page, true));
        try {
            $graph = FlowGraph::clean(self::graph(array_map(fn ($s) => (string) $s->name, $services), $staff, self::customFields($services)));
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
     * The template graph. $services and $staff: the page's names (in the AI's instructions); $fields: customFields(). The
     * steps, in order: the date, the service and the staff member the customer asks for (AI), their mobile number and each
     * custom field of their service (Send message and wait), the open times (Booking: open times), the offer and their
     * pick (AI), then the booking (Booking: book). A time just taken: the open times again and a new pick.
     */
    public static function graph(array $services, array $staff = [], array $fields = []): array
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
        // The booking steps with their defaults (every input and output named; BookingSteps::clean fills the rest).
        $open = fn () => BookingSteps::clean('booking_open_times', []);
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
        $find = $add('booking_open_times', $open());
        foreach ($pending as [$from, $port]) $wire($from, $port, $find);
        $noTimes = $add('send', $say('Sorry, there are no open times for {{booking_service}} on {{booking_day}}. Which other date works for you?'), -200);
        $wire($find, 'none', $noTimes);
        $offer = $add('ai', $ai('You book appointments for this page. Tell the customer, in their language, the open times for {{booking_service}} on {{booking_day}}: {{booking_times}}. Ask which time they want. Keep it short.', 'booking_answer', 200));
        $wire($find, 'open', $offer);
        $offerSend = $add('send', $ask('{{booking_answer}}', 'booking_reply'));
        $wire($offer, 'success', $offerSend);
        $pick = $add('ai', $ai('The open times are: {{booking_times}}. Answer with the one time the customer picked, exactly as written in the list (e.g. 9:00 AM). If they did not pick one, answer with {{booking_first}}.', 'booking_time'));
        $wire($offerSend, 'reply', $pick);
        $book = BookingSteps::clean('booking_book', ['fields' => array_map(fn ($f) => ['key' => $f['key'], 'value' => '{{booking_' . $f['key'] . '}}'], $fields)]);
        $booked = $add('booking_book', $book);
        $wire($pick, 'success', $booked);
        $done = $add('send', $say("You're booked: {{booking_service}} on {{booking_day}} at {{booking_time}} (Manila time). We'll send you a reminder before your appointment."));
        $wire($booked, 'booked', $done);
        $again = $add('booking_open_times', $open(), 260);
        $wire($booked, 'taken', $again);
        $retry = $add('ai', $ai('The time the customer picked could not be booked. Say so briefly, in their language, and offer these open times for {{booking_service}} on {{booking_day}}: {{booking_times}}. Ask which one they want.', 'booking_answer', 200), 260);
        $wire($again, 'open', $retry);
        $wire($again, 'none', $noTimes);
        $retrySend = $add('send', $ask('{{booking_answer}}', 'booking_reply'), 260);
        $wire($retry, 'success', $retrySend);
        $wire($retrySend, 'reply', $pick);
        $sorry = $add('send', $say("Sorry, I couldn't book that: {{booking_error}} Please send the details again, or try again in a few minutes."), 260);
        foreach ([[$find, 'failed'], [$again, 'failed'], [$booked, 'failed']] as [$from, $port]) $wire($from, $port, $sorry);

        return ['nodes' => $nodes, 'edges' => $edges];
    }
}
