<?php

namespace Tests\Feature\CompanyMove;

use App\Support\CompanyMove\Context;
use App\Support\CompanyMove\Copier;
use App\Support\CompanyMove\Specials;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 372, the refusals of the first rehearsal --plan (2026-12-13, Likha copy into an Incepxion copy) that need no owner
 * decision: Likha-only columns, the 299 migration's undo note, and --plan saying where a page id or a page name comes from.
 */
class RehearsalRefusalsTest extends MoveTestCase
{
    private const DROPPED = ['address', 'sender_phone', 'item_weight', 'valuation_fee', 'payment_method'];

    private function plan(): string
    {
        return str_replace("\r", '', $this->moveOutput(['--plan' => true]));
    }

    /** The 5 columns the first version of 2026_09_25_100000 added to from_jnts_2 on Likha. */
    private function likhaOnlyColumns(): void
    {
        Schema::connection('source')->table('from_jnts_2', function (Blueprint $t) {
            $t->text('address')->nullable();
            $t->string('sender_phone', 50)->nullable();
            $t->decimal('item_weight', 10, 3)->nullable();
            $t->decimal('valuation_fee', 10, 2)->nullable();
            $t->string('payment_method', 50)->nullable();
        });
    }

    public function test_empty_likha_only_columns_of_from_jnts_2_are_left_out_not_refused(): void
    {
        $this->likhaOnlyColumns();
        $this->src()->table('from_jnts_2')->insert(['id' => 1, 'waybill_number' => 'W1']);

        $out = $this->plan();

        $this->assertStringNotContainsString('from_jnts_2: the target has no column', $out);
        $this->assertStringContainsString('note: from_jnts_2: ' . implode(', ', self::DROPPED) . ' are only in the source and empty there: left out', $out);
    }

    public function test_a_value_in_a_likha_only_column_still_refuses(): void
    {
        $this->likhaOnlyColumns();
        $this->src()->table('from_jnts_2')->insert([['id' => 1, 'waybill_number' => 'W1'], ['id' => 2, 'waybill_number' => 'W2']]);
        $this->src()->table('from_jnts_2')->where('id', 2)->update(['valuation_fee' => 12.5]);

        $out = $this->plan();

        $this->assertStringContainsString('- from_jnts_2: 1 source row(s) have a value in ' . implode(', ', self::DROPPED) . ', which the target does not have', $out);
    }

    public function test_any_other_column_the_target_lacks_still_refuses(): void
    {
        Schema::connection('source')->table('from_jnts_2', fn (Blueprint $t) => $t->string('something_new')->nullable());

        $this->assertStringContainsString('- from_jnts_2: the target has no column something_new (migrate the target first)', $this->plan());
    }

    public function test_roles_access_level_is_restored_by_the_372200_migration_and_reruns_safely(): void
    {
        $this->assertTrue(Schema::hasColumn('roles', 'access_level'));
        Schema::table('roles', fn (Blueprint $t) => $t->dropColumn('access_level'));
        $this->assertFalse(Schema::hasColumn('roles', 'access_level'));

        $migration = require base_path('database/migrations/2026_12_13_372200_restore_access_level_on_roles.php');
        $migration->up();
        $migration->up();

        $this->assertTrue(Schema::hasColumn('roles', 'access_level'));
        $id = $this->tgt()->table('roles')->insertGetId(['name' => 'R1', 'guard_name' => 'web', 'access_level' => null]);
        $this->assertNull($this->tgt()->table('roles')->where('id', $id)->value('access_level'));
        $this->assertStringNotContainsString('roles: the target has no column', $this->plan());
    }

    public function test_the_299_undo_note_is_the_target_s_own_and_never_copied(): void
    {
        $this->setting($this->src(), 'nav.299_chat_before', '{"5":{"section":"Chat","sort_order":40}}');
        $this->setting($this->tgt(), 'nav.299_chat_before', '{"9":{"section":"Chat","sort_order":12}}');
        $plan = (new Specials(new Context('likha'), new Copier(new Context('likha'))))->settingsPlan();

        $this->assertSame([], array_values(array_filter($plan['blockers'], fn ($b) => str_contains($b, 'nav.299'))));
        $this->assertSame([], array_values(array_filter($plan['writes'], fn ($w) => str_contains($w[0], 'nav.299'))));

        // only on the source: still not copied (it names the source's nav_links ids)
        $this->tgt()->table('app_settings')->where('key', 'nav.299_chat_before')->delete();
        $plan = (new Specials(new Context('likha'), new Copier(new Context('likha'))))->settingsPlan();
        $this->assertSame([], array_values(array_filter($plan['writes'], fn ($w) => str_contains($w[0], 'nav.299'))));
        $this->assertStringNotContainsString('nav.299', implode("\n", $plan['notes']));
    }

    public function test_an_unmapped_page_id_names_its_table_and_column_and_a_test_id_says_so(): void
    {
        $row = fn (int $id, int $page) => ['id' => $id, 'page_id' => $page, 'psid' => 1, 'status' => 'sent', 'sent_at' => now()];
        $this->src()->table('chatbot_replies')->insert([$row(1, 990000000000003), $row(2, 4242)]);
        $this->src()->table('chatbot_events')->insert(['id' => 1, 'page_id' => 990000000000003, 'psid' => 1, 'type' => 'x', 'created_at' => now()]);

        $out = $this->plan();

        $this->assertStringContainsString('- page id 990000000000003 is used in chatbot_replies.page_id, chatbot_events.page_id but has no botcake/page_id row in the source (a 99... test page id: botcake:stress-page)', $out);
        $this->assertStringContainsString("- page id 4242 is used in chatbot_replies.page_id but has no botcake/page_id row in the source\n", $out);
    }

    public function test_a_colliding_page_name_shows_each_side_s_facebook_page_id(): void
    {
        foreach ([$this->src(), $this->tgt()] as $db) {
            $db->table('macro_output')->insert([['id' => 1, 'PAGE' => 'Samantha Cruz', 'created_at' => now()], ['id' => 2, 'PAGE' => 'Xia Alvarez', 'created_at' => now()]]);
        }
        $this->page($this->src(), 'Samantha Cruz', 'botcake', 'page_id', '555');
        $this->page($this->tgt(), 'Samantha Cruz', 'botcake', 'page_id', '555');
        $this->src()->table('page_settings')->where('id', $this->page($this->src(), 'Xia Alvarez', 'botcake', 'page_id', '601'))->update(['active' => false]);
        $this->page($this->tgt(), 'Xia Alvarez', 'botcake', 'page_id', '702');

        $out = $this->plan();

        $this->assertStringContainsString("- page Samantha Cruz already has rows of the target's own company; the same Facebook page on both (page id 555)", $out);
        $this->assertStringContainsString("- page Xia Alvarez already has rows of the target's own company; likha page id 601 (inactive), incepxion page id 702", $out);
    }
}
