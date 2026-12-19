<?php

namespace App\Http\Controllers;

use App\Services\Chatbot\PageDefaults;
use App\Support\PageType;
use App\Support\PlatformAdmins;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Spec 437: /platform/page-defaults, the default page content of each business type (PageDefaults), for the platform
 * admins only (404 for everyone else, before anything is read, as /platform/companies). On the site only: the bot has
 * no route to it. Tabs Orders / Appointments; per field the default in use (since its date) and the scheduled ones;
 * Edit (text and Effective from), Remove, and History of every saved version.
 */
class PlatformPageDefaultsController extends Controller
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
        $type = self::type($request->query('type'));
        $versions = PageDefaults::versions();
        $inUse = PageDefaults::inUse($type, null, $versions);
        $scheduled = PageDefaults::scheduled($type, null, $versions);
        $rows = [];
        foreach (PageDefaults::fieldsFor($type) as $key => $f) {
            $rows[] = $f + ['in_use' => $inUse[$key] ?? null, 'scheduled' => $scheduled[$key] ?? []];
        }

        return view('platform.page-defaults', [
            'type' => $type, 'types' => PageType::TYPES, 'rows' => $rows, 'today' => PageDefaults::today(),
            'set' => count($inUse), 'pending' => array_sum(array_map('count', $scheduled)),
        ]);
    }

    public function save(Request $request)
    {
        $admin = $this->admin();
        $type = self::type($request->input('type'));
        $field = (string) $request->input('field', '');
        $error = PageDefaults::save($request->input('type'), $field, $request->input('value'), $request->input('from'), $admin);
        if ($error !== null) {
            return redirect($this->back($type, $field))->withErrors(['default' => $error])->with('default_field', $field)->withInput($request->only(['value', 'from']));
        }

        return redirect($this->back($type, $field))->with('success', 'Default saved: ' . $this->label($type, $field) . ', from ' . $request->input('from') . '.');
    }

    public function remove(Request $request)
    {
        $admin = $this->admin();
        $type = self::type($request->input('type'));
        $field = (string) $request->input('field', '');
        $error = PageDefaults::remove($request->input('type'), $field, $request->input('from'), $admin);
        if ($error !== null) return redirect($this->back($type, $field))->withErrors(['default' => $error])->with('default_field', $field);

        return redirect($this->back($type, $field))->with('success', 'Default removed: ' . $this->label($type, $field) . '.');
    }

    public function history(Request $request)
    {
        $this->admin();
        $type = self::type($request->query('type'));
        $field = mb_strtolower(trim((string) $request->query('field', '')));
        $label = $this->label($type, $field);

        return view('platform.page-default-history', [
            'type' => $type, 'types' => PageType::TYPES, 'field' => $field, 'label' => $label,
            'versions' => PageDefaults::history($type, $field),
        ]);
    }

    private function label(string $type, string $field): string
    {
        return PageDefaults::fieldsFor($type)[$field]['label'] ?? $field;
    }

    private function back(string $type, string $field): string
    {
        return '/platform/page-defaults?type=' . rawurlencode($type) . (preg_match('/^[a-z0-9_]{1,100}$/', $field) ? '#f-' . $field : '');
    }
}
