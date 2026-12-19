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
        $graph = $this->templateGraph($co, $page);
        $base = self::flowName($page);
        $name = $base;
        for ($i = 2; ChatbotFlow::where('name', $name)->exists(); $i++) $name = $base . ' (' . $i . ')';

        return DB::transaction(function () use ($name, $graph, $page, $userId) {
            $flow = ChatbotFlow::create(['name' => $name, 'graph' => $graph, 'updated_by' => $userId]);
            $flow->forceFill(['published_at' => now()] + (Schema::hasColumn('chatbot_flows', 'published_by') ? ['published_by' => $userId] : []))->save();
            if (Schema::hasTable('chatbot_flow_versions')) {
                DB::table('chatbot_flow_versions')->insert(['flow_id' => $flow->id, 'graph' => json_encode($graph), 'note' => self::CREATE_NOTE, 'published_by' => $userId, 'created_at' => now()]);
            }
            $this->chatbotPage->link($page, $flow, $userId);

            return $flow->fresh();
        });
    }

    /** The version note of a flow made by "Create booking flow", and of one refreshed from the template (specs 440, 442). */
    public const CREATE_NOTE = 'Booking flow (spec 412)';
    public const REFRESH_NOTE = 'Booking flow refreshed from the template (spec 442)';
    /** Spec 442: the notes of earlier refreshes, still the template's (a flow refreshed by 440 is unedited). */
    public const EARLIER_REFRESH_NOTES = ['Booking flow refreshed from the template (spec 440)'];
    /** At most this many version rows are read to tell whether the owner edited the flow (the editor keeps 50). */
    private const READ_VERSIONS = 60;

    /** "Booking – <page>", the name "Create booking flow" gives (a taken name gets " (2)", " (3)" …). */
    public static function flowName(string $page): string
    {
        return 'Booking – ' . mb_substr($page, 0, 80);
    }

    /** The template graph for the page as it is now (its services, staff and custom fields): cleaned and publishable. */
    public function templateGraph(string $co, string $page): array
    {
        $services = $this->setup->services($co, $page, true);
        $staff = array_map(fn ($s) => $s->label(), $this->setup->staff($co, $page, true));
        try {
            $graph = FlowGraph::clean(self::graph(array_map(fn ($s) => (string) $s->name, $services), $staff, self::customFields($services)));
            if ($problem = FlowGraph::publishProblems($graph)) throw new \InvalidArgumentException($problem);
        } catch (\InvalidArgumentException $e) {
            throw BookingError::invalid('The booking flow could not be made: ' . mb_substr($e->getMessage(), 0, 200));
        }

        return $graph;
    }

    /**
     * Spec 440: what `bookings:refresh-flow` would do to the page's linked flow. Refused (BookingError) unless the flow is
     * still a booking-template flow (named "Booking – <page>", its booking steps there) that the owner has not edited
     * since it was made: its version rows are only the template's (the first one "Create booking flow"'s, then refreshes),
     * its live graph is the last of them and it has no unpublished draft.
     * @return array{flow: ChatbotFlow, old: array, new: array, same: bool}
     */
    public function refreshPlan(string $co, string $page): array
    {
        if (!\App\Support\PageType::appointments($page, $co)) throw new BookingError('not_found', 'Bookings are for Appointments pages.');
        $flow = $this->pageFlow($page);
        if ($flow === null) throw new BookingError('not_found', 'The page "' . $page . '" has no flow.');
        if ($why = $this->notTemplate($flow, $page)) throw BookingError::invalid($why);
        $new = $this->templateGraph($co, $page);

        return ['flow' => $flow, 'old' => (array) $flow->graph, 'new' => $new, 'same' => $new === $flow->graph];
    }

    /** Spec 440: publish the template graph over the page's linked flow (same flow, same link, a new version row). */
    public function refresh(string $co, string $page): ChatbotFlow
    {
        return DB::transaction(function () use ($co, $page) {
            $plan = $this->refreshPlan($co, $page);
            $flow = ChatbotFlow::lockForUpdate()->findOrFail($plan['flow']->id);
            if ($why = $this->notTemplate($flow, $page)) throw BookingError::invalid($why);
            if ($plan['same']) return $flow;
            $graph = $plan['new'];
            // As the editor's Publish writes it: the live graph, no draft, a new draft version (an open editor reloads).
            ChatbotFlow::whereKey($flow->id)->update(['graph' => json_encode($graph), 'draft_graph' => null, 'published_at' => now(), 'draft_version' => DB::raw('draft_version + 1'), 'updated_at' => now()]
                + (Schema::hasColumn('chatbot_flows', 'published_by') ? ['published_by' => null] : []));
            DB::table('chatbot_flow_versions')->insert(['flow_id' => $flow->id, 'graph' => json_encode($graph), 'note' => self::REFRESH_NOTE, 'published_by' => null, 'created_at' => now()]);
            \App\Services\Chatbot\BotConfigCache::forgetFlow((int) $flow->id);
            DB::afterCommit(fn () => \App\Services\Chatbot\ChatbotTags::forgetFlowVersion((int) $flow->id, $graph));

            return $flow->fresh();
        });
    }

    /** Why the flow is not one to refresh from the template, or null. */
    private function notTemplate(ChatbotFlow $flow, string $page): ?string
    {
        $label = 'Flow #' . $flow->id . ' "' . $flow->name . '"';
        $types = array_column((array) ($flow->graph['nodes'] ?? []), 'type');
        $named = preg_match('/^' . preg_quote(self::flowName($page), '/') . '( \(\d+\))?$/u', (string) $flow->name) === 1;
        if (!$named || !in_array('booking_open_times', $types, true) || !in_array('booking_book', $types, true)) {
            return $label . ' is not a booking flow made by "Create booking flow" (its name or its booking steps changed). Nothing was written.';
        }
        $edited = $label . ' was edited since it was made (%s). Nothing was written; change it in the flow editor.';
        if (!Schema::hasTable('chatbot_flow_versions')) return sprintf($edited, 'its versions can\'t be read');
        $rows = DB::table('chatbot_flow_versions')->where('flow_id', $flow->id)->orderBy('id')->limit(self::READ_VERSIONS)->get(['note', 'graph']);
        if ($rows->isEmpty() || $rows->first()->note !== self::CREATE_NOTE) return sprintf($edited, 'its first version is not the one "Create booking flow" made');
        $template = array_merge([self::CREATE_NOTE, self::REFRESH_NOTE], self::EARLIER_REFRESH_NOTES);
        if ($rows->contains(fn ($r) => !in_array($r->note, $template, true))) return sprintf($edited, 'it was published from the flow editor');
        if ($flow->draft_graph !== null && $flow->draft_graph !== $flow->graph) return sprintf($edited, 'it has unpublished changes');
        if (json_decode((string) $rows->last()->graph, true) !== $flow->graph) return sprintf($edited, 'its live graph is not the one the template made');

        return null;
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
        // Spec 440: an AI step that reads a value gets no chat history (the reply is {{last_input}}, the lists are in its
        // prompt), else it answers like the chatbot from the old conversation. Spec 442: the offer and the retry too.
        $ai = fn (string $system, string $saveTo, int $tokens = 60, int $history = 0) => ['model' => 'gpt-4o-mini', 'system' => $system, 'user' => '{{last_input}}',
            'history' => $history, 'max_tokens' => $tokens, 'save_to' => $saveTo, 'send' => false];
        $language = 'Answer in Taglish unless the customer writes in another language; then answer in their language.';
        $ask = fn (string $text, string $saveTo) => ['items' => [['type' => 'text', 'value' => $text]], 'wait' => true, 'save_to' => $saveTo];
        $say = fn (string $text) => ['items' => [['type' => 'text', 'value' => $text]], 'wait' => false];
        // The booking steps with their defaults (every input and output named; BookingSteps::clean fills the rest).
        $open = fn () => BookingSteps::clean('booking_open_times', []);
        $serviceList = $services ? implode(', ', $services) : '(no services yet)';
        $staffList = $staff ? implode(', ', $staff) : '(none)';

        $start = $add('start', []);
        $date = $add('ai', $ai("Today is {{current_date}} (Manila). Read the date the customer asks for an appointment. If they give no date, answer with today's date. Answer with the date only, as YYYY-MM-DD, nothing else.", 'booking_date'));
        $wire($start, 'next', $date);
        $service = $add('ai', $ai('The services are: ' . $serviceList . '. Answer with the one service the customer wants, written exactly as in the list. If it is not clear, answer with the first service. Answer with the service only, nothing else.', 'booking_service'));
        $wire($date, 'success', $service);
        $who = $add('ai', $ai('The staff are: ' . $staffList . '. If the customer asks for one of them, answer with that name exactly as written in the list. Otherwise answer with: any. Answer with the name only (or any), nothing else.', 'booking_staff'));
        $wire($service, 'success', $who);
        $phone = $add('send', $ask('Pakibigay po ng mobile number ninyo para ma-contact namin kayo tungkol sa appointment.', 'customer_phone'));
        $wire($who, 'success', $phone);
        $pending = [[$phone, 'reply']]; // the ports the next step is wired from
        foreach ($fields as $f) {
            $q = $add('send', $ask('Pakisagot po: ' . $f['label'], 'booking_' . $f['key']));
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
        $noTimes = $add('send', $say('Pasensya na po, walang bakanteng oras para sa {{booking_service}} sa {{booking_day}}. Pumili po ng ibang araw.'), -200);
        $wire($find, 'none', $noTimes);
        // Spec 442: the offer and the retry read no chat history either (an earlier failed attempt in the chat made the offer
        // call an open time taken); they get the open times in the prompt and the customer's last message ({{last_input}}).
        $allOpen = 'Every time in this list is open. Never say that a listed time is taken or already booked.';
        $offer = $add('ai', $ai('You book appointments for this page. The open times for {{booking_service}} on {{booking_day}} are: {{booking_times}}. ' . $allOpen
            . ' Tell the customer these open times and ask which time they want. Keep it short. ' . $language, 'booking_answer', 200));
        $wire($find, 'open', $offer);
        $offerSend = $add('send', $ask('{{booking_answer}}', 'booking_reply'));
        $wire($offer, 'success', $offerSend);
        // The pick of the offer and of the retry message (both replies come here).
        $pick = $add('ai', $ai('The open times are: {{booking_times}}. Answer with the one time the customer picked, exactly as written in the list. If they did not pick one, answer with {{booking_first}}. Answer with the time only, like 9:00 AM, nothing else.', 'booking_time'));
        $wire($offerSend, 'reply', $pick);
        $book = BookingSteps::clean('booking_book', ['fields' => array_map(fn ($f) => ['key' => $f['key'], 'value' => '{{booking_' . $f['key'] . '}}'], $fields)]);
        $booked = $add('booking_book', $book);
        $wire($pick, 'success', $booked);
        $done = $add('send', $say('Booked na po kayo: {{booking_service}} sa {{booking_day}}, {{booking_time}} (oras sa Manila). Magpapadala po kami ng paalala bago ang appointment ninyo.'));
        $wire($booked, 'booked', $done);
        $again = $add('booking_open_times', $open(), 260);
        $wire($booked, 'taken', $again);
        // {{booking_time}} here is the booking step's result: the time it tried and could not book (BookingSteps, taken).
        $retry = $add('ai', $ai('You book appointments for this page. The booking step could not book {{booking_time}}: that time was just taken. Say so briefly. Name only {{booking_time}} as taken. '
            . 'Then offer the open times for {{booking_service}} on {{booking_day}}: {{booking_times}}. ' . $allOpen . ' Ask which one they want. Keep it short. ' . $language, 'booking_answer', 200), 260);
        $wire($again, 'open', $retry);
        $wire($again, 'none', $noTimes);
        $retrySend = $add('send', $ask('{{booking_answer}}', 'booking_reply'), 260);
        $wire($retry, 'success', $retrySend);
        $wire($retrySend, 'reply', $pick);
        $sorry = $add('send', $say('Pasensya na po, hindi po namin na-book: {{booking_error}} Pakisend po ulit ang detalye, o subukan po ulit after a few minutes.'), 260);
        foreach ([[$find, 'failed'], [$again, 'failed'], [$booked, 'failed']] as [$from, $port]) $wire($from, $port, $sorry);

        return ['nodes' => $nodes, 'edges' => $edges];
    }
}
