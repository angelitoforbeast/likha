<?php

namespace App\Http\Controllers;

use App\Jobs\CreateJntOrder;
use App\Models\JntShipment;
use App\Services\Jnt\JntClient;
use App\Support\Company;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class JntShipmentController extends Controller
{
    public function index(Request $req)
    {
        $q = JntShipment::query()->orderByDesc('id');
        // Spec 368b: the shipments of the user's company's pages (through their order). One company: no clause.
        if (!Company::single()) {
            $q->whereIn('macro_output_id', fn ($s) => Company::scope($s->from('macro_output')->select('id'), 'PAGE'));
        }

        if ($req->filled('status')) $q->where('status', $req->status);
        if ($req->filled('mailno')) $q->where('mailno', $req->mailno);
        if ($req->filled('macro_output_id')) $q->where('macro_output_id', $req->macro_output_id);

        $shipments = $q->paginate(50)->withQueryString();

        return view('jnt/shipments/index', compact('shipments'));
    }

    // Create for 1 macro_output row
    public function createOne(int $macroOutputId)
    {
        $this->ownOrder($macroOutputId, Company::current());
        CreateJntOrder::dispatch($macroOutputId);
        return back()->with('success', "Queued J&T create for macro_output_id={$macroOutputId}");
    }

    // Bulk by date + page (adjust filters to your columns)
    public function bulkCreate(Request $req)
    {
        $date = $req->input('date'); // YYYY-MM-DD
        $page = $req->input('page'); // page name or id

        $query = Company::scope(DB::table('macro_output')->select('id'), 'PAGE'); // spec 368b: the user's company's orders

        // Adjust column names based on your macro_output schema
        if ($date) {
            // try common columns: created_at or order_date
            $query->whereDate('created_at', $date);
        }
        if ($page) {
            // common: page or fb_page or page_name
            $query->where(function($qq) use ($page) {
                $qq->where('PAGE', $page)
                   ->orWhere('page', $page)
                   ->orWhere('page_name', $page);
            });
        }

        $ids = $query->limit(1000)->pluck('id')->all(); // protect server; tune later

        foreach ($ids as $id) {
            CreateJntOrder::dispatch((int)$id);
        }

        return back()->with('success', 'Queued ' . count($ids) . ' J&T create jobs.');
    }

    /** Spec 368b: 404 unless the order (macro_output row) is a page of $co. With one company nothing is read. */
    private function ownOrder(int $macroOutputId, string $co): void
    {
        if (Company::single()) return;
        if (Company::ofPage((string) DB::table('macro_output')->where('id', $macroOutputId)->value('PAGE')) !== $co) abort(404);
    }

    public function track(int $shipmentId)
    {
        $s = JntShipment::findOrFail($shipmentId);
        $this->ownOrder((int) $s->macro_output_id, Company::current());
        if (!$s->mailno) return back()->with('error', 'No mailno yet.');

        $client = JntClient::fromConfig();
        $res = $client->trackForJson($s->mailno, 'en');

        $item = $res['responseitems'][0] ?? [];
        $success = ($item['success'] ?? 'false') === 'true';

        $s->update([
            'status' => $success ? 'TRACKED' : $s->status,
            'request_protocol' => $client->lastRequest,
            'response_payload' => $res,
            'last_reason' => $item['reason'] ?? $s->last_reason,
        ]);

        return back()->with('success', 'Tracked ' . $s->mailno);
    }

    public function cancel(int $shipmentId)
    {
        $s = JntShipment::findOrFail($shipmentId);
        $this->ownOrder((int) $s->macro_output_id, Company::current());
        if (!$s->txlogisticid) return back()->with('error', 'No txlogisticid.');

        $client = JntClient::fromConfig();

        $payloadCancel = [
            'eccompanyid' => \App\Support\CompanyConfig::get('jnt.credentials.eccompanyid'),
            'customerid'  => \App\Support\CompanyConfig::get('jnt.credentials.customerid'),
            'txlogisticid'=> $s->txlogisticid,
            'country'     => 'PH',
            'reason'      => 'Cancel via Likha UI',
        ];

        $res = $client->cancelOrder($payloadCancel);
        $item = $res['responseitems'][0] ?? [];
        $success = ($item['success'] ?? 'false') === 'true';

        $s->update([
            'status' => $success ? 'CANCELED' : $s->status,
            'request_protocol' => $client->lastRequest,
            'response_payload' => $res,
            'last_reason' => $item['reason'] ?? null,
        ]);

        return back()->with('success', 'Cancel sent for ' . $s->txlogisticid);
    }
}
