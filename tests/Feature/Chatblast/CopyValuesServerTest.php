<?php

namespace Tests\Feature\Chatblast;

use App\Http\Controllers\ChatbotController;
use App\Models\PageSetting;
use App\Services\Chatbot\AdGroups;
use App\Services\Chatbot\ChatbotAiSettings;
use App\Services\Chatbot\PageTransfers;
use App\Services\Chatbot\ShopDetails;
use App\Services\ChatbotFields;
use App\Services\PageSettings;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Chatblast\Support\BaseChatbotData;

/**
 * Spec 343 (server): ang listahan ay may copy_fields (ang mga field na nakokopya) at secret (ang mga secret na field ng
 * bawat page), at ang value na nagsisimula sa marka ng kopya ay tinatanggihan ng bawat sulat. Lahat ng iba ay gaya ng dati.
 */
class CopyValuesServerTest extends ChatblastTestCase
{
    private const MARK = '[[CHATBOT-VALUES-COPY]]';
    private const COPY = self::MARK . '{"v":1,"values":{"price":"1"}}';
    private const API_SECRET = 'made-up-webhook-secret';

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::preventStrayRequests();
        Artisan::call('migrate', ['--path' => ['database/migrations/2026_10_20_100000_create_botcake_chats_table.php',
            'database/migrations/2026_10_23_100000_create_chatbot_tables.php', 'database/migrations/2026_11_12_100000_add_source_to_page_settings.php']]);
        $this->travelTo('2026-10-20 10:00:00');
        $this->page('Page Uno', '1001');
        $this->page('Page Dos', '1002');
        $this->actingAs($this->user());
    }

    private function settings(): PageSettings
    {
        return app(PageSettings::class);
    }

    private function list(string $query = ''): array
    {
        $this->app->forgetScopedInstances();

        return $this->getJson('/chatbot/data' . $query)->assertOk()->json();
    }

    private function secretOf(string $page, string $query = ''): mixed
    {
        return collect($this->list($query)['rows'])->firstWhere('page', $page)['secret'] ?? 'missing';
    }

    private function active(string $key, string $provider = 'chatbot'): array
    {
        return PageSetting::where('page_name', 'Page Uno')->where('provider', $provider)->where('key', $key)->where('active', true)->orderBy('id')
            ->get()->map(fn ($s) => [$s->plainValue(), $s->is_secret])->all();
    }

    // Item 1: secret kada page

    /** @return array<string, array{0: string}> */
    public static function secretKeys(): array
    {
        return ['custom field' => ['supplier_note'], 'content field' => ['prompt_3']];
    }

    #[DataProvider('secretKeys')]
    public function test_S_343_3_a_secret_saved_on_page_settings_is_named_for_its_page_only(string $key): void
    {
        $this->settings()->set('Page Dos', 'chatbot', $key, 'made-up');
        $this->post('/chatblast/page-settings', ['page_name' => 'Page Uno', 'provider' => 'chatbot', 'key' => $key, 'value' => 'made-up', 'is_secret' => '1'])->assertRedirect();

        foreach (['', '?first=1'] as $query) {
            $this->assertSame([$key], $this->secretOf('Page Uno', $query));
            $this->assertSame([], $this->secretOf('Page Dos', $query), 'the same field on another page is not blocked');
            $this->assertContains($key, $this->list($query)['copy_fields'], 'a secret on one page does not take the field off the list');
        }
    }

    public function test_S_343_3_any_active_secret_row_of_the_page_counts_and_history_does_not(): void
    {
        $this->settings()->set('Page Uno', 'chatbot', 'prompt_1', 'old', true);
        $this->settings()->set('Page Uno', 'chatbot', 'prompt_1', 'now', false);
        $this->settings()->set('Page Uno', 'chatbot', 'seq_2', 'b', true);
        $this->settings()->set('Page Uno', 'chatbot', 'price', 'a', true);
        // Two active rows of one field (another spelling of the page name): secret, also when the newer row is not.
        $row = PageSetting::where('key', 'price')->first()->getAttributes();
        DB::table('page_settings')->insert(['page_name' => 'PAGE UNO', 'value' => 'plain', 'is_secret' => false] + array_diff_key($row, ['id' => 1]));
        PageSettings::forget('Page Uno');

        $this->assertSame(['price', 'seq_2'], $this->secretOf('Page Uno'));
    }

    public function test_S_343_5_every_save_from_the_page_leaves_a_field_that_is_not_secret(): void
    {
        // The page takes the flag off by itself after these answers, so it must be true on the server.
        $start = function (): void {
            $this->settings()->set('Page Uno', 'chatbot', 'note', 'first');
            $this->settings()->set('Page Uno', 'chatbot', 'note', 'made-up', true);
            $this->assertSame(['note'], $this->secretOf('Page Uno'));
        };
        $cell = fn (string $v) => $this->postJson('/chatbot/cell', ['page_name' => 'Page Uno', 'key' => 'note', 'value' => $v])->assertOk();
        $cells = fn (string $v) => $this->postJson('/chatbot/cells', ['blanks_empty' => true, 'changes' => [['page_name' => 'Page Uno', 'key' => 'note', 'value' => $v]]])->assertOk();
        $saves = ['cell' => fn () => $cell('new'), 'cell, the same text' => fn () => $cell('made-up'), 'cell, cleared' => fn () => $cell(''),
            'cells' => fn () => $cells('new'), 'cells, the same text' => fn () => $cells('made-up'), 'cells, cleared' => fn () => $cells(''),
            'undo' => function () use ($cells) {
                $undo = $cells('new')->json('undo');
                $this->postJson('/chatbot/cells', ['blanks_empty' => true, 'changes' => $undo])->assertOk();
            },
            'restore' => fn () => $this->postJson('/chatbot/restore', ['id' => PageSetting::where('key', 'note')->where('is_secret', false)->orderByDesc('id')->value('id')])->assertOk()];
        foreach ($saves as $name => $save) {
            $start();
            $save();
            $this->assertSame([], array_filter($this->active('note'), fn ($r) => $r[1]), $name);
            $this->assertSame([], $this->secretOf('Page Uno'), $name);
            $this->settings()->pageQuery('Page Uno')->where('key', 'note')->delete();
            PageSettings::forget('Page Uno');
        }
    }

    public function test_S_343_3_a_group_value_is_saved_as_not_secret_also_when_the_field_is_secret_on_its_page(): void
    {
        $this->settings()->set('Page Uno', 'chatbot', 'note', 'made-up', true);
        $g = app(AdGroups::class)->save('Page Uno', null, 'G', ['111'], ['note' => 'own'], 1);
        $this->assertTrue($g['ok'], $g['error'] ?? '');
        $this->assertSame([['own', false]], $this->active('g1.note', 'adgroup'));
        $this->assertSame(['note'], $this->secretOf('Page Uno'));
    }

    // Item 3: ang listahan ng nakokopya

    public function test_S_343_3_the_list_of_fields_has_the_content_and_custom_fields_and_none_of_the_system_ones(): void
    {
        $this->postJson('/chatbot/column', ['name' => 'Promo Text'])->assertOk();
        $this->settings()->set('Page Uno', 'chatbot', 'supplier_note', 'x');
        $this->settings()->set('Page Uno', 'chatbot', 'shop_details', 'x');
        // Every key the code writes by itself, from its own lists and constants.
        $system = array_values(array_filter(array_map(fn ($k) => str_starts_with($k, 'chatbot.') ? substr($k, 8) : null, PageSettings::SYSTEM_KEYS)));
        $system = array_merge($system, ChatbotFields::RESERVED, array_map(fn ($f) => 'ai_' . $f, array_merge(ChatbotAiSettings::PAGE_FIELDS, ChatbotAiSettings::SITE_FIELDS)),
            ['problem_ack.x', 'failover.enabled', 'failover.rule.1', 'failover.new.1', \App\Services\Chatbot\Gateways::KEY, \App\Services\Chatbot\Gateways::ROUTE_KEY,
                \App\Services\Chatbot\ForbeastWatch::KEY, \App\Services\Chatbot\GatewayFailover::ALERT_KEY, \App\Services\Chatbot\PageRestriction::UNTIL_KEY, \App\Services\Chatbot\PageRestriction::BY_KEY]);
        // And the names of S-343.3: identity, connections, keys, ads and the group's own settings.
        $never = array_merge($system, ['flow', 'flow_id', 'shop_details', 'page_id', 'token', 'name', 'ads', 'mode', 'api_key', 'chat_key', 'note.with.dots']);
        foreach (array_unique($never) as $key) {
            DB::table('page_settings')->updateOrInsert(['page_name' => 'Page Uno', 'provider' => 'chatbot', 'key' => $key], ['value' => '1', 'is_secret' => false, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
        PageSettings::forget('Page Uno');

        $data = $this->list('?first=1');
        $this->assertNotEmpty(array_intersect(['restricted_until', 'restricted_by', 'auto_switch_alert', 'ai_anthropic_model', 'problem_ack.x'], array_column($data['columns'], 'key')), 'they do look like columns');
        $content = array_values(array_diff(array_keys(ChatbotFields::defaults()), ['flow']));
        $this->assertSame([...$content, 'promo_text'], array_slice($data['copy_fields'], 0, count($content) + 1));
        $this->assertSame(['supplier_note'], array_slice($data['copy_fields'], count($content) + 1), 'nothing else');
        $this->assertSame([], array_values(array_intersect($data['copy_fields'], $never)));
        $this->assertSame($data['copy_fields'], $this->list()['copy_fields']);
        // Every field on the list can be saved both on a page and in an ad group.
        foreach ($data['copy_fields'] as $key) $this->assertTrue(AdGroups::isValueKey($key), $key);
    }

    public function test_S_343_3_every_system_key_the_code_has_constants_for_is_refused(): void
    {
        foreach (array_merge(ChatbotAiSettings::PAGE_FIELDS, ChatbotAiSettings::SITE_FIELDS) as $f) $this->assertFalse(ChatbotFields::isCopyable('ai_' . $f), $f);
        // By itself too, without the list of columns (which already leaves some of these out).
        foreach ([...ChatbotFields::RESERVED, ...AdGroups::EXCLUDED, 'problem_ack.x', 'failover.enabled', 'api_key', 'key'] as $k) $this->assertFalse(ChatbotFields::isCopyable($k), $k);
        foreach (['price', 'item_name_in_jnt_dashboard', 'promo_text', 'seq_99', 'ai_notes', 'restricted_area', 'key_points', '123'] as $k) $this->assertTrue(ChatbotFields::isCopyable($k), $k . ' only looks like a system key');
    }

    // Item 5: pareho ang natitirang sagot at ang bilang ng query

    public function test_S_343_9_only_the_new_fields_differ_from_the_old_code_and_no_query_is_added(): void
    {
        $this->settings()->set('Page Uno', 'chatbot', 'price', '1', true);
        $this->settings()->set('Page Dos', 'chatbot', 'price', '2');
        app(AdGroups::class)->setMode('Page Dos', true);
        $run = function (\Closure $answer): array {
            Cache::flush();
            $this->app->forgetScopedInstances();
            $on = true;
            $sql = [];
            DB::listen(function ($e) use (&$sql, &$on) { if ($on) $sql[] = $e->sql; });
            $json = $answer()->getContent();
            $on = false;

            return [json_decode($json), $sql];
        };
        [$base, $baseSql] = $run(fn () => BaseChatbotData::data(app(ChatbotController::class)));
        [$now, $sql] = $run(fn () => app(ChatbotController::class)->data());

        $this->assertNotEmpty($sql);
        // Spec 377 reads its analysis row in the same settings query (one more provider and key in its IN lists), so the
        // lists are compared by shape.
        $shape = fn (array $q) => array_map(fn ($s) => preg_replace('/\(\?(?:, \?)*\)/', '(?)', $s), $q);
        $this->assertSame([], array_values(array_diff($shape($sql), $shape($baseSql))), 'every query is one the old code makes');
        $this->assertLessThanOrEqual(count($baseSql), count($sql));
        $this->assertSame([['price'], []], [collect($now->rows)->firstWhere('page', 'Page Uno')->secret, collect($now->rows)->firstWhere('page', 'Page Dos')->secret]);
        $this->assertContains('price', $now->copy_fields);
        unset($now->copy_fields, $now->promo_reanalyse); // spec 377: promo_reanalyse and each row's promo are new too
        foreach ($now->rows as $r) unset($r->secret, $r->promo);
        $this->assertSame(json_encode($base), json_encode($now), 'the rest is the same, in the same order');
    }

    // Item 4: ang marka

    /** @return array<string, array{0: string}> */
    public static function copies(): array
    {
        $out = ['exact' => [self::COPY], 'marker only' => [self::MARK], 'spaces' => ['   ' . self::COPY], 'new lines and a tab' => ["\n\r\n\t " . self::MARK],
            'no-break and other Unicode spaces' => ["\u{00A0}\u{3000}\u{2003}" . self::MARK], 'invisible characters' => ["\u{FEFF}\u{200B}\u{2060}" . self::MARK],
            'a mix' => ["\u{202A} \u{FE0F}\u{E0041}\u{1}\u{0301}\u{3164}" . self::MARK . ' hello'],
            // Rule b: anywhere, when "{" comes after it.
            'in the middle' => ['Hello ' . self::COPY], 'on a later line' => ["Hi\n" . self::COPY], 'after a quote' => ['"' . self::COPY], 'the second marker' => ['see ' . self::MARK . ' and ' . self::MARK . '{'],
            'invisible before the bracket' => ['Hello ' . self::MARK . " \u{202A}\u{FE0F}\u{E0041}\u{1}\n{"]];
        foreach ([0x202A, 0x2066, 0xFE0F, 0xE0041, 0x1, 0x115F, 0x1160, 0x3164, 0xFFA0, 0x0301] as $cp) $out[sprintf('U+%04X in front', $cp)] = [mb_chr($cp) . self::MARK];

        return $out;
    }

    /** @return array<string, array{0: string}> */
    public static function ordinary(): array
    {
        return ['in the middle' => ['Hello ' . self::MARK . ' there'], 'on a later line' => ["Hi\n" . self::MARK . "\n\nthere"], 'at the end' => ['Hello ' . self::MARK], 'other case' => [strtolower(self::COPY)],
            'cut marker' => [substr(self::MARK, 0, -1) . '{'], 'text before the bracket' => ['Hello ' . self::MARK . ' x {'], 'a bracket before it' => ['{ ' . self::MARK]];
    }

    /** @return array<string, array{0: string}> */
    public static function badBytes(): array
    {
        return ['in front' => ["\xFF" . self::MARK], 'a cut letter in front' => ["\xE2\x80" . self::MARK], 'half a pair in front' => ["\xED\xA0\x80 " . self::MARK], 'between' => ['Hello ' . self::MARK . "\xFF{"],
            'between, with invisible ones' => ['Hello ' . self::MARK . "\xE2\x80\u{202A}\xFF {"], 'after it' => [self::MARK . "\xFF"]];
    }

    #[DataProvider('copies')]
    public function test_S_343_8_a_value_that_starts_with_the_marker_is_refused_by_every_save(string $copy): void
    {
        $s = $this->settings();
        $s->set('Page Uno', 'chatbot', 'note', 'before');
        $g = app(AdGroups::class)->save('Page Uno', null, 'G', ['111'], ['note' => 'before'], 1)['id'];
        $count = PageSetting::count();
        $group = ['page' => 'Page Uno', 'id' => $g];

        $this->postJson('/chatbot/cell', ['page_name' => 'Page Uno', 'key' => 'note', 'value' => $copy])->assertStatus(422)->assertJson(['error' => ChatbotFields::COPY_ERROR]);
        $this->postJson('/chatbot/cells', ['blanks_empty' => true, 'changes' => [['page_name' => 'Page Uno', 'key' => 'price', 'value' => '5'], ['page_name' => 'Page Uno', 'key' => 'note', 'value' => $copy]]])
            ->assertStatus(422)->assertJsonPath('errors.0.error', ChatbotFields::COPY_ERROR);
        $this->postJson('/chatbot/ad-groups', $group + ['name' => 'G', 'ads' => '111', 'values' => ['note' => $copy]])->assertStatus(422);
        $this->postJson('/chatbot/ad-groups/value', $group + ['key' => 'note', 'value' => $copy])->assertStatus(422);
        $this->postJson('/chatbot/ad-groups/value', $group + ['values' => ['price' => '5', 'note' => $copy]])->assertStatus(422);
        foreach (['ai_local_model', 'ai_provider', 'ai_fallback', 'ai_local_timeout', 'flow_id'] as $key) {
            $this->postJson('/chatbot/ad-groups/value', $group + ['key' => $key, 'value' => $copy])->assertStatus(422);
        }
        // Page settings: the form and the cell, as a secret too.
        foreach ([false, true] as $secret) {
            $body = ['page_name' => 'Page Uno', 'provider' => ' Chatbot ', 'key' => 'note', 'value' => $copy] + ($secret ? ['is_secret' => '1'] : []);
            $this->post('/chatblast/page-settings', $body)->assertRedirect()->assertSessionHasErrors(['value' => ChatbotFields::COPY_ERROR]);
            $this->postJson('/chatblast/page-settings/cell', $body)->assertStatus(422)->assertJson(['error' => ChatbotFields::COPY_ERROR]);
        }
        $this->postJson('/chatblast/page-settings/cell', ['page_name' => 'Page Uno', 'provider' => 'adgroup', 'key' => 'g1.note', 'value' => $copy])->assertStatus(422);

        $this->assertSame($count, PageSetting::count(), 'nothing was written');
        $this->assertSame([['before', false]], $this->active('note'));
        $this->assertSame([['before', false]], $this->active('g' . $g . '.note', 'adgroup'));
    }

    #[DataProvider('copies')]
    public function test_S_343_8_an_old_version_that_starts_with_the_marker_cannot_be_restored(string $copy): void
    {
        $this->settings()->set('Page Uno', 'chatbot', 'note', 'now');
        $g = app(AdGroups::class)->save('Page Uno', null, 'G', ['111'], ['note' => 'now'], 1)['id'];
        $old = fn (string $provider, string $key) => DB::table('page_settings')->insertGetId(['page_name' => 'Page Uno', 'provider' => $provider, 'key' => $key, 'value' => $copy,
            'is_secret' => false, 'active' => false, 'created_at' => now(), 'updated_at' => now()]);

        $this->postJson('/chatbot/restore', ['id' => $old('chatbot', 'note')])->assertStatus(422)->assertJson(['error' => ChatbotFields::COPY_ERROR]);
        $this->postJson('/chatbot/ad-groups/restore', ['page' => 'Page Uno', 'setting' => $old('adgroup', 'g' . $g . '.note')])->assertStatus(422);
        $this->assertSame([['now', false]], $this->active('note'));
        $this->assertSame([['now', false]], $this->active('g' . $g . '.note', 'adgroup'));
    }

    private function api(string $value)
    {
        $this->settings()->set('Page Uno', 'forbeast', 'webhook_secret', self::API_SECRET, true, null, true);
        $body = json_encode(['values' => ['main_flow' => $value]]);
        $ts = time();

        return $this->call('PUT', '/api/gateway/pages/1001/values', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_GATEWAY_TIMESTAMP' => (string) $ts,
            'HTTP_X_GATEWAY_SIGNATURE' => 'sha256=' . hash_hmac('sha256', $ts . '.' . $body, self::API_SECRET), 'HTTP_X_FORBEAST_USER' => 'Made Up made@up.example.test'], $body);
    }

    private function transfer(string $value): array
    {
        return app(PageTransfers::class)->import('1001', 'values', [['key' => 'main_flow', 'value' => $value]], '77');
    }

    #[DataProvider('copies')]
    public function test_S_343_8_the_page_values_api_and_page_transfers_refuse_the_marker(string $copy): void
    {
        $this->assertSame(ChatbotFields::COPY_ERROR, $this->api($copy)->assertStatus(422)->json('errors.main_flow'));
        $res = $this->transfer($copy);
        $this->assertSame([422, ChatbotFields::COPY_ERROR], [$res['http'], $res['body']['errors']['main_flow'] ?? null]);
        $this->assertSame([], $this->active('main_flow'));
    }

    #[DataProvider('ordinary')]
    public function test_S_343_8_text_that_only_mentions_the_marker_later_still_saves_everywhere(string $text): void
    {
        $g = app(AdGroups::class)->save('Page Uno', null, 'G', ['111'], [], 1)['id'];
        $saves = [
            'cell' => fn () => $this->postJson('/chatbot/cell', ['page_name' => 'Page Uno', 'key' => 'main_flow', 'value' => $text])->assertOk(),
            'cells' => fn () => $this->postJson('/chatbot/cells', ['changes' => [['page_name' => 'Page Uno', 'key' => 'main_flow', 'value' => $text]]])->assertOk(),
            'form' => fn () => $this->post('/chatblast/page-settings', ['page_name' => 'Page Uno', 'provider' => 'chatbot', 'key' => 'main_flow', 'value' => $text])->assertSessionHasNoErrors(),
            'settings cell' => fn () => $this->postJson('/chatblast/page-settings/cell', ['page_name' => 'Page Uno', 'provider' => 'chatbot', 'key' => 'main_flow', 'value' => $text])->assertOk(),
            'api' => fn () => $this->api($text)->assertOk(),
            'transfer' => fn () => $this->assertSame(200, $this->transfer($text)['http']),
        ];
        foreach ($saves as $name => $save) {
            $save();
            $this->assertSame([[$text, false]], $this->active('main_flow'), $name);
            $id = PageSetting::where('key', 'main_flow')->where('active', true)->value('id');
            $this->settings()->set('Page Uno', 'chatbot', 'main_flow', 'between');
            $this->postJson('/chatbot/restore', ['id' => $id])->assertOk();
            $this->assertSame([[$text, false]], $this->active('main_flow'), $name . ', restored');
            $this->settings()->pageQuery('Page Uno')->where('key', 'main_flow')->delete();
            PageSettings::forget('Page Uno');
        }
        $this->postJson('/chatbot/ad-groups/value', ['page' => 'Page Uno', 'id' => $g, 'key' => 'main_flow', 'value' => $text])->assertOk();
        $this->assertSame([[$text, false]], $this->active('g' . $g . '.main_flow', 'adgroup'));
    }

    public function test_S_343_8_page_settings_takes_the_marker_for_other_providers_and_no_other_new_rule(): void
    {
        foreach (['/chatblast/page-settings' => 'note_a', '/chatblast/page-settings/cell' => 'note_b'] as $url => $key) {
            $this->post($url, ['page_name' => 'Page Uno', 'provider' => 'botcake', 'key' => $key, 'value' => self::COPY]);
            $this->assertSame([[self::COPY, false]], $this->active($key, 'botcake'), $url);
            // Values valueError refuses are still taken here, as before.
            $this->post($url, ['page_name' => 'Page Uno', 'provider' => 'chatbot', 'key' => 'picture', 'value' => 'not a link ' . $key]);
            $this->assertSame([['not a link ' . $key, false]], $this->active('picture'), $url);
        }
    }

    #[DataProvider('badBytes')]
    public function test_S_343_8_invalid_bytes_do_not_get_a_copy_past_any_save(string $copy): void
    {
        $this->settings()->set('Page Uno', 'chatbot', 'note', 'before');
        $g = app(AdGroups::class)->save('Page Uno', null, 'G', ['111'], ['note' => 'before'], 1)['id'];
        $old = fn (string $provider, string $key) => DB::table('page_settings')->insertGetId(['page_name' => 'Page Uno', 'provider' => $provider, 'key' => $key, 'value' => $copy,
            'is_secret' => false, 'active' => false, 'created_at' => now(), 'updated_at' => now()]);
        [$page, $group] = [$old('chatbot', 'note'), $old('adgroup', 'g' . $g . '.note')];
        $count = PageSetting::count();
        // Sent as forms: a JSON request with invalid bytes does not arrive at all.
        $json = ['Accept' => 'application/json'];
        $this->post('/chatbot/cell', ['page_name' => 'Page Uno', 'key' => 'note', 'value' => $copy], $json)->assertStatus(422)->assertJson(['error' => ChatbotFields::COPY_ERROR]);
        $this->post('/chatbot/cells', ['changes' => [['page_name' => 'Page Uno', 'key' => 'note', 'value' => $copy]]], $json)->assertStatus(422);
        $this->post('/chatbot/ad-groups', ['page' => 'Page Uno', 'id' => $g, 'name' => 'G', 'ads' => '111', 'values' => ['note' => $copy]], $json)->assertStatus(422);
        $this->post('/chatbot/ad-groups/value', ['page' => 'Page Uno', 'id' => $g, 'key' => 'note', 'value' => $copy], $json)->assertStatus(422);
        $this->post('/chatbot/ad-groups/value', ['page' => 'Page Uno', 'id' => $g, 'values' => ['note' => $copy]], $json)->assertStatus(422);
        $this->post('/chatblast/page-settings', ['page_name' => 'Page Uno', 'provider' => 'chatbot', 'key' => 'note', 'value' => $copy])->assertSessionHasErrors(['value' => ChatbotFields::COPY_ERROR]);
        $this->post('/chatblast/page-settings/cell', ['page_name' => 'Page Uno', 'provider' => 'chatbot', 'key' => 'note', 'value' => $copy], $json)->assertStatus(422);
        $this->postJson('/chatbot/restore', ['id' => $page])->assertStatus(422);
        $this->postJson('/chatbot/ad-groups/restore', ['page' => 'Page Uno', 'setting' => $group])->assertStatus(422);
        $this->assertSame(422, $this->transfer($copy)['http']);
        $this->assertSame($count, PageSetting::count(), 'nothing was written');
        $this->assertSame([[['before', false]], [['before', false]]], [$this->active('note'), $this->active('g' . $g . '.note', 'adgroup')]);
    }

    public function test_S_343_8_text_with_invalid_bytes_and_only_a_mention_is_not_a_copy(): void
    {
        // U+2800 is not on the list. (Laravel takes it off the start of an input, so a save sees only the marker, and refuses it.)
        $this->assertFalse(ChatbotFields::isCopy("\u{2800}" . self::MARK));
        $this->postJson('/chatbot/cell', ['page_name' => 'Page Uno', 'key' => 'main_flow', 'value' => "\u{2800}" . self::MARK])->assertStatus(422);
        foreach (["Hello \xFF" . self::MARK, "\xE2H" . self::MARK, "\xF0\x9F\x98X " . self::MARK . ' y', 'a ' . self::MARK . "\xFFx{", "[[CHATBOT\xFF-VALUES-COPY]]{"] as $text) {
            $this->assertFalse(ChatbotFields::isCopy($text), bin2hex($text));
        }
        foreach ([0x3F, 0x21] as $setting) {
            mb_substitute_character($setting);
            ChatbotFields::isCopy("\xFF" . self::MARK);
            $after = mb_substitute_character();
            mb_substitute_character(0x3F);
            $this->assertSame($setting, $after, 'the setting of mbstring is as it was');
        }
    }

    /** @return array<string, array{0: string, 1: bool}> */
    public static function longValues(): array
    {
        $n = 1000000;

        return [
            'all invisible in front' => [str_repeat("\u{200B}", $n) . self::MARK, true], 'invisible, then a letter' => [str_repeat("\u{0301}", $n) . 'x' . self::MARK, false],
            'all invisible between' => ['x' . self::MARK . str_repeat("\u{202A}", $n) . '{', true], 'invisible between, then a letter' => ['x' . self::MARK . str_repeat("\u{202A}", $n) . 'y{', false],
            'many markers and one bracket' => ['x' . str_repeat(self::MARK, 100000) . 'y{', false], 'many markers with invisible ones and no bracket' => ['x' . str_repeat(self::MARK . "\u{200B}\u{FE0F} ", 60000), false],
            'many markers and brackets' => ['x' . str_repeat(self::MARK . "\u{200B}y{", 60000), false], 'many invalid bytes' => ['x' . self::MARK . str_repeat("\xFF", 3 * $n) . 'y{', false],
            'many letters between' => ['x' . str_repeat(self::MARK . str_repeat('y', 500), 4000) . '{', false],
        ];
    }

    #[DataProvider('longValues')]
    public function test_S_343_8_a_long_value_is_checked_fast(string $value, bool $copy): void
    {
        ChatbotFields::isCopy(' ' . self::MARK); // the regex is compiled
        $start = hrtime(true);
        $this->assertSame($copy, ChatbotFields::isCopy($value));
        $this->assertLessThan(1500, (hrtime(true) - $start) / 1e6, strlen($value) . ' bytes');
    }

    /** The two rules written another way, with PHP's own Unicode (older than the fixed list, so only for characters that both know). */
    private static function reference(string $value): bool
    {
        $was = mb_substitute_character();
        mb_substitute_character('none');
        $text = mb_scrub(str_replace(self::MARK, "\u{E000}", $value), 'UTF-8');
        mb_substitute_character($was);
        $unseen = '[\s\p{Z}\p{Cc}\p{Cf}\p{M}\x{115F}\x{1160}\x{3164}\x{FFA0}]*';

        return preg_match('/^' . $unseen . '\x{E000}|\x{E000}' . $unseen . '\{/u', $text) === 1;
    }

    /** ChatbotFields::valueError() of the base (e6a12a31), unchanged. */
    private static function baseValueError(string $key, string $value, array $schemes = ['http', 'https']): ?string
    {
        if ($key === ShopDetails::KEY) return ShopDetails::READ_ONLY;
        if (mb_strlen($value) > ChatbotFields::MAX_VALUE) return 'At most ' . ChatbotFields::MAX_VALUE . ' characters.';
        if (strlen($value) > ChatbotFields::MAX_BYTES) return 'Too long: at most ' . ChatbotFields::MAX_BYTES . ' bytes. Accented letters and emoji take 2 to 4 bytes each.';
        if ($value !== '' && ChatbotFields::kind($key) === 'image' && !(filter_var($value, FILTER_VALIDATE_URL) && in_array(strtolower((string) parse_url($value, PHP_URL_SCHEME)), $schemes, true))) {
            return 'Use an image link that starts with ' . implode(' or ', array_map(fn ($s) => $s . '://', $schemes)) . '.';
        }

        return null;
    }

    public function test_S_343_8_every_value_that_is_not_the_marker_gets_the_same_answer_as_before(): void
    {
        $values = ['', ' ', '0', '499', 'Hi', "Hi\nthere\t\"x\"", "Ñandú \u{1F600}", 'https://a.example.test/1.jpg', 'http://a.example.test/1.jpg', 'ftp://a/1', 'not a link', 'javascript:alert(1)',
            str_repeat('a', ChatbotFields::MAX_VALUE), str_repeat('a', ChatbotFields::MAX_VALUE + 1), str_repeat('ñ', 30000), str_repeat('ñ', 30001), "\xFF\xFE bad bytes", "\0", '{', "\u{202A}{", "\u{FE0F}",
            '[[', '[[CHATBOT-VALUES-COPY]', '[CHATBOT-VALUES-COPY]]', '[[CHATBOT-VALUES-COPY]{', str_repeat('[[CHATBOT-', 500), 'https://a.example.test/' . self::MARK];
        foreach ([self::ordinary(), self::copies(), self::badBytes()] as $list) foreach ($list as [$v]) $values[] = $v;
        mt_srand(343);
        $bits = ['[[', ']]', 'CHATBOT', '-VALUES-', 'COPY', self::MARK, self::MARK, ' ', "\n", "\t", "\u{00A0}", "\u{FEFF}", "\u{202A}", "\u{FE0F}", "\u{E0041}", "\u{1}", "\u{3164}", "\0", 'a', 'ñ', "\u{1F600}", '"', '{', '{', "\xC3", "\xE2\x80", 'https://x.example.test/'];
        for ($i = 0; $i < 4000; $i++) {
            $v = '';
            for ($n = mt_rand(1, 8); $n > 0; $n--) $v .= $bits[mt_rand(0, count($bits) - 1)];
            $values[] = $v;
        }
        [$noMarker, $mention, $refused] = [0, 0, 0];
        foreach ($values as $v) {
            $marker = str_contains($v, self::MARK);
            $copy = $marker && self::reference($v);
            foreach (['price', 'prompt_1', 'picture', 'seq_img_3', 'after_order_img_1', 'note', 'flow', 'shop_details'] as $key) {
                foreach ([['http', 'https'], ['https']] as $schemes) {
                    $now = ChatbotFields::valueError($key, $v, $schemes);
                    $want = $copy && $key !== 'shop_details' ? ChatbotFields::COPY_ERROR : self::baseValueError($key, $v, $schemes);
                    $this->assertSame($want, $now, $key . ': ' . bin2hex(substr($v, 0, 80)));
                }
            }
            if (!$marker) $noMarker++; elseif ($copy) $refused++; else $mention++;
        }
        $this->assertGreaterThan(1500, $noMarker);
        $this->assertGreaterThan(300, $mention);
        $this->assertGreaterThan(500, $refused);
    }
}
