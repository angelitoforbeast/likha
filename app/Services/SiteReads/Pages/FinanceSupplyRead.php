<?php

namespace App\Services\SiteReads\Pages;

use App\Models\Supplier;
use App\Models\User;
use App\Services\SupplyFinance\PaymentStates;
use App\Services\SupplyFinance\SupplyLedger;
use App\Support\SupplyAccess;
use Illuminate\Support\Carbon;

/**
 * Spec 423: /finance/supply (Transactions) for the bot, view only. Same service as the page (SupplyLedger), so the
 * rows, payment states and summary are the page's. Parameters: type, supplier, from, to, page (Show deleted is not
 * one). Who may read: SupplyAccess view or higher (the rule that opens the site page), in place of the role menu.
 * No writes; file names only, no URLs.
 */
class FinanceSupplyRead implements PageRead, PageReadLimits, PageReadAccess
{
    /** Rows of one answer at most, cut at whole records (an order's lines are never split). */
    public const MAX_ROWS = 2000;

    public function key(): string
    {
        return 'finance-supply';
    }

    public function navPath(): string
    {
        return '/finance/supply';
    }

    public function rules(): array
    {
        return [
            'type'     => ['bail', 'string', 'in:' . implode(',', SupplyLedger::TYPES)],
            'supplier' => ['bail', 'string', 'regex:/^[1-9][0-9]{0,9}$/'],
            'from'     => ['bail', 'string', 'date_format:Y-m-d'],
            'to'       => ['bail', 'string', 'date_format:Y-m-d'],
            'page'     => ['bail', 'string', 'regex:/^[1-9][0-9]{0,5}$/'],
        ];
    }

    public function maxRows(): int
    {
        return self::MAX_ROWS;
    }

    public function limitMs(): int
    {
        return 6000;
    }

    public function allowsPerson(User $user, string $role): bool
    {
        return SupplyAccess::allows($user, 'view');
    }

    public function read(array $params, User $siteUser): array
    {
        if (!SupplyAccess::allows($siteUser, 'view')) throw new PageReadRefused('actor');
        // View only: no history, no Show deleted, whatever the person's level.
        $can = ['full' => false, 'encode' => false, 'manage' => false] + SupplyAccess::abilities($siteUser);
        $ledger = app(SupplyLedger::class);
        $filters = $ledger->filters(array_intersect_key($params, ['type' => 1, 'supplier' => 1, 'from' => 1, 'to' => 1]), $can);
        $d = $ledger->page($filters, $can, isset($params['page']) ? (int) $params['page'] : 1);
        $bal = $ledger->balanceMap();
        $sum = $ledger->summary($bal);
        $tx = $d['tx'];

        [$rows, $capped] = self::whole($d['txRows'], self::MAX_ROWS);

        $supplier = null;
        if ($filters['supplier'] !== null) {
            $s = Supplier::query()->whereKey($filters['supplier'])->first(['id', 'name']);
            if ($s) {
                $b = $bal[$s->id] ?? ['opening' => 0, 'ordered' => 0, 'delivered' => 0, 'paid' => 0, 'balance' => 0];
                // As the supplier page: from all of the supplier's live rows, whatever the filters.
                $st = PaymentStates::forSuppliers([$s->id])->supplier((int) $s->id);
                $supplier = [
                    'id' => (int) $s->id, 'name' => (string) $s->name,
                    'opening' => round((float) $b['opening'], 2), 'delivered' => round((float) $b['delivered'], 2),
                    'paid' => round((float) $b['paid'], 2), 'balance' => round((float) $b['balance'], 2),
                    'not_delivered' => round((float) $b['ordered'] - (float) $b['delivered'], 2),
                    'opening_left' => round($st['opening_left'], 2), 'credit' => round($st['credit'], 2),
                ];
            }
        }

        return [
            'summary' => [
                'payable'            => round((float) $sum['totalPayable'], 2),
                'payable_holder'     => $sum['payableHolder'],
                'payable_suppliers'  => (int) $sum['payableSuppliers'],
                'not_counted_count'  => (int) $sum['notCountedCount'],
                'not_counted_amount' => round((float) $sum['notCountedAmount'], 2),
                'paid_this_month'    => round((float) $sum['paidThisMonth'], 2),
                'month'              => Carbon::now('Asia/Manila')->format('F Y'),
            ],
            'filters' => [
                'type' => $filters['type'], 'supplier' => $filters['supplier'], 'from' => $filters['from'], 'to' => $filters['to'],
                'page' => $tx->currentPage(),
            ],
            'supplier'   => $supplier,
            'rows'       => $rows,
            'suppliers'  => Supplier::query()->orderBy('name')->get(['id', 'name'])
                ->map(fn ($s) => ['id' => (int) $s->id, 'name' => (string) $s->name])->values()->all(),
            'pagination' => [
                'page' => $tx->currentPage(), 'per_page' => $tx->perPage(), 'last_page' => $tx->lastPage(),
                'total' => $tx->total(), 'records' => $tx->count(),
            ],
            'capped' => $capped,
        ];
    }

    /**
     * The rows up to $max, cut before the first record that would not fit whole.
     *
     * @return array{0: list<array>, 1: bool}
     */
    public static function whole(array $rows, int $max): array
    {
        if (count($rows) <= $max) return [$rows, false];
        $out = [];
        $i = 0;
        $n = count($rows);
        while ($i < $n) {
            $j = $i;
            while ($j < $n && $rows[$j]['record'] === $rows[$i]['record']) $j++;
            if (count($out) + ($j - $i) > $max) break;
            for ($k = $i; $k < $j; $k++) $out[] = $rows[$k];
            $i = $j;
        }

        return [$out, true];
    }
}
