<?php

namespace App\Services\Bookings;

use App\Models\Appointment;
use App\Models\BookingService;
use App\Models\BookingStaff;
use App\Services\Chatbot\BotcakeOutbox;
use App\Support\BusinessType;
use App\Support\Company;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;

/**
 * Spec 412: the Messenger reminders of a company's bookings (bookings:remind, every 5 minutes). A booking whose reminder
 * is scheduled, whose reminder time has come and that is still pending or confirmed is claimed with one conditional
 * UPDATE (scheduled -> sending): only one run ever gets it, so a reminder is sent once per booking, ever. Then sent or
 * failed with the reason. A claim that never finished (a worker died mid-send) becomes failed after STUCK_MINUTES and is
 * not sent again. While the chatbot's sends are switched off nothing is claimed. A booking whose time already passed is
 * failed, not sent.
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
        if (!BusinessType::appointments($co)) return $out;
        $scoped = fn () => Company::scopeHost(Appointment::query(), 'host_scope', $co);
        $scoped()->where('reminder_status', 'sending')->where('updated_at', '<', now()->subMinutes(self::STUCK_MINUTES)->format('Y-m-d H:i:s'))
            ->update(['reminder_status' => 'failed', 'reminder_error' => 'The send did not finish; not sent again (one reminder per booking).', 'updated_at' => now()]);
        if (!BotcakeOutbox::enabled()) {
            $out['skipped'] = true;

            return $out;
        }
        $due = $scoped()->where('reminder_status', 'scheduled')->where('reminder_at', '<=', now()->format('Y-m-d H:i:s'))->whereIn('status', Appointment::ACTIVE)
            ->orderBy('reminder_at')->orderBy('id')->limit(self::BATCH)->get();
        foreach ($due as $a) {
            $claimed = Appointment::query()->whereKey($a->id)->where('reminder_status', 'scheduled')->whereIn('status', Appointment::ACTIVE)
                ->update(['reminder_status' => 'sending', 'updated_at' => now()]);
            if ($claimed !== 1) continue; // another run, a cancel or a reschedule got there first
            $r = $this->one($a->fresh());
            Appointment::query()->whereKey($a->id)->where('reminder_status', 'sending')->update($r['status'] === 'sent'
                ? ['reminder_status' => 'sent', 'reminder_sent_at' => now(), 'reminder_error' => null, 'updated_at' => now()]
                : ['reminder_status' => 'failed', 'reminder_error' => mb_substr((string) $r['error'], 0, 250), 'updated_at' => now()]);
            $out[$r['status'] === 'sent' ? 'sent' : 'failed']++;
        }
        if ($out['sent'] || $out['failed']) Log::info('bookings: reminders', ['company' => $co] + $out);

        return $out;
    }

    /** @return array{status: string, error: ?string} */
    private function one(Appointment $a): array
    {
        $start = CarbonImmutable::parse($a->starts_at->format('Y-m-d H:i:s'), OpenTimes::TZ);
        if ($start->lte(now())) return ['status' => 'failed', 'error' => 'The booking time passed before the reminder was sent.'];
        if (!ctype_digit((string) $a->psid)) return ['status' => 'failed', 'error' => 'No Messenger customer.'];
        $pageId = (string) ($a->page_id ?? '');
        if (!ctype_digit($pageId)) return ['status' => 'failed', 'error' => 'The page has no Facebook page id.'];
        $service = BookingService::find($a->service_id);
        $staff = $a->staff_id ? BookingStaff::find($a->staff_id) : null;
        $text = BookingSettings::fill($this->settings->of((string) $a->page_name)['reminder_text'], [
            'name' => (string) $a->customer_name, 'service' => $service ? (string) $service->name : 'appointment', 'staff' => $staff ? $staff->label() : 'us',
            'date' => $start->format('l, M j'), 'time' => OpenTimes::label($start),
        ]);
        try {
            $r = $this->messenger->send((string) $a->page_name, $pageId, (string) $a->psid, $text);
        } catch (\Throwable $e) {
            return ['status' => 'failed', 'error' => 'The send failed (' . class_basename($e) . ').'];
        }

        return $r['status'] === 'sent' ? $r : ['status' => 'failed', 'error' => $r['error'] ?: 'The send was ' . $r['status'] . '.'];
    }
}
