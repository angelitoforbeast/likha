<?php

namespace App\Http\Controllers\Security;

use App\Http\Controllers\Controller;
use App\Models\AllowedIp;
use App\Support\Company;
use App\Support\CompanyNoOwner;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The allowed IPs (the login gate's list). Spec 368e amendment 1: each company has its own list (`host_scope`, NULL = the
 * server's company). A company's CEO and OICs work on their own company's IPs only (another company's IP is 404); the
 * owner sees and edits all of them, and with two or more active companies picks the company of an IP on add and edit
 * (default: the owner's on add, the IP's own on edit; anyone else's company field is ignored, as the account picker of
 * 368d). An IP is listed once per company (UNIQUE(ip_address, host_key), migration 368630), so two companies may share
 * an office IP. Who may add, edit and delete is today's rule (routes/web.php). One company: as before, same SQL.
 */
class AllowedIpController extends Controller
{
    public function index()
    {
        $role = auth()->user()->employeeProfile?->role;

        if (\App\Support\AccountRoles::isCeoOrOwner($role)) {
            // CEO sees all (of their company; the owner every company's)
            $ips = self::ofViewer(AllowedIp::with('creator'))->orderBy('id', 'desc')->get();
        } else {
            // Non-CEO (Data Encoder - OIC, Marketing - OIC) see only records they created
            $ips = self::ofViewer(AllowedIp::with('creator'))
                ->where('created_by', auth()->id())
                ->orderBy('id', 'desc')
                ->get();
        }

        $companies = self::companyChoices();
        $ownCompany = $companies === [] ? null : Company::current();

        return view('security.allowed_ips.index', compact('ips', 'companies', 'ownCompany'));
    }

    public function store(Request $request)
    {
        $choices = self::companyChoices();
        $co = self::chosen($request, $choices, Company::current());
        $data = $request->validate([
            'ip_address' => ['required', 'ip', self::uniqueIp($co)],
            'label'      => ['nullable', 'string', 'max:100'],
        ] + self::companyRule($choices));
        unset($data['company']);

        // record who created the IP
        $data['created_by'] = auth()->id();

        // Spec 368e amendment 1: the IP's company (nothing for the server's company: today's insert).
        AllowedIp::create($data + Company::hostColumns($co));

        return back()->with('success', 'IP added.');
    }

    public function update(Request $request, AllowedIp $allowedIp)
    {
        if (!self::sees($allowedIp)) abort(404); // spec 368e amendment 1
        $choices = self::companyChoices();
        $co = self::chosen($request, $choices, self::companyOfRow($allowedIp));
        $data = $request->validate([
            'ip_address' => ['required', 'ip', self::uniqueIp($co, $allowedIp->id)],
            'label'      => ['nullable', 'string', 'max:100'],
        ] + self::companyRule($choices));
        unset($data['company']);
        if ($choices !== []) $data['host_scope'] = Company::hostValue($co); // the owner's picker (two or more companies)

        $allowedIp->forceFill($data)->save();

        return back()->with('success', 'IP updated.');
    }

    public function destroy(AllowedIp $allowedIp)
    {
        if (!self::sees($allowedIp)) abort(404); // spec 368e amendment 1
        $allowedIp->delete();
        return back()->with('success', 'IP deleted.');
    }

    /** The viewer's company's IPs; one company or the owner: every IP (no clause). */
    private static function ofViewer($query)
    {
        $co = self::companyOfViewer();

        return $co === null ? $query : Company::scopeHost($query, 'host_scope', $co);
    }

    /**
     * The viewer's company, or null for every IP: one company on the server, or the owner. Spec 368l: ViewerRows::companyOf()
     * no longer gives the owner every row ("sariling company lang"); the allowed IPs keep the owner's view of every
     * company's list until the owner decides (listed in the 368l result), so the rule of before is kept here.
     */
    private static function companyOfViewer(): ?string
    {
        $viewer = auth()->user();
        if (Company::single() || CompanyNoOwner::isOwner($viewer)) return null;

        return Company::ofUser($viewer);
    }

    private static function sees(AllowedIp $ip): bool
    {
        $co = self::companyOfViewer();

        return $co === null || self::companyOfRow($ip) === $co;
    }

    private static function companyOfRow(AllowedIp $ip): string
    {
        $own = mb_strtolower(trim((string) ($ip->host_scope ?? '')));

        return Company::valid($own) ? $own : Company::default();
    }

    /**
     * The companies the owner may file an IP under (slug => name), when two or more companies are active; [] otherwise
     * (no picker, nothing more read than today), as AccountController::companyChoices (spec 368d).
     *
     * @return array<string, string>
     */
    private static function companyChoices(): array
    {
        if (!Company::hidesUnowned() || !CompanyNoOwner::isOwner(auth()->user())) return [];
        $out = [];
        foreach (Company::active() as $co) $out[$co] = Company::name($co);

        return $out;
    }

    /** The picked company when the owner's picker offers it, else $default (anyone else's field is ignored). */
    private static function chosen(Request $request, array $choices, string $default): string
    {
        $picked = (string) $request->input('company', '');

        return $choices !== [] && array_key_exists($picked, $choices) ? $picked : $default;
    }

    private static function companyRule(array $choices): array
    {
        return $choices === [] ? [] : ['company' => ['nullable', 'string', function (string $attribute, mixed $value, \Closure $fail) use ($choices) {
            if ($value !== null && $value !== '' && !array_key_exists((string) $value, $choices)) $fail('Choose one of the companies in the list.');
        }]];
    }

    /**
     * An IP once per company: with two or more companies the check reads $co's rows by the (ip_address, host_key) key;
     * with one company it is today's check (`unique:allowed_ips,ip_address[,id]`).
     */
    private static function uniqueIp(string $co, ?int $ignore = null)
    {
        if (Company::single()) return 'unique:allowed_ips,ip_address' . ($ignore !== null ? ',' . $ignore : '');

        return Rule::unique('allowed_ips', 'ip_address')->ignore($ignore)->where(fn ($q) => $q->whereIn('host_key', AllowedIp::hostKeys($co)));
    }
}
