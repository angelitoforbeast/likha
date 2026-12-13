<?php

namespace Tests\Feature\Company\S368b\A;

use App\Models\ChatbotReply;
use App\Services\Chatbot\PageRestriction;
use App\Services\Chatbot\SendStatus;
use App\Support\Company;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Chatblast\ChatblastTestCase;
use Tests\Feature\Chatblast\ReplyLifeSetup;

require_once __DIR__ . '/TwoCompanies.php';

/**
 * Spec 368b slice A, S-368b.3: a send_status from the gateway is handled as the company of its page (the restriction note,
 * the failover and the watch use that company's settings and keys). S-368b.4: one company, as today.
 */
class SendStatusCompanyTest extends ChatblastTestCase
{
    use TwoCompanies;
    use ReplyLifeSetup;

    /** @var array<int, string> the company current when the page restriction was noted */
    public array $seen = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrateReplies();
        $this->page('Shop L', '1001');
        $this->page('Shop I', '2001');
        $this->travelTo('2026-12-09 20:00:00');
        Queue::fake();
        $test = $this;
        $this->app->instance(PageRestriction::class, new class($test) extends PageRestriction {
            public function __construct(private $test) {}
            public function note(int|string $pageId, string $status, ?string $error): void { $this->test->seen[] = $pageId . ':' . Company::current(); }
        });
        foreach ([1001, 2001] as $id) {
            DB::table('chatbot_replies')->insert(['page_id' => $id, 'psid' => 7001, 'node_id' => 'n2', 'kind' => 'send', 'status' => 'sent', 'http' => 202,
                'sent_at' => '2026-12-09 19:59:00', 'via' => 'forbeast', 'client_ref' => 'ref-' . $id]);
        }
    }

    private function sendStatus(string $pageId): string
    {
        return app(SendStatus::class)->receive(['page_id' => $pageId, 'psid' => '7001', 'send' => ['status' => 'sent', 'client_ref' => 'ref-' . $pageId,
            'sent_at' => '2026-12-09T11:59:30Z', 'accepted_at' => null, 'sent_count' => 1, 'error' => null, 'message' => null]]);
    }

    public function test_S_368b_3_a_status_is_handled_as_its_page_company(): void
    {
        $this->twoCompanies();
        $this->assertSame('send_status', $this->sendStatus('2001'));
        $this->assertSame('send_status', $this->sendStatus('1001'));
        $this->assertSame(['2001:incepxion', '1001:likha'], $this->seen);
        $this->assertSame('likha', Company::current());
    }

    /** As at ab532e9b: without the confirm columns, an event is unknown before its page_id is read (no "undefined key"). */
    public function test_a_status_without_page_id_and_without_the_confirm_columns_is_unknown_as_at_the_base(): void
    {
        $this->twoCompanies();
        Schema::table('chatbot_replies', fn ($t) => $t->dropColumn('confirmed_at'));
        $cache = new \ReflectionProperty(ChatbotReply::class, 'hasConfirm');
        $cache->setValue(null, null);
        $this->assertFalse(ChatbotReply::hasConfirm());

        $this->assertSame('send_status_unknown', app(SendStatus::class)->receive(['psid' => '7001', 'send' => ['status' => 'sent', 'client_ref' => 'ref-x']]));
        $this->assertSame([], $this->seen);
        $this->assertSame('likha', Company::current());
    }

    /** The shape the gateway job passes (HandleGatewayEvent::fields: a missing page_id is null): unknown, as at the base. */
    public function test_a_status_with_a_null_page_id_is_unknown_as_at_the_base(): void
    {
        $this->twoCompanies();
        $this->assertSame('send_status_unknown', app(SendStatus::class)->receive(['page_id' => null, 'psid' => '7001',
            'send' => ['status' => 'sent', 'client_ref' => 'ref-1001']]));
        $this->assertSame([], $this->seen);
        $this->assertNull(DB::table('chatbot_replies')->where('page_id', 1001)->value('confirmed_status'));
        $this->assertSame('likha', Company::current());
    }

    public function test_S_368b_4_one_company_as_today(): void
    {
        $this->assertSame('send_status', $this->sendStatus('2001'));
        $this->assertSame(['2001:likha'], $this->seen);
        $this->assertSame('sent', DB::table('chatbot_replies')->where('page_id', 2001)->value('confirmed_status'));
    }

    public function test_368c_D6_a_status_of_an_inactive_company_page_is_not_handled(): void
    {
        $this->twoCompanies();
        $this->deactivate();

        $this->assertSame('send_status_unknown', $this->sendStatus('2001'));
        $this->assertSame([], $this->seen);
        $this->assertSame(1, $this->inactiveSkips());
    }
}
