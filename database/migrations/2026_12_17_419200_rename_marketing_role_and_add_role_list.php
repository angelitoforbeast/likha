<?php

use App\Support\OrgChart\RoleList;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 419 amendment 2: the owner's role list.
 *
 * 1. The role "Marketing" becomes "Marketing Staff 1" everywhere a role name is stored: the global `roles` table (guard
 *    web; when "Marketing Staff 1" is already there the two are merged: model_has_roles and role_has_permissions moved,
 *    then the old row dropped), employee_profiles.role, user_roles.role_name, nav_link_role_visibility.role (a link that
 *    already has a "Marketing Staff 1" row keeps it), and the app_settings values that name roles: the inbox reply roles
 *    (`chatbot.reply_roles`), the column settings' `visible_by_role` (owner_private / campaigns / daily_summary /
 *    breakdown _cols, plain and per company), each company's org chart role map (`company.<co>.org_chart` org.roles; the
 *    chart version is bumped when it changes) and each company's "Sees all pages" row (`company.<co>.org_chart.roles_see_all`).
 *    Roles are compared trimmed, inner spaces collapsed, any case (as AccountRoles does).
 * 2. Adds the missing roles of RoleList::ADDED to `roles` (guard web). No permission and no nav visibility row is copied:
 *    a new role opens no nav-guarded page until the CEO ticks it in Nav Settings.
 * 3. Seeds every active company's "Sees all pages" row from RoleList::SEES_ALL (RolePageAccess::seed: a role the company
 *    already set keeps its value).
 *
 * Not changed: logs and snapshots that copied a role at the time (staff_events, item_edit_logs, access_records,
 * queue_manager_logs, barcode_print_logs, supply_finance_logs) and the old task tables (tasks/everyday_tasks.role_target).
 *
 * Every query is plain and bounded (small tables, rows picked by key or by id). Idempotent: a second run changes nothing.
 * down(): renames "Marketing Staff 1" back to "Marketing" in the same places and drops the added roles nobody holds.
 */
return new class extends Migration
{
    private const OLD = 'Marketing';
    private const NEW = 'Marketing Staff 1';
    private const COLUMN_KEYS = ['owner_private_cols', 'campaigns_cols', 'daily_summary_cols', 'breakdown_cols'];
    private const REPLY_ROLES = 'chatbot.reply_roles';
    private const LIMIT = 20000;

    public function up(): void
    {
        DB::transaction(fn () => $this->rename(self::OLD, self::NEW));
        $this->addRoles();
        $this->forgetPermissionCache();
        if (Schema::hasTable('app_settings')) RoleList::seedSeesAll();
    }

    public function down(): void
    {
        DB::transaction(fn () => $this->rename(self::NEW, self::OLD));
        $this->dropUnusedAddedRoles();
        $this->forgetPermissionCache();
    }

    private static function key(?string $role): string
    {
        return mb_strtolower(preg_replace('/\s+/u', ' ', trim((string) $role)) ?? '');
    }

    private function rename(string $from, string $to): void
    {
        $this->renameInRoles($from, $to);
        $this->renameColumn('employee_profiles', 'role', $from, $to);
        $this->renameColumn('user_roles', 'role_name', $from, $to);
        $this->renameNav($from, $to);
        $this->renameSettings($from, $to);
    }

    // ---- roles (Spatie, guard web) ----

    private function renameInRoles(string $from, string $to): void
    {
        if (!Schema::hasTable('roles')) return;
        $rows = DB::table('roles')->where('guard_name', 'web')->orderBy('id')->limit(self::LIMIT)->get(['id', 'name']);
        $target = $rows->first(fn ($r) => self::key($r->name) === self::key($to));
        foreach ($rows->filter(fn ($r) => self::key($r->name) === self::key($from)) as $old) {
            if ($target === null) {
                DB::table('roles')->where('id', $old->id)->update(['name' => $to, 'updated_at' => now()]);
                $target = (object) ['id' => $old->id, 'name' => $to];
                continue;
            }
            foreach (['model_has_roles', 'role_has_permissions'] as $pivot) $this->movePivot($pivot, (int) $old->id, (int) $target->id);
            DB::table('roles')->where('id', $old->id)->delete();
        }
    }

    /** Moves a pivot's rows from one role to another (a row the other role already has is dropped, never doubled). */
    private function movePivot(string $pivot, int $fromId, int $toId): void
    {
        if (!Schema::hasTable($pivot)) return;
        foreach (DB::table($pivot)->where('role_id', $fromId)->limit(self::LIMIT)->get() as $row) {
            $moved = (array) $row;
            $moved['role_id'] = $toId;
            if (!DB::table($pivot)->where($moved)->exists()) DB::table($pivot)->insert($moved);
        }
        DB::table($pivot)->where('role_id', $fromId)->delete();
    }

    // ---- plain role columns ----

    private function renameColumn(string $table, string $column, string $from, string $to): void
    {
        if (!Schema::hasTable($table) || !Schema::hasColumn($table, $column)) return;
        // Candidates by a plain LIKE on a small table, then the exact rule (trimmed, spaces collapsed, any case) here.
        $word = explode(' ', $from)[0];
        $ids = DB::table($table)->where($column, 'like', '%' . $word . '%')->orderBy('id')->limit(self::LIMIT)->get(['id', $column])
            ->filter(fn ($r) => self::key($r->{$column}) === self::key($from) && $r->{$column} !== $to)->pluck('id')->all();
        foreach (array_chunk($ids, 500) as $chunk) {
            DB::table($table)->whereIn('id', $chunk)->update([$column => $to]);
        }
    }

    private function renameNav(string $from, string $to): void
    {
        if (!Schema::hasTable('nav_link_role_visibility')) return;
        $rows = DB::table('nav_link_role_visibility')->orderBy('id')->limit(self::LIMIT)->get(['id', 'nav_link_id', 'role']);
        $hasTo = [];
        foreach ($rows as $r) {
            if (self::key($r->role) === self::key($to)) $hasTo[(int) $r->nav_link_id] = true;
        }
        foreach ($rows as $r) {
            if (self::key($r->role) !== self::key($from)) continue;
            if (isset($hasTo[(int) $r->nav_link_id])) {
                // The link already has a row under the new name: that one stays, the old is dropped.
                DB::table('nav_link_role_visibility')->where('id', $r->id)->delete();
            } else {
                DB::table('nav_link_role_visibility')->where('id', $r->id)->update(['role' => $to, 'updated_at' => now()]);
                $hasTo[(int) $r->nav_link_id] = true;
            }
        }
    }

    // ---- app_settings values that name roles ----

    private function renameSettings(string $from, string $to): void
    {
        if (!Schema::hasTable('app_settings')) return;

        // The inbox reply roles: a JSON list of role names.
        foreach ($this->rows([self::REPLY_ROLES], ['company.%.' . self::REPLY_ROLES]) as $key => $value) {
            $list = json_decode((string) $value, true);
            if (!is_array($list) || !array_is_list($list)) continue;
            $out = [];
            $changed = false;
            foreach ($list as $role) {
                if (is_string($role) && self::key($role) === self::key($from)) {
                    $role = $to;
                    $changed = true;
                }
                if (!in_array($role, $out, true)) $out[] = $role;
            }
            if ($changed) $this->write($key, json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }

        // The column settings: {"order":[…],"hidden":[…],"visible_by_role":{role: [ids]}}.
        $patterns = array_map(fn ($k) => 'company.%.' . $k, self::COLUMN_KEYS);
        foreach ($this->rows(self::COLUMN_KEYS, $patterns) as $key => $value) {
            $obj = json_decode((string) $value);
            if (!$obj instanceof \stdClass || !isset($obj->visible_by_role) || !$obj->visible_by_role instanceof \stdClass) continue;
            [$map, $changed] = $this->renameKey($obj->visible_by_role, $from, $to);
            if (!$changed) continue;
            $obj->visible_by_role = $map;
            $this->write($key, json_encode($obj, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }

        // Each company's org chart: the role map org.roles {role: level id}. Its version is bumped (readers see a change).
        foreach ($this->rows([], ['company.%.org_chart']) as $key => $value) {
            if (!preg_match('/\Acompany\.[^.]+\.org_chart\z/', $key)) continue;
            $obj = json_decode((string) $value);
            if (!$obj instanceof \stdClass || !isset($obj->org) || !$obj->org instanceof \stdClass
                || !isset($obj->org->roles) || !$obj->org->roles instanceof \stdClass) continue;
            [$map, $changed] = $this->renameKey($obj->org->roles, $from, $to);
            if (!$changed) continue;
            $obj->org->roles = $map;
            $this->write($key, json_encode($obj, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $version = $key . '_version';
            $current = DB::table('app_settings')->where('key', $version)->value('value');
            if ($current !== null) DB::table('app_settings')->where('key', $version)->update(['value' => (string) ((int) $current + 1), 'updated_at' => now()]);
        }

        // Each company's "Sees all pages": {role: bool}.
        foreach ($this->rows([], ['company.%.org_chart.roles_see_all']) as $key => $value) {
            $obj = json_decode((string) $value);
            if (!$obj instanceof \stdClass) continue;
            [$map, $changed] = $this->renameKey($obj, $from, $to);
            if ($changed) $this->write($key, json_encode($map, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
    }

    /**
     * The rows of the given exact keys and key patterns (LIKE on the key column only, which is indexed).
     *
     * @param  list<string>  $keys
     * @param  list<string>  $likes
     * @return array<string, string|null>
     */
    private function rows(array $keys, array $likes): array
    {
        $out = [];
        if ($keys !== []) {
            foreach (DB::table('app_settings')->whereIn('key', $keys)->limit(self::LIMIT)->get(['key', 'value']) as $r) $out[$r->key] = $r->value;
        }
        foreach ($likes as $like) {
            foreach (DB::table('app_settings')->where('key', 'like', $like)->orderBy('key')->limit(self::LIMIT)->get(['key', 'value']) as $r) $out[$r->key] = $r->value;
        }

        return $out;
    }

    /**
     * A JSON object with the key $from renamed to $to, in place. When it already has $to, that value stays and $from is
     * dropped.
     *
     * @return array{0: \stdClass, 1: bool}
     */
    private function renameKey(\stdClass $map, string $from, string $to): array
    {
        $has = false;
        foreach (get_object_vars($map) as $k => $_) {
            if (self::key((string) $k) === self::key($to)) $has = true;
        }
        $out = new \stdClass();
        $changed = false;
        foreach (get_object_vars($map) as $k => $v) {
            if (self::key((string) $k) === self::key($from)) {
                $changed = true;
                if ($has) continue;
                $out->{$to} = $v;
                $has = true;
                continue;
            }
            $out->{$k} = $v;
        }

        return [$out, $changed];
    }

    private function write(string $key, string|false $value): void
    {
        if ($value === false) return;
        DB::table('app_settings')->where('key', $key)->update(['value' => $value, 'updated_at' => now()]);
    }

    // ---- the added roles ----

    private function addRoles(): void
    {
        if (!Schema::hasTable('roles')) return;
        $have = DB::table('roles')->where('guard_name', 'web')->limit(self::LIMIT)->pluck('name')->map(fn ($n) => self::key($n))->all();
        foreach (RoleList::ADDED as $name) {
            if (in_array(self::key($name), $have, true)) continue;
            DB::table('roles')->insert(['name' => $name, 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
            $have[] = self::key($name);
        }
    }

    /** down(): an added role is dropped only when no account, permission or profile holds it. */
    private function dropUnusedAddedRoles(): void
    {
        if (!Schema::hasTable('roles')) return;
        $held = Schema::hasTable('employee_profiles')
            ? DB::table('employee_profiles')->whereNotNull('role')->distinct()->limit(self::LIMIT)->pluck('role')->map(fn ($r) => self::key($r))->all()
            : [];
        $added = array_map(fn ($n) => self::key($n), RoleList::ADDED);
        foreach (DB::table('roles')->where('guard_name', 'web')->limit(self::LIMIT)->get(['id', 'name']) as $r) {
            if (!in_array(self::key($r->name), $added, true) || in_array(self::key($r->name), $held, true)) continue;
            $used = false;
            foreach (['model_has_roles', 'role_has_permissions'] as $pivot) {
                if (Schema::hasTable($pivot) && DB::table($pivot)->where('role_id', $r->id)->exists()) $used = true;
            }
            if (!$used) DB::table('roles')->where('id', $r->id)->delete();
        }
    }

    private function forgetPermissionCache(): void
    {
        try {
            app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        } catch (\Throwable) {
        }
    }
};
