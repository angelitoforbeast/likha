<?php

namespace Tests\Feature\Chatblast;

use App\Services\PageSettings;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/**
 * Spec 433, the server side of "Use a link": the one Save of Page settings (/chatbot/pages-api/save, which the bot
 * also calls) refuses an image field that is not an http(s) link however it is sent, keeps a good link as it does an
 * uploaded one, and the field's History shows it like any other change.
 */
class ReplaceImageLink433Test extends ChatblastTestCase
{
    private const ERROR = 'Use an image link that starts with http:// or https://.';

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::fake();
        Artisan::call('migrate', ['--path' => ['database/migrations/2026_10_20_100000_create_botcake_chats_table.php']]);
        $this->page('Page Uno', '1001');
        app(PageSettings::class)->set('Page Uno', 'chatbot', 'picture', 'https://botcake.pro/i/old.png');
    }

    private function save(string $key, string $value, string $was = '')
    {
        return $this->postJson('/chatbot/pages-api/save', ['page' => '1001', 'changes' => [$key => ['value' => $value, 'was' => $was]], 'force' => false]);
    }

    public function test_433_4_a_bad_image_link_sent_straight_to_the_save_api_is_refused_and_nothing_changes(): void
    {
        $this->actingAs($this->user());
        foreach (['picture' => 'https://botcake.pro/i/old.png', 'seq_img_2' => '', 'after_order_img_1' => ''] as $key => $was) {
            foreach (['javascript:alert(1)//.png', 'data:image/png;base64,iVBORw0KGgo=', 'just some text', 'ftp://img.example/x.png', 'img.example/x.png'] as $bad) {
                $this->save($key, $bad, $was)->assertStatus(422)->assertJsonPath('errors.0.key', $key)->assertJsonPath('errors.0.error', self::ERROR);
            }
        }
        $s = app(PageSettings::class);
        $this->assertSame('https://botcake.pro/i/old.png', $s->get('Page Uno', 'chatbot', 'picture'));
        $this->assertNull($s->get('Page Uno', 'chatbot', 'seq_img_2'));
        $this->assertNull($s->get('Page Uno', 'chatbot', 'after_order_img_1'));
    }

    public function test_433_2_and_433_6_a_good_link_saves_like_an_upload_and_history_shows_it(): void
    {
        $this->actingAs($ceo = $this->user());
        $this->save('picture', 'https://img.example/new.jpg', 'https://botcake.pro/i/old.png')->assertOk()->assertJsonPath('saved', 1);
        $this->save('seq_img_2', 'https://botcake.pro/i/abc123.png')->assertOk()->assertJsonPath('saved', 1);
        $s = app(PageSettings::class);
        $this->assertSame('https://img.example/new.jpg', $s->get('Page Uno', 'chatbot', 'picture'));
        $this->assertSame('https://botcake.pro/i/abc123.png', $s->get('Page Uno', 'chatbot', 'seq_img_2'));

        $hist = $this->getJson('/chatbot/pages-api/history?page=1001&key=picture')->assertOk()->json('versions');
        $this->assertSame(['https://img.example/new.jpg', 'https://botcake.pro/i/old.png'], array_column($hist, 'value'));
        $hist = $this->getJson('/chatbot/pages-api/history?page=1001&key=seq_img_2')->assertOk()->json('versions');
        $this->assertSame(['https://botcake.pro/i/abc123.png'], array_column($hist, 'value'));
    }
}
