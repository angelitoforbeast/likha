<?php

namespace App\Services\Bookings;

use App\Models\Appointment;
use App\Models\AppointmentField;
use App\Models\AppointmentHistory;
use App\Models\BookingService;
use App\Models\BookingStaff;
use App\Support\Company;
use Carbon\CarbonImmutable;

/**
 * Spec 412: what the Booking calendar, its day panel and the setup screen show, as arrays (the web screens and the bot's
 * identity API answer the same shapes). Every customer value is returned as plain text; the screens put it in as text.
 */
class BookingView
{
    public const TZ = OpenTimes::TZ;
    public const CHIPS = 2;

    public function __construct(private BookingSetup $setup, private BookingSettings $settings, private OpenTimes $times)
    {
    }

    /** A month of a page: days with counts and chips, the services (legend and filter) and the clash count. */
    public function calendar(string $co, string $page, string $month, ?int $serviceId = null): array
    {
        $first = self::month($month);
        $from = $first->startOfMonth();
        $to = $from->addMonth();
        $services = $this->setup->services($co, $page);
        $byId = collect($services)->keyBy('id');
        $q = Appointment::query()->where('page_key', Company::pageKey($page))->where('status', '!=', 'cancelled')->where('source', '!=', Appointment::BLOCK)
            ->where('starts_at', '>=', $from->format('Y-m-d H:i:s'))->where('starts_at', '<', $to->format('Y-m-d H:i:s'))
            ->when($serviceId !== null, fn ($w) => $w->where('service_id', $serviceId))->orderBy('starts_at')->orderBy('id')->limit(5000);
        Company::scopeHost($q, 'host_scope', $co);
        $days = [];
        $firsts = [];
        // Spec 445: a flagged record (no name, a bad date or time) is not on the calendar.
        foreach (app(CalendarFields::class)->cardable($page, $q->get(['id', 'service_id', 'starts_at', 'clash', 'status', 'customer_name'])) as $a) {
            $d = $a->starts_at->format('Y-m-d');
            $days[$d] ??= ['date' => $d, 'count' => 0, 'chips' => [], 'more' => 0, 'clashes' => 0];
            $days[$d]['count']++;
            // Spec 446: the day's first entry (time order) for the month cell; "+N more" is the rest.
            if (!isset($firsts[$d])) {
                $s = $byId[$a->service_id] ?? null;
                $firsts[$d] = ['date' => $d, 'id' => (int) $a->id, 'time' => OpenTimes::label(CarbonImmutable::parse($a->starts_at->format('Y-m-d H:i:s'), self::TZ)),
                    'name' => (string) $a->customer_name, 'service' => $s ? (string) $s->name : 'Service', 'color' => $s ? (string) $s->color : 'slate'];
            }
            if ($a->clash && $a->active()) $days[$d]['clashes']++;
            if (count($days[$d]['chips']) < self::CHIPS) {
                $s = $byId[$a->service_id] ?? null;
                $days[$d]['chips'][] = ['service_id' => (int) $a->service_id, 'name' => $s ? (string) $s->name : 'Service', 'color' => $s ? (string) $s->color : 'slate'];
            }
        }
        foreach ($days as &$d) $d['more'] = max(0, $d['count'] - count($d['chips']));
        unset($d);
        $total = array_sum(array_column($days, 'count'));

        return [
            'page' => $page, 'month' => $from->format('Y-m'), 'label' => $from->format('F Y'), 'today' => now(self::TZ)->toDateString(),
            'total' => $total, 'days_with_bookings' => count($days),
            'subtitle' => $total . ' booking' . ($total === 1 ? '' : 's') . ' across ' . count($days) . ' day' . (count($days) === 1 ? '' : 's') . ' this month',
            'days' => array_values($days),
            'services' => array_map(fn (BookingService $s) => self::service($s), $services),
            'staff' => array_map(fn (BookingStaff $s) => ['id' => (int) $s->id, 'name' => (string) $s->name, 'title' => (string) ($s->title ?? ''), 'label' => $s->label(), 'active' => (bool) $s->active],
                $this->setup->staff($co, $page)),
            'clashes' => $this->clashCount($co, $page),
            'colors' => BookingSetup::COLORS, 'timezone' => 'All times in Manila (GMT+8)',
            // Spec 446 (new keys only; `days` keeps its shape for the bot): each day's first entry with its count and the
            // rest ("+N more"), under the service filter; the blocked times of each day, whatever the filter.
            'firsts' => array_values(array_map(fn ($f) => $f + ['count' => $days[$f['date']]['count'], 'more' => $days[$f['date']]['count'] - 1], $firsts)),
            'blocks' => $this->monthBlocks($co, $page, $from, $to),
        ];
    }

    /**
     * Spec 446: the blocked times of a page's month, per day: {date, count, reasons (up to three)}. A whole-day or longer
     * block shows on the day it starts.
     */
    private function monthBlocks(string $co, string $page, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $q = Appointment::query()->where('page_key', Company::pageKey($page))->where('source', Appointment::BLOCK)->where('status', 'blocked')
            ->where('starts_at', '>=', $from->format('Y-m-d H:i:s'))->where('starts_at', '<', $to->format('Y-m-d H:i:s'))->orderBy('starts_at')->orderBy('id')->limit(2000);
        Company::scopeHost($q, 'host_scope', $co);
        $out = [];
        foreach ($q->get(['id', 'starts_at', 'notes']) as $b) {
            $d = $b->starts_at->format('Y-m-d');
            $out[$d] ??= ['date' => $d, 'count' => 0, 'reasons' => []];
            $out[$d]['count']++;
            $why = trim((string) ($b->notes ?? ''));
            if ($why !== '' && count($out[$d]['reasons']) < 3 && !in_array($why, $out[$d]['reasons'], true)) $out[$d]['reasons'][] = $why;
        }

        return array_values($out);
    }

    /** One day of a page: a card per booking (spec 444: and per blocked time; an unblocked one is gone), in time order. */
    public function day(string $co, string $page, string $date): array
    {
        $day = OpenTimes::day($date);
        if ($day === null) throw BookingError::invalid('Date: a date like 2026-12-18.');
        $q = Appointment::query()->where('page_key', Company::pageKey($page))
            ->where('starts_at', '>=', $day->format('Y-m-d H:i:s'))->where('starts_at', '<', $day->addDay()->format('Y-m-d H:i:s'))
            ->where(fn ($w) => $w->where('source', '!=', Appointment::BLOCK)->orWhere('status', 'blocked'))
            ->orderBy('starts_at')->orderBy('id')->limit(500);
        Company::scopeHost($q, 'host_scope', $co);
        $list = app(CalendarFields::class)->cardable($page, $q->get()); // Spec 445: no card for a flagged record
        $cards = $this->cards($co, $page, $list->all());
        $live = $list->filter(fn ($a) => $a->status !== 'cancelled' && !$a->isBlock());
        $messenger = $live->where('source', 'messenger')->count();

        return [
            'page' => $page, 'date' => $day->toDateString(), 'heading' => $day->format('l, M j'), 'month_short' => strtoupper($day->format('M')), 'day_number' => $day->format('j'),
            'count' => $live->count(), 'messenger' => $messenger,
            'summary' => $live->count() . ' booking' . ($live->count() === 1 ? '' : 's') . ($messenger > 0 ? ' · ' . $messenger . ' from Messenger' : ''),
            'cards' => $cards,
        ];
    }

    /** @param list<Appointment> $list */
    public function cards(string $co, string $page, array $list): array
    {
        if ($list === []) return [];
        $services = collect($this->setup->services($co, $page))->keyBy('id');
        $staff = collect($this->setup->staff($co, $page))->keyBy('id');
        $ids = array_map(fn ($a) => $a->id, $list);
        $rows = AppointmentField::query()->whereIn('appointment_id', $ids)->orderBy('id')->get()->groupBy('appointment_id');
        [$versions, $history] = self::histories($ids);
        $cfg = $this->settings->of($page);
        $cardFields = app(CalendarFields::class); // Spec 445: the card shows the picked custom fields that have a value

        return array_map(function (Appointment $a) use ($services, $staff, $rows, $history, $versions, $cfg, $cardFields, $page) {
            $s = $services[$a->service_id] ?? null;
            $labels = collect((array) ($s?->fields ?? []))->pluck('label', 'key');
            $st = $a->staff_id ? ($staff[$a->staff_id] ?? null) : null;
            $start = CarbonImmutable::parse($a->starts_at->format('Y-m-d H:i:s'), self::TZ);
            $all = $rows[$a->id] ?? collect();
            $fields = $all->reject(fn ($f) => in_array($f->key, Appointment::SYSTEM_FIELDS, true));
            $contact = $all->firstWhere('key', 'contact_name');
            $block = $a->isBlock();
            $hist = $history[$a->id] ?? collect();
            $open = !$block && $a->status !== 'cancelled';

            return [
                'id' => (int) $a->id, 'date' => $start->toDateString(), 'time' => OpenTimes::label($start), 'starts_at' => $start->format('Y-m-d H:i'),
                'ends_at' => $a->ends_at->format('Y-m-d H:i'), 'duration_min' => (int) $a->duration_min,
                'status' => (string) $a->status, 'status_label' => Appointment::STATUSES[$a->status] ?? (string) $a->status,
                'source' => (string) $a->source, 'source_label' => Appointment::SOURCES[$a->source] ?? (string) $a->source,
                'customer_name' => (string) $a->customer_name, 'phone' => $a->phone !== null ? (string) $a->phone : null, 'psid' => $a->psid !== null ? (string) $a->psid : null,
                'notes' => $a->notes !== null ? (string) $a->notes : null, 'cancel_reason' => $a->cancel_reason !== null ? (string) $a->cancel_reason : null,
                // Spec 449: a block has a service object too (readers that draw b.service never break); kind and status say block.
                'service' => $block ? self::BLOCK_SERVICE : ['id' => (int) $a->service_id, 'name' => $s ? (string) $s->name : 'Service', 'color' => $s ? (string) $s->color : 'slate'],
                'staff' => $st ? ['id' => (int) $st->id, 'name' => (string) $st->name, 'label' => $st->label()] : null,
                'fields' => $cardFields->cardFields($page, $fields->map(fn ($f) => ['key' => (string) $f->key, 'label' => (string) ($labels[$f->key] ?? ucfirst(str_replace('_', ' ', $f->key))), 'value' => (string) $f->value])->values()->all()),
                'reminder' => self::reminder($a, $cfg, $all->pluck('value', 'key')->all()),
                'clash' => (bool) $a->clash && $a->active(),
                'conversation_url' => $a->psid && $a->page_id ? '/chatbot/inbox?' . http_build_query(['page_id' => $a->page_id, 'psid' => $a->psid]) : null,
                'actions' => self::actions($a),
                // Spec 444: the desk's card (new keys only; the ones above keep their meaning for the bot).
                'kind' => $block ? 'block' : 'booking',
                'ends_time' => OpenTimes::label(CarbonImmutable::parse($a->ends_at->format('Y-m-d H:i:s'), self::TZ)),
                'start_value' => $a->starts_at->format('H:i'),
                'end_value' => $a->ends_at->format('Y-m-d') > $a->starts_at->format('Y-m-d') ? '24:00' : $a->ends_at->format('H:i'),
                'contact_name' => $contact !== null ? (string) $contact->value : null,
                'version' => (int) ($versions[$a->id] ?? 0),
                'statuses' => $open ? array_map(fn ($v) => ['value' => $v, 'label' => Appointment::STATUSES[$v]], Appointment::VISIT) : [],
                'can_edit' => $open || $block && $a->status === 'blocked',
                'can_cancel' => $open,
                'history' => $hist->take(-50)->map(fn (AppointmentHistory $h) => self::historyRow($h, $labels->all()))->values()->all(),
            ];
        }, $list);
    }

    /** Spec 449: the service of a block card. */
    public const BLOCK_SERVICE = ['id' => 0, 'name' => 'Blocked time', 'color' => 'slate'];
    /** Spec 449: the history rows a card carries: its newest ones. */
    public const CARD_HISTORY = 50;

    /**
     * Spec 449: the versions (the last history row id, as Bookings::version) and the newest CARD_HISTORY history rows of
     * each of these cards. Read per card ids (500 at a time): max(id) grouped by appointment, and the rows numbered per
     * appointment from the newest; no limit across cards, so a long history never pushes another card's rows out.
     * @param list<int> $ids @return array{0: array<int, int>, 1: \Illuminate\Support\Collection}
     */
    private static function histories(array $ids): array
    {
        $versions = [];
        $rows = collect();
        foreach (array_chunk(array_values(array_unique(array_map('intval', $ids))), 500) as $chunk) {
            foreach (AppointmentHistory::query()->whereIn('appointment_id', $chunk)->groupBy('appointment_id')->selectRaw('appointment_id, MAX(id) AS v')->get() as $r) {
                $versions[(int) $r->appointment_id] = (int) $r->v;
            }
            $ranked = AppointmentHistory::query()->whereIn('appointment_id', $chunk)
                ->selectRaw('appointment_history.*, ROW_NUMBER() OVER (PARTITION BY appointment_id ORDER BY id DESC) AS rn');
            $rows = $rows->concat(AppointmentHistory::query()->fromSub($ranked, 'appointment_history')->where('rn', '<=', self::CARD_HISTORY)->orderBy('id')->get());
        }

        return [$versions, $rows->groupBy('appointment_id')];
    }

    public const ACTION_LABELS = ['create' => 'Created', 'status' => 'Status changed', 'edit' => 'Edited', 'reschedule' => 'Rescheduled', 'cancel' => 'Cancelled',
        'reminder' => 'Reminder changed', 'block' => 'Time blocked', 'block_edit' => 'Block edited', 'unblock' => 'Unblocked', 'expire' => 'Not confirmed in time',
        'reply' => 'Messenger reply'];
    public const FIELD_LABELS = ['status' => 'Status', 'customer_name' => 'Patient', 'phone' => 'Phone', 'notes' => 'Notes', 'service' => 'Service', 'staff' => 'Staff',
        'starts_at' => 'Time', 'ends_at' => 'Ends', 'duration_min' => 'Duration (minutes)', 'cancel_reason' => 'Reason', 'source' => 'Source', 'reminder' => 'Reminder',
        'reminder_at' => 'Reminder time', 'reply_status' => 'Reply'];

    /**
     * Spec 444: one history row as the card shows it: when (Manila), who, the action and each change from -> to (a new
     * booking's values have no "from"). Values are text; the screens put them in as text.
     */
    public static function historyRow(AppointmentHistory $h, array $fieldLabels = []): array
    {
        $changes = [];
        foreach ((array) ($h->changes ?? []) as $field => $v) {
            [$from, $to] = is_array($v) && array_is_list($v) && count($v) === 2 ? $v : [null, $v];
            $fmt = function ($x) use ($field) {
                if ($x === null || $x === '') return null;
                if ($field === 'status') return Appointment::STATUSES[$x] ?? (string) $x;
                if ($field === 'source') return Appointment::SOURCES[$x] ?? (string) $x;
                if ($field === 'reply_status') return Appointment::REPLY_STATUSES[$x] ?? (string) $x;
                if (in_array($field, ['starts_at', 'ends_at', 'reminder_at'], true) && is_string($x) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $x)) {
                    return CarbonImmutable::parse($x, self::TZ)->format('M j, Y · g:i A');
                }

                return is_scalar($x) ? (string) $x : null;
            };
            $key = str_starts_with((string) $field, 'field.') ? substr((string) $field, 6) : null;
            $label = $key !== null ? (string) ($fieldLabels[$key] ?? ucfirst(str_replace('_', ' ', $key))) : (self::FIELD_LABELS[$field] ?? ucfirst(str_replace('_', ' ', (string) $field)));
            $changes[] = ['field' => (string) $field, 'label' => $label, 'from' => $fmt($from), 'to' => $fmt($to)];
        }

        return [
            'id' => (int) $h->id, 'at' => CarbonImmutable::parse($h->at->format('Y-m-d H:i:s'), self::TZ)->format('M j, Y · g:i A'), 'by' => (string) $h->by_label,
            'action' => (string) $h->action, 'action_label' => self::ACTION_LABELS[$h->action] ?? (string) $h->action, 'changes' => $changes,
        ];
    }

    /**
     * The card's Messenger reminder. Spec 447: $fields (the booking's field rows, key => value) give the preset, the
     * contact and the reply. The recipient is the chat contact (the patient when no one else booked); a booking with no
     * chat (walk-in, phone, block) is "No Messenger chat". reason: why it failed or was skipped.
     */
    public static function reminder(Appointment $a, array $cfg, array $fields = []): array
    {
        $at = $a->reminder_at ? CarbonImmutable::parse($a->reminder_at->format('Y-m-d H:i:s'), self::TZ) : null;
        $lead = $cfg['reminder_lead_min'];
        $chat = !$a->isBlock() && $a->psid !== null && $a->psid !== '';
        $preset = isset($fields['reminder_preset'], Bookings::PRESETS[$fields['reminder_preset']]) ? (string) $fields['reminder_preset'] : 'default';
        $pageLabel = $lead > 0 ? (BookingSettings::LEADS[$lead] ?? ($lead . ' minutes before')) : 'Off for the page';
        $contact = trim((string) ($fields['contact_name'] ?? ''));
        $recipient = $contact !== '' ? $contact : (string) $a->customer_name;
        $reply = isset($fields['reply_status'], Appointment::REPLY_STATUSES[$fields['reply_status']]) ? (string) $fields['reply_status'] : null;
        $status = (string) $a->reminder_status;

        return [
            'status' => $status, 'status_label' => $chat ? (Appointment::REMINDER[$status] ?? $status) : 'No Messenger chat',
            'at' => $at?->format('Y-m-d H:i'), 'at_label' => $at ? $at->format('M j, Y · g:i A') : null,
            'lead_label' => ($preset !== 'default' ? Bookings::PRESETS[$preset][1] : $pageLabel) . ' · Manila time',
            'to' => $recipient, 'sent_at' => $a->reminder_sent_at?->format('Y-m-d H:i'),
            'note' => $a->reminder_error !== null ? (string) $a->reminder_error : null,
            // Spec 447: the per-booking reminder.
            'messenger' => $chat, 'recipient' => $chat ? $recipient : null,
            'preset' => $preset, 'preset_label' => $preset !== 'default' ? Bookings::PRESETS[$preset][1] : $pageLabel . ' (page default)',
            'presets' => array_map(fn ($k, $v) => ['value' => $k, 'label' => $v[1]], array_keys(Bookings::PRESETS), Bookings::PRESETS),
            'sent_label' => $a->reminder_sent_at ? CarbonImmutable::parse($a->reminder_sent_at->format('Y-m-d H:i:s'), self::TZ)->format('M j, Y · g:i A') . ' (Manila)' : null,
            'due_label' => $chat && $at ? $at->format('M j, Y · g:i A') . ' (Manila)' : null,
            'reason' => in_array($status, ['failed', 'skipped'], true) && $a->reminder_error !== null ? (string) $a->reminder_error : null,
            'reply_status' => $reply, 'reply_label' => $reply !== null ? Appointment::REPLY_STATUSES[$reply] : null,
            'can_edit' => $chat && $a->active() && $status !== 'sent',
        ];
    }

    /** The actions a card offers in its state. */
    public static function actions(Appointment $a): array
    {
        return match ($a->status) {
            'pending' => ['confirm', 'reschedule', 'cancel', 'no_show', 'done', 'reminder'],
            'confirmed' => ['reschedule', 'cancel', 'no_show', 'done', 'reminder'],
            default => [],
        };
    }

    /** The page's active bookings from today on that fall outside their staff member's hours. */
    public function clashCount(string $co, string $page): int
    {
        $q = Appointment::query()->where('page_key', Company::pageKey($page))->where('clash', true)->whereIn('status', Appointment::ACTIVE)
            ->where('starts_at', '>=', now()->startOfDay()->format('Y-m-d H:i:s'));

        return Company::scopeHost($q, 'host_scope', $co)->count();
    }

    /** The open times of a day for the Reschedule and Add booking pickers. */
    public function openTimes(string $co, string $page, string $date, BookingService $service, ?BookingStaff $staff, ?int $ignore = null, array $opt = []): array
    {
        $day = OpenTimes::day($date);
        if ($day === null) throw BookingError::invalid('Date: a date like 2026-12-18.');
        $names = collect($this->setup->staff($co, $page))->keyBy('id');
        $list = $this->times->times($co, $page, $day->toDateString(), $service, $staff, $ignore, null, $opt);

        return ['date' => $day->toDateString(), 'day' => $day->format('l'), 'service' => (string) $service->name, 'count' => count($list),
            'times' => array_map(fn ($o) => ['time' => OpenTimes::label($o['at']), 'value' => $o['at']->format('H:i'), 'staff_id' => $o['staff_id'],
                'staff' => isset($names[$o['staff_id']]) ? $names[$o['staff_id']]->label() : null], $list)];
    }

    /** The setup of a page: services, staff with their hours, the settings. */
    public function setupOf(string $co, string $page): array
    {
        return [
            'page' => $page,
            'services' => array_map(fn (BookingService $s) => self::service($s), $this->setup->services($co, $page)),
            'staff' => array_map(fn (BookingStaff $s) => ['id' => (int) $s->id, 'name' => (string) $s->name, 'title' => (string) ($s->title ?? ''), 'label' => $s->label(),
                'user_id' => $s->user_id, 'services' => array_map('intval', (array) ($s->services ?? [])), 'active' => (bool) $s->active, 'hours' => $this->setup->hours($s)],
                $this->setup->staff($co, $page)),
            'settings' => $this->settings->of($page),
            'colors' => BookingSetup::COLORS, 'steps' => BookingSettings::STEPS, 'leads' => BookingSettings::LEADS, 'placeholders' => BookingSettings::PLACEHOLDERS,
            // Spec 447: the Messenger reply texts (Taglish, po) and the placeholders they can use.
            'reply_labels' => BookingSettings::REPLY_LABELS, 'reply_placeholders' => BookingSettings::REPLY_PLACEHOLDERS,
        ];
    }

    public static function service(BookingService $s): array
    {
        return ['id' => (int) $s->id, 'name' => (string) $s->name, 'duration_min' => (int) $s->duration_min, 'buffer_min' => (int) ($s->buffer_min ?? 0), 'price' => $s->price !== null ? (float) $s->price : null,
            'color' => (string) $s->color, 'active' => (bool) $s->active, 'fields' => array_values((array) ($s->fields ?? []))];
    }

    /** "2026-12" (or blank = this month) as the first day of the month in Manila. */
    public static function month(mixed $m): CarbonImmutable
    {
        if (is_string($m) && preg_match('/^(\d{4})-(\d{2})$/', $m, $x) && (int) $x[2] >= 1 && (int) $x[2] <= 12 && (int) $x[1] >= 2000 && (int) $x[1] <= 2100) {
            return CarbonImmutable::create((int) $x[1], (int) $x[2], 1, 0, 0, 0, self::TZ);
        }

        return now(self::TZ)->toImmutable()->startOfMonth();
    }
}
