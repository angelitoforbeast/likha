<?php

namespace Tests\Feature\Bookings443;

use App\Services\Bookings\BookingSteps;
use App\Services\Bookings\GenericBookingFlow;

/**
 * Spec 443: the one-loop booking flow ("Booking loop – <page>"), built only from the existing steps.
 *
 * One turn: the customer's message → Turn start (clear the last result) → AI 1 "Booking decide" (one word into
 * booking_intent) → Condition on booking_intent → the extraction AI steps and the booking step of that word → a Set step
 * that writes what the booking step did into booking_result → AI 2 "Booking reply" (the reply, sent) → Send message with
 * nothing to send that waits for the next message → back to Turn start. No match (SAGOT) goes straight to AI 2.
 */
final class BookingLoopGraph
{
    public const NAME = 'Booking loop – Tech Flask Ph';
    public const WORDS = ['SAGOT', 'TINGNAN_ORAS', 'BOOK_NA', 'CANCEL', 'PALIT_ORAS'];

    public static function graph(): array
    {
        $nodes = [];
        $edges = [];
        $node = function (string $id, string $type, int $x, int $y, array $c) use (&$nodes) {
            $nodes[] = ['id' => $id, 'type' => $type, 'x' => $x, 'y' => $y, 'config' => $c];
        };
        $wire = function (string $from, string $port, string $to) use (&$edges) {
            $edges[] = ['from' => $from, 'port' => $port, 'to' => $to];
        };
        $ai = fn (string $system, string $saveTo, int $history, int $tokens, bool $send = false, string $user = '{{last_input}}') => ['model' => 'gpt-4o-mini', 'system' => $system,
            'user' => $user, 'history' => $history, 'max_tokens' => $tokens, 'save_to' => $saveTo, 'send' => $send];
        $set = fn (string $field, string $value) => ['op' => 'set', 'field' => $field, 'value' => $value, 'separator' => ', '];
        $clear = fn (string $field) => ['op' => 'clear', 'field' => $field, 'value' => '', 'separator' => ', '];
        // The result of the turn for AI 2; booking_field (the custom field asked last) is cleared on every result but ASK_FIELD,
        // so a later message is never kept as the answer to a question asked turns ago (it is asked again instead).
        $result = fn (string $text, array $clears = []) => ['ops' => array_merge([$set('booking_result', $text)], array_map($clear, array_merge($clears, ['booking_field'])))];
        $saved = 'Saved so far: service [{{booking_service}}], date [{{booking_date}}], time [{{booking_time}}]. The last message sent to the customer: [{{booking_answer}}].';

        // 1. The start, and the start of every later turn (the wait's reply comes back here).
        $node('n1', 'start', 0, 0, []);
        // Fix 2026-12-20 (4): the saved day is copied first, so a date step that answers NONE does not lose it (see n34).
        $node('n2', 'set', 260, 0, ['ops' => [$clear('booking_result'), $clear('booking_error'), $set('booking_date_kept', '{{booking_date}}')]]);
        $wire('n1', 'next', 'n2');
        // Fix 2026-12-20 (4): a custom-field question is pending (booking_field, set by "Booking: custom fields" when it asks
        // and emptied on every other result): the message is its answer. It goes straight to the custom fields step, then
        // to the booking with the saved service, day and time; no decide step, no value step.
        $node('n33', 'condition', 260, -260, ['rows' => [['variable' => 'booking_field', 'rule' => 'is_not_empty', 'value' => '']]]);
        $wire('n2', 'next', 'n33');

        // 2. AI 1 "Booking decide": one word. Fix 2026-12-20 (2): no chat history; with 10 lines of history it went on with
        // its own earlier "Wala pong bakanteng oras..." replies instead of answering a step word. The saved values and the last
        // message sent carry what it needs.
        $node('n3', 'ai', 520, 0, $ai(implode("\n", [
            'You decide the next step of a booking chat on Messenger. Read the saved booking details, the last message sent to the customer and the customer\'s last message. Today is {{current_date}} (Manila).',
            'Services of this page: {{page_services}}. Staff: {{page_staff}}. When the page has only one service, the service is known.',
            $saved,
            'Answer with exactly one of these words:',
            'BOOK_NA - the customer wants to book now and the chat gives the service, the day and the time (also when they pick or say yes to a time offered to them, or answer a question asked for their booking).',
            'TINGNAN_ORAS - the customer asks which times or days are open, or wants to book and gave a day but no time yet.',
            'A question about open days or times (like "may bakante po ba sa Tuesday?") is always TINGNAN_ORAS, even when the customer asked it before.',
            'PALIT_ORAS - the customer wants to move a booking they already have to another day or time.',
            'CANCEL - the customer clearly asks to cancel a booking they already have.',
            'SAGOT - anything else: a greeting, a question about the services, prices or the place, thanks, or a booking with the service or the day still missing.',
            'Answer with the word only, nothing else.',
        ]), 'booking_intent', 0, 10, false, "Customer's last message: {{last_input}}\nAnswer with one word only: BOOK_NA, TINGNAN_ORAS, PALIT_ORAS, CANCEL or SAGOT."));
        $wire('n33', 'no', 'n3');

        // 3. The condition on booking_intent only.
        $node('n4', 'condition', 780, 0, ['rows' => [
            ['variable' => 'booking_intent', 'rule' => 'contains', 'value' => 'BOOK_NA'],
            ['variable' => 'booking_intent', 'rule' => 'contains', 'value' => 'TINGNAN_ORAS'],
            ['variable' => 'booking_intent', 'rule' => 'contains', 'value' => 'PALIT_ORAS'],
            ['variable' => 'booking_intent', 'rule' => 'contains', 'value' => 'CANCEL'],
        ]]);
        $wire('n3', 'success', 'n4');
        // SAGOT (no match): no action; booking_field is emptied (with n33 nothing is pending here).
        $node('n5', 'set', 1040, -520, ['ops' => [$clear('booking_field')]]);
        $wire('n4', 'no', 'n5');

        // The values the booking steps read (spec 440: the value only, no chat history; the saved value is kept when the
        // customer gives none, so the loop remembers across turns; the date is never today unless they say today).
        // Fix 2026-12-20: the step never works out a calendar date itself (it answered a Saturday for "Tuesday" and "Monday");
        // the booking steps turn the word into the date.
        $node('n6', 'ai', 1040, 0, $ai(implode("\n", [
            'Read the day the customer gives for the appointment in their last message. Never work out a calendar date yourself.',
            '- A day of the week (Lunes, Martes, Miyerkules, Huwebes, Biyernes, Sabado, Linggo, or Monday to Sunday): answer only its English name in lowercase: monday, tuesday, wednesday, thursday, friday, saturday or sunday. When they say next (next, sa susunod na), answer like: next monday.',
            '- ngayon, today or mamaya: answer today. bukas or tomorrow: answer tomorrow.',
            '- Answer YYYY-MM-DD only when the customer writes a month and a day (like Dec 23, December 23 or 12/23); today is {{current_date}}, so the year is this year, or the next year when that day has passed.',
            '- A day in the customer\'s last message always replaces the saved day.',
            '- If they say yes to a day in your last message ([{{booking_answer}}]), answer that day by the same rules.',
            '- If the last message gives no day, answer with the saved day: {{booking_date}}. If there is no saved day either, answer NONE.',
            '- Never answer today unless the customer says ngayon, today or mamaya.',
            'Examples:',
            '"may bakante po ba sa Tuesday para sa Dental Check-up?" -> tuesday',
            '"sa Monday po?" (saved day 2026-12-22) -> monday',
            '"pwede po ba next Lunes ng umaga?" -> next monday',
            'Answer with the day only, nothing else.',
        ]), 'booking_date', 0, 20));
        foreach (['row_1', 'row_2', 'row_3'] as $row) $wire('n4', $row, 'n6');
        // Fix 2026-12-20 (4): NONE (or nothing) from the date step keeps the day saved before it ("10:30 AM po" lost Dec 22).
        $node('n34', 'condition', 1040, 260, ['rows' => [['variable' => 'booking_date', 'rule' => 'contains', 'value' => 'NONE'], ['variable' => 'booking_date', 'rule' => 'is_empty', 'value' => '']]]);
        $wire('n6', 'success', 'n34');
        $node('n35', 'set', 1300, 260, ['ops' => [$set('booking_date', '{{booking_date_kept}}')]]);
        foreach (['row_1', 'row_2'] as $row) $wire('n34', $row, 'n35');
        // Fix 2026-12-20 (4): the saved service is kept unless the customer clearly names another listed service; a symptom
        // ("masakit po ang ngipin") is no service.
        $node('n7', 'ai', 1300, 0, $ai('The services of this page are: {{page_services}}. The saved service: [{{booking_service}}]. '
            . 'If the customer\'s last message clearly names another service of the list by its name, answer with that service exactly as written in the list. '
            . 'A symptom, a problem or a concern (like "masakit po ang ngipin ko") is not a service: answer with the saved service. '
            . 'If it names no service, answer with the saved service when it is in the list. If there is no saved service and the list has only one service, answer with it. Otherwise answer NONE. '
            . 'Answer with the service only, nothing else.', 'booking_service', 0, 30));
        $wire('n34', 'no', 'n7');
        $wire('n35', 'next', 'n7');
        $node('n8', 'ai', 1560, 0, $ai('The staff of this page are: {{page_staff}}. If the customer\'s last message asks for one of them, answer with that name exactly as written in the list. '
            . 'If it names none, answer with the saved staff member when it is in the list: {{booking_staff}}. Otherwise answer with: any. '
            . 'Answer with the name only (or any), nothing else.', 'booking_staff', 0, 30));
        $wire('n7', 'success', 'n8');
        // Fix 2026-12-20 (3): the time step reads the times offered last (booking_offer), never the last reply; it copied an
        // old "Wala pong bakanteng oras..." reply into booking_time. A value that is no time (no am, pm, ":" or NONE) is cleared.
        $node('n9', 'ai', 1820, 0, $ai('The open times found last: {{booking_times}}. The times offered to the customer last: [{{booking_offer}}]. '
            . 'If the customer\'s last message gives a time, or picks or says yes to a time offered to them, answer with that time like 9:00 AM (exactly as written in the open times when it is there). '
            . 'If it gives no time, answer with the saved time: {{booking_time}}. If there is no saved time either, answer NONE. '
            . 'Answer with the time only, like 9:00 AM, nothing else.', 'booking_time', 0, 20));
        $wire('n8', 'success', 'n9');
        $node('n31', 'condition', 1820, 260, ['rows' => [['variable' => 'booking_time', 'rule' => 'contains_any', 'value' => 'am, pm, :, NONE']]]);
        $wire('n9', 'success', 'n31');
        $node('n32', 'set', 2080, 260, ['ops' => [$clear('booking_time')]]);
        $wire('n31', 'no', 'n32');
        $node('n10', 'condition', 2080, 0, ['rows' => [
            ['variable' => 'booking_intent', 'rule' => 'contains', 'value' => 'BOOK_NA'],
            ['variable' => 'booking_intent', 'rule' => 'contains', 'value' => 'TINGNAN_ORAS'],
            ['variable' => 'booking_intent', 'rule' => 'contains', 'value' => 'PALIT_ORAS'],
        ]]);
        $wire('n31', 'row_1', 'n10');
        $wire('n32', 'next', 'n10');

        // 4. The actions.
        // BOOK_NA: the service's custom fields (asked one per turn), then the booking.
        $node('n11', 'booking_fields', 2340, -360, BookingSteps::clean('booking_fields', []));
        $wire('n10', 'row_1', 'n11');
        $wire('n33', 'row_1', 'n11');
        $node('n12', 'booking_book', 2600, -360, BookingSteps::clean('booking_book', ['inputs' => ['answers' => '{{booking_answers}}']]));
        $wire('n11', 'done', 'n12');
        // TINGNAN_ORAS: the open times of the day.
        $node('n13', 'booking_open_times', 2340, 0, BookingSteps::clean('booking_open_times', []));
        $wire('n10', 'row_2', 'n13');
        // A time just taken: the open times again, for AI 2 to offer.
        $node('n14', 'booking_open_times', 2860, -360, BookingSteps::clean('booking_open_times', []));
        $wire('n12', 'taken', 'n14');
        // CANCEL: the customer's next booking on this page is cancelled.
        $node('n15', 'booking_change', 1040, 520, BookingSteps::clean('booking_change', ['find' => 'next', 'action' => 'cancel']));
        $wire('n4', 'row_4', 'n15');
        // PALIT_ORAS: the customer's next booking is moved to {{booking_date}} {{booking_time}}.
        $node('n16', 'booking_change', 2340, 360, BookingSteps::clean('booking_change', ['find' => 'next', 'action' => 'reschedule']));
        $wire('n10', 'row_3', 'n16');

        // Every outcome into booking_result (what AI 2 reads).
        // ASK_FIELD keeps booking_field: the next message is the answer to that question (n33 sends it straight to n11).
        $node('n17', 'set', 3120, -720, ['ops' => [$set('booking_result', 'ASK_FIELD: {{booking_field_question}}')]]);
        $wire('n11', 'ask', 'n17');
        // The times offered (OPEN, TAKEN with times) are kept in booking_offer for the time step; cleared like the time.
        $offer = fn (array $r) => ['ops' => array_merge($r['ops'], [$set('booking_offer', '{{booking_times}}')])];
        $node('n18', 'set', 3120, -540, $result('BOOKED: booking #{{booking_id}}, {{booking_service}} on {{booking_day}} at {{booking_time}} (Manila time) with {{booking_staff_name}}, status {{booking_status}}.', ['booking_time', 'booking_offer', 'booking_answers']));
        $wire('n12', 'booked', 'n18');
        $node('n19', 'set', 3120, -360, $offer($result('TAKEN: {{booking_time}} is no longer open. The open times for {{booking_service}} on {{booking_day}} now: {{booking_times}}.')));
        $wire('n14', 'open', 'n19');
        $node('n20', 'set', 3120, -180, $result('TAKEN: {{booking_time}} is no longer open, and no other time is open for {{booking_service}} on {{booking_day}}.'));
        $wire('n14', 'none', 'n20');
        $node('n21', 'set', 3120, 0, $offer($result('OPEN: the open times for {{booking_service}} on {{booking_day}}: {{booking_times}}.')));
        $wire('n13', 'open', 'n21');
        $node('n22', 'set', 3120, 180, $result('NONE: no open time for {{booking_service}} on {{booking_day}}.'));
        $wire('n13', 'none', 'n22');
        $node('n23', 'set', 3120, 360, $result('RESCHEDULED: booking #{{booking_id}} is now on {{booking_day}} at {{booking_time}} (Manila time), status {{booking_status}}.', ['booking_time', 'booking_offer']));
        $wire('n16', 'changed', 'n23');
        $node('n24', 'set', 3120, 540, $result('RESCHEDULE_TAKEN: {{booking_time}} on {{booking_date}} is not open, so the booking was not moved.'));
        $wire('n16', 'taken', 'n24');
        $node('n25', 'set', 3120, 720, $result('CANCELLED: booking #{{booking_id}} on {{booking_day}} at {{booking_time}} is cancelled.', ['booking_time', 'booking_offer']));
        $wire('n15', 'changed', 'n25');
        $node('n26', 'set', 3120, 900, $result('NOT_FOUND: {{booking_error}}'));
        foreach (['n15', 'n16'] as $from) $wire($from, 'not_found', 'n26');
        $node('n27', 'set', 3120, 1080, $result('FAILED: {{booking_error}}'));
        foreach ([['n11', 'failed'], ['n12', 'failed'], ['n13', 'failed'], ['n14', 'failed'], ['n15', 'failed'], ['n15', 'taken'], ['n16', 'failed']] as [$from, $port]) $wire($from, $port, 'n27');

        // 5. AI 2 "Booking reply": the reply, sent. No chat history (spec 442) and, since fix 2026-12-20 (3), not its own last
        // reply either (it repeated an old one word for word): it speaks from this turn's result only. It still saves the reply.
        $node('n28', 'ai', 3400, 0, $ai(implode("\n", [
            'You are the booking assistant of this page on Messenger. Today is {{current_date}} (Manila).',
            'Services: {{page_services}}. Staff: {{page_staff}}.',
            'Saved booking details: service [{{booking_service}}], date [{{booking_date}}], time [{{booking_time}}].',
            'What the booking system did this turn: [{{booking_result}}] (empty means nothing was checked or booked this turn).',
            'Write your reply to the customer\'s last message:',
            '- Answer in Taglish unless the customer writes in another language; then answer in their language. Always be polite: use po and opo, and niyo, kayo and inyo (like "gusto niyo po", "para sa inyo po"); never use mo, ka, iyo or iyong. Keep it short: one to three sentences.',
            '- Do not start with "Pasensya na" or "Pasensya na, pero". Greet only when the customer greets.',
            '- Never copy an earlier message; write a new reply from this turn\'s result.',
            '- Always name the day exactly as it is written in the result (like "Monday, Dec 21"); never name another day or date.',
            '- Offer only the times written in the result above; never make up a time, a date, a price or a service. ' . GenericBookingFlow::OPEN_RULE . ' Only a result that starts with TAKEN says a time was taken; then name only that time as taken.',
            '- Say there is no open time only when the result starts with NONE (or a TAKEN result says no other time is open).',
            '- OPEN (the result starts with OPEN): there are open times; list them (the first few when there are many) and ask which one they want. Never say there is no open time.',
            '- NONE: say there is no open time that day and ask for another day.',
            '- BOOKED: confirm the service, the day and the time (Manila time) and say a reminder will be sent before the appointment.',
            '- RESCHEDULED or CANCELLED: say what changed.',
            '- RESCHEDULE_TAKEN: say that time is not open and ask for another time.',
            '- NOT_FOUND: say you found no upcoming booking of theirs on this page.',
            '- ASK_FIELD: ask only that question, nothing else; never ask for the service, the day or the time in the same reply.',
            '- FAILED: ask only for what is missing or wrong (the service, the day or the time) in simple words; do not copy the error text.',
            '- When the result is empty: never say a day has no open time and never name a date or a day that is not in the result; ask for what is missing or answer their question.',
            '- Nothing this turn: answer their message; when they want to book and the service, the day or the time is missing, ask only for what is missing.',
            '- Never ask for the service when a service is saved above.',
            '- Never ask for a mobile number or a phone number.',
        ]), 'booking_answer', 0, 300, true));
        foreach (['n17', 'n18', 'n19', 'n20', 'n21', 'n22', 'n23', 'n24', 'n25', 'n26', 'n27', 'n5'] as $from) $wire($from, 'next', 'n28');
        // An AI step that fails: the reply step answers without its value (AI 1 or an extraction step).
        foreach (['n3', 'n6', 'n7', 'n8', 'n9'] as $from) $wire($from, 'failed', 'n28');
        $wire('n10', 'no', 'n28');

        // 6. Wait for the next message (nothing to send: AI 2 sent the reply); it is {{last_input}} of the next turn and is
        // kept in booking_field_answer, the reply "Booking: custom fields" reads when it asked a question.
        $node('n29', 'send', 3660, 0, ['items' => [], 'wait' => true, 'save_to' => 'booking_field_answer']);
        $wire('n28', 'success', 'n29');
        $wire('n29', 'reply', 'n2');
        $node('n30', 'send', 3660, 260, ['items' => [['type' => 'text', 'value' => 'Sandali lang po, may problema po ang system namin ngayon. Pakisend po ulit ang message ninyo after a few minutes.']], 'wait' => true, 'save_to' => 'booking_field_answer']);
        $wire('n28', 'failed', 'n30');
        $wire('n30', 'reply', 'n2');

        return ['nodes' => $nodes, 'edges' => $edges];
    }
}
