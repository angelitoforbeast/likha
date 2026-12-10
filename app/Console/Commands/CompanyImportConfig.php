<?php

namespace App\Console\Commands;

use App\Support\Company;
use App\Support\CompanyConfig;
use App\Support\CompanyTransfer\SourceAppKey;
use App\Support\ConfigTransfer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Spec 371 (S-371.C): on the receiving server, opens a bundle from company:export-config with this server's private key
 * (company:transfer-key) and writes the bundle's company rows as company:import-env does: `company.<slug>.config.<key>`
 * or the mail-from list fields, secrets encrypted with this server's app key, a row with the same value left alone.
 * All rows are written in one transaction: any error writes nothing. --dry-run writes nothing.
 * A bundle made with --with-app-key (amendment 371-1) also carries the source server's app key: it is kept only as
 * storage/app/company-transfer/source-app-key-<slug> (0600, SourceAppKey) for the data move, written last inside the
 * transaction (a file error rolls the rows back), never in the database or env and never used as this server's key.
 *
 * The output has only env names, row keys, "would set / set / same / skip", counts and the bundle's sha256; never a
 * value. No exception reaches the handler (a database error could carry a value in its SQL): only its class is printed.
 */
class CompanyImportConfig extends Command
{
    protected $signature = 'company:import-config
        {file : The bundle file from company:export-config}
        {--dry-run : Show what would be written; write nothing}
        {--sha256= : Required: the bundle\'s sha256 as printed by company:export-config (refused when it differs)}';

    protected $description = 'Write a company\'s keys and settings from a sealed bundle (spec 371)';

    public function handle(): int
    {
        Company::flush();
        $problem = Company::problem();
        if ($problem !== null) {
            $this->error($problem);

            return self::FAILURE;
        }
        // Required (reviewer, 371): the sealed box proves only that the bundle was made for this key, not by whom; the
        // sha256 printed by company:export-config on the sending server ties the file to that run.
        $expected = mb_strtolower(trim((string) $this->option('sha256')));
        if (!preg_match('/^[0-9a-f]{64}$/', $expected)) {
            $this->error('--sha256 is required: the 64-hex "sha256:" line printed by company:export-config; nothing written.');

            return self::FAILURE;
        }
        $file = (string) $this->argument('file');
        if (!is_file($file) || !is_readable($file)) {
            $this->error('No bundle file at that path; nothing written.');

            return self::FAILURE;
        }
        $bytes = (string) file_get_contents($file);
        $sha = hash('sha256', $bytes);
        if (!hash_equals($expected, $sha)) {
            $this->error("The bundle's sha256 differs from --sha256 (file: {$sha}); nothing written.");

            return self::FAILURE;
        }
        $pair = ConfigTransfer::keypair();
        if ($pair === null) {
            $this->error('No transfer key on this server (run company:transfer-key first); nothing written.');

            return self::FAILURE;
        }

        try {
            $payload = ConfigTransfer::open($bytes, $pair);
        } catch (\UnexpectedValueException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } catch (\Throwable $e) {
            $this->error('The bundle cannot be opened (' . class_basename($e) . '); nothing written.');

            return self::FAILURE;
        } finally {
            sodium_memzero($pair);
        }

        $co = $payload['company'];
        if (!isset(Company::companies()[$co])) {
            $this->error("'{$co}' is not a company of the list (" . implode(', ', array_keys(Company::companies())) . '); nothing written.');

            return self::FAILURE;
        }
        $dry = (bool) $this->option('dry-run');
        $this->line("Company: {$co}" . ($payload['made_at'] !== '' ? ", bundle made {$payload['made_at']}" : '') . ($dry ? ' (dry run: nothing is written)' : ''));
        $this->line("sha256: {$sha}");

        try {
            $lines = [];
            $counts = DB::transaction(function () use ($payload, $co, $dry, &$lines) {
                $counts = ['set' => 0, 'same' => 0, 'skip' => 0];
                $now = now();
                foreach ($payload['values'] as $key => $value) {
                    if (!isset(CompanyConfig::MOVED[$key])) {
                        $counts['skip']++;
                        $lines[] = sprintf('%-28s %s', self::printable($key), 'skip (unknown name)');
                        continue;
                    }
                    [$env, $secret] = CompanyConfig::MOVED[$key];
                    $rowKey = CompanyConfig::rowKey($key, $co);
                    $value = ConfigTransfer::text($value);
                    if ($value === null) {
                        $status = 'skip (empty)';
                        $counts['skip']++;
                    } elseif (self::same(DB::table('app_settings')->where('key', $rowKey)->value('value'), $value, $secret)) {
                        $status = 'same';
                        $counts['same']++;
                    } else {
                        $status = ($dry ? 'would set' : 'set') . ($secret ? ' (encrypted)' : '');
                        $counts['set']++;
                        if (!$dry) {
                            DB::table('app_settings')->updateOrInsert(['key' => $rowKey],
                                ['value' => $secret ? Crypt::encryptString($value) : $value, 'updated_at' => $now, 'created_at' => $now]);
                        }
                    }
                    $lines[] = sprintf('%-28s %-56s %s', $env, $rowKey, $status);
                }
                // Amendment 371-1: the source server's app key, kept only in its file for the data move (never used here).
                if (isset($payload['app_key'])) {
                    $file = 'storage/app/company-transfer/' . SourceAppKey::PREFIX . $co;
                    $state = SourceAppKey::for($co) === trim($payload['app_key']) ? 'same' : ($dry ? 'would store' : 'stored');
                    if ($state === 'stored') SourceAppKey::store($co, trim($payload['app_key']));
                    $lines[] = sprintf('%-28s %-56s %s', 'Source app key', $file, $state);
                }

                return $counts;
            });
        } catch (\Throwable $e) {
            $this->error('Import failed (' . class_basename($e) . '); nothing written. No value is shown.');

            return self::FAILURE;
        } finally {
            $payload = null;
        }
        foreach ($lines as $line) $this->line($line);
        if (!$dry) Company::flush();
        $this->line(($dry ? 'would set' : 'set') . ": {$counts['set']}, same: {$counts['same']}, skip: {$counts['skip']}");

        return self::SUCCESS;
    }

    /** A name from the bundle as it may be printed: letters, digits, dots, dashes and underscores only. */
    private static function printable(string $name): string
    {
        $clean = preg_replace('/[^A-Za-z0-9._-]/', '?', mb_substr($name, 0, 60));

        return $clean === '' ? '(empty name)' : $clean;
    }

    private static function same(?string $stored, string $value, bool $secret): bool
    {
        if ($stored === null) return false;
        if (!$secret) return $stored === $value;
        try {
            return Crypt::decryptString($stored) === $value;
        } catch (\Throwable) {
            return false;
        }
    }
}
