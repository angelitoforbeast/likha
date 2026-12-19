<?php

namespace Tests\Feature\Bookings446;

use App\Models\Appointment;
use App\Models\AppointmentField;
use App\Models\User;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Bookings444\Desk444TestCase;

require_once __DIR__ . '/../Bookings444/Desk444TestCase.php';

/**
 * Spec 446 tests: the 444 desk base (now Tuesday 2026-12-15 10:00 Manila; Luna Dental with Cleaning 45 min, Filling 30
 * min asking a required "Preferred branch", Dr. Sofia Reyes and Dr. Carlo Lim, Mon-Fri 9:00-12:00 and 13:00-17:00) plus
 * the views' JSON reads and the page.
 */
abstract class Views446TestCase extends Desk444TestCase
{
    protected function read(string $name, array $q = [], ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->ceo)->getJson('/bookings/data/' . $name . '?' . http_build_query($q + ['page' => self::PAGE]));
    }

    protected function screen(string $query = '', ?User $as = null): string
    {
        return $this->actingAs($as ?? $this->ceo)->get('/bookings?page=Luna%20Dental' . $query)->assertOk()->getContent();
    }

    /** A field row as another writer (spec 447's reply_status) leaves it. */
    protected function field(int $id, string $key, string $value): void
    {
        AppointmentField::create(['appointment_id' => $id, 'key' => $key, 'value' => $value]);
    }

    protected function set(int $id, array $columns): void
    {
        Appointment::whereKey($id)->update($columns);
    }

    /** The ids of a list of cards. @return list<int> */
    protected static function ids(array $cards): array
    {
        return array_map('intval', array_column($cards, 'id'));
    }
}
