<?php

namespace Tests\Feature\SiteRead;

use App\Services\Chatbot\ChatbotResults;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Spec 354, case 354.4: a valid signature for an account that isn't listed with that gateway reads nothing: no data
 * query, no want() and no queue entry.
 */
class SiteReadActorTest extends SiteReadTestCase
{
    #[DataProvider('sites')]
    public function test_354_4_wrong_gateway_unlisted_and_removed_actors_are_refused_before_any_read(string $site): void
    {
        $this->onSite($site);
        $this->reply();
        DB::table('nav_links')->delete();
        DB::table('nav_links')->insert(['key' => 'k1', 'label' => 'Orders', 'route_url' => '/orders', 'sort_order' => 1, 'is_active' => true]);
        $cases = [
            // listed for incepxionbot only, signed by forbeast
            ['incepxionbot:42', []],
            // unlisted actor
            ['forbeast:41', []],
            // listed for forbeast, signed by incepxionbot
            ['forbeast:42', ['secret' => self::OTHER_SECRET]],
        ];
        foreach ($cases as [$row, $o]) {
            $this->actors($row);
            foreach (['replies' => 'date=2026-12-05', 'results' => '', 'nav' => ''] as $route => $query) {
                DB::enableQueryLog();
                DB::flushQueryLog();
                RecordingStore::$written = [];
                $this->assertError($this->read($route, $query, $o), 403, 'actor');
                $tables = implode("\n", array_column(DB::getQueryLog(), 'query'));
                $this->assertStringNotContainsString('chatbot_replies', $tables);
                $this->assertStringNotContainsString('nav_links', $tables);
                $this->assertSame([], app(ChatbotResults::class)->wanted());
                $written = $this->writtenKeys();
                $this->assertCount(1, $written, 'only the nonce: ' . implode(', ', $written));
                $this->assertStringStartsWith('site-read:nonce:v1:', $written[0]);
            }
        }

        // Removed while in use: allowed, then the row changes, then refused.
        $this->actors('forbeast:42');
        $this->read('nav')->assertOk();
        $this->actors('forbeast:43');
        $this->assertError($this->read('nav'), 403, 'actor');
    }
}
