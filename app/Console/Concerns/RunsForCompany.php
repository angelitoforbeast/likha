<?php

namespace App\Console\Concerns;

use App\Support\Company;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Spec 368 (S-368.G): a command whose result belongs to one company gets --company=<likha|incepxion>; it runs as that
 * company (settings, credentials, item rows, cache keys). Without the option it runs as the server's default company,
 * exactly as today. The schedule adds a --company entry only for a company other than the default.
 */
trait RunsForCompany
{
    protected function configure(): void
    {
        parent::configure();
        $this->addOption('company', null, InputOption::VALUE_REQUIRED, 'Run as this company (a slug of the company list); default: the server\'s company');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $co = $input->getOption('company');
        if ($co === null || $co === '') return parent::execute($input, $output);
        $co = mb_strtolower(trim((string) $co));
        if (!Company::valid($co)) {
            $output->writeln('<error>Unknown company: ' . $co . ' (' . implode(', ', array_keys(Company::companies())) . ').</error>');

            return self::FAILURE;
        }

        return (int) Company::as($co, fn () => parent::execute($input, $output));
    }
}
