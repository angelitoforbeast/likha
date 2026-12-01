<?php

use App\Models\BotcakePsidImportRun;
use App\Services\PageSettings;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Chatblast\ChatblastTestCase;

/**
 * Spec 341: the throwaway SQLite file and made-up pages for browser341.mjs, which runs it (it isn't in a test suite). It
 * stops unless the database is its own file in storage/framework/testing/341.
 */
class Seed341Test extends ChatblastTestCase
{
    protected function setUp(): void
    {
        $file = str_replace('\\', '/', dirname(__DIR__, 2)) . '/storage/framework/testing/341/db.sqlite';
        if (getenv('DB_CONNECTION') !== 'sqlite' || str_replace('\\', '/', (string) getenv('DB_DATABASE')) !== $file || !is_file($file) || filesize($file) !== 0) {
            throw new RuntimeException('Refusing to run: only for its own new and empty SQLite file.');
        }
        parent::setUp();
        if (str_replace('\\', '/', (string) DB::connection()->getDatabaseName()) !== $file) throw new RuntimeException('Refusing to run: another database is open.');
    }

    public function test_seed(): void
    {
        $this->user();
        // 40 pages. Page N has 41 - N orders (the last 5 have none) and N customers; page 3 has 1,234,567 so the longest text shows.
        for ($p = 1; $p <= 40; $p++) {
            $page = sprintf('Made-up Page %02d', $p);
            $this->page($page, (string) (1000 + $p));
            for ($i = $p <= 35 ? 41 - $p : 0; $i > 0; $i--) $this->order($page, 'Buyer ' . $i);
            $rows = [];
            for ($i = 0; $i < $p; $i++) $rows[] = ['page' => $page, 'page_id' => (string) (1000 + $p), 'fb_name' => 'Made-up', 'psid' => "m$p-$i", 'status' => 'available', 'source' => 'api', 'created_at' => now(), 'updated_at' => now()];
            DB::table('botcake_psids')->insert($rows);
            BotcakePsidImportRun::create(['status' => 'done', 'source' => 'api', 'page_name' => $page, 'stop_reason' => 'end', 'read_kind' => 'window', 'start_batch' => 1,
                'subscribed_oldest' => now()->subDays(2)->toDateString(), 'subscribed_newest' => now()->toDateString()]);
        }
        DB::table('botcake_psid_import_runs')->update(['updated_at' => now()->subHour()]);
        $this->assertSame('1003', app(PageSettings::class)->get('Made-up Page 03', 'botcake', 'page_id'));
    }
}
