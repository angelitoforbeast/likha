<?php

namespace App\Console\Commands;

use App\Support\PlatformAdmins;
use Illuminate\Console\Command;

/**
 * Spec 414: shows the platform admins, or adds / removes one by user id (for the release, when the migration found no
 * first admin, and as a way back). The screen /platform/companies does the same for a signed-in platform admin.
 */
class PlatformAdminsCommand extends Command
{
    protected $signature = 'platform:admins {--add= : User id to add} {--remove= : User id to remove}';

    protected $description = 'List, add or remove the platform admins who approve company sign-ups (spec 414)';

    public function handle(): int
    {
        $add = $this->option('add');
        $remove = $this->option('remove');
        if ($add !== null || $remove !== null) {
            $id = (int) ($add ?? $remove);
            $refused = $add !== null ? PlatformAdmins::add($id, 0) : PlatformAdmins::remove($id, 0);
            if ($refused !== null) {
                $this->error($refused);

                return self::FAILURE;
            }
        }
        $people = PlatformAdmins::people();
        if ($people === []) $this->warn('No platform admin yet. Add one: php artisan platform:admins --add=<user id>');
        foreach ($people as $p) $this->line("#{$p['id']} {$p['name']} <{$p['email']}>" . (PlatformAdmins::is($p['id']) ? '' : ' (inactive: not counted)'));

        return self::SUCCESS;
    }
}
