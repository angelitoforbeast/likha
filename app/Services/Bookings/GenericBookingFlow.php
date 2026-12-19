<?php

namespace App\Services\Bookings;

use App\Models\ChatbotFlow;
use App\Services\Chatbot\FlowGraph;
use App\Support\PageType;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Spec 441: the generic booking flow, the Appointments default that works on ANY Appointments page. Built like the
 * booking template (BookingFlow::graph, with the rules of spec 440: the AI steps that read a value answer with the value
 * only; the customer texts are Taglish), but page-independent: no page's names are in it. Amendment 441-3: EVERY AI step
 * has no chat history, the offer and the retry too; they say every listed time is open, and only the booking step's
 * "taken" exit says a time was just taken.
 *
 * - Its AI steps read the running page's services and staff from the page's Bookings setup at run time, through the run
 *   variables {{page_services}} and {{page_staff}} (FlowRun::vars, pageVars here; read only when a flow names them).
 * - The chosen service's custom fields are asked by the booking step "Booking: custom fields" (BookingSteps): it keeps the
 *   reply to the field asked last and gives the next one not answered yet (ask) until all are answered (done); the
 *   answers go into {{booking_answers}}, which "Booking: book" takes through its "Custom field answers" input.
 * - The booking steps read the page the chat is on, so a service or staff member of another page is refused (failed).
 *
 * Made once from the defaults screen (create), published, named NAME; it links no page.
 */
class GenericBookingFlow
{
    public const NAME = 'Booking – default';
    public const NOTE = 'Generic booking flow (spec 441)';
    /** Amendment 441-3: what the offer and the retry say of the listed times (only the booking step decides a time is taken); spec 442's words. */
    public const OPEN_RULE = 'Every time in this list is open. Never say that a listed time is taken or already booked.';
    /** The customer fields the flow clears when a booking starts (so an earlier booking's answers are not reused). */
    public const RESET_FIELDS = ['booking_answers', 'booking_field', 'booking_field_answer', 'booking_error'];

    /** The generic booking flow, or null when it was not made (or was renamed). */
    public static function find(): ?ChatbotFlow
    {
        return Schema::hasTable('chatbot_flows') ? ChatbotFlow::where('name', self::NAME)->orderBy('id')->first() : null;
    }

    /**
     * "Create generic booking flow": makes the published flow once. When one with NAME is there already, it is returned
     * as it is (never replaced). @return array{flow: ChatbotFlow, created: bool}
     */
    public static function create(?int $userId): array
    {
        return DB::transaction(function () use ($userId) {
            if ($have = ChatbotFlow::where('name', self::NAME)->lockForUpdate()->orderBy('id')->first()) return ['flow' => $have, 'created' => false];
            $graph = FlowGraph::clean(self::graph());
            if ($problem = FlowGraph::publishProblems($graph)) throw new \RuntimeException('The generic booking flow could not be made: ' . $problem);
            $flow = ChatbotFlow::create(['name' => self::NAME, 'graph' => $graph, 'updated_by' => $userId]);
            $flow->forceFill(['published_at' => now()] + (Schema::hasColumn('chatbot_flows', 'published_by') ? ['published_by' => $userId] : []))->save();
            if (Schema::hasTable('chatbot_flow_versions')) {
                DB::table('chatbot_flow_versions')->insert(['flow_id' => $flow->id, 'graph' => json_encode($graph), 'note' => self::NOTE, 'published_by' => $userId, 'created_at' => now()]);
            }

            return ['flow' => $flow->fresh(), 'created' => true];
        });
    }

    /**
     * The run variables of $page (an Appointments page; any other page gets the empty lists): {{page_services}} = the
     * names of its active services, {{page_staff}} = its active staff, comma-separated, in Bookings setup's order. Read
     * in the page's own company (PageType::companyOf).
     * @return array{page_services: string, page_staff: string}
     */
    public static function pageVars(string $page): array
    {
        $none = ['page_services' => '(no services yet)', 'page_staff' => '(none)'];
        try {
            $co = PageType::companyOf($page);
            if (!PageType::appointments($page, $co)) return $none;
            $setup = app(BookingSetup::class);
            [$services, $staff] = \App\Support\Company::as($co, fn () => [
                array_map(fn ($s) => (string) $s->name, $setup->services($co, $page, true)),
                array_map(fn ($s) => $s->label(), $setup->staff($co, $page, true)),
            ]);
        } catch (Throwable $e) {
            report($e);

            return $none;
        }

        return ['page_services' => $services ? implode(', ', $services) : $none['page_services'], 'page_staff' => $staff ? implode(', ', $staff) : $none['page_staff']];
    }

    /**
     * The graph. In order: clear the answers of an earlier booking; the date, the service (of {{page_services}}) and the
     * staff member (of {{page_staff}}) the customer asks for (AI, no history, the value only); their mobile number; each
     * custom field of their service (Booking: custom fields, one Send message and wait per field); the open times; the
     * offer and their pick; the booking. A time just taken: the open times again and a new pick.
     */
    public static function graph(): array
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
        // Every AI step gets no chat history (spec 440 for the value steps; amendment 441-3 for the offer and the retry: old chat
        // made them call a listed time taken). The lists and the reply are in the prompt.
        $ai = fn (string $system, string $saveTo, int $tokens = 60, int $history = 0) => ['model' => 'gpt-4o-mini', 'system' => $system, 'user' => '{{last_input}}',
            'history' => $history, 'max_tokens' => $tokens, 'save_to' => $saveTo, 'send' => false];
        $language = 'Answer in Taglish unless the customer writes in another language; then answer in their language.';
        $ask = fn (string $text, string $saveTo) => ['items' => [['type' => 'text', 'value' => $text]], 'wait' => true, 'save_to' => $saveTo];
        $say = fn (string $text) => ['items' => [['type' => 'text', 'value' => $text]], 'wait' => false];
        $open = fn () => BookingSteps::clean('booking_open_times', []);

        $start = $add('start', []);
        $reset = $add('set', ['ops' => array_map(fn ($f) => ['op' => 'clear', 'field' => $f, 'value' => '', 'separator' => ', '], self::RESET_FIELDS)]);
        $wire($start, 'next', $reset);
        $date = $add('ai', $ai("Today is {{current_date}} (Manila). Read the date the customer asks for an appointment. If they give no date, answer with today's date. Answer with the date only, as YYYY-MM-DD, nothing else.", 'booking_date'));
        $wire($reset, 'next', $date);
        $service = $add('ai', $ai('The services are: {{page_services}}. Answer with the one service the customer wants, written exactly as in the list. If it is not clear, answer with the first service. Answer with the service only, nothing else.', 'booking_service'));
        $wire($date, 'success', $service);
        $who = $add('ai', $ai('The staff are: {{page_staff}}. If the customer asks for one of them, answer with that name exactly as written in the list. Otherwise answer with: any. Answer with the name only (or any), nothing else.', 'booking_staff'));
        $wire($service, 'success', $who);
        $phone = $add('send', $ask('Pakibigay po ng mobile number ninyo para ma-contact namin kayo tungkol sa appointment.', 'customer_phone'));
        $wire($who, 'success', $phone);
        // The chosen service's custom fields, one question at a time: ask → the question and its reply → back here.
        $fields = $add('booking_fields', BookingSteps::clean('booking_fields', []));
        $wire($phone, 'reply', $fields);
        $question = $add('send', $ask('{{booking_field_question}}', 'booking_field_answer'), 200);
        $wire($fields, 'ask', $question);
        $wire($question, 'reply', $fields);
        $find = $add('booking_open_times', $open());
        $wire($fields, 'done', $find);
        $noTimes = $add('send', $say('Pasensya na po, walang bakanteng oras para sa {{booking_service}} sa {{booking_day}}. Pumili po ng ibang araw.'), -200);
        $wire($find, 'none', $noTimes);
        $offer = $add('ai', $ai('You book appointments for this page. The open times for {{booking_service}} on {{booking_day}} are: {{booking_times}}. ' . self::OPEN_RULE
            . ' Tell the customer these open times and ask which time they want. Keep it short. ' . $language, 'booking_answer', 200));
        $wire($find, 'open', $offer);
        $offerSend = $add('send', $ask('{{booking_answer}}', 'booking_reply'));
        $wire($offer, 'success', $offerSend);
        $pick = $add('ai', $ai('The open times are: {{booking_times}}. Answer with the one time the customer picked, exactly as written in the list. If they did not pick one, answer with {{booking_first}}. Answer with the time only, like 9:00 AM, nothing else.', 'booking_time'));
        $wire($offerSend, 'reply', $pick);
        $booked = $add('booking_book', BookingSteps::clean('booking_book', ['inputs' => ['answers' => '{{booking_answers}}']]));
        $wire($pick, 'success', $booked);
        $done = $add('send', $say('Booked na po kayo: {{booking_service}} sa {{booking_day}}, {{booking_time}} (oras sa Manila). Magpapadala po kami ng paalala bago ang appointment ninyo.'));
        $wire($booked, 'booked', $done);
        $again = $add('booking_open_times', $open(), 260);
        $wire($booked, 'taken', $again);
        // {{booking_time}} here is the booking step's result: the time it tried and could not book (BookingSteps, taken).
        $retry = $add('ai', $ai('You book appointments for this page. The booking step could not book {{booking_time}}: that time was just taken. Say so briefly. Name only {{booking_time}} as taken. '
            . 'Then offer the open times for {{booking_service}} on {{booking_day}}: {{booking_times}}. ' . self::OPEN_RULE . ' Ask which one they want. Keep it short. ' . $language, 'booking_answer', 200), 260);
        $wire($again, 'open', $retry);
        $wire($again, 'none', $noTimes);
        $retrySend = $add('send', $ask('{{booking_answer}}', 'booking_reply'), 260);
        $wire($retry, 'success', $retrySend);
        $wire($retrySend, 'reply', $pick);
        $sorry = $add('send', $say('Pasensya na po, hindi po namin na-book: {{booking_error}} Pakisend po ulit ang detalye, o subukan po ulit after a few minutes.'), 260);
        foreach ([[$fields, 'failed'], [$find, 'failed'], [$again, 'failed'], [$booked, 'failed']] as [$from, $port]) $wire($from, $port, $sorry);

        return ['nodes' => $nodes, 'edges' => $edges];
    }
}
