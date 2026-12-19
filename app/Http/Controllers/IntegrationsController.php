<?php

namespace App\Http\Controllers;

use App\Services\Chatbot\ChatbotProvider;
use App\Services\Chatbot\Gateways;
use App\Services\MetaAds\AdPages;
use App\Services\PageSettings;
use App\Support\AccountRoles;
use App\Support\Company;
use Illuminate\Support\Facades\Auth;

/**
 * Amendment 391-1: /owner/integrations, the company's Facebook Pages and their bot connection as the site already
 * stores it, for the Owner and the CEO of the company (404 for anyone else). Read-only:
 * - the Pages are the company's (AdPages::pageList, as spec 389's teams), never another company's;
 * - per Page: which bot answers (chatbot.provider: Botcake or the gateway, and the active gateway) and, for each gateway
 *   set up on this server, its last token test (`<gateway>.token_status`) and whether it is connected (an ok test and a
 *   webhook secret). No token, secret or part of one is read into the page.
 * The site stores no Facebook token and calls nothing for this. "Connect or reconnect Facebook" opens incepxionbot's own
 * Page-connect screen (FORBEAST_CONNECT_URL, https only) in a new tab; no button while it is unset.
 */
class IntegrationsController extends Controller
{
    public function index(PageSettings $settings)
    {
        $user = Auth::user();
        if (!AccountRoles::isCeoOrOwner($user?->employeeProfile?->role)) abort(404);
        $co = Company::ofUser($user);
        $gateways = array_values(array_filter(Gateways::ALL, fn (string $gw) => Gateways::setUp($gw)));

        $pages = [];
        foreach (AdPages::pageList($co) as $pageId => $name) {
            $row = ['name' => $name, 'page_id' => (string) $pageId, 'provider' => ChatbotProvider::name($name), 'active' => null, 'gateways' => []];
            if ($row['provider'] === ChatbotProvider::GATEWAY && $gateways !== []) $row['active'] = Gateways::active($name);
            foreach ($gateways as $gw) {
                $status = trim((string) $settings->get($name, $gw, 'token_status'));
                $hasToken = trim((string) $settings->get($name, $gw, 'token')) !== '';
                $connected = $hasToken && str_starts_with($status, 'ok') && trim((string) $settings->get($name, $gw, 'webhook_secret')) !== '';
                $row['gateways'][$gw] = ['state' => $connected ? 'connected' : ($hasToken ? (str_starts_with($status, 'ok') ? 'no_webhook' : 'failing') : 'not_connected'),
                    'status' => $status === '' ? null : mb_substr($status, 0, 120)];
            }
            $pages[] = $row;
        }
        usort($pages, fn ($a, $b) => strcasecmp($a['name'], $b['name']));

        return view('owner.integrations', [
            'pages' => $pages,
            'gateways' => $gateways,
            'company' => Company::name($co),
            'connectUrl' => self::connectUrl(),
            // Amendment 412-1: the company's business type (Orders or Appointments). Spec 436: shown only (platform admins change it).
            'businessType' => \App\Support\BusinessType::of($co),
            'businessTypes' => \App\Support\BusinessType::TYPES,
        ]);
    }

    /** FORBEAST_CONNECT_URL when it is an https address, else null (no button). */
    public static function connectUrl(): ?string
    {
        $url = trim((string) config('services.facebook_connect.url'));

        return $url !== '' && str_starts_with(mb_strtolower($url), 'https://') && filter_var($url, FILTER_VALIDATE_URL) !== false ? $url : null;
    }
}
