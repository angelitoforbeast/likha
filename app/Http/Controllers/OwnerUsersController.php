<?php

namespace App\Http\Controllers;

use App\Support\Company;
use App\Support\CompanyNoOwner;
use App\Support\PasswordCopy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

/**
 * CEO-only oversight view ng employee credentials.
 *
 * View at /owner/users:
 *   - Lists every user with: name (from employee_profiles), role, email,
 *     password (decrypted from `password_plain` if set; "—" if it cannot be
 *     decrypted), date created.
 *   - Read-only listing — walang Create/Delete actions.
 *   - Inline "Edit Password" action lang ang sole mutation: CEO can set a
 *     new password, na sini-store sa BOTH `password` (bcrypt hash) at
 *     `password_plain` (encrypted with the app key, spec 369, para makita ulit later).
 *
 * Security: route guarded by CEO role check. Plaintext exposure is intentional
 * per CEO request. Walang password_plain sa response kung non-CEO accesses
 * (defense in depth: kahit may bug sa frontend gate, server response strips it).
 *
 * Spec 368d item 1 (D12): the owner (a CEO of the server's own company, CompanyNoOwner::isOwner) sees and resets every
 * user; a CEO of another company sees and resets only their own company's users (404 for any other user). With one
 * company every CEO is the owner: the SQL is today's.
 * Spec 368l (iii), "sariling company lang": the list shows only the signed-in CEO's own company's users, the owner too;
 * the reset is not changed.
 */
class OwnerUsersController extends Controller
{
    private function checkAccess(): void
    {
        $raw  = Auth::user()?->employeeProfile?->role ?? '';
        $norm = preg_replace('/\s+/u', ' ', trim((string) $raw));
        if (!preg_match('/^ceo$/iu', $norm)) abort(404);
    }

    /**
     * Spec 368d item 1: the password reset: null for the owner (resets any user), else the signed-in CEO's company (only
     * its users). With one company nothing is read: every CEO is the owner. Spec 368l (iii): the list no longer uses it
     * (ViewerRows); the reset is not changed.
     */
    private function ownCompany(): ?string
    {
        if (Company::single()) return null;
        $user = Auth::user();

        return CompanyNoOwner::isOwner($user) ? null : Company::ofUser($user);
    }

    /** GET /owner/users — table view */
    public function index(Request $request)
    {
        $this->checkAccess();

        $hasPlain = Schema::hasColumn('users', 'password_plain');
        $hasCreator = Schema::hasColumn('users', 'created_by');

        $query = DB::table('users as u')
            ->leftJoin('employee_profiles as ep', 'ep.user_id', '=', 'u.id')
            ->select([
                'u.id',
                'u.email',
                'u.created_at',
                $hasPlain ? 'u.password_plain' : DB::raw('NULL as password_plain'),
                'ep.name as employee_name',
                'ep.role',
                'ep.employment_type',
                'ep.status as employment_status',
            ]);

        // Sino ang gumawa ng account sa /accounts/create (spec 298): pangalan sa employee_profiles, email kung wala.
        // Subquery ang pangalan (hindi join) para hindi dumoble ang row kahit may dalawang profile ang gumawa.
        if ($hasCreator) {
            $query->leftJoin('users as cu', 'cu.id', '=', 'u.created_by')
                ->addSelect('cu.email as created_by_email')
                ->selectSub(
                    DB::table('employee_profiles')->select('name')->whereColumn('user_id', 'u.created_by')->limit(1),
                    'created_by_name'
                );
        } else {
            $query->addSelect(DB::raw('NULL as created_by_email'), DB::raw('NULL as created_by_name'));
        }

        // Spec 368d item 1, 368l (iii) "sariling company lang": every CEO, the owner too, lists only their own company's
        // users, scoped as ViewerRows scopes (the server's company: every user without another company's row). One
        // company: no clause.
        \App\Support\ViewerRows::scope($query, ['u.id'], Auth::user());

        $rows = $query
            ->orderBy('ep.role')
            ->orderBy('ep.name')
            ->orderBy('u.email')
            ->get();

        // Spec 369: the stored copy is encrypted. The page gets the readable value; one that cannot be decrypted
        // (another server's key, a damaged value) is shown as "—" and never breaks the page.
        foreach ($rows as $row) {
            $stored = $row->password_plain;
            $row->password_plain = PasswordCopy::open($stored);
            $row->password_unreadable = $stored !== null && $stored !== '' && $row->password_plain === null;
        }

        // Spec 368l (iii): every row is the viewer's company, so the company column is not shown.
        return view('owner.users', [
            'users' => $rows,
            'showCompany' => false,
        ]);
    }

    /** POST /owner/users/{id}/password — set new password */
    public function updatePassword(Request $request, int $id)
    {
        $this->checkAccess();

        $validated = $request->validate([
            'password' => 'required|string|min:4|max:255',
        ]);

        $newPlain = (string) $validated['password'];

        $exists = DB::table('users')->where('id', $id)->exists();
        if (!$exists) abort(404, 'User not found.');
        // Spec 368d item 1: another company's user is not found for a CEO who is not the owner.
        $co = $this->ownCompany();
        if ($co !== null && Company::ofUser($id) !== $co) abort(404, 'User not found.');

        $updates = ['password' => Hash::make($newPlain)];
        if (Schema::hasColumn('users', 'password_plain')) {
            $updates['password_plain'] = PasswordCopy::seal($newPlain);
        }
        // Bagong remember token sa parehong update, para patay na ang
        // lahat ng remember cookie na inilabas bago ang palit ng password (60 chars, gaya ng framework).
        $updates['remember_token'] = \Illuminate\Support\Str::random(60);
        $updates['updated_at'] = now();

        // Tapos na rin ang mga session na bukas na ng user na ito sa ibang browser.
        // Naiiwan ang session ng gumagawa ng request: kapag ibang user ang pinalitan, hindi naman kanya ang
        // mga row na iyon; kapag sarili niyang password, ito lang ang natitira sa kanya.
        // Iisang transaction: kapag pumalya ang pagbura ng sessions, hindi rin napapalitan ang password.
        $keepSessionId = $request->session()->getId();
        DB::transaction(function () use ($id, $updates, $keepSessionId) {
            DB::table('users')->where('id', $id)->update($updates);

            \App\Listeners\RefuseRememberedLoginUnlessCeo::endSessionsOf($id, $keepSessionId);
        });

        return response()->json([
            'ok'       => true,
            'id'       => $id,
            'password' => $newPlain, // echo back so UI updates the cell
        ]);
    }
}
