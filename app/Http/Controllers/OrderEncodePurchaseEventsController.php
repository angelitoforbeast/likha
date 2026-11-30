<?php

namespace App\Http\Controllers;

use App\Services\OrderEncode\PurchaseEvents;
use Illuminate\Support\Facades\Auth;

/**
 * /order-encode/purchase-events (spec 327): ang mga Purchase event ng mga order ng chat: naka-on ba, ang mga bilang at ang mga
 * page na may problema. Basa lang. CEO lang, at 404 kapag wala pa ang table, gaya ng /order-encode/telesms.
 */
class OrderEncodePurchaseEventsController extends Controller
{
    public function index()
    {
        $raw = Auth::user()?->employeeProfile?->role ?? Auth::user()?->role ?? '';
        if (preg_replace('/\s+/u', ' ', trim((string) $raw)) !== 'CEO' || !PurchaseEvents::ready()) abort(404);

        return view('order-encode.purchase-events', ['panel' => PurchaseEvents::panel()]);
    }
}
