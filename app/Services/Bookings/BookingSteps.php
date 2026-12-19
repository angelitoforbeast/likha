<?php

namespace App\Services\Bookings;

use App\Models\Appointment;
use App\Models\BookingService;
use App\Models\BookingStaff;
use App\Services\Chatbot\ChatbotVars;
use App\Services\Chatbot\FlowGraph;
use App\Services\Chatbot\FlowRun;
use App\Services\Chatbot\TableStep;
use App\Support\BusinessType;
use App\Support\Company;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Amendment 412-3: the three booking steps of the flow editor. They read and write the site's own booking tables directly
 * (OpenTimes, Bookings), for the page the chat is on and that page's company; no API, no key, no outside call.
 *
 * - "Booking: open times": the open times of a date for a service (and a staff member, or anyone): open, none or failed.
 * - "Booking: book": books a time for the chat's customer (their psid): booked, taken (the time is no longer open) or
 *   failed (a missing or wrong input, bookings off).
 * - "Booking: change": the customer's next booking, or a booking by its number: reschedule, cancel or confirm; changed,
 *   taken, not_found or failed.
 *
 * Every input is a text with variables (the editor shows them all, with their defaults); every output is saved into the
 * customer field the step names (empty = not saved). On a refusal the reason output gets the reason, so the next step can
 * say it. A booking write of a run's step is done once (the table steps' run state, TableStep::WRITES). The Test tab
 * writes nothing: open times really reads; book and change are tried inside a transaction that is rolled back, so the
 * exit and the outputs are what the live step would give, without a booking.
 */
class BookingSteps
{
    /** Spec 441: "Booking: custom fields" asks the chosen service's custom fields one by one (the generic booking flow). */
    public const TYPES = ['booking_open_times' => 'Booking: open times', 'booking_book' => 'Booking: book', 'booking_change' => 'Booking: change',
        'booking_fields' => 'Booking: custom fields'];

    /** The exits of each step (FlowGraph::ports), the first is the good one. */
    public const PORTS = [
        'booking_open_times' => ['open', 'none', 'failed'],
        'booking_book' => ['booked', 'taken', 'failed'],
        'booking_change' => ['changed', 'taken', 'not_found', 'failed'],
        'booking_fields' => ['ask', 'done', 'failed'],
    ];

    /** What each exit means, for the editor. */
    public const PORT_HELP = [
        'booking_open_times' => [
            'open' => 'There are open times; they are in the outputs.',
            'none' => 'No open time that day (a day off, fully booked, past, or outside the booking window).',
            'failed' => 'An input is missing or wrong (no such service or staff member, a date it cannot read), or bookings are off for the page. The reason is in the "Why" output.',
        ],
        'booking_book' => [
            'booked' => 'The booking is saved; its number, day, time and status are in the outputs.',
            'taken' => 'That time is no longer open (just taken, or outside the hours). Read the open times again and offer them.',
            'failed' => 'An input is missing or wrong (a required custom field, a time it cannot read, no such service), or bookings are off for the page. The reason is in the "Why" output.',
        ],
        'booking_change' => [
            'changed' => 'The booking is changed; its day, time and status are in the outputs.',
            'taken' => 'Reschedule only: the new time is not open.',
            'not_found' => 'The customer has no upcoming booking on this page, or no booking has that number, or (more than one upcoming booking) which one is not guessed: the reason lists their numbers.',
            'failed' => 'An input is missing or wrong, the booking cannot be changed that way (e.g. it is cancelled), or bookings are off. The reason is in the "Why" output.',
        ],
        'booking_fields' => [
            'ask' => 'The service has a custom field not answered yet: its question is in the outputs. Send it, wait for the reply, and come back to this step.',
            'done' => 'Every custom field of the service is answered (or it has none). The answers are in the "Answers" output, for Booking: book.',
            'failed' => 'The service is not a service of this page (or bookings are off for the page). The reason is in the "Why" output.',
        ],
    ];

    /** What each step does, for the editor. */
    public const HELP = [
        'booking_open_times' => 'Reads the open times of one day from this site\'s bookings: the staff members\' hours for that date, minus their bookings, the minimum notice and the booking window. The page is the page the chat is on.',
        'booking_book' => 'Books a time for this customer (the chat\'s Messenger customer) on the page the chat is on, at one of the open times. The reminder is set as Bookings setup says (sent at once when the time is nearer than the reminder lead).',
        'booking_change' => 'Changes one of this customer\'s bookings on the page the chat is on: moves it to another open time, cancels it (the time is free again) or confirms it.',
        'booking_fields' => 'Asks the custom fields of the chosen service, as Bookings setup of the page the chat is on lists them, one at a time: it keeps the reply to the field asked last, then gives the next field not answered yet (ask) or says all are answered (done). Wire ask to a Send message that sends {{booking_field_question}}, waits and saves the reply into {{booking_field_answer}}, and wire its reply back to this step.',
    ];

    /**
     * The inputs of each step: key => [label, default (variables allowed), help, required]. Fixed inputs the step takes on
     * its own (the page and the customer of the chat) are in FIXED.
     */
    public const INPUTS = [
        'booking_open_times' => [
            'date' => ['Date', '{{booking_date}}', 'The day to look at, in Manila time: 2026-12-18, Dec 18, tomorrow.', true],
            'service' => ['Service', '{{booking_service}}', 'The service as named in Bookings setup (or its number).', true],
            'staff' => ['Staff member', '{{booking_staff}}', 'Optional: a staff member\'s name. Empty or "any" = anyone who does the service.', false],
        ],
        'booking_book' => [
            'date' => ['Date', '{{booking_date}}', 'The day of the booking: 2026-12-18, Dec 18, tomorrow.', true],
            'time' => ['Time', '{{booking_time}}', 'One of the open times, e.g. 9:00 AM.', true],
            'service' => ['Service', '{{booking_service}}', 'The service as named in Bookings setup (or its number).', true],
            'staff' => ['Staff member', '{{booking_staff}}', 'Optional. Empty or "any" = the first free staff member at that time.', false],
            'customer_name' => ['Customer name', '{{full_name}}', 'The name on the booking.', true],
            'phone' => ['Phone', '{{customer_phone}}', 'Optional.', false],
            'notes' => ['Notes', '', 'Optional; shown on the booking card.', false],
            // Spec 441: the answers "Booking: custom fields" collected (a JSON of key => answer); each fills its field.
            'answers' => ['Custom field answers', '', 'Optional: the "Answers" output of Booking: custom fields (e.g. {{booking_answers}}); each answer fills the custom field of its key. A custom field row below wins over it.', false],
        ],
        'booking_change' => [
            'booking_id' => ['Booking number', '{{booking_id}}', 'Only with "Which booking: by booking number" (e.g. the "Booking number" output of Booking: book).', false],
            'date' => ['New date', '{{booking_date}}', 'Reschedule only.', false],
            'time' => ['New time', '{{booking_time}}', 'Reschedule only: one of the open times.', false],
            'staff' => ['Staff member', '', 'Reschedule only, optional: empty keeps the staff member when free, "any" = anyone free.', false],
            'reason' => ['Reason', '', 'Cancel only, optional: kept on the booking.', false],
        ],
        'booking_fields' => [
            'service' => ['Service', '{{booking_service}}', 'The service as named in Bookings setup (or its number): its custom fields are asked.', true],
            'answers' => ['Answers so far', '{{booking_answers}}', 'The "Answers" output of this step (kept between the questions). Clear it at the start of a booking.', false],
            'field' => ['Field asked last', '{{booking_field}}', 'The "Field asked" output of this step: the reply is kept as that field\'s answer.', false],
            'answer' => ['Reply', '{{booking_field_answer}}', 'The customer\'s reply to the question asked last.', false],
        ],
    ];

    /** The inputs every step takes from the chat itself (shown, not edited). */
    public const FIXED = [
        'booking_open_times' => ['Page' => 'the page the chat is on'],
        'booking_book' => ['Page' => 'the page the chat is on', 'Customer' => 'the chat\'s Messenger customer (for the reminder and the inbox link)'],
        'booking_change' => ['Page' => 'the page the chat is on', 'Customer' => 'the chat\'s Messenger customer (only their own bookings)'],
        'booking_fields' => ['Page' => 'the page the chat is on (its own services and their custom fields)'],
    ];

    /** The choices of Booking: change. */
    public const FIND = ['next' => 'The customer\'s next booking on this page', 'id' => 'By booking number'];
    public const ACTIONS = ['reschedule' => 'Reschedule (move to another open time)', 'cancel' => 'Cancel (frees the time)', 'confirm' => 'Confirm (a pending booking)'];

    /** The outputs of each step: key => [label, default customer field (empty = not saved)]. */
    public const OUTPUTS = [
        'booking_open_times' => [
            'times' => ['Open times, e.g. "9:00 AM, 9:15 AM, 1:30 PM"', 'booking_times'],
            'count' => ['Number of open times', 'booking_count'],
            'first' => ['First open time', 'booking_first'],
            'date' => ['Date (YYYY-MM-DD)', 'booking_date'],
            'date_label' => ['Day, e.g. "Thursday, Dec 18"', 'booking_day'],
            'service' => ['Service, as named in setup', ''],
            'staff' => ['Staff member ("any" when none was asked)', ''],
            'reason' => ['Why it failed (empty otherwise)', 'booking_error'],
        ],
        'booking_book' => [
            'id' => ['Booking number', 'booking_id'],
            'date' => ['Date (YYYY-MM-DD)', ''],
            'date_label' => ['Day, e.g. "Thursday, Dec 18"', 'booking_day'],
            'time' => ['Time, e.g. "9:00 AM"', 'booking_time'],
            'service' => ['Service', ''],
            'staff' => ['Staff member who got the booking', 'booking_staff_name'],
            'status' => ['Status: pending or confirmed', 'booking_status'],
            'reason' => ['Why it was not booked (empty otherwise)', 'booking_error'],
        ],
        'booking_change' => [
            'id' => ['Booking number', 'booking_id'],
            'date' => ['Date (YYYY-MM-DD)', ''],
            'date_label' => ['Day, e.g. "Thursday, Dec 18"', 'booking_day'],
            'time' => ['Time, e.g. "9:00 AM"', 'booking_time'],
            'service' => ['Service', ''],
            'staff' => ['Staff member', 'booking_staff_name'],
            'status' => ['Status: pending, confirmed or cancelled', 'booking_status'],
            'reason' => ['Why it was not changed (empty otherwise)', 'booking_error'],
        ],
        'booking_fields' => [
            'field' => ['Field asked (its key; empty when done)', 'booking_field'],
            'label' => ['Field asked (its label)', 'booking_field_label'],
            'question' => ['The question to send, e.g. "Pakisagot po: Branch"', 'booking_field_question'],
            'answers' => ['Answers (key => answer, for Booking: book)', 'booking_answers'],
            'reason' => ['Why it failed (empty otherwise)', 'booking_error'],
        ],
    ];

    /** Spec 441: replies to an optional custom field that mean "none" (its answer is left empty). */
    public const SKIP_WORDS = ['wala', 'wala po', 'none', 'n/a', 'skip', 'no', 'hindi', 'pass'];

    public const MAX_FIELDS = 20;

    public function __construct(private Bookings $bookings, private OpenTimes $times, private BookingSettings $settings)
    {
    }

    /** The clean config of a step: every input (its default when missing), every output, and the step's own choices. */
    public static function clean(string $type, array $c): array
    {
        $text = fn ($v) => mb_substr(is_scalar($v) ? (string) $v : '', 0, FlowGraph::MAX_TEXT);
        $in = is_array($c['inputs'] ?? null) ? $c['inputs'] : [];
        $out = is_array($c['outputs'] ?? null) ? $c['outputs'] : [];
        $r = ['inputs' => [], 'outputs' => []];
        foreach (self::INPUTS[$type] ?? [] as $k => $def) $r['inputs'][$k] = array_key_exists($k, $in) ? $text($in[$k]) : $def[1];
        foreach (self::OUTPUTS[$type] ?? [] as $k => $def) {
            $r['outputs'][$k] = ChatbotVars::norm(array_key_exists($k, $out) ? (is_scalar($out[$k]) ? (string) $out[$k] : '') : $def[1]);
        }
        if ($type === 'booking_book') {
            $rows = [];
            foreach (array_slice(array_values(array_filter(is_array($c['fields'] ?? null) ? $c['fields'] : [], 'is_array')), 0, self::MAX_FIELDS) as $f) {
                $key = is_scalar($f['key'] ?? null) ? strtolower(trim((string) $f['key'])) : '';
                $rows[] = ['key' => preg_match('/^[a-z][a-z0-9_]{0,39}$/', $key) ? $key : '', 'value' => $text($f['value'] ?? '')];
            }
            $r['fields'] = $rows;
        }
        if ($type === 'booking_change') {
            $r['find'] = array_key_exists($c['find'] ?? '', self::FIND) ? $c['find'] : 'next';
            $r['action'] = array_key_exists($c['action'] ?? '', self::ACTIONS) ? $c['action'] : 'reschedule';
        }

        return $r;
    }

    /** What a step still lacks for Publish (a required input left empty, a custom field row without a key), or null. */
    public static function problem(array $node): ?string
    {
        $type = (string) ($node['type'] ?? '');
        $c = self::clean($type, (array) ($node['config'] ?? []));
        $step = self::TYPES[$type] . ' step ' . ($node['id'] ?? '');
        $need = array_filter(self::INPUTS[$type], fn ($d) => $d[3]);
        if ($type === 'booking_change') {
            if ($c['find'] === 'id') $need['booking_id'] = self::INPUTS[$type]['booking_id'];
            if ($c['action'] === 'reschedule') {
                $need['date'] = self::INPUTS[$type]['date'];
                $need['time'] = self::INPUTS[$type]['time'];
            }
        }
        foreach ($need as $k => $d) if (trim($c['inputs'][$k]) === '') return $step . ' needs "' . $d[0] . '".';
        foreach ($c['fields'] ?? [] as $i => $f) if ($f['key'] === '') return $step . ', custom field ' . ($i + 1) . ': name the field (its key in Bookings setup).';

        return null;
    }

    /** The customer fields a step writes (for the editor's variable list). @return list<string> */
    public static function writes(array $node): array
    {
        $type = (string) ($node['type'] ?? '');
        if (!isset(self::TYPES[$type])) return [];

        return array_values(array_filter(self::clean($type, (array) ($node['config'] ?? []))['outputs'], fn ($f) => $f !== ''));
    }

    /**
     * The editor's description of the steps (labels, help, inputs, outputs, exits, choices) and the custom field keys of
     * the company's services. $on: the company takes appointments (the Add buttons show).
     */
    public static function forEditor(?string $co): array
    {
        $types = [];
        foreach (self::TYPES as $type => $label) {
            $types[$type] = [
                'label' => $label, 'help' => self::HELP[$type],
                'inputs' => array_map(fn ($k, $d) => ['key' => $k, 'label' => $d[0], 'default' => $d[1], 'help' => $d[2], 'required' => $d[3]], array_keys(self::INPUTS[$type]), self::INPUTS[$type]),
                'fixed' => array_map(fn ($k, $v) => ['label' => $k, 'value' => $v], array_keys(self::FIXED[$type]), self::FIXED[$type]),
                'outputs' => array_map(fn ($k, $d) => ['key' => $k, 'label' => $d[0], 'default' => ChatbotVars::norm($d[1])], array_keys(self::OUTPUTS[$type]), self::OUTPUTS[$type]),
                'ports' => array_map(fn ($p) => ['port' => $p, 'help' => self::PORT_HELP[$type][$p]], self::PORTS[$type]),
            ];
        }
        $fields = [];
        $on = $co !== null && \App\Support\PageType::companyHasAppointments($co);
        if ($on) {
            $q = BookingService::query()->select('fields');
            foreach (Company::scopeHost($q, 'host_scope', $co)->limit(1000)->get() as $s) {
                foreach ((array) ($s->fields ?? []) as $f) if (!empty($f['key'])) $fields[$f['key']] ??= ['key' => (string) $f['key'], 'label' => (string) ($f['label'] ?? $f['key'])];
            }
        }

        return ['on' => $on, 'types' => $types, 'find' => self::FIND, 'actions' => self::ACTIONS, 'fields' => array_values(array_slice($fields, 0, self::MAX_FIELDS))];
    }

    /** @return array{port: string, note: string, no_order?: bool} */
    public function run(FlowRun $run, string $nodeId, string $type, array $config): array
    {
        $c = self::clean($type, $config);
        $vars = $run->vars();
        $in = [];
        foreach ($c['inputs'] as $k => $tpl) $in[$k] = trim(mb_substr(ChatbotVars::interpolate($tpl, $vars), 0, FlowGraph::MAX_TEXT));
        $label = self::TYPES[$type];
        try {
            $co = Company::ofPage($run->pageName) ?? Company::current();
            [$port, $note, $values] = Company::as($co, fn () => match ($type) {
                'booking_open_times' => $this->openTimes($run, $co, $in),
                'booking_book' => $this->book($run, $nodeId, $co, $in, $c, $vars),
                'booking_change' => $this->change($run, $nodeId, $co, $in, $c),
                'booking_fields' => $this->customFields($run, $co, $in),
            });
        } catch (BookingError $e) {
            $port = match (true) {
                in_array($e->errorCode, ['taken', 'outside_hours'], true) && $type !== 'booking_open_times' => 'taken',
                $e->errorCode === 'not_found' && $type === 'booking_change' => 'not_found',
                default => 'failed',
            };
            [$note, $values] = [($run->test ? 'Test: ' : '') . $label . ' → ' . str_replace('_', ' ', $port) . ': ' . $e->getMessage(), ['reason' => $e->getMessage()]];
            // Spec 442: a time just taken gives the time the step tried (clean, e.g. "9:00 AM"), for the retry message.
            if ($port === 'taken' && ($day = OpenTimes::day($in['date'] ?? '')) && ($at = OpenTimes::time($day, $in['time'] ?? ''))) $values['time'] = OpenTimes::label($at);
        } catch (Throwable $e) {
            report($e);
            [$port, $note, $values] = ['failed', $label . ' failed: the bookings could not be read or saved. Try again.', ['reason' => 'The booking could not be saved. Try again.']];
        }
        if ($values !== null) $this->save($run, $nodeId, $c['outputs'], $values);
        $run->event('booking', $nodeId, ['step' => $type, 'result' => $run->test ? 'test ' . $port : $port]
            + (($values['id'] ?? '') !== '' ? ['booking' => (string) $values['id']] : [])
            + (($values['reason'] ?? '') !== '' ? ['error' => (string) $values['reason']] : []));

        return ['port' => $port, 'note' => $note] + ($run->test || $port !== self::PORTS[$type][0] ? ['no_order' => true] : []);
    }

    /** The page of the chat, of an Appointments company, with bookings on. */
    private function page(string $co, FlowRun $run): string
    {
        if (!\App\Support\PageType::companyHasAppointments($co)) throw new BookingError('off', 'Bookings are for Appointments companies.');
        // Spec 424: an Orders page of the company is no booking page either (ofCompanyPage takes Appointments pages only).
        $page = BookingPages::ofCompanyPage($co, $run->pageName);
        if ($page === null) throw BookingError::invalid('This chat\'s page is not a page of the company.');
        if (!$this->settings->of($page)['enabled']) throw new BookingError('off', 'Bookings are off for this page.');

        return $page;
    }

    /** @return array{0: string, 1: string, 2: array<string, string>} */
    private function openTimes(FlowRun $run, string $co, array $in): array
    {
        $page = $this->page($co, $run);
        $service = $this->bookings->service($co, $page, $in['service']);
        $staff = $this->bookings->staff($co, $page, $in['staff']);
        $day = OpenTimes::day($in['date']);
        if ($day === null) throw BookingError::invalid('Date: a date like 2026-12-18 or Dec 18.');
        $list = $this->times->times($co, $page, $day->toDateString(), $service, $staff);
        $values = ['date' => $day->toDateString(), 'date_label' => $day->format('l, M j'), 'service' => (string) $service->name, 'staff' => $staff ? $staff->label() : 'any',
            'times' => implode(', ', array_map(fn ($o) => OpenTimes::label($o['at']), $list)), 'count' => (string) count($list),
            'first' => $list ? OpenTimes::label($list[0]['at']) : '', 'reason' => ''];
        $n = count($list);

        return [$n ? 'open' : 'none', ($run->test ? 'Test: ' : '') . $n . ' open time' . ($n === 1 ? '' : 's') . ' for ' . $service->name . ' on ' . $values['date_label'], $values];
    }

    /** @return array{0: string, 1: string, 2: ?array<string, string>} */
    private function book(FlowRun $run, string $nodeId, string $co, array $in, array $c, array $vars): array
    {
        $page = $this->page($co, $run);
        $fields = [];
        foreach ($c['fields'] as $f) {
            if ($f['key'] !== '') $fields[$f['key']] = trim(mb_substr(ChatbotVars::interpolate($f['value'], $vars), 0, FlowGraph::MAX_TEXT));
        }
        // Spec 441: the answers of Booking: custom fields fill the fields no row above names.
        foreach (self::answers($in['answers'] ?? '') as $k => $v) $fields[$k] ??= $v;
        $args = ['date' => $in['date'], 'time' => $in['time'], 'service' => $in['service'], 'staff' => $in['staff'], 'customer_name' => $in['customer_name'],
            'phone' => $in['phone'], 'notes' => $in['notes'], 'psid' => $run->psid(), 'fields' => $fields,
            // Spec 444: the chat person (the contact), kept apart from the patient (customer_name may be someone else).
            'contact_name' => ChatbotVars::interpolate('{{full_name}}', $vars)];
        $make = fn () => $this->bookings->book($co, $page, $args, 'messenger');
        if ($run->test) {
            $values = $this->tried(fn () => self::row($make()));

            return ['booked', 'Test: would book ' . $values['service'] . ' on ' . $values['date_label'] . ' at ' . $values['time'] . ' with ' . ($values['staff'] ?: 'anyone') . ' (nothing saved)', ['id' => ''] + $values];
        }

        return $this->once($run, $nodeId, function () use ($make) {
            $values = self::row($make());

            return ['booked', 'Booked #' . $values['id'] . ': ' . $values['service'] . ' on ' . $values['date_label'] . ' at ' . $values['time'] . ($values['staff'] !== '' ? ' with ' . $values['staff'] : ''), $values];
        });
    }

    /** @return array{0: string, 1: string, 2: ?array<string, string>} */
    private function change(FlowRun $run, string $nodeId, string $co, array $in, array $c): array
    {
        $page = $this->page($co, $run);
        $a = null;
        if ($c['find'] === 'id') {
            if (!ctype_digit($in['booking_id'])) throw new BookingError('not_found', 'No booking has the number "' . mb_substr($in['booking_id'], 0, 20) . '".');
            $a = $this->bookings->appointment($co, (int) $in['booking_id'], $page);
            // A booking number reaches the chat's own customer's bookings only (the Test tab, which saves nothing, any).
            if (!$run->test && (string) $a->psid !== $run->psid()) throw new BookingError('not_found', 'No booking of this customer has that number.');
        } else {
            // Spec 447: one contact can have two visits (for self and someone else): with more than one upcoming booking the
            // step never guesses; it takes the one a tap of a reminder names, else not_found asking which booking.
            $list = $this->bookings->upcomingOf($co, $page, $run->psid());
            $named = BookingReplies::idOf($run->tap);
            $a = $named !== null ? (collect($list)->firstWhere('id', $named)) : null;
            if ($a === null && count($list) > 1) throw new BookingError('not_found', self::which($list));
            $a ??= $list[0] ?? null;
            if ($a === null) throw new BookingError('not_found', 'This customer has no upcoming booking on this page.');
        }
        $action = $c['action'];
        $make = fn () => match ($action) {
            'reschedule' => $this->bookings->reschedule($co, $a, $in['date'], $in['time'], $in['staff'] !== '' ? $in['staff'] : null),
            // Spec 447 story 7: a cancel in Messenger saves "Cancelled by customer in Messenger" (spec 449: the step's reason after " – ") and stops the reminder.
            'cancel' => $this->bookings->cancelFromMessenger($a, $in['reason']),
            default => $this->bookings->setStatus($a, $action, $in['reason']),
        };
        $done = ['reschedule' => 'Moved', 'cancel' => 'Cancelled', 'confirm' => 'Confirmed'][$action];
        if ($run->test) {
            $values = $this->tried(fn () => self::row($make()));

            return ['changed', 'Test: would change #' . $values['id'] . ' (' . strtolower($done) . ': ' . $values['date_label'] . ' at ' . $values['time'] . ', ' . $values['status'] . '; nothing saved)', $values];
        }

        return $this->once($run, $nodeId, function () use ($make, $done) {
            $values = self::row($make());

            return ['changed', $done . ' #' . $values['id'] . ': ' . $values['date_label'] . ' at ' . $values['time'] . ' (' . $values['status'] . ')', $values];
        });
    }

    /** Spec 447: the not_found reason when the customer has more than one upcoming booking (their numbers, for "By booking number"). */
    private static function which(array $list): string
    {
        $items = array_map(function (Appointment $a) {
            $start = CarbonImmutable::parse($a->starts_at->format('Y-m-d H:i:s'), OpenTimes::TZ);

            return '#' . $a->id . ' (' . $start->format('l, M j') . ' at ' . OpenTimes::label($start) . ')';
        }, array_slice($list, 0, 5));

        return 'This customer has ' . count($list) . ' upcoming bookings on this page; which booking? Use "By booking number" with one of: ' . implode(', ', $items) . '.';
    }

    /** Spec 441: an answer is kept up to this many characters, so the answers of every field fit one customer field. */
    public const MAX_ANSWER = 140;

    /**
     * Spec 441, "Booking: custom fields": keeps the reply to the field asked last (when it is a field of the service), then
     * gives the next custom field of the service not answered yet (ask), or done. Reads the page's own services only, so a
     * service of another page is refused (failed). Writes no booking; only the outputs.
     * @return array{0: string, 1: string, 2: array<string, string>}
     */
    private function customFields(FlowRun $run, string $co, array $in): array
    {
        $page = $this->page($co, $run);
        $service = $this->bookings->service($co, $page, $in['service']);
        $fields = [];
        foreach ((array) ($service->fields ?? []) as $f) {
            $key = (string) ($f['key'] ?? '');
            if ($key !== '') $fields[$key] = ['label' => (string) ($f['label'] ?? $key), 'required' => !empty($f['required'])];
        }
        // Only the service's own keys are kept (an answer of an earlier booking's other service is dropped).
        $answers = array_intersect_key(self::answers($in['answers']), $fields);
        $asked = trim($in['field']);
        $reply = trim($in['answer']);
        if (isset($fields[$asked]) && $reply !== '') {
            $skip = !$fields[$asked]['required'] && in_array(mb_strtolower(rtrim($reply, '.! ')), self::SKIP_WORDS, true);
            $answers[$asked] = $skip ? '' : mb_substr($reply, 0, self::MAX_ANSWER);
        }
        $json = $answers ? json_encode($answers, JSON_UNESCAPED_UNICODE) : '';
        foreach ($fields as $key => $f) {
            if (array_key_exists($key, $answers)) continue;
            $question = 'Pakisagot po: ' . $f['label'] . ($f['required'] ? '' : ' (puwedeng "wala" kung wala po)');

            return ['ask', ($run->test ? 'Test: ' : '') . 'Asks "' . $f['label'] . '" for ' . $service->name,
                ['field' => $key, 'label' => $f['label'], 'question' => $question, 'answers' => $json, 'reason' => '']];
        }

        return ['done', ($run->test ? 'Test: ' : '') . count($answers) . ' custom field' . (count($answers) === 1 ? '' : 's') . ' answered for ' . $service->name,
            ['field' => '', 'label' => '', 'question' => '', 'answers' => $json, 'reason' => '']];
    }

    /** Spec 441: the answers JSON of Booking: custom fields (key => text); anything else is no answer. @return array<string, string> */
    public static function answers(mixed $json): array
    {
        $data = is_string($json) && trim($json) !== '' ? json_decode(trim($json), true) : null;
        $out = [];
        foreach (is_array($data) ? $data : [] as $k => $v) {
            if (is_string($k) && preg_match('/^[a-z][a-z0-9_]{0,39}$/', $k) && is_scalar($v)) $out[$k] = mb_substr(trim((string) $v), 0, self::MAX_ANSWER);
        }

        return $out;
    }

    /** The Test tab: the write inside a transaction that is always rolled back (nothing is saved, no reminder is sent). */
    private function tried(\Closure $write): array
    {
        DB::beginTransaction();
        try {
            return $write();
        } finally {
            DB::rollBack();
        }
    }

    /**
     * A booking write done once per run and node (the run state of the table steps): a second pass of the same run writes
     * nothing, keeps the outputs as they are and goes on by the good exit. A refused or failed write is let go.
     * @return array{0: string, 1: string, 2: ?array<string, string>}
     */
    private function once(FlowRun $run, string $nodeId, \Closure $write): array
    {
        $run->runId ??= bin2hex(random_bytes(4));
        $key = $run->flowId . ':' . $run->runId . ':' . $nodeId;
        $claims = json_decode((string) $run->fields->get(TableStep::WRITES), true);
        $claims = is_array($claims) ? $claims : [];
        if (isset($claims[$key])) {
            $prev = $claims[$key];
            $why = ($prev['state'] ?? '') === 'done' ? ($prev['note'] ?? '') : 'tried before, the result is not known, so not done again';

            return [(string) ($prev['port'] ?? 'booked'), 'Already done in this run' . ($why !== '' ? ': ' . $why : ''), null];
        }
        $save = function (array $claims) use ($run) {
            uasort($claims, fn ($a, $b) => ($a['at'] ?? 0) <=> ($b['at'] ?? 0));
            $run->fields->set(TableStep::WRITES, json_encode(array_slice($claims, -TableStep::CLAIMS, null, true), JSON_UNESCAPED_UNICODE));
        };
        $save($claims + [$key => ['state' => 'writing', 'at' => now()->getTimestamp()]]);
        try {
            [$port, $note, $values] = $write();
        } catch (Throwable $e) {
            $save($claims); // nothing was written: a later pass may try again
            throw $e;
        }
        $save($claims + [$key => ['state' => 'done', 'port' => $port, 'note' => mb_substr($note, 0, 120), 'at' => now()->getTimestamp()]]);

        return [$port, $note, $values];
    }

    /** Each output into its customer field (an empty field name = not saved). */
    private function save(FlowRun $run, string $nodeId, array $outputs, array $values): void
    {
        foreach ($outputs as $k => $field) {
            if ($field === '' || !array_key_exists($k, $values)) continue;
            $v = mb_substr((string) $values[$k], 0, FlowGraph::MAX_TEXT);
            $run->fields->set($field, $v);
            $run->event('field', $nodeId, ['op' => 'set', 'field' => $field, 'value' => $v]);
        }
    }

    /** @return array<string, string> the outputs of a booking */
    private static function row(Appointment $a): array
    {
        $start = CarbonImmutable::parse($a->starts_at->format('Y-m-d H:i:s'), OpenTimes::TZ);
        $staff = $a->staff_id ? BookingStaff::find($a->staff_id) : null;
        $service = BookingService::find($a->service_id);

        return ['id' => (string) $a->id, 'date' => $start->toDateString(), 'date_label' => $start->format('l, M j'), 'time' => OpenTimes::label($start),
            'service' => $service ? (string) $service->name : '', 'staff' => $staff ? $staff->label() : '', 'status' => (string) $a->status, 'reason' => ''];
    }
}
