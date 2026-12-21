<?php

namespace App\Http\Controllers;

use App\Services\Bookings\GenericBookingFlow;
use App\Services\Chatbot\DefaultFlows;
use App\Services\Chatbot\GenerateTemplates;
use App\Support\PageType;
use App\Support\PlatformAdmins;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

/**
 * Spec 441: /platform/page-defaults, the default flow of each business type (DefaultFlows), for the platform admins only
 * (404 for everyone else, before anything is read, as /platform/companies) and, amendment 441-1, on the platform's own
 * host only (PlatformHostOnly in the route). Per type: the flow in use (since its date) and the scheduled ones (Cancel);
 * a flow select and an Effective from date (Save); Remove; History. The Appointments row also offers "Create generic
 * booking flow" (GenericBookingFlow, made once). Replaces spec 437's text defaults.
 */
class PlatformDefaultFlowController extends Controller
{
    private function admin(): int
    {
        $user = Auth::user();
        if ($user === null || !PlatformAdmins::is($user)) abort(404);

        return (int) $user->id;
    }

    private static function type(mixed $v): string
    {
        $v = is_string($v) ? mb_strtolower(trim($v)) : '';

        return isset(PageType::TYPES[$v]) ? $v : array_key_first(PageType::TYPES);
    }

    public function index(Request $request)
    {
        $this->admin();
        $versions = DefaultFlows::versions();
        $choices = DefaultFlows::choices();
        $names = array_column($choices, 'name', 'id');
        $rows = [];
        foreach (PageType::TYPES as $type => $label) {
            $in = DefaultFlows::inUse($type, null, $versions);
            $rows[$type] = [
                'type' => $type, 'label' => $label,
                'in_use' => $in === null ? null : $in + ['name' => $names[$in['flow_id']] ?? self::flowName($in['flow_id'])],
                'problem' => DefaultFlows::problem($in),
                'scheduled' => array_map(fn ($s) => $s + ['name' => $names[$s['flow_id']] ?? self::flowName($s['flow_id']), 'problem' => DefaultFlows::problem($s)],
                    DefaultFlows::scheduled($type, null, $versions)),
            ];
        }
        $generic = GenericBookingFlow::find();

        return view('platform.page-defaults', [
            'rows' => $rows, 'choices' => $choices, 'today' => DefaultFlows::today(),
            'generic' => $generic ? ['id' => (int) $generic->id, 'name' => (string) $generic->name] : null,
            'templates' => $this->templates($request->query('template', session('template'))),
        ]);
    }

    /** Spec 456: the Generate templates section: the entries by group, the edited ones, the one open (with its text). */
    private function templates(mixed $open): array
    {
        $entries = GenerateTemplates::entries();
        $open = is_string($open) && isset($entries[$open]) ? $open : null;

        return ['groups' => GenerateTemplates::groups(), 'saved' => GenerateTemplates::saved(), 'open' => $open, 'text' => $open === null ? '' : $entries[$open],
            'help' => $open !== null && (str_starts_with($open, 'prompt_') || str_starts_with($open, 'ai.'))
                ? 'Variables are written {{NAME}} and only those are replaced.'
                : 'Variables: {{item}}, {{final_pay}}, {{slot.hook}}. Blocks: {{#if paid}} … {{#else}} … {{/if}}, {{#f upper|bold_sans}} … {{/f}}; parts: {{>price}}.'];
    }

    /** Spec 456: Save of a Generate template (the house text again, or an empty one, resets it). */
    public function saveTemplate(Request $request)
    {
        $admin = $this->admin();
        $name = (string) $request->input('name', '');
        $error = GenerateTemplates::save($name, $request->input('text'), $admin);
        $back = '/platform/page-defaults?template=' . rawurlencode($name) . '#generate-templates';
        if ($error !== null) return redirect($back)->withErrors(['template' => $error])->withInput($request->only(['text']));

        return redirect($back)->with('success', 'Generate template saved: ' . GenerateTemplates::label($name) . '. Pages change only when someone generates and saves them.');
    }

    public function resetTemplate(Request $request)
    {
        $admin = $this->admin();
        $name = (string) $request->input('name', '');
        $error = GenerateTemplates::reset($name, $admin);
        $back = '/platform/page-defaults?template=' . rawurlencode($name) . '#generate-templates';
        if ($error !== null) return redirect($back)->withErrors(['template' => $error]);

        return redirect($back)->with('success', 'Generate template back to the house text: ' . GenerateTemplates::label($name) . '.');
    }

    public function save(Request $request)
    {
        $admin = $this->admin();
        $type = self::type($request->input('type'));
        $error = DefaultFlows::save($request->input('type'), $request->input('flow_id'), $request->input('from'), $admin);
        if ($error !== null) return redirect($this->back($type))->withErrors(['default' => $error])->with('default_type', $type)->withInput($request->only(['flow_id', 'from']));

        return redirect($this->back($type))->with('success', 'Default flow of ' . PageType::TYPES[$type] . ' pages saved: '
            . self::flowName((int) $request->input('flow_id')) . ', from ' . $request->input('from') . '.');
    }

    public function remove(Request $request)
    {
        $admin = $this->admin();
        $type = self::type($request->input('type'));
        $from = (string) $request->input('from', '');
        $error = DefaultFlows::remove($request->input('type'), $from, $admin);
        if ($error !== null) return redirect($this->back($type))->withErrors(['default' => $error])->with('default_type', $type);

        return redirect($this->back($type))->with('success', $from > DefaultFlows::today()
            ? 'Scheduled default flow of ' . PageType::TYPES[$type] . ' pages cancelled (from ' . $from . ').'
            : 'Default flow of ' . PageType::TYPES[$type] . ' pages removed: pages without a flow of their own have no flow.');
    }

    /** "Create generic booking flow": the published flow "Booking – default", made once (GenericBookingFlow). */
    public function genericBookingFlow()
    {
        $admin = $this->admin();
        try {
            $made = GenericBookingFlow::create($admin);
        } catch (\RuntimeException $e) {
            report($e);

            return redirect($this->back('appointments'))->withErrors(['default' => 'The generic booking flow could not be made. Try again.'])->with('default_type', 'appointments');
        }
        if ($made['created']) Log::notice('GENERIC_BOOKING_FLOW_CREATED', ['flow' => (int) $made['flow']->id, 'by' => $admin]);

        return redirect($this->back('appointments'))->with('success', $made['created']
            ? 'Generic booking flow made: "' . $made['flow']->name . '". Pick it as the Appointments default below.'
            : 'The generic booking flow is already there: "' . $made['flow']->name . '".');
    }

    public function history(Request $request)
    {
        $this->admin();
        $type = self::type($request->query('type'));

        return view('platform.default-flow-history', ['type' => $type, 'types' => PageType::TYPES, 'versions' => DefaultFlows::history($type)]);
    }

    private static function flowName(int $id): string
    {
        $flow = $id > 0 ? \App\Models\ChatbotFlow::find($id) : null;

        return $flow ? (string) $flow->name : 'Flow #' . $id . ' (deleted)';
    }

    private function back(string $type): string
    {
        return '/platform/page-defaults#t-' . $type;
    }
}
