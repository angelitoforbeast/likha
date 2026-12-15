<?php

namespace App\Console\Commands;

use App\Services\PancakeIdAutoMapper;
use Illuminate\Console\Command;

/**
 * Spec 382: maps every Pancake page id of pancake_conversations that has no pancake_id row, from the ads catalog
 * (PancakeIdAutoMapper). Prints the count per reason, the rows written (or, with --dry-run, that would be: page id and
 * page name only) and, for the ids still unmapped, how many each company's list shows ("no company": the default
 * company's list). --dry-run writes nothing. Existing mappings are never changed. Safe to run again.
 */
class PancakeAutoMap extends Command
{
    protected $signature = 'pancake:auto-map {--dry-run : Print the counts and the rows it would write; write nothing}';

    protected $description = 'Map unmapped Pancake page ids from the ads catalog (one catalog name per id only)';

    public function handle(PancakeIdAutoMapper $mapper): int
    {
        if (!PancakeIdAutoMapper::ready()) {
            $this->error('pancake_id or ad_catalog (with page_id and page_name) is missing.');

            return self::FAILURE;
        }
        $dry = (bool) $this->option('dry-run');
        $ids = $mapper->unmapped($mapper->conversationPageIds());
        $run = $mapper->map($ids, $dry);

        $this->line(($dry ? 'Dry run, nothing written. ' : '') . 'Unmapped Pancake page ids: ' . count($run['candidates']));
        foreach (PancakeIdAutoMapper::REASONS as $reason) {
            $label = $reason === PancakeIdAutoMapper::MAPPED && $dry ? 'would be mapped' : PancakeIdAutoMapper::LABELS[$reason];
            $this->line('  ' . $label . ': ' . $run['counts'][$reason]);
        }
        if ($run['rows'] !== []) {
            $this->table(['pancake_page_id', 'pancake_page_name'], array_map(fn ($r) => [$r['pancake_page_id'], $r['pancake_page_name']], $run['rows']));
        }

        // The ids still unmapped after this run, by the company whose list shows them.
        $done = array_fill_keys(array_column($run['rows'], 'pancake_page_id'), true);
        $by = [];
        foreach ($run['candidates'] as $id) {
            if (isset($done[$id])) continue;
            $co = PancakeIdAutoMapper::companyOf($id, $run['names'][$id] ?? []) ?? 'no company';
            $by[$co] = ($by[$co] ?? 0) + 1;
        }
        ksort($by);
        $this->line('Still unmapped, by company: ' . ($by === [] ? 'none' : implode(', ', array_map(fn ($co, $n) => $co . ' ' . $n, array_keys($by), $by))));

        return self::SUCCESS;
    }
}
