<?php

namespace Tests\Feature\Item;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\Process;

/**
 * Spec 334: what the tests of /item, /item/photo and /owner/private share. The pages' own code runs in node
 * (tests/js/private-load.cjs) on real renders.
 */
abstract class ItemPagesTestCase extends ItemTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Schema::create('tasks', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('status')->nullable();
            $t->timestamps();
        });
        Schema::create('ads_manager_reports', function (Blueprint $t) {
            $t->id();
            $t->string('page_name')->nullable();
        });
        Schema::create('fee_settings', function (Blueprint $t) {
            $t->id();
            $t->string('setting_key');
            $t->decimal('setting_value', 14, 6)->nullable();
            $t->date('effective_date')->nullable();
            $t->string('description')->nullable();
            $t->string('host_scope')->nullable();
            $t->timestamps();
        });
    }

    protected function html(string $url): string
    {
        static $n = 0;
        $this->actingAs($this->user('CEO', 'ceo' . ++$n . '@example.test'));

        return $this->get($url)->assertOk()->getContent();
    }

    protected function run_(string $html, array $input): array
    {
        $probe = new Process(['node', '--version']);
        $probe->run();
        if (!$probe->isSuccessful()) $this->markTestSkipped('node not found');
        $file = tempnam(sys_get_temp_dir(), 'isl');
        file_put_contents($file, $html);
        try {
            $p = new Process(['node', base_path('tests/js/private-load.cjs'), $file]);
            $p->setInput(json_encode($input + ['only' => 'item-summary'], JSON_THROW_ON_ERROR));
            $p->run();
            $this->assertTrue($p->isSuccessful(), 'node: ' . trim($p->getErrorOutput()));

            return array_values(array_filter(json_decode($p->getOutput(), true, 512, JSON_THROW_ON_ERROR), fn ($s) => !isset($s['ran'])));
        } finally {
            @unlink($file);
        }
    }

    protected static function numbers(string $name, string $state, string $time, array $more = []): array
    {
        return array_replace_recursive(['status' => 200, 'body' => [
            'rows' => [['page_name' => $name, 'page_key' => $name, 'item_name' => '1 x Lamp', 'orders' => 1, 'action_comment' => null]], 'is_single_date' => false, 'range_days' => 30, '_cache' => 'hit',
            'update' => ['state' => $state, 'as_of' => $state === 'fresh' ? null : $time, 'updated_at' => $time, 'since' => '7', 'ready' => 1, 'total' => 2],
        ]], $more);
    }

    /** A fresh answer that can be saved until 10:10, and is up to date for $seconds. */
    protected static function fresh(string $name = 'A', ?int $seconds = null, string $id = 'id-1', array $more = []): array
    {
        return self::numbers($name, 'fresh', '2026-11-29 10:00', array_replace_recursive(['body' => ['update' => ['fresh_for' => $seconds, 'snapshot' => ['id' => $id, 'until' => '10:10', 'seconds' => 600]]]], $more));
    }

    protected static function calculating(int $ready, string $since = '100'): array
    {
        return ['status' => 202, 'body' => ['status' => 'calculating', 'ready' => $ready, 'total' => 10, 'update' => ['state' => 'updating', 'since' => $since]]];
    }

    protected const SAVED = ['status' => 200, 'body' => ['ok' => true, 'id' => 1, 'view_url' => '/x']];

    /** @return array<string, array{string}> */
    public static function pages(): array
    {
        return ['/owner/private' => ['/owner/private'], '/item' => ['/item']];
    }
}
