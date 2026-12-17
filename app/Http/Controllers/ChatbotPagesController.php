<?php

namespace App\Http\Controllers;

use App\Services\Chatbot\PageSettingsApi;
use App\Services\Chatbot\PageSettingsScreen;
use App\Support\AccountRoles;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Spec 421: the new /chatbot/pages (the list of pages) and /chatbot/pages/{page} (one page's editor). The pages hold no
 * data: both read and write through /chatbot/pages-api/{action} (PageSettingsApi), as the bot's copies of these screens do
 * through the identity API. The old grid is /chatbot/pages/table (Tools → Table view).
 */
class ChatbotPagesController extends Controller
{
    public function __construct(private PageSettingsApi $api, private PageSettingsScreen $screen)
    {
    }

    /** The old grid's links (?changes=, ?connections=, ?adgroups=, ?open=) keep working: they open the Table view. */
    public const TABLE_QUERIES = ['changes', 'field', 'connections', 'adgroups', 'open'];

    public function list(Request $request)
    {
        if (!PageSettingsApi::allowed()) abort(403);
        if (array_intersect(array_keys($request->query()), self::TABLE_QUERIES)) return redirect()->route('chatbot.pages.table', $request->query());

        return view('chatbot.pages', $this->common());
    }

    public function editor(string $page)
    {
        if (!PageSettingsApi::allowed()) abort(403);
        $found = $this->screen->find(rawurldecode($page));
        if ($found === null) abort(404);

        return view('chatbot.page', $this->common() + ['page' => $found, 'pageRef' => $page, 'generate' => config('services.chatbot.generate', true) ? '1' : '0']);
    }

    public function api(Request $request, string $action)
    {
        // A picture for Replace comes as a multipart upload; everything else is a query (GET) or a JSON body (POST).
        $params = $request->isMethod('GET') ? $request->query()
            : ($request->hasFile('file') ? $request->except('file') + ['file' => $request->file('file')] : $request->json()->all());
        [$status, $body] = $this->api->dispatch($action, $request->method(), is_array($params) ? $params : []);

        return response()->json($body, $status, ['Cache-Control' => 'no-store, private']);
    }

    private function common(): array
    {
        $raw = Auth::user()?->employeeProfile?->role ?? Auth::user()?->role ?? '';
        $role = preg_replace('/\s+/u', ' ', trim((string) $raw));

        return [
            'canSetUp' => AccountRoles::isCeoOrOwner($role) || in_array($role, ['Marketing - OIC', 'Marketing'], true),
            'ceoTools' => ChatbotAiKeyController::allowed(),
            'webhooksAllowed' => ChatbotWebhookController::allowed(),
            'tableStepsAllowed' => ChatbotTableStepsController::allowed(),
            'repliesOn' => \App\Services\Chatbot\BotcakeOutbox::enabled(),
            'sendLagAlarm' => app(\App\Services\Chatbot\ForbeastSendHealth::class)->activeAlarm(),
        ];
    }
}
