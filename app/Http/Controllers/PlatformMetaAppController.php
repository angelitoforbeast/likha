<?php

namespace App\Http\Controllers;

use App\Services\Meta\MetaApp;
use App\Services\Meta\MetaAppSettings;
use App\Services\Meta\MetaId;
use App\Support\Company;
use App\Support\PlatformAdmins;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Spec 454 part E (S-01): /platform/meta-app, the server's own Meta app (App ID, App Secret, Verify token, Graph version,
 * Login configuration ID), for the platform admins only (404 for everyone else, PlatformAdminOnly in the route, as the other
 * platform screens; the check here stays as a second guard). The values are saved as
 * app_settings rows (MetaAppSettings; the secrets encrypted); a field with no row uses the server file (.env). The
 * secrets are never sent back: the screen shows only whether one is set and where it comes from. Also lists the
 * addresses to enter in the Meta app (webhook, callbacks, OAuth redirect per company, privacy and data-deletion pages).
 */
class PlatformMetaAppController extends Controller
{
    private function admin(): int
    {
        $user = Auth::user();
        if ($user === null || ! PlatformAdmins::is($user)) abort(403);

        return (int) $user->id;
    }

    public function index()
    {
        $this->admin();
        $v = MetaAppSettings::values();
        $fields = [];
        foreach (MetaAppSettings::FIELDS as $f) {
            $secret = in_array($f, MetaAppSettings::SECRETS, true);
            $fields[$f] = ['value' => $secret ? null : $v[$f], 'set' => $v[$f] !== '', 'source' => MetaAppSettings::source($f), 'secret' => $secret,
                'masked' => $secret && $v[$f] !== '' ? str_repeat('•', 10) : null];
        }
        $server = Company::url(Company::default());
        $redirects = [];
        foreach (Company::active() as $co) {
            $url = Company::url($co);
            if ($url !== '') $redirects[] = $url . '/meta/pages/callback';
        }

        return view('platform.meta-app', [
            'fields' => $fields, 'configured' => MetaApp::on(), 'version' => MetaApp::current()->graphVersion,
            'urls' => [
                'Webhook (callback URL)' => $server . '/api/meta/webhook',
                'Deauthorize callback URL' => $server . '/api/meta/deauthorize',
                'Data deletion request URL' => $server . '/api/meta/data-deletion',
                'Privacy policy URL' => $server . '/privacy',
                'Terms of service URL' => $server . '/terms',
                'Data deletion instructions URL' => $server . '/data-deletion',
            ],
            'redirects' => array_values(array_unique($redirects)),
        ]);
    }

    public function save(Request $request)
    {
        $by = $this->admin();
        $in = [];
        foreach (MetaAppSettings::FIELDS as $f) {
            $raw = $request->input($f);
            $in[$f] = is_string($raw) ? trim($raw) : null;
        }
        $forget = array_values(array_intersect((array) $request->input('forget', []), MetaAppSettings::FIELDS));
        $error = self::invalid($in);
        // Never put a secret back into the form or the session (only the plain fields come back).
        if ($error !== null) return redirect('/platform/meta-app')->with('error', $error)->withInput($request->only(['app_id', 'graph_version', 'login_config_id']));
        $changed = MetaAppSettings::save($in, $forget, $by);

        return redirect('/platform/meta-app')->with('success', $changed === [] ? 'Nothing changed.' : 'Saved: ' . implode(', ', array_map(fn ($f) => self::LABELS[$f], $changed)) . '.');
    }

    public const LABELS = ['app_id' => 'App ID', 'app_secret' => 'App Secret', 'verify_token' => 'Verify token', 'graph_version' => 'Graph API version', 'login_config_id' => 'Login configuration ID'];

    /** The bot whose Meta app $appId is (ChatEchoes::APPS, the IncepxionBot app id, the gateway app ids), by its label, or null. */
    private static function botApp(string $appId): ?string
    {
        $ixb = (string) (\App\Services\Chatbot\Gateways::config(\App\Services\Chatbot\Gateways::INCEPXIONBOT)['app_id'] ?? '');
        if ($ixb !== '' && $appId === $ixb) return \App\Services\Chatbot\ChatEchoes::LABELS[\App\Services\Chatbot\Gateways::INCEPXIONBOT] ?? 'IncepxionBot';
        if (isset(\App\Services\Chatbot\Gateways::appIds()[$appId])) return 'a Forbeast gateway address';
        $known = \App\Services\Chatbot\ChatEchoes::APPS[$appId] ?? null;

        return $known === null ? null : (\App\Services\Chatbot\ChatEchoes::LABELS[$known] ?? ucfirst(str_replace('_', ' ', $known)));
    }
    /** @param array<string, ?string> $in */
    private static function invalid(array $in): ?string
    {
        if (($in['app_id'] ?? '') !== '' && ! MetaId::isValid($in['app_id'])) return 'The App ID is digits only.';
        // The server's own app must not be a bot's app (a gateway, Botcake): its echoes would read as the site's own sends.
        if (($in['app_id'] ?? '') !== '' && ($bot = self::botApp($in['app_id'])) !== null) return 'This App ID is the Meta app of ' . $bot . '. Use the server\'s own Meta app.';
        if (($in['login_config_id'] ?? '') !== '' && ! MetaId::isValid($in['login_config_id'])) return 'The Login configuration ID is digits only.';
        if (($in['graph_version'] ?? '') !== '' && preg_match('/\Av\d{1,3}\.\d{1,2}\z/', $in['graph_version']) !== 1) return 'The Graph API version looks like v26.0.';
        foreach (MetaAppSettings::SECRETS as $f) {
            $v = $in[$f] ?? '';
            if ($v !== '' && (strlen($v) < 8 || strlen($v) > 200 || preg_match('/[\s\x00-\x1F\x7F]/', $v) === 1)) {
                return 'The ' . self::LABELS[$f] . ' is 8 to 200 characters with no spaces.';
            }
        }

        return null;
    }
}
