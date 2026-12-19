<?php

namespace Tests\Feature\Bookings448;

use App\Services\Bookings\BookingView;

require_once __DIR__ . '/Bot448TestCase.php';

/**
 * Specs 448 + 449 together: the 449 fixes hold through the bot's API (448). A block card has the block service object
 * in every answer (block, schedule, list, attention); Raw data hides the system field keys by default and shows them on
 * system=1, the same as the site's /bookings/raw screen; the card versions are the per-card ones.
 */
class Bot449Merge448Test extends Bot448TestCase
{
    public function test_a_block_card_has_the_block_service_object_through_the_api(): void
    {
        $made = $this->bot('POST', '/blocks', $this->ceo, ['page' => self::PAGE, 'date' => self::DAY, 'staff' => $this->reyes->id, 'start' => '15:00', 'end' => '16:00', 'reason' => 'Seminar'])
            ->assertCreated()->json('booking');
        $this->assertSame(BookingView::BLOCK_SERVICE, $made['service']);
        $this->assertSame(['block', 'blocked'], [$made['kind'], $made['status']]);

        $day = $this->sameRead('/bookings/data/schedule', '/schedule', ['page' => self::PAGE, 'date' => self::DAY])->assertOk()->json('cards');
        $this->assertSame(BookingView::BLOCK_SERVICE, collect($day)->firstWhere('id', $made['id'])['service']);

        $list = $this->sameRead('/bookings/data/list', '/list', ['page' => self::PAGE, 'source' => 'block'])->assertOk()->json();
        $cards = $list['cards'] ?? $list['rows'] ?? [];
        $this->assertNotEmpty($cards);
        foreach ($cards as $c) $this->assertNotNull($c['service'], 'no null service in the list');

        $this->sameRead('/bookings/data/attention', '/attention', ['page' => self::PAGE])->assertOk();
    }

    public function test_raw_data_through_the_api_hides_the_system_fields_unless_asked(): void
    {
        $a = $this->book(['date' => self::DAY, 'time' => '10:00 AM', 'staff' => 'Sofia Reyes', 'contact_name' => 'Isabel Mendoza']);
        $this->field($a->id, 'reply_status', 'awaiting_reply');
        $this->field($a->id, 'request_key', 'k-123');

        $q = http_build_query(['page' => self::PAGE], '', '&', PHP_QUERY_RFC3986);
        $web = self::viewData($this->actingAs($this->ceo)->get('/bookings/raw?' . $q)->assertOk());
        $api = $this->bot('GET', '/raw?' . $q, $this->ceo)->assertOk()->json();
        $this->assertSame($web, $api);
        $this->assertFalse($api['data']['system']);
        foreach (['contact_name', 'request_key', 'reply_status'] as $k) {
            $this->assertArrayNotHasKey('f:' . $k, $api['data']['columns'], $k . ' is hidden');
            $this->assertArrayNotHasKey('f:' . $k, $api['data']['rows'][0]['values']);
        }
        $q = http_build_query(['page' => self::PAGE, 'q' => 'awaiting_reply'], '', '&', PHP_QUERY_RFC3986);
        $this->assertSame(0, $this->bot('GET', '/raw?' . $q, $this->ceo)->assertOk()->json('data.shown'), 'a system value is not found by search');

        $q = http_build_query(['page' => self::PAGE, 'system' => '1'], '', '&', PHP_QUERY_RFC3986);
        $web = self::viewData($this->actingAs($this->ceo)->get('/bookings/raw?' . $q)->assertOk());
        $api = $this->bot('GET', '/raw?' . $q, $this->ceo)->assertOk()->json();
        $this->assertSame($web, $api);
        $this->assertTrue($api['data']['system']);
        $this->assertArrayHasKey('f:reply_status', $api['data']['columns']);
    }

    public function test_the_api_cards_carry_the_per_card_version(): void
    {
        $a = $this->book(['date' => self::DAY, 'time' => '10:00 AM', 'staff' => 'Sofia Reyes']);
        $this->change($a->id, ['action' => 'confirm', 'version' => $this->version($a->id)])->assertOk();
        $day = $this->sameRead('/bookings/data/schedule', '/schedule', ['page' => self::PAGE, 'date' => self::DAY])->assertOk()->json('cards');
        $this->assertSame($this->version($a->id), collect($day)->firstWhere('id', $a->id)['version']);
    }
}
