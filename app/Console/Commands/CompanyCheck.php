<?php

namespace App\Console\Commands;

use App\Services\Chatbot\ForbeastSite;
use App\Services\Chatbot\Gateways;
use App\Support\Company;
use Illuminate\Console\Command;

/**
 * Spec 368 (amendment 368-1): the health check of APP_COMPANY. Fails (exit 1) when it is empty or not a company of the
 * list (app_settings company.<slug>.name), instead of the server quietly running as another company. Read-only; run it
 * after every deploy. Spec 378: with two or more active companies it also fails when two of them share a site secret.
 */
class CompanyCheck extends Command
{
    protected $signature = 'company:check';

    protected $description = 'Check that APP_COMPANY is a company of the company list (spec 368)';

    public function handle(): int
    {
        Company::flush();
        $problem = Company::problem();
        if ($problem !== null) {
            $this->error($problem);

            return self::FAILURE;
        }
        $co = Company::default();
        $this->info('APP_COMPANY ' . $co . ' (' . Company::name($co) . '). Companies: ' . implode(', ', array_keys(Company::companies())) . '.');
        $this->line('Active on this server: ' . implode(', ', Company::active()) . '.'); // spec 368c D6

        $shared = self::sharedSecret();
        if ($shared !== null) {
            $this->error($shared);

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * Spec 378 (review minor): with two or more active companies, every company's site secrets (each linked gateway) must
     * differ from every other company's, else a signed call can't tell them apart. The message names the companies and
     * gateways, never a secret. One company: null (nothing read).
     */
    private static function sharedSecret(): ?string
    {
        if (!Company::several()) return null;
        $seen = [];
        foreach (Company::active() as $co) {
            foreach (Company::as($co, fn () => array_map(fn ($g) => ForbeastSite::secret($g), array_combine(Gateways::ALL, Gateways::ALL))) as $g => $secret) {
                if ($secret === '') continue;
                $hash = hash('sha256', $secret);
                if (isset($seen[$hash]) && $seen[$hash][0] !== $co) {
                    return "Two active companies share a site secret: {$seen[$hash][0]} ({$seen[$hash][1]}) and {$co} ({$g}). Each company needs its own.";
                }
                $seen[$hash] ??= [$co, $g];
            }
        }

        return null;
    }
}
