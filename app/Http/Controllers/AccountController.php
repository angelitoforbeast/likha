<?php

namespace App\Http\Controllers;

use App\Models\AppSetting;
use App\Models\User;
use App\Support\AccountRoles;
use App\Support\Company;
use App\Support\CompanyNoOwner;
use App\Support\CompanyOwners;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

/**
 * New accounts, made inside the app (spec 298): only a CEO (or the Owner, spec 385) or a Marketing - OIC, with the role set
 * at creation.
 *
 * The password is stored only as its one-way hash (bcrypt in `password`; no reversible copy, spec 379), and
 * `users.created_by` keeps who made the account. The role the
 * actor may give is checked here against AccountRoles, whatever the form sent.
 *
 * Spec 368d item 2: the new user gets the creator's company row (`company.user.<id>`) in the same transaction. The platform
 * owner (spec 379, CompanyNoOwner::isPlatformOwner) picks the company when two or more companies are active (default: the owner's).
 * Anyone else's account is their own company's, whatever the form sent. One active company: the server's company gets
 * no row, as today (a user with no row is the server's company; company:tag-own writes them before an activation).
 */
class AccountController extends Controller
{
    /** The old public sign-up's minimum, kept for accounts made here. */
    public const PASSWORD_MIN = 6;

    /** GET /accounts/create */
    public function create()
    {
        $roles = $this->allowedRoles();

        return view('accounts.create', [
            'roles'       => $roles,
            'passwordMin' => self::PASSWORD_MIN,
            'companies'   => $this->companyChoices(),
            'ownCompany'  => Company::current(),
        ]);
    }

    /** POST /accounts */
    public function store(Request $request)
    {
        $roles = $this->allowedRoles();
        $choices = $this->companyChoices();

        $validated = $request->validate([
            'name'     => ['required', 'string', 'max:255'],
            'email'    => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'role'     => ['required', 'string', function (string $attribute, mixed $value, \Closure $fail) use ($roles) {
                if (!is_string($value) || !in_array(AccountRoles::canonical($value), $roles, true)) {
                    $fail('Choose one of the roles in the list.');
                }
            }],
            'password' => ['required', 'string', 'min:' . self::PASSWORD_MIN, 'max:255', 'confirmed'],
        ] + ($choices === [] ? $this->ownCompanyOnly() : ['company' => ['nullable', 'string', function (string $attribute, mixed $value, \Closure $fail) use ($choices) {
            if (!array_key_exists((string) $value, $choices)) $fail('Choose one of the companies in the list.');
        }]]));

        $role = AccountRoles::canonical($validated['role']);
        $creatorId = (int) Auth::id();
        $company = $this->companyOfNewUser($choices, $validated['company'] ?? null);
        // Spec 385: an Owner (the only one offered the role) makes an Owner only in its own company, and only while the
        // company has no active Owner (in practice: never while the Owner making it is active).
        $newCo = $company ?? Company::current();
        if ($role === AccountRoles::OWNER) {
            if (!Company::single() && $newCo !== Company::ofUser(Auth::user())) {
                throw \Illuminate\Validation\ValidationException::withMessages(['role' => CompanyOwners::OTHER_COMPANY_MESSAGE]);
            }
            if (CompanyOwners::taken($newCo)) {
                throw \Illuminate\Validation\ValidationException::withMessages(['role' => CompanyOwners::TAKEN_MESSAGE]);
            }
        }

        // One transaction: an account is never left without its role, password copy, creator or company.
        $user = DB::transaction(function () use ($validated, $role, $creatorId, $company) {
            // User::booted makes the employee profile (name, employee code, Active); the role is set on that profile.
            $user = User::create([
                'name'     => $validated['name'],
                'email'    => $validated['email'],
                'password' => Hash::make($validated['password']),
            ]);
            $user->employeeProfile()->update(['role' => $role]);

            $extra = [];
            if (Schema::hasColumn('users', 'created_by')) {
                $extra['created_by'] = $creatorId;
            }
            if ($extra) {
                DB::table('users')->where('id', $user->id)->update($extra);
            }
            if ($company !== null) {
                AppSetting::set(Company::USER_PREFIX . $user->id, $company);
            }

            return $user;
        });

        $profile = $user->employeeProfile()->first();

        return redirect()->route('accounts.create')->with('created', [
            'name'          => $profile?->name ?? $user->name,
            'email'         => $user->email,
            'role'          => $role,
            'employee_code' => $profile?->employee_code,
        ]);
    }

    /**
     * Spec 368d item 2: the companies the owner may put a new account in (slug => name), when two or more companies are
     * active; [] otherwise (no picker; one company reads nothing more than today).
     *
     * @return array<string, string>
     */
    private function companyChoices(): array
    {
        if (!Company::hidesUnowned() || !CompanyNoOwner::isPlatformOwner(Auth::user())) return [];
        $out = [];
        foreach (Company::active() as $co) $out[$co] = Company::name($co);

        return $out;
    }

    /**
     * Spec 379: anyone but the platform owner makes accounts in their own company only; with two or more companies a
     * post naming another company is refused, not quietly moved. One company: no rule (as before).
     */
    private function ownCompanyOnly(): array
    {
        if (!Company::hidesUnowned()) return [];
        $own = Company::current();

        return ['company' => ['nullable', 'string', function (string $attribute, mixed $value, \Closure $fail) use ($own) {
            if ($value !== null && $value !== '' && $value !== $own) $fail('You can make accounts only in your own company.');
        }]];
    }

    /** The company row to write for a new account, or null for none (the server's company with one active company). */
    private function companyOfNewUser(array $choices, ?string $chosen): ?string
    {
        $co = $chosen !== null && $chosen !== '' && array_key_exists($chosen, $choices) ? $chosen : Company::current();

        return $co !== Company::default() || Company::hidesUnowned() ? $co : null;
    }

    /** The roles the signed-in user may give; 403 when they may not create accounts at all. */
    private function allowedRoles(): array
    {
        $roles = AccountRoles::creatableBy(Auth::user()?->employeeProfile?->role);
        if ($roles === []) {
            abort(403);
        }

        return $roles;
    }
}
