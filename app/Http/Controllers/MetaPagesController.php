<?php

namespace App\Http\Controllers;

use App\Models\PageSetting;
use App\Models\User;
use App\Services\Meta\GraphClient;
use App\Services\Meta\GraphException;
use App\Services\Meta\MetaApp;
use App\Services\Meta\MetaConnect;
use App\Services\Meta\MetaPages;
use App\Services\PageSettings;
use App\Support\Company;
use App\Support\PlatformAdmins;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Throwable;

/**
 * Spec 454 S-02/S-11: /meta/pages, the current company's pages on the server's Meta app, for the Owner and CEOs (and the
 * platform admins); 403 for everyone else. "Connect pages" signs in with Facebook Login for Business (the app's login
 * configuration, else the page scopes), lists the pages the person manages and connects the ones picked (MetaConnect).
 * A page Meta refused ("Reconnect page") is connected again the same way. Disconnect stops its webhooks and removes its
 * token. The page tokens of a sign-in wait 10 minutes, encrypted, in the cache; never in the page, the session or a log.
 */
class MetaPagesController extends Controller
{
    private const PICK_SECONDS = 600;

    private function user(): User
    {
        $u = Auth::user();
        if (! $u instanceof User || ! ($u->isCeoOrOwner() || PlatformAdmins::is($u))) abort(403);

        return $u;
    }

    public static function redirectUri(): string
    {
        return Company::url() . '/meta/pages/callback';
    }

    public function index(Request $request)
    {
        $this->user();
        $pick = null;
        if (($key = $request->session()->get('meta_pages_pick')) !== null && is_array($data = $this->pickData($key))) {
            $connect = app(MetaConnect::class);
            $pick = array_map(fn ($p) => ['id' => $p['id'], 'name' => $p['name'], 'manage' => $p['manage'], 'other' => $connect->owner($p['id']) === false], $data['pages']);
        }

        return view('meta.pages', ['configured' => MetaApp::on(), 'rows' => $this->rows(), 'pick' => $pick]);
    }

    /** @return list<array{page: string, page_id: string, status: string, label: string, by: ?string}> */
    private function rows(): array
    {
        $s = app(PageSettings::class);
        $pages = app(MetaPages::class);
        $names = Company::scope(PageSetting::where('provider', MetaPages::PROVIDER)->whereIn('key', ['page_id', 'token_status'])->where('active', true), 'page_name')
            ->orderBy('page_name')->pluck('page_name')->unique(fn ($n) => $s->pageKey($n))->values();
        $out = [];
        foreach ($names as $page) {
            $token = $pages->token($page) !== '';
            $status = $pages->needsReconnect($page) ? MetaPages::RECONNECT : ($token ? MetaPages::OK : 'not_connected');
            $by = (int) $s->get($page, MetaPages::PROVIDER, 'connected_by');
            $out[] = ['page' => $page, 'page_id' => $pages->pageId($page), 'status' => $status,
                'label' => ['ok' => 'Connected', MetaPages::RECONNECT => 'Reconnect needed', 'not_connected' => 'Not connected'][$status],
                'by' => $by > 0 ? User::whereKey($by)->value('name') : null];
        }

        return $out;
    }

    public function connect(Request $request)
    {
        $this->user();
        $app = MetaApp::current();
        if (! $app->configured()) return redirect('/meta/pages')->with('error', 'The server\'s Meta app is not set up yet.');
        $state = Str::random(40);
        $request->session()->put('meta_pages_state', $state);
        $q = ['client_id' => $app->appId, 'redirect_uri' => self::redirectUri(), 'state' => $state, 'response_type' => 'code']
            + ($app->loginConfigId !== '' ? ['config_id' => $app->loginConfigId] : ['scope' => MetaApp::CONNECT_SCOPES]);

        return redirect()->away('https://www.facebook.com/' . $app->graphVersion . '/dialog/oauth?' . http_build_query($q));
    }

    public function callback(Request $request)
    {
        $this->user();
        $state = (string) $request->session()->pull('meta_pages_state', '');
        if ($state === '' || ! is_string($request->query('state')) || ! hash_equals($state, $request->query('state'))) {
            return redirect('/meta/pages')->with('error', 'The Facebook sign-in expired or did not come from this page. Try Connect pages again.');
        }
        $code = $request->query('code');
        if (! is_string($code) || $code === '') return redirect('/meta/pages')->with('error', 'Facebook sign-in was cancelled.');
        $app = MetaApp::current();
        $graph = app(GraphClient::class);
        try {
            $token = $graph->longLivedUserToken($app, $graph->exchangeCode($app, $code, self::redirectUri()));
            $me = $graph->me($app, $token);
            $pages = $graph->pagesForUser($app, $token);
        } catch (GraphException $e) {
            return redirect('/meta/pages')->with('error', 'Facebook did not give the pages (code ' . ($e->metaCode ?? 'none') . '). Try again.');
        }
        if ($pages === []) return redirect('/meta/pages')->with('error', 'Facebook gave no page you manage. Pick the pages in the Facebook dialog.');
        $key = Str::random(32);
        Cache::put('meta-pages-pick:' . $key, Crypt::encryptString(json_encode(['fb_user' => $me, 'pages' => $pages, 'user' => Auth::id()])), self::PICK_SECONDS);
        $request->session()->put('meta_pages_pick', $key);

        return redirect('/meta/pages');
    }

    public function store(Request $request)
    {
        $u = $this->user();
        $key = (string) $request->session()->pull('meta_pages_pick', '');
        $data = $key !== '' ? $this->pickData($key) : null;
        Cache::forget('meta-pages-pick:' . $key);
        if (! is_array($data) || ($data['user'] ?? null) !== $u->id) return redirect('/meta/pages')->with('error', 'The Facebook sign-in expired. Try Connect pages again.');
        $picked = array_map('strval', (array) $request->input('pages', []));
        $connect = app(MetaConnect::class);
        $results = [];
        foreach ($data['pages'] as $p) {
            if (in_array($p['id'], $picked, true)) $results[] = $connect->connect($p, $data['fb_user'], (int) $u->id);
        }
        if ($results === []) return redirect('/meta/pages')->with('error', 'No page was picked.');

        return redirect('/meta/pages')->with('results', $results);
    }

    public function disconnect(Request $request)
    {
        $u = $this->user();
        $page = app(PageSettings::class)->normPage((string) $request->input('page'));
        Company::ensurePage($page); // another company's page: 404
        if (app(PageSettings::class)->get($page, MetaPages::PROVIDER, 'page_id') === null) abort(404);
        app(MetaConnect::class)->disconnect($page, (int) $u->id);

        return redirect('/meta/pages')->with('success', $page . ' is disconnected from Meta.');
    }

    private function pickData(string $key): ?array
    {
        try {
            $raw = Cache::get('meta-pages-pick:' . $key);

            return is_string($raw) ? json_decode(Crypt::decryptString($raw), true) : null;
        } catch (Throwable) {
            return null;
        }
    }
}
