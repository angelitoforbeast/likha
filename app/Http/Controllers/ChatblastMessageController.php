<?php

namespace App\Http\Controllers;

use App\Models\BotcakeMessage;
use App\Models\ChatblastCampaign;
use App\Models\ChatblastMessage;
use App\Services\Chatblast;
use App\Services\PageSettings;
use App\Support\Company;
use App\Support\NavAccess;
use App\Support\OrgChart\TeamScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * /chatblast/campaigns, "Mga mensahe" (gaya ng mga flow sa Botcake): bawat mensahe ay may pangalan at mga bersyon (A,
 * B, …) na ine-edit sa lugar, kung saan ito ginagamit, at ilan ang naipadala. Ang sequence (/chatblast/sequence) ang
 * pumipili ng mensahe ng bawat step. Access gaya ng /chatblast (NavAccess; CEO laging pasok, 404 sa iba).
 */
class ChatblastMessageController extends Controller
{
    private const MAX_NAME = 140;
    public const SENT_DAYS = 30; // ang bilang ng naipadala sa page ay sa huling 30 araw lang
    private const STALE = 'Reload the page: this version changed in another tab.';

    public function __construct(private Chatblast $chatblast, private PageSettings $settings)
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

        return view('chatblast.messages', ['placeholders' => Chatblast::PLACEHOLDERS]);
    }

    /** Lahat ng mensahe: mga bersyon, kung saan ginagamit (sequence at step), at ilan ang naipadala kada bersyon. */
    public function data()
    {
        $this->checkAccess();

        $campaigns = ChatblastCampaign::orderBy('id')->get(['id', 'kind', 'name', 'step_messages', 'active']);
        $used = [];
        foreach ($campaigns as $c) {
            foreach ((array) $c->step_messages as $i => $id) $used[(int) $id][] = ['campaign_id' => $c->id, 'name' => $c->name, 'kind' => $c->kind, 'day' => $i + 1];
        }
        // Ang naipadala ng bawat (sequence, step, bersyon) ay bilang ng mensaheng nasa step na iyon ngayon.
        $sent = [];
        // Spec 368b: the company's pages; spec 415: its team's pages when the "page access follows the org chart" switch is on.
        $team = TeamScope::byChart();
        // Spec 419 amendment 2: the sent counts keep to the teams picked in the Team filter; the page list stays the person's.
        TeamScope::narrow(Company::scope(BotcakeMessage::where('sent_at', '>=', now()->subDays(self::SENT_DAYS)), 'page_name'), 'page_name', TeamScope::picked($team))->where('is_test', false)->where('status', 'sent')
            ->selectRaw('kind, day, version, COUNT(*) AS n')->groupBy('kind', 'day', 'version')->get()
            ->each(function ($r) use (&$sent) { $sent[$r->kind . '|' . $r->day][(string) $r->version] = (int) $r->n; });

        // Spec 415: the company's messages and the ones its sequences send.
        $messages = ChatblastMessage::ofCompany()->orderBy('name')->get(['id', 'name', 'versions'])->map(function ($m) use ($used, $sent) {
            $counts = [];
            foreach ($used[$m->id] ?? [] as $u) {
                foreach ($sent[$u['kind'] . '|' . $u['day']] ?? [] as $v => $n) $counts[$v] = ($counts[$v] ?? 0) + $n;
            }
            return ['id' => $m->id, 'name' => $m->name, 'versions' => $m->versions,
                'used' => array_map(fn ($u) => array_diff_key($u, ['kind' => 1]), $used[$m->id] ?? []), 'sent' => $counts, 'sent_total' => array_sum($counts)];
        })->values()->all();

        return response()->json([
            'messages'  => $messages,
            'campaigns' => $campaigns->map(fn ($c) => ['id' => $c->id, 'name' => $c->name])->all(),
            'pages'     => TeamScope::names($team, array_values(array_filter($this->settings->pagesWith('botcake', Chatblast::REQUIRED), fn ($p) => Company::ofPage($p) === Company::current()))), // spec 368b, 415
            'sent_days' => self::SENT_DAYS,
        ]);
    }

    /** Bagong mensahe na may isang bersyon. */
    public function store(Request $request)
    {
        $this->checkAccess();
        $name = $this->name($request->input('name'));
        if ($name === null) return response()->json(['error' => 'Name: 1 to ' . self::MAX_NAME . ' characters.'], 422);
        if (ChatblastMessage::nameTaken($name)) return response()->json(['error' => 'A message with this name already exists.'], 422); // spec 415: per company
        if (($error = $this->chatblast->invalid([[$request->input('text')]])) !== null) return response()->json(['error' => str_replace('Day 1', 'Message', $error)], 422);

        $m = new ChatblastMessage(['name' => $name, 'versions' => [trim((string) $request->input('text'))]]);
        Chatblast::log($m, Auth::id(), ['what' => 'create']);
        if (!$this->saved($m)) return response()->json(['error' => 'A message with this name already exists.'], 422);

        return response()->json(['message' => ['id' => $m->id, 'name' => $m->name, 'versions' => $m->versions]], 201);
    }

    /** Palitan ang pangalan (hindi nagbabago ang mga sequence: ayon sa id ang step). */
    public function rename(Request $request, int $id)
    {
        $this->checkAccess();
        $m = ChatblastMessage::ofCompany()->findOrFail($id); // spec 415
        $name = $this->name($request->input('name'));
        if ($name === null) return response()->json(['error' => 'Name: 1 to ' . self::MAX_NAME . ' characters.'], 422);
        if (ChatblastMessage::nameTaken($name, $id)) return response()->json(['error' => 'A message with this name already exists.'], 422);

        Chatblast::log($m, Auth::id(), ['what' => 'rename', 'old' => $m->name, 'new' => $name]);
        $m->name = $name;
        if (!$this->saved($m)) return response()->json(['error' => 'A message with this name already exists.'], 422);

        return response()->json(['name' => $m->name]);
    }

    /** Kopya ng mensahe ("<pangalan> (kopya)"), para baguhin nang hindi ginagalaw ang ginagamit. */
    public function duplicate(int $id)
    {
        $this->checkAccess();
        $src = ChatblastMessage::ofCompany()->findOrFail($id); // spec 415
        $m = new ChatblastMessage(['name' => $this->chatblast->freeName($src->name . ' (copy)'), 'versions' => $src->versions]);
        Chatblast::log($m, Auth::id(), ['what' => 'duplicate', 'of' => $src->id]);
        if (!$this->saved($m)) return response()->json(['error' => 'A message with this name already exists.'], 422);

        return response()->json(['message' => ['id' => $m->id, 'name' => $m->name, 'versions' => $m->versions]], 201);
    }

    /** Alisin ang mensahe na hindi ginagamit ng anumang sequence. */
    public function destroy(int $id)
    {
        $this->checkAccess();

        return DB::transaction(function () use ($id) {
            $m = ChatblastMessage::ofCompany()->whereKey($id)->lockForUpdate()->firstOrFail(); // spec 415
            $users = $this->chatblast->allCompaniesUsersOf([$m->id]);
            if ($users->isNotEmpty()) {
                return response()->json(['error' => 'Still used by ' . Chatblast::usedBy($users) . '; change that step first.'], 422);
            }
            $m->delete();

            return response()->json(['deleted' => true]);
        });
    }

    /** Ang text ng isang bersyon (old: ang nakita ng user; kapag iba na, hindi pinapalitan). */
    public function text(Request $request, int $id)
    {
        $this->checkAccess();
        $v = $this->version($request);
        $expect = $this->expected($request);
        $text = $request->input('text');
        if (!is_string($text)) return response()->json(['error' => 'No text.'], 422);

        return $this->edit($id, function (array $versions) use ($v, $text, $expect, &$old) {
            if (!isset($versions[$v])) throw new InvalidArgumentException('No such version.');
            if ($expect !== null && $versions[$v] !== $expect) throw new InvalidArgumentException(self::STALE);
            $old = $versions[$v];
            $versions[$v] = $text;
            return $versions;
        }, ['what' => 'text', 'version' => Chatblast::label(max(0, $v)), 'old' => &$old, 'new' => trim($text)]);
    }

    /** Bagong bersyon: kopya ng A. */
    public function addVersion(int $id)
    {
        $this->checkAccess();

        return $this->edit($id, function (array $versions) {
            $versions[] = $versions[0];
            return $versions;
        }, ['what' => 'add_version']);
    }

    /** Alisin ang isang bersyon (kahit isa ang natitira). */
    public function removeVersion(Request $request, int $id)
    {
        $this->checkAccess();
        $v = $this->version($request);
        $expect = $this->expected($request);

        return $this->edit($id, function (array $versions) use ($v, $expect, &$old) {
            if (!isset($versions[$v])) throw new InvalidArgumentException('No such version.');
            if ($expect !== null && $versions[$v] !== $expect) throw new InvalidArgumentException(self::STALE);
            $old = $versions[$v];
            array_splice($versions, $v, 1);
            return $versions;
        }, ['what' => 'remove_version', 'version' => Chatblast::label(max(0, $v)), 'old' => &$old]);
    }

    private function edit(int $id, callable $change, array $entry)
    {
        ChatblastMessage::ofCompany()->findOrFail($id); // spec 415
        try {
            $changed = $this->chatblast->editMessage($id, $change, Auth::id(), $entry);
        } catch (InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return response()->json(['changed' => $changed, 'versions' => ChatblastMessage::findOrFail($id)->versions]);
    }

    /** I-save; false kapag naunahan ng ibang request ang parehong pangalan (unique). */
    private function saved(ChatblastMessage $m): bool
    {
        try {
            $m->save();
            return true;
        } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
            return false;
        }
    }

    private function name(mixed $name): ?string
    {
        return is_string($name) && trim($name) !== '' && mb_strlen(trim($name)) <= self::MAX_NAME ? trim($name) : null;
    }

    private function version(Request $request): int
    {
        $v = $request->input('version');
        return is_string($v) && preg_match('/^[A-Z]$/', $v) ? ord($v) - 65 : -1;
    }

    private function expected(Request $request): ?string
    {
        $old = $request->input('old');
        return is_string($old) ? $old : null;
    }
}
