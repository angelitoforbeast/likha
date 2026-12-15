<?php

namespace App\Console\Commands;

use App\Models\AppSetting;
use App\Models\User;
use App\Services\SiteIdentity\People;
use App\Support\AccountRoles;
use App\Support\Company;
use App\Support\CompanyOwners;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Spec 385, the release data step: makes one account the Owner of its company (the role above CEO, one active Owner per
 * company). Two ways:
 * - `--user=<id>`: an existing, active user becomes the Owner of their own company (Company::ofUser);
 * - `--company=<slug> --email=<email> --name=<name>`: a new account of that company with the role Owner, whose password
 *   is random (64 characters), stored only as its hash and never printed or logged.
 * `--dry-run` says what it would do and writes nothing. A second run finds the work done and changes nothing.
 * Refused: a company that already has another active Owner, a deactivated user, an unknown or inactive company, an email
 * another account uses. It prints user ids and company slugs, never a password, a token or another account's email.
 */
class UsersSetOwner extends Command
{
    protected $signature = 'users:set-owner
        {--user= : the id of an existing user to make the Owner of their company}
        {--company= : the company of a new Owner account (with --email and --name)}
        {--email= : the email of the new Owner account}
        {--name= : the name of the new Owner account}
        {--dry-run : print what would be done and write nothing}';

    protected $description = 'Spec 385: make an existing user, or a new account, the Owner of its company (one active Owner per company)';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        $user = $this->option('user');
        $new = array_filter([$this->option('company'), $this->option('email'), $this->option('name')], fn ($v) => $v !== null && $v !== '');
        if (($user !== null && $user !== '') === ($new !== [])) {
            $this->error('Give either --user=<id>, or --company=<slug> --email=<email> --name=<name>.');

            return self::FAILURE;
        }

        return $user !== null && $user !== '' ? $this->existing((string) $user, $dry) : $this->create($dry);
    }

    /** --user: an existing, active user becomes the Owner of their company. */
    private function existing(string $raw, bool $dry): int
    {
        $id = filter_var(trim($raw), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) return $this->refuse('--user must be a user id (a whole number from 1).');
        if (!DB::table('users')->where('id', $id)->exists()) return $this->refuse("No user with id {$id}.");
        $profile = DB::table('employee_profiles')->where('user_id', $id)->orderBy('id')->first(['role', 'status']);
        if ($profile === null) return $this->refuse("User {$id} has no employee profile.");
        if (People::inactive($profile->status)) return $this->refuse("User {$id} is deactivated. Reactivate them first.");
        $co = Company::ofUser($id);
        if (!Company::isActive($co)) return $this->refuse("User {$id} belongs to company {$co}, which is not active on this server.");
        $was = AccountRoles::canonical($profile->role) ?? trim((string) $profile->role);
        if ($was === AccountRoles::OWNER) {
            $this->info("User {$id} is already the Owner of {$co}. Nothing to do.");

            return self::SUCCESS;
        }
        $others = CompanyOwners::activeIds($co, $id);
        if ($others !== []) return $this->taken($co, $others);
        if ($dry) {
            $this->line("Dry run: would make user {$id} the Owner of {$co} (role now: " . ($was === '' ? 'none' : $was) . '). Nothing was written.');

            return self::SUCCESS;
        }

        $result = DB::transaction(function () use ($id, $co) {
            $others = CompanyOwners::activeIds($co, $id, lock: true);
            if ($others !== []) return $others;
            DB::table('employee_profiles')->where('user_id', $id)->update(['role' => AccountRoles::OWNER, 'updated_at' => now()]);

            return [];
        });
        if ($result !== []) return $this->taken($co, $result);
        $this->info("User {$id} is now the Owner of {$co} (was: " . ($was === '' ? 'none' : $was) . ').');

        return self::SUCCESS;
    }

    /** --company --email --name: a new Owner account of that company with a random password nobody sees. */
    private function create(bool $dry): int
    {
        $co = mb_strtolower(trim((string) $this->option('company')));
        $email = trim((string) $this->option('email'));
        $name = trim((string) $this->option('name'));
        if ($co === '' || $email === '' || $name === '') return $this->refuse('A new Owner needs all three: --company, --email and --name.');
        if (!Company::valid($co)) {
            return $this->refuse('Unknown company: ' . mb_substr(preg_replace('/[\p{C}]+/u', ' ', $co) ?? '', 0, 40) . '. Use one of: ' . implode(', ', array_keys(Company::companies())) . '.');
        }
        if (!Company::isActive($co)) return $this->refuse("Company {$co} is not active on this server.");
        if (strlen($email) > 255 || Validator::make(['e' => $email], ['e' => 'email:rfc'])->fails()) return $this->refuse('--email is not a valid email address.');
        if (mb_strlen($name) > 255 || !mb_check_encoding($name, 'UTF-8') || preg_match('/[\x{0000}-\x{001F}\x{007F}-\x{009F}]/u', $name)) {
            return $this->refuse('--name must be 1 to 255 characters, with no line breaks.');
        }

        $existing = DB::table('users')->whereRaw('LOWER(email) = ?', [mb_strtolower($email)])->orderBy('id')->value('id');
        if ($existing !== null) {
            $existing = (int) $existing;
            $profile = DB::table('employee_profiles')->where('user_id', $existing)->orderBy('id')->first(['role', 'status']);
            if (Company::ofUser($existing) === $co && AccountRoles::isOwner($profile?->role) && !People::inactive($profile?->status)) {
                $this->info("User {$existing} with this email is already the Owner of {$co}. Nothing to do.");

                return self::SUCCESS;
            }

            return $this->refuse('This email is already used by another account. To make that account the Owner, use --user=<its id>.');
        }
        $others = CompanyOwners::activeIds($co);
        if ($others !== []) return $this->taken($co, $others);
        if ($dry) {
            $this->line("Dry run: would create a new account in {$co} with the role Owner and a random password that is never shown. Nothing was written.");

            return self::SUCCESS;
        }

        $id = DB::transaction(function () use ($co, $email, $name) {
            if (CompanyOwners::activeIds($co, lock: true) !== []) return null;
            // As AccountController and the identity API: User::booted makes the profile (Active); the role is set on it.
            $user = User::create(['name' => $name, 'email' => $email, 'password' => Hash::make(Str::random(64))]);
            DB::table('employee_profiles')->where('user_id', $user->id)->update(['role' => AccountRoles::OWNER, 'name' => $name, 'updated_at' => now()]);
            // The company row, as People::create writes it (none for the server's company while it is alone).
            if ($co !== Company::default() || Company::hidesUnowned()) AppSetting::set(Company::USER_PREFIX . $user->id, $co);

            return (int) $user->id;
        });
        Company::flush();
        if ($id === null) return $this->taken($co, CompanyOwners::activeIds($co));
        $this->info("Created user {$id} in {$co} with the role Owner. Its password is random and was not shown or stored anywhere but as its hash.");

        return self::SUCCESS;
    }

    private function taken(string $co, array $ids): int
    {
        return $this->refuse("Company {$co} already has an active Owner (user id " . implode(', ', $ids) . '). A company has one Owner.');
    }

    private function refuse(string $line): int
    {
        $this->error($line);

        return self::FAILURE;
    }
}
