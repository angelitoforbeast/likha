<?php

namespace App\Http\Controllers;

use App\Models\NavLink;
use App\Models\NavLinkRoleVisibility;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

/**
 * CEO-managed nav settings. Controls which roles see which navlinks via a
 * matrix UI at /owner/nav-settings.
 *
 * Backend: nav_links (catalog) + nav_link_role_visibility (per-role checkbox).
 * Layout reads visibility via NavLink::visibleFor($role) when rendering the
 * top nav, replacing the old hardcoded @if($role) blocks.
 */
class NavSettingsController extends Controller
{
    /**
     * Roles supported in the matrix. Matches employee_profiles.role values. Spec 385: no Owner column: the Owner reads the
     * CEO's column (AccountRoles::rowRole), so it always sees what a CEO sees.
     *
     * Spec 419 amendment 2: "Marketing" is "Marketing Staff 1"; the new roles of the role list have a column too, unticked
     * (they have no visibility row, so they open no nav-guarded page until the CEO ticks a link for them here).
     */
    public const ROLES = [
        'CEO',
        'Admin', // spec 379
        'Marketing Manager',
        'Marketing - OIC',
        'Senior Marketing',
        'Marketing Staff 1',
        'Marketing Staff 2',
        'Marketing Staff 3',
        'Marketing Assistant - OIC',
        'Marketing Assistant 1',
        'Marketing Assistant 2',
        'Marketing Assistant 3',
        'Data Encoder - OIC',
        'Senior Data Encoder',
        'Data Encoder 2',
        'Data Encoder',
        'QA - OIC',
        'Senior QA',
        'QA',
    ];

    /** The matrix as before spec 379: Admin is left out while the identity switch is off. */
    public const ROLES_BEFORE_379 = [
        'CEO',
        'Marketing Manager',
        'Marketing - OIC',
        'Senior Marketing',
        'Marketing Staff 1',
        'Marketing Staff 2',
        'Marketing Staff 3',
        'Marketing Assistant - OIC',
        'Marketing Assistant 1',
        'Marketing Assistant 2',
        'Marketing Assistant 3',
        'Data Encoder - OIC',
        'Senior Data Encoder',
        'Data Encoder 2',
        'Data Encoder',
        'QA - OIC',
        'Senior QA',
        'QA',
    ];

    /**
     * The roles of the CEO's "View nav as" menu (the layout): the matrix roles below the CEO and Admin, read without the
     * identity switch (as the menu's list before spec 419: Marketing - OIC, Marketing, Data Encoder - OIC, Data Encoder).
     *
     * @return list<string>
     */
    public static function viewAsRoles(): array
    {
        return array_values(array_filter(self::ROLES, fn (string $r) => !\App\Support\AccountRoles::isCeoOrOwner($r) && $r !== \App\Support\AccountRoles::ADMIN));
    }

    /**
     * The roles the page lists, saves, resets and previews: with the switch off, the list before spec 379, so the page and
     * its writes are as before and the Admin rows the migration added stay untouched.
     */
    public static function roles(): array
    {
        return \App\Support\AccountRoles::adminLive() ? self::ROLES : self::ROLES_BEFORE_379;
    }

    /**
     * Strict CEO-only access. Aborts 403 for any other role / anonymous user.
     */
    private function checkAccess(bool $ownerOnly = true): void
    {
        $role = Auth::user()?->employeeProfile?->role ?? null;
        if (!\App\Support\AccountRoles::isCeoOrOwner($role)) {
            abort(403, 'Nav Settings is CEO-only.');
        }
        // Spec 368d (D12, reviewer's ruling): the nav is the server's; only the owner changes it. Another company's
        // CEO gets 404. One company: every CEO is the owner, nothing is read.
        if ($ownerOnly && !\App\Support\Company::single() && !\App\Support\CompanyNoOwner::isOwner(Auth::user())) abort(404);
    }

    public function index()
    {
        $this->checkAccess();

        $links = NavLink::with('roleVisibility')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        // visibilityMap[link_id][role] = bool
        $visibilityMap = [];
        foreach ($links as $link) {
            foreach ($link->roleVisibility as $v) {
                $visibilityMap[$link->id][$v->role] = (bool) $v->is_visible;
            }
        }

        return view('owner.nav_settings', [
            'links'              => $links,
            'roles'              => self::roles(),
            // Sidebar sections (spec 295); null while the section migration has not run.
            'sections'           => Schema::hasColumn('nav_links', 'section') ? \App\Support\NavSections::names() : null,
            'visibilityMap'      => $visibilityMap,
            'saved'              => session('nav_settings_saved', false),
            'unregisteredRoutes' => NavLink::unregisteredRoutes(),
        ]);
    }

    public function save(Request $request)
    {
        $this->checkAccess();

        $validated = $request->validate([
            // visibility[link_id][role] = '1' (checkbox). Unchecked checkboxes
            // are NOT submitted by HTML — so the link_id may be missing entirely
            // from this array when all its checkboxes are off. We compensate by
            // iterating ALL known nav_links below.
            'visibility' => 'nullable|array',
            // sort_order[link_id] = integer (from drag-reorder or manual input)
            'sort_order' => 'nullable|array',
            'sort_order.*' => 'nullable|integer|min:0|max:9999',
            // section[link_id] = one of the sidebar sections (spec 295).
            'section' => 'nullable|array',
            'section.*' => ['nullable', 'string', Rule::in(\App\Support\NavSections::names())],
        ]);

        $visibilityPayload = $validated['visibility'] ?? [];
        $sortPayload       = $validated['sort_order'] ?? [];
        $sectionPayload    = Schema::hasColumn('nav_links', 'section') ? array_filter($validated['section'] ?? []) : [];
        $now = now();

        $roles = self::roles(); // read once, not per link
        DB::transaction(function () use ($visibilityPayload, $sortPayload, $sectionPayload, $now, $roles) {
            // Iterate ALL nav_links — para mag-save din yung "all-unchecked" rows.
            // If the row's id isn't sa $visibilityPayload, we treat it as
            // "everything false" (which is the correct intent: user unchecked all
            // boxes for that row).
            $allLinkIds = NavLink::pluck('id');
            foreach ($allLinkIds as $linkId) {
                $perRole = (array) ($visibilityPayload[$linkId] ?? []);
                foreach ($roles as $role) {
                    $isVisible = !empty($perRole[$role]);
                    NavLinkRoleVisibility::updateOrCreate(
                        ['nav_link_id' => (int) $linkId, 'role' => $role],
                        ['is_visible' => $isVisible, 'updated_at' => $now]
                    );
                }
            }

            // Update sort_order per link. Only touches rows present sa payload.
            foreach ($sortPayload as $linkId => $order) {
                NavLink::where('id', (int) $linkId)
                    ->update(['sort_order' => (int) $order, 'updated_at' => $now]);
            }

            // Section per link (spec 295). Only touches rows present sa payload.
            foreach ($sectionPayload as $linkId => $section) {
                NavLink::where('id', (int) $linkId)->update(['section' => $section, 'updated_at' => $now]);
            }
        });
        // The storage banner caches each role's access for 60 s; a saved checkbox should count from the next page view.
        \App\Services\StorageWarning::forgetAccess();

        return redirect()
            ->route('owner.nav-settings')
            ->with('nav_settings_saved', true);
    }

    /**
     * Register a previously-undiscovered route as a NavLink. Defaults the new
     * link to CEO-only visibility (safest — CEO can grant to other roles via
     * the matrix). Derives label / key from the URL path; admin can rename
     * sa /owner/nav-settings later (currently no rename UI but DB-edit works).
     */
    public function addRoute(Request $request)
    {
        $this->checkAccess();

        $validated = $request->validate([
            'url'   => 'required|string|max:255',
            'label' => 'nullable|string|max:100',
        ]);

        $url = '/' . ltrim($validated['url'], '/');
        if (str_contains($url, '{')) {
            return back()->withErrors(['url' => 'Cannot add parameterized routes.']);
        }
        // Bail if already exists
        if (NavLink::where('route_url', $url)->exists()) {
            return back()->withErrors(['url' => 'Already registered.']);
        }

        // Derive key from URL: '/foo/bar/baz' → 'foo_bar_baz'
        $key = strtolower(preg_replace('/[^a-z0-9]+/i', '_', trim($url, '/')));
        $key = substr($key, 0, 80);
        // Avoid key collisions: append number suffix if needed.
        $baseKey = $key;
        $suffix = 2;
        while (NavLink::where('key', $key)->exists()) {
            $key = $baseKey . '_' . $suffix++;
        }

        // Derive label: capitalize last path segment, replace separators
        $label = $validated['label'] ?? ucwords(str_replace(['-', '_', '/'], ' ', trim($url, '/')));
        $label = substr($label, 0, 100);

        $now = now();
        $maxSort = (int) NavLink::max('sort_order');
        $link = NavLink::create([
            'key'            => $key,
            'label'          => $label,
            'route_url'      => $url,
            // Auto-guess icon from URL keywords (NavIconGuesser maps common
            // route segments to Font Awesome classes). Falls back to a generic
            // chain link when no keyword matches.
            'icon'           => \App\Services\NavIconGuesser::guess($url),
            'active_pattern' => ltrim($url, '/') . '*',
            'sort_order'     => $maxSort + 1,
            // Its sidebar section from the url (More when unknown); the CEO can move it in the table.
            ...(Schema::hasColumn('nav_links', 'section') ? ['section' => \App\Support\NavSections::forUrl($url)] : []),
            'is_active'      => true,
        ]);

        // Default visibility: CEO only
        foreach (self::roles() as $role) {
            NavLinkRoleVisibility::create([
                'nav_link_id' => $link->id,
                'role'        => $role,
                'is_visible'  => \App\Support\AccountRoles::isCeoOrOwner($role),
            ]);
        }

        return redirect()
            ->route('owner.nav-settings')
            ->with('nav_settings_saved', true);
    }

    /**
     * Reset ALL nav settings to factory defaults — pull from
     * NavLink::defaultData() (canonical seed). Wipes existing visibility +
     * sort_order, re-inserts. Also adds any links that exist in defaultData
     * but not yet sa DB (handy after adding a new link to the catalog).
     *
     * Existing links NOT in defaultData are LEFT ALONE (e.g., CEO manually
     * added one via direct DB insert — we don't delete random extras).
     */
    public function reset()
    {
        $this->checkAccess();

        $defaults = NavLink::defaultData();
        $now = now();
        $allRoles = self::roles();

        $hasSection = Schema::hasColumn('nav_links', 'section');

        DB::transaction(function () use ($defaults, $now, $allRoles, $hasSection) {
            $sort = 1;
            foreach ($defaults as $d) {
                $visible = $d['visible'];
                $base = [
                    'label'          => $d['label'],
                    'route_url'      => $d['route_url'],
                    'icon'           => $d['icon'],
                    'active_pattern' => $d['active_pattern'],
                    'sort_order'     => $sort,
                    ...($hasSection ? ['section' => $d['section']] : []),
                    // Spec 412: Bookings stays active only while a company of the server takes appointments.
                    'is_active'      => $d['key'] === 'bookings' ? \App\Support\BusinessType::anyAppointments() : true,
                    'updated_at'     => $now,
                ];
                // Upsert by `key` — preserves existing IDs (so audit / references stay valid).
                $link = NavLink::firstOrNew(['key' => $d['key']]);
                $link->fill($base);
                if (!$link->exists) $link->created_at = $now;
                $link->save();

                // Reset visibility per role: visible if listed sa defaults, else false.
                foreach ($allRoles as $role) {
                    NavLinkRoleVisibility::updateOrCreate(
                        ['nav_link_id' => $link->id, 'role' => $role],
                        ['is_visible'  => in_array($role, $visible, true), 'updated_at' => $now]
                    );
                }
                // Spec 419: a row still under the old spelling "Marketing" is replaced by the "Marketing Staff 1" row above.
                NavLinkRoleVisibility::where('nav_link_id', $link->id)->where('role', \App\Support\AccountRoles::MARKETING_BEFORE_419)->delete();
                $sort++;
            }
        });
        \App\Services\StorageWarning::forgetAccess(); // as in save()

        return redirect()
            ->route('owner.nav-settings')
            ->with('nav_settings_saved', true);
    }

    /**
     * CEO-only "view as role" toggle for the top nav. Stores in session so
     * the choice persists across page loads until cleared. The layout reads
     * this and renders the nav as if the CEO were the chosen role — without
     * actually changing the CEO's auth/permissions (preview only).
     */
    public function setViewAs(Request $request)
    {
        $this->checkAccess(false);
        $role = (string) $request->input('role', '');
        // Spec 419: the old spelling "Marketing" previews as "Marketing Staff 1".
        if (\App\Support\AccountRoles::isMarketingStaff1($role)) $role = \App\Support\AccountRoles::MARKETING;
        if ($role === '' || \App\Support\AccountRoles::isCeoOrOwner($role)) {
            // Clear → revert to actual role view.
            session()->forget('nav_view_as_role');
        } elseif (in_array($role, self::roles(), true)) {
            session(['nav_view_as_role' => $role]);
        }
        return back();
    }
}
