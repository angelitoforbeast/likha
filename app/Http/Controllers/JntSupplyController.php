<?php

namespace App\Http\Controllers;

use App\Models\Cogs;
use App\Models\FeeSetting;
use App\Models\ItemClassRule;
use App\Models\ItemClassThreshold;
use App\Models\PageItemSetting;
use App\Models\SupplyExcludedPage;
use App\Models\SupplyItemSetting;
use App\Models\SupplySetting;
use App\Services\Jnt\SupplyReport;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class JntSupplyController extends Controller
{
    // -----------------------------------------------------------------------
    // GET /jnt/supply (spec 397: the work is in SupplyReport, which the bot's read calls too)
    // -----------------------------------------------------------------------
    public function index(Request $request, SupplyReport $report)
    {
        $data = $report->build($request, Auth::user());
        if (isset($data['debug'])) {
            return response()->json($data['debug'], 200, [], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        }

        return view('jnt.supply', $data);
    }

    // -----------------------------------------------------------------------
    // GET /jnt/supply/config — CEO-only admin page:
    // Classification Rules CRUD + Other Settings (lifecycle / velocity defaults)
    // -----------------------------------------------------------------------
    public function config()
    {
        $isCeo = \App\Support\AccountRoles::isCeoOrOwner(Auth::user()?->employeeProfile?->role);
        if (!$isCeo) abort(403);

        $classRules        = ItemClassRule::ordered()->get();
        $classPalette      = ItemClassRule::palette();
        $supplySettingsAll = SupplySetting::orderBy('group')->orderBy('sort_order')->get();

        // Days Last Order — color rules (CEO-editable). Stored as JSON in
        // app_settings. Each rule has { op, value, color, label }, evaluated
        // top-to-bottom; first match wins.
        $colorRules = app(SupplyReport::class)->loadColorRules();

        return view('jnt.supply_config', compact(
            'classRules', 'classPalette', 'supplySettingsAll', 'isCeo', 'colorRules'
        ));
    }


    // POST /jnt/supply/dlo-color-rules — CEO only, save the rules JSON.
    public function saveDloColorRules(Request $request)
    {
        $role = Auth::user()?->employeeProfile?->role;
        if (!\App\Support\AccountRoles::isCeoOrOwner($role)) return response()->json(['error' => 'Unauthorized'], 403);

        $rules = $request->input('rules');
        if (is_string($rules)) {
            $decoded = json_decode($rules, true);
            $rules   = is_array($decoded) ? $decoded : null;
        }
        if (!is_array($rules)) {
            return response()->json(['ok' => false, 'error' => 'Invalid rules payload'], 422);
        }

        // Sanitize each rule.
        $clean = [];
        $allowedOps = ['>', '>=', '=', '<=', '<'];
        foreach ($rules as $r) {
            if (!is_array($r)) continue;
            $op = (string) ($r['op'] ?? '');
            if (!in_array($op, $allowedOps, true)) continue;
            $val = $r['value'] ?? null;
            if (!is_numeric($val)) continue;
            $color = trim((string) ($r['color'] ?? ''));
            if (!preg_match('/^#[0-9a-fA-F]{6}$/', $color)) $color = '#6b7280';
            $label = trim((string) ($r['label'] ?? ''));
            if (mb_strlen($label) > 40) $label = mb_substr($label, 0, 40);
            $clean[] = [
                'op'    => $op,
                'value' => (float) $val,
                'color' => strtolower($color),
                'label' => $label,
                'bold'  => !empty($r['bold']),
            ];
            if (count($clean) >= 20) break;
        }

        $json = json_encode($clean, JSON_UNESCAPED_SLASHES);
        DB::table('app_settings')->updateOrInsert(
            ['key' => \App\Support\CompanySetting::writeKey('supply_dlo_color_rules')],
            ['value' => $json, 'updated_at' => now(), 'created_at' => now()]
        );
        return response()->json(['ok' => true, 'rules' => $clean]);
    }

    // -----------------------------------------------------------------------
    // POST /jnt/supply/settings — inline save per item
    // -----------------------------------------------------------------------
    public function saveSettings(Request $request)
    {
        $validated = $request->validate([
            'item_name'          => 'required|string|max:255',
            'lead_time_days'     => 'nullable|integer|min:1|max:365',
            'safety_days'        => 'nullable|integer|min:0|max:365',
            'is_running'         => 'nullable|in:0,1,auto',
            'notes'              => 'nullable|string|max:500',
            'lifecycle_override' => 'nullable|in:,new,scaling,consistent,active,declining,phasing_out,dormant',
            'class_override'     => 'nullable|string|max:10',
        ]);

        // Validate class_override against existing rules (empty OK)
        if (!empty($validated['class_override'])) {
            $exists = ItemClassRule::where('class_key', $validated['class_override'])->exists();
            if (!$exists) {
                return response()->json(['error' => 'Unknown class_key'], 422);
            }
        }

        $itemName  = $validated['item_name'];
        $isRunning = null;
        if (isset($validated['is_running']) && $validated['is_running'] !== 'auto') {
            $isRunning = (bool)(int)$validated['is_running'];
        }

        $lifecycleOverride = ($validated['lifecycle_override'] ?? '') !== ''
            ? $validated['lifecycle_override']
            : null;

        $classOverride = ($validated['class_override'] ?? '') !== ''
            ? $validated['class_override']
            : null;

        $updateData = array_filter([
            'lead_time_days'  => $validated['lead_time_days'] ?? null,
            'safety_days'     => $validated['safety_days']    ?? null,
            'is_running'      => $isRunning,
            'notes'           => $validated['notes']          ?? null,
        ], fn($v) => $v !== null);

        // Handle nullable overrides explicitly (clearing = set to null)
        if (array_key_exists('lifecycle_override', $validated)) {
            $updateData['lifecycle_override'] = $lifecycleOverride;
        }
        if (array_key_exists('class_override', $validated)) {
            $updateData['class_override'] = $classOverride;
        }

        SupplyItemSetting::updateOrCreate(
            ['item_name' => $itemName],
            $updateData
        );

        return response()->json(['success' => true]);
    }

    // -----------------------------------------------------------------------
    // POST /jnt/supply/class-thresholds — CEO only, save velocity thresholds
    // -----------------------------------------------------------------------
    public function saveClassThresholds(Request $request)
    {
        // CEO-only guard
        $role = Auth::user()?->employeeProfile?->role;
        if (!\App\Support\AccountRoles::isCeoOrOwner($role)) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        // Deprecated: class velocity thresholds now live in supply_settings KV.
        // Kept endpoint for backward compat — redirect to saveSupplySetting mapping.
        return response()->json([
            'success' => false,
            'error'   => 'Deprecated. Use /jnt/supply/setting-kv to edit class_[a|b|c]_min_velocity and class_[a|b|c]_window_days.',
        ], 410);
    }

    // -----------------------------------------------------------------------
    // POST /jnt/supply/setting-kv — CEO only, save a single supply_settings KV
    // -----------------------------------------------------------------------
    public function saveSupplySetting(Request $request)
    {
        $role = Auth::user()?->employeeProfile?->role;
        if (!\App\Support\AccountRoles::isCeoOrOwner($role)) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'key'   => 'required|string|max:100',
            'value' => 'required|string|max:50',
        ]);

        $setting = SupplySetting::where('key', $validated['key'])->first();
        if (!$setting) {
            return response()->json(['error' => 'Unknown setting key'], 404);
        }

        // Type-validate against declared data_type
        $val = $validated['value'];
        switch ($setting->data_type) {
            case 'int':
                if (!is_numeric($val) || (int)$val != (float)$val) {
                    return response()->json(['error' => 'Expected integer'], 422);
                }
                $val = (string)(int)$val;
                // Palugit ng /item: 0–255 lang (tinyint sa per-item override).
                if ($setting->group === 'item_palugit' && ((int)$val < 0 || (int)$val > 255)) {
                    return response()->json(['error' => 'Palugit dapat 0 hanggang 255 araw'], 422);
                }
                break;
            case 'float':
                if (!is_numeric($val)) {
                    return response()->json(['error' => 'Expected number'], 422);
                }
                $val = (string)(float)$val;
                break;
        }

        $setting->value = $val;
        $setting->save();

        return response()->json(['success' => true, 'key' => $setting->key, 'value' => $setting->value]);
    }

    // =======================================================================
    //  Global supply-table UI state (column order / sort / filters)
    //
    //  Stored in `app_settings` under key `ui_supply_table_state` as a JSON
    //  blob. Shared across ALL users & devices — drag a column once, and it
    //  stays that way for everyone. Anyone who can see the page can save it
    //  (no CEO gate) since reordering columns is a UI preference, not data.
    // =======================================================================
    public function getTableState()
    {
        $row = DB::table('app_settings')
            ->where('key', \App\Support\CompanySetting::readKey('ui_supply_table_state'))
            ->first(['value']);
        $raw = $row->value ?? null;
        $data = null;
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) $data = $decoded;
        }
        return response()->json(['ok' => true, 'state' => $data]);
    }

    public function saveTableState(Request $request)
    {
        // Accept either a JSON body or a 'state' field.
        $state = $request->input('state');
        if (is_string($state)) {
            $decoded = json_decode($state, true);
            $state   = is_array($decoded) ? $decoded : null;
        }
        if (!is_array($state)) {
            return response()->json(['ok' => false, 'error' => 'Invalid state payload'], 422);
        }

        // Size guard — DataTables state is typically < 10KB.
        $json = json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false || strlen($json) > 65000) {
            return response()->json(['ok' => false, 'error' => 'State too large'], 422);
        }

        DB::table('app_settings')->updateOrInsert(
            ['key' => \App\Support\CompanySetting::writeKey('ui_supply_table_state')],
            ['value' => $json, 'updated_at' => now(), 'created_at' => now()]
        );
        return response()->json(['ok' => true]);
    }

    public function resetTableState()
    {
        DB::table('app_settings')->where('key', \App\Support\CompanySetting::writeKey('ui_supply_table_state'))->delete();
        return response()->json(['ok' => true]);
    }

    // =======================================================================
    //  Class Rules CRUD — CEO only
    // =======================================================================

    private function ensureCeo()
    {
        $role = Auth::user()?->employeeProfile?->role;
        if (!\App\Support\AccountRoles::isCeoOrOwner($role)) {
            abort(response()->json(['error' => 'Unauthorized'], 403));
        }
    }

    /**
     * POST /jnt/supply/class-rules — create a new rule (tier only).
     * Fixed types (age_lt, catch_all) are seeded via migration and cannot
     * be created/deleted from the UI.
     */
    public function createClassRule(Request $request)
    {
        $this->ensureCeo();

        $validated = $request->validate([
            'class_key'      => 'required|string|max:10|regex:/^[A-Za-z0-9_\-]+$/',
            'label'          => 'required|string|max:80',
            'badge_tailwind' => 'required|string|max:120',
            'sort_order'     => 'required|integer|min:1|max:998',
            'min_velocity'   => 'required|numeric|min:0',
            'window_days'    => 'required|integer|min:1|max:365',
            'alive_min'      => 'required|numeric|min:0',
            'alive_window'   => 'required|integer|min:1|max:365',
        ]);

        $key = strtoupper($validated['class_key']);
        if (in_array($key, ['X', 'Y'])) {
            return response()->json(['error' => 'X and Y are reserved fixed classes'], 422);
        }
        if (ItemClassRule::where('class_key', $key)->exists()) {
            return response()->json(['error' => 'class_key already exists'], 422);
        }

        $rule = ItemClassRule::create([
            'class_key'      => $key,
            'label'          => $validated['label'],
            'badge_tailwind' => $validated['badge_tailwind'],
            'sort_order'     => $validated['sort_order'],
            'rule_type'      => ItemClassRule::TYPE_VELOCITY_TIER,
            'min_velocity'   => $validated['min_velocity'],
            'window_days'    => $validated['window_days'],
            'alive_min'      => $validated['alive_min'],
            'alive_window'   => $validated['alive_window'],
            'is_fixed'       => false,
            'is_active'      => true,
        ]);

        return response()->json(['success' => true, 'rule' => $rule]);
    }

    /**
     * PUT /jnt/supply/class-rules/{id} — edit existing rule.
     * class_key is IMMUTABLE. For fixed rules (Y, X) only label + badge
     * + age_threshold (Y) are editable.
     */
    public function updateClassRule(Request $request, int $id)
    {
        $this->ensureCeo();

        /** @var ItemClassRule $rule */
        $rule = ItemClassRule::findOrFail($id);

        $validated = $request->validate([
            'label'          => 'required|string|max:80',
            'badge_tailwind' => 'required|string|max:120',
            'sort_order'     => 'nullable|integer|min:1|max:998',
            'min_velocity'   => 'nullable|numeric|min:0',
            'window_days'    => 'nullable|integer|min:1|max:365',
            'alive_min'      => 'nullable|numeric|min:0',
            'alive_window'   => 'nullable|integer|min:1|max:365',
            'age_threshold'  => 'nullable|integer|min:1|max:365',
        ]);

        // Always-editable
        $rule->label          = $validated['label'];
        $rule->badge_tailwind = $validated['badge_tailwind'];

        if ($rule->rule_type === ItemClassRule::TYPE_AGE_LT) {
            // Y: age-based. window_days is non-bearing for classification
            // but used by Proj Profit% compute window.
            if (isset($validated['age_threshold'])) {
                $rule->age_threshold = $validated['age_threshold'];
            }
            if (isset($validated['window_days'])) {
                $rule->window_days = $validated['window_days'];
            }
        } elseif ($rule->rule_type === ItemClassRule::TYPE_VELOCITY_TIER) {
            foreach (['min_velocity', 'window_days', 'alive_min', 'alive_window'] as $f) {
                if (isset($validated[$f])) $rule->{$f} = $validated[$f];
            }
            if (isset($validated['sort_order'])) {
                $rule->sort_order = $validated['sort_order'];
            }
        } elseif ($rule->rule_type === ItemClassRule::TYPE_CATCH_ALL) {
            // X: non-bearing window_days used by Proj Profit% compute only.
            if (isset($validated['window_days'])) {
                $rule->window_days = $validated['window_days'];
            }
        }

        $rule->save();
        return response()->json(['success' => true, 'rule' => $rule]);
    }

    /**
     * DELETE /jnt/supply/class-rules/{id} — delete a rule.
     * Blocked for fixed rules (Y, X) or when any item references this key.
     */
    public function deleteClassRule(int $id)
    {
        $this->ensureCeo();

        /** @var ItemClassRule $rule */
        $rule = ItemClassRule::findOrFail($id);

        if ($rule->is_fixed) {
            return response()->json([
                'error' => 'Cannot delete fixed class (' . $rule->class_key . ')',
            ], 422);
        }

        $referencing = SupplyItemSetting::where('class_override', $rule->class_key)->count();
        if ($referencing > 0) {
            return response()->json([
                'error' => "Cannot delete: {$referencing} item(s) still reference this class. Reassign them first.",
            ], 422);
        }

        $rule->delete();
        return response()->json(['success' => true]);
    }

    /**
     * POST /jnt/supply/class-rules/reorder — bulk sort_order update.
     * Payload: { "order": [{"id":1,"sort_order":10}, ...] }
     */
    public function reorderClassRules(Request $request)
    {
        $this->ensureCeo();

        $validated = $request->validate([
            'order'              => 'required|array|min:1',
            'order.*.id'         => 'required|integer',
            'order.*.sort_order' => 'required|integer|min:1|max:999',
        ]);

        foreach ($validated['order'] as $row) {
            ItemClassRule::where('id', $row['id'])->update(['sort_order' => $row['sort_order']]);
        }
        return response()->json(['success' => true]);
    }

    // =======================================================================
    //  Excluded Pages CRUD — CEO only (affects Proj Profit% only)
    // =======================================================================

    public function excludedPagesIndex()
    {
        $this->ensureCeo();

        // Spec 368m: the user's company's rows (the model's host_scope scope; one company: no clause).
        $co = \App\Support\Company::current();
        $excluded = SupplyExcludedPage::query()->orderBy('page_name')->get();

        $driver  = DB::getDriverName();
        $pageCol = $driver === 'pgsql' ? '"PAGE"' : '`PAGE`';

        // Distinct pages from macro_output for the picker (recent 120 days)
        $since = Carbon::now('Asia/Manila')->subDays(120)->toDateString();
        $pages = \App\Services\OrderEncode\OrderPages::scope(DB::table('macro_output'), 'PAGE', $co)
            ->where('ts_date', '>=', $since)
            ->selectRaw(($driver === 'pgsql'
                ? "BTRIM(COALESCE({$pageCol}::text,'')) as page_name"
                : "TRIM(COALESCE({$pageCol},'')) as page_name"))
            ->groupByRaw($driver === 'pgsql'
                ? "BTRIM(COALESCE({$pageCol}::text,''))"
                : "TRIM(COALESCE({$pageCol},''))")
            ->orderBy('page_name')
            ->pluck('page_name')
            ->filter(fn($p) => (string) $p !== '')
            ->values()
            ->all();

        return view('jnt.supply_excluded_pages', compact('excluded', 'pages'));
    }

    public function storeExcludedPage(Request $request)
    {
        $this->ensureCeo();

        $validated = $request->validate([
            'page_name' => 'required|string|max:200',
            'reason'    => 'nullable|string|max:255',
        ]);

        \App\Support\Company::ensurePageRows(trim($validated['page_name'])); // spec 368b: another company's page is 404 (368m: rows per company)

        $row = SupplyExcludedPage::updateOrCreate(
            ['page_name' => trim($validated['page_name'])],
            ['reason'    => $validated['reason'] ?? null]
        );

        return response()->json(['success' => true, 'row' => $row]);
    }

    public function destroyExcludedPage(int $id)
    {
        $this->ensureCeo();

        $row = SupplyExcludedPage::findOrFail($id);
        \App\Support\Company::ensurePageRows((string) $row->page_name); // spec 368b; 368m: the row is the company's own (scoped find)
        $row->delete();

        return response()->json(['success' => true]);
    }
}
