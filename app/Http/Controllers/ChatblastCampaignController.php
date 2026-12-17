<?php

namespace App\Http\Controllers;

use App\Models\BotcakeMessage;
use App\Models\ChatblastCampaign;
use App\Services\Chatblast;
use App\Services\ChatblastFlowInfo;
use App\Services\ChatblastSchedule;
use App\Services\ChatblastSender;
use App\Services\PageSettings;
use App\Support\NavAccess;
use App\Support\OrgChart\TeamScope;
use App\Support\Company;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * /chatblast/sequence: ang mga sequence ng chatblast (gaya ng sequence sa Botcake; ang table ay chatblast_campaigns),
 * lahat sa isang page at ine-edit sa lugar: trigger, ang mga step (ang mensahe ng bawat isa mula sa /chatblast/campaigns,
 * at ang sariling oras), at ang schedule. Access gaya ng /chatblast (NavAccess; CEO laging pasok, 404 sa iba).
 */
class ChatblastCampaignController extends Controller
{
    private const MAX_NAME = 100;
    private const MAX_STATUSES = 10;
    private const MAX_PAGES = 100;
    private const MAX_WINDOW = 60;
    private const MAX_CAP = 100000;
    private const STALE = 'Reload the page: the steps changed in another tab.';
    private const STALE_FIELD = 'Reload the page: this changed in another tab.';

    public function __construct(private Chatblast $chatblast, private PageSettings $settings, private ChatblastSchedule $schedule)
    {
    }

    private function getNormalizedRole(): string
    {
        $raw = Auth::user()?->employeeProfile?->role ?? Auth::user()?->role ?? '';
        return preg_replace('/\s+/u', ' ', trim((string) $raw));
    }

    private function checkAccess(): void
    {
        if (!NavAccess::allows($this->getNormalizedRole(), '/chatblast')) abort(404);
    }

    public function index()
    {
        $this->checkAccess();

        return view('chatblast.sequence', ['placeholders' => Chatblast::PLACEHOLDERS]);
    }

    /** Ang mga campaign (kasama ang bilang ngayong araw), ang sheet, at ang mapagpipiliang status at page. */
    public function data()
    {
        $this->checkAccess();

        $start = Carbon::now('Asia/Manila')->startOfDay()->timezone(config('app.timezone'));
        // Spec 368b: the company's pages; spec 415: its team's pages when the "page access follows the org chart" switch is on.
        $team = TeamScope::byChart();
        // Spec 419 amendment 2: the counts keep to the teams picked in the Team filter; the page list (what a sequence may
        // name) stays the person's.
        $counted = TeamScope::picked($team);
        $real  = fn () => TeamScope::narrow(Company::scope(BotcakeMessage::where('is_test', false), 'page_name'), 'page_name', $counted);
        $built  = $real()->where('created_at', '>=', $start)->selectRaw('kind, COUNT(*) AS n')->groupBy('kind')->pluck('n', 'kind');
        $sent   = $real()->where('status', 'sent')->where('sent_at', '>=', $start)->selectRaw('kind, COUNT(*) AS n')->groupBy('kind')->pluck('n', 'kind');
        $ready  = $real()->where('status', 'ready')->selectRaw('kind, COUNT(*) AS n')->groupBy('kind')->pluck('n', 'kind'); // para sa kumpirmasyon ng auto
        // Ang failed at nilaktawan ngayong araw ay hinahanap sa index na (status, created_at): ang row na nabuo sa loob ng
        // pinakamahabang window lang (+2 araw), hindi lahat ng nilaktawan kailanman.
        $recent = Carbon::now('Asia/Manila')->subDays(self::MAX_WINDOW + 2)->startOfDay()->timezone(config('app.timezone'));
        $changedToday = fn (array $statuses) => $real()->whereIn('status', $statuses)->where('created_at', '>=', $recent)->where('updated_at', '>=', $start);
        $failed = $changedToday(['failed', 'field_mismatch'])->selectRaw('kind, COUNT(*) AS n')->groupBy('kind')->pluck('n', 'kind');
        $skipped = $changedToday(['skipped'])->selectRaw('kind, COUNT(*) AS n')->groupBy('kind')->pluck('n', 'kind');
        // Ngayong araw kada step: nabuo, naipadala, failed, nilaktawan.
        // Gaya ng bilang ng sequence: nabuo ayon sa created_at, naipadala ayon sa sent_at, failed at nilaktawan ayon sa updated_at.
        $perStep = [];
        $byStep = function (string $bucket, $query) use (&$perStep) {
            $query->selectRaw('kind, day, COUNT(*) AS n')->groupBy('kind', 'day')->get()->each(function ($r) use (&$perStep, $bucket) {
                $perStep[$r->kind . '|' . $r->day] ??= ['built' => 0, 'sent' => 0, 'failed' => 0, 'skipped' => 0];
                $perStep[$r->kind . '|' . $r->day][$bucket] += (int) $r->n;
            });
        };
        $byStep('built', $real()->where('created_at', '>=', $start));
        $byStep('sent', $real()->where('status', 'sent')->where('sent_at', '>=', $start));
        $byStep('failed', $changedToday(['failed', 'field_mismatch']));
        $byStep('skipped', $changedToday(['skipped']));

        $campaigns = ChatblastCampaign::orderBy('id')->get(ChatblastCampaign::COLUMNS);
        $messages = \App\Models\ChatblastMessage::ofCompany()->orderBy('name')->get(['id', 'name', 'versions']); // spec 415
        $names = $messages->pluck('name', 'id');
        $now = Carbon::now('Asia/Manila');

        return response()->json([
            'campaigns' => $campaigns->map(fn ($c) => $this->present($c) + [
                'today' => ['built' => (int) ($built[$c->kind] ?? 0), 'sent' => (int) ($sent[$c->kind] ?? 0),
                    'failed' => (int) ($failed[$c->kind] ?? 0), 'skipped' => (int) ($skipped[$c->kind] ?? 0)],
                'ready' => (int) ($ready[$c->kind] ?? 0),
                'summary' => $this->schedule->summary($c),
                'next_run' => $this->schedule->nextRun($c, $now)?->format('Y-m-d H:i'),
                'steps' => array_map(fn ($versions, $i) => [
                    'day' => $i + 1, 'message_id' => ((array) $c->step_messages)[$i] ?? null,
                    'message' => $names[((array) $c->step_messages)[$i] ?? 0] ?? null, 'versions' => $versions,
                    'times' => ((array) ($c->step_times ?? []))[$i] ?? null,
                    'today' => $perStep[$c->kind . '|' . ($i + 1)] ?? ['built' => 0, 'sent' => 0, 'failed' => 0, 'skipped' => 0],
                ], (array) $c->days, array_keys((array) $c->days)),
            ])->values()->all(),
            'messages' => $messages->map(fn ($m) => ['id' => $m->id, 'name' => $m->name, 'versions' => $m->versions])->values()->all(),
            'overlaps' => $this->overlaps($campaigns->where('active', true)->values()->all()),
            'statuses' => $this->jntStatuses(),
            'pages'    => TeamScope::names($team, $this->ownPages()),
        ]);
    }

    /** Spec 368b: the pages with chatblast settings of the current company (all of them with one company). */
    private function ownPages(): array
    {
        return array_values(array_filter($this->settings->pagesWith('botcake', Chatblast::REQUIRED), fn ($p) => Company::ofPage($p) === Company::current()));
    }

    /**
     * "Flow at template" ng isang page na may chatblast settings (naka-cache nang 10 minuto; refresh=1 para kunin
     * ulit). Walang token sa sagot.
     */
    public function flow(Request $request, ChatblastFlowInfo $info)
    {
        $this->checkAccess();
        $page = $request->input('page');
        $pages = $this->settings->pagesWith('botcake', Chatblast::REQUIRED);
        $match = is_string($page) ? collect($pages)->first(fn ($p) => $this->settings->pageKey($p) === $this->settings->pageKey($page)) : null;
        // Spec 381 L16: the list is the viewer's pages; another company's page stays "not found" (spec 368b).
        if ($match === null && is_string($page) && Company::ofPage($page) !== null) Company::ensurePage($page);
        if ($match === null) return response()->json(['error' => 'This page has no chatblast settings.'], 422);
        Company::ensurePage($match); // spec 368b
        @set_time_limit(55); // tatlong tawag sa Botcake, tig-10 s

        return response()->json($info->forPage($match, $request->boolean('refresh')));
    }

    /**
     * Bagong sequence: manual at naka-on, may isang step: ang napiling mensahe (message_id), o bagong mensahe
     * "<pangalan> · Day 1" mula sa text.
     */
    public function store(Request $request)
    {
        $this->checkAccess();
        [$data, $error] = $this->fields($request, null);
        $message = $request->filled('message_id') ? \App\Models\ChatblastMessage::ofCompany()->find((int) $request->input('message_id')) : null; // spec 415
        if ($error === null && $request->filled('message_id') && !$message) $error = 'No such message.';
        if ($error === null && !$message) $error = $this->chatblast->invalid([[$request->input('text')]]);
        if ($error !== null) return response()->json(['error' => $error], 422);

        $c = DB::transaction(function () use ($data, $request, $message) {
            if (!$message) {
                $message = new \App\Models\ChatblastMessage(['name' => $this->chatblast->freeName($data['name'] . ' · Day 1'), 'versions' => [trim((string) $request->input('text'))]]);
                Chatblast::log($message, Auth::id(), ['what' => 'create']);
                $message->save();
            }
            $c = new ChatblastCampaign($data + ['kind' => 'tmp-' . bin2hex(random_bytes(8)), 'mode' => 'manual', 'active' => true,
                'days' => [$message->versions], 'step_messages' => [$message->id]]);
            Chatblast::log($c, Auth::id(), ['what' => 'create']);
            $c->save();
            $c->kind = 'c' . $c->id; // ang susi sa botcake_messages.kind: hindi nagbabago kahit palitan ang pangalan
            $c->save();
            return $c;
        });

        return response()->json(['campaign' => $this->present($c)], 201);
    }

    /**
     * Baguhin ang settings, on/off at mode. Ang auto ay kailangang may confirm (nagpapadala ito nang kusa) at
     * itinatala kung sino at kailan; ang off ay humihinto agad sa mga naka-queue ng campaign.
     */
    public function update(Request $request, int $id)
    {
        $this->checkAccess();
        $c = ChatblastCampaign::findOrFail($id);
        [$data, $error] = $this->fields($request, $c);
        if ($error !== null) return response()->json(['error' => $error], 422);

        $mode = $request->has('mode') ? $request->input('mode') : $c->mode;
        if (!in_array($mode, ['manual', 'auto'], true)) return response()->json(['error' => 'Mode: manual or auto only.'], 422);
        if ($mode === 'auto' && $c->mode !== 'auto' && !$request->boolean('confirm')) {
            return response()->json(['error' => 'Confirm first: auto sends by itself at the sequence times.'], 422);
        }
        $active = $request->has('active') ? filter_var($request->input('active'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) : $c->active;
        if ($active === null) return response()->json(['error' => 'On/Off: true or false only.'], 422);

        $old = is_array($request->input('old')) ? $request->input('old') : [];
        try {
            $this->updateLocked($c, $data, $mode, $active, $old);
        } catch (InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return response()->json(['campaign' => $this->present($c->fresh())]);
    }

    /** Mga field na listahan: ang page ay nagpapadala ng buong listahan, kaya kasama ang nakita nito (old). */
    private const LISTS = ['send_times', 'weekdays', 'statuses', 'pages', 'send_range'];

    /** Ang listahan sa iisang anyo para maihambing (ayos, wala = lahat ng araw / lahat ng page, every = 1). */
    private static function norm(string $key, mixed $v): mixed
    {
        if ($key === 'send_range') {
            if (!is_array($v)) return null;
            return ['start' => (string) ($v['start'] ?? ''), 'end' => (string) ($v['end'] ?? ''), 'every' => (int) ($v['every'] ?? 1) ?: 1];
        }
        $list = array_values(array_unique(array_map(fn ($x) => is_scalar($x) ? trim((string) $x) : '', (array) ($v ?? []))));
        if ($key === 'weekdays' && !$list) $list = ['1', '2', '3', '4', '5', '6', '7'];
        sort($list);

        return $list;
    }

    private function updateLocked(ChatblastCampaign $c, array $data, string $mode, bool $active, array $old): void
    {
        DB::transaction(function () use ($c, $data, $mode, $active, $old) {
            $c = ChatblastCampaign::whereKey($c->id)->lockForUpdate()->first();
            foreach (self::LISTS as $k) {
                if (array_key_exists($k, $old) && self::norm($k, $old[$k]) !== self::norm($k, $c->{$k})) throw new InvalidArgumentException(self::STALE_FIELD);
            }
            $changed = array_keys(array_filter($data, fn ($v, $k) => $c->{$k} !== $v, ARRAY_FILTER_USE_BOTH));
            $before = clone $c;
            $c->fill($data);
            if ($changed) Chatblast::log($c, Auth::id(), ['what' => 'settings', 'fields' => $changed]);

            if ($mode !== $c->mode) {
                Chatblast::log($c, Auth::id(), ['what' => 'mode', 'old' => $c->mode, 'new' => $mode]);
                Log::info('chatblast: campaign mode', ['campaign' => $c->id, 'old' => $c->mode, 'new' => $mode, 'by' => Auth::id()]);
                $c->forceFill(['mode' => $mode, 'mode_changed_by' => Auth::id(), 'mode_changed_at' => now()]);
                // Mula ngayon lang: ang oras na lumipas na bago i-on ang auto ay hindi na hinahabol.
                if ($mode === 'auto') $c->auto_ran_at = now();
            }
            // Ang oras na dapat tumakbo ngayon sa bagong schedule pero hindi sa dati (bagong oras na lumipas na, o
            // idinagdag ang araw na ito) ay hindi tatakbo; ang dating oras na hindi pa tumatakbo ay hindi naaapektuhan.
            $this->schedule->stampNewPastTimes($before, $c);
            if ($active !== $c->active) {
                Chatblast::log($c, Auth::id(), ['what' => 'active', 'old' => $c->active, 'new' => $active]);
                $c->active = $active;
                if (!$active) {
                    // Binibitawan ang key: ang pag-on ulit ay gagawa ng bagong row para sa mga waybill na ito.
                    // Spec 368c (#4): a kind is unique per company only: the company's own pages (one company: today's SQL).
                    Company::scope(BotcakeMessage::where('kind', $c->kind), 'page_name')->where('status', 'queued')
                        ->update(['status' => 'skipped', 'reason' => ChatblastSender::OFF, 'dedupe_key' => null]);
                } elseif ($c->mode === 'auto') {
                    $c->auto_ran_at = now(); // gaya ng paglipat sa auto: ang lumipas na oras habang naka-off ay hindi hinahabol
                }
            }
            $c->save();
        });
    }

    /** Alisin ang campaign na wala pang mensahe (ang may mensahe: i-off na lang, para buo ang talaan). */
    public function destroy(int $id)
    {
        $this->checkAccess();
        $c = ChatblastCampaign::findOrFail($id);
        if (Company::scope(BotcakeMessage::where('kind', $c->kind), 'page_name')->exists()) { // spec 368c (#4): the company's pages
            return response()->json(['error' => 'This sequence already has messages; turn it off instead.'], 422);
        }
        $c->delete();

        return response()->json(['deleted' => true]);
    }

    /** Bagong step pagkatapos ng Day N (after = 0: sa simula): ang napiling mensahe, o ang mensahe ng Day N. */
    public function addStep(Request $request, int $id)
    {
        $this->checkAccess();
        $after = $request->input('after');
        $after = is_numeric($after) ? (int) $after : -1;
        $message = $request->filled('message_id') ? (int) $request->input('message_id') : null;
        if ($message !== null && !\App\Models\ChatblastMessage::visible($message)) return response()->json(['error' => 'No such message.'], 422); // spec 415

        $seen = $this->seen($request);

        return $this->steps($id, function (array $ids, array $times) use ($after, $message, $seen) {
            $seen($ids, $after - 1);
            if ($after < 0 || $after > count($ids)) throw new InvalidArgumentException('No such step.');
            $pick = $message ?? $ids[max(0, $after - 1)];
            array_splice($ids, $after, 0, [$pick]);
            array_splice($times, $after, 0, [null]);
            return [$ids, $times];
        }, ['what' => 'add_step', 'after' => $after]);
    }

    /** Alisin ang Day N (kahit isang step ang natitira); ang mga kasunod ay umuusad. */
    public function removeStep(Request $request, int $id)
    {
        $this->checkAccess();
        $d = $this->day($request);

        $seen = $this->seen($request);

        return $this->steps($id, function (array $ids, array $times) use ($d, $seen) {
            $seen($ids, $d);
            if (!isset($ids[$d])) throw new InvalidArgumentException('No such step.');
            array_splice($ids, $d, 1);
            array_splice($times, $d, 1);
            return [$ids, $times];
        }, ['what' => 'remove_step', 'day' => $d + 1]);
    }

    /** Ilipat ang Day N pataas o pababa (kasama ang sariling oras nito). */
    public function move(Request $request, int $id)
    {
        $this->checkAccess();
        $d = $this->day($request);
        $dir = $request->input('dir');
        if (!in_array($dir, ['up', 'down'], true)) return response()->json(['error' => 'Direction: up or down.'], 422);

        $seen = $this->seen($request);

        return $this->steps($id, function (array $ids, array $times) use ($d, $dir, $seen) {
            $seen($ids, $d);
            $to = $dir === 'up' ? $d - 1 : $d + 1;
            if (!isset($ids[$d]) || !isset($ids[$to])) throw new InvalidArgumentException('This step cannot be moved.');
            [$ids[$d], $ids[$to]] = [$ids[$to], $ids[$d]];
            [$times[$d], $times[$to]] = [$times[$to], $times[$d]];
            return [$ids, $times];
        }, ['what' => 'move', 'day' => $d + 1, 'dir' => $dir]);
    }

    /** Ang mensahe ng Day N (mula sa /chatblast/campaigns). */
    public function stepMessage(Request $request, int $id)
    {
        $this->checkAccess();
        $d = $this->day($request);
        $message = (int) $request->input('message_id');
        if (!\App\Models\ChatblastMessage::visible($message)) return response()->json(['error' => 'No such message.'], 422); // spec 415

        $seen = $this->seen($request);

        return $this->steps($id, function (array $ids, array $times) use ($d, $message, $seen, &$old) {
            $seen($ids, $d);
            if (!isset($ids[$d])) throw new InvalidArgumentException('No such step.');
            $old = $ids[$d];
            $ids[$d] = $message;
            return [$ids, $times];
        }, ['what' => 'step_message', 'day' => $d + 1, 'old' => &$old, 'new' => $message]);
    }

    /** Ang sariling oras ng Day N (walang laman = ang mga oras ng sequence). */
    public function stepTimes(Request $request, int $id)
    {
        $this->checkAccess();
        $d = $this->day($request);
        $new = $request->input('times') ?? [];
        $old = $request->has('old') ? self::norm('send_times', $request->input('old')) : null;

        $seen = $this->seen($request);

        return $this->steps($id, function (array $ids, array $times) use ($d, $new, $seen, $old) {
            $seen($ids, $d);
            if (!isset($ids[$d])) throw new InvalidArgumentException('No such step.');
            if ($old !== null && $old !== self::norm('send_times', $times[$d] ?? [])) throw new InvalidArgumentException(self::STALE);
            $times[$d] = $new ?: null;
            return [$ids, $times];
        }, ['what' => 'step_times', 'day' => $d + 1, 'new' => $new]);
    }

    private function steps(int $id, callable $change, array $entry)
    {
        ChatblastCampaign::findOrFail($id);
        try {
            $changed = $this->chatblast->editSteps($id, $change, Auth::id(), $entry);
        } catch (InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }
        $c = ChatblastCampaign::findOrFail($id);

        return response()->json(['changed' => $changed, 'step_messages' => $c->step_messages, 'step_times' => $c->step_times]);
    }

    /**
     * Ang nakita ng user sa page: ilang step (steps) at ang mensahe ng step na binabago (expect). Kapag iba na (hal. may
     * inalis na step sa ibang tab, kaya nausog ang mga araw), hindi itinutuloy ang pagbabago. Walang laman = walang bantay.
     */
    private function seen(Request $request): callable
    {
        $count = is_numeric($request->input('steps')) ? (int) $request->input('steps') : null;
        $expect = is_numeric($request->input('expect')) ? (int) $request->input('expect') : null;

        return function (array $ids, int $index) use ($count, $expect) {
            if ($count !== null && count($ids) !== $count) throw new InvalidArgumentException(self::STALE);
            if ($expect !== null && $index >= 0 && (int) ($ids[$index] ?? 0) !== $expect) throw new InvalidArgumentException(self::STALE);
        };
    }

    private function day(Request $request): int
    {
        $day = $request->input('day');
        return is_numeric($day) ? (int) $day - 1 : -1;
    }

    /**
     * Ang settings mula sa request (ang ibinigay lang kapag binabago; lahat ng kailangan kapag bago).
     * @return array{0: array<string, mixed>, 1: ?string} [data, error]
     */
    private function fields(Request $request, ?ChatblastCampaign $c): array
    {
        $data = [];
        $has = fn (string $k) => $c === null || $request->has($k);

        if ($has('name')) {
            $name = $request->input('name');
            if (!is_string($name) || trim($name) === '' || mb_strlen(trim($name)) > self::MAX_NAME) return [[], 'Name: 1 to ' . self::MAX_NAME . ' characters.'];
            $data['name'] = trim($name);
        }
        if ($has('statuses')) {
            $statuses = $request->input('statuses');
            $allowed = array_unique(array_merge($this->jntStatuses(), (array) ($c?->statuses ?? [])));
            if (!is_array($statuses) || !$statuses || count($statuses) > self::MAX_STATUSES) return [[], 'Pick 1 to ' . self::MAX_STATUSES . ' J&T statuses.'];
            foreach ($statuses as $s) {
                if (!is_string($s) || !in_array($s, $allowed, true)) return [[], 'Unknown J&T status.'];
            }
            $data['statuses'] = array_values(array_unique($statuses));
        }
        if ($has('pages')) {
            $pages = $request->input('pages') ?? [];
            if (!is_array($pages) || count($pages) > self::MAX_PAGES) return [[], 'Pages: a list (empty = all).'];
            $team = TeamScope::byChart();
            $kept = array_map(fn ($p) => TeamScope::key($p), (array) ($c?->pages ?? []));
            foreach ($pages as $p) {
                if (!is_string($p) || trim($p) === '' || mb_strlen($p) > 255) return [[], 'Pages: page names only.'];
                if (Company::ofPage($p) !== Company::current()) return [[], 'Pages: unknown page "' . trim($p) . '".']; // spec 368b
                // Spec 415: with the org chart switch on, a page added here is one of the person's team (one already on the
                // sequence stays).
                if (!TeamScope::has($team, $p) && !in_array(TeamScope::key($p), $kept, true)) return [[], 'Pages: unknown page "' . trim($p) . '".'];
            }
            $data['pages'] = $pages ? array_values(array_unique(array_map('trim', $pages))) : null;
        }
        if ($has('window_days')) {
            $w = $request->input('window_days');
            if (!is_numeric($w) || (int) $w != $w || $w < 1 || $w > self::MAX_WINDOW) return [[], 'Window: 1 to ' . self::MAX_WINDOW . ' days.'];
            $data['window_days'] = (int) $w;
        }
        if ($c === null || $request->has('send_times')) {
            $times = $request->input('send_times') ?? ($c === null ? ['09:00'] : []);
            if (($error = Chatblast::invalidTimes(is_array($times) ? array_values($times) : $times)) !== null) return [[], 'Send times: ' . $error];
            $times = array_values(array_unique($times));
            sort($times);
            $data['send_times'] = $times;
        }
        if ($request->has('send_range')) {
            $range = $request->input('send_range');
            if (is_array($range) && ($range['every'] ?? null) === null) $range['every'] = 1; // wala o null: bawat oras
            if (is_array($range) && is_numeric($range['every']) && (int) $range['every'] == $range['every']) $range['every'] = (int) $range['every'];
            if (($error = ChatblastSchedule::invalidRange($range)) !== null) return [[], 'Every N hours: ' . $error];
            $data['send_range'] = $range === null ? null : ['start' => $range['start'], 'end' => $range['end'], 'every' => $range['every']];
        }
        if ($request->has('weekdays')) {
            $days = $request->input('weekdays');
            if (!is_array($days) || !$days) return [[], 'Days: pick at least one (Mon to Sun).'];
            foreach ($days as $d) {
                if (!is_int($d) && !(is_string($d) && ctype_digit($d)) || (int) $d < 1 || (int) $d > 7) return [[], 'Days: 1 (Mon) to 7 (Sun).'];
            }
            $days = array_values(array_unique(array_map('intval', $days)));
            sort($days);
            $data['weekdays'] = count($days) === 7 ? null : $days; // lahat = araw-araw
        }
        if ($request->has('daily_cap')) {
            $cap = $request->input('daily_cap');
            if ($cap !== null && $cap !== '' && (!is_numeric($cap) || (int) $cap != $cap || $cap < 1 || $cap > self::MAX_CAP)) {
                return [[], 'Cap: 1 to ' . number_format(self::MAX_CAP) . ' per page per day, or empty.'];
            }
            $data['daily_cap'] = $cap === null || $cap === '' ? null : (int) $cap;
        }
        if ($c === null || $request->has('requires_on_delivery')) {
            $data['requires_on_delivery'] = $request->boolean('requires_on_delivery');
        }

        $statuses = $data['statuses'] ?? (array) ($c?->statuses ?? []);
        if (($data['requires_on_delivery'] ?? $c?->requires_on_delivery) && $statuses !== ['Delivering']) {
            return [[], '"Requires On Delivery" is only for a Delivering trigger.'];
        }

        return [$data, null];
    }

    /**
     * Ang mga pares ng naka-on na campaign na may parehong status at page: ang waybill ay isang mensahe lang kada araw
     * para sa parehong status, kaya ang isa sa kanila ang lalaktawan. Hal. "\"A\" at \"B\": In Transit sa Page Uno".
     * @param  array<int, ChatblastCampaign> $campaigns
     * @return array<int, string>
     */
    private function overlaps(array $campaigns): array
    {
        $out = [];
        foreach ($campaigns as $i => $a) {
            foreach (array_slice($campaigns, $i + 1) as $b) {
                $statuses = array_values(array_intersect((array) $a->statuses, (array) $b->statuses));
                if (!$statuses) continue;
                if (!$a->pages && !$b->pages) $pages = ['all pages'];
                elseif (!$a->pages || !$b->pages) $pages = (array) ($a->pages ?: $b->pages);
                else {
                    $keys = array_map(fn ($p) => $this->settings->pageKey((string) $p), $a->pages);
                    $pages = array_values(array_filter($b->pages, fn ($p) => in_array($this->settings->pageKey((string) $p), $keys, true)));
                }
                if ($pages) $out[] = '"' . $a->name . '" and "' . $b->name . '": ' . implode(', ', $statuses) . ' on ' . implode(', ', $pages);
            }
        }

        return $out;
    }

    /**
     * Ang mga J&T status na nasa from_jnts (ang mapagpipilian ng trigger), naka-cache nang 10 minuto. Spec 368c amendment 1: the J&T
     * rows of the company (host_scope, NULL = the server's own), cached per company (today's key and query with one company).
     */
    private function jntStatuses(): array
    {
        return Cache::remember('chatblast.jnt-statuses' . Company::cacheSuffix(), 600, fn () => Company::scopeHost(DB::table('from_jnts'))->whereNotNull('status')->where('status', '<>', '')
            ->distinct()->orderBy('status')->pluck('status')->map(fn ($s) => (string) $s)->all());
    }

    private function present(ChatblastCampaign $c): array
    {
        return [
            'id' => $c->id, 'kind' => $c->kind, 'name' => $c->name, 'statuses' => $c->statuses, 'pages' => $c->pages,
            'window_days' => $c->window_days, 'send_times' => $c->send_times ?? [], 'requires_on_delivery' => $c->requires_on_delivery,
            'mode' => $c->mode, 'active' => $c->active, 'days' => count((array) $c->days),
            'weekdays' => $c->weekdays, 'step_times' => $c->step_times, 'daily_cap' => $c->daily_cap, 'send_range' => $c->send_range,
            'mode_changed_at' => $c->mode_changed_at?->timezone('Asia/Manila')->format('Y-m-d H:i'),
        ];
    }
}
