<?php

namespace Tests\Feature\OwnerPrivate;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 358, RB1 and RB3: every RTS% save carries a basis picked by a person (updated = from data,
 * placeholder = no data yet). The comment stays required next to it. The edit log shows the basis.
 */
class RtsBasisSaveTest extends OwnerPrivateTestCase
{
    private const PAGE = 'Page One';
    private const ITEM = 'Item A';
    private const COD  = 499;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        // The layout of the edit-log page needs the tasks table (task badge).
        Schema::create('tasks', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('status')->nullable();
            $t->timestamps();
        });
        // Today's shape of page_item_settings (its older ALTER migrations are mysql/pgsql only).
        // rts_basis is not here: the spec 358 migration adds it.
        Schema::create('page_item_settings', function (Blueprint $t) {
            $t->id();
            $t->string('page_name');
            $t->string('item_name');
            $t->decimal('rts_pct', 5, 2)->nullable();
            $t->string('promo', 255)->default('NONE');
            $t->date('effective_date');
            $t->string('comment', 500)->nullable();
            $t->string('item_value_comment', 500)->nullable();
            $t->integer('mode_cod_int')->nullable();
            $t->timestamps();
        });
        Schema::create('cogs_ceo', function (Blueprint $t) {
            $t->id();
            $t->date('date');
            $t->string('item_name');
            $t->decimal('unit_cost', 12, 2)->nullable();
            $t->json('history_logs')->nullable();
            $t->timestamps();
            $t->unique(['item_name', 'date']);
        });
        Schema::table('page_item_settings_log', fn (Blueprint $t) => $t->string('scope')->nullable());

        // The spec 358 migration runs after the tables above exist, as it does on the live database.
        $this->artisan('migrate', [
            '--path'  => ['database/migrations/2026_12_06_358000_add_rts_basis_to_page_item_settings.php'],
            '--force' => true,
        ]);
    }

    protected function migrationPaths(): array
    {
        return array_merge(parent::migrationPaths(), [
            'database/migrations/2025_09_08_134839_create_cogs_table.php',
            'database/migrations/2026_05_04_000001_create_page_item_settings_log_table.php',
            'database/migrations/2026_05_15_140000_add_cogs_ceo_columns_to_page_item_settings_log.php',
            'database/migrations/2026_05_20_140000_add_promo_to_page_item_settings.php',
            'database/migrations/2026_11_01_100000_add_source_to_page_item_settings_log.php',
        ]);
    }

    private function as(string $role = 'CEO'): void
    {
        $email = strtolower(str_replace([' ', '-'], '', $role)) . '@example.test';
        $this->actingAs(\App\Models\User::where('email', $email)->first() ?? $this->user($role, $email));
    }

    private function save(array $fields): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/owner/private/item-setting', $fields + [
            'scope' => 'rts', 'page_name' => self::PAGE, 'item_name' => self::ITEM,
            'effective_date' => '2026-10-05', 'mode_cod_int' => self::COD,
        ]);
    }

    private function setting(string $date, ?float $rts, ?string $basis, array $over = []): void
    {
        DB::table('page_item_settings')->insert($over + [
            'page_name' => self::PAGE, 'item_name' => self::ITEM, 'effective_date' => $date,
            'mode_cod_int' => self::COD, 'rts_pct' => $rts, 'rts_basis' => $basis, 'promo' => 'NONE', 'comment' => 'before',
        ]);
    }

    private function row(string $date = '2026-10-05'): ?object
    {
        return DB::table('page_item_settings')->where('effective_date', $date)->where('mode_cod_int', self::COD)->first();
    }

    private function lastLog(): ?object
    {
        return DB::table('page_item_settings_log')->orderByDesc('id')->first();
    }

    // ── Migration ──────────────────────────────────────────────────────────

    public function test_S_358_0_the_migration_adds_three_nullable_columns_and_down_removes_them(): void
    {
        $this->assertTrue(Schema::hasColumn('page_item_settings', 'rts_basis'));
        $this->assertTrue(Schema::hasColumn('page_item_settings_log', 'old_rts_basis'));
        $this->assertTrue(Schema::hasColumn('page_item_settings_log', 'new_rts_basis'));

        // Old rows stay valid: a row without a basis inserts fine.
        DB::table('page_item_settings')->insert([
            'page_name' => self::PAGE, 'item_name' => self::ITEM, 'effective_date' => '2026-09-01', 'rts_pct' => 20,
        ]);
        $this->assertNull(DB::table('page_item_settings')->value('rts_basis'));

        $this->artisan('migrate:rollback', [
            '--path'  => ['database/migrations/2026_12_06_358000_add_rts_basis_to_page_item_settings.php'],
            '--force' => true,
        ]);
        $this->assertFalse(Schema::hasColumn('page_item_settings', 'rts_basis'));
        $this->assertFalse(Schema::hasColumn('page_item_settings_log', 'old_rts_basis'));
        $this->assertFalse(Schema::hasColumn('page_item_settings_log', 'new_rts_basis'));
        $this->assertSame(1, DB::table('page_item_settings')->where('rts_pct', 20)->count());
    }

    // ── RB1 happy paths ────────────────────────────────────────────────────

    public static function bases(): array
    {
        return ['updated' => ['updated'], 'placeholder' => ['placeholder']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('bases')]
    public function test_S_358_RB1_H_the_rts_modal_saves_the_picked_basis_with_the_setting_and_logs_it(string $basis): void
    {
        $this->as();

        $this->save(['rts_pct' => 42, 'comment' => 'from J&T returns', 'rts_basis' => $basis])
            ->assertOk()->assertJson(['ok' => true]);

        $row = $this->row();
        $this->assertSame(42.0, (float) $row->rts_pct);
        $this->assertSame($basis, $row->rts_basis);
        $this->assertSame('from J&T returns', $row->comment);
        $log = $this->lastLog();
        $this->assertNull($log->old_rts_basis);
        $this->assertSame($basis, $log->new_rts_basis);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('bases')]
    public function test_S_358_RB1_H_scope_all_saves_the_picked_basis_too(string $basis): void
    {
        $this->as();

        $this->save([
            'scope' => 'all', 'rts_pct' => 35, 'comment' => 'all fields', 'rts_basis' => $basis,
            'item_value' => 120, 'promo' => 'NONE',
        ])->assertOk();

        $this->assertSame($basis, $this->row()->rts_basis);
        $this->assertSame($basis, $this->lastLog()->new_rts_basis);
    }

    public function test_S_358_RB1_H_changing_the_basis_of_an_existing_setting_logs_old_and_new(): void
    {
        $this->setting('2026-10-05', 30, 'placeholder');
        $this->as();

        $this->save(['rts_pct' => 30, 'comment' => 'now from data', 'rts_basis' => 'updated'])->assertOk();

        $this->assertSame('updated', $this->row()->rts_basis);
        $log = $this->lastLog();
        $this->assertSame('placeholder', $log->old_rts_basis);
        $this->assertSame('updated', $log->new_rts_basis);
    }

    // ── RB1 negative paths ─────────────────────────────────────────────────

    public static function scopesWithoutBasis(): array
    {
        return [
            'rts' => [['scope' => 'rts']],
            'all' => [['scope' => 'all', 'item_value' => 120, 'promo' => 'NONE']],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('scopesWithoutBasis')]
    public function test_S_358_RB1_N_no_basis_picked_is_refused_with_a_message_on_the_field_and_nothing_is_written(array $scope): void
    {
        $this->as();

        $this->save($scope + ['rts_pct' => 42, 'comment' => 'no basis'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['rts_basis'])
            ->assertJsonMissingValidationErrors(['comment']);

        $this->assertSame(0, DB::table('page_item_settings')->count());
        $this->assertSame(0, DB::table('page_item_settings_log')->count());
    }

    public function test_S_358_RB1_N_a_basis_other_than_updated_or_placeholder_is_refused(): void
    {
        $this->as();

        $this->save(['rts_pct' => 42, 'comment' => 'x', 'rts_basis' => 'guess'])
            ->assertStatus(422)->assertJsonValidationErrors(['rts_basis']);
        $this->save(['rts_pct' => '', 'comment' => 'x', 'rts_basis' => 'Updated'])
            ->assertStatus(422)->assertJsonValidationErrors(['rts_basis']);

        $this->assertSame(0, DB::table('page_item_settings')->count());
    }

    public function test_S_358_RB1_N_no_comment_is_still_refused_as_today_even_with_a_basis(): void
    {
        $this->as();

        $this->save(['rts_pct' => 42, 'rts_basis' => 'updated'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['comment'])
            ->assertJsonMissingValidationErrors(['rts_basis']);
        $this->save(['rts_pct' => 42, 'comment' => '', 'rts_basis' => 'updated'])
            ->assertStatus(422)->assertJsonValidationErrors(['comment']);

        $this->assertSame(0, DB::table('page_item_settings')->count());
    }

    public function test_S_358_RB1_N_marketing_cannot_save_rts_or_a_basis(): void
    {
        $this->as('Marketing');

        $this->save(['rts_pct' => 42, 'comment' => 'x', 'rts_basis' => 'updated'])->assertNotFound();

        $this->assertSame(0, DB::table('page_item_settings')->count());
    }

    public function test_S_358_RB1_marketing_oic_can_save_with_a_basis(): void
    {
        $this->as('Marketing - OIC');

        $this->save(['rts_pct' => 42, 'comment' => 'x', 'rts_basis' => 'placeholder'])->assertOk();

        $this->assertSame('placeholder', $this->row()->rts_basis);
    }

    // ── RB1 edge cases ─────────────────────────────────────────────────────

    public function test_S_358_RB1_E_mira_rts_without_a_basis_saves_updated_and_an_explicit_basis_wins(): void
    {
        $this->as();

        $this->save(['rts_pct' => 18.5, 'comment' => 'Mira RTS', 'source' => 'mira_rts'])->assertOk();
        $this->assertSame('updated', $this->row()->rts_basis);
        $this->assertSame('updated', $this->lastLog()->new_rts_basis);

        $this->save(['rts_pct' => 18.5, 'comment' => 'Mira RTS', 'source' => 'mira_rts', 'rts_basis' => 'placeholder'])->assertOk();
        $this->assertSame('placeholder', $this->row()->rts_basis);
    }

    public function test_S_358_RB1_E_a_remark_only_save_carries_the_basis_of_the_same_date_row(): void
    {
        $this->setting('2026-10-05', 30, 'placeholder');
        $this->as();

        $this->save(['rts_pct' => '', 'comment' => 'just a remark'])->assertOk();

        $row = $this->row();
        $this->assertSame(30.0, (float) $row->rts_pct);
        $this->assertSame('placeholder', $row->rts_basis);
        $this->assertSame('just a remark', $row->comment);
        $this->assertSame('placeholder', $this->lastLog()->new_rts_basis);
    }

    public function test_S_358_RB1_E_a_remark_only_save_on_a_new_date_carries_the_basis_of_the_row_the_rts_comes_from(): void
    {
        // The earlier same-price row gives the RTS; a later row at another price must not lend its basis.
        $this->setting('2026-10-01', 30, 'updated');
        $this->setting('2026-10-03', 55, 'placeholder', ['mode_cod_int' => 999]);
        $this->as();

        $this->save(['comment' => 'remark on a new date'])->assertOk();

        $row = $this->row();
        $this->assertSame(30.0, (float) $row->rts_pct);
        $this->assertSame('updated', $row->rts_basis);
    }

    public function test_S_358_RB1_E_a_remark_only_save_with_a_basis_sent_uses_it(): void
    {
        // The only way to tag a value saved before spec 358 without retyping it.
        $this->setting('2026-10-01', 30, null);
        $this->as();

        $this->save(['rts_pct' => '', 'comment' => 'tagging an old value', 'rts_basis' => 'placeholder'])->assertOk();

        $row = $this->row();
        $this->assertSame(30.0, (float) $row->rts_pct);
        $this->assertSame('placeholder', $row->rts_basis);
    }

    public function test_S_358_RB1_E_a_remark_only_save_over_an_untagged_value_stays_untagged(): void
    {
        $this->setting('2026-10-01', 30, null);
        $this->as();

        $this->save(['comment' => 'remark'])->assertOk();

        $this->assertNull($this->row()->rts_basis);
    }

    public function test_S_358_RB1_E_rts_zero_clears_the_setting_without_a_basis(): void
    {
        $this->setting('2026-10-05', 30, 'placeholder');
        $this->as();

        $this->save(['rts_pct' => 0, 'comment' => 'clear'])->assertOk()->assertJson(['ok' => true, 'rts_deleted' => true]);

        $this->assertNull($this->row());
    }

    public function test_S_358_RB1_E_a_promo_only_save_carries_the_basis_with_the_rts(): void
    {
        $this->setting('2026-10-01', 30, 'placeholder');
        $this->as();

        $this->save(['scope' => 'promo', 'promo' => 'B1T1'])->assertOk();

        $row = $this->row();
        $this->assertSame('B1T1', $row->promo);
        $this->assertSame(30.0, (float) $row->rts_pct);
        $this->assertSame('placeholder', $row->rts_basis);
    }

    public function test_S_358_RB1_E_apply_through_copies_the_basis_with_the_rts(): void
    {
        $this->setting('2026-10-06', 30, 'placeholder');
        $this->setting('2026-10-07', 30, null);
        $this->setting('2026-10-07', 70, 'placeholder', ['mode_cod_int' => 999]);   // other price: untouched
        $this->as();

        $this->save(['rts_pct' => 40, 'comment' => 'season', 'rts_basis' => 'updated', 'apply_through' => '2026-10-07'])->assertOk();

        foreach (['2026-10-05', '2026-10-06', '2026-10-07'] as $d) {
            $this->assertSame(['40.00', 'updated'], [number_format((float) $this->row($d)->rts_pct, 2), $this->row($d)->rts_basis], $d);
        }
        $other = DB::table('page_item_settings')->where('mode_cod_int', 999)->first();
        $this->assertSame(['70.00', 'placeholder'], [number_format((float) $other->rts_pct, 2), $other->rts_basis]);
    }

    public function test_S_358_RB1_E_deleting_the_rts_clears_the_basis_and_logs_the_old_one(): void
    {
        $this->setting('2026-10-05', 30, 'placeholder', ['promo' => 'B1T1']);
        $this->as();

        $this->postJson('/owner/private/item-setting/delete', [
            'page_name' => self::PAGE, 'item_name' => self::ITEM, 'effective_date' => '2026-10-05',
            'mode_cod_int' => self::COD, 'field' => 'rts',
        ])->assertOk();

        $row = $this->row();
        $this->assertNull($row->rts_pct);
        $this->assertNull($row->rts_basis);
        $this->assertSame('placeholder', $this->lastLog()->old_rts_basis);
    }

    public function test_S_358_RB1_E_a_save_still_bumps_the_cache_version(): void
    {
        Cache::forever('owner_private:cache_version', 'before-358');
        $this->as();

        $this->save(['rts_pct' => 42, 'comment' => 'x', 'rts_basis' => 'updated'])->assertOk();

        $this->assertNotSame('before-358', Cache::get('owner_private:cache_version'));
    }

    // ── RB3: edit log ──────────────────────────────────────────────────────

    private function log(?float $old, ?float $new, ?string $oldBasis, ?string $newBasis, string $item): void
    {
        DB::table('page_item_settings_log')->insert([
            'user_email' => 'ceo@example.test', 'action' => 'update', 'page_name' => self::PAGE, 'item_name' => $item,
            'effective_date' => '2026-10-05', 'scope' => 'rts', 'old_rts_pct' => $old, 'new_rts_pct' => $new,
            'old_rts_basis' => $oldBasis, 'new_rts_basis' => $newBasis, 'comment' => 'c',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_S_358_RB3_the_edit_log_shows_the_basis_of_each_rts_change(): void
    {
        $this->log(30, 30, 'placeholder', 'updated', 'Changed Basis');
        $this->log(30, 35, 'updated', 'updated', 'Same Basis');
        $this->log(null, 40, null, 'placeholder', 'New Placeholder');
        $this->log(25, 30, null, null, 'Old Row');
        $this->as();

        $html = $this->get('/owner/private/edit-logs')->assertOk()->getContent();

        $rows = [];
        foreach (['Changed Basis', 'Same Basis', 'New Placeholder', 'Old Row'] as $item) {
            $this->assertMatchesRegularExpression('#<td>' . $item . '</td>.*?</tr>#s', $html);
            preg_match('#<td>' . $item . '</td>(.*?)</tr>#s', $html, $m);
            $rows[$item] = $m[1];
        }
        $this->assertMatchesRegularExpression('#rts-basis-placeholder">Placeholder</span><span class="delta-arrow">→</span><span title="Updated: based on data" class="rts-basis rts-basis-updated">Updated</span>#', $rows['Changed Basis']);
        $this->assertSame(1, substr_count($rows['Same Basis'], 'class="rts-basis '));
        $this->assertStringContainsString('rts-basis-updated">Updated</span>', $rows['Same Basis']);
        $this->assertStringContainsString('rts-basis-placeholder">Placeholder</span>', $rows['New Placeholder']);
        $this->assertStringNotContainsString('rts-basis', $rows['Old Row']);
    }

    public function test_S_358_RB3_a_basis_only_change_counts_as_a_change_in_the_changed_only_filter(): void
    {
        $this->log(30, 30, 'placeholder', 'updated', 'Changed Basis');
        $this->log(30, 30, 'updated', 'updated', 'No Change');
        $this->as();

        $items = collect($this->get('/owner/private/edit-logs?changed_only=1')->assertOk()->viewData('rows')->items())
            ->pluck('item_name')->all();

        $this->assertSame(['Changed Basis'], $items);
    }
}
