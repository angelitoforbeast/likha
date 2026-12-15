<?php

namespace App\Http\Controllers;

use App\Services\Chatbot\GatewayFailover;
use App\Services\PageSettings;
use App\Support\NavAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Spec 324: /chatbot/failover, the rules of the gateway failover (GatewayFailover). Every error class with its meaning,
 * whether it is tried on Botcake and whether it counts toward the switch; N, M, the probe interval and the return count;
 * the on/off; the codes seen for the first time. Access like /chatbot/health; saving is the CEO's, all or nothing, as rows
 * of the reserved page "_all" (with history, so Changes shows who changed what).
 */
class ChatbotFailoverController extends Controller
{
    public function __construct(private GatewayFailover $failover, private PageSettings $settings)
    {
    }

    private function role(): string
    {
        $raw = Auth::user()?->employeeProfile?->role ?? Auth::user()?->role ?? '';

        return preg_replace('/\s+/u', ' ', trim((string) $raw));
    }

    public function index()
    {
        if (!NavAccess::allows($this->role(), '/chatblast')) abort(403);

        return view('chatbot.failover', ['rules' => $this->failover->rules(), 'numbers' => $this->failover->numbers(), 'on' => GatewayFailover::on(),
            'newCodes' => $this->failover->newCodes(), 'classes' => GatewayFailover::CLASSES, 'labels' => GatewayFailover::LABELS, 'isCeo' => \App\Support\AccountRoles::isCeoOrOwner($this->role())]);
    }

    public function save(Request $request)
    {
        if (!\App\Support\AccountRoles::isCeoOrOwner($this->role())) abort(403);

        $rules = ['numbers' => ['required', 'array'], 'enabled' => ['nullable', 'in:0,1'], 'rules' => ['nullable', 'array'], 'add' => ['nullable', 'array']];
        foreach (GatewayFailover::NUMBERS as $k => [$min, $max]) $rules['numbers.' . $k] = ['required', 'integer', 'min:' . $min, 'max:' . $max];
        $v = Validator::make($request->all(), $rules, [], array_combine(array_map(fn ($k) => 'numbers.' . $k, array_keys(GatewayFailover::LABELS)), GatewayFailover::LABELS));
        $known = $this->failover->rules();
        $changes = [];
        $v->after(function ($v) use ($request, $known, &$changes) {
            foreach ((array) $request->input('rules', []) as $id => $r) {
                $id = (string) $id;
                if (!isset($known[$id]) || !is_array($r)) {
                    $v->errors()->add('rules', 'Unknown class: ' . e($id));
                    continue;
                }
                if ($e = $this->ruleError($r)) $v->errors()->add('rules.' . $id, $id . ': ' . $e);
                else $changes[$id] = $this->rule($r);
            }
            // A new class from the screen (a new code, or a held/unreachable reason): its id and the same fields.
            $add = (array) $request->input('add', []);
            $id = strtolower(trim((string) ($add['id'] ?? '')));
            if ($id === '') return;
            if (!GatewayFailover::validId($id)) {
                $v->errors()->add('add.id', 'New class: use code.subcode (2022.1404132), code.any, any.subcode, held.<reason> or unreachable.<reason>.');
                return;
            }
            if ($e = $this->ruleError($add)) $v->errors()->add('add', 'New class: ' . $e);
            else $changes[$id] = $this->rule($add);
        });
        $v->validate();

        $user = Auth::id();
        DB::transaction(function () use ($request, $changes, $known, $user) {
            foreach (array_keys(GatewayFailover::NUMBERS) as $k) {
                $this->settings->set(\App\Support\Company::allPage(), GatewayFailover::PROVIDER, GatewayFailover::PREFIX . $k, (string) (int) $request->input('numbers.' . $k), false, $user, true);
            }
            if ($request->filled('enabled')) $this->settings->set(\App\Support\Company::allPage(), GatewayFailover::PROVIDER, GatewayFailover::PREFIX . 'enabled', (string) $request->input('enabled'), false, $user, true);
            foreach ($changes as $id => $r) {
                $now = $known[$id] ?? null;
                // An unchanged seeded class writes no row (the seed stays the source).
                if ($now !== null && !$now['changed'] && $now['meaning'] === $r['meaning'] && $now['class'] === $r['class'] && $now['botcake'] === $r['botcake'] && $now['counts'] === $r['counts']) continue;
                $this->settings->set(\App\Support\Company::allPage(), GatewayFailover::PROVIDER, GatewayFailover::PREFIX . 'rule.' . $id,
                    json_encode($r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), false, $user, true);
            }
        });

        return redirect()->route('chatbot.failover')->with('status', 'Failover rules saved. The next send follows them.');
    }

    private function ruleError(array $r): ?string
    {
        if (!isset(GatewayFailover::CLASSES[(string) ($r['class'] ?? '')])) return 'pick a class';
        if (!in_array((string) ($r['botcake'] ?? ''), ['0', '1'], true) || !in_array((string) ($r['counts'] ?? ''), ['0', '1'], true)) return 'pick yes or no';
        if (mb_strlen(trim((string) ($r['meaning'] ?? ''))) > 200) return 'the meaning is 200 characters at most';

        return null;
    }

    /** @return array{meaning: string, class: string, botcake: bool, counts: bool} */
    private function rule(array $r): array
    {
        return ['meaning' => trim(strip_tags((string) ($r['meaning'] ?? ''))), 'class' => (string) $r['class'], 'botcake' => (string) $r['botcake'] === '1', 'counts' => (string) $r['counts'] === '1'];
    }
}
