<?php

namespace App\Console\Commands;

use App\Support\Company;
use App\Support\CompanyConfig;
use App\Support\ConfigTransfer;
use Illuminate\Console\Command;

/**
 * Spec 371 (S-371.B): on the sending server, seals a company's values (the CompanyConfig::MOVED names, from its rows or
 * env, as the app reads them) for the receiving server's public key (company:transfer-key there) into one bundle file.
 * Prints the env names included and where each came from, the counts, the bundle's sha256 and the recipient's
 * fingerprint; never a value. Run by hand; the bundle goes to the receiving server with scp.
 */
class CompanyExportConfig extends Command
{
    protected $signature = 'company:export-config
        {company : The company slug (a company of the list)}
        {--recipient= : The public key printed by company:transfer-key on the receiving server}
        {--out= : The bundle file (default: storage/app/company-transfer/<company>-config.bundle)}';

    protected $description = 'Seal a company\'s keys and settings for another server (spec 371)';

    public function handle(): int
    {
        Company::flush();
        $co = mb_strtolower(trim((string) $this->argument('company')));
        if (!isset(Company::companies()[$co])) {
            $this->error("'{$co}' is not a company of the list (" . implode(', ', array_keys(Company::companies())) . ').');

            return self::FAILURE;
        }
        $public = ConfigTransfer::parsePublic($this->option('recipient'));
        if ($public === null) {
            $this->error('--recipient is not a public key printed by company:transfer-key (44 base64 characters).');

            return self::FAILURE;
        }

        try {
            $found = ConfigTransfer::effectiveValues($co);
            $this->line("Company: {$co}");
            foreach (CompanyConfig::MOVED as $key => [$env]) {
                if (isset($found['values'][$key])) {
                    $this->line(sprintf('%-28s %s', $env, $found['source'][$key]));
                } elseif (in_array($key, $found['unreadable'], true)) {
                    $this->line(sprintf('%-28s %s', $env, 'unreadable row, left out'));
                }
            }
            foreach ($found['unreadable'] as $key) {
                if (isset($found['values'][$key])) $this->line(sprintf('%-28s %s', CompanyConfig::MOVED[$key][0], '(its row is unreadable; env used, as the app does)'));
            }
            $included = count($found['values']);
            $this->line(sprintf('Included: %d, empty: %d, unreadable: %d', $included,
                count(CompanyConfig::MOVED) - $included - count(array_diff($found['unreadable'], array_keys($found['values']))), count($found['unreadable'])));
            if ($included === 0) {
                $this->error("Nothing to export for {$co}; no file written.");

                return self::FAILURE;
            }

            $bundle = ConfigTransfer::seal($co, $found['values'], $public);
            $found = null;
            $out = trim((string) $this->option('out'));
            $path = ConfigTransfer::writeOwnerOnly($out !== '' ? $out : ConfigTransfer::folder() . DIRECTORY_SEPARATOR . $co . '-config.bundle', $bundle);
        } catch (\Throwable $e) {
            $this->error('Export failed (' . class_basename($e) . '); no value is shown.');

            return self::FAILURE;
        }

        $this->line("Bundle: {$path}");
        $this->line('sha256: ' . hash('sha256', $bundle));
        $this->line('Recipient fingerprint: ' . ConfigTransfer::fingerprint($public));

        return self::SUCCESS;
    }
}
