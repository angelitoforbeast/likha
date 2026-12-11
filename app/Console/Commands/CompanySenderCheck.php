<?php

namespace App\Console\Commands;

use App\Support\Company;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Spec 368 (Q2): a J&T row (from_jnts) gets its company through its sender (page_sender_mappings SENDER_NAME → PAGE).
 * A sender mapped to pages of more than one company makes its rows ambiguous: this lists them so they are fixed before the data
 * move. Read-only. Exit code 1 when any is found.
 */
class CompanySenderCheck extends Command
{
    protected $signature = 'company:sender-check';

    protected $description = 'List J&T senders mapped to pages of more than one company (spec 368)';

    public function handle(): int
    {
        $byCompany = [];
        foreach (DB::table('page_sender_mappings')->orderBy('id')->get(['PAGE', 'SENDER_NAME']) as $m) {
            $sender = mb_strtolower(trim((string) $m->SENDER_NAME));
            if ($sender === '') continue;
            $byCompany[$sender][Company::ofPage((string) $m->PAGE)][] = (string) $m->PAGE;
        }

        $both = array_filter($byCompany, fn ($cos) => count($cos) > 1);
        if ($both === []) {
            $this->info('No sender is mapped to pages of more than one company.');

            return self::SUCCESS;
        }
        $rows = [];
        foreach ($both as $sender => $cos) {
            foreach ($cos as $co => $pages) $rows[] = [$sender, $co, implode(', ', array_unique($pages))];
        }
        $this->table(['Sender', 'Company', 'Pages'], $rows);
        $this->warn(count($both) . ' sender(s) are mapped to pages of more than one company: their J&T rows have no single company.');

        return self::FAILURE;
    }
}
