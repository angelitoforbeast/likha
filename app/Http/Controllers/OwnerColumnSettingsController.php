<?php

namespace App\Http\Controllers;

use App\Support\OwnerPrivateColumns;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Auth;

/**
 * /owner/column-settings — CEO-only page for managing column visibility +
 * order across two tables:
 *
 *   - "owner_private"  → /owner/private main per-page summary table.
 *   - "campaigns"      → /ads_manager/campaigns table AND the inline
 *                        campaigns/adsets/ads expand inside /owner/private.
 *
 * Settings are stored as JSON in the existing `app_settings` table (one row
 * per key). Globally shared (no per-user rows) — matches the pattern used
 * by the supply-table state, so changes propagate to everyone.
 *
 * Saved JSON shape (per table):
 *   {
 *     "order":  [ "<col_id>", "<col_id>", ... ],   // explicit visual order
 *     "hidden": [ "<col_id>", "<col_id>", ... ]    // list of columns to hide
 *   }
 *
 * Unknown ids in either array are tolerated on read (filtered out at apply
 * time) so a deploy that adds/removes columns won't break stored configs.
 */
class OwnerColumnSettingsController extends Controller
{
    private const KEY_OWNER_PRIVATE = 'owner_private_cols';
    private const KEY_CAMPAIGNS     = 'campaigns_cols';
    private const KEY_DAILY_SUMMARY = 'daily_summary_cols';
    private const KEY_BREAKDOWN     = 'breakdown_cols';

    /**
     * Roles (other than CEO) that may view /owner/private. Each gets its own
     * positive-list of visible columns sa `visible_by_role`.
     * CEO is implicit — sees everything regardless of `visible_by_role`.
     */
    public const NON_CEO_ROLES = ['Marketing - OIC', 'Marketing Staff 1']; // spec 419: "Marketing" renamed (migration 419200 moved the saved lists)
    // Breakeven CPP target % (single integer/decimal stored as string).
    // Default = 5 (i.e. 5% Proj.% target). Used by /owner/private to label
    // and compute the "Breakeven CPP (N%)" column.
    private const KEY_BREAKEVEN_PCT = 'owner_breakeven_target_pct';
    // Per-column conditional formatting rule groups — JSON. Two separate keys
    // because the two tables have different column catalogs and live in
    // different views; keeping them isolated avoids accidental clobbers and
    // simplifies validation. New shape (since the rule-groups refactor):
    //   { "groups": [ { "cols": [...], "rules": [ rule, ... ] } ] }
    // A rule's `value` may be:
    //   - a number  (literal threshold), OR
    //   - { "type":"ref", "table":"owner_private", "col":"breakeven_cpp" }
    //     (cross-table reference; resolved at render time by the view).
    private const KEY_COL_FORMAT             = 'owner_private_col_format';
    private const KEY_CAMPAIGNS_COL_FORMAT    = 'campaigns_col_format';
    private const KEY_DAILY_SUMMARY_COL_FORMAT = 'daily_summary_col_format';
    private const KEY_BREAKDOWN_COL_FORMAT     = 'breakdown_col_format';

    /**
     * Column catalog: every column the user can show/hide/reorder per table.
     * IDs here match what each view's render code looks up. Keep in sync (owner_private: see OwnerPrivateColumns).
     */
    public const CATALOG = [
        // The /owner/private page summary columns live in one place (spec 258): the page builds its JS
        // column list from the same list, so a column added there shows on both.
        'owner_private' => OwnerPrivateColumns::COLUMNS,
        'campaigns' => [
            ['id' => 'on',             'label' => 'Off / On'],
            ['id' => 'name',           'label' => 'Name (Campaign / Ad set / Ad)'],
            ['id' => 'account',        'label' => 'Account'],
            ['id' => 'active_subcount','label' => 'Inside'],
            ['id' => 'first_started',  'label' => 'First launched'],
            ['id' => 'days_running',   'label' => 'Days running'],
            ['id' => 'latest_started', 'label' => 'Latest start'],
            ['id' => 'spend',          'label' => 'Amount spent'],
            ['id' => 'cpm_1000',       'label' => 'CPM (per 1,000)'],
            ['id' => 'cpm_msg',        'label' => 'Cost per messaging'],
            ['id' => 'cpr',            'label' => 'Cost per result'],
            ['id' => 'cpp',            'label' => 'Cost per purchase'],
            ['id' => 'cpp_today',      'label' => 'CPP (today)'],
            ['id' => 'cpp_3d',         'label' => 'CPP (3d)'],
            ['id' => 'cpp_7d',         'label' => 'CPP (7d)'],
            ['id' => 'impressions',    'label' => 'Impressions'],
            ['id' => 'reach',          'label' => 'Reach'],
            ['id' => 'frequency',      'label' => 'Freq'],
            ['id' => 'link_clicks',       'label' => 'Link clicks'],
            // Spec 244: per ad, so the Campaigns Manager shows them on its Ads tab only.
            ['id' => 'video_plays_3s',    'label' => '3s plays (Ads tab)'],
            ['id' => 'video_thruplays',   'label' => 'ThruPlays (15s) (Ads tab)'],
            ['id' => 'video_p50',         'label' => '50% views (Ads tab)'],
            // Spec 246: computed from the video views per ad, so also on the Ads tab only.
            ['id' => 'hook_rate',         'label' => 'Hook Rate (Ads tab)'],
            ['id' => 'hold_rate',         'label' => 'Hold Rate (Ads tab)'],
            ['id' => 'hold_rate_50',      'label' => 'Hold Rate 50% (Ads tab)'],
            ['id' => 'welcome_msg_rate',  'label' => 'Welcome Msg Rate (%)'],
            ['id' => 'messages',       'label' => 'Messages'],
            ['id' => 'conversion_rate',   'label' => 'Conv Rate (%)'],
            ['id' => 'purchases',      'label' => 'Purchases'],
            ['id' => 'profit_pct',       'label' => 'Profit % (1M)'],
            ['id' => 'profit_pct_7d',    'label' => 'Profit % (7D)'],
            ['id' => 'profit_pct_3d',    'label' => 'Profit % (3D)'],
            ['id' => 'profit_pct_today', 'label' => 'Profit % (Today)'],
            // J&T status ng orders ng ad (botcake_ad_id) — /owner/private expand lang. Ang ad_rdt ay ang
            // iisang cell (RTS / DEL / INT) na gaya ng page row; ang lima ay ang detalye, hidden by default.
            ['id' => 'ad_rdt',           'label' => 'RTS / DEL / INT (orders) (/owner/private)'],
            ['id' => 'ad_delivered',     'label' => 'Delivered (/owner/private)'],
            ['id' => 'ad_in_transit',    'label' => 'In transit (/owner/private)'],
            ['id' => 'ad_for_return',    'label' => 'For return (/owner/private)'],
            ['id' => 'ad_returned',      'label' => 'Returned (/owner/private)'],
            ['id' => 'ad_rts_pct',       'label' => 'RTS% (/owner/private)'],
        ],
        // CEO-only Daily Summary view (/owner/private/daily). One row per date.
        // Columns mirror those rendered sa private-daily.blade.php.
        'daily_summary' => [
            ['id' => 'date',            'label' => 'Date'],
            ['id' => 'adspent',         'label' => 'Ad Spend'],
            ['id' => 'messages',        'label' => 'Msgs'],
            ['id' => 'orders',          'label' => 'Orders'],
            ['id' => 'proceed',         'label' => 'Proceed'],
            ['id' => 'cannot',          'label' => 'Cannot'],
            ['id' => 'odz',             'label' => 'ODZ'],
            ['id' => 'shipped',         'label' => 'Shipped'],
            ['id' => 'delivered',       'label' => 'Delivered'],
            ['id' => 'in_transit',      'label' => 'In Transit'],
            ['id' => 'rts',             'label' => 'RTS (returned + for_return)'],
            ['id' => 'cpp',             'label' => 'CPP'],
            ['id' => 'proceed_cpp',     'label' => 'Proc CPP'],
            ['id' => 'cpm',             'label' => 'CPM'],
            ['id' => 'tcpr_pct',        'label' => 'TCPR%'],
            ['id' => 'proj_gross',      'label' => 'Proj. Gross'],
            ['id' => 'proj_shipping',   'label' => 'Proj. Shipping'],
            ['id' => 'proj_cogs',       'label' => 'Proj. COGS'],
            ['id' => 'proj_net_profit', 'label' => 'Proj. Net Profit'],
            ['id' => 'proj_net_pct',    'label' => 'Proj. Net %'],
            ['id' => 'np_per_order',    'label' => 'NP/O (Proj. Net Profit ÷ Orders)'],
        ],
        // Per-date breakdown view (/owner/private/breakdown). One row per date.
        // Columns mirror those rendered sa private-breakdown.blade.php.
        'breakdown' => [
            ['id' => 'date',         'label' => 'Date'],
            ['id' => 'primary_item', 'label' => 'Primary Item'],
            ['id' => 'item_alias',   'label' => 'Item Alias'],
            ['id' => 'orders',       'label' => 'Orders'],
            ['id' => 'price',        'label' => 'Mode COD'],
            ['id' => 'rts_set',      'label' => 'Set RTS%'],
            ['id' => 'promo',        'label' => 'Promo'],
            ['id' => 'item_val',     'label' => 'Item Val.'],
            ['id' => 'adspent',      'label' => 'Adspent'],
            ['id' => 'proceed',      'label' => 'Proceed'],
            // Hold = orders ng araw na iyon na may waybill pero WALA pa sa from_jnts (aktwal na bilang, hindi snapshot)
            ['id' => 'hold',         'label' => 'Hold'],
            ['id' => 'cpp',          'label' => 'CPP'],
            ['id' => 'proj_profit',  'label' => 'Net Profit'],
            ['id' => 'proj_pct',     'label' => 'Proj%'],
            ['id' => 'status',       'label' => 'Status'],
            ['id' => 'action',       'label' => 'Action'],
            ['id' => 'claude_action', 'label' => 'Claude Action (CEO)'],
            ['id' => 'claude_reason', 'label' => 'Claude Reason (CEO)'],
            ['id' => 'ceo_action',    'label' => 'CEO Action'],
            ['id' => 'ceo_reason',    'label' => 'CEO Reason'],
        ],
    ];

    /**
     * Mga bagong column na dapat makita agad ng non-CEO roles: habang wala pa sila sa saved order (naka-save
     * ang config bago sila idinagdag), idinadagdag sila sa naka-save na visible list ng role. Kapag na-save
     * ulit ang config, ang saved list na ang masusunod (puwede nang itago kada role).
     */
    private const VISIBLE_TO_ROLES_UNTIL_SAVED = [
        'campaigns' => ['ad_rdt'],
    ];

    /**
     * [table][id] → mga column na pinalitan ng id na iyon: habang wala pa ang id sa saved order, hidden sila
     * sa lahat ng role (ang limang delivery column ay pinalitan ng iisang RTS / DEL / INT cell). Kapag na-save
     * ulit, ang saved lists na ang masusunod. Ang id ay isinisingit sa saved order bago ang unang pinalitan.
     */
    private const REPLACED_UNTIL_SAVED = [
        'campaigns' => ['ad_rdt' => ['ad_delivered', 'ad_in_transit', 'ad_for_return', 'ad_returned', 'ad_rts_pct']],
    ];

    /** Columns that are always CEO only: hidden from every other role, and never saved for one. */
    public const CEO_ONLY = ['claude_reason', 'ceo_action', 'ceo_reason'];

    /**
     * Columns that are CEO only until the CEO ticks them for a role on the Page Summary settings page (spec 339).
     * On every other table they stay CEO only, and loadConfig() always hides them from other roles:
     * /owner/private alone opens the column, and only after roleSeesClaudeAction().
     */
    public const CEO_ONLY_UNTIL_TICKED = ['claude_action'];

    /** Both lists, in catalog order. */
    private const CEO_COLUMNS = [...self::CEO_ONLY_UNTIL_TICKED, ...self::CEO_ONLY];

    /**
     * A tick of a CEO_ONLY_UNTIL_TICKED column is saved in visible_by_role as "<id>:ticked", never as the plain id.
     * save() has always kept catalog ids only, so no list saved before spec 339 can hold it: a plain id in an old list
     * or default is not a tick. It is not a column id, so every reader that keeps catalog ids (also older code) drops it.
     */
    private const TICKED = ':ticked';

    /**
     * New columns that a saved order gets right after the catalog column before them (like CEO_COLUMNS), not at the end:
     * the video views (spec 244) belong next to Link clicks, their rates (spec 246) next to the video views, and the
     * Page Summary's Adspent (1D) (spec 386) next to Adspent, and its Pricing (AI) (spec 457) next to Promo.
     */
    private const PLACED_AFTER_PREVIOUS = ['video_plays_3s', 'video_thruplays', 'video_p50', 'hook_rate', 'hold_rate', 'hold_rate_50', 'adspent_1d', 'pricing_ai'];

    /**
     * Default visibility per column when nothing has been saved yet.
     * Only the trimmed-down "Recommended" subset starts visible — the rest
     * default to hidden so the inline expand panel fits without horizontal
     * scroll. User can flip more on via /owner/column-settings.
     */
    public const DEFAULT_VISIBLE = [
        'owner_private' => [
            // Initial defaults derived from existing /owner/private layout.
            // Everything is visible by default — admins shrink as needed.
            'days_running', 'adspent', 'adspent_1d', 'orders', 'orders_1d', 'cpp', 'proceed', 'pcpp',
            'tcpr', 'breakeven_cpp',
            'proj_profit', 'proj_profit_mira', 'per_order', 'np_per_order', 'np_per_order_3d', 'np_per_order_7d', 'np_per_order_1m', 'proj_pct',
            'proj_pct_1d', 'proj_pct_3d', 'proj_pct_7d',
            'proj_prof_1d', 'proj_prof_1d_m', 'proj_prof_1d_mira', 'proj_prof_3d', 'proj_prof_7d',
            'jnt_rts', 'jnt_del', 'jnt_transit',
            'rts_set', 'mira_rts', 'analyst_rts', 'analyst_rts_acc', 'promo', 'pricing_ai', 'price', 'item_val', 'item_val_ceo', 'ship', 'cod_fee', 'hold', 'action', 'claude_action', 'claude_reason', 'ceo_action', 'ceo_reason',
            'stock', 'incoming', 'units_per_day', 'doi', 'order_qty', 'lifecycle',
        ],
        'campaigns' => [
            // Reduced default to keep the inline expand panel within the
            // /owner/private viewport (no horizontal scroll). Heavier columns
            // start hidden — admin can re-enable per the settings page.
            'on', 'name', 'account', 'active_subcount',
            'first_started', 'days_running', 'latest_started',
            'spend', 'cpp', 'profit_pct', 'profit_pct_7d', 'profit_pct_3d', 'profit_pct_today', 'impressions',
            'frequency',
            'link_clicks', 'video_plays_3s', 'video_thruplays', 'video_p50', 'hook_rate', 'hold_rate', 'hold_rate_50', 'welcome_msg_rate', 'messages', 'conversion_rate',
            'purchases',
            'ad_rdt',
        ],
        'daily_summary' => [
            // All columns visible by default — CEO can hide via column-settings.
            'date', 'adspent', 'messages',
            'orders', 'proceed', 'cannot', 'odz',
            'shipped', 'delivered', 'in_transit', 'rts',
            'cpp', 'proceed_cpp', 'cpm', 'tcpr_pct',
            'proj_gross', 'proj_shipping', 'proj_cogs',
            'proj_net_profit', 'proj_net_pct', 'np_per_order',
        ],
        'breakdown' => [
            // Lahat visible by default — CEO/MOIC/Marketing; i-uncheck per role kung gusto.
            'date', 'primary_item', 'item_alias', 'orders', 'price', 'rts_set',
            'promo', 'item_val', 'adspent', 'proceed', 'hold', 'cpp', 'proj_profit',
            'proj_pct', 'status', 'action', 'claude_action', 'claude_reason', 'ceo_action', 'ceo_reason',
        ],
    ];

    private function checkAccess(): void
    {
        $roleRaw  = Auth::user()?->employeeProfile?->role ?? '';
        $roleNorm = preg_replace('/\s+/u', ' ', trim((string) $roleRaw));
        $isCEO    = \App\Support\AccountRoles::isCeoOrOwner($roleNorm);
        if (!$isCEO) abort(404);
    }

    /** Default landing — redirects sa first section (Page Summary). */
    public function index()
    {
        $this->checkAccess();
        return redirect()->route('owner.column-settings.owner-private');
    }

    /** /owner/column-settings/owner-private — Page Summary section. */
    public function sectionOwnerPrivate()
    {
        $this->checkAccess();
        $cf = $this->loadColFormat('owner_private');
        return view('owner.column_settings_section', [
            'sectionId'         => 'owner_private',
            'sectionTitle'      => '📊 Page Summary Table',
            'sectionRoute'      => 'app_settings · owner_private_cols',
            'sectionDesc'       => 'Per-role column visibility. Toggle the CEO / MOIC / Marketing checkboxes to show or hide each column for that role. Drag rows to reorder (global — applies to all roles).',
            'cfTitle'           => '🎨 Conditional Formatting · Page Summary',
            'cfNote'            => 'Applies sa <code>/owner/private</code> per-row cells. Rules\' values can be a literal number or a <b>reference</b> to another Page Summary column.',
            'cfAllowRef'        => true,
            'showRoleColumns'   => true,
            'catalog'           => self::CATALOG,
            'defaultVisible'    => self::DEFAULT_VISIBLE,
            'nonCeoRoles'       => self::NON_CEO_ROLES,
            'matrix'            => $this->loadConfigMatrix('owner_private'),
            'colFormatGroups'   => $cf['groups'] ?? [],
            'breakevenTargetPct'=> $this->loadBreakevenTargetPct(),
        ]);
    }

    /** /owner/column-settings/campaigns — Ads Manager Campaigns section. */
    public function sectionCampaigns()
    {
        $this->checkAccess();
        $cf = $this->loadColFormat('campaigns');
        return view('owner.column_settings_section', [
            'sectionId'         => 'campaigns',
            'sectionTitle'      => '📈 Campaigns / Ad Sets / Ads Table',
            'sectionRoute'      => 'app_settings · campaigns_cols',
            'sectionDesc'       => 'Same per-role rules. Affects sa <code>/ads_manager/campaigns</code> at sa inline expand panel sa <code>/owner/private</code>.',
            'cfTitle'           => '🎨 Conditional Formatting · Campaigns / Ad Sets / Ads',
            'cfNote'            => 'Applies sa Campaigns table sa <code>/ads_manager/campaigns</code> at sa inline expand sa <code>/owner/private</code>. <b>Cross-table reference</b> sa Page Summary column gumagana lang sa /owner/private expand panel.',
            'cfAllowRef'        => true,
            'showRoleColumns'   => true,
            'catalog'           => self::CATALOG,
            'defaultVisible'    => self::DEFAULT_VISIBLE,
            'nonCeoRoles'       => self::NON_CEO_ROLES,
            'matrix'            => $this->loadConfigMatrix('campaigns'),
            'colFormatGroups'   => $cf['groups'] ?? [],
            'breakevenTargetPct'=> null,
        ]);
    }

    /** /owner/column-settings/daily-summary — CEO-only Daily Summary section. */
    public function sectionDailySummary()
    {
        $this->checkAccess();
        $cf = $this->loadColFormat('daily_summary');
        return view('owner.column_settings_section', [
            'sectionId'         => 'daily_summary',
            'sectionTitle'      => '📅 Daily Summary <span class="text-[10px] text-amber-700 bg-amber-50 px-2 py-0.5 rounded ml-2">CEO only</span>',
            'sectionRoute'      => 'app_settings · daily_summary_cols',
            'sectionDesc'       => 'Per-column visibility + order para sa <code>/owner/private/daily</code>. CEO-only view, kaya walang per-role checkboxes.',
            'cfTitle'           => '🎨 Conditional Formatting · Daily Summary',
            'cfNote'            => 'Applies sa per-day rows ng <code>/owner/private/daily</code>.',
            'cfAllowRef'        => false,
            'showRoleColumns'   => false,
            'catalog'           => self::CATALOG,
            'defaultVisible'    => self::DEFAULT_VISIBLE,
            'nonCeoRoles'       => [],
            'matrix'            => $this->loadConfigMatrix('daily_summary'),
            'colFormatGroups'   => $cf['groups'] ?? [],
            'breakevenTargetPct'=> null,
        ]);
    }

    /** /owner/column-settings/breakdown — Per-date Breakdown section. */
    public function sectionBreakdown()
    {
        $this->checkAccess();
        $cf = $this->loadColFormat('breakdown');
        return view('owner.column_settings_section', [
            'sectionId'         => 'breakdown',
            'sectionTitle'      => '🧾 Breakdown (Per Date)',
            'sectionRoute'      => 'app_settings · breakdown_cols',
            'sectionDesc'       => 'Per-role column visibility para sa <code>/owner/private/breakdown</code> (per-date view). Toggle the CEO / MOIC / Marketing checkboxes to show or hide each column for that role.',
            'cfTitle'           => '🎨 Conditional Formatting · Breakdown',
            'cfNote'            => 'Applies sa per-date rows ng <code>/owner/private/breakdown</code>.',
            'cfAllowRef'        => false,
            'showRoleColumns'   => true,
            'catalog'           => self::CATALOG,
            'defaultVisible'    => self::DEFAULT_VISIBLE,
            'nonCeoRoles'       => self::NON_CEO_ROLES,
            'matrix'            => $this->loadConfigMatrix('breakdown'),
            'colFormatGroups'   => $cf['groups'] ?? [],
            'breakevenTargetPct'=> null,
        ]);
    }

    /** GET-side helper: current Breakeven CPP target % (default 5). */
    public function loadBreakevenTargetPct(): float
    {
        $row = DB::table('app_settings')->where('key', \App\Support\CompanySetting::readKey(self::KEY_BREAKEVEN_PCT))->first(['value']);
        if ($row && is_numeric($row->value)) return (float) $row->value;
        return 5.0;
    }

    /**
     * Conditional formatting groups for a given table. Each group has:
     *   - cols:  string[]   — columns that share these rules
     *   - rules: array of   — { op, value, bg, bold, label }
     *     where `value` is either a number (literal) or
     *           { type:"ref", table:"owner_private", col:"<col_id>" }
     *
     * Returns shape:
     *   {
     *     "groups": [ { "cols":[...], "rules":[...] }, ... ],
     *     "byCol":  { "<col_id>": [ rule, ... ], ... }   ← flattened for the view
     *   }
     *
     * `$table` accepts 'owner_private' (default) or 'campaigns'.
     *
     * Backwards compat: legacy `{col_id: [rules]}` shape (pre-groups refactor)
     * still loads fine — each col becomes its own group automatically.
     */
    public function loadColFormat(string $table = 'owner_private'): array
    {
        $empty = ['groups' => [], 'byCol' => []];
        if (!array_key_exists($table, self::CATALOG)) return $empty;
        if ($table === 'owner_private') {
            $this->seedMiraRtsRules();
            $this->seedAnalystRtsRules();
        }

        $key = $this->colFormatKey($table);
        $row = DB::table('app_settings')->where('key', \App\Support\CompanySetting::readKey($key))->first(['value']);
        if (!$row || !$row->value) return $empty;
        $decoded = json_decode($row->value, true);
        if (!is_array($decoded)) return $empty;

        $allowedIds   = array_column(self::CATALOG[$table], 'id');
        $allowedSet   = array_flip($allowedIds);
        // Numeric comparison ops + null-check ops. Null ops don't need a value.
        $allowedOps   = ['>', '>=', '=', '<=', '<', 'is_null', 'is_not_null'];
        // Cross-ref values can target any owner_private column id.
        $refTargetIds = array_column(self::CATALOG['owner_private'], 'id');
        $refTargetSet = array_flip($refTargetIds);

        $cleanValue = function ($v) use ($refTargetSet) {
            // Plain numeric literal.
            if (is_numeric($v)) return (float) $v;
            // Cross-table reference object.
            if (is_array($v)
                && (($v['type'] ?? null) === 'ref')
                && (($v['table'] ?? null) === 'owner_private')
                && is_string($v['col'] ?? null)
                && isset($refTargetSet[$v['col']])
            ) {
                return ['type' => 'ref', 'table' => 'owner_private', 'col' => $v['col']];
            }
            // Formula expression (string with {{column}} tokens + math).
            // Validation defers to JS side at evaluation time; here we just
            // ensure the expr is a non-empty string of reasonable length.
            if (is_array($v)
                && (($v['type'] ?? null) === 'formula')
                && is_string($v['expr'] ?? null)
                && strlen(trim((string)$v['expr'])) > 0
                && strlen((string)$v['expr']) <= 500
            ) {
                return ['type' => 'formula', 'expr' => trim((string)$v['expr'])];
            }
            return null;
        };

        $cleanRule = function ($r) use ($allowedOps, $cleanValue, $allowedSet) {
            if (!is_array($r)) return null;
            $op = (string) ($r['op'] ?? '');
            if (!in_array($op, $allowedOps, true)) return null;
            // Null-check ops don't need a `value` field — skip value validation.
            $isNullOp = ($op === 'is_null' || $op === 'is_not_null');
            $val = null;
            if (!$isNullOp) {
                $val = $cleanValue($r['value'] ?? null);
                if ($val === null) return null;
            }
            $bg = trim((string) ($r['bg'] ?? '#fee2e2'));
            if (!preg_match('/^#[0-9a-fA-F]{6}$/', $bg)) $bg = '#fee2e2';
            $color = trim((string) ($r['color'] ?? ''));
            if ($color !== '' && !preg_match('/^#[0-9a-fA-F]{6}$/', $color)) $color = '';
            $cmpCol = trim((string) ($r['compare_col'] ?? ''));
            if ($cmpCol !== '' && !isset($allowedSet[$cmpCol])) $cmpCol = '';
            // NEW: active_state — applies rule only when campaign is on/off/any.
            // Defaults to 'active' (existing rules without this field treated
            // as Active-only per user preference).
            $activeState = (string) ($r['active_state'] ?? 'active');
            if (!in_array($activeState, ['active', 'off', 'any'], true)) {
                $activeState = 'active';
            }
            return [
                'op'           => $op,
                'value'        => $val,
                'bg'           => strtolower($bg),
                'color'        => $color === '' ? '' : strtolower($color),
                'bold'         => !empty($r['bold']),
                'label'        => mb_substr(trim((string) ($r['label'] ?? '')), 0, 40),
                'compare_col'  => $cmpCol,
                'active_state' => $activeState,
            ];
        };

        // Detect new (groups) vs legacy (byCol map) shape.
        $groups = [];
        if (isset($decoded['groups']) && is_array($decoded['groups'])) {
            foreach ($decoded['groups'] as $g) {
                if (!is_array($g)) continue;
                $cols = [];
                foreach ((array)($g['cols'] ?? []) as $c) {
                    if (is_string($c) && isset($allowedSet[$c]) && !in_array($c, $cols, true)) $cols[] = $c;
                }
                $rules = [];
                foreach ((array)($g['rules'] ?? []) as $r) {
                    $cr = $cleanRule($r);
                    if ($cr) $rules[] = $cr;
                    if (count($rules) >= 20) break;
                }
                if (!empty($cols) && !empty($rules)) {
                    $groups[] = ['cols' => $cols, 'rules' => $rules];
                }
                if (count($groups) >= 30) break;
            }
        } else {
            // Legacy {col_id: [rules]} → one group per column.
            foreach ($decoded as $colId => $rules) {
                if (!is_string($colId) || !isset($allowedSet[$colId]) || !is_array($rules)) continue;
                $clean = [];
                foreach ($rules as $r) {
                    $cr = $cleanRule($r);
                    if ($cr) $clean[] = $cr;
                    if (count($clean) >= 20) break;
                }
                if (!empty($clean)) {
                    $groups[] = ['cols' => [$colId], 'rules' => $clean];
                }
            }
        }

        // Build flat byCol view (one column may legitimately appear in many
        // groups — we concatenate so the view evaluates them in group order).
        $byCol = [];
        foreach ($groups as $g) {
            foreach ($g['cols'] as $c) {
                if (!isset($byCol[$c])) $byCol[$c] = [];
                foreach ($g['rules'] as $r) $byCol[$c][] = $r;
            }
        }

        return ['groups' => $groups, 'byCol' => $byCol];
    }

    /**
     * Isang beses lang: idagdag ang default na dalawang rule ng Mira RTS (pula kapag gap ÷ error > 2, amber kapag > 1;
     * ang ratio ay null kapag <30 order kaya walang kulay). Hindi ginagalaw kung may rule na ang owner sa column,
     * at hindi na ibabalik kapag binura niya (may marker). Walang AND ang CF engine, kaya ang 30-order gate ay nasa ratio
     * mismo at ang ≥5 puntos na floor ng pula ay hindi na ipinapataw.
     */
    private function seedMiraRtsRules(): void
    {
        $rule = fn (float $v, string $bg, string $color, bool $bold, string $label) => [
            'op' => '>', 'value' => $v, 'bg' => $bg, 'color' => $color, 'bold' => $bold, 'label' => $label,
            'compare_col' => 'rts_gap_ratio', 'active_state' => 'any',
        ];
        // ORDER MATTERS — first hit wins.
        $this->seedColRules('mira_rts', [
            $rule(2, '#fecaca', '#b91c1c', true, 'Gap > 2× error'),
            $rule(1, '#fde68a', '#92400e', false, 'Gap > 1× error'),
        ]);
    }

    /** Parehong seed para sa Mira RTS ng analyst: pula kapag ang gap sa Set RTS ay ≥5 puntos, amber kapag ≥3. */
    private function seedAnalystRtsRules(): void
    {
        $rule = fn (float $v, string $bg, string $color, bool $bold, string $label) => [
            'op' => '>=', 'value' => $v, 'bg' => $bg, 'color' => $color, 'bold' => $bold, 'label' => $label,
            'compare_col' => 'analyst_gap_abs', 'active_state' => 'any',
        ];
        $this->seedColRules('analyst_rts', [
            $rule(5, '#fecaca', '#b91c1c', true, 'Gap ≥ 5 pts'),
            $rule(3, '#fde68a', '#92400e', false, 'Gap ≥ 3 pts'),
        ]);
    }

    private function seedColRules(string $col, array $rules): void
    {
        if (!Schema::hasTable('app_settings')) return;
        $marker = self::KEY_COL_FORMAT . '_' . $col . '_seeded';
        if (DB::table('app_settings')->where('key', \App\Support\CompanySetting::readKey($marker))->exists()) return;

        $row  = DB::table('app_settings')->where('key', \App\Support\CompanySetting::readKey(self::KEY_COL_FORMAT))->first(['value']);
        $data = ($row && $row->value) ? json_decode($row->value, true) : null;
        $legacy = is_array($data) && $data !== [] && !isset($data['groups']);   // lumang {col: [rules]} na shape: huwag galawin
        if (!is_array($data) || !isset($data['groups']) || !is_array($data['groups'])) $data = ['groups' => []];

        $has = false;
        foreach ($data['groups'] as $g) {
            if (in_array($col, (array) ($g['cols'] ?? []), true)) $has = true;
        }
        if (!$has && !$legacy) {
            $data['groups'][] = ['cols' => [$col], 'rules' => $rules];
            DB::table('app_settings')->updateOrInsert(
                ['key' => \App\Support\CompanySetting::writeKey(self::KEY_COL_FORMAT)],
                ['value' => json_encode($data, JSON_UNESCAPED_SLASHES), 'updated_at' => now(), 'created_at' => now()]
            );
        }
        DB::table('app_settings')->updateOrInsert(['key' => \App\Support\CompanySetting::writeKey($marker)], ['value' => '1', 'updated_at' => now(), 'created_at' => now()]);
    }
    private function colFormatKey(string $table): string
    {
        if ($table === 'campaigns')     return self::KEY_CAMPAIGNS_COL_FORMAT;
        if ($table === 'daily_summary') return self::KEY_DAILY_SUMMARY_COL_FORMAT;
        if ($table === 'breakdown')     return self::KEY_BREAKDOWN_COL_FORMAT;
        return self::KEY_COL_FORMAT;
    }

    /** POST /owner/column-settings/breakeven-pct — single number 0..100. */
    public function saveBreakevenPct(Request $request)
    {
        $this->checkAccess();
        $val = $request->input('value');
        if (!is_numeric($val)) return response()->json(['ok' => false, 'error' => 'Invalid number'], 422);
        $val = (float) $val;
        if ($val < 0 || $val > 100) return response()->json(['ok' => false, 'error' => 'Out of range'], 422);
        DB::table('app_settings')->updateOrInsert(
            ['key' => \App\Support\CompanySetting::writeKey(self::KEY_BREAKEVEN_PCT)],
            ['value' => (string) $val, 'updated_at' => now(), 'created_at' => now()]
        );
        return response()->json(['ok' => true, 'value' => $val]);
    }

    /**
     * POST /owner/column-settings/col-format — replaces the full groups list.
     * Body: { table: 'owner_private'|'campaigns', groups: [ { cols, rules } ] }
     * Stored shape: { "groups": [...] } (no byCol persisted — derived on read).
     *
     * A rule's `value` may be a number or `{type:"ref",table:"owner_private",col:"..."}`.
     */
    public function saveColFormat(Request $request)
    {
        $this->checkAccess();
        $table = (string) $request->input('table', 'owner_private');
        if (!array_key_exists($table, self::CATALOG)) {
            return response()->json(['ok' => false, 'error' => 'Unknown table'], 422);
        }
        $payload = $request->input('groups');
        if (is_string($payload)) {
            $decoded = json_decode($payload, true);
            $payload = is_array($decoded) ? $decoded : null;
        }
        if (!is_array($payload)) return response()->json(['ok' => false, 'error' => 'Invalid payload'], 422);

        $allowedIds   = array_column(self::CATALOG[$table], 'id');
        $allowedSet   = array_flip($allowedIds);
        // Numeric ops + null-check ops. is_null/is_not_null skip value validation.
        $allowedOps   = ['>', '>=', '=', '<=', '<', 'is_null', 'is_not_null'];
        $refTargetIds = array_column(self::CATALOG['owner_private'], 'id');
        $refTargetSet = array_flip($refTargetIds);

        $cleanValue = function ($v) use ($refTargetSet) {
            if (is_numeric($v)) return (float) $v;
            if (is_array($v)
                && (($v['type'] ?? null) === 'ref')
                && (($v['table'] ?? null) === 'owner_private')
                && is_string($v['col'] ?? null)
                && isset($refTargetSet[$v['col']])
            ) {
                return ['type' => 'ref', 'table' => 'owner_private', 'col' => $v['col']];
            }
            // Formula expression — string with {{column}} tokens + math operators.
            if (is_array($v)
                && (($v['type'] ?? null) === 'formula')
                && is_string($v['expr'] ?? null)
                && strlen(trim((string)$v['expr'])) > 0
                && strlen((string)$v['expr']) <= 500
            ) {
                return ['type' => 'formula', 'expr' => trim((string)$v['expr'])];
            }
            return null;
        };

        $groups = [];
        foreach ($payload as $g) {
            if (!is_array($g)) continue;
            $cols = [];
            foreach ((array)($g['cols'] ?? []) as $c) {
                if (is_string($c) && isset($allowedSet[$c]) && !in_array($c, $cols, true)) $cols[] = $c;
            }
            $rules = [];
            foreach ((array)($g['rules'] ?? []) as $r) {
                if (!is_array($r)) continue;
                $op = (string) ($r['op'] ?? '');
                if (!in_array($op, $allowedOps, true)) continue;
                // Null-check ops don't need a value.
                $isNullOp = ($op === 'is_null' || $op === 'is_not_null');
                $val = null;
                if (!$isNullOp) {
                    $val = $cleanValue($r['value'] ?? null);
                    if ($val === null) continue;
                }
                $bg = trim((string) ($r['bg'] ?? '#fee2e2'));
                if (!preg_match('/^#[0-9a-fA-F]{6}$/', $bg)) $bg = '#fee2e2';
                $color = trim((string) ($r['color'] ?? ''));
                if ($color !== '' && !preg_match('/^#[0-9a-fA-F]{6}$/', $color)) $color = '';
                // NEW: compare_col — column whose value to evaluate (default '' = self)
                $cmpCol = trim((string) ($r['compare_col'] ?? ''));
                if ($cmpCol !== '' && !isset($allowedSet[$cmpCol])) $cmpCol = '';
                // NEW: active_state — 'active' | 'off' | 'any'. Default 'active'
                // (existing rules treated as Active-only).
                $activeState = (string) ($r['active_state'] ?? 'active');
                if (!in_array($activeState, ['active', 'off', 'any'], true)) {
                    $activeState = 'active';
                }
                $rules[] = [
                    'op'           => $op,
                    'value'        => $val,
                    'bg'           => strtolower($bg),
                    'color'        => $color === '' ? '' : strtolower($color),
                    'bold'         => !empty($r['bold']),
                    'label'        => mb_substr(trim((string) ($r['label'] ?? '')), 0, 40),
                    'compare_col'  => $cmpCol,
                    'active_state' => $activeState,
                ];
                if (count($rules) >= 20) break;
            }
            if (!empty($cols) && !empty($rules)) {
                $groups[] = ['cols' => $cols, 'rules' => $rules];
            }
            if (count($groups) >= 30) break;
        }

        DB::table('app_settings')->updateOrInsert(
            ['key' => \App\Support\CompanySetting::writeKey($this->colFormatKey($table))],
            ['value' => json_encode(['groups' => $groups], JSON_UNESCAPED_SLASHES),
             'updated_at' => now(), 'created_at' => now()]
        );

        // Return groups + flattened byCol so the client can refresh its state
        // without a full reload.
        $byCol = [];
        foreach ($groups as $g) {
            foreach ($g['cols'] as $c) {
                if (!isset($byCol[$c])) $byCol[$c] = [];
                foreach ($g['rules'] as $r) $byCol[$c][] = $r;
            }
        }
        return response()->json(['ok' => true, 'table' => $table, 'groups' => $groups, 'byCol' => $byCol]);
    }

    /**
     * POST /owner/column-settings/save
     * Body: { table: 'owner_private'|'campaigns', order: [...], hidden: [...] }
     */
    public function save(Request $request)
    {
        $this->checkAccess();

        $table = (string) $request->input('table', '');
        if (!array_key_exists($table, self::CATALOG)) {
            return response()->json(['ok' => false, 'error' => 'Unknown table'], 422);
        }

        $allowedIds = array_column(self::CATALOG[$table], 'id');
        $allowedSet = array_flip($allowedIds);

        $clean = function (array $arr) use ($allowedSet) {
            $out  = [];
            $seen = [];
            foreach ($arr as $v) {
                if (!is_string($v)) continue;
                $v = trim($v);
                if ($v === '' || isset($seen[$v]) || !isset($allowedSet[$v])) continue;
                $seen[$v] = true;
                $out[] = $v;
            }
            return $out;
        };

        $payload = $this->oneAtATime($table, function () use ($request, $table, $clean) {
            // Partial-update support: only fields actually present in the request
            // overwrite existing. So drag-to-reorder sa /owner/private (POSTs only
            // 'order') won't wipe out the saved 'hidden' + 'visible_by_role' lists.
            $existing = $this->loadConfigMatrix($table); // returns ['order','hidden','visible_by_role']

            if ($request->has('order')) {
                $order = $clean((array) $request->input('order', []));
            } else {
                $order = $existing['order'] ?? [];
            }

            if ($request->has('hidden')) {
                $hidden = $clean((array) $request->input('hidden', []));
            } else {
                $hidden = $existing['hidden'] ?? [];
            }

            if ($request->has('visible_by_role')) {
                $visibleByRoleInput = (array) $request->input('visible_by_role', []);
                $visibleByRole = [];
                foreach (self::NON_CEO_ROLES as $r) {
                    // Spec 419: a page opened before the rename posts "Marketing" for "Marketing Staff 1".
                    $list = $visibleByRoleInput[$r] ?? ($r === \App\Support\AccountRoles::MARKETING ? ($visibleByRoleInput[\App\Support\AccountRoles::MARKETING_BEFORE_419] ?? []) : []);
                    if (!is_array($list)) $list = [];
                    $visibleByRole[$r] = $clean($list);
                }
            } else {
                $visibleByRole = $existing['visible_by_role'] ?? [];
                // A form without any role list is a full save from a settings page that was opened before it sent its
                // empty lists: no role had a box ticked, so the ticks go and the other columns stay. Partial saves are JSON.
                if ($table === 'owner_private' && !$request->isJson()) {
                    $visibleByRole = array_map(fn (array $list) => array_diff($list, self::CEO_ONLY_UNTIL_TICKED), $visibleByRole);
                }
            }
            $visibleByRole = array_map(fn (array $list) => $this->roleListToSave($table, $list), $visibleByRole);

            $payload = [
                'order'           => $order,
                'hidden'          => $hidden,
                'visible_by_role' => $visibleByRole,
            ];

            $key = $this->keyFor($table);
            DB::table('app_settings')->updateOrInsert(
                ['key' => \App\Support\CompanySetting::writeKey($key)],
                ['value' => json_encode($payload, JSON_UNESCAPED_SLASHES), 'updated_at' => now(), 'created_at' => now()]
            );

            return $payload;
        });

        return response()->json(['ok' => true, 'config' => $payload]);
    }

    /**
     * Save, Save as default and Reset of a table wait for each other (spec 339): each first locks the table's live row
     * and then reads and writes in the same transaction, so none can write back a tick that it read before an untick.
     * Without a live row everything works as it did before: MySQL would lock the gap of a missing row, which other
     * settings share, and two tables' first saves could then fail. Whether it exists is looked up before the
     * transaction: an ordinary read inside it, before the lock, would fix what the reads after the lock see.
     */
    private function oneAtATime(string $table, callable $step): mixed
    {
        $live = DB::table('app_settings')->where('key', \App\Support\CompanySetting::writeKey($this->keyFor($table)));
        if (!$live->exists()) return $step();

        return DB::transaction(function () use ($live, $step) {
            $live->clone()->lockForUpdate()->first(['key']);

            return $step();
        });
    }

    /** A role's list of catalog ids as it is saved: no CEO column, except a tick on the Page Summary table. */
    private function roleListToSave(string $table, array $ids): array
    {
        $out = array_values(array_diff($ids, self::CEO_COLUMNS));
        if ($table !== 'owner_private') return $out;
        foreach (array_intersect(self::CEO_ONLY_UNTIL_TICKED, $ids) as $id) $out[] = $id . self::TICKED;
        return $out;
    }

    /** The CEO_ONLY_UNTIL_TICKED columns ticked for a role in a decoded owner_private_cols value. */
    private function tickedColumns(mixed $saved, string $role): array
    {
        $list = is_array($saved) && is_array($saved['visible_by_role'] ?? null) ? ($saved['visible_by_role'][$role] ?? null) : null;
        if (!is_array($list) || !array_is_list($list)) return [];
        return array_values(array_filter(self::CEO_ONLY_UNTIL_TICKED, fn ($id) => in_array($id . self::TICKED, $list, true)));
    }

    /**
     * May this role see the Claude Action text and header on /owner/private now? The one check for it (spec 339).
     * $role is the normalized real role. Read from the saved row every time, never cached; an unknown role, a missing
     * or broken setting and a failed read all mean no.
     */
    public function roleSeesClaudeAction(string $role): bool
    {
        // Exact names only, as before 385 (S-339.1.8: a made-up spelling such as "ceo" sees nothing): CEO or Owner.
        if (in_array($role, \App\Support\AccountRoles::TOP, true)) return true;
        if (!in_array($role, self::NON_CEO_ROLES, true)) return false;
        try {
            $value = DB::table('app_settings')->where('key', \App\Support\CompanySetting::readKey(self::KEY_OWNER_PRIVATE))->value('value');
            return in_array('claude_action', $this->tickedColumns(json_decode((string) $value, true), $role), true);
        } catch (\Throwable $e) {
            \Log::warning('Claude Action setting could not be read, hidden: ' . $e->getMessage());
            return false;
        }
    }

    /** The columns whose role checkboxes the settings page locks. */
    public static function lockedForRoles(string $table): array
    {
        return $table === 'owner_private' ? self::CEO_ONLY : self::CEO_COLUMNS;
    }

    /**
     * Load resolved config for a given table, optionally filtered by role.
     *
     * - CEO (or null role): returns the global `hidden` list as-is. CEO sees
     *   everything except what they explicitly hid.
     * - Non-CEO role: `hidden` list = complement of `visible_by_role[role]`,
     *   so the role only sees columns explicitly granted by CEO.
     *
     * Order is global (shared across all roles).
     */
    public function loadConfig(string $table, ?string $role = null): array
    {
        if (!array_key_exists($table, self::CATALOG)) {
            return ['order' => [], 'hidden' => []];
        }

        $row = DB::table('app_settings')->where('key', \App\Support\CompanySetting::readKey($this->keyFor($table)))->first(['value']);
        $allowedIds = array_column(self::CATALOG[$table], 'id');
        $allowedSet = array_flip($allowedIds);

        $order = $allowedIds; // default: catalog order
        $hiddenCEO = [];
        $visibleByRole = [];

        if ($row && $row->value) {
            $decoded = json_decode($row->value, true);
            if (is_array($decoded)) {
                if (!empty($decoded['order']) && is_array($decoded['order'])) {
                    $valid = [];
                    foreach ($decoded['order'] as $id) {
                        if (is_string($id) && isset($allowedSet[$id])) $valid[] = $id;
                    }
                    // Append any catalog ids not in the saved order so new
                    // columns added to the catalog after the save still appear.
                    $order = $this->appendMissingIds($valid, $allowedIds);
                }
                if (!empty($decoded['hidden']) && is_array($decoded['hidden'])) {
                    foreach ($decoded['hidden'] as $id) {
                        if (is_string($id) && isset($allowedSet[$id])) $hiddenCEO[] = $id;
                    }
                }
                if (!empty($decoded['visible_by_role']) && is_array($decoded['visible_by_role'])) {
                    $unsaved = $this->visibleUntilSaved($table, $decoded);
                    foreach (self::NON_CEO_ROLES as $r) {
                        $list = $decoded['visible_by_role'][$r] ?? null;
                        if (is_array($list)) {
                            $clean = [];
                            foreach ($list as $id) {
                                if (is_string($id) && isset($allowedSet[$id])) $clean[] = $id;
                            }
                            $visibleByRole[$r] = array_values(array_unique(array_merge($clean, $unsaved)));
                        }
                    }
                }
                [$hiddenCEO, $visibleByRole] = $this->hideReplacedUntilSaved($table, $decoded, $hiddenCEO, $visibleByRole);
            }
        } else {
            // Nothing saved → derive CEO hidden from default-visible list,
            // and start non-CEO roles with empty visibility (must opt in).
            $vis = array_flip(self::DEFAULT_VISIBLE[$table] ?? $allowedIds);
            $hiddenCEO = array_values(array_filter($allowedIds, fn($id) => !isset($vis[$id])));
        }

        // Resolve the hidden list per role.
        if ($role === null || \App\Support\AccountRoles::isCeoOrOwner($role)) {
            $hidden = $hiddenCEO;
        } else {
            // Breakdown: default = ALL VISIBLE kapag WALA pang naka-save na per-role
            // config para sa role na ito (per CEO choice). Pag may saved (kahit empty
            // = sadyang itinago lahat) → gamitin yon. Ibang table = opt-in (empty).
            $visible = $visibleByRole[$role]
                ?? (($table === 'breakdown') ? $allowedIds : []);
            $vSet = array_flip($visible);
            $hidden = array_values(array_filter($allowedIds, fn($id) => !isset($vSet[$id])));
            // CEO-only columns: laging hidden sa ibang role, kahit ibigay ng visible_by_role.
            $hidden = array_merge($hidden, array_intersect(self::CEO_COLUMNS, $allowedIds));
        }

        return ['order' => $order, 'hidden' => array_values(array_unique($hidden))];
    }

    /** Ang VISIBLE_TO_ROLES_UNTIL_SAVED ng table na wala pa sa saved order. */
    private function visibleUntilSaved(string $table, array $decoded): array
    {
        $ids = self::VISIBLE_TO_ROLES_UNTIL_SAVED[$table] ?? [];
        if ($ids === [] || empty($decoded['order']) || !is_array($decoded['order'])) return [];
        return array_values(array_diff($ids, array_filter($decoded['order'], 'is_string')));
    }

    /** REPLACED_UNTIL_SAVED: itago ang mga pinalitang column sa CEO at sa bawat role habang wala pa ang kapalit sa saved order. */
    private function hideReplacedUntilSaved(string $table, array $decoded, array $hiddenCEO, array $visibleByRole): array
    {
        $saved = (!empty($decoded['order']) && is_array($decoded['order'])) ? array_filter($decoded['order'], 'is_string') : [];
        foreach (self::REPLACED_UNTIL_SAVED[$table] ?? [] as $id => $replaced) {
            if (in_array($id, $saved, true)) continue;
            $hiddenCEO = array_values(array_unique(array_merge($hiddenCEO, $replaced)));
            foreach ($visibleByRole as $r => $list) $visibleByRole[$r] = array_values(array_diff($list, $replaced));
        }
        return [$hiddenCEO, $visibleByRole];
    }

    /**
     * Idagdag sa dulo ang catalog ids na wala sa saved order; ang CEO_COLUMNS ay isiningit
     * sa kasunod ng naunang catalog column nila (claude_* = kasunod ng Action).
     */
    private function appendMissingIds(array $valid, array $allowedIds): array
    {
        foreach ($allowedIds as $i => $id) {
            if (in_array($id, $valid, true)) continue;
            // kapalit ng ibang column (REPLACED_UNTIL_SAVED): isingit bago ang unang pinalitan na nasa saved order
            $replaced = array_merge([], ...array_values(array_column(self::REPLACED_UNTIL_SAVED, $id)));
            $before   = array_values(array_intersect($valid, $replaced));
            if ($before !== []) {
                array_splice($valid, array_search($before[0], $valid, true), 0, [$id]);
                continue;
            }
            $pos = ($i > 0 && (in_array($id, self::CEO_COLUMNS, true) || in_array($id, self::PLACED_AFTER_PREVIOUS, true)))
                ? array_search($allowedIds[$i - 1], $valid, true) : false;
            if ($pos === false) $valid[] = $id;
            else array_splice($valid, $pos + 1, 0, [$id]);
        }
        return $valid;
    }

    /**
     * Load full settings matrix for a table — used by the settings page UI.
     * Returns the global order, CEO's hidden list, and the visible_by_role map.
     */
    public function loadConfigMatrix(string $table): array
    {
        if (!array_key_exists($table, self::CATALOG)) {
            return ['order' => [], 'hidden' => [], 'visible_by_role' => []];
        }
        $row = DB::table('app_settings')->where('key', \App\Support\CompanySetting::readKey($this->keyFor($table)))->first(['value']);
        $allowedIds = array_column(self::CATALOG[$table], 'id');
        $allowedSet = array_flip($allowedIds);

        $order = $allowedIds;
        $hidden = [];
        $visibleByRole = [];
        $decoded = null;

        if ($row && $row->value) {
            $decoded = json_decode($row->value, true);
            if (is_array($decoded)) {
                if (!empty($decoded['order']) && is_array($decoded['order'])) {
                    $valid = [];
                    foreach ($decoded['order'] as $id) {
                        if (is_string($id) && isset($allowedSet[$id])) $valid[] = $id;
                    }
                    $order = $this->appendMissingIds($valid, $allowedIds);
                }
                if (!empty($decoded['hidden']) && is_array($decoded['hidden'])) {
                    foreach ($decoded['hidden'] as $id) {
                        if (is_string($id) && isset($allowedSet[$id])) $hidden[] = $id;
                    }
                }
                if (!empty($decoded['visible_by_role']) && is_array($decoded['visible_by_role'])) {
                    $unsaved = $this->visibleUntilSaved($table, $decoded);
                    foreach (self::NON_CEO_ROLES as $r) {
                        $list = $decoded['visible_by_role'][$r] ?? [];
                        if (is_array($list)) {
                            $clean = [];
                            foreach ($list as $id) {
                                if (is_string($id) && isset($allowedSet[$id])) $clean[] = $id;
                            }
                            $visibleByRole[$r] = array_values(array_unique(array_merge($clean, $unsaved)));
                        }
                    }
                }
                [$hidden, $visibleByRole] = $this->hideReplacedUntilSaved($table, $decoded, $hidden, $visibleByRole);
            }
        } else {
            $vis =array_flip(self::DEFAULT_VISIBLE[$table] ?? $allowedIds);
            $hidden = array_values(array_filter($allowedIds, fn($id) => !isset($vis[$id])));
        }

        // Ensure each non-CEO role has an entry. Breakdown UI default = all-checked
        // (all visible, per CEO choice); ibang table = empty (opt-in).
        foreach (self::NON_CEO_ROLES as $r) {
            if (!array_key_exists($r, $visibleByRole)) {
                $visibleByRole[$r] = ($table === 'breakdown') ? $allowedIds : [];
            }
            // CEO columns: a stored plain id is never checked; on the Page Summary table a saved tick is.
            $visibleByRole[$r] = array_values(array_merge(
                array_diff($visibleByRole[$r], self::CEO_COLUMNS),
                $table === 'owner_private' ? $this->tickedColumns($decoded, $r) : []
            ));
        }

        return [
            'order'           => $order,
            'hidden'          => array_values(array_unique($hidden)),
            'visible_by_role' => $visibleByRole,
        ];
    }

    private function keyFor(string $table): string
    {
        if ($table === 'campaigns')     return self::KEY_CAMPAIGNS;
        if ($table === 'daily_summary') return self::KEY_DAILY_SUMMARY;
        if ($table === 'breakdown')     return self::KEY_BREAKDOWN;
        return self::KEY_OWNER_PRIVATE;
    }

    /**
     * Returns the pair of (live, default) app_settings keys that belong to a
     * table. The "_default" snapshot is what the Reset button restores to.
     * Includes both the column-config key and its companion col_format key.
     */
    private function keysForReset(string $table): array
    {
        $colsKey   = $this->keyFor($table);
        $formatKey = $this->colFormatKey($table);
        return [
            'cols'        => $colsKey,
            'cols_default'  => $colsKey . '_default',
            'format'      => $formatKey,
            'format_default'=> $formatKey . '_default',
        ];
    }

    /**
     * POST /owner/column-settings/{table}/save-as-default
     * Snapshots the CURRENT live column-settings + conditional-formatting
     * rows as `*_default` keys. Click after tuning the settings to your
     * liking; the Reset button below will revert to this snapshot.
     */
    public function saveAsDefault(string $table)
    {
        $this->checkAccess();
        if (!array_key_exists($table, self::CATALOG)) abort(404);

        $k = $this->keysForReset($table);
        $now = now();

        $this->oneAtATime($table, function () use ($k, $now) {
            // Copy live → default for both cols and col_format. Empty live row →
            // empty default (consistent).
            foreach ([['cols', 'cols_default'], ['format', 'format_default']] as [$liveK, $defK]) {
                $live = DB::table('app_settings')->where('key', \App\Support\CompanySetting::readKey($k[$liveK]))->first(['value']);
                $val  = $live?->value;
                DB::table('app_settings')->updateOrInsert(
                    ['key' => \App\Support\CompanySetting::writeKey($k[$defK])],
                    ['value' => $val, 'updated_at' => $now, 'created_at' => $now]
                );
            }
        });

        return back()->with('status', "✓ Saved current {$table} settings as the new default.");
    }

    /**
     * POST /owner/column-settings/{table}/reset-to-default
     * Restores live column-settings + col_format from the `*_default` snapshot.
     * If no snapshot exists, falls back to:
     *   - cols:   DEFAULT_VISIBLE-derived config (CEO-only visibility, no per-role grants)
     *   - format: deletes the live row (empty rules)
     */
    public function resetToDefault(string $table)
    {
        $this->checkAccess();
        if (!array_key_exists($table, self::CATALOG)) abort(404);

        $k = $this->keysForReset($table);
        $now = now();

        $this->oneAtATime($table, function () use ($table, $k, $now) {
            // ── cols ──
            $colsDefault = DB::table('app_settings')->where('key', \App\Support\CompanySetting::readKey($k['cols_default']))->first(['value']);
            if ($colsDefault && $colsDefault->value) {
                DB::table('app_settings')->updateOrInsert(
                    ['key' => \App\Support\CompanySetting::writeKey($k['cols'])],
                    ['value' => $colsDefault->value, 'updated_at' => $now, 'created_at' => $now]
                );
            } else {
                // No snapshot → build a sensible code-default: catalog order, hide
                // anything not in DEFAULT_VISIBLE for that table, no per-role grants.
                $allowedIds  = array_column(self::CATALOG[$table] ?? [], 'id');
                $visibleSet  = array_flip(self::DEFAULT_VISIBLE[$table] ?? []);
                $hidden      = array_values(array_filter($allowedIds, fn ($id) => !isset($visibleSet[$id])));
                $payload     = json_encode([
                    'order'           => $allowedIds,
                    'hidden'          => $hidden,
                    'visible_by_role' => [],
                ]);
                DB::table('app_settings')->updateOrInsert(
                    ['key' => \App\Support\CompanySetting::writeKey($k['cols'])],
                    ['value' => $payload, 'updated_at' => $now, 'created_at' => $now]
                );
            }

            // ── col_format ──
            $formatDefault = DB::table('app_settings')->where('key', \App\Support\CompanySetting::readKey($k['format_default']))->first(['value']);
            if ($formatDefault && $formatDefault->value) {
                DB::table('app_settings')->updateOrInsert(
                    ['key' => \App\Support\CompanySetting::writeKey($k['format'])],
                    ['value' => $formatDefault->value, 'updated_at' => $now, 'created_at' => $now]
                );
            } else {
                // No snapshot → clear formatting entirely.
                DB::table('app_settings')->where('key', \App\Support\CompanySetting::writeKey($k['format']))->delete();
            }
        });

        return back()->with('status', "↺ Reset {$table} settings to default.");
    }
}
