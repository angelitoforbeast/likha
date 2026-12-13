<?php

namespace App\Console;

use App\Support\Company;
use Illuminate\Console\Command;

/**
 * Spec 368c (#15): the `--company` option of the chatbot and Botcake commands. A slug of a company on this server, lower
 * case; an unknown one is refused with a line and nothing runs.
 */
final class CompanyOption
{
    /** null: no --company given; false: refused (the line is printed); else the slug. */
    public static function of(Command $command): string|false|null
    {
        $raw = $command->option('company');
        if ($raw === null || $raw === '') return null;
        $co = mb_strtolower(trim((string) $raw));
        if (!Company::valid($co)) {
            $command->error('Unknown company: ' . mb_substr(preg_replace('/[\p{C}]+/u', ' ', $co) ?? '', 0, 40) . '. Use one of: ' . implode(', ', array_keys(Company::companies())) . '.');

            return false;
        }

        return $co;
    }

    /** The company to run as: the --company given, else the server's own company (Company::default()); false when refused. */
    public static function orDefault(Command $command): string|false
    {
        $co = self::of($command);

        return $co === null ? Company::default() : $co;
    }
}
