<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessMetaWebhook;
use App\Services\Meta\MetaApp;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Spec 454 S-03: the server's Meta webhook (/api/meta/webhook, no session or CSRF), ported from the bot's
 * MetaWebhookController. GET is Meta's subscription handshake; POST is a delivery already checked by
 * VerifyMetaSignature. No database work here: each entry of the delivery is its own queued job (ProcessMetaWebhook),
 * so the 200 is fast and a batch is handled per entry.
 */
class MetaWebhookController extends Controller
{
    /** The handshake: hub.mode=subscribe and the verify token (constant-time) → the challenge; anything else 403. */
    public function verify(Request $request): Response
    {
        $app = MetaApp::current();
        $configured = $app->configured() ? $app->verifyToken : '';
        // PHP receives hub.mode, hub.verify_token and hub.challenge as hub_mode, hub_verify_token and hub_challenge.
        $mode = $request->query('hub_mode');
        $token = $request->query('hub_verify_token');
        $challenge = $request->query('hub_challenge');

        $verified = $mode === 'subscribe' && $configured !== ''
            && is_string($token) && hash_equals($configured, $token)
            && is_string($challenge) && preg_match('/\A\d{1,64}\z/', $challenge) === 1;

        if (!$verified) return response('', 403);

        return response($challenge, 200, ['Content-Type' => 'text/plain']);
    }

    /** A signed delivery: malformed JSON is 400 (never 500); anything but a page event is acknowledged and dropped. */
    public function receive(Request $request): Response
    {
        $payload = json_decode((string) $request->getContent(), true);
        if (!is_array($payload)) return response('', 400);

        if (($payload['object'] ?? null) === 'page' && is_array($payload['entry'] ?? null)) {
            foreach (array_values($payload['entry']) as $entry) {
                if (is_array($entry)) ProcessMetaWebhook::dispatch(['object' => 'page', 'entry' => [$entry]]);
            }
        }

        return response('EVENT_RECEIVED', 200, ['Content-Type' => 'text/plain']);
    }
}
