<?php

namespace App\Console\Commands;

use App\Services\Bookings\BookingError;
use App\Services\Bookings\BookingFlow;
use App\Support\Company;
use Illuminate\Console\Command;

/**
 * Spec 440: rebuild a page's booking flow from the current template and the page's current services, staff and custom
 * fields. Only a flow that "Create booking flow" made and that the owner has not edited since (BookingFlow::refreshPlan);
 * an edited one is refused and left as it is. It publishes a new version of the same flow (the page keeps its link).
 * `--dry-run` prints the old and the new steps and writes nothing. Run by hand, never on deploy.
 */
class BookingsRefreshFlow extends Command
{
    protected $signature = 'bookings:refresh-flow
        {page : the page name}
        {--company= : the company of the page (its slug)}
        {--dry-run : print the old and the new steps and write nothing}';

    protected $description = 'Spec 440: rebuild a page\'s unedited booking flow from the current template';

    public function handle(BookingFlow $flows): int
    {
        $co = mb_strtolower(trim((string) $this->option('company')));
        if (!Company::valid($co)) return $this->refuse('Give --company=<slug> of a company of this server.');
        if (!Company::isActive($co)) return $this->refuse("Company {$co} is not active on this server.");
        $page = trim((string) $this->argument('page'));
        $dry = (bool) $this->option('dry-run');

        return Company::as($co, function () use ($flows, $co, $page, $dry) {
            try {
                $plan = $flows->refreshPlan($co, $page);
            } catch (BookingError $e) {
                return $this->refuse($e->getMessage());
            }
            $flow = $plan['flow'];
            $this->line("Page \"{$page}\" ({$co}): flow #{$flow->id} \"{$flow->name}\".");
            if ($plan['same']) {
                $this->info('Nothing to do: the flow is already the current template.');

                return self::SUCCESS;
            }
            $this->line('Old steps:');
            foreach (self::steps($plan['old']) as $s) $this->line('  ' . $s);
            $this->line('New steps:');
            foreach (self::steps($plan['new']) as $s) $this->line('  ' . $s);
            if ($dry) {
                $this->info('Dry run: nothing was written.');

                return self::SUCCESS;
            }
            try {
                $flow = $flows->refresh($co, $page);
            } catch (BookingError $e) {
                return $this->refuse($e->getMessage());
            }
            $this->info("Refreshed flow #{$flow->id}: published a new version (\"" . BookingFlow::REFRESH_NOTE . '"); the page keeps its link.');

            return self::SUCCESS;
        });
    }

    /** @return list<string> one line per step: id, type, what it saves, its text or instruction (cut) */
    public static function steps(array $graph): array
    {
        $cut = fn (string $t) => mb_strlen($t) > 110 ? mb_substr($t, 0, 110) . '…' : $t;
        $out = [];
        foreach ((array) ($graph['nodes'] ?? []) as $n) {
            $c = (array) ($n['config'] ?? []);
            $line = $n['id'] . ' ' . $n['type'];
            if (($c['save_to'] ?? '') !== '') $line .= ' -> ' . $c['save_to'];
            if ($n['type'] === 'ai') $line .= ' (history ' . (int) ($c['history'] ?? 0) . '): ' . $cut(trim((string) ($c['system'] ?? '')));
            elseif ($n['type'] === 'send') $line .= ': ' . $cut(trim((string) ($c['items'][0]['value'] ?? '')));
            elseif ($n['type'] === 'condition') $line .= ': ' . implode(' or ', array_map(fn ($r) => ($r['variable'] ?? '') . ' ' . ($r['rule'] ?? '') . ' ' . ($r['value'] ?? ''), (array) ($c['rows'] ?? [])));
            $out[] = $line;
        }

        return $out;
    }

    private function refuse(string $message): int
    {
        $this->error('Refused: ' . $message);

        return self::FAILURE;
    }
}
