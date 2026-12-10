<?php

namespace Tests\Feature\CompanyMove;

use App\Services\OrderEncode\NotesBuilder;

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
        foreach (['setup', 'recent', 'history'] as $phase) $this->assertSame(0, $this->move(['--phase' => $phase]), $phase);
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
        $this->assertSame('gw:5,gw:' . (self::O + 1) . ',gw:' . (self::O + 2), $this->targetValue('site_read.actors'));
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

    public function test_the_move_never_turns_the_read_api_on(): void
    {
        $this->base();
        $this->setting($this->src(), \App\Services\SiteRead\SiteReadActors::KEY, 'gw:1');

        $plan = $this->moveOutput(['--plan' => true]);
        $this->all();

        $this->assertStringContainsString('is not on this server: the moved users\' read access is not added', $plan);
        $this->assertNull($this->targetValue(\App\Services\SiteRead\SiteReadActors::KEY));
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

    public function test_S_372_D_shared_address_notes_get_the_moved_orders_and_a_reviewed_answer_fills_an_unreviewed_note(): void
    {
        $this->base();
        $answer = ['Cebu', 'Cebu City', 'Lahug'];
        $hash = NotesBuilder::answerHash($answer);
        $note = fn (array $x) => $x + ['written_key' => 'lahug|cebu city|cebu', 'written_brgy' => 'lahug', 'written_city' => 'cebu city', 'written_province' => 'cebu',
            'province' => 'Cebu', 'city' => 'Cebu City', 'barangay' => 'Lahug', 'source' => 'jnt', 'seen' => 1, 'delivered' => 0, 'status' => 'auto'];
        $this->src()->table('address_notes')->insert($note(['id' => 1, 'order_ids' => '[3]', 'ledger' => json_encode(['3' => $hash . ':1']), 'delivered' => 1,
            'reviewed_at' => now(), 'reviewed_by' => 1, 'status' => 'approved']));
        $this->tgt()->table('address_notes')->insert($note(['id' => 1, 'order_ids' => '[5]', 'ledger' => json_encode(['5' => $hash . ':0'])]));
        $this->src()->table('address_notes')->insert($note(['id' => 2, 'written_key' => 'only|likha|x', 'order_ids' => '[4]', 'ledger' => json_encode(['4' => $hash . ':0'])]));

        $this->all();

        $t = $this->tgt()->table('address_notes')->where('id', 1)->first();
        $this->assertArrayHasKey((string) (self::O + 3), json_decode($t->ledger, true));
        $this->assertArrayHasKey('5', json_decode($t->ledger, true));
        $this->assertNotNull($t->reviewed_at);
        $this->assertSame(0, $this->tgt()->table('address_notes')->where('id', self::O + 1)->count()); // the shared key is not copied twice
        $this->assertSame([(string) (self::O + 4) => $hash . ':0'], json_decode($this->tgt()->table('address_notes')->where('id', self::O + 2)->value('ledger'), true));

        $ledger = $t->ledger;
        $this->assertSame(0, $this->move(['--phase' => 'history']));
        $this->assertSame($ledger, $this->tgt()->table('address_notes')->where('id', 1)->value('ledger')); // counted once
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
