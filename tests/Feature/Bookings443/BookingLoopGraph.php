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
    /** Fix 2026-12-20 (5): the reply step's model (the other AI steps stay gpt-4o-mini). */
    public const REPLY_MODEL = 'gpt-4.1-mini';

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

        // 1. The start, and the start of every later turn (the wait's reply comes back here).
        $node('n1', 'start', 0, 0, []);
        // Fix 2026-12-20 (4): the saved day is copied first, so a date step that answers NONE does not lose it (see n34).
        // Fix 2026-12-20 (5): the saved service too (n38), and the customer's message before this one, for the service step
        // ("magkano po ang teeth cleaning?" then "sige po book ko bukas ng 2pm" is a Teeth Cleaning booking).
        $node('n2', 'set', 260, 0, ['ops' => [$clear('booking_result'), $clear('booking_error'), $set('booking_date_kept', '{{booking_date}}'),
            $set('booking_service_kept', '{{booking_service}}'), $set('booking_previous_message', '{{booking_last_message}}'), $set('booking_last_message', '{{last_input}}')]]);
        $wire('n1', 'next', 'n2');
        // Fix 2026-12-20 (4): a custom-field question is pending (booking_field, set by "Booking: custom fields" when it asks
        // and emptied on every other result): the message is its answer. It goes straight to the custom fields step, then
        // to the booking with the saved service, day and time; no decide step, no value step.
        // Fix 2026-12-20 (6): row 2, a cancel was asked last turn (booking_cancel_ask, set only by n40): only a bare "cancel"
        // (n42) cancels; anything else clears the ask and the turn goes on as normal (n44 -> n3). Typed text never cancels at once.
        $node('n33', 'condition', 260, -260, ['rows' => [['variable' => 'booking_field', 'rule' => 'is_not_empty', 'value' => ''],
            ['variable' => 'booking_cancel_ask', 'rule' => 'is', 'value' => '1']]]);
        $wire('n2', 'next', 'n33');
        $node('n42', 'condition', 520, -520, ['rows' => [['variable' => 'last_input', 'rule' => 'is', 'value' => 'cancel'], ['variable' => 'last_input', 'rule' => 'is', 'value' => 'cancel po']]]);
        $wire('n33', 'row_2', 'n42');
        $node('n43', 'set', 780, -780, ['ops' => [$clear('booking_cancel_ask')]]);
        foreach (['row_1', 'row_2'] as $row) $wire('n42', $row, 'n43');
        $node('n44', 'set', 780, -520, ['ops' => [$clear('booking_cancel_ask')]]);
        $wire('n42', 'no', 'n44');

        // 2. AI 1 "Booking decide": one word. Fix 2026-12-20 (2): no chat history; with 10 lines of history it went on with
        // its own earlier "Wala pong bakanteng oras..." replies instead of answering a step word. The saved values and the last
        // message sent carry what it needs.
        // Fix 2026-12-20 (5, real-AI dry run): BOOK_NA is any wish to book or answer for a booking; a booking with no time is
        // turned into TINGNAN_ORAS after the time step (n32), so the word no longer depends on what is still missing.
        $node('n3', 'ai', 520, 0, $ai(implode("\n", [
            'You decide the next step of a booking chat on Messenger. Today is {{current_date}} (Manila).',
            'Services of this page: {{page_services}}.',
            'Saved so far: service [{{booking_service}}], day [{{booking_date}}], time [{{booking_time}}].',
            'The last message sent to the customer: [{{booking_answer}}]',
            'Read the customer\'s last message and answer with exactly one of these words:',
            'BOOK_NA - they want to book or set an appointment, or they answer a question asked for their booking: they pick a time, say yes to a time offered to them, or give the service, the day or the time.',
            'TINGNAN_ORAS - they ask which days or times are open (like "may bakante po ba sa Tuesday?" or "anong oras po available?"), even when they asked it before.',
            'PALIT_ORAS - they want to move a booking they already have to another day or time.',
            'CANCEL - they clearly ask to cancel a booking they already have.',
            'SAGOT - anything else: a greeting, thanks, a question about the services, prices or the place, or a message about no booking.',
            'Examples:',
            '"hello" -> SAGOT',
            '"magkano po ang teeth cleaning?" -> SAGOT',
            '"may bakante po ba sa Monday?" -> TINGNAN_ORAS',
            '"may bakante po ba sa Tuesday para sa Dental Check-up?" -> TINGNAN_ORAS',
            '"pa-book po ng Dental Check-up sa Tuesday, 10:30 AM" -> BOOK_NA',
            '"sige po book ko bukas ng 2pm" -> BOOK_NA',
            '"10:30 AM po" -> BOOK_NA',
            '"Teeth Cleaning po" -> BOOK_NA',
            '"Monday na lang po 10am" -> BOOK_NA',
            '"pa-resched po ng appointment ko sa Friday" -> PALIT_ORAS',
            '"pa-cancel po ng appointment ko" -> CANCEL',
            'Answer with the word only, nothing else.',
        ]), 'booking_intent', 0, 10, false, "Customer's last message: {{last_input}}\nAnswer with one word only: BOOK_NA, TINGNAN_ORAS, PALIT_ORAS, CANCEL or SAGOT."));
        $wire('n33', 'no', 'n3');
        $wire('n44', 'next', 'n3');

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
            // Fix 2026-12-20 (5): no day is NONE; n34/n35 put back the day saved at turn start (the step no longer echoes it).
            '- If they say yes to a day in the last message sent to them ([{{booking_answer}}]), answer that day by the same rules.',
            '- If the last message gives no day, answer NONE.',
            '- Never answer today unless the customer says ngayon, today or mamaya.',
            'Examples:',
            '"may bakante po ba sa Tuesday para sa Dental Check-up?" -> tuesday',
            '"sige po book ko bukas ng 2pm" -> tomorrow',
            '"book po Dental Check-up Linggo 10am" -> sunday',
            '"Monday na lang po 10am" -> monday',
            '"pwede po ba next Lunes ng umaga?" -> next monday',
            '"10:30 AM po" -> NONE',
            '"Teeth Cleaning po" -> NONE',
            'Answer with the day only, nothing else.',
        ]), 'booking_date', 0, 20));
        foreach (['row_1', 'row_2', 'row_3'] as $row) $wire('n4', $row, 'n6');
        // Fix 2026-12-20 (4): NONE (or nothing) from the date step keeps the day saved before it ("10:30 AM po" lost Dec 22).
        $node('n34', 'condition', 1040, 260, ['rows' => [['variable' => 'booking_date', 'rule' => 'contains', 'value' => 'NONE'], ['variable' => 'booking_date', 'rule' => 'is_empty', 'value' => '']]]);
        $wire('n6', 'success', 'n34');
        $node('n35', 'set', 1300, 260, ['ops' => [$set('booking_date', '{{booking_date_kept}}')]]);
        foreach (['row_1', 'row_2'] as $row) $wire('n34', $row, 'n35');
        // Fix 2026-12-20 (5, real-AI dry run): gpt-4o-mini answered NONE for "pa-book po ng Dental Check-up ..." and dropped
        // the saved service; the step now reads the service named in the message, in the last message sent or in the
        // customer's message before, else NONE, and n38/n39 put back the service saved at turn start. A symptom
        // ("masakit po ang ngipin") is no service.
        $node('n7', 'ai', 1300, 0, $ai(implode("\n", [
            'Find the service the customer wants. The services of this page: {{page_services}}.',
            'The last message sent to the customer: [{{booking_answer}}]',
            'The customer\'s message before their last one: [{{booking_previous_message}}]',
            'Use the first rule that fits:',
            '1. The customer\'s last message names a service of the list (any spelling or case, like "dental check-up", "teeth cleaning", "cleaning"): answer that service exactly as written in the list.',
            '2. The last message sent to the customer names exactly one service of the list: answer that service.',
            '3. The customer\'s message before their last one names exactly one service of the list: answer that service.',
            '4. The list has only one service: answer it.',
            '5. Otherwise answer NONE.',
            'A symptom, a problem or a concern (like "masakit po ang ngipin ko") is not a service.',
            'Examples:',
            '"pa-book po ng Dental Check-up sa Tuesday, 10:30 AM" -> Dental Check-up',
            '"Teeth Cleaning po" -> Teeth Cleaning',
            '"Monday na lang po 10am" (the last message sent: "Wala pong open time para sa Dental Check-up sa Sunday, Dec 20.") -> Dental Check-up',
            '"sige po book ko bukas ng 2pm" (their message before: "magkano po ang teeth cleaning?") -> Teeth Cleaning',
            '"may bakante po ba sa Monday?" (no service named in any of them) -> NONE',
            'Answer with the service only, exactly as written in the list, or NONE. Nothing else.',
        ]), 'booking_service', 0, 30));
        $wire('n34', 'no', 'n7');
        $wire('n35', 'next', 'n7');
        $node('n38', 'condition', 1300, 520, ['rows' => [['variable' => 'booking_service', 'rule' => 'contains', 'value' => 'NONE'], ['variable' => 'booking_service', 'rule' => 'is_empty', 'value' => '']]]);
        $wire('n7', 'success', 'n38');
        $node('n39', 'set', 1560, 520, ['ops' => [$set('booking_service', '{{booking_service_kept}}')]]);
        foreach (['row_1', 'row_2'] as $row) $wire('n38', $row, 'n39');
        $node('n8', 'ai', 1560, 0, $ai('The staff of this page are: {{page_staff}}. If the customer\'s last message asks for one of them, answer with that name exactly as written in the list. '
            . 'If it names none, answer with the saved staff member when it is in the list: {{booking_staff}}. Otherwise answer with: any. '
            . 'Answer with the name only (or any), nothing else.', 'booking_staff', 0, 30));
        $wire('n38', 'no', 'n8');
        $wire('n39', 'next', 'n8');
        // Fix 2026-12-20 (3): the time step reads the times offered last (booking_offer), never the last reply; it copied an
        // old "Wala pong bakanteng oras..." reply into booking_time. Fix (5): it answered NONE for "..., 10:30 AM" with no open
        // times read yet (the live failure of 04:33): the time in the message comes first, with examples.
        $node('n9', 'ai', 1820, 0, $ai(implode("\n", [
            'Read the appointment time the customer gives in their last message.',
            '- When the message gives a time (like 10:30 AM, 10:30, 2pm, 2 pm, alas-2 ng hapon, 9 ng umaga), answer it like 10:30 AM or 2:00 PM.',
            '- When they pick or say yes to a time offered to them ([{{booking_offer}}]), like "yung una po" or "sige po yan", answer that time.',
            '- When the message gives no time and picks none, answer the saved time: [{{booking_time}}]. When there is no saved time, answer NONE.',
            'Examples:',
            '"pa-book po ng Dental Check-up sa Tuesday, 10:30 AM" -> 10:30 AM',
            '"sige po book ko bukas ng 2pm" -> 2:00 PM',
            '"book po Dental Check-up Linggo 10am" -> 10:00 AM',
            '"9:00 AM po" -> 9:00 AM',
            '"may bakante po ba sa Monday?" (no saved time) -> NONE',
            '"Teeth Cleaning po" (no saved time) -> NONE',
            'Answer with the time only, like 9:00 AM, or NONE. Nothing else.',
        ]), 'booking_time', 0, 20));
        $wire('n8', 'success', 'n9');
        // Fix (5): only a time goes on; NONE or anything else is cleared, and a booking with no time shows the open times of
        // the day first (BOOK_NA with time NONE reached the custom fields, and the reply then said the day had no open time).
        $node('n31', 'condition', 1820, 260, ['rows' => [['variable' => 'booking_time', 'rule' => 'contains_any', 'value' => 'am, pm, :']]]);
        $wire('n9', 'success', 'n31');
        $node('n32', 'set', 2080, 260, ['ops' => [$clear('booking_time'), $set('booking_intent', 'TINGNAN_ORAS')]]);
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
        // Fix (5): the open times of the day are read first; the custom fields are asked only when the time asked is one of
        // them (n37). A day with none: NONE; a time that is not one of them: the booking step itself (taken, then the times).
        $node('n36', 'booking_open_times', 2080, -620, BookingSteps::clean('booking_open_times', []));
        $wire('n10', 'row_1', 'n36');
        $node('n37', 'condition', 2340, -620, ['rows' => [['variable' => 'booking_times', 'rule' => 'regex', 'value' => '(^|, ){{booking_time}}(,|$)']]]);
        $wire('n36', 'open', 'n37');
        $wire('n37', 'row_1', 'n11');
        $wire('n33', 'row_1', 'n11');
        $node('n12', 'booking_book', 2600, -360, BookingSteps::clean('booking_book', ['inputs' => ['answers' => '{{booking_answers}}']]));
        $wire('n11', 'done', 'n12');
        $wire('n37', 'no', 'n12');
        // TINGNAN_ORAS: the open times of the day.
        $node('n13', 'booking_open_times', 2340, 0, BookingSteps::clean('booking_open_times', []));
        $wire('n10', 'row_2', 'n13');
        // A time just taken: the open times again, for AI 2 to offer.
        $node('n14', 'booking_open_times', 2860, -360, BookingSteps::clean('booking_open_times', []));
        $wire('n12', 'taken', 'n14');
        // CANCEL: the customer's next booking on this page is cancelled, only after a bare "cancel" to the question (n42, n43).
        $node('n15', 'booking_change', 1040, 520, BookingSteps::clean('booking_change', ['find' => 'next', 'action' => 'cancel']));
        $wire('n43', 'next', 'n15');
        // Fix 2026-12-20 (6): the CANCEL word only asks first (nothing is read or changed); the ask is kept for the next turn (n33).
        $node('n40', 'set', 1040, 780, ['ops' => array_merge($result('CONFIRM_CANCEL: ask if they want to cancel their upcoming booking')['ops'], [$set('booking_cancel_ask', '1')])]);
        $wire('n4', 'row_4', 'n40');
        // PALIT_ORAS: the customer's next booking is moved to {{booking_date}} {{booking_time}}.
        $node('n16', 'booking_change', 2340, 360, BookingSteps::clean('booking_change', ['find' => 'next', 'action' => 'reschedule']));
        $wire('n10', 'row_3', 'n16');

        // Every outcome into booking_result (what AI 2 reads).
        // ASK_FIELD keeps booking_field: the next message is the answer to that question (n33 sends it straight to n11).
        // Fix (5): the ask says the time is open (the reply had said "Wala pong available na time" on a bare question).
        $node('n17', 'set', 3120, -720, ['ops' => [$set('booking_result', 'ASK_FIELD: {{booking_time}} on {{booking_day}} is open for {{booking_service}}. Before booking, ask only this question: {{booking_field_question}}')]]);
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
        $wire('n36', 'none', 'n22');
        $node('n23', 'set', 3120, 360, $result('RESCHEDULED: booking #{{booking_id}} is now on {{booking_day}} at {{booking_time}} (Manila time), status {{booking_status}}.', ['booking_time', 'booking_offer']));
        $wire('n16', 'changed', 'n23');
        $node('n24', 'set', 3120, 540, $result('RESCHEDULE_TAKEN: {{booking_time}} on {{booking_date}} is not open, so the booking was not moved.'));
        $wire('n16', 'taken', 'n24');
        $node('n25', 'set', 3120, 720, $result('CANCELLED: booking #{{booking_id}} on {{booking_day}} at {{booking_time}} is cancelled.', ['booking_time', 'booking_offer']));
        $wire('n15', 'changed', 'n25');
        $node('n26', 'set', 3120, 900, $result('NOT_FOUND: {{booking_error}}'));
        foreach (['n15', 'n16'] as $from) $wire($from, 'not_found', 'n26');
        $node('n27', 'set', 3120, 1080, $result('FAILED: {{booking_error}}'));
        foreach ([['n11', 'failed'], ['n12', 'failed'], ['n13', 'failed'], ['n14', 'failed'], ['n15', 'failed'], ['n15', 'taken'], ['n16', 'failed'], ['n36', 'failed']] as [$from, $port]) $wire($from, $port, 'n27');

        // 5. AI 2 "Booking reply": the reply, sent. No chat history (spec 442) and, since fix 2026-12-20 (3), not its own last
        // reply either (it repeated an old one word for word): it speaks from this turn's result only. It still saves the reply.
        // Fix (5, real-AI dry run): the user message carries the result too (with the message alone it answered "Masakit po
        // ang ngipin ko" instead of confirming the booking); one rule per result word; no "saved date" (it read time [NONE]
        // and the ask of a field as "no open time").
        $node('n28', 'ai', 3400, 0, ['model' => self::REPLY_MODEL] + $ai(implode("\n", [
            'You write the reply of this page\'s booking assistant on Messenger. Today is {{current_date}} (Manila).',
            'Services: {{page_services}}. Staff: {{page_staff}}.',
            'Saved booking details: service [{{booking_service}}], time [{{booking_time}}].',
            'This turn\'s result from the booking system (always right): [{{booking_result}}]',
            'Write the reply by the first word of the result:',
            '- BOOKED: confirm the service, the day and the time (Manila time) as written in the result, and say a reminder will be sent before the appointment. Ask nothing else.',
            '- ASK_FIELD: say that the time is available, then ask only the question written after "ask only this question:". Never say that a time is taken or not open; never ask for the service, the day or the time.',
            '- OPEN: say there are open times on that day, list the times as written (only the first six when there are more, then say there are more), and ask which one they want. ' . GenericBookingFlow::OPEN_RULE,
            '- NONE: say there is no open time on that day and ask for another day.',
            '- TAKEN: say that time is not open; when open times are written, offer the first few of them and ask which one they want; when none are, ask for another day.',
            '- CONFIRM_CANCEL: nothing is cancelled yet. Ask if they want their upcoming appointment cancelled and tell them to reply CANCEL to confirm, like: "I-cancel po ba namin ang appointment niyo? Reply CANCEL para kumpirmahin." Never say it is cancelled.',
            '- RESCHEDULED or CANCELLED: say what changed. RESCHEDULE_TAKEN: say that time is not open and ask for another time. NOT_FOUND: say you found no upcoming booking of theirs on this page.',
            '- FAILED: nothing could be checked: ask only for what is missing or wrong (the service, the day or the time) in simple words; say nothing about open times; never copy the error text.',
            '- Empty result and a short "no", "none" or thanks (like "wala po", "wala", "salamat po"): thank them and say they can message anytime; ask nothing.',
            '- Empty result otherwise: answer their message. When they want to book, ask only for what is missing (the service, the day or the time). Never say a day has no open time and never name a day or a time.',
            'For every reply:',
            '- Write in Taglish (mostly Tagalog with some English words), never in full English, unless the customer writes in another language; then their language. Always polite: po and opo, and niyo, kayo and inyo; never mo, ka, iyo or iyong.',
            '- Say "available" or "open" for an open time, never "bukas" (it also means tomorrow).',
            '- Never write the first word of the result (BOOKED, ASK_FIELD, OPEN, NONE, TAKEN, FAILED, CONFIRM_CANCEL) or copy its English; say it in your own Taglish words.',
            '- One to three short sentences, plain text (no ** and no lists with symbols). Do not start with "Pasensya na". Greet only when the customer greets.',
            '- Name days exactly as written in the result (like "Tuesday, Dec 22"). Use only the days, times and services written above; never make up a price, a date, a time or a service. When asked a price, say you do not have the price here and offer to book that service (name it).',
            '- Never ask for the service when a service is saved. Never ask for a mobile number or a phone number.',
        ]), 'booking_answer', 0, 300, true, "Customer's last message: {{last_input}}\nThis turn's result: [{{booking_result}}]\nWrite the reply that follows the result."));
        foreach (['n17', 'n18', 'n19', 'n20', 'n21', 'n22', 'n23', 'n24', 'n25', 'n26', 'n27', 'n5', 'n40'] as $from) $wire($from, 'next', 'n28');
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
