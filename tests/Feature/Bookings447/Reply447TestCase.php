<?php

namespace Tests\Feature\Bookings447;

use App\Models\Appointment;
use App\Models\AppointmentField;
use App\Models\BotcakeChat;
use App\Services\Bookings\BookingReplies;
use App\Support\Company;
use Illuminate\Support\Facades\Artisan;
use Tests\Feature\Bookings444\Desk444TestCase;

require_once __DIR__ . '/../Bookings444/Desk444TestCase.php';

/**
 * Spec 447 tests: the 444 desk base (now Tuesday 2026-12-15 10:00 Manila; Luna Dental, a Likha page with Facebook id
 * 5001, Cleaning 45 min and Filling 30 min, Dr. Sofia Reyes and Dr. Carlo Lim Mon-Fri 9:00-12:00 and 13:00-17:00; a fake
 * Messenger that records every send) plus the customers' chats (botcake_chats) and the reminder reply handler.
 * The pending hold of 444 is off here (these pending bookings wait days for their reminder); it is tested in 444.
 */
abstract class Reply447TestCase extends Desk444TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => [
            'database/migrations/2026_10_20_100000_create_botcake_chats_table.php',
            'database/migrations/2026_10_24_100000_add_inbox_indexes.php',
            'database/migrations/2026_10_24_100100_create_chatbot_events_and_reply_user.php',
            'database/migrations/2026_10_25_100000_create_chatbot_waits_table.php',
        ]]);
        $this->settings(['pending_hold_hours' => 0]);
    }

    protected function at(string $when): void
    {
        $this->travelTo(\Carbon\Carbon::parse($when, 'Asia/Manila'));
    }

    protected function remind(): void
    {
        $this->assertSame(0, Artisan::call('bookings:remind'), Artisan::output());
    }

    /** A Messenger booking of the chat person $psid (contact $contact) for patient $name. */
    protected function messenger(string $date, string $time, string $psid = '7001', string $name = 'Isabel Mendoza', ?string $contact = null, string $staff = 'Sofia Reyes', string $service = 'Cleaning'): Appointment
    {
        return $this->book(['date' => $date, 'time' => $time, 'psid' => $psid, 'customer_name' => $name, 'contact_name' => $contact ?? $name, 'staff' => $staff, 'service' => $service]);
    }

    /** A chat of the customer on Luna Dental: typed text, or a tap (gateway quick reply) with $payload. */
    protected function chat(string $text, ?string $payload = null, string $psid = '7001', string $pageId = '5001', string $page = self::PAGE): BotcakeChat
    {
        return BotcakeChat::create(['page_id' => $pageId, 'page_name' => $page, 'psid' => $psid, 'name' => 'Customer ' . $psid, 'message' => $text,
            'message_id' => 'm_' . uniqid('', true), 'received_at' => now(),
            'payload' => $payload !== null ? ['source' => 'gateway', 'quick_reply' => $payload] : ['source' => 'gateway']]);
    }

    /** The reply handler on one chat (as ChatbotRunner calls it): true = handled here, the flow does not run it. */
    protected function reply(BotcakeChat $c, string $co = 'likha'): bool
    {
        return Company::as($co, fn () => app(BookingReplies::class)->handle($c, $co));
    }

    protected function say(string $text, string $psid = '7001'): bool
    {
        return $this->reply($this->chat($text, null, $psid));
    }

    protected function tap(string $payload, string $psid = '7001', string $title = 'Tap'): bool
    {
        return $this->reply($this->chat($title, $payload, $psid));
    }

    protected function field(int $id, string $key): ?string
    {
        return AppointmentField::query()->where('appointment_id', $id)->where('key', $key)->value('value');
    }

    /** @return list<string> the payloads of the quick replies of send $i */
    protected function payloads(int $i): array
    {
        return array_column($this->quick[$i] ?? [], 'payload');
    }

    protected function last(): array
    {
        $this->assertNotEmpty($this->sent, 'a message was sent');

        return end($this->sent);
    }

    protected function lastQuick(): array
    {
        return $this->quick[array_key_last($this->sent)] ?? [];
    }
}
