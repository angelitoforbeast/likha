<?php

namespace Tests\Feature\CPP;

use App\Services\Chatbot\AdGroups;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Chatblast\ChatblastTestCase;

/**
 * Spec 388 S-388.A.5: the site's own /ads_manager/cpp page and /ads_manager/cpp/data answer exactly as before the signed
 * CPP read, for a CEO and a marketer. fixtures/388-pin.json is what the page of af861555 (before spec 388) answered for
 * the rows below: the status, every view value and the HTML (CSRF token blanked). Record it again only on a base
 * commit, with CPP_PIN_RECORD=1.
 *
 * /ads_manager/cpp/data has no controller method on af861555 (route-allow-381: dead route); it is pinned as it is.
 */
class CppPagePin388Test extends ChatblastTestCase
{
    private const FIXTURE = __DIR__ . '/fixtures/388-pin.json';

    protected function setUp(): void
    {
        parent::setUp();
        Schema::table('macro_output', function (Blueprint $t) {
            $t->string('TIMESTAMP')->nullable();
            $t->string('STATUS')->nullable();
            if (!Schema::hasColumn('macro_output', 'botcake_ad_id')) $t->string('botcake_ad_id', 64)->nullable();
        });
        Schema::create('ads_manager_reports', function (Blueprint $t) {
            $t->id();
            $t->date('day')->nullable();
            $t->string('page_name');
            $t->string('campaign_id')->nullable();
            $t->string('ad_set_id')->nullable();
            $t->string('ad_id')->nullable();
            $t->decimal('amount_spent_php', 12, 2)->nullable();
            $t->bigInteger('messaging_conversations_started')->nullable();
            $t->bigInteger('impressions')->nullable();
            $t->timestamps();
        });
        Artisan::call('migrate', ['--path' => ['database/migrations/2026_10_23_100000_create_chatbot_tables.php']]);
        $this->travelTo(Carbon::parse('2026-12-07 15:00:00', 'Asia/Manila'));

        $g = app(AdGroups::class);
        $g->setMode('Shop Ad', true);
        $g->save('Shop Ad', null, 'TRIPOD', ['a1'], []);

        $rows = [
            // page, day, ad, spend, messages, impressions
            ['Shop A', '2026-12-01', 'x1', 120.5, 12, 3400],
            ['Shop A', '2026-12-02', 'x1', 80, 0, 0],
            ['Shop A', '2026-12-05', 'x2', 0, 4, 900],
            ['shop  b', '2026-12-02', 'y1', 300.25, 30, 12000],
            ['Shop B', '2026-12-03', 'y1', 99.99, 9, 4500],
            ['Shop Ad', '2026-12-04', 'a1', 60, 6, 2000],
            ['Shop Ad', '2026-12-04', 'zz', 15, 1, 300],
            ['Shop A', '2026-11-20', 'x1', 999, 99, 9999], // outside the range
        ];
        foreach ($rows as [$page, $day, $ad, $php, $msgs, $imps]) {
            DB::table('ads_manager_reports')->insert(['day' => $day, 'page_name' => $page, 'ad_id' => $ad, 'amount_spent_php' => $php,
                'messaging_conversations_started' => $msgs, 'impressions' => $imps, 'created_at' => $day . ' 08:00:00', 'updated_at' => $day . ' 21:10:00']);
        }
        $orders = [
            // page, day, time, status, item, cod, ad
            ['Shop A', '2026-12-01', '09:15', 'PROCEED', 'Tripod', '499', null],
            ['Shop A', '2026-12-01', '10:40', 'CANNOT PROCEED', 'Tripod', '499', null],
            ['Shop A', '2026-12-01', '11:00', 'PROCEED', 'Ring Light', '₱699.00', null],
            ['Shop A', '2026-12-02', '13:05', 'PROCEED', 'Ring Light', '699', null],
            ['Shop A', '2026-12-06', '18:30', 'PROCEED', 'Tripod', '499', null], // a day with orders and no spend
            ['Shop B', '2026-12-02', '08:00', 'PROCEED', 'Lamp', '350', null],
            ['Shop B', '2026-12-02', '08:30', 'PROCEED', 'Lamp', '350', null],
            ['Shop B', '2026-12-03', '20:45', 'CANNOT PROCEED', 'Fan', '899', null],
            ['Shop Ad', '2026-12-04', '12:00', 'PROCEED', 'Tripod', '499', 'a1'],
            ['Shop Ad', '2026-12-04', '12:30', 'PROCEED', 'Tripod', '499', 'b9'],
            ['Shop C', '2026-12-03', '07:00', 'PROCEED', 'Mug', '199', null], // orders only
        ];
        foreach ($orders as [$page, $day, $time, $status, $item, $cod, $ad]) {
            DB::table('macro_output')->insert(['PAGE' => $page, 'TIMESTAMP' => $time . ' ' . date('d-m-Y', strtotime($day)), 'ts_date' => $day,
                'STATUS' => $status, 'ITEM_NAME' => $item, 'COD' => $cod, 'botcake_ad_id' => $ad]);
        }
    }

    private function answers(): array
    {
        $out = [];
        foreach (['CEO' => 'ceo@example.test', 'Marketing Staff 1' => 'marketing@example.test'] as $role => $email) {
            $this->actingAs($this->user($role, $email));
            foreach (['/ads_manager/cpp?start=2026-12-01&end=2026-12-07', '/ads_manager/cpp?start=2026-12-07&end=2026-12-01&pages=Shop%20A',
                '/ads_manager/cpp', '/ads_manager/cpp/data?start=2026-12-01&end=2026-12-07'] as $url) {
                $r = $this->get($url);
                $one = ['status' => $r->status()];
                if ($r->status() === 200 && $r->original instanceof \Illuminate\View\View) {
                    $data = $r->original->getData();
                    foreach (['matrix', 'allDates', 'start', 'end', 'selectedPages', 'adGroupRows', 'freshness', 'daysRunning', 'pageLinks'] as $key) {
                        $one['view'][$key] = $data[$key] ?? null;
                    }
                    $html = preg_replace(['/(name="csrf-token" content=")[^"]*/', '/(name="_token" value=")[^"]*/', '/("_token":")[^"]*/'], '$1', $r->getContent());
                    $one['html_sha256'] = hash('sha256', $html);
                }
                $out[$role . ' ' . $url] = $one;
            }
        }

        return json_decode(json_encode($out, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), true);
    }

    public function test_S_388_A_5_the_cpp_page_and_its_data_route_answer_exactly_as_before_for_a_ceo_and_a_marketer(): void
    {
        $now = $this->answers();
        if (getenv('CPP_PIN_RECORD') === '1') {
            file_put_contents(self::FIXTURE, json_encode($now, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION) . "\n");
        }
        $base = json_decode((string) file_get_contents(self::FIXTURE), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(200, $base['CEO /ads_manager/cpp?start=2026-12-01&end=2026-12-07']['status'], 'the fixture holds a drawn page');
        $this->assertNotEmpty($base['CEO /ads_manager/cpp?start=2026-12-01&end=2026-12-07']['view']['matrix']);
        $this->assertSame($base, $now);
    }
}
