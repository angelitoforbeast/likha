<?php

namespace App\Http\Controllers\Security;

use App\Http\Controllers\Controller;
use App\Models\AllowedIp;
use App\Support\ViewerRows;
use Illuminate\Http\Request;

class AllowedIpController extends Controller
{
    public function index()
    {
        // Spec 368e E2.4: the allowed IPs are the server's login gate: with two or more active companies only the owner may
        // list, add, edit or delete them (404 for anyone else). One active company: as before.
        ViewerRows::ownerOnlyWhenShared(auth()->user());

        $role = auth()->user()->employeeProfile?->role;

        if ($role === 'CEO') {
            // CEO sees all
            $ips = AllowedIp::with('creator')->orderBy('id', 'desc')->get();
        } else {
            // Non-CEO (Data Encoder - OIC, Marketing - OIC) see only records they created
            $ips = AllowedIp::with('creator')
                ->where('created_by', auth()->id())
                ->orderBy('id', 'desc')
                ->get();
        }

        return view('security.allowed_ips.index', compact('ips'));
    }

    public function store(Request $request)
    {
        ViewerRows::ownerOnlyWhenShared(auth()->user()); // spec 368e E2.4
        $data = $request->validate([
            'ip_address' => ['required', 'ip', 'unique:allowed_ips,ip_address'],
            'label'      => ['nullable', 'string', 'max:100'],
        ]);

        // record who created the IP
        $data['created_by'] = auth()->id();

        AllowedIp::create($data);

        return back()->with('success', 'IP added.');
    }

    public function update(Request $request, AllowedIp $allowedIp)
    {
        ViewerRows::ownerOnlyWhenShared(auth()->user()); // spec 368e E2.4
        $data = $request->validate([
            'ip_address' => ['required', 'ip', 'unique:allowed_ips,ip_address,' . $allowedIp->id],
            'label'      => ['nullable', 'string', 'max:100'],
        ]);

        $allowedIp->update($data);

        return back()->with('success', 'IP updated.');
    }

    public function destroy(AllowedIp $allowedIp)
    {
        ViewerRows::ownerOnlyWhenShared(auth()->user()); // spec 368e E2.4
        $allowedIp->delete();
        return back()->with('success', 'IP deleted.');
    }
}
