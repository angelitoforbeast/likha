<?php

namespace Tests\Perf;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\OwnerPrivate\SummaryDaysTestCase;

/**
 * Not a test: it fills the throwaway SQLite file of browser339.mjs with made-up data (spec 339). phpunit.xml doesn't
 * include this folder. It writes only to the database named in DB_DATABASE, in a folder named w339.
 */
class Seed339Test extends SummaryDaysTestCase
{
    protected function setUp(): void
    {
        if (!preg_match('~/w339/db\.sqlite$~', str_replace('\\', '/', (string) getenv('DB_DATABASE')))) {
            $this->fail('Refusing to run: DB_DATABASE is not the throwaway w339/db.sqlite.');
        }
        parent::setUp();
    }

    public function test_seed(): void
    {
        $db = str_replace('\\', '/', (string) config('database.connections.sqlite.database'));
        $this->assertStringEndsWith('/w339/db.sqlite', $db);
        Schema::create('tasks', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('status')->nullable();
            $t->timestamps();
        });
        // Read by a listener when someone signs in.
        Schema::create('everyday_tasks', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->timestamps();
        });
        $this->seedDataset();
        foreach (['CEO' => 'ceo', 'Marketing' => 'marketing', 'Marketing - OIC' => 'oic'] as $role => $name) {
            $this->user($role, "{$name}@example.test");
        }

        $note = fn (string $type, string $page, ?string $action) => DB::table("page_day_{$type}_actions")->insert([
            'page_key' => $page, 'ts_date' => self::END, 'action' => $action, 'reason' => "ZX339-{$type}-reason", 'source' => "ZX339-{$type}-source",
            'created_at' => '2026-11-28 03:17:00', 'updated_at' => '2026-11-28 03:17:00',
        ]);
        $note('claude', 'pahina alpha', 'ZX339 Itaas ang badyet ng 10%, señorita 🚀 <b>hindi bold</b> <img src=x onerror="window.__xss=1"><script>window.__xss=1</script>');
        $note('claude', 'pahina beta', trim('ZX339 Mahabang tala: ' . str_repeat('huwag munang itigil ang ad na ito, ', 30)));
        $note('claude', 'pahina gamma', null);                    // only a reason
        $note('claude', 'pahina epsilon', 'ZX339 excluded page'); // an excluded page; delta has no note
        foreach (['pahina alpha', 'pahina beta'] as $page) $note('ceo', $page, 'ZX339-ceo-action');

        // Lists from before the release that hold a plain claude_action: they are not ticks.
        $list = ['adspent', 'orders', 'cpp', 'proceed', 'proj_profit', 'action', 'claude_action'];
        DB::table('app_settings')->updateOrInsert(['key' => 'owner_private_cols'], [
            'value' => json_encode(['hidden' => [], 'visible_by_role' => ['Marketing' => $list, 'Marketing - OIC' => $list]]),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
