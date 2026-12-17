<?php

namespace App\Services\SiteIdentity;

use App\Listeners\RefuseRememberedLoginUnlessCeo;
use App\Models\AppSetting;
use App\Models\User;
use App\Support\AccountRoles;
use App\Support\Company;
use App\Support\CompanyOwners;
use App\Support\OrgChart\ChartLog;
use App\Support\OrgChart\RoleAssigner;
use App\Support\UserCompanies;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Spec 379: the people of one company, read and changed for the identity API. Every lookup of a person is scoped to the
 * actor's company with UserCompanies::scope, so a person of another company is "not found" (404) for everyone, the
 * server's owner too. Every change re-checks the actor's role on the site:
 * - create: the roles AccountRoles::creatableBy gives the actor;
 * - change, reset, deactivate: AccountRoles::mayActOn (only a CEO or the Owner acts on a CEO; only the Owner on the
 *   Owner);
 * - the company keeps at least one active CEO or Owner (last_ceo);
 * - spec 385: at most one active Owner per company (owner_taken), and only an Owner gives the role (owner_protected).
 * A password is written as /owner/users writes it (the one-way hash only, a new remember token, the user's sessions ended)
 * and never returned.
 */
final class People
{
    public const PASSWORD_MIN = 6;
    public const PASSWORD_MAX = 255;
    public const PER_PAGE = 100;
    public const INACTIVE = 'Inactive';
    public const ACTIVE = 'Active';
    private const KEY = '/^[A-Za-z0-9_-]{8,64}$/D';
    private const SUBJECT = '/^[A-Za-z0-9._-]{1,255}$/D';
    private const MEMO_SECONDS = 86400;

    public static function inactive(?string $status): bool
    {
        return mb_strtolower(trim((string) $status)) === 'inactive';
    }

    /**
     * The users and their first employee profile, by id (a bounded list of ids).
     *
     * @param  list<int>  $ids
     * @return array<int, array{user: object, profile: ?object}>
     */
    public static function rowsOf(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if ($ids === []) return [];
        $cols = ['id', 'name', 'email', 'updated_at'];
        if (Schema::hasColumn('users', 'google_subject')) $cols[] = 'google_subject';
        $users = DB::table('users')->whereIn('id', $ids)->get($cols);
        $profiles = [];
        foreach (DB::table('employee_profiles')->whereIn('user_id', $ids)->orderBy('id')->get(['user_id', 'name', 'role', 'status', 'updated_at']) as $p) {
            $profiles[(int) $p->user_id] ??= $p;
        }
        $out = [];
        foreach ($users as $u) $out[(int) $u->id] = ['user' => $u, 'profile' => $profiles[(int) $u->id] ?? null];

        return $out;
    }

    /** A person of company $co, or null (another company's, or none). */
    public static function find(string $co, mixed $id): ?array
    {
        $id = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) return null;
        $found = UserCompanies::scope(DB::table('users'), 'users.id', $co)->where('users.id', $id)->value('users.id');

        return $found === null ? null : (self::rowsOf([(int) $found])[(int) $found] ?? null);
    }

    public static function shape(array $row): array
    {
        return UserShape::of($row['user'], $row['profile']);
    }

    /** GET users/{id}: a person of the actor's company. */
    public static function show(Actor $actor, mixed $id): array
    {
        return self::shape(self::find($actor->company, $id) ?? throw new IdentityError('not_found'));
    }

    /** GET users: the actor's company, by id, PER_PAGE a page. @return array{users: list<array>, next_page: ?int} */
    public static function page(Actor $actor, mixed $page): array
    {
        $page = filter_var($page ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100000]]);
        if ($page === false) throw IdentityError::invalid('page must be a whole number from 1.');
        $ids = UserCompanies::scope(DB::table('users'), 'users.id', $actor->company)->orderBy('users.id')
            ->offset(($page - 1) * self::PER_PAGE)->limit(self::PER_PAGE + 1)->pluck('users.id')->map(fn ($id) => (int) $id)->all();
        $more = count($ids) > self::PER_PAGE;
        $ids = array_slice($ids, 0, self::PER_PAGE);
        $rows = self::rowsOf($ids);

        return ['users' => array_values(array_map(fn (int $id) => self::shape($rows[$id]), array_filter($ids, fn ($id) => isset($rows[$id])))),
            'next_page' => $more ? $page + 1 : null];
    }

    /** POST users. */
    public static function create(Actor $actor, array $body): array
    {
        $creatable = AccountRoles::creatableBy($actor->role);
        if ($creatable === []) throw new IdentityError('forbidden');
        $key = $body['idempotency_key'] ?? null;
        if (!is_string($key) || !preg_match(self::KEY, $key)) throw IdentityError::invalid('Send an idempotency_key of 8 to 64 letters, digits, - or _.');
        $name = self::name($body['name'] ?? null);
        $email = self::email($body['email'] ?? null);
        $password = self::passwordOf($body['password'] ?? null);
        $role = self::role($body['role'] ?? null);
        $deny = AccountRoles::giveRefusal($actor->role, $role);
        if ($deny !== null) throw new IdentityError($deny);
        if ($role === AccountRoles::OWNER && CompanyOwners::taken($actor->company)) throw new IdentityError(CompanyOwners::TAKEN);

        $memoKey = 'site-identity:create:v1:' . sha1($actor->company . ':' . $actor->id . ':' . $key);
        $emailKey = sha1(mb_strtolower($email));

        return Cache::lock($memoKey . ':lock', 15)->block(5, function () use ($actor, $memoKey, $emailKey, $name, $email, $password, $role) {
            $memo = Cache::get($memoKey);
            if (is_array($memo)) {
                if (($memo['email'] ?? null) !== $emailKey) throw new IdentityError('idempotency_conflict');
                $row = self::find($actor->company, $memo['id'] ?? 0);
                if ($row !== null) return self::shape($row);
            }
            if (self::emailTaken($email)) throw new IdentityError('email_taken');

            $co = $actor->company;
            $id = DB::transaction(function () use ($actor, $co, $name, $email, $password, $role) {
                // Spec 385 B.3: read again inside the write, so a second Owner is refused even after the check above.
                if ($role === AccountRoles::OWNER && CompanyOwners::taken($co, lock: true)) throw new IdentityError(CompanyOwners::TAKEN);
                // As AccountController: User::booted makes the profile (Active); the role is set on it.
                $user = User::create(['name' => $name, 'email' => $email, 'password' => Hash::make($password)]);
                DB::table('employee_profiles')->where('user_id', $user->id)->update(['role' => $role, 'name' => $name, 'updated_at' => now()]);
                $extra = [];
                if (Schema::hasColumn('users', 'created_by')) $extra['created_by'] = $actor->id;
                if ($extra) DB::table('users')->where('id', $user->id)->update($extra);
                // The company is always the actor's (spec 368d item 2: no row for the server's company while it is alone).
                if ($co !== Company::default() || Company::hidesUnowned()) AppSetting::set(Company::USER_PREFIX . $user->id, $co);

                return (int) $user->id;
            });
            Company::flush();
            Cache::put($memoKey, ['id' => $id, 'email' => $emailKey], self::MEMO_SECONDS);

            return self::shape(self::find($co, $id) ?? throw new IdentityError('unavailable'));
        });
    }

    /**
     * Spec 419 amendment 3: the Owner, the CEO and a live Admin change roles by the rules of before (creatableBy, mayActOn,
     * one Owner, the last CEO); anyone else only as a branch editor (RoleAssigner: people below their box, roles of their
     * department ranked below their own).
     */
    public static function managesRoles(Actor $actor): bool
    {
        return AccountRoles::isCeoOrOwner($actor->role) || (AccountRoles::canonical($actor->role) === AccountRoles::ADMIN && AccountRoles::adminLive());
    }

    /**
     * Spec 419 amendment 3 GET roles/assignable: {roles: the role names the actor may give, people: the site user ids the
     * actor may change (null = everyone of the company), departments: [{role, department, rank}]}. Owner, CEO, Admin: the
     * roles they may give as before. A branch editor: RoleAssigner. Anyone else 403 `forbidden`.
     */
    public static function assignable(Actor $actor): array
    {
        $departments = RoleAssigner::departments();
        if (self::managesRoles($actor)) {
            $creatable = AccountRoles::creatableBy($actor->role);

            return ['roles' => array_values(array_filter(AccountRoles::CONTRACT_ORDER, fn ($r) => in_array($r, $creatable, true))),
                'people' => null, 'departments' => $departments];
        }
        $assigner = RoleAssigner::of($actor->id, $actor->role, $actor->company);
        if (!$assigner->isBranchEditor()) throw new IdentityError('forbidden');
        $ids = $assigner->branchPeople();
        $rows = self::rowsOf($ids);
        $people = array_values(array_filter($ids, fn (int $id) => isset($rows[$id]) && self::find($actor->company, $id) !== null
            && $assigner->mayChangeFrom($rows[$id]['profile']?->role)));
        $roles = array_values(array_filter(array_map(fn ($r) => AccountRoles::canonical($r), $assigner->giveable())));

        return ['roles' => $roles, 'people' => $people, 'departments' => $departments];
    }

    /**
     * Spec 419 amendment 3 POST users/roles {changes: [{user_id, role}]}: several role changes, all or nothing, each with
     * the checks of PATCH users/{id} (each against the changes before it). Answer {users: [user shapes]}; a refusal of any
     * row saves none: 422 `roles_refused` with `refusals: [{index, user_id, error, message}]`.
     */
    public static function changeRoles(Actor $actor, array $body): array
    {
        $changes = $body['changes'] ?? null;
        if (!is_array($changes) || $changes === [] || !array_is_list($changes)) throw IdentityError::invalid('Send changes: a list of {user_id, role}.');
        if (count($changes) > 200) throw IdentityError::invalid('Send at most 200 changes at a time.');
        $seen = [];
        foreach ($changes as $c) {
            $uid = is_array($c) ? filter_var($c['user_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;
            if ($uid === false || !array_key_exists('role', $c)) throw IdentityError::invalid('Each change needs user_id and role.');
            if (isset($seen[$uid])) throw IdentityError::invalid('Each person can be changed once per save.');
            $seen[$uid] = true;
        }

        $refusals = [];
        $users = [];
        DB::beginTransaction();
        try {
            foreach ($changes as $i => $c) {
                try {
                    $users[] = DB::transaction(fn () => self::update($actor, $c['user_id'], ['role' => $c['role']]));
                } catch (IdentityError $e) {
                    $refusals[] = ['index' => $i, 'user_id' => (int) $c['user_id'], 'error' => $e->errorCode, 'message' => $e->getMessage()];
                }
            }
            if ($refusals !== []) {
                DB::rollBack();
                throw new IdentityError('roles_refused', null, ['refusals' => $refusals]);
            }
            DB::commit();
        } catch (IdentityError $e) {
            if (DB::transactionLevel() > 0 && $e->errorCode !== 'roles_refused') DB::rollBack();
            throw $e;
        } catch (\Throwable $e) {
            if (DB::transactionLevel() > 0) DB::rollBack();
            throw $e;
        }

        return ['users' => $users];
    }

    /** PATCH users/{id}: any of name, email, role. */
    public static function update(Actor $actor, mixed $id, array $body): array
    {
        // Spec 419 amendment 3: a role change by anyone but the Owner, the CEO and an Admin follows the branch rule. A
        // branch editor's role-only change reaches people below their box; name and email stay with target().
        $assigner = array_key_exists('role', $body) && !self::managesRoles($actor) ? RoleAssigner::of($actor->id, $actor->role, $actor->company) : null;
        $roleOnly = $assigner !== null && $assigner->isBranchEditor() && !array_key_exists('name', $body) && !array_key_exists('email', $body);
        $row = $roleOnly ? (self::find($actor->company, $id) ?? throw new IdentityError('not_found')) : self::target($actor, $id);
        $uid = (int) $row['user']->id;
        if (!array_key_exists('name', $body) && !array_key_exists('email', $body) && !array_key_exists('role', $body)) {
            throw IdentityError::invalid('Send name, email or role.');
        }
        $current = AccountRoles::canonical($row['profile']?->role);
        $users = [];
        $profile = [];
        if (array_key_exists('name', $body)) $users['name'] = $profile['name'] = self::name($body['name']);
        if (array_key_exists('email', $body)) {
            $users['email'] = self::email($body['email']);
            if (self::emailTaken($users['email'], $uid)) throw new IdentityError('email_taken');
        }
        if (array_key_exists('role', $body)) {
            $role = self::role($body['role']);
            if ($role !== $current && $assigner !== null) {
                $why = $assigner->refusal($uid, $row['profile']?->role, $role);
                if ($why !== null) throw new IdentityError('forbidden', $why);
            } elseif ($role !== $current) {
                $refusal = AccountRoles::giveRefusal($actor->role, $role);
                if ($refusal !== null) throw new IdentityError($refusal);
                if ($role === AccountRoles::OWNER && CompanyOwners::taken($actor->company, $uid)) throw new IdentityError(CompanyOwners::TAKEN);
                // The new role must be one the actor may act on too: a Marketing - OIC moves people only among Marketing,
                // Data Encoder - OIC and Data Encoder, never up to a peer OIC.
                $deny = AccountRoles::mayActOn($actor->role, $role);
                if ($deny !== null) throw new IdentityError($deny);
            }
            $profile['role'] = $role;
        }
        DB::transaction(function () use ($actor, $uid, $users, $profile, $assigner) {
            $before = null;
            // A role change re-reads the target under the lock: it removes a CEO (or the Owner) when the target is one now
            // and the new role is neither.
            if (isset($profile['role'])) {
                if ($assigner !== null) {
                    // Spec 419 amendment 3: the branch rule again on the role as it is now.
                    self::lockUsersQuery([$uid])->get();
                    $before = DB::table('employee_profiles')->where('user_id', $uid)->orderBy('id')->lockForUpdate()->value('role');
                    if (AccountRoles::canonical($before) !== $profile['role']) {
                        $why = $assigner->refusal($uid, $before, $profile['role']);
                        if ($why !== null) throw new IdentityError('forbidden', $why);
                    }
                } else {
                    self::checkLocked($actor, $uid, fn () => !AccountRoles::isCeoOrOwner($profile['role']));
                    if ($profile['role'] === AccountRoles::OWNER && CompanyOwners::taken($actor->company, $uid, lock: true)) throw new IdentityError(CompanyOwners::TAKEN);
                    $before = DB::table('employee_profiles')->where('user_id', $uid)->orderBy('id')->value('role');
                }
            }
            DB::table('users')->where('id', $uid)->update($users + ['updated_at' => now()]);
            if ($profile) DB::table('employee_profiles')->where('user_id', $uid)->update($profile + ['updated_at' => now()]);
            // Spec 419 amendment 3: one history row per role change.
            if (isset($profile['role'])) {
                ChartLog::actAs($actor->id);
                RoleAssigner::log($actor->company, $uid, $before, $profile['role']);
            }
        });

        return self::shape(self::find($actor->company, $uid));
    }

    /** POST users/{id}/password. */
    public static function password(Actor $actor, mixed $id, array $body): void
    {
        $row = self::target($actor, $id);
        $plain = self::passwordOf($body['password'] ?? null);
        self::setPassword((int) $row['user']->id, $plain);
    }

    /** The /owner/users reset and the API reset write the same way: hash, no copy, new remember token, sessions ended. */
    public static function setPassword(int $userId, string $plain, ?string $keepSessionId = null): void
    {
        $updates = ['password' => Hash::make($plain), 'remember_token' => Str::random(60), 'updated_at' => now()];
        // No reversible copy of a password is kept: a reset also clears an old one (the column goes in a later release).
        if (Schema::hasColumn('users', 'password_plain')) $updates['password_plain'] = null;
        DB::transaction(function () use ($userId, $updates, $keepSessionId) {
            DB::table('users')->where('id', $userId)->update($updates);
            RefuseRememberedLoginUnlessCeo::endSessionsOf($userId, $keepSessionId);
        });
    }

    /** POST users/{id}/deactivate and …/reactivate. */
    public static function setActive(Actor $actor, mixed $id, bool $on): array
    {
        $row = self::target($actor, $id);
        $uid = (int) $row['user']->id;
        $isInactive = self::inactive($row['profile']?->status);
        if ($on === !$isInactive) return self::shape($row);
        // Spec 385 B.3: an Owner comes back only when the company has no other active Owner.
        $isOwner = AccountRoles::isOwner($row['profile']?->role);
        if ($on && $isOwner && CompanyOwners::taken($actor->company, $uid)) throw new IdentityError(CompanyOwners::TAKEN);
        DB::transaction(function () use ($actor, $uid, $on, $isOwner) {
            if ($on && $isOwner && CompanyOwners::taken($actor->company, $uid, lock: true)) throw new IdentityError(CompanyOwners::TAKEN);
            // A deactivation re-reads the target under the lock: it removes a CEO when the target is an active one now.
            if (!$on) self::checkLocked($actor, $uid, fn () => true);
            DB::table('employee_profiles')->where('user_id', $uid)->update(['status' => $on ? self::ACTIVE : self::INACTIVE, 'updated_at' => now()]);
            $users = ['updated_at' => now()];
            if (!$on) $users['remember_token'] = null; // no remembered sign-in comes back after a deactivation
            DB::table('users')->where('id', $uid)->update($users);
            if (!$on) RefuseRememberedLoginUnlessCeo::endSessionsOf($uid);
        });

        return self::shape(self::find($actor->company, $uid));
    }

    /** POST users/{id}/google: the person links their own Gmail (E.1). */
    public static function linkGoogle(Actor $actor, mixed $id, array $body): array
    {
        $row = self::find($actor->company, $id) ?? throw new IdentityError('not_found');
        $uid = (int) $row['user']->id;
        if ($actor->id !== $uid) throw new IdentityError('forbidden');
        $subject = $body['google_subject'] ?? null;
        if (!is_string($subject) || !preg_match(self::SUBJECT, $subject)) throw IdentityError::invalid('Send the google_subject of the Google account.');
        if (array_key_exists('google_email', $body) && $body['google_email'] !== null) self::email($body['google_email']);
        if (DB::table('users')->where('google_subject', $subject)->where('id', '<>', $uid)->exists()) throw new IdentityError('google_taken');
        // Spec 391: the sent Gmail is kept (for showing, masked), a pending Gmail is cleared, and the change is logged.
        try {
            \App\Services\GoogleSignIn\GmailLinks::link($uid, $subject, $body['google_email'] ?? null, $actor->id, 'api_link');
        } catch (\App\Services\GoogleSignIn\GmailRefused) {
            throw new IdentityError('google_taken'); // the unique index: another link won the race
        }

        return self::shape(self::find($actor->company, $uid));
    }

    /** DELETE users/{id}/google: by the person, or their company's CEO or Admin (an Admin never a CEO's). */
    public static function unlinkGoogle(Actor $actor, mixed $id): array
    {
        $row = self::find($actor->company, $id) ?? throw new IdentityError('not_found');
        $uid = (int) $row['user']->id;
        if ($actor->id !== $uid) {
            if (!AccountRoles::managesChart($actor->role)) throw new IdentityError('forbidden');
            $deny = AccountRoles::mayActOn($actor->role, $row['profile']?->role);
            if ($deny !== null) throw new IdentityError($deny);
        }
        \App\Services\GoogleSignIn\GmailLinks::unlink($uid, $actor->id, 'api_unlink'); // spec 391: logged; a pending Gmail stays

        return self::shape(self::find($actor->company, $uid));
    }

    /** The user linked to a Google subject, or null. */
    public static function ofGoogle(string $subject): ?object
    {
        return DB::table('users')->where('google_subject', $subject)->first(['id', 'password']);
    }

    // ---- checks ----

    /** A person the actor may change: of the actor's company (else 404), and allowed by mayActOn (else 403). */
    private static function target(Actor $actor, mixed $id): array
    {
        if (!AccountRoles::isCeoOrOwner($actor->role) && !in_array(AccountRoles::canonical($actor->role), [AccountRoles::ADMIN, AccountRoles::MARKETING_OIC], true)) {
            throw new IdentityError('forbidden');
        }
        $row = self::find($actor->company, $id) ?? throw new IdentityError('not_found');
        $deny = AccountRoles::mayActOn($actor->role, $row['profile']?->role);
        if ($deny !== null) throw new IdentityError($deny);

        return $row;
    }

    /**
     * The ids of $co's active CEOs and its Owner (spec 385: the Owner counts as a CEO for last_ceo), read without a lock:
     * lockCeos() then locks those rows by primary key.
     */
    public static function activeCeoIdsQuery(string $co): \Illuminate\Database\Query\Builder
    {
        return UserCompanies::scope(DB::table('users')->join('employee_profiles as ep', 'ep.user_id', '=', 'users.id'), 'users.id', $co)
            ->whereRaw('LOWER(TRIM(ep.role)) IN (?, ?)', array_map('mb_strtolower', AccountRoles::TOP))
            ->where(fn ($w) => $w->whereNull('ep.status')->orWhereRaw("LOWER(TRIM(ep.status)) <> 'inactive'"))
            ->select('users.id');
    }

    /** The users rows of $ids locked by primary key, in id order: record locks only, no range or gap lock. */
    public static function lockUsersQuery(array $ids): \Illuminate\Database\Query\Builder
    {
        return DB::table('users')->whereIn('id', $ids)->orderBy('id')->select('id')->lockForUpdate();
    }

    /**
     * Inside the write's transaction: locks the target's users row and every active CEO's of $co, then reads their
     * profiles again with a locking read, which sees what is committed now. Two writes that each touch a CEO lock the
     * same rows and wait for each other, so the company never ends with no active CEO.
     *
     * @return array{0: ?object, 1: array<int, int>} the target's profile (role, status) and the ids of the active CEOs
     */
    private static function lockCeos(string $co, int $uid): array
    {
        $ids = array_map('intval', self::activeCeoIdsQuery($co)->pluck('users.id')->all());
        $ids[] = $uid;
        $ids = array_values(array_unique($ids));
        sort($ids);
        self::lockUsersQuery($ids)->get();
        $target = null;
        $ceos = [];
        foreach (DB::table('employee_profiles')->whereIn('user_id', $ids)->lockForUpdate()->get(['user_id', 'role', 'status']) as $p) {
            if ((int) $p->user_id === $uid) $target = $p;
            if (AccountRoles::isCeoOrOwner($p->role) && !self::inactive($p->status)) $ceos[] = (int) $p->user_id;
        }

        return [$target, array_values(array_unique($ceos))];
    }

    /**
     * Under lockCeos(): refuses when the target, as it is now, is beyond the actor (an Admin on someone just made CEO),
     * or when $removesCeo(target now) is true and no other active CEO is left.
     */
    private static function checkLocked(Actor $actor, int $uid, callable $removesCeo): void
    {
        [$target, $ceos] = self::lockCeos($actor->company, $uid);
        $deny = AccountRoles::mayActOn($actor->role, $target?->role);
        if ($deny !== null) throw new IdentityError($deny);
        $isCeo = AccountRoles::isCeoOrOwner($target?->role) && !self::inactive($target?->status);
        if ($isCeo && $removesCeo() && array_values(array_diff($ceos, [$uid])) === []) throw new IdentityError('last_ceo');
    }

    /** Any account, of any company, with this email in any case. */
    public static function emailTaken(string $email, int $exceptId = 0): bool
    {
        return DB::table('users')->whereRaw('LOWER(email) = ?', [mb_strtolower($email)])->where('id', '<>', $exceptId)->exists();
    }

    private static function name(mixed $v): string
    {
        $v = is_string($v) ? trim($v) : '';
        if ($v === '' || mb_strlen($v) > 255 || !mb_check_encoding($v, 'UTF-8') || preg_match('/[\x{0000}-\x{001F}\x{007F}-\x{009F}]/u', $v)) {
            throw IdentityError::invalid('Write a name of 1 to 255 characters, with no line breaks.');
        }

        return $v;
    }

    private static function email(mixed $v): string
    {
        $v = is_string($v) ? trim($v) : '';
        if ($v === '' || strlen($v) > 255 || Validator::make(['e' => $v], ['e' => 'email:rfc'])->fails()) {
            throw IdentityError::invalid('Write a valid email address.');
        }

        return $v;
    }

    private static function passwordOf(mixed $v): string
    {
        if (!is_string($v) || mb_strlen($v) < self::PASSWORD_MIN || mb_strlen($v) > self::PASSWORD_MAX) {
            throw IdentityError::invalid('Write a password of ' . self::PASSWORD_MIN . ' to ' . self::PASSWORD_MAX . ' characters.');
        }

        return $v;
    }

    private static function role(mixed $v): string
    {
        $role = is_string($v) ? AccountRoles::canonical($v) : null;
        if ($role === null) throw IdentityError::invalid('Choose one of the roles in the list.');

        return $role;
    }
}
