<?php

namespace App\Console\Commands;

use App\Support\Company;
use App\Support\CompanyConfig;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Spec 368 (amendment 368-1): copies this server's current per-company values (CompanyConfig::MOVED, read through
 * config, so a cached config works too) into the default company's rows: `company.<slug>.config.<key>`, or the
 * mail-from list fields. Secrets are encrypted with Crypt. Idempotent: a row with the same value is left alone.
 *
 * Run by hand, once per server, never from the deploy hook. --dry-run writes nothing. The output has only env names, row
 * keys and "would set / set / same / skip"; never a value.
 */
class CompanyImportEnv extends Command
{
    protected $signature = 'company:import-env {--dry-run : Show what would be written; write nothing}';

    protected $description = 'Copy this server\'s per-company env values into the default company\'s rows (spec 368)';

    public function handle(): int
    {
        Company::flush();
        $problem = Company::problem();
        if ($problem !== null) {
            $this->error($problem);

            return self::FAILURE;
        }
        $co = Company::default();
        $dry = (bool) $this->option('dry-run');
        $this->line("Company: {$co}" . ($dry ? ' (dry run: nothing is written)' : ''));

        $counts = ['set' => 0, 'same' => 0, 'skip' => 0];
        $now = now();
        foreach (CompanyConfig::MOVED as $key => [$env, $secret]) {
            $value = self::text(CompanyConfig::today($key));
            $rowKey = CompanyConfig::rowKey($key, $co);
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
            $this->line(sprintf('%-28s %-56s %s', $env, $rowKey, $status));
        }
        if (!$dry) Company::flush();
        $this->line(($dry ? 'would set' : 'set') . ": {$counts['set']}, same: {$counts['same']}, skip (empty): {$counts['skip']}");

        return self::SUCCESS;
    }

    /** The value as stored: '1'/'0' for a switch, null when empty. */
    private static function text(mixed $value): ?string
    {
        if (is_bool($value)) return $value ? '1' : '0';
        if ($value === null || is_array($value)) return null;
        $s = trim((string) $value);

        return $s === '' ? null : $s;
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
