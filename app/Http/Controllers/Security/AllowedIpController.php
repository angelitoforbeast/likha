<?php

namespace App\Http\Controllers\Security;

use App\Http\Controllers\Controller;
use App\Models\AllowedIp;
use App\Support\Company;
use App\Support\ViewerRows;
use Illuminate\Http\Request;

/**
 * The allowed IPs (the login gate's list). Spec 368e amendment 1: each company has its own list (`host_scope`, NULL = the
 * server's company). A company's CEO and OICs work on their own company's IPs only (another company's IP is 404); the
 * owner sees and edits all of them. Who may add, edit and delete is today's rule (routes/web.php). One company: as before.
 */
class AllowedIpController extends Controller
{
    public function index()
    {
        $role = auth()->user()->employeeProfile?->role;

        if ($role === 'CEO') {
            // CEO sees all (of their company; the owner every company's)
            $ips = self::ofViewer(AllowedIp::with('creator'))->orderBy('id', 'desc')->get();
        } else {
            // Non-CEO (Data Encoder - OIC, Marketing - OIC) see only records they created
            $ips = self::ofViewer(AllowedIp::with('creator'))
                ->where('created_by', auth()->id())
                ->orderBy('id', 'desc')
                ->get();
        }

        return view('security.allowed_ips.index', compact('ips'));
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'ip_address' => ['required', 'ip', 'unique:allowed_ips,ip_address'],
            'label'      => ['nullable', 'string', 'max:100'],
        ]);

        // record who created the IP
        $data['created_by'] = auth()->id();

        // Spec 368e amendment 1: the adder's company (nothing for the server's company: today's insert).
        AllowedIp::create($data + Company::hostColumns());

        return back()->with('success', 'IP added.');
    }

    public function update(Request $request, AllowedIp $allowedIp)
    {
        if (!self::sees($allowedIp)) abort(404); // spec 368e amendment 1
        $data = $request->validate([
            'ip_address' => ['required', 'ip', 'unique:allowed_ips,ip_address,' . $allowedIp->id],
            'label'      => ['nullable', 'string', 'max:100'],
        ]);

        $allowedIp->update($data);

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
        $co = ViewerRows::companyOf(auth()->user());

        return $co === null ? $query : Company::scopeHost($query, 'host_scope', $co);
    }

    private static function sees(AllowedIp $ip): bool
    {
        $co = ViewerRows::companyOf(auth()->user());
        if ($co === null) return true;
        $own = mb_strtolower(trim((string) ($ip->host_scope ?? '')));

        return (Company::valid($own) ? $own : Company::default()) === $co;
    }
}
