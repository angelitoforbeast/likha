<?php

namespace App\Http\Controllers;

use App\Support\Company;
use App\Support\CompanyNoOwner;
use Illuminate\Support\Facades\Auth;

/**
 * Spec 368c D9: the owner's "No company" screen. Lists the Pancake page ids and J&T senders whose rows belong to no
 * company (row count, last seen), so the owner can link them. Owner only (a CEO of the server's own company); everyone
 * else gets 404. Read-only.
 */
class OwnerNoCompanyController extends Controller
{
    public function index()
    {
        if (!CompanyNoOwner::isOwner(Auth::user())) abort(404);

        return view('owner.no-company', [
            'hides' => Company::hidesUnowned(),
            'active' => Company::active(),
            'server' => Company::default(),
            'pancake' => CompanyNoOwner::pancakePageIds(),
            'senders' => CompanyNoOwner::jntSenders(),
            'rowsRead' => CompanyNoOwner::ROWS,
            'limit' => CompanyNoOwner::LIMIT,
        ]);
    }
}
