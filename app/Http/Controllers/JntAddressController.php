<?php

namespace App\Http\Controllers;

use App\Services\SiteReads\Pages\Reports\AddressSearch;
use Illuminate\Http\Request;

class JntAddressController extends Controller
{
    public function index()
    {
        return view('macro_output.jnt_address');
    }

    public function search(Request $request)
    {
        // Spec 393: one search with the bot's page read (AddressSearchRead).
        return response()->json(['results' => AddressSearch::search((string) $request->query('q', ''), (int) $request->query('limit', 50))]);
    }
}
