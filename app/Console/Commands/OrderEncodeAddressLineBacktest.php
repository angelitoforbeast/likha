<?php

namespace App\Console\Commands;

use App\Models\MacroOutput;
use App\Services\AddressLineCode;
use App\Services\OrderEncode\AddressLineWriter;
use Carbon\Carbon;
use Illuminate\Console\Command;

/**
 * Spec 322: ang Address Line 1 ng malakas na model sa mga lumang order, bago ang shadow at live. Bawat order: ang lumang
 * ADDRESS, ang bagong line, kung buo, at ang code na sana ay isinulat; sa dulo ang mga bilang at ang gastos. Walang sinusulat
 * sa database (ang sagot ng model ay ipinapakita lang). Gumagastos: isang tawag (o dalawa, kasama ang ulit) kada order.
 */
class OrderEncodeAddressLineBacktest extends Command
{
    use \App\Console\Concerns\RunsForCompany; // spec 368b: --company; the orders of that company's pages only

    protected $signature = 'order-encode:address-line-backtest {--limit=50 : how many orders (at most 1000)} {--from= : first order date (Y-m-d), default yesterday} {--to= : last order date (Y-m-d), default the from date}';
    protected $description = 'Run the strong-model Address Line 1 on old orders and print old vs new, the would-be code, counts and cost (read-only)';

    public function handle(AddressLineWriter $writer): int
    {
        $tz = 'Asia/Manila';
        try {
            $from = $this->option('from') ? Carbon::parse((string) $this->option('from'), $tz)->toDateString() : now($tz)->subDay()->toDateString();
            $to = $this->option('to') ? Carbon::parse((string) $this->option('to'), $tz)->toDateString() : $from;
        } catch (\Throwable) {
            $this->error('--from and --to must be dates (Y-m-d).');

            return self::FAILURE;
        }
        $limit = max(1, min(1000, (int) $this->option('limit')));

        $rows = \App\Services\OrderEncode\OrderPages::scope(MacroOutput::query(), 'PAGE')->where('ts_date', '>=', $from)->where('ts_date', '<=', $to . ' 23:59:59')
            ->whereNotNull('all_user_input')->where('all_user_input', '<>', '')->orderBy('id')->limit($limit)->get();
        $this->info(sprintf('model %s, orders %s to %s, limit %d', $writer->model(), $from, $to, $limit));

        $n = ['orders' => 0, 'complete' => 0, 'not' => 0, 'failed' => 0, 'calls' => 0];
        $cost = 0.0;
        foreach ($rows as $row) {
            $r = $writer->write((string) $row->all_user_input, (string) $row->CXD, (string) $row->PROVINCE, (string) $row->CITY, (string) $row->BARANGAY, [(string) $row->{'PHONE NUMBER'}]);
            $n['orders']++;
            $n['calls'] += $r['requests'];
            $cost += (float) ($r['cost'] ?? 0);
            $current = trim((string) $row->{'APP SCRIPT CHECKER'});
            $place = AddressLineCode::place($current);
            $code = $r['accepted'] ? $place : AddressLineCode::with($place, true);
            $n[!$r['ok'] ? 'failed' : ($r['accepted'] ? 'complete' : 'not')]++;
            $this->line(sprintf('#%d %s | old="%s" | new="%s" | complete=%s | code=%s%s', $row->id, (string) $row->PAGE, self::one((string) $row->ADDRESS), self::one($r['line']),
                $r['accepted'] ? 'yes' : 'no', $code, $r['ok'] ? '' : ' | failed: ' . $r['error']));
        }
        $this->info(sprintf('orders %d, complete %d, not complete %d, failed %d', $n['orders'], $n['complete'], $n['not'], $n['failed']));
        $this->info(sprintf('cost $%.4f (%d calls, %s)', $cost, $n['calls'], $writer->model()));

        return self::SUCCESS;
    }

    /** Isang linya: walang line break (ang text ng customer ay data lang). */
    private static function one(string $s): string
    {
        return trim(preg_replace('/\s+/u', ' ', $s) ?? $s);
    }
}
