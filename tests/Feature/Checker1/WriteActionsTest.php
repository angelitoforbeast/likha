<?php

namespace Tests\Feature\Checker1;

use Illuminate\Support\Facades\DB;

/**
 * Spec 394 S-394.2: the three Checker 1 actions through the gateway give the web page's row changes and audit for the
 * same input (twin rows, one changed by the web page and one by the gateway, as the same person), and are refused for
 * a role the menu hides Checker 1 from, another company's rows, a column the role doesn't see and a stale row.
 */
class WriteActionsTest extends Checker1GatewayTestCase
{
    /** The written columns of $id with the other row's id in its logs replaced (none: the logs hold no id). */
    private function twin(): array
    {
        $over = ['updated_at' => '2026-12-10 08:00:00', 'validate_1' => 1, 'validate_2' => 1, 'item_checker' => 1];

        return [$this->order(self::L, $over), $this->order(self::L, $over)];
    }

    /** [kind, source, user] of the events of row $id. */
    private function eventsOf(int $id): array
    {
        return array_values(array_map(fn ($e) => [$e[0], $e[1], $e[3]], array_filter($this->events(), fn ($e) => $e[2] === (string) $id)));
    }

    public function test_S_394_2_update_field_changes_the_row_and_audit_as_the_web_page(): void
    {
        $user = $this->userOf('likha', 'Marketing - OIC');
        foreach ([['CITY', 'Mandaue|City'], ['STATUS', 'CANNOT PROCEED'], ['COD', '1,099'], ['FULL NAME', ''], ['STATUS', '']] as [$field, $value]) {
            [$web, $gw] = $this->twin();
            $this->actingAs($user)->postJson('/encoder/checker_1/update-field', ['id' => $web, 'field' => $field, 'value' => $value])->assertOk();
            auth()->forgetGuards();
            $this->write('checker1-update-field', ['id' => $gw, 'field' => $field, 'value' => $value, 'updated_at' => '2026-12-10 08:00:00'], $user)->assertOk();

            $this->assertSame($this->written($web), $this->written($gw), "{$field} = {$value}");
            $this->assertSame($this->eventsOf($web), $this->eventsOf($gw));
            $this->assertNotSame('2026-12-10 08:00:00', $this->token($gw));
        }
    }

    public function test_S_394_2_bulk_update_changes_the_rows_and_audit_as_the_web_page(): void
    {
        $user = $this->userOf('likha');
        [$webA, $gwA] = $this->twin();
        [$webB, $gwB] = $this->twin();
        $fieldsA = ['STATUS' => 'ODZ', 'CITY' => 'TALISAY'];
        $fieldsB = ['STATUS' => 'PROCEED', 'ADDRESS' => ''];

        $this->actingAs($user)->post('/encoder/checker_1/update', ['records' => [$webA => $fieldsA, $webB => $fieldsB]])->assertRedirect();
        auth()->forgetGuards();
        $r = $this->write('checker1-bulk-update', ['records' => [
            ['id' => $gwA, 'updated_at' => '2026-12-10 08:00:00', 'fields' => $fieldsA],
            ['id' => $gwB, 'updated_at' => '2026-12-10 08:00:00', 'fields' => $fieldsB],
        ]], $user);

        $r->assertOk();
        $this->assertSame($this->written($webA), $this->written($gwA));
        $this->assertSame($this->written($webB), $this->written($gwB));
        $this->assertNull($this->row($gwB)->ADDRESS, 'an empty field is NULL, as the web form sends it');
        $this->assertSame($this->eventsOf($webA), $this->eventsOf($gwA));
        $this->assertSame($this->eventsOf($webB), $this->eventsOf($gwB));
        $this->assertSame(['2026-12-11 09:00:00', '2026-12-11 09:00:00'], [$this->token($gwA), $this->token($gwB)]);
        $this->assertSame([(string) $gwA => '2026-12-11 09:00:00', (string) $gwB => '2026-12-11 09:00:00'], $r->json('data.updated_at'));
    }

    public function test_S_394_2_validate_answers_and_flags_as_the_web_page(): void
    {
        $user = $this->userOf('likha');
        $good = $this->order(self::L, ['PHONE NUMBER' => '9172222222']);
        $bad = $this->order(self::L, ['FULL NAME' => '123', 'PHONE NUMBER' => '1']);

        $web = $this->actingAs($user)->postJson('/macro_output/validate', ['ids' => [$good, $bad]])->json();
        DB::table('macro_output')->update(['validate_2' => 7]);
        DB::table('staff_events')->delete();
        auth()->forgetGuards();
        $gw = $this->write('checker1-validate', ['ids' => [$good, $bad]], $user);

        $gw->assertOk();
        $this->assertSame($web, $gw->json('data.results'));
        $this->assertSame([0, 0], [(int) $this->row($good)->validate_2, (int) $this->row($bad)->validate_2]);
        $this->assertSame([['checker.validate', 'checker_1', (string) $good, $user->id], ['checker.validate', 'checker_1', (string) $bad, $user->id]], $this->events());
    }

    public function test_S_394_2_a_role_the_menu_hides_checker_1_from_is_refused(): void
    {
        $id = $this->order(self::L, ['updated_at' => '2026-12-10 08:00:00']);
        $before = $this->written($id);
        $hidden = $this->userOf('likha', 'Accounting');

        $this->assertWriteError($this->write('checker1-update-field', ['id' => $id, 'field' => 'CITY', 'value' => 'X', 'updated_at' => '2026-12-10 08:00:00'], $hidden), 403, 'actor');
        $this->assertWriteError($this->write('checker1-validate', ['ids' => [$id]], $hidden), 403, 'actor');
        // A Data Encoder sees Checker 1 but not ITEM NAME / COD.
        $this->assertWriteError($this->write('checker1-update-field', ['id' => $id, 'field' => 'COD', 'value' => '1', 'updated_at' => '2026-12-10 08:00:00'],
            $this->userOf('likha', 'Data Encoder')), 403, 'actor');
        $this->assertWriteError($this->write('checker1-update-field', ['id' => $id, 'field' => 'PAGE', 'value' => 'Shop X', 'updated_at' => '2026-12-10 08:00:00'],
            $this->userOf('likha')), 422, 'invalid');

        $this->assertSame($before, $this->written($id));
        $this->assertSame([], $this->events());
    }

    public function test_S_394_2_another_companys_rows_are_refused(): void
    {
        $this->twoCompanies();
        $mine = $this->order(self::L, ['updated_at' => '2026-12-10 08:00:00']);
        $theirs = $this->order(self::I, ['updated_at' => '2026-12-10 08:00:00']);
        $before = [$this->written($mine), $this->written($theirs)];
        $user = $this->userOf('likha');

        $this->assertWriteError($this->write('checker1-update-field', ['id' => $theirs, 'field' => 'CITY', 'value' => 'X', 'updated_at' => '2026-12-10 08:00:00'], $user), 404, 'not_found');
        $this->assertWriteError($this->write('checker1-bulk-update', ['records' => [
            ['id' => $mine, 'updated_at' => '2026-12-10 08:00:00', 'fields' => ['CITY' => 'X']],
            ['id' => $theirs, 'updated_at' => '2026-12-10 08:00:00', 'fields' => ['CITY' => 'X']],
        ]], $user), 404, 'not_found');
        $this->assertWriteError($this->write('checker1-validate', ['ids' => [$mine, $theirs]], $user), 404, 'not_found');

        $this->assertSame($before, [$this->written($mine), $this->written($theirs)]);
        $this->assertSame([], $this->events());
    }

    public function test_S_394_2_a_stale_row_is_refused_with_the_message(): void
    {
        $user = $this->userOf('likha');
        $a = $this->order(self::L, ['updated_at' => '2026-12-10 08:00:00']);
        $b = $this->order(self::L, ['updated_at' => '2026-12-10 08:00:00']);
        // Someone else saved row b after this screen read it.
        DB::table('macro_output')->where('id', $b)->update(['CITY' => 'OTHER', 'updated_at' => '2026-12-10 08:30:00']);
        $before = [$this->written($a), $this->written($b)];

        $r = $this->write('checker1-update-field', ['id' => $b, 'field' => 'CITY', 'value' => 'MINE', 'updated_at' => '2026-12-10 08:00:00'], $user);
        $this->assertWriteError($r, 409, 'conflict');
        $this->assertSame('This row was changed by someone else — reload.', $r->json('message'));
        $this->assertSame([$b], $r->json('ids'));

        $r = $this->write('checker1-bulk-update', ['records' => [
            ['id' => $a, 'updated_at' => '2026-12-10 08:00:00', 'fields' => ['STATUS' => 'ODZ']],
            ['id' => $b, 'updated_at' => '2026-12-10 08:00:00', 'fields' => ['STATUS' => 'ODZ']],
        ]], $user);
        $this->assertWriteError($r, 409, 'conflict');
        $this->assertSame([$b], $r->json('ids'));

        $this->assertSame($before, [$this->written($a), $this->written($b)], 'nothing written, not even the row that was current');
        $this->assertSame([], $this->events());
    }

    public function test_S_394_2_a_row_saved_without_updated_at_takes_null_as_its_token(): void
    {
        $user = $this->userOf('likha');
        $id = $this->order(self::L);
        $this->assertNull($this->token($id));

        $this->write('checker1-update-field', ['id' => $id, 'field' => 'CITY', 'value' => 'X', 'updated_at' => null], $user)->assertOk();
        $this->assertSame('2026-12-11 09:00:00', $this->token($id));
        $this->assertWriteError($this->write('checker1-update-field', ['id' => $id, 'field' => 'CITY', 'value' => 'Y', 'updated_at' => null], $user), 409, 'conflict');
    }

    public function test_S_394_2_validate_hands_back_the_new_row_tokens_so_the_next_edit_is_not_stale(): void
    {
        $user = $this->userOf('likha');
        $id = $this->order(self::L, ['updated_at' => '2026-12-10 08:00:00']);

        $r = $this->write('checker1-validate', ['ids' => [$id]], $user);

        $r->assertOk();
        $this->assertSame([(string) $id => $this->token($id)], $r->json('data.updated_at'));
        $this->assertNotSame('2026-12-10 08:00:00', $this->token($id), 'validate_2 moved updated_at');
        $this->write('checker1-update-field', ['id' => $id, 'field' => 'CITY', 'value' => 'X', 'updated_at' => $r->json('data.updated_at.' . $id)], $user)->assertOk();
    }

    public function test_S_394_2_a_busy_row_writes_nothing_and_the_same_key_may_be_sent_again(): void
    {
        $user = $this->userOf('likha');
        $id = $this->order(self::L, ['updated_at' => '2026-12-10 08:00:00']);
        $edit = ['id' => $id, 'field' => 'CITY', 'value' => 'TALISAY', 'updated_at' => '2026-12-10 08:00:00'];
        $lock = \Illuminate\Support\Facades\Cache::lock('site-write:checker1-row:likha:' . $id, 30);
        $this->assertTrue($lock->get());

        $busy = $this->write('checker1-update-field', $edit, $user, ['idem' => 'busy-key-000000000001']);
        $this->assertWriteError($busy, 409, 'in_progress');
        $this->assertSame('CEBU CITY', $this->row($id)->CITY);

        $lock->release();
        $this->write('checker1-update-field', $edit, $user, ['idem' => 'busy-key-000000000001'])->assertOk()->assertHeaderMissing('Idempotent-Replayed');
        $this->assertSame('TALISAY', $this->row($id)->CITY);
    }
}
