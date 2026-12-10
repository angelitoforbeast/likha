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
 * All rows are written in one transaction: any error writes nothing. --dry-run writes nothing. A row the bundle does not
 * carry is kept (listed as "kept, not in bundle"), never cleared.
 *
 * Refused before anything is written (security review): no or another --sha256; this server's own company without
 * --own; a company this server already serves (Company::served(): pages or users assigned to it) without
 * --allow-served, so credentials arriving never make this server start that company's work.
 *
 * A bundle made with --with-app-key (amendment 371-1) also carries the source server's app key: it is kept only as
 * storage/app/company-transfer/source-app-key-<slug> (0600, SourceAppKey) for the data move, written after the rows are
 * committed (if that file write fails, the rows stay and the command says so), never in the database or env and never
 * used as this server's key.
 *
 * The output has only env names, row keys, states, counts, the served companies and the bundle's sha256; never a
 * value. No exception reaches the handler (a database error could carry a value in its SQL): only its class is printed.
 */
class CompanyImportConfig extends Command
{
    protected $signature = 'company:import-config
        {file : The bundle file from company:export-config}
        {--dry-run : Show what would be written; write nothing}
        {--sha256= : Required: the bundle\'s sha256 as printed by company:export-config (refused when it differs)}
        {--own : Allow a bundle for this server\'s own company (replaces its values)}
        {--allow-served : Allow a company this server already serves (pages or users assigned to it)}';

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
        $madeAt = self::printable($payload['made_at'], 40);
        $this->line("Company: {$co}" . ($payload['made_at'] !== '' ? ", bundle made {$madeAt}" : '') . ($dry ? ' (dry run: nothing is written)' : ''));
        $this->line("sha256: {$sha}");

        // Review 2 and 3, read-only, before anything is written: credentials arriving must never make this server start
        // serving that company (its schedule, its pages), and this server's own company is never replaced by accident.
        $served = Company::served();
        $this->line('Served on this server: ' . implode(', ', $served) . (Company::single() ? ' (one company)' : ''));
        if ($co === Company::default() && !$this->option('own')) {
            $this->error("'{$co}' is this server's own company; add --own to replace its values; nothing written.");

            return self::FAILURE;
        }
        if ($co !== Company::default() && in_array($co, $served, true) && !$this->option('allow-served')) {
            $this->error("'{$co}' is served on this server (pages or users assigned to it); add --allow-served to import anyway; nothing written.");

            return self::FAILURE;
        }

        try {
            $lines = [];
            $counts = DB::transaction(function () use ($payload, $co, $dry, &$lines) {
                $counts = ['set' => 0, 'same' => 0, 'skip' => 0, 'kept' => 0];
                $now = now();
                foreach ($payload['values'] as $key => $value) {
                    if (!isset(CompanyConfig::MOVED[$key])) {
                        $counts['skip']++;
                        $lines[] = sprintf('%-28s %s', self::printable($key, 60), 'skip (unknown name)');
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
                // Review 6: a row the bundle does not carry (the sender has no value for it) is kept, never cleared.
                foreach (CompanyConfig::MOVED as $key => [$env]) {
                    if (array_key_exists($key, $payload['values'])) continue;
                    $rowKey = CompanyConfig::rowKey($key, $co);
                    if (trim((string) DB::table('app_settings')->where('key', $rowKey)->value('value')) === '') continue;
                    $counts['kept']++;
                    $lines[] = sprintf('%-28s %-56s %s', $env, $rowKey, 'kept, not in bundle');
                }

                return $counts;
            });
        } catch (\Throwable $e) {
            $this->error('Import failed (' . class_basename($e) . '); nothing written. No value is shown.');

            return self::FAILURE;
        }
        foreach ($lines as $line) $this->line($line);
        if (!$dry) Company::flush();
        $this->line(($dry ? 'would set' : 'set') . ": {$counts['set']}, same: {$counts['same']}, skip: {$counts['skip']}, kept (not in bundle): {$counts['kept']}");

        // Amendment 371-1 and review 4: the source server's app key, kept only in its file for the data move (never used
        // here), written only after the rows are committed.
        if (isset($payload['app_key'])) {
            $file = 'storage/app/company-transfer/' . SourceAppKey::PREFIX . $co;
            $key = trim($payload['app_key']);
            $payload = null;
            $state = SourceAppKey::for($co) === $key ? 'same' : ($dry ? 'would store' : 'stored');
            if ($state === 'stored') {
                try {
                    SourceAppKey::store($co, $key);
                } catch (\Throwable $e) {
                    $this->error('The rows were written; the source app key file could not be written (' . class_basename($e)
                        . '). Fix the cause (storage/app/company-transfer owned by this user) and run the import again.');

                    return self::FAILURE;
                }
            }
            $this->line(sprintf('%-28s %-56s %s', 'Source app key', $file, $state));
        }
        $payload = null;

        return self::SUCCESS;
    }

    /** Text from the bundle (a name, made_at) as it may be printed: letters, digits and . _ : + - only, at most $max. */
    private static function printable(string $text, int $max): string
    {
        $clean = preg_replace('/[^A-Za-z0-9._:+-]/', '?', mb_substr($text, 0, $max));

        return $clean === '' ? '(empty)' : $clean;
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
