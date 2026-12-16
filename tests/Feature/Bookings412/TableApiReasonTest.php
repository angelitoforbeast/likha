<?php

namespace Tests\Feature\Bookings412;

use App\Services\Chatbot\TableApi;
use Tests\TestCase;

/**
 * Spec 412: a table step's failed note carries the short reason of a 4xx JSON answer ("The API answered HTTP 409: That
 * time was just taken."), one line, at most 120 characters; nothing for other answers.
 */
class TableApiReasonTest extends TestCase
{
    public function test_the_reason_of_a_refusal(): void
    {
        $this->assertSame(': That time was just taken.', TableApi::reason(409, '{"error":"taken","reason":"That time was just taken."}'));
        $this->assertSame(': a b', TableApi::reason(422, '{"reason":"a\nb"}'));
        $this->assertSame(120, mb_strlen(substr(TableApi::reason(422, json_encode(['reason' => str_repeat('x', 300)])), 2)));
        $this->assertSame('', TableApi::reason(500, '{"reason":"down"}'), 'a server error stays as before');
        $this->assertSame('', TableApi::reason(404, 'Not found'));
        $this->assertSame('', TableApi::reason(409, '{"reason":5}'));
        $this->assertSame('', TableApi::reason(409, '{"error":"taken"}'));
    }
}
