<?php

namespace App\Http\Controllers;

use App\Jobs\CompareMetaAds;
use App\Jobs\SyncMetaAdsReports;
use App\Models\UploadLog;
use App\Services\MetaAds\AccountHealth;
use App\Services\MetaAds\AppConfig;
use App\Services\MetaAds\Connections;
use App\Services\MetaAds\Graph;
use App\Services\MetaAds\GraphException;
use App\Services\MetaAds\Sync;
use App\Support\NavAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Facebook (Meta Ads API) sa /ads_manager/report: Connect / Disconnect ng sariling Facebook, Compare with uploads,
 * Sync now, at ang write mode (CEO lang). Pasok ang may "Ads" link (/ads_manager/report) sa /owner/nav-settings.
 */
class MetaAdsController extends Controller
{
    public const NAV_URL = '/ads_manager/report';
    /**
     * Spec 385: a CEO, the Owner or a marketing role chooses the ad accounts that Sync and Compare read (the write mode
     * is CEO only). Spec 419-5: every marketing role (App\Support\Roles), as "Marketing Staff 1", "Marketing" and
     * "Marketing - OIC" before.
     */
    private static function mayChooseAccounts(string $role): bool
    {
        return \App\Support\AccountRoles::isCeoOrOwner($role) || \App\Support\Roles::isMarketing($role);
    }

    public function __construct(private Connections $connections)
    {
    }

    private function getNormalizedRole(): string
    {
        $raw = Auth::user()?->employeeProfile?->role ?? Auth::user()?->role ?? '';
        return preg_replace('/\s+/u', ' ', trim((string) $raw));
    }

    public static function allowed(): bool
    {
        $raw = Auth::user()?->employeeProfile?->role ?? Auth::user()?->role ?? '';

        return NavAccess::allows((string) $raw, self::NAV_URL);
    }

    private function checkAccess(): void
    {
        if (!self::allowed()) abort(404);
    }

    /** Ang card sa /ads_manager/report (null = walang access): mga naka-connect, write mode, mga huling API run at event. */
    public static function panel(): ?array
    {
        if (!self::allowed()) return null;
        $connections = app(Connections::class);

        $people = [];
        $all = $connections->all();
        $names = $all ? \App\Models\User::whereIn('id', array_unique(array_column($all, 'user_id')))->pluck('name', 'id') : collect();
        $shown = array_column($connections->accounts($all), 'name', 'id');
        // One row per Facebook connection, so a user with several accounts sees each one's status and Disconnect.
        foreach ($all as $c) {
            foreach ($c['ad_accounts'] ?? [] as $i => $acc) $c['ad_accounts'][$i]['name'] = $shown[(string) ($acc['id'] ?? '')] ?? ($acc['name'] ?? '');
            $people[] = $connections->strip($c) + [
                'likha_name' => $names[$c['user_id']] ?? ('user ' . $c['user_id']),
                'reconnect'  => $connections->needsReconnect($c),
                'mine'       => $c['user_id'] === (int) Auth::id(),
            ];
        }

        $logs = UploadLog::whereIn('type', [Sync::LOG_TYPE, CompareMetaAds::LOG_TYPE, 'ads_manager_api_event'])->orderByDesc('id')->limit(20)
            ->get(['id', 'type', 'status', 'original_name', 'inserted', 'updated', 'skipped', 'error_message', 'user_id', 'created_at']);
        $who  = $logs->pluck('user_id')->filter()->unique();
        $whoNames = $who->isEmpty() ? collect() : \App\Models\User::whereIn('id', $who)->pluck('name', 'id');
        foreach ($logs as $l) $l->who = $whoNames[$l->user_id] ?? 'system';

        // Ang huling Compare (kahit sino ang nagpatakbo): "running…" o ang report; ang mga numero nito ay nasa pagpili ng account.
        $compare = UploadLog::where('type', CompareMetaAds::LOG_TYPE)->orderByDesc('id')->first();
        $lastNumbers = UploadLog::where('type', CompareMetaAds::LOG_TYPE)->whereIn('status', ['done', 'partial'])->orderByDesc('id')->first()?->protected_details;
        $numbers  = collect($lastNumbers['accounts'] ?? [])->keyBy('account_id');
        $selected = array_flip(Sync::accounts());
        $accounts = [];
        foreach ($connections->accounts() as $id => $a) {
            $accounts[] = $a + ['selected' => isset($selected[(string) $id]), 'compare' => $numbers[(string) $id] ?? null];
        }

        $isCeo = \App\Support\AccountRoles::isCeoOrOwner((new self($connections))->getNormalizedRole());

        return [
            'set_up'     => $connections->appId() !== null,
            'people'     => $people,
            'mine'       => $connections->get((int) Auth::id()) !== null,
            'write_mode' => Sync::writeMode(),
            'schedule'   => Sync::schedule(),
            // Spec 323: minutes from the last sync (null = the schedule times) and the next automatic sync, Manila H:i.
            'interval'   => Sync::interval(),
            'next_run'   => Sync::nextRun()?->format('H:i'),
            // Spec 374: why Sync now is disabled (a sync running, or one ended less than 15 min ago), null = it can run.
            'sync_block' => Sync::syncNowBlocked(),
            'is_ceo'     => $isCeo,
            // Ang Meta app ng site (spec 281), CEO lang. Walang secret dito: Set / Not set lang.
            'app'        => $isCeo ? [
                'app_id'       => AppConfig::appId(),
                'config_id'    => AppConfig::configId(),
                'secret_set'   => AppConfig::appSecret() !== null,
                'sources'      => ['app_id' => AppConfig::source('app_id'), 'app_secret' => AppConfig::source('app_secret'), 'config_id' => AppConfig::source('config_id')],
                'redirect_uri' => $connections->redirectUri(),
                'app_domain'   => $connections->appDomain(),
                'connections'  => count($all),
            ] : null,
            'can_choose_accounts' => self::mayChooseAccounts((new self($connections))->getNormalizedRole()),
            'range'      => Sync::range(null, null),
            'accounts'   => $accounts,
            'logs'       => $logs,
            'refused'    => \App\Services\MetaAds\DataHealth::refusals($logs->where('type', Sync::LOG_TYPE)->pluck('id')->all()),
            'compare'    => $compare,
            // The latest sync run, manual or scheduled; the card polls its status while it is queued or running.
            'last_run'   => ($last = UploadLog::where('type', Sync::LOG_TYPE)->orderByDesc('id')->first()) ? self::runSummary($last) : null,
            // Spec 284: from the stored read only, so the report page never waits on Meta.
            'account_health' => self::accountWarnings(),
        ];
    }

    /** @return array{warnings: list<array>, read_at: ?string} the warnings of the stored ad-account read */
    private static function accountWarnings(): array
    {
        $stored = AccountHealth::stored();

        return ['warnings' => AccountHealth::warnings($stored), 'read_at' => $stored['read_at'] ?? null];
    }

    /** Spec 284: balance, spend, spend cap, payment method and status of every ad account (read when the stored read is stale). */
    public function adAccounts(AccountHealth $health)
    {
        $this->checkAccess();

        return view('ads_manager.ad_accounts', ['health' => $health->forPage(), 'graph' => Graph::status()]);
    }

    /** Reads Meta now (read-only, so the "Ads" permission is enough; write mode is not needed). */
    public function refreshAdAccounts(AccountHealth $health)
    {
        $this->checkAccess();
        $res = $health->refresh();

        return redirect()->route('ads_manager.meta.ad_accounts')
            ->with('status', $res['ran'] ? 'Ad accounts read from Meta.' : 'A read is already running: showing the last read.');
    }

    private function back()
    {
        return redirect()->route('ads_manager.report');
    }

    public function connect(Request $request)
    {
        $this->checkAccess();
        if ($this->connections->appId() === null) return $this->back()->withErrors(['meta' => 'Meta app not set up yet']);

        $state = Str::random(40);
        $request->session()->put('meta_ads_state', $state);

        return redirect()->away($this->connections->dialogUrl($state));
    }

    public function callback(Request $request)
    {
        $this->checkAccess();
        $expected = (string) $request->session()->pull('meta_ads_state', '');
        $state    = (string) $request->query('state', '');
        if ($expected === '' || $state === '' || !hash_equals($expected, $state)) {
            return $this->back()->withErrors(['meta' => 'Facebook connect refused: the request did not come from this page. Try Connect again.']);
        }
        if ($this->connections->appId() === null) return $this->back()->withErrors(['meta' => 'Meta app not set up yet']);

        $code = (string) $request->query('code', '');
        if ($code === '') return $this->back()->withErrors(['meta' => 'Facebook connect cancelled.']);

        try {
            $c = $this->connections->connect((int) Auth::id(), $code);
        } catch (GraphException $e) {
            Log::warning('MetaAds: connect failed', ['user' => Auth::id(), 'error' => $e->getMessage()]);
            return $this->back()->withErrors(['meta' => 'Facebook connect failed: ' . $e->getMessage()]);
        }
        Connections::event('connect', Auth::id(), self::who($c));

        return $this->back()->with('status', '✅ Facebook connected: ' . $c['fb_user_name'] . ' (' . count($c['ad_accounts']) . ' ad account(s))');
    }

    /**
     * Removes one of the signed-in user's own Facebook connections (ref). Without a ref (a page opened before connections
     * were per Facebook account) it removes the only one, and refuses when there are several so the wrong one is not dropped.
     */
    public function disconnect(Request $request)
    {
        $this->checkAccess();
        $ref = trim((string) $request->input('ref', ''));
        if ($ref === '') {
            $mine = $this->connections->of((int) Auth::id());
            if (count($mine) > 1) return $this->back()->withErrors(['meta' => 'You have several Facebook connections: use the Disconnect on the row you want to remove.']);
            if (!$mine) return $this->back()->with('status', 'No Facebook connection to disconnect.');
            $c = reset($mine);
        } else {
            $c = $this->connections->find($ref);
        }
        // Only your own connection, as before: another user's ref is treated as not found.
        if ($c === null || $c['user_id'] !== (int) Auth::id()) abort(404);

        $this->connections->disconnect($c['ref']);
        Connections::event('disconnect', Auth::id(), self::who($c));

        return $this->back()->with('status', 'Facebook disconnected: ' . ($c['fb_user_name'] ?? '') . '.');
    }

    /** Which Facebook account a connect or disconnect was about, for the audit line (never the token). */
    private static function who(array $c): array
    {
        return ['fb_user_id' => (string) ($c['fb_user_id'] ?? ''), 'fb_user_name' => (string) ($c['fb_user_name'] ?? '')];
    }

    public function compare(Request $request)
    {
        $this->checkAccess();
        [$from, $to] = $this->range($request);

        // Sa queue: ang report ay nasa upload_logs row; ang page ay "running…" hanggang matapos.
        $log = CompareMetaAds::startLog($from, $to, Auth::id());
        CompareMetaAds::dispatch($log->id, $from, $to);

        return $this->back()->with('status', '🔎 Compare queued: #' . $log->id . " ({$from} to {$to})");
    }

    public function sync(Request $request)
    {
        $this->checkAccess();
        if (!Sync::writeMode()) return $this->back()->withErrors(['meta' => 'Write mode is off: Sync now is not allowed. Use Compare with uploads.']);
        if (!Sync::accounts()) return $this->back()->withErrors(['meta' => Sync::NO_ACCOUNTS]);
        // Spec 374: refused here too, since the disabled button can be bypassed.
        if ($blocked = Sync::syncNowBlocked()) return $this->back()->withErrors(['meta' => $blocked['reason']]);
        // Spec 431: 7 days for the day's first full sync, then 3 days; from / to when the request gives them.
        [$from, $to] = $this->range($request, sync: true);

        $log = Sync::startLog($from, $to, Auth::id());
        SyncMetaAdsReports::dispatch($log->id, $from, $to);

        return $this->back()->with('status', '📥 Sync queued: #' . $log->id . ' (' . Sync::rangeLabel($from, $to) . ')');
    }

    /**
     * The live state of one sync run (?id=) or of the latest one, manual or scheduled, for the card's poll: the summary
     * and the card's own HTML for it, so the page and the poll draw the same box.
     */
    public function syncStatus(Request $request)
    {
        $this->checkAccess();
        $id  = (int) $request->query('id');
        $log = UploadLog::where('type', Sync::LOG_TYPE)->when($id > 0, fn ($q) => $q->where('id', $id))->orderByDesc('id')->first();
        if (!$log) return response()->json(['run' => null, 'html' => '']);
        $run = self::runSummary($log);

        return response()->json(['run' => $run, 'html' => view('ads_manager._meta_sync_run', ['run' => $run])->render()]);
    }

    /**
     * One sync run for people: queued / running (accounts done of total, rows so far) / done / partial / failed, counts,
     * duration and one problem per line, each ad account with its name when known.
     */
    public static function runSummary(UploadLog $log): array
    {
        $state = match ((string) $log->status) {
            'queued' => 'queued', 'processing' => 'running', 'done' => 'done', 'partial' => 'partial', default => 'failed',
        };
        $progress = in_array($state, ['queued', 'running'], true) ? (Sync::progress((int) $log->id) ?? []) : [];
        $names    = array_column(app(Connections::class)->accounts(), 'name', 'id');

        $problems = [];
        // Runs before spec 288 joined their lines with "; ".
        foreach (preg_split('/\n|; (?=act_\d+:|No page name|Page not in your page list)/', (string) $log->error_message, -1, PREG_SPLIT_NO_EMPTY) as $line) {
            $line = trim($line);
            if ($line === '') continue;
            if (preg_match('/^act_(\d+): (.*)$/s', $line, $m)) {
                $problems[] = ['account' => 'act_' . $m[1], 'name' => ($names[$m[1]] ?? '') !== '' ? $names[$m[1]] : null, 'error' => $m[2]];
            } else {
                $problems[] = ['account' => null, 'name' => null, 'error' => $line];
            }
        }

        $end = $log->finished_at ?? ($state === 'running' ? now() : null);
        $secs = $log->started_at && $end ? max(0, (int) $log->started_at->diffInSeconds($end, true)) : null;
        $who  = $log->user_id ? (\App\Models\User::whereKey($log->user_id)->value('name') ?? ('user ' . $log->user_id)) : 'scheduled';
        $fmt  = fn ($t) => $t?->copy()->timezone('Asia/Manila')->format('M j, g:i A');

        return [
            'id'             => (int) $log->id,
            'state'          => $state,
            'range'          => preg_replace('/^Meta API /', '', (string) $log->original_name),
            'who'            => $who,
            'accounts_done'  => isset($progress['accounts_done']) ? (int) $progress['accounts_done'] : null,
            'accounts_total' => isset($progress['accounts_total']) ? (int) $progress['accounts_total'] : null,
            'account'        => $progress['account'] ?? null,
            'rows'           => (int) $log->processed_rows,
            'inserted'       => (int) $log->inserted,
            'updated'        => (int) $log->updated,
            'skipped'        => (int) $log->skipped,
            'queued_at'      => $fmt($log->created_at),
            'started_at'     => $fmt($log->started_at),
            'finished_at'    => $fmt($log->finished_at),
            'duration_s'     => $secs,
            'duration'       => $secs === null ? null : ($secs >= 60 ? intdiv($secs, 60) . ' min ' . ($secs % 60) . ' s' : $secs . ' s'),
            'problems'       => $problems,
        ];
    }

    public function writeMode(Request $request)
    {
        $this->checkAccess();
        if (!\App\Support\AccountRoles::isCeoOrOwner($this->getNormalizedRole())) abort(403);
        // Spec 323: the interval is typed on the page, so it is taken only as whole minutes, 0 (off) or 15 to 1440. A
        // refused value refuses the whole form: nothing is saved and the old values stay.
        $intervalError = 'Interval: whole minutes from ' . Sync::INTERVAL_MIN . ' to ' . Sync::INTERVAL_MAX . ' (empty or 0 = use the schedule times).';
        $data = $request->validate([
            'write_mode'       => 'required|in:on,off',
            'schedule'         => ['nullable', 'string', 'max:200', 'regex:/^\s*([01]\d|2[0-3]):[0-5]\d(\s*,\s*([01]\d|2[0-3]):[0-5]\d)*\s*$/'],
            'interval_minutes' => ['nullable', 'regex:/^\d{1,5}$/', function ($attr, $value, $fail) use ($intervalError) {
                $min = (int) $value;
                if ($min !== 0 && ($min < Sync::INTERVAL_MIN || $min > Sync::INTERVAL_MAX)) $fail($intervalError);
            }],
        ], ['interval_minutes.*' => $intervalError]);

        Sync::setWriteMode($data['write_mode'] === 'on');
        if (!empty($data['schedule'])) Sync::setSchedule($data['schedule']);
        // A form without the field (a page opened before spec 323) leaves the interval as it is.
        if ($request->has('interval_minutes')) Sync::setInterval(($data['interval_minutes'] ?? null) === null ? null : (int) $data['interval_minutes']);
        $interval = Sync::interval();
        Connections::event('write mode ' . $data['write_mode'] . ' (' . implode(', ', Sync::schedule()) . ')'
            . ($interval ? " every {$interval} min from the last sync" : ''), Auth::id());

        return $this->back()->with('status', 'Meta Ads write mode: ' . $data['write_mode']);
    }

    /** Ang mga ad account na binabasa ng Sync at Compare (mayChooseAccounts). Ang ID na wala sa connection ay tinatanggihan. */
    public function accounts(Request $request, Sync $sync)
    {
        $this->checkAccess();
        if (!self::mayChooseAccounts($this->getNormalizedRole())) abort(403);
        $data = $request->validate(['accounts' => 'nullable|array|max:500', 'accounts.*' => 'string|max:50']);

        $unknown = $sync->chooseAccounts($data['accounts'] ?? [], Auth::id());
        // The flag keeps the collapsed "Ad accounts to sync" section open on the page, so the refused choice is in view.
        if ($unknown) return $this->back()->withErrors(['meta' => 'Not in any connection: ' . implode(', ', $unknown)])->with('meta_accounts_error', true);

        return $this->back()->with('status', 'Meta Ads ad accounts saved: ' . count(Sync::accounts()) . ' selected');
    }

    /**
     * Ang Meta app ng site (spec 281), CEO lang (gaya ng write mode). Ang nagbago lang ang isinusulat; ang walang laman na
     * App Secret ay nagtatabi ng dati. Ang secret ay hindi ibinabalik sa session (walang old input nito, dontFlash).
     */
    public function saveApp(Request $request)
    {
        $this->checkAccess();
        if (!\App\Support\AccountRoles::isCeoOrOwner($this->getNormalizedRole())) abort(403);

        $v = Validator::make($request->only(['app_id', 'app_secret', 'config_id']), [
            'app_id'     => ['required', 'string', 'max:32', 'regex:/^\d+$/'],
            'app_secret' => ['nullable', 'string', 'regex:/^[0-9a-fA-F]{32}$/'],
            'config_id'  => ['nullable', 'string', 'max:32', 'regex:/^\d+$/'],
        ], [
            'app_id.required'  => 'App ID is required',
            'app_id.*'         => 'App ID: digits only',
            'app_secret.*'     => 'App Secret: 32 hex characters (0-9, a-f)',
            'config_id.*'      => 'Configuration ID: digits only',
        ]);
        $v->after(function ($v) use ($request) {
            if ((string) $request->input('app_secret') === '' && AppConfig::appSecret() === null) {
                $v->errors()->add('app_secret', 'App Secret is required (none is saved yet)');
            }
        });
        if ($v->fails()) return $this->back()->withErrors($v)->withInput($request->only(['app_id', 'config_id']));
        $data = $v->validated();

        $oldId     = AppConfig::appId();
        $oldConfig = AppConfig::configId();
        $changed   = AppConfig::save($data['app_id'], $data['app_secret'] ?? null, $data['config_id'] ?? null);

        // Isang audit line kada save: sino, kailan, aling field. Ang App ID at Configuration ID ay hindi lihim; ang secret ay "changed" lang.
        $values = [];
        if (in_array('app_id', $changed, true)) $values['app_id'] = [(string) $oldId, $data['app_id']];
        if (in_array('config_id', $changed, true)) $values['config_id'] = [(string) $oldConfig, (string) ($data['config_id'] ?? '')];
        Connections::event('meta app saved: ' . ($changed ? implode(', ', $changed) : 'no change'), Auth::id(), ['changed' => $changed, 'values' => $values]);

        $res = $this->back()->with('status', $changed ? 'Meta app saved: ' . implode(', ', $changed) : 'Meta app: nothing changed');
        // Ang token ay pag-aari ng app: ang mga naka-connect sa lumang App ID ay kailangang mag-Connect ulit. Hindi binubura.
        $count = count($this->connections->all());
        if (in_array('app_id', $changed, true) && $oldId !== null && $count > 0) {
            $res->with('meta_app_warning', "App ID changed: the {$count} existing Facebook connection(s) were made with the old app and must reconnect (Connect Facebook again). They were not removed.");
        }

        return $res;
    }

    /** Sinusubok ang naka-save na App ID + App Secret: humihingi ng app token sa Graph (client_credentials), hindi ito itinatabi. */
    public function testApp(Graph $graph)
    {
        $this->checkAccess();
        if (!\App\Support\AccountRoles::isCeoOrOwner($this->getNormalizedRole())) abort(403);

        $id     = AppConfig::appId();
        $secret = AppConfig::appSecret();
        if ($id === null || $secret === null) return $this->back()->withErrors(['meta_app' => 'Meta app test: save the App ID and App Secret first.']);

        try {
            $graph->get('oauth/access_token', ['client_id' => $id, 'client_secret' => $secret, 'grant_type' => 'client_credentials'], null, false, 1, 20);
        } catch (GraphException $e) {
            // Graph::clean ang naglinis; ang secret mismo ay tinatanggal din kahit walang "client_secret=" sa harap.
            return $this->back()->withErrors(['meta_app' => 'Meta app test failed: ' . str_replace($secret, '[hidden]', $e->getMessage())]);
        }

        return $this->back()->with('status', 'Meta app test: OK (Facebook accepted App ID ' . $id . ' and its secret)');
    }

    /** from / to (Y-m-d, Manila); default ang huling 7 araw kasama ngayon (a sync: Sync::syncRange). Hanggang 31 araw. */
    private function range(Request $request, bool $sync = false): array
    {
        $data = $request->validate([
            'from' => 'nullable|date_format:Y-m-d',
            'to'   => 'nullable|date_format:Y-m-d|after_or_equal:from',
        ]);

        return $sync ? Sync::syncRange($data['from'] ?? null, $data['to'] ?? null) : Sync::range($data['from'] ?? null, $data['to'] ?? null);
    }
}
