<?php

namespace Tests\Feature\Meta;

use App\Services\PageSettings;
use Illuminate\Support\Facades\Artisan;
use Tests\Feature\Chatblast\ChatblastTestCase;
use Tests\Feature\Chatblast\ReplyLifeSetup;

/**
 * Spec 454: the server's own Meta app in tests. Fake HTTP only (Http::fake for graph.facebook.com); no real Meta call.
 * metaApp() turns the server's app on; metaPage() connects a page to it as the connect flow does (rows only).
 */
abstract class MetaTestCase extends ChatblastTestCase
{
    use ReplyLifeSetup;

    protected const APP_ID = '987654321012345';
    protected const SECRET = 'meta-app-secret-test-5t6y7u8i';
    protected const VERIFY = 'meta-verify-token-test-1q2w';
    protected const GRAPH = 'https://graph.facebook.com/v26.0/';
    protected const PAGE_TOKEN = 'EAAPageTokenUnoTest1234567890';
    protected const PSID = '6012345678901234';

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrateReplies();
        Artisan::call('migrate', ['--path' => ['database/migrations/2026_11_12_100000_add_source_to_page_settings.php']]);
        config(['services.chatbot.replies_enabled' => true]);
        // No real call to Meta: a test fakes what it needs; anything else fails as a network error would.
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        // The saved-rows marker of part E in a file of this test only (parallel test processes share storage/).
        $this->marker = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'meta-app-rows-' . bin2hex(random_bytes(6));
        config(['services.meta_app.rows_marker' => $this->marker]);
    }

    private string $marker = '';

    protected function tearDown(): void
    {
        if ($this->marker !== '' && is_file($this->marker)) @unlink($this->marker);
        parent::tearDown();
    }

    protected function metaApp(bool $on = true): void
    {
        config(['services.meta_app.app_id' => $on ? self::APP_ID : '', 'services.meta_app.app_secret' => $on ? self::SECRET : '',
            'services.meta_app.verify_token' => $on ? self::VERIFY : '', 'services.meta_app.graph_version' => 'v26.0']);
        \App\Services\Meta\MetaApp::forget();
    }

    /** A page connected to the server's Meta app, as the connect flow leaves it (rows only, no Graph call). */
    protected function metaPage(string $page = 'Page Uno', string $id = '1001', string $token = self::PAGE_TOKEN): void
    {
        $s = app(PageSettings::class);
        $s->set($page, 'botcake', 'page_id', $id, false, null, true, 'meta-connect');
        $s->set($page, 'meta', 'page_id', $id, false, null, true, 'meta-connect');
        $s->set($page, 'meta', 'token', $token, true, null, true, 'meta-connect');
        $s->set($page, 'meta', 'token_status', 'ok', false, null, true, 'meta-connect');
        $s->set($page, 'chatbot', 'provider', 'meta', false, null, true);
    }

    /** A webhook delivery signed with $secret (null: no signature header). */
    protected function webhook(array|string $body, ?string $secret = self::SECRET, ?string $signature = null)
    {
        $raw = is_string($body) ? $body : json_encode($body);
        $headers = ['CONTENT_TYPE' => 'application/json'];
        if ($signature !== null) $headers['HTTP_X_HUB_SIGNATURE_256'] = $signature;
        elseif ($secret !== null) $headers['HTTP_X_HUB_SIGNATURE_256'] = 'sha256=' . hash_hmac('sha256', $raw, $secret);

        return $this->call('POST', '/api/meta/webhook', [], [], [], $headers, $raw);
    }

    /** One entry with these messaging items. */
    protected static function delivery(array $items, string $pageId = '1001', string $list = 'messaging'): array
    {
        return ['object' => 'page', 'entry' => [['id' => $pageId, 'time' => 1761037200123, $list => $items]]];
    }

    protected static function message(string $mid = 'm_AbC1', ?string $text = 'Available pa po?', array $more = [], string $psid = self::PSID, string $pageId = '1001'): array
    {
        return ['sender' => ['id' => $psid], 'recipient' => ['id' => $pageId], 'timestamp' => 1761037200123,
            'message' => array_filter(['mid' => $mid, 'text' => $text], fn ($v) => $v !== null) + $more];
    }

    /** A flow that answers every message with "You said: …", linked to the page. */
    protected function greeting(string $page = 'Page Uno', array $items = [['type' => 'text', 'value' => 'You said: {{last_input}}']]): \App\Models\ChatbotFlow
    {
        $flow = \App\Models\ChatbotFlow::create(['name' => 'Main ' . $page, 'graph' => \App\Services\Chatbot\FlowGraph::clean(['nodes' => [
            ['id' => 'n1', 'type' => 'start'],
            ['id' => 'n2', 'type' => 'send', 'config' => ['items' => $items]],
        ], 'edges' => [['from' => 'n1', 'port' => 'next', 'to' => 'n2']]])]);
        app(\App\Services\Chatbot\ChatbotPage::class)->link($page, $flow);

        return $flow;
    }

    /** Runs one signed delivery through the job, as the queue would (MetaInbound in the job). */
    protected function inbound(array $payload): void
    {
        (new \App\Jobs\ProcessMetaWebhook($payload))->handle(app(\App\Services\Meta\MetaInbound::class));
    }

    protected function metaCounted(string $what): int
    {
        return \App\Services\Meta\MetaInbound::counted($what);
    }
}
