<?php

namespace Tests\Feature\Meta;

use App\Http\Controllers\MetaCallbackController;
use Illuminate\Support\Facades\DB;

/**
 * Spec 454 amendment 1: the privacy policy, terms, data deletion instructions and a deletion request's status are the
 * server's Meta app's pages: shown only when the server has a Meta app (404 otherwise), with the real text (Incepxion
 * Services Inc., admin@incepxion.com, Amazon Web Services), no placeholder.
 */
class MetaLegalPagesTest extends MetaTestCase
{
    private const CODE = '0123456789abcdef0123';

    private const PAGES = ['/privacy', '/terms', '/data-deletion'];

    private function deletionRow(): void
    {
        DB::table('app_settings')->insert(['key' => MetaCallbackController::DELETION_PREFIX . self::CODE,
            'value' => json_encode(['at' => '2026-12-22T07:00:00+00:00', 'pages' => 1]), 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_S_454_A1_1_no_meta_app_no_pages(): void
    {
        $this->metaApp(false);
        $this->deletionRow();
        foreach (self::PAGES as $uri) $this->get($uri)->assertNotFound();
        $this->get('/meta/data-deletion/' . self::CODE)->assertNotFound();
    }

    public function test_S_454_A1_2_with_the_app_the_pages_show_the_real_text(): void
    {
        $this->metaApp();
        foreach (self::PAGES as $uri) {
            $this->get($uri)->assertOk()->assertSee('Incepxion Services Inc.')->assertSee('admin@incepxion.com')
                ->assertDontSee('Placeholder')->assertDontSee('placeholder')->assertDontSee('Forbeast')->assertDontSee('LIKHA DIGITAL')
                ->assertDontSee('hello@forbeast.app')->assertDontSee('Cloudflare')->assertSee(config('app.name'));
        }
        $this->get('/privacy')->assertSee('Amazon Web Services')->assertSee('Privacy Policy')->assertSee('Data Privacy Act')
            ->assertSee('pages_manage_engagement')->assertSee('business_management')->assertSee('Anthropic')->assertSee('DeepSeek')
            ->assertSee('Data deletion', false);
        $this->get('/terms')->assertSee('Terms of Service')->assertSee('Amazon Web Services');
        $this->get('/data-deletion')->assertSee('Amazon Web Services')->assertSee('Data deletion')->assertSee('confirmation code');
    }

    public function test_S_454_A1_3_the_status_page_shows_only_with_the_app(): void
    {
        $this->metaApp();
        $this->deletionRow();
        $this->get('/meta/data-deletion/' . self::CODE)->assertOk()->assertSee(self::CODE)->assertSee('carried out')
            ->assertSee('Incepxion Services Inc.')->assertDontSee('Placeholder');
        $this->get('/meta/data-deletion/abcdefabcdefabcdef01')->assertNotFound();
    }

    public function test_S_454_A1_4_the_callbacks_keep_their_answers_without_the_app(): void
    {
        $this->metaApp(false);
        $this->post('/api/meta/data-deletion', ['signed_request' => 'x.y'])->assertForbidden();
        $this->post('/api/meta/deauthorize', ['signed_request' => 'x.y'])->assertForbidden();
    }
}
