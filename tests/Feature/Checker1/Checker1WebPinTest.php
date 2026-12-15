<?php

namespace Tests\Feature\Checker1;

use Illuminate\Support\Facades\DB;

/**
 * Spec 394 pin: the web Checker 1 page and its three actions answer and write exactly as before the code moved into
 * Checker1Grid and Checker1Edits (written before the move, unchanged after it).
 */
class Checker1WebPinTest extends Checker1TestCase
{
    public function test_the_page_lists_counts_and_pages_as_before(): void
    {
        $ids = $this->madeUpDay();
        $user = $this->userOf('likha');

        $res = $this->actingAs($user)->get('/encoder/checker_1');
        $res->assertOk();
        $this->assertSame('2026-12-10', $res->viewData('date'));
        $this->assertSame([$ids['incomplete'], $ids['blank'], $ids['odz'], $ids['cannot'], $ids['proceed']], collect($res->viewData('records')->items())->pluck('id')->all());
        $this->assertSame(['TOTAL' => 5, 'PROCEED' => 1, 'CANNOT PROCEED' => 1, 'ODZ' => 1, 'BLANK' => 2, 'INCOMPLETE' => 1], $res->viewData('statusCounts'));
        $this->assertSame([self::L, 'Shop M'], $res->viewData('pages')->all());
        $this->assertTrue($res->viewData('paginateOnlyWhenAll'));

        $res = $this->actingAs($user)->get('/encoder/checker_1?date=2026-12-10&PAGE=' . urlencode(self::L) . '&status_filter=BLANK');
        $this->assertSame([$ids['incomplete']], $res->viewData('records')->pluck('id')->all());
        $this->assertSame(3, $res->viewData('statusCounts')['TOTAL']);
        $this->assertFalse($res->viewData('paginateOnlyWhenAll'));

        $byChecker = fn (string $c) => collect($this->actingAs($user)->get('/encoder/checker_1?checker=' . $c)->viewData('records')->items())->pluck('id')->sort()->values()->all();
        $this->assertSame([$ids['proceed']], $byChecker('__CHECK__'));
        $this->assertSame([$ids['cannot']], $byChecker('__TO_FIX__'));
        $this->assertSame([$ids['odz'], $ids['blank'], $ids['incomplete']], $byChecker('__BLANK__'));
        $this->assertSame([$ids['incomplete']], collect($this->actingAs($user)->get('/encoder/checker_1?status_filter=INCOMPLETE')->viewData('records')->items())->pluck('id')->all());
    }

    public function test_update_field_writes_the_value_the_log_and_the_flags_as_before(): void
    {
        $id = $this->order(self::L, ['validate_1' => 1, 'validate_2' => 1, 'item_checker' => 1]);
        $user = $this->userOf('likha', 'Data Encoder');

        $this->actingAs($user)->postJson('/encoder/checker_1/update-field', ['id' => $id, 'field' => 'CITY', 'value' => "Mandaue\nCity|X"])
            ->assertExactJson(['status' => 'success', 'changed' => true]);
        $this->actingAs($user)->postJson('/encoder/checker_1/update-field', ['id' => $id, 'field' => 'STATUS', 'value' => 'ODZ'])
            ->assertExactJson(['status' => 'success', 'changed' => true]);
        $this->actingAs($user)->postJson('/encoder/checker_1/update-field', ['id' => $id, 'field' => 'STATUS', 'value' => 'ODZ'])
            ->assertExactJson(['status' => 'success', 'changed' => false]);

        $row = DB::table('macro_output')->where('id', $id)->first();
        $this->assertSame("Mandaue\nCity|X", $row->CITY);
        $this->assertSame('ODZ', $row->STATUS);
        $this->assertSame('2026-12-11 09:00:00|' . $user->name . '|CITY|CEBU CITY|Mandaue City/X', $row->{'HISTORICAL LOGS'});
        $this->assertSame('2026-12-11 09:00:00|' . $user->name . '|ODZ', $row->status_logs);
        $this->assertSame([0, 0, 0, 1], [(int) $row->validate_1, (int) $row->validate_2, (int) $row->item_checker, (int) $row->edited_city]);
        $this->assertSame([['checker.edit', 'checker_1', (string) $id, $user->id], ['checker.status', 'checker_1', (string) $id, $user->id]], $this->events());
    }

    public function test_bulk_update_writes_the_fields_and_events_as_before(): void
    {
        $a = $this->order(self::L);
        $b = $this->order(self::L);
        $user = $this->userOf('likha');

        $this->actingAs($user)->post('/encoder/checker_1/update', ['records' => [
            $a => ['STATUS' => 'ODZ', 'CITY' => 'TALISAY'],
            $b => ['STATUS' => 'PROCEED'],
        ]])->assertRedirect();

        $this->assertSame(['ODZ', 'TALISAY', null], [$this->row($a)->STATUS, $this->row($a)->CITY, $this->row($a)->{'HISTORICAL LOGS'}]);
        $this->assertSame([['checker.status', 'checker_1', (string) $a, $user->id]], $this->events());
    }

    public function test_validate_answers_and_flags_as_before(): void
    {
        $good = $this->order(self::L, ['PROVINCE' => 'NOWHERE', 'PHONE NUMBER' => '9171111111']);
        $bad = $this->order(self::L, ['FULL NAME' => '', 'PHONE NUMBER' => '123', 'ADDRESS' => '', 'validate_2' => 1]);
        $user = $this->userOf('likha');

        $json = $this->actingAs($user)->postJson('/macro_output/validate', ['ids' => [$good, $bad]])->assertOk()->json();

        $this->assertSame([
            ['id' => $good, 'invalid_fields' => ['PROVINCE' => true], 'validate_2' => 0, 'phone_whitelisted' => false, 'fbname_blacklisted' => false, 'keyword_blacklisted' => false, 'matched_keyword' => null],
            ['id' => $bad, 'invalid_fields' => ['FULL NAME' => true, 'CITY' => true, 'PHONE NUMBER' => true, 'ADDRESS' => true], 'validate_2' => 0, 'phone_whitelisted' => false, 'fbname_blacklisted' => false, 'keyword_blacklisted' => false, 'matched_keyword' => null],
        ], $json);
        $this->assertSame([0, 0], [(int) $this->row($good)->validate_2, (int) $this->row($bad)->validate_2]);
        $this->assertSame([['checker.validate', 'checker_1', (string) $good, $user->id], ['checker.validate', 'checker_1', (string) $bad, $user->id]], $this->events());
    }
}
