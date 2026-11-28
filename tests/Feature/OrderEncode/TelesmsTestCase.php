<?php

namespace Tests\Feature\OrderEncode;

use App\Jobs\SendOrderToTelesms;
use App\Models\MacroOutput;
use App\Services\OrderEncode\TelesmsOrders;
use App\Services\PageSettings;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 314: ang base ng mga test ng padala sa TeleSMS (POST /api/v1/voice-notices/orders). Fake na TeleSMS
 * (Http::fake, walang totoong tawag), tunay na FlowEngine para sa Upload to macro, at ang job ay pinapatakbo ng test.
 */
abstract class TelesmsTestCase extends UploadEncodeTestCase
{
    protected const URL = 'https://telesms.example.test';
    protected const KEY = 'tsk_test_order_feed_key_0000';
    protected const POST_URL = 'https://telesms.example.test/api/v1/voice-notices/orders';

    /** @var array<int, array{0: int, 1: array}> ang mga sagot ng fake na TeleSMS, sunod-sunod; ang huli ay inuulit; 0 = timeout */
    protected array $answers = [];
    /** @var array<int, Request> */
    protected array $seen = [];
    /** @var array<int, int> */
    private array $ran = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['ITEM_NAME' => 'string', 'COD' => 'string'] as $c => $type) {
            if (!Schema::hasColumn('macro_output', $c)) Schema::table('macro_output', fn (Blueprint $t) => $t->string($c)->nullable());
        }
        Artisan::call('migrate', ['--path' => ['database/migrations/2026_11_28_100000_create_macro_output_telesms_table.php']]);
        Carbon::setTestNow(Carbon::parse('2026-10-23 10:20:00', 'Asia/Manila'));
        Queue::fake([\App\Jobs\EncodeOrder::class, \App\Jobs\ResumeChatbotAi::class, \App\Jobs\RunSpotAstra::class, \App\Jobs\RunEncodeAstra::class, SendOrderToTelesms::class]);
        config([
            'app.url' => 'https://likha.example.test',
            'services.telesms.url' => self::URL, 'services.telesms.order_feed_key' => self::KEY,
            'telesms.order_feed.since' => '2026-01-01T00:00:00+08:00',
        ]);
        $this->turn(self::PAGE, 'on');
        $this->fields()->set('PHONE', '0918 111 2222');
        $this->fields()->set('CXD', $this->details());
        $this->answers = [[202, ['status' => 'accepted', 'id' => 55]]];
        Cache::flush();
        $this->fakeTelesms();
    }

    private function fakeTelesms(): void
    {
        Http::fake(['telesms.example.test/*' => fn (Request $r) => $this->answer($r)]);
    }

    /** A new fake OpenAI swaps the whole HTTP factory: the fake TeleSMS is put back on it. */
    protected function gpt(array $answers = []): void
    {
        parent::gpt($answers);
        $this->fakeTelesms();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function turn(string $page, string $value): void
    {
        app(PageSettings::class)->set($page, 'telesms', 'order_calls', $value);
    }

    private function answer(Request $r)
    {
        $this->seen[] = $r;
        $a = count($this->answers) > 1 ? array_shift($this->answers) : $this->answers[0];
        if ($a[0] === 0) throw new ConnectionException('timed out');

        return Http::response($a[1], $a[0]);
    }

    /** Pinapatakbo ang mga naka-queue na job na hindi pa napapatakbo. @return array<int, SendOrderToTelesms> ang mga ibinalik (retry) */
    protected function sendJobs(): array
    {
        // A job can push the next one (spec 319: the backstop releases the order to a send job), so until none is new.
        $released = [];
        do {
            $ran = 0;
            foreach (Queue::pushed(SendOrderToTelesms::class) as $job) {
                if (in_array(spl_object_id($job), $this->ran, true)) continue;
                $this->ran[] = spl_object_id($job);
                $ran++;
                $job->withFakeQueueInteractions()->handle(app(TelesmsOrders::class));
                if ($job->job->isReleased()) $released[] = $job;
            }
        } while ($ran > 0);

        return $released;
    }

    /** @return array<int, Request> ang mga POST sa TeleSMS */
    protected function posts(): array
    {
        return array_values(array_filter($this->seen, fn (Request $r) => $r->method() === 'POST'));
    }

    /** Isang bagong row ng order (gaya ng gawa ng isang daan), saka ang queue ng TeleSMS. */
    protected function newOrder(array $over = []): MacroOutput
    {
        $row = MacroOutput::create($over + ['TIMESTAMP' => '10:15 23-10-2026', 'ts_date' => '2026-10-23', 'PAGE' => self::PAGE, 'fb_name' => 'Ana FB',
            'FULL NAME' => 'Ana Cruz', 'PHONE NUMBER' => '9171234567', 'ITEM_NAME' => 'Slim Tea', 'COD' => '998', 'STATUS' => null]);
        app(TelesmsOrders::class)->queue($row);

        return $row;
    }

    protected function state(MacroOutput $row): ?string
    {
        return TelesmsOrders::state((int) $row->id);
    }
}
