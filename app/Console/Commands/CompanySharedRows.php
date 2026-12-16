<?php

namespace App\Console\Commands;

use App\Services\CompanyIsolation\SharedRows;
use App\Support\Company;
use Illuminate\Console\Command;

/**
 * Spec 415: read only. The chatbot sequences used by the pages of more than one company, with their subscribers per
 * company (all and active), the flows naming them and the address question; and the shared list the 415 migration
 * wrote. With one active company there is nothing to share and it says so.
 */
class CompanySharedRows extends Command
{
    protected $signature = 'company:shared-rows';

    protected $description = 'Spec 415: list the chatbot sequences used by more than one company (read only)';

    public function handle(): int
    {
        Company::flush();
        $this->line('Active companies: ' . implode(', ', Company::active()));
        $rows = [];
        foreach (SharedRows::sequenceUse() as $id => $s) {
            if (count($s['companies']) < 2) continue;
            foreach ($s['companies'] as $co => $c) {
                $rows[] = [$id, $s['name'], $s['host_scope'] ?? Company::default(), $co, $c['subscribers'], $c['active'], $c['flows'], $c['address'] ? 'yes' : ''];
            }
        }
        if ($rows === []) {
            $this->info('No sequence is used by more than one company.');
        } else {
            $this->table(['Sequence', 'Name', 'Owner', 'Used by', 'Subscribers', 'Active', 'Flows', 'Address question'], $rows);
        }
        $this->line('Shared list (' . SharedRows::SEQUENCES_SHARED . '): ' . json_encode(SharedRows::sharedSequences()));

        return self::SUCCESS;
    }
}
