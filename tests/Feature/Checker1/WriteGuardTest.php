<?php

namespace Tests\Feature\Checker1;

use Illuminate\Support\Facades\DB;

/** Spec 394 S-394.1: the write guard. */
class WriteGuardTest extends Checker1GatewayTestCase
{
    private int $id;

    protected function setUp(): void
    {
        parent::setUp();
        $this->id = $this->order(self::L, ['updated_at' => '2026-12-10 08:00:00']);
    }

    private function edit(array $o = [], string $value = 'TALISAY'): \Illuminate\Testing\TestResponse
    {
        return $this->write($o['action'] ?? 'checker1-update-field', ['id' => $this->id, 'field' => 'CITY', 'value' => $value, 'updated_at' => '2026-12-10 08:00:00'],
            $o['as'] ?? $this->userOf('likha', 'Data Encoder'), $o);
    }

    public function test_S_394_1_a_good_signature_runs_the_action_as_the_site_user(): void
    {
        $user = $this->userOf('likha', 'Data Encoder');

        $r = $this->edit(['as' => $user]);

        $r->assertOk();
        $this->assertSame(['v', 'action', 'done_at', 'data'], array_keys($r->json()));
        $this->assertSame(['id' => $this->id, 'changed' => true, 'updated_at' => '2026-12-11 09:00:00'], $r->json('data'));
        $this->assertSame('TALISAY', $this->row($this->id)->CITY);
        $this->assertSame('2026-12-11 09:00:00|' . $user->name . '|CITY|CEBU CITY|TALISAY', $this->row($this->id)->{'HISTORICAL LOGS'});
        $this->assertSame([['checker.edit', 'checker_1', (string) $this->id, $user->id]], $this->events());
        $this->assertFalse(auth()->check(), 'the site user is not left signed in');
    }

    /** @return array<string, array{0: array, 1: int, 2: string}> */
    public static function refusals(): array
    {
        return [
            'another key' => [['key' => 'not-the-key'], 401, 'refused'],
            'expired' => [['ts' => '__old__'], 401, 'refused'],
            'body changed after signing' => [['signed_body' => '{"id":1}'], 401, 'refused'],
            'another path signed' => [['path' => '/api/gateway/site/writes/checker1-validate'], 401, 'refused'],
            'bad signature form' => [['signature' => 'v1=zz'], 401, 'refused'],
            'short idempotency key' => [['idem' => 'short'], 401, 'refused'],
            'GET' => [['method' => 'GET'], 405, 'method'],
            'unknown action' => [['action' => 'checker1-delete-all'], 404, 'unknown_action'],
            'unknown person' => [['actor' => '999999'], 403, 'actor'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('refusals')]
    public function test_S_394_1_bad_writes_are_refused_and_write_nothing(array $o, int $status, string $code): void
    {
        if (($o['ts'] ?? null) === '__old__') $o['ts'] = now()->getTimestamp() - 61;
        $before = $this->written($this->id);

        $this->assertWriteError($this->edit($o), $status, $code);

        $this->assertSame($before, $this->written($this->id));
        $this->assertSame([], $this->events());
    }

    public function test_S_394_1_a_replayed_nonce_and_the_switch_off_are_refused(): void
    {
        $user = $this->userOf('likha', 'Data Encoder');
        $this->edit(['as' => $user, 'nonce' => str_repeat('a', 32)])->assertOk();
        $this->assertWriteError($this->edit(['as' => $user, 'nonce' => str_repeat('a', 32)], 'MANDAUE'), 401, 'refused');

        $this->writes(false);
        $this->assertWriteError($this->edit(['as' => $user], 'MANDAUE'), 404, 'not_enabled');
        $this->writes(true);
        config(['site_writes.key' => '']);
        $this->assertWriteError($this->edit(['as' => $user], 'MANDAUE'), 404, 'not_enabled');

        $this->assertSame('TALISAY', $this->row($this->id)->CITY);
    }

    public function test_S_394_1_the_same_idempotency_key_twice_is_one_effect_and_the_same_answer(): void
    {
        $user = $this->userOf('likha', 'Data Encoder');
        $first = $this->edit(['as' => $user, 'idem' => 'same-key-0000000001']);
        $this->travel(5)->seconds();
        $again = $this->edit(['as' => $user, 'idem' => 'same-key-0000000001']);

        $first->assertOk();
        $again->assertOk();
        $this->assertSame($first->getContent(), $again->getContent());
        $this->assertSame('true', $again->headers->get('Idempotent-Replayed'));
        $this->assertCount(1, $this->events());
        $this->assertSame(1, substr_count((string) $this->row($this->id)->{'HISTORICAL LOGS'}, '|CITY|'));

        // The same key with another body is refused, and changes nothing.
        $this->assertWriteError($this->edit(['as' => $user, 'idem' => 'same-key-0000000001'], 'MANDAUE'), 422, 'idempotency_mismatch');
        $this->assertSame('TALISAY', $this->row($this->id)->CITY);
    }

    public function test_S_394_1_writes_are_limited_per_site_user(): void
    {
        config(['site_writes.per_user_per_minute' => 2]);
        $user = $this->userOf('likha', 'Data Encoder');
        $validate = fn () => $this->write('checker1-validate', ['ids' => [$this->id]], $user);

        $validate()->assertOk();
        $validate()->assertOk();
        $this->assertWriteError($validate(), 429, 'slow_down');
    }
}
