<?php

namespace Tests\Feature\CompanyMove;

/** Spec 372 S-372.C (ids inside values) and S-372.D (the collision rules), on two test databases. */
class RemapsTest extends MoveTestCase
{
    private const O = self::OFFSET;

    private function base(): void
    {
        $this->user($this->src(), 1, 'one@likha.test');
        $this->user($this->src(), 2, 'two@likha.test', ['nav_pins' => json_encode([3, 4])]);
        $this->page($this->src(), 'Likha Shop', 'botcake', 'page_id', '111');
    }

    private function all(): void
    {
        foreach (['setup', 'recent', 'history'] as $phase) {
            $code = \Illuminate\Support\Facades\Artisan::call('company:move', ['--from' => 'likha', '--target-is-copy' => true, '--phase' => $phase]);
            $this->assertSame(0, $code, $phase . ': ' . \Illuminate\Support\Facades\Artisan::output());
        }
    }

    public function test_S_372_C_ids_in_keys_lists_and_json_are_remapped(): void
    {
        $this->base();
        $this->setting($this->src(), 'ai_checker_allowed_user_ids', '[1,2]');
        $this->setting($this->tgt(), 'ai_checker_allowed_user_ids', '[7]');
        $this->setting($this->src(), 'site_read.actors', 'gw:1,gw:2');
        $this->setting($this->tgt(), 'site_read.actors', 'gw:5');
        $this->setting($this->src(), 'supply.access.user.2', 'edit');
        $this->src()->table('chatbot_sequences')->insert(['id' => 4, 'name' => 'Seq']);
        $this->src()->table('chatbot_flows')->insert(['id' => 3, 'name' => 'Flow', 'graph' => json_encode(['nodes' => [['data' => ['sequence_id' => 4]], ['data' => ['sequence_id' => 0]]]])]);
        $this->page($this->src(), 'Likha Shop', 'adgroup', 'g2.flow_id', '3');
        $this->page($this->src(), '_all', 'chatbot', 'default_reply', 'hi');
        $this->src()->table('chat_conversations')->insert([['id' => 1, 'kind' => 'direct', 'direct_key' => '1:2'], ['id' => 2, 'kind' => 'ai', 'direct_key' => 'ai:mira:2']]);
        $this->src()->table('chat_messages')->insert(['id' => 1, 'conversation_id' => 1, 'sender_user_id' => 2, 'body' => 'x', 'reactions' => json_encode(['1' => 'like'])]);
        $this->src()->table('chatblast_campaigns')->insert(['id' => 9, 'kind' => 'broadcast_x', 'name' => 'B', 'statuses' => '[]', 'window_days' => 3, 'days' => '[]']);
        $this->src()->table('botcake_messages')->insert(['id' => 1, 'page_name' => 'Likha Shop', 'waybill' => 'W1', 'kind' => 'broadcast', 'status' => 'sent',
            'dedupe_key' => 'broadcast:9:111:p1', 'campaign_id' => 9, 'created_at' => now()]);
        $this->src()->table('cogs')->insert(['id' => 1, 'date' => '2026-12-01', 'item_name' => 'Soap', 'unit_cost' => 10]);
        $this->tgt()->table('cogs')->insert(['id' => 1, 'date' => '2026-12-01', 'item_name' => 'Soap', 'unit_cost' => 12]);

        $this->all();

        $this->assertSame([7, self::O + 1, self::O + 2], json_decode($this->targetValue('ai_checker_allowed_user_ids'), true));
        // spec 378: the moved company's own row, unchanged (gateway account ids); the target's plain row stays its own
        $this->assertSame('gw:5', $this->targetValue('site_read.actors'));
        $this->assertSame('gw:1,gw:2', $this->targetValue('company.likha.site_read.actors'));
        $this->assertSame('edit', $this->targetValue('supply.access.user.' . (self::O + 2)));
        $graph = json_decode($this->tgt()->table('chatbot_flows')->where('id', self::O + 3)->value('graph'), true);
        $this->assertSame([self::O + 4, 0], array_map(fn ($n) => $n['data']['sequence_id'], $graph['nodes']));
        $this->assertSame((string) (self::O + 3), $this->tgt()->table('page_settings')->where('key', 'g2.flow_id')->value('value'));
        $this->assertSame('hi', $this->tgt()->table('page_settings')->where('page_name', '_all@likha')->value('value'));
        $this->assertSame((self::O + 1) . ':' . (self::O + 2), $this->tgt()->table('chat_conversations')->where('id', self::O + 1)->value('direct_key'));
        $this->assertSame('ai:mira:' . (self::O + 2), $this->tgt()->table('chat_conversations')->where('id', self::O + 2)->value('direct_key'));
        $this->assertSame([(string) (self::O + 1) => 'like'], json_decode($this->tgt()->table('chat_messages')->where('id', self::O + 1)->value('reactions'), true));
        $this->assertSame('broadcast:' . (self::O + 9) . ':111:p1', $this->tgt()->table('botcake_messages')->where('id', self::O + 1)->value('dedupe_key'));
        $this->assertSame(['incepxion' => 12.0, 'likha' => 10.0], $this->tgt()->table('cogs')->get()->mapWithKeys(fn ($r) => [$r->host_scope ?? 'incepxion' => (float) $r->unit_cost])->sortKeys()->all());
        $this->assertNotNull($nav = json_decode($this->tgt()->table('users')->where('id', self::O + 2)->value('nav_pins'), true));
        $this->assertSame([3, 4], $nav); // the template's nav links are the same on both servers: the target's own ids
    }

    public function test_N5_the_walkers_go_into_objects_keyed_0_1_2_and_keep_them_objects(): void
    {
        $ctx = new \App\Support\CompanyMove\Context('likha');
        $J = \App\Support\CompanyMove\JsonRemaps::class;
        // a flow graph PHP once saved from a non-list array: {"0": {...}}
        $this->assertSame('{"0":{"sequence_id":' . (self::O + 5) . ',"data":{}}}', $J::flowGraph('{"0": {"sequence_id": 5, "data": {}}}', $ctx));
        $this->assertSame('{"nodes":{"0":{"sequence_id":' . (self::O + 5) . '},"1":{"sequence_id":0}}}',
            $J::flowGraph('{"nodes": {"0": {"sequence_id": 5}, "1": {"sequence_id": 0}}}', $ctx));
        // lists saved as objects keyed 0, 1, 2
        $this->assertSame('{"0":' . (self::O + 7) . ',"1":' . (self::O + 8) . '}', $J::orderIds('{"0": 7, "1": 8}', $ctx));
        $this->assertSame('{"0":{"id":' . (self::O + 3) . ',"meta":{}}}', $J::astraAttachments('{"0": {"id": 3, "meta": {}}}', $ctx));
        $this->assertSame('{"ids":{"0":' . (self::O + 9) . '}}', $J::jntFilters('{"ids": {"0": 9}}', $ctx));
        // nothing to change: the raw value byte for byte
        $raw = '{"0": {"sequence_id": 0, "data": {}}}';
        $this->assertSame($raw, $J::flowGraph($raw, $ctx));
    }

    public function test_the_site_read_actor_list_becomes_the_moved_company_s_own_row(): void
    {
        $key = \App\Services\SiteRead\SiteReadActors::KEY;
        $this->base();
        $this->setting($this->src(), $key, 'forbeast:12,incepxionbot:*');

        $this->all();

        // spec 378: company.likha.<key> with the source's value as it is; the target's plain row is not made or touched
        $this->assertSame('forbeast:12,incepxionbot:*', $this->targetValue('company.likha.' . $key));
        $this->assertNull($this->targetValue($key));
    }

    public function test_no_source_site_read_actor_row_writes_nothing_and_a_different_target_row_refuses(): void
    {
        $key = \App\Services\SiteRead\SiteReadActors::KEY;
        $this->base();
        $this->setting($this->tgt(), $key, 'forbeast:5');

        $this->all();

        // no source row: Likha's reads stay off (spec 357), the target's own list is unchanged
        $this->assertNull($this->targetValue('company.likha.' . $key));
        $this->assertSame('forbeast:5', $this->targetValue($key));

        $this->setting($this->src(), $key, 'forbeast:12');
        $this->setting($this->tgt(), 'company.likha.' . $key, 'forbeast:99');
        $plan = $this->moveOutput(['--plan' => true]);
        $this->assertStringContainsString('- app_settings company.likha.' . $key . ' differs on the target', $plan);
    }

    public function test_S_372_D_identical_shared_rows_are_reused_and_different_ones_get_the_company_suffix(): void
    {
        $this->base();
        $this->src()->table('chatblast_messages')->where('id', 2)->update(['versions' => json_encode(['Likha wording'])]);
        $this->src()->table('chatbot_flows')->insert(['id' => 5, 'name' => 'Same', 'graph' => '{}', 'template_code' => 'tpl-1']);
        $this->tgt()->table('chatbot_flows')->insert(['id' => 5, 'name' => 'Same', 'graph' => '{"x":1}', 'template_code' => 'tpl-1']);
        $this->src()->table('chatblast_campaigns')->insert(['id' => 20, 'kind' => 'k20', 'name' => 'C', 'statuses' => '[]', 'window_days' => 3, 'days' => '[]',
            'step_messages' => json_encode([1, 2])]);

        $this->all();

        $this->assertSame(0, $this->tgt()->table('chatblast_messages')->where('id', self::O + 1)->count()); // identical: the target's row is used
        $this->assertSame('In transit · Day 2 (Likha)', $this->tgt()->table('chatblast_messages')->where('id', self::O + 2)->value('name'));
        $this->assertSame([1, self::O + 2], json_decode($this->tgt()->table('chatblast_campaigns')->where('id', self::O + 20)->value('step_messages'), true));
        $flow = $this->tgt()->table('chatbot_flows')->find(self::O + 5);
        $this->assertSame(['Same (Likha)', 'tpl-1-likha'], [$flow->name, $flow->template_code]);
    }

    /** Spec 368c-s3 (D4): one note per written place per company. Likha's notes are its own; the target's note is untouched. */
    public function test_S_372_D_address_notes_are_copied_as_the_moved_company_s_own_with_their_orders_remapped(): void
    {
        $this->base();
        $hash = 'h1'; // the builder's answer hash (opaque here)
        $note = fn (array $x) => $x + ['written_key' => 'lahug|cebu city|cebu', 'written_brgy' => 'lahug', 'written_city' => 'cebu city', 'written_province' => 'cebu',
            'province' => 'Cebu', 'city' => 'Cebu City', 'barangay' => 'Lahug', 'source' => 'jnt', 'seen' => 1, 'delivered' => 0, 'status' => 'auto'];
        $this->src()->table('address_notes')->insert($note(['id' => 1, 'order_ids' => '[3]', 'ledger' => json_encode(['3' => $hash . ':1']), 'delivered' => 1,
            'reviewed_at' => now(), 'reviewed_by' => 'Ana', 'status' => 'approved']));
        $this->tgt()->table('address_notes')->insert($note(['id' => 1, 'order_ids' => '[5]', 'ledger' => json_encode(['5' => $hash . ':0'])]));
        $before = json_encode($this->tgt()->table('address_notes')->where('id', 1)->first());

        $this->all();

        $this->assertSame($before, json_encode($this->tgt()->table('address_notes')->where('id', 1)->first())); // the target's own note
        $moved = $this->tgt()->table('address_notes')->where('id', self::O + 1)->first();
        $this->assertSame(['likha', 'lahug|cebu city|cebu', 'approved'], [$moved->host_scope, $moved->written_key, $moved->status]);
        $this->assertSame([self::O + 3], json_decode($moved->order_ids, true));
        $this->assertSame([(string) (self::O + 3) => $hash . ':1'], json_decode($moved->ledger, true));
        $this->assertSame(0, $this->move(['--phase' => 'history']));
        $this->assertSame(2, $this->tgt()->table('address_notes')->count());
    }

    /** Spec 368c-5: every moved order gets its macro_output_pages row with the moved company, in the order's batch. */
    public function test_every_moved_order_gets_its_company_row(): void
    {
        $this->base();
        $this->page($this->src(), 'Old Page', 'botcake', 'page_id', '222', ['active' => false]);
        foreach ([1 => 'Likha Shop', 2 => 'Old Page', 3 => 'TELE Ana', 4 => 'Likha Shop'] as $id => $page) {
            $this->src()->table('macro_output')->insert(['id' => $id, 'PAGE' => $page, 'created_at' => now()->subDays(100 - $id), 'updated_at' => now()->subDays(100 - $id)]);
        }
        // saved on the source after 368c-5: its own row (page id and time) is kept, with the moved company
        $this->src()->table('macro_output_pages')->insert(['macro_output_id' => 4, 'page_id' => '999', 'host_scope' => null, 'created_at' => '2026-12-12 10:00:00']);
        $this->tgt()->table('macro_output')->insert(['id' => 1, 'PAGE' => 'Incep Shop']);

        $this->all();

        $rows = $this->tgt()->table('macro_output_pages')->orderBy('macro_output_id')->get()->map(fn ($r) => (array) $r)->all();
        $this->assertSame([
            ['macro_output_id' => self::O + 1, 'page_id' => '111', 'host_scope' => 'likha', 'created_at' => null],
            ['macro_output_id' => self::O + 2, 'page_id' => '222', 'host_scope' => 'likha', 'created_at' => null],
            ['macro_output_id' => self::O + 3, 'page_id' => null, 'host_scope' => 'likha', 'created_at' => null],
            ['macro_output_id' => self::O + 4, 'page_id' => '999', 'host_scope' => 'likha', 'created_at' => '2026-12-12 10:00:00'],
        ], $rows);
        $this->assertSame(0, $this->move(['--phase' => 'history']));
        $this->assertSame(4, $this->tgt()->table('macro_output_pages')->count());
        $this->assertSame('likha', \App\Services\OrderEncode\OrderPages::companyOf(self::O + 3, 'TELE Ana'));

        $out = $this->moveOutput(['--verify' => true]);
        $this->assertMatchesRegularExpression('/macro_output_pages\s+OK\s+expected 4, found 4, missing 0/', $out);

        $this->src()->table('macro_output')->where('id', 2)->delete();
        $out = $this->moveOutput(['--phase' => 'resync', '--since' => now()->subMinute()->toDateTimeString(), '--table' => ['macro_output'], '--target-is-copy' => true]);
        $this->assertMatchesRegularExpression('/macro_output\s+inserted 0, updated 0, deleted 1/', $out);
        $this->assertSame(0, $this->tgt()->table('macro_output_pages')->where('macro_output_id', self::O + 2)->count());
    }

    /** Spec 368c-368e: rows of the tables that got host_scope say the moved company; another company's rows stay behind. */
    public function test_the_tables_that_got_host_scope_are_stamped_with_the_moved_company(): void
    {
        $this->base();
        $this->src()->table('from_jnts')->insert([['id' => 1, 'waybill_number' => 'W1', 'created_at' => now()], ['id' => 2, 'waybill_number' => 'W2', 'created_at' => now()]]);
        $this->src()->table('from_jnts')->where('id', 2)->update(['host_scope' => 'incepxion']);
        $this->src()->table('page_jnt_mappings')->insert(['id' => 1, 'page' => 'TELE', 'jnt_account_id' => null]);
        $this->tgt()->table('page_jnt_mappings')->insert(['id' => 1, 'page' => 'TELE', 'jnt_account_id' => null]); // same channel name: per company now
        $this->src()->table('gpt_video_analyses')->insert(['id' => 1, 'file_name' => 'a.mp4', 'file_sha256' => 'abc']);
        $this->tgt()->table('gpt_video_analyses')->insert(['id' => 1, 'file_name' => 'a.mp4', 'file_sha256' => 'abc']);
        $this->src()->table('page_item_settings')->insert(['id' => 1, 'page_name' => 'Likha Shop', 'item_name' => 'Soap', 'effective_date' => '2026-12-01']);
        $this->src()->table('page_day_actions')->insert([['id' => 1, 'page_key' => 'likha shop', 'ts_date' => '2026-12-01', 'host_scope' => null],
            ['id' => 2, 'page_key' => 'likha shop', 'ts_date' => '2026-12-02', 'host_scope' => 'incepxion']]);
        $this->src()->table('gpt_ad_generations')->insert(['id' => 1, 'video_analysis_id' => 1, 'user_email' => 'a@likha.test', 'product_name' => 'Soap', 'product_description' => 'd', 'final_prompt' => 'p', 'output_variants' => '[]']);

        $this->all();

        $this->assertSame([[self::O + 1, 'likha']], $this->tgt()->table('from_jnts')->get(['id', 'host_scope'])->map(fn ($r) => [(int) $r->id, $r->host_scope])->all());
        $this->assertSame('likha', $this->tgt()->table('page_jnt_mappings')->where('id', self::O + 1)->value('host_scope'));
        $this->assertNull($this->tgt()->table('page_jnt_mappings')->where('id', 1)->value('host_scope'));
        $this->assertSame('likha', $this->tgt()->table('gpt_video_analyses')->where('id', self::O + 1)->value('host_scope')); // its own row, not mapped
        $this->assertSame(self::O + 1, (int) $this->tgt()->table('gpt_ad_generations')->where('id', self::O + 1)->value('video_analysis_id'));
        // 368l/368m page-level tables (copied, not host): the moved rows say likha, not NULL (NULL is incepxion's own)
        $this->assertSame('likha', $this->tgt()->table('page_item_settings')->where('id', self::O + 1)->value('host_scope'));
        $this->assertSame('likha', $this->tgt()->table('page_day_actions')->where('id', self::O + 1)->value('host_scope'));
        $this->assertSame(0, $this->tgt()->table('page_day_actions')->where('id', self::O + 2)->count(), "another company's row stays behind");
    }

    /** Spec 368b: a track-sync run of another company carries it in its kind ('auto@<co>', 'manual@<co>'). */
    public function test_track_sync_runs_get_the_moved_company_in_their_kind(): void
    {
        $this->base();
        $this->src()->table('jnt_track_sync_runs')->insert([['id' => 1, 'kind' => 'auto', 'status' => 'done'], ['id' => 2, 'kind' => null, 'status' => 'done']]);

        $this->all();

        $this->assertSame(['auto@likha', 'manual@likha'], $this->tgt()->table('jnt_track_sync_runs')->orderBy('id')->pluck('kind')->all());
    }

    public function test_values_an_older_source_key_encrypted_are_counted_and_copied_only_with_skip_undecryptable(): void
    {
        $this->base();
        $older = new \Illuminate\Encryption\Encrypter(\Illuminate\Encryption\Encrypter::generateKey((string) config('app.cipher')), (string) config('app.cipher'));
        $old = $older->encrypt('old-secret', false);
        $this->page($this->src(), 'Likha Shop', 'botcake', 'api_key', $this->sourceEncrypt('k-1'), ['is_secret' => true]);
        $this->page($this->src(), 'Likha Shop', 'botcake', 'old_key', $old, ['is_secret' => true]);

        $plan = $this->moveOutput(['--plan' => true]);
        $this->assertStringContainsString('page_settings.value: 1 of 2 encrypted values do not decrypt with the source key (an older key?); give --skip-undecryptable', $plan);
        $this->assertStringNotContainsString('old-secret', $plan);
        $this->assertSame(1, $this->move(['--phase' => 'setup']));
        $this->assertSame(0, $this->tgt()->table('page_settings')->where('page_name', 'Likha Shop')->count());

        $out = $this->moveOutput(['--phase' => 'setup', '--target-is-copy' => true, '--skip-undecryptable' => true]);
        $this->assertStringContainsString('page_settings.value: 1 values the source key cannot decrypt were copied unchanged', $out);
        $this->assertStringNotContainsString('old-secret', $out);
        $this->assertSame($old, $this->tgt()->table('page_settings')->where('key', 'old_key')->value('value'));
        $this->assertSame('k-1', decrypt($this->tgt()->table('page_settings')->where('key', 'api_key')->value('value'), false));
    }

    public function test_encrypted_values_are_encrypted_again_and_refused_without_the_source_key(): void
    {
        $this->base();
        $this->page($this->src(), 'Likha Shop', 'botcake', 'api_key', $this->sourceEncrypt('k-123'), ['is_secret' => true]);
        unlink($this->keyFile);
        \App\Support\CompanyMove\SourceAppKey::flush('likha');

        $out = $this->moveOutput(['--phase' => 'setup', '--target-is-copy' => true]);
        $this->assertStringContainsString('page_settings.value holds 1 encrypted values and the source app key of likha is missing', $out);
        $this->assertSame(0, $this->tgt()->table('page_settings')->where('page_name', 'Likha Shop')->count());

        file_put_contents($this->keyFile, $this->sourceKey . "\n");
        \App\Support\CompanyMove\SourceAppKey::flush('likha');
        $this->assertSame(0, $this->move(['--phase' => 'setup']));
        $stored = $this->tgt()->table('page_settings')->where('key', 'api_key')->value('value');
        $this->assertSame('k-123', decrypt($stored, false));
        $this->assertStringNotContainsString('k-123', $out);
    }
}
