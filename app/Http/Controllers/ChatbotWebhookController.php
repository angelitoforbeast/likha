<?php

namespace App\Http\Controllers;

use App\Services\Chatbot\WebhookDestinations;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * /chatbot/webhooks (spec 321): the destinations of the flow's Webhook step. CEO only (403 for everyone else), the same
 * check as /chatbot/ai-keys, because a destination holds a company key and sends customer data out. A key is never shown:
 * the last 4 characters only. The built-in TeleSMS comes from the server settings and is read-only here.
 */
class ChatbotWebhookController extends Controller
{
    public function __construct(private WebhookDestinations $destinations)
    {
    }

    public static function allowed(): bool
    {
        return ChatbotAiKeyController::allowed();
    }

    private function checkAccess(): void
    {
        if (!self::allowed()) abort(403);
    }

    private function id(string $id): string
    {
        return preg_match(WebhookDestinations::ID, $id) ? $id : abort(404);
    }

    public function index()
    {
        $this->checkAccess();

        return view('chatbot.webhooks', [
            'telesms' => WebhookDestinations::telesms(),
            'destinations' => array_values($this->destinations->all()),
            'formats' => WebhookDestinations::FORMATS,
            'max' => WebhookDestinations::MAX,
        ]);
    }

    public function store(Request $request)
    {
        $this->checkAccess();
        $r = $this->destinations->add($request->input('name'), $request->input('url'), $request->input('format'), $request->input('key'), Auth::id());

        return $this->back($request, $r, 'Destination added.');
    }

    public function update(Request $request, string $id)
    {
        $this->checkAccess();
        $r = $this->destinations->update($this->id($id), $request->input('name'), $request->input('url'), $request->input('format'), $request->input('key'), Auth::id());

        return $this->back($request, $r, 'Destination saved.');
    }

    public function destroy(string $id)
    {
        $this->checkAccess();
        $error = $this->destinations->delete($this->id($id), Auth::id());

        return redirect()->route('chatbot.webhooks')->with($error ? 'error' : 'status', $error ?? 'Destination deleted. A flow step that still names it goes to failed with "Destination missing".');
    }

    /** The key is never put back in the form (nor in the session's old input). */
    private function back(Request $request, array $r, string $done)
    {
        if ($r['error'] !== null) {
            return redirect()->route('chatbot.webhooks')->withErrors([$r['field'] ?? 'name' => $r['error']])->withInput($request->except('key'));
        }

        return redirect()->route('chatbot.webhooks')->with('status', $done);
    }
}
