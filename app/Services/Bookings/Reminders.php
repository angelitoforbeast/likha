<?php

namespace App\Services\Bookings;

use App\Models\Appointment;
use App\Models\AppointmentField;
use App\Models\BookingService;
use App\Models\BookingStaff;
use App\Services\Chatbot\BotcakeOutbox;
use App\Services\Chatbot\Gateways;
use App\Services\Chatbot\MessagingProvider;
use App\Support\BusinessType;
use App\Support\Company;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;

/**
 * Spec 412: the Messenger reminders of a company's bookings (bookings:remind, every minute since amendment 412-3). A booking
 * whose reminder is scheduled, whose reminder time has come and that is still pending or confirmed is claimed with one
 * conditional UPDATE (scheduled -> sending): only one run ever gets it, so a reminder is sent once per start time (the
 * start it was sent for is kept in reminded_starts; a moved booking gets one for its new time). Then sent or
 * failed with the reason. A claim that never finished (a worker died mid-send) becomes failed after STUCK_MINUTES and is
 * not sent again. While the chatbot's sends are switched off nothing is claimed. A booking whose time already passed is
 * failed, not sent.
 *
 * Spec 447: a booking whose time already passed is skipped ("Time already passed"), not failed. The message is the
 * reminder text and the question asking the customer to confirm, with the quick replies Confirm / Reschedule / Cancel
 * (their payloads carry the booking ID, BookingReplies); once sent, the booking's reply_status is awaiting_reply.
 */
class Reminders
{
    public const BATCH = 200;
    public const STUCK_MINUTES = 30;

    public function __construct(private BookingMessenger $messenger, private BookingSettings $settings)
    {
    }

    /** @return array{sent: int, failed: int, skipped: bool} */
    public function run(string $co): array
    {
        $out = ['sent' => 0, 'failed' => 0, 'skipped' => false];
        $scoped = fn () => Company::scopeHost(Appointment::query(), 'host_scope', $co);
        // Amendment 424-2: the reminders follow the bookings, not the company's or the page's type now: a booking made as an
        // appointment (an Appointments page, also in an Orders company, or a page since switched back to Orders) is reminded
        // while it is booked. One read on the reminder index (reminder_status, reminder_at), this company's rows only; a
        // company with nothing to send or finish stops here.
        if (!$scoped()->whereIn('reminder_status', ['scheduled', 'sending'])->exists()) return $out;
        $scoped()->where('reminder_status', 'sending')->where('updated_at', '<', now()->subMinutes(self::STUCK_MINUTES)->format('Y-m-d H:i:s'))
            ->update(['reminder_status' => 'failed', 'reminder_error' => 'The send did not finish; not sent again (one reminder per booking).', 'updated_at' => now()]);
        if (!BotcakeOutbox::enabled()) {
            $out['skipped'] = true;

            return $out;
        }
        $due = $scoped()->where('reminder_status', 'scheduled')->where('reminder_at', '<=', now()->format('Y-m-d H:i:s'))->whereIn('status', Appointment::ACTIVE)
            ->orderBy('reminder_at')->orderBy('id')->limit(self::BATCH)->get();
        foreach ($due as $a) {
            // Spec 444: and its reminder time has still come (a booking moved since it was read waits for its new time).
            $claimed = Appointment::query()->whereKey($a->id)->where('reminder_status', 'scheduled')->whereIn('status', Appointment::ACTIVE)
                ->where('reminder_at', '<=', now()->format('Y-m-d H:i:s'))
                ->update(['reminder_status' => 'sending', 'updated_at' => now()]);
            if ($claimed !== 1) continue; // another run, a cancel or a reschedule got there first
            $a = $a->fresh();
            $r = $this->one($a);
            if ($r['status'] === 'sent') {
                $this->sent($a);
            } elseif ($r['status'] === 'skipped') { // spec 447: the booking time passed before the send: not sent, the reason kept
                Appointment::query()->whereKey($a->id)->where('reminder_status', 'sending')
                    ->update(['reminder_status' => 'skipped', 'reminder_error' => (string) $r['error'], 'updated_at' => now()]);

                continue;
            } else {
                Appointment::query()->whereKey($a->id)->where('reminder_status', 'sending')
                    ->update(['reminder_status' => 'failed', 'reminder_error' => mb_substr((string) $r['error'], 0, 250), 'updated_at' => now()]);
            }
            $out[$r['status'] === 'sent' ? 'sent' : 'failed']++;
        }
        if ($out['sent'] || $out['failed']) Log::info('bookings: reminders', ['company' => $co] + $out);

        return $out;
    }

    /**
     * Amendment 412-3 (b): mark the reminder sent and keep the start it was sent for (never reminded twice for that time).
     * A booking moved while its reminder was being sent keeps the reminder of its new time (the sent one named the time it
     * had when read): only a row whose start is still the one sent for is marked.
     */
    private function sent(Appointment $sent): void
    {
        \Illuminate\Support\Facades\DB::transaction(function () use ($sent) {
            $a = Appointment::query()->whereKey($sent->id)->lockForUpdate()->first();
            if ($a === null) return;
            $starts = $a->remindedStarts();
            if (!in_array($sent->startKey(), $starts, true)) $starts[] = $sent->startKey();
            $row = ['reminded_starts' => json_encode(array_slice($starts, -20)), 'updated_at' => now()];
            $marked = $a->startKey() === $sent->startKey() && in_array($a->reminder_status, ['sending', 'scheduled'], true);
            if ($marked) {
                $row += ['reminder_status' => 'sent', 'reminder_sent_at' => now(), 'reminder_error' => null];
            }
            Appointment::query()->whereKey($a->id)->update($row);
            // Spec 447: the reminder asked the customer to confirm: their reply is awaited (not the visit status).
            if ($marked) AppointmentField::query()->updateOrCreate(['appointment_id' => $a->id, 'key' => 'reply_status'], ['value' => 'awaiting_reply']);
        });
    }

    /** Spec 447: the values of a booking for its Messenger texts (the reminder, its question and the reply handler's answers). */
    public static function values(Appointment $a): array
    {
        $start = CarbonImmutable::parse($a->starts_at->format('Y-m-d H:i:s'), OpenTimes::TZ);
        $service = $a->service_id ? BookingService::find($a->service_id) : null;
        $staff = $a->staff_id ? BookingStaff::find($a->staff_id) : null;
        $contact = (string) (AppointmentField::query()->where('appointment_id', $a->id)->where('key', 'contact_name')->value('value') ?? '');

        return ['name' => (string) $a->customer_name, 'contact' => $contact !== '' ? $contact : (string) $a->customer_name,
            'service' => $service ? (string) $service->name : 'appointment', 'staff' => $staff ? $staff->label() : 'staff',
            'date' => $start->format('l, M j'), 'time' => OpenTimes::label($start)];
    }

    /** Spec 447: the reminder's quick replies; each payload carries the booking ID (BookingReplies checks it is the chat's own). */
    public static function quickReplies(int $id): array
    {
        return [['title' => 'Confirm', 'payload' => BookingReplies::payload($id, 'yes')], ['title' => 'Reschedule', 'payload' => BookingReplies::payload($id, 'resched')],
            ['title' => 'Cancel', 'payload' => BookingReplies::payload($id, 'cancel')]];
    }

    /** @return array{status: string, error: ?string} */
    private function one(Appointment $a): array
    {
        $start = CarbonImmutable::parse($a->starts_at->format('Y-m-d H:i:s'), OpenTimes::TZ);
        if ($start->lte(now())) return ['status' => 'skipped', 'error' => Bookings::PAST];
        if (!ctype_digit((string) $a->psid)) return ['status' => 'failed', 'error' => 'No Messenger customer.'];
        $pageId = (string) ($a->page_id ?? '');
        if (!ctype_digit($pageId)) return ['status' => 'failed', 'error' => 'The page has no Facebook page id.'];
        $cfg = $this->settings->of((string) $a->page_name);
        $values = self::values($a);
        // Spec 447: the reminder, then the question asking the customer to confirm (Taglish, po), with Confirm / Reschedule / Cancel.
        // Spec 449: a route that sends no buttons (Botcake) gets the default question naming the replies to type instead.
        $ask = $cfg['reminder_ask_text'];
        if ($ask === BookingSettings::REPLY_TEXTS['reminder_ask_text'] && !Gateways::buttonsOn(Gateways::sendRoute((string) $a->page_name))) $ask = BookingSettings::ASK_NO_BUTTONS;
        $text = trim(BookingSettings::fill($cfg['reminder_text'], $values)) . "\n\n" . trim(BookingSettings::fill($ask, $values));
        try {
            $r = $this->messenger->message((string) $a->page_name, $pageId, (string) $a->psid, $text, self::quickReplies((int) $a->id), MessagingProvider::UPDATE);
        } catch (\Throwable $e) {
            return ['status' => 'failed', 'error' => 'The send failed (' . class_basename($e) . ').'];
        }

        return $r['status'] === 'sent' ? $r : ['status' => 'failed', 'error' => $r['error'] ?: 'The send was ' . $r['status'] . '.'];
    }
}
