<?php

namespace Tests\Feature\Org389;

use App\Services\PageSettings;
use App\Support\Company;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/Org389TestCase.php';

/**
 * Spec 421: the bot's copies of /chatbot/pages read and write through the signed identity route
 * /api/gateway/site/identity/page-settings/{action}, as the site user: the same API as the site's own screens, with the
 * person's company (and team) pages only. Answers are 200 {status, body}.
 */
class PageSettingsIdentity421Test extends Org389TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => [
            'database/migrations/2026_11_03_100000_add_replaced_by_to_page_settings.php',
            'database/migrations/2026_11_12_100000_add_source_to_page_settings.php',
        ]]);
        $this->fbPage('Luna Skin', '5001', 'likha');
        $this->fbPage('Sol Shop', '6001', 'incepxion');
        foreach (['Luna Skin', 'Sol Shop'] as $p) {
            DB::table('page_settings')->insert(['page_name' => $p, 'provider' => 'botcake', 'key' => 'token', 'value' => 'tok-421-' . $p,
                'is_secret' => true, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
        Company::as('likha', fn () => app(PageSettings::class)->set('Luna Skin', 'chatbot', 'main_flow', 'Hello po {name}!'));
        Company::as('incepxion', fn () => app(PageSettings::class)->set('Sol Shop', 'chatbot', 'main_flow', 'Sol text'));
    }

    private function ps(string $method, string $action, array $params, $actor): array
    {
        $path = 'page-settings/' . $action;
        if ($method === 'GET' && $params) $path .= '?' . \App\Services\SiteRead\SiteReadSigning::canonical(http_build_query($params, '', '&', PHP_QUERY_RFC3986))[0];
        $r = $this->api($method, $path, $method === 'GET' ? null : $params, $actor);
        $this->assertSame(200, $r->status(), $r->getContent());

        return $r->json();
    }

    public function test_the_bot_reads_and_saves_the_actors_own_company_pages_only(): void
    {
        $ceo = $this->person('likha', 'CEO');

        $list = $this->ps('GET', 'list', [], $ceo);
        $this->assertSame(200, $list['status']);
        $this->assertSame(['Luna Skin'], array_column($list['body']['pages'], 'page'));
        $this->assertStringNotContainsString('tok-421', json_encode($list));

        $page = $this->ps('GET', 'page', ['page' => '5001'], $ceo);
        $this->assertSame(200, $page['status']);
        $this->assertSame('Luna Skin', $page['body']['page']['page']);
        $this->assertSame('Hello po {name}!', collect($page['body']['fields'])->firstWhere('key', 'main_flow')['value']);

        $saved = $this->ps('POST', 'save', ['page' => '5001', 'changes' => ['main_flow' => ['value' => 'Bago po {name}!', 'was' => 'Hello po {name}!']]], $ceo);
        $this->assertSame(200, $saved['status']);
        $this->assertSame(1, $saved['body']['saved']);
        $row = DB::table('page_settings')->where('page_name', 'Luna Skin')->where('key', 'main_flow')->where('active', true)->first();
        $this->assertSame('Bago po {name}!', $row->value);
        $this->assertSame($ceo->id, (int) $row->created_by);

        // Another company's page is not there, by ID or name.
        $this->assertSame(404, $this->ps('GET', 'page', ['page' => '6001'], $ceo)['status']);
        $this->assertSame(404, $this->ps('GET', 'values', ['page' => 'Sol Shop'], $ceo)['status']);
        $this->assertSame(404, $this->ps('GET', 'nope', [], $ceo)['status']);
    }

    public function test_generate_runs_through_the_bot_and_its_result_is_read_by_the_same_person_only(): void
    {
        $this->app->instance(\App\Services\Chatbot\PageGenerateAi::class, new class extends \App\Services\Chatbot\PageGenerateAi {
            public function __construct()
            {
            }

            public function choice(string $page): array
            {
                return ['openai', 'gpt-4.1-mini'];
            }

            public function ask(string $page, string $system, string $user): array
            {
                preg_match_all('/^- ([a-z0-9_]+):/m', explode('Pictures to word:', $user)[0], $m);

                return ['ok' => true, 'provider' => 'openai', 'model' => 'gpt-4.1-mini', 'tokens_in' => 100, 'tokens_out' => 200,
                    'answer' => ['texts' => array_fill_keys($m[1], 'Bago {name}'), 'images' => []]];
            }
        });
        config(['services.image_host.key' => null]);
        $ceo = $this->person('likha', 'CEO');
        $form = ['product_name' => 'Luna Serum', 'prices' => [['label' => '1 bottle', 'price' => '399']], 'language' => 'Taglish'];

        $start = $this->ps('POST', 'generate', ['page' => '5001', 'form' => $form], $ceo);
        $this->assertSame(200, $start['status']);
        $token = $start['body']['token'];
        $done = $this->ps('GET', 'generate-status', ['token' => $token], $ceo);
        $this->assertSame('done', $done['body']['state']);
        $main = collect($done['body']['fields'])->firstWhere('key', 'main_flow');
        $this->assertSame(['Hello po {name}!', 'Bago {name}'], [$main['was'], $main['new']]);
        $this->assertSame('Not uploaded: Image Host key missing', collect($done['body']['fields'])->firstWhere('key', 'picture')['error']);
        // Not saved; another person (even of the same company) cannot read it.
        $this->assertSame('Hello po {name}!', DB::table('page_settings')->where('page_name', 'Luna Skin')->where('key', 'main_flow')->where('active', true)->value('value'));
        $this->assertSame(404, $this->ps('GET', 'generate-status', ['token' => $token], $this->person('likha', 'CEO', 'ceo2@example.test'))['status']);
        // Another company's page: not there.
        $this->assertSame(404, $this->ps('POST', 'generate', ['page' => '6001', 'form' => $form], $ceo)['status']);
    }

    public function test_a_role_without_the_screen_gets_403_in_the_envelope(): void
    {
        $enc = $this->person('likha', 'Data Encoder');
        $this->assertSame(403, $this->ps('GET', 'list', [], $enc)['status']);
    }
}
