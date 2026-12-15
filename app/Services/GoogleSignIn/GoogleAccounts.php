<?php

namespace App\Services\GoogleSignIn;

use App\Services\SiteIdentity\People;
use App\Support\Company;
use Illuminate\Support\Facades\DB;

/**
 * Spec 391: which account a verified Google account signs in as on this host. Never creates an account.
 *
 * 1. The account linked to this Google subject. It must be of one of the host's companies; else refused (never on to 2).
 * 2. No account has the subject: the one account of the host's companies with no subject whose pending Gmail is this
 *    Gmail, or, when it has no pending Gmail, whose email is this Gmail (any case). It is linked now (logged). Zero or
 *    more than one: refused. A manager's pending Gmail replaces the email rule for that account.
 * Then, as /login after the password: the person must be active and their company active on this server.
 */
final class GoogleAccounts
{
    /**
     * @param  array{subject: string, email: string}  $google
     * @param  list<string>  $hostCompanies
     * @throws GmailRefused
     */
    public static function forSignIn(array $google, array $hostCompanies): int
    {
        $linked = DB::table('users')->where('google_subject', $google['subject'])->value('id');
        if ($linked !== null) {
            $id = (int) $linked;
            if (!in_array(Company::ofUser($id), $hostCompanies, true)) throw new GmailRefused(GmailRefused::NOT_LINKED, 'other_company');
            self::admit($id);

            return $id;
        }

        $id = self::byGmail($google['email'], $hostCompanies);
        if ($id === null) throw new GmailRefused(GmailRefused::NOT_LINKED, 'not_linked');
        self::admit($id);
        GmailLinks::link($id, $google['subject'], $google['email'], null, 'first_sign_in');

        return $id;
    }

    /** The one unlinked account of the host's companies this Gmail is for, or null. */
    private static function byGmail(string $gmail, array $hostCompanies): ?int
    {
        $ready = GmailLinks::ready();
        $rows = DB::table('users')->whereNull('google_subject')
            ->where(function ($q) use ($gmail, $ready) {
                if ($ready) {
                    $q->where('google_pending_email', $gmail)
                        ->orWhere(fn ($e) => $e->whereNull('google_pending_email')->whereRaw('LOWER(email) = ?', [$gmail]));
                } else {
                    $q->whereRaw('LOWER(email) = ?', [$gmail]);
                }
            })
            ->orderBy('id')->limit(5)->pluck('id')->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => in_array(Company::ofUser($id), $hostCompanies, true))->values()->all();

        return count($rows) === 1 ? $rows[0] : null;
    }

    /** Active person, company active on this server. @throws GmailRefused */
    private static function admit(int $id): void
    {
        $status = DB::table('employee_profiles')->where('user_id', $id)->orderBy('id')->value('status');
        if (People::inactive($status)) throw new GmailRefused(GmailRefused::DEACTIVATED, 'deactivated');
        if (config('company.rows') && !Company::canSignIn($id)) throw new GmailRefused(Company::INACTIVE_SIGN_IN, 'company_inactive');
    }
}
