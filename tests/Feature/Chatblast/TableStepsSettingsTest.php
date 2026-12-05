<?php

namespace Tests\Feature\Chatblast;

use App\Models\ChatbotFlow;
use App\Models\PageSetting;
use App\Services\Chatbot\FlowGraph;
use App\Services\Chatbot\TableSettings;
use App\Services\Chatbot\TableSources;
use App\Services\ChatblastSetupCheck;
use App\Services\PageSettings;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;

/**
 * Spec 355: S-355.1 (sources set up once by the CEO), S-355.2 (secrets never shown) and S-355.8 (the allowlist on the server).
 */
class TableStepsSettingsTest extends TableStepsTestCase
{
    private function draftFlow(): ChatbotFlow
    {
        return ChatbotFlow::create(['name' => 'Draft', 'graph' => FlowGraph::blank()]);
    }

    /** PUT a graph with Start → one step of $type (the editor's save). */
    private function save(ChatbotFlow $flow, string $type, array $config)
    {
        return $this->putJson('/chatbot/flows/' . $flow->id . '/graph', ['version' => (int) $flow->fresh()->draft_version, 'overwrite' => true, 'graph' => ['nodes' => [
            ['id' => 'n1', 'type' => 'start', 'x' => 0, 'y' => 0, 'config' => []], ['id' => 'n2', 'type' => $type, 'x' => 0, 'y' => 0, 'config' => $config],
        ], 'edges' => [['from' => 'n1', 'port' => 'next', 'to' => 'n2']]]]);
    }

    public function test_S_355_1_1_the_ceo_saves_a_source_of_each_kind_and_a_step_picks_it_by_name(): void
    {
        $this->actingAs($this->user());
        $this->post('/chatbot/table-steps/sources', ['name' => 'Orders sheet', 'kind' => 'sheet', 'sheet' => 'https://docs.google.com/spreadsheets/d/' . self::SHEET . '/edit#gid=0', 'tab' => 'Orders'])
            ->assertRedirect('/chatbot/table-steps')->assertSessionHas('status');
        $this->post('/chatbot/table-steps/sources', ['name' => 'Orders table', 'kind' => 'table', 'table' => 'macro_output'])->assertSessionHas('status');
        $this->post('/chatbot/table-steps/sources', ['name' => 'Courier', 'kind' => 'api', 'url' => 'https://api.example.com/o?w={{value}}', 'method' => 'GET', 'fields' => "waybill\nstatus = shipment.status", 'key' => self::KEY, 'auth_bearer' => '1'])
            ->assertSessionHas('status');

        $all = array_values($this->sources()->all());
        $this->assertSame([['Orders sheet', 'sheet'], ['Orders table', 'table'], ['Courier', 'api']], array_map(fn ($s) => [$s['name'], $s['kind']], $all));
        $this->assertSame([self::SHEET, 'Orders', 'macro_output'], [$all[0]['sheet'], $all[0]['tab'], $all[1]['table']]);
        $this->assertSame([['column' => 'waybill', 'path' => 'waybill'], ['column' => 'status', 'path' => 'shipment.status']], $all[2]['fields']);
        $this->assertSame(4, PageSetting::where('page_name', ChatblastSetupCheck::ALL_PAGE)->where('provider', 'table_steps')->where('active', true)->count(), 'three info rows and one key, on "_all"');

        $flow = $this->draftFlow();
        $editor = $this->getJson('/chatbot/flows/' . $flow->id . '/graph')->assertOk()->json('table_sources');
        $this->assertSame(['Orders sheet', 'Orders table', 'Courier'], array_column($editor, 'name'));
        $this->assertSame(['id', 'name', 'kind', 'kind_label', 'lookup_only'], array_keys($editor[0]), 'a sheet\'s columns come from its own call');
        $this->assertSame(['read' => ['waybill', 'status'], 'write' => ['waybill', 'status'], 'lookup' => ['waybill', 'status']], $editor[2]['columns']);
        $this->save($flow, 'get_row', ['source' => $all[1]['id'], 'column' => 'waybill', 'value' => '{{last_input}}', 'save' => [['column' => 'STATUS', 'field' => 'st']]])->assertOk();
        $this->assertSame($all[1]['id'], $flow->fresh()->draft()['nodes'][1]['config']['source']);

        $this->getJson('/chatbot/table-sources/' . $all[0]['id'] . '/columns')->assertOk();
    }

    public function test_S_355_1_2_everyone_but_the_ceo_gets_403(): void
    {
        $id = $this->tableSource();
        foreach (['Marketing', 'Marketing - OIC', 'Data Encoder - OIC'] as $i => $role) {
            $this->actingAs($this->user($role, 'u' . $i . '@example.test'));
            $this->get('/chatbot/table-steps')->assertForbidden();
            $this->post('/chatbot/table-steps/tables', ['table' => 'leads', 'read' => ['code']])->assertForbidden();
            $this->post('/chatbot/table-steps/hosts', ['hosts' => 'likha.example.com'])->assertForbidden();
            $this->post('/chatbot/table-steps/sources', ['name' => 'X', 'kind' => 'table', 'table' => 'macro_output'])->assertForbidden();
            $this->post('/chatbot/table-steps/sources/' . $id, ['name' => 'X'])->assertForbidden();
            $this->delete('/chatbot/table-steps/sources/' . $id)->assertForbidden();
        }
        $this->assertNull($this->settings()->table('leads'));
        $this->assertSame([], $this->settings()->apiHosts());
        $this->assertSame(['Orders table'], array_column($this->sources()->all(), 'name'));
    }

    public function test_S_355_1_3_a_bad_local_private_or_metadata_link_is_refused(): void
    {
        $add = fn (string $url, array $more = []) => $this->sources()->add($more + ['name' => 'A', 'kind' => 'api', 'url' => $url, 'method' => 'GET', 'fields' => 'a'], null, null)['error'];
        foreach (['http://api.example.com/x', 'https://localhost/x', 'https://127.0.0.1/x', 'https://inside.example.com/x', 'https://meta.example.com/latest',
            'https://169.254.169.254/latest', 'https://[::1]/x', 'https://mixed.example.com/x', 'https://user:pw@api.example.com/x', 'ftp://api.example.com', 'not a link', 'https://nowhere.example.com/x'] as $bad) {
            $this->assertNotNull($add($bad), $bad);
        }
        $this->assertNull($add('https://api.example.com/x?w={{value}}'));
        // An internal API must use a trusted host.
        $this->assertStringContainsString('trusted host', (string) $add('https://likha.example.com/api/orders', ['internal' => '1']));
        $this->assertNull($this->settings()->saveHosts("likha.example.com\nhttps://Telesms.Example.com/path", null));
        $this->assertSame(['likha.example.com', 'telesms.example.com'], $this->settings()->apiHosts());
        $this->assertNull($add('https://likha.example.com/api/orders', ['internal' => '1']));
        $this->assertNotNull($this->settings()->saveHosts('not a host!', null));

        // The host is checked again at the call: a host that now points inside is refused, and nothing is sent.
        Http::fake();
        $id = $this->apiSource();
        $this->dns['api.example.com'] = ['10.1.2.3'];
        $this->app->forgetInstance(\App\Services\Chatbot\WebhookUrl::class);
        $dns = $this->dns;
        $this->app->instance(\App\Services\Chatbot\WebhookHosts::class, new class($dns) extends \App\Services\Chatbot\WebhookHosts {
            public function __construct(private array $dns) {}
            public function resolve(string $host): array { return $this->dns[strtolower($host)] ?? []; }
        });
        $this->app->forgetInstance(\App\Services\Chatbot\TableStep::class);
        $run = $this->step('get_row', ['source' => $id, 'column' => 'waybill', 'value' => 'X']);
        $this->assertSame('failed', self::out($run)[0]);
        $this->assertStringContainsString('private or local address', self::out($run)[1]);
        Http::assertNothingSent();
    }

    public function test_S_355_1_4_a_missing_source_fails_the_step_and_the_editor_names_it_and_a_renamed_one_still_works(): void
    {
        $this->actingAs($this->user());
        $this->orders([['waybill' => 'JT1', 'STATUS' => 'PROCEED']]);
        $id = $this->tableSource();
        $config = ['source' => $id, 'column' => 'waybill', 'value' => 'JT1', 'save' => [['column' => 'STATUS', 'field' => 'st']]];

        $this->assertNull($this->sources()->update($id, ['name' => 'Renamed', 'table' => 'macro_output'], null, false, null)['error']);
        $this->assertSame('found', self::out($this->step('get_row', $config))[0], 'a step names the source by id');

        $flow = $this->draftFlow();
        $this->save($flow, 'get_row', $config)->assertOk()->assertJsonMissingPath('missing');
        $this->delete('/chatbot/table-steps/sources/' . $id)->assertRedirect('/chatbot/table-steps');
        $this->assertSame(['failed', 'Source missing: pick a source in the step'], self::out($this->step('get_row', $config)));
        $this->save($flow, 'get_row', $config)->assertOk()->assertJsonPath('missing', ['Get row step n2 uses a source that no longer exists: pick another one.']);
        $this->postJson('/chatbot/flows/' . $flow->id . '/publish', ['version' => (int) $flow->fresh()->draft_version])->assertStatus(422)
            ->assertJsonPath('error', 'This flow cannot be published: Get row step n2 uses a source that no longer exists: pick another one.');
        $this->assertStringContainsString('Source missing: pick another one', (string) file_get_contents(resource_path('views/chatbot/editor.blade.php')));
    }

    public function test_S_355_1_5_long_and_non_ascii_names_work(): void
    {
        $name = str_repeat('Ñ', 70) . ' 注文 ✓ 0123';
        $this->assertSame(80, mb_strlen($name));
        $id = $this->add(['name' => $name, 'kind' => 'table', 'table' => 'macro_output']);
        $this->assertSame($name, $this->sources()->find($id)['name']);
        $this->assertSame('Name: one line, 1 to 80 characters.', $this->sources()->add(['name' => $name . 'x', 'kind' => 'table', 'table' => 'macro_output'], null, null)['error']);
        $this->assertSame('Name: one line, 1 to 80 characters.', $this->sources()->add(['name' => "two\nlines", 'kind' => 'table', 'table' => 'macro_output'], null, null)['error']);
        $this->actingAs($this->user())->get('/chatbot/table-steps')->assertOk()->assertSee($name);
        // Each site keeps its own list: the rows are this database's page_settings ("_all"), nothing else.
        $this->assertSame(1, PageSetting::where('provider', TableSources::PROVIDER)->where('key', $id . '.info')->count());
    }

    public function test_S_355_2_1_the_key_is_masked_on_the_screen_in_the_editor_in_errors_logs_and_history(): void
    {
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $m) use (&$logged) {
            $logged[] = $m->message . ' ' . json_encode($m->context);
        });
        $this->actingAs($this->user());
        $id = $this->apiSource();
        $secret = PageSetting::where('provider', 'table_steps')->where('key', $id . '.secret')->sole();
        $this->assertTrue($secret->is_secret);
        $this->assertSame(self::KEY, Crypt::decryptString($secret->getRawOriginal('value')));
        $this->assertStringNotContainsString(self::KEY, (string) PageSetting::where('key', $id . '.info')->value('value'));

        $this->get('/chatbot/table-steps')->assertOk()->assertSee('•••• 9876')->assertDontSee(self::KEY);
        $flow = ChatbotFlow::create(['name' => 'F', 'graph' => FlowGraph::blank()]);
        $this->assertStringNotContainsString(self::KEY, $this->getJson('/chatbot/flows/' . $flow->id . '/graph')->getContent());
        $this->assertStringNotContainsString('api.example.com', $this->getJson('/chatbot/flows/' . $flow->id . '/graph')->getContent(), 'not even the link');

        $sent = null;
        Http::fake(['api.example.com/*' => function (HttpRequest $r) use (&$sent) {
            $sent = $r->header('Authorization');
            throw new \Illuminate\Http\Client\ConnectionException('cURL error 28 for https://api.example.com/?k=' . self::KEY);
        }]);
        $run = $this->step('get_row', ['source' => $id, 'column' => 'waybill', 'value' => 'X']);
        $this->assertSame(['Bearer ' . self::KEY], $sent, 'the key is used only in the call');
        $this->assertSame('failed', self::out($run)[0]);
        $everything = json_encode([$run->path, $run->events, $logged, \App\Services\Chatbot\ChatbotEvents::text('table', 'n2', collect($run->events)->firstWhere('type', 'table')['detail'])]);
        $this->assertStringNotContainsString(self::KEY, $everything);
        $this->assertStringNotContainsString('9876', $everything);

        // A bad key is refused without echoing it.
        $this->post('/chatbot/table-steps/sources/' . $id, ['name' => 'Courier API', 'url' => 'https://api.example.com/o', 'method' => 'GET', 'fields' => 'a', 'key' => 'has space secret-xyz'])
            ->assertSessionHasErrors('key')->assertSessionMissing('_old_input.key');
        $this->get('/chatbot/table-steps')->assertDontSee('secret-xyz');
    }

    public function test_S_355_2_2_a_blank_key_keeps_the_old_one_a_new_one_replaces_it_and_remove_clears_it(): void
    {
        $id = $this->apiSource();
        $form = ['name' => 'Courier API', 'url' => 'https://api.example.com/o', 'method' => 'GET', 'fields' => 'waybill', 'rows_path' => '', 'auth_bearer' => '1'];
        $this->assertNull($this->sources()->update($id, $form, '', false, null)['error']);
        $this->assertSame([self::KEY, '9876'], [$this->sources()->find($id)['secret'], $this->sources()->find($id)['last4']]);
        $this->assertNull($this->sources()->update($id, $form, 'tsk_new_key_1234', false, null)['error']);
        $this->assertSame(['tsk_new_key_1234', '1234'], [$this->sources()->find($id)['secret'], $this->sources()->find($id)['last4']]);
        $this->assertSame([false, true], PageSetting::where('key', $id . '.secret')->orderBy('id')->pluck('active')->map(fn ($a) => (bool) $a)->all());
        $this->assertNull($this->sources()->update($id, $form, '', true, null)['error']);
        $this->assertSame(['', ''], [$this->sources()->find($id)['secret'], $this->sources()->find($id)['last4']]);
        $this->assertSame([null, null], PageSetting::where('key', $id . '.secret')->pluck('value')->all(), 'gone, not hidden');
    }

    public function test_S_355_2_3_copying_a_flow_carries_the_source_id_only(): void
    {
        $this->actingAs($this->user());
        $id = $this->apiSource();
        $flow = ChatbotFlow::create(['name' => 'Orig', 'graph' => $this->graph('get_row', ['source' => $id, 'column' => 'waybill', 'value' => '{{last_input}}', 'save' => [['column' => 'status', 'field' => 's']]])]);
        $copy = ChatbotFlow::findOrFail($this->postJson('/chatbot/flows/' . $flow->id . '/duplicate')->assertOk()->json('id'));
        $json = json_encode($copy->graph);
        $this->assertSame(['source', 'column', 'value', 'pick', 'match', 'save'], array_keys($copy->graph['nodes'][1]['config']));
        $this->assertSame($id, $copy->graph['nodes'][1]['config']['source']);
        foreach ([self::KEY, 'api.example.com', 'Bearer', 'shipment'] as $no) $this->assertStringNotContainsString($no, $json);
    }

    public function test_S_355_8_1_the_seed_and_the_editor_offer_only_allowed_tables_and_columns(): void
    {
        $t = $this->settings()->tables();
        $this->assertSame(['from_jnts', 'macro_output'], array_keys($t));
        // Amendment 355-1, item 6: only what the owner named (waybill, status, name, items); no id, COD or PAGE.
        $this->assertSame(['waybill', 'FULL NAME', 'ITEM', 'STATUS'], $t['macro_output']['read'], 'named columns only');
        $this->assertSame([], $t['macro_output']['write'], 'writing starts off');
        $this->assertSame(['waybill'], $t['macro_output']['lookup'], 'only an indexed column can be searched; id only when the CEO turns it on');
        $this->assertNotContains('PHONE NUMBER', $t['macro_output']['read']);
        $this->assertNotContains('ADDRESS', $t['macro_output']['read']);
        $this->assertSame(['waybill_number', 'status', 'signingtime'], $t['from_jnts']['read']);
        $this->assertSame(['waybill_number'], $t['from_jnts']['lookup']);

        $this->actingAs($this->user());
        $page = $this->get('/chatbot/table-steps')->assertOk()->assertSee('macro_output')->assertSee('from_jnts')->getContent();
        $this->assertMatchesRegularExpression('/name="read\[\]" value="waybill" aria-label="Read waybill"\s+checked/', $page);
        $this->assertDoesNotMatchRegularExpression('/value="PHONE NUMBER" aria-label="Read PHONE NUMBER"\s+checked/', $page);
        $this->assertDoesNotMatchRegularExpression('/name="write\[\]"[^>]*checked/', $page);

        $flow = $this->draftFlow();
        $this->tableSource();
        $cols = $this->getJson('/chatbot/flows/' . $flow->id . '/graph')->json('table_sources.0.columns');
        $this->assertSame($t['macro_output'], $cols);

        // The CEO turns phone on, and write for one column.
        $this->post('/chatbot/table-steps/tables', ['table' => 'macro_output', 'read' => ['waybill', 'STATUS', 'PHONE NUMBER'], 'write' => ['STATUS', 'id', 'created_at']])->assertSessionHas('status');
        $t = $this->settings()->table('macro_output');
        $this->assertSame([['PHONE NUMBER', 'waybill', 'STATUS'], ['STATUS']], [$t['read'], $t['write']], 'a row\'s id and times are never written');
        $this->assertNotContains('id', $t['lookup']);
        // The CEO turns id on: then it can be searched.
        $this->post('/chatbot/table-steps/tables', ['table' => 'macro_output', 'read' => ['id', 'waybill']])->assertSessionHas('status');
        $this->assertSame(['id', 'waybill'], $this->settings()->table('macro_output')['lookup']);
    }

    public function test_S_355_8_2_a_hand_crafted_save_for_anything_else_is_refused(): void
    {
        $this->actingAs($this->user());
        $flow = $this->draftFlow();
        $table = $this->tableSource();
        $api = $this->apiSource();
        $refused = [
            ['get_row', ['source' => $table, 'column' => 'waybill', 'value' => 'x', 'save' => [['column' => 'PHONE NUMBER', 'field' => 'p']]], 'Column "PHONE NUMBER" of macro_output cannot be read'],
            ['get_row', ['source' => $table, 'column' => 'STATUS', 'value' => 'x', 'save' => []], 'Column "STATUS" of macro_output has no index, so it cannot be searched'],
            ['get_row', ['source' => $table, 'column' => 'waybill', 'value' => 'x', 'save' => [['column' => 'waybill; DROP TABLE users', 'field' => 'p']]], 'cannot be read'],
            ['get_row', ['source' => $table, 'column' => 'Waybill', 'value' => 'x'], 'Column "Waybill" of macro_output cannot be read'],
            ['insert_row', ['source' => $table, 'values' => [['column' => 'STATUS', 'value' => 'x']]], 'Column "STATUS" of macro_output cannot be written'],
            ['update_row', ['source' => $table, 'column' => 'waybill', 'value' => 'x', 'values' => [['column' => 'FULL NAME', 'value' => 'x']]], 'cannot be written'],
            ['get_row', ['source' => $api, 'column' => 'waybill', 'value' => 'x', 'save' => [['column' => 'secret', 'field' => 'p']]], 'Field "secret" is not mapped in Courier API'],
        ];
        foreach ($refused as [$type, $config, $why]) {
            $res = $this->save($flow, $type, $config)->assertStatus(422);
            $this->assertStringContainsString($why, $res->json('error'));
        }
        $this->save($flow, 'get_row', ['source' => $table, 'column' => 'waybill', 'value' => 'x', 'save' => [['column' => 'STATUS', 'field' => 'st']]])->assertOk();
        // FlowGraph::clean itself refuses (the same rule on publish and restore).
        $this->expectException(InvalidArgumentException::class);
        $this->graph('insert_row', ['source' => $table, 'values' => [['column' => 'STATUS', 'value' => 'x']]]);
    }

    public function test_S_355_8_3_a_column_taken_off_later_fails_on_run_and_read_only_columns_refuse_writes(): void
    {
        $this->allowLeads(['code', 'name', 'note'], ['code', 'name']);
        DB::table('leads')->insert(['code' => 'L-1', 'name' => 'Ana', 'note' => 'n']);
        $leads = $this->tableSource('leads', 'Leads');
        $graph = $this->graph('get_row', ['source' => $leads, 'column' => 'code', 'value' => 'L-1', 'save' => [['column' => 'note', 'field' => 'nt']]]);
        $this->assertSame('found', self::out($this->step('get_row', [], 'hi', false, self::PSID, null, $graph))[0]);

        $this->allowLeads(['code', 'name'], ['code', 'name']);
        $this->assertSame(['failed', 'Get row failed: Column "note" of leads cannot be read (table settings)'], self::out($this->step('get_row', [], 'hi', false, self::PSID, null, $graph)));

        $upd = $this->graph('update_row', ['source' => $leads, 'column' => 'code', 'value' => 'L-1', 'values' => [['column' => 'name', 'value' => 'Bea']]]);
        $this->allowLeads(['code', 'name'], ['code']);
        $this->assertSame(['failed', 'Update row failed: Column "name" of leads cannot be written (table settings)'], self::out($this->step('update_row', [], 'hi', false, self::PSID, null, $upd)));
        $this->assertSame('Ana', DB::table('leads')->value('name'));

        // The whole table off: failed.
        $this->assertNull($this->settings()->saveTable('leads', [], [], null));
        $this->assertSame(['failed', 'Get row failed: Table leads is not allowed for flow steps (table settings)'], self::out($this->step('get_row', [], 'hi', false, self::PSID, null, $graph)));
    }

    public function test_S_355_8_4_default_deny(): void
    {
        $s = app(PageSettings::class);
        // A table with no row is not allowed (only the seed is, until it is saved).
        $this->assertNull($this->settings()->table('leads'));
        $this->assertNull($this->settings()->table('botcake_chats'));
        // A broken or empty row allows nothing, even for a seeded table.
        $s->set(TableSettings::PAGE, TableSettings::PROVIDER, 'table.macro_output', '{broken', false, null, true);
        $this->assertNull($this->settings()->table('macro_output'));
        $s->set(TableSettings::PAGE, TableSettings::PROVIDER, 'table.macro_output', '{"read": [], "write": []}', false, null, true);
        $this->assertNull($this->settings()->table('macro_output'));
        $s->set(TableSettings::PAGE, TableSettings::PROVIDER, 'table.macro_output', '{"read": "waybill"}', false, null, true);
        $this->assertNull($this->settings()->table('macro_output'));
        $s->set(TableSettings::PAGE, TableSettings::PROVIDER, 'api_hosts', 'likha.example.com', false, null, true);
        $this->assertSame([], $this->settings()->apiHosts());
        // A row that names a column the table does not have, a key column, or a never table allows nothing of those.
        $s->set(TableSettings::PAGE, TableSettings::PROVIDER, 'table.leads', '{"read": ["code", "nope", "api_token"], "write": ["api_token", "id"]}', false, null, true);
        $this->assertSame(['read' => ['code'], 'write' => [], 'lookup' => ['code']], $this->settings()->table('leads'));
        $s->set(TableSettings::PAGE, TableSettings::PROVIDER, 'table.users', '{"read": ["id", "email"], "write": []}', false, null, true);
        $this->assertNull($this->settings()->table('users'));
        $this->assertNotContains('users', $this->settings()->tableListing());
        $this->assertNotContains('page_settings', $this->settings()->tableListing());
        foreach (['users', 'page_settings', 'nope', 'main.leads', 'LEADS'] as $bad) $this->assertNotNull($this->settings()->saveTable($bad, ['id'], [], null), $bad);
        $this->actingAs($this->user())->get('/chatbot/table-steps?add=leads')->assertOk()->assertSee('api_token')->assertSee('never (keys and logins)');
    }

    public function test_S_355_8_5_names_are_never_sql_text_and_lookup_values_are_bound(): void
    {
        $this->orders([['waybill' => "JT1' OR '1'='1", 'STATUS' => 'A'], ['waybill' => '50XYoff', 'STATUS' => 'B']]);
        $table = $this->tableSource();
        DB::enableQueryLog();
        $run = $this->step('get_row', ['source' => $table, 'column' => 'waybill', 'value' => "{{last_input}}", 'save' => [['column' => 'STATUS', 'field' => 'st']]], "JT1' OR '1'='1");
        $this->assertSame('found', self::out($run)[0]);
        $this->assertSame('A', $this->field('st'));
        $q = collect(DB::getQueryLog())->first(fn ($q) => str_contains($q['query'], 'from "macro_output"') && str_contains($q['query'], '"waybill" = ?'));
        $this->assertNotNull($q);
        $this->assertStringNotContainsString("OR '1'", $q['query']);
        $this->assertSame(["JT1' OR '1'='1"], $q['bindings']);
        $this->assertStringStartsWith('select "id", "waybill", "STATUS" from "macro_output"', $q['query'], 'only the mapped columns are read');

        // LIKE wildcards in the value are escaped (ignore-case matching uses LIKE).
        DB::flushQueryLog();
        $run = $this->step('get_row', ['source' => $table, 'column' => 'waybill', 'value' => '50%_off', 'match' => 'loose', 'save' => [['column' => 'STATUS', 'field' => 'st2']]]);
        $this->assertSame('not_found', self::out($run)[0]);
        $like = collect(DB::getQueryLog())->first(fn ($q) => str_contains($q['query'], 'LIKE ? ESCAPE'));
        $this->assertSame(['50!%!_off%'], $like['bindings']);
    }
}
