<?php

namespace App\Console\Commands;

use App\Support\Company;
use App\Support\GoogleSheetsAuth;
use Illuminate\Console\Command;

/**
 * Spec 416 (read-only): for each active company, which Google credential its sheets use (its own file or the server's)
 * and the domain part of that service account's client_email. Never the key, the full email or the file. Fails when a
 * company's own file exists but cannot be parsed.
 */
class GoogleCredentials extends Command
{
    protected $signature = 'google:credentials';
    protected $description = 'Show which Google credential each active company uses for its sheets (source and account domain only)';

    public function handle(): int
    {
        $rows = [];
        $broken = [];
        foreach (Company::active() as $co) {
            $src = GoogleSheetsAuth::source($co);
            $email = GoogleSheetsAuth::clientEmailOf($src['path']);
            $source = $src['source'];
            if ($email === null) {
                if ($src['source'] === GoogleSheetsAuth::SOURCE_COMPANY) {
                    $source .= ' (cannot be parsed)';
                    $broken[] = $co;
                } else {
                    $source .= is_file($src['path']) ? ' (cannot be parsed)' : ' (missing)';
                }
            }
            $rows[] = [$co, $source, $email === null ? '-' : GoogleSheetsAuth::domain($email)];
        }

        $this->table(['Company', 'Source', 'Account domain'], $rows);
        foreach ($broken as $co) {
            $this->error("{$co}: storage/" . GoogleSheetsAuth::COMPANY_DIR . "/credentials-{$co}.json cannot be parsed");
        }

        return $broken === [] ? self::SUCCESS : self::FAILURE;
    }
}
