<?php

namespace App\Console\Commands;

use App\Support\ConfigTransfer;
use Illuminate\Console\Command;

/**
 * Spec 371 (S-371.A): the receiving server's key pair for company:import-config. Run by hand on the receiving server:
 * prints the public key (to give to company:export-config on the sending server) and its fingerprint, never the private
 * key. --forget after the import deletes the pair and every bundle of the transfer folder.
 */
class CompanyTransferKey extends Command
{
    protected $signature = 'company:transfer-key
        {--rotate : Replace the key pair with a new one (bundles made for the old key can no longer be opened)}
        {--forget : Delete the key pair, every bundle and every source app key in the transfer folder}';

    protected $description = 'Make (or forget) this server\'s key pair for receiving a company\'s sealed config (spec 371)';

    public function handle(): int
    {
        $rotate = (bool) $this->option('rotate');
        if ($this->option('forget')) {
            if ($rotate) {
                $this->error('Use --rotate or --forget, not both.');

                return self::FAILURE;
            }
            $n = ConfigTransfer::forget();
            $this->line("Deleted {$n} files from the transfer folder (key pair, bundles, source app keys).");

            return self::SUCCESS;
        }

        try {
            $public = !$rotate ? ConfigTransfer::publicKey() : null;
            $kept = $public !== null;
            if (!$kept) {
                if (!$rotate && ConfigTransfer::hasKey()) {
                    $this->error('The key pair file is unreadable; run with --rotate to make a new one.');

                    return self::FAILURE;
                }
                $public = ConfigTransfer::makeKey();
            }
        } catch (\Throwable $e) {
            $this->error('Could not write the key pair (' . class_basename($e) . ').');

            return self::FAILURE;
        }

        $this->line($kept ? 'A key pair already exists; it was kept (use --rotate for a new one).' : ($rotate ? 'New key pair made (the old one is gone).' : 'Key pair made.'));
        $this->line('Public key: ' . base64_encode($public));
        $this->line('Fingerprint: ' . ConfigTransfer::fingerprint($public));
        $this->line('The private key stays in storage/app/company-transfer/ (owner-only); it is never printed.');

        return self::SUCCESS;
    }
}
