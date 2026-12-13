<?php

namespace Tests\Feature\Company\S368e\M;

require_once dirname(__DIR__, 2) . '/368d/C/SliceCTestCase.php';

use App\Models\AllowedIp;
use App\Models\ChatConversation;
use App\Models\ChatMember;
use App\Models\ChecklistTask;
use App\Models\User;
use App\Services\OrderEncode\OrderPages;
use App\Support\Company;
use App\Support\CompanyOwnTags;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Tests\Feature\Company\Slice368dC\SliceCTestCase;

/**
 * Review 2 of 368e (blocker 2), from the reviewer's R2ActivationFullTest: activation end to end on a server like Likha's,
 * with old orders that have no macro_output_pages row (a live page, a channel name with no page settings, a retired page
 * with no page settings left, an inactive page), tasks, a checklist, a chat and an allowed IP, and a second company moved
 * in but not active. `company:tag-own` also tags the order page names with no company row (found on its order walk),
 * so the reports that read orders by page name (Company::scope on macro_output.PAGE: COGS, Summary, nav badges ...) keep
 * every order of the server company; `company:activate` refuses while such a name is left.
 */
class Review2ActivationTest extends SliceCTestCase
{
    private array $o = [];
    private User $owner;
    private User $admin;
    private User $staff;
    private User $iCeo;
    private User $iStaff;
    private int $chat;

    protected function setUp(): void
    {
        parent::setUp();
        CompanyOwnTags::$pauseMs = 0;
        $now = ['created_at' => now(), 'updated_at' => now()];
        DB::table('page_settings')->insert(['page_name' => 'Shop L', 'provider' => 'botcake', 'key' => 'page_id', 'value' => '1001', 'active' => true] + $now);
        DB::table('page_settings')->insert(['page_name' => 'Old Shop', 'provider' => 'botcake', 'key' => 'page_id', 'value' => '1009', 'active' => false] + $now);
        $this->owner = $this->user('Owner', 'CEO');
        $this->admin = $this->user('Admin L', 'Data Encoder - OIC');
        $this->staff = $this->user('Staff L', 'Marketing');
        // The second company moved in (spec 372), not active.
        DB::table('page_settings')->insert(['page_name' => 'Shop I', 'provider' => 'botcake', 'key' => 'page_id', 'value' => '2001', 'active' => true] + $now);
        DB::table('page_settings')->insert(['page_name' => 'Shop I', 'provider' => Company::PROVIDER, 'key' => Company::KEY, 'value' => 'incepxion', 'active' => true] + $now);
        $this->iCeo = $this->user('I CEO', 'CEO', 'incepxion');
        $this->iStaff = $this->user('I Staff', 'Marketing', 'incepxion');
        Company::flush();

        $t = ['TIMESTAMP' => '2026-12-01 10:00:00'];
        $this->o['L_old'] = $this->macro('Shop L', $t);
        $this->o['FF_old'] = $this->macro('FF', $t);           // a channel name: no page settings, no sheet rows
        $this->o['GONE_old'] = $this->macro('Gone Page', $t);  // a retired page: no page settings left
        $this->o['OLD_old'] = $this->macro('Old Shop', $t);
        $this->o['I_row'] = $this->macro('Shop I', $t);
        $this->stamp($this->o['I_row'], 'incepxion', '2001');

        DB::table('tasks')->insert(['user_id' => $this->staff->id, 'created_by' => $this->owner->id, 'name' => 'Staff L', 'role_target' => 'Marketing',
            'type' => 'manual', 'task_name' => 'Likha secret task', 'description' => 'x', 'status' => 'pending', 'due_date' => now()->toDateString(),
            'priority_score' => 50] + $now);
        $c = ChecklistTask::create(['title' => 'Likha secret checklist', 'description' => 'd', 'type' => 'note', 'is_active' => true, 'created_by' => $this->owner->id]);
        $c->assignedUsers()->sync([$this->staff->id]);
        $g = ChatConversation::create(['kind' => ChatConversation::GROUP, 'title' => 'Likha secret chat', 'created_by' => $this->owner->id]);
        ChatMember::create(['conversation_id' => $g->id, 'user_id' => $this->owner->id, 'role' => ChatMember::ADMIN, 'joined_at' => now()]);
        ChatMember::create(['conversation_id' => $g->id, 'user_id' => $this->staff->id, 'role' => ChatMember::MEMBER, 'joined_at' => now()]);
        $this->chat = $g->id;
        AllowedIp::create(['ip_address' => '203.0.113.7', 'label' => 'Likha office', 'created_by' => $this->owner->id]);
        Company::flush();
        OrderPages::flush();
    }

    protected function tearDown(): void
    {
        CompanyOwnTags::$pauseMs = 200;
        CompanyOwnTags::$nameCap = 50000;
        parent::tearDown();
    }

    private function user(string $name, string $role, ?string $co = null): User
    {
        $u = User::create(['name' => $name, 'email' => strtolower(str_replace(' ', '.', $name)) . '@example.test', 'password' => Hash::make('x')]);
        $u->employeeProfile()->update(['role' => $role, 'name' => $name]);
        if ($co !== null) DB::table('app_settings')->insert(['key' => Company::USER_PREFIX . $u->id, 'value' => $co]);

        return $u;
    }

    private function counts(): array
    {
        $out = [];
        foreach (['app_settings', 'page_settings', 'macro_output_pages', 'macro_output', 'tasks', 'checklist_tasks', 'chat_conversations', 'allowed_ips'] as $t) {
            $out[$t] = DB::table($t)->count();
        }

        return $out;
    }

    private function orders(string $co): array
    {
        return Company::as($co, fn () => OrderPages::scope(DB::table('macro_output'), 'PAGE')->orderBy('id')->pluck('id')->map(fn ($v) => (int) $v)->all());
    }

    /** The orders the reports read by page name (Company::scope on macro_output.PAGE). */
    private function reportOrders(string $co): array
    {
        return Company::as($co, fn () => Company::scope(DB::table('macro_output'), 'PAGE')->orderBy('id')->pluck('id')->map(fn ($v) => (int) $v)->all());
    }

    private function activate(): void
    {
        $this->artisan('company:activate', ['company' => 'incepxion'])->expectsOutputToContain('order(s)')->assertExitCode(1);
        $before = $this->counts();
        $this->artisan('company:tag-own', ['--dry-run' => true])->assertExitCode(0);
        $this->assertSame($before, $this->counts(), 'the dry run wrote nothing');
        $this->artisan('company:activate', ['company' => 'incepxion'])->assertExitCode(1);
        $this->artisan('company:tag-own')->assertExitCode(0);
        $this->artisan('company:activate', ['company' => 'incepxion'])->assertExitCode(0);
        Company::flush();
        OrderPages::flush();
        $this->assertTrue(Company::isActive('incepxion'));
    }

    public function test_r2_report_reads_by_page_name_keep_channel_and_retired_orders(): void
    {
        $before = $this->reportOrders('likha');
        $this->assertSame([$this->o['L_old'], $this->o['FF_old'], $this->o['GONE_old'], $this->o['OLD_old']], $before);
        $this->activate();

        $this->assertSame($before, $this->reportOrders('likha'), 'the server company lost orders in page-name reports on activation');
        $this->assertSame([$this->o['I_row']], $this->reportOrders('incepxion'));
        $this->assertSame('likha', Company::tagOf('FF'));
        $this->assertSame('likha', Company::tagOf('Gone Page'));
        $this->assertSame('incepxion', Company::tagOf('Shop I'));
    }

    public function test_r2_activation_keeps_server_rows_and_hides_them_from_b(): void
    {
        $ownBefore = $this->orders('likha');
        $this->assertSame([$this->o['L_old'], $this->o['FF_old'], $this->o['GONE_old'], $this->o['OLD_old']], $ownBefore);
        $this->activate();

        $this->assertSame($ownBefore, $this->orders('likha'), 'the server company keeps every order (OrderPages::scope)');
        $this->assertSame([$this->o['I_row']], $this->orders('incepxion'));

        $this->actingAs($this->iCeo->fresh());
        $this->get('/task/team-tasks')->assertOk()->assertDontSee('Likha secret task');
        $this->get('/checklist/manage')->assertOk()->assertDontSee('Likha secret checklist');
        $this->assertNotContains($this->chat, array_column($this->getJson('/chat/conversations?all=1')->assertOk()->json('conversations'), 'id'));
        $this->getJson('/chat/' . $this->chat)->assertNotFound();
        $this->get('/allowed-ips')->assertOk()->assertDontSee('203.0.113.7');

        $this->actingAs($this->admin->fresh());
        $this->get('/allowed-ips')->assertOk();
        $this->actingAs($this->staff->fresh());
        $this->get('/task/index')->assertOk()->assertSee('Likha secret task');
        $this->assertContains($this->chat, array_column($this->getJson('/chat/conversations')->assertOk()->json('conversations'), 'id'));
        $this->actingAs($this->owner->fresh());
        $this->get('/checklist/manage')->assertOk()->assertSee('Likha secret checklist');
        $this->get('/allowed-ips')->assertOk()->assertSee('203.0.113.7');
    }

    public function test_r2_b_new_orders_pages_and_chats_stay_b_s(): void
    {
        $this->activate();
        $new = Company::runAs('incepxion', fn () => OrderPages::create(['PAGE' => 'Shop I', 'ITEM_NAME' => 'Item I', 'STATUS' => 'PROCEED',
            'ts_date' => '2026-12-02 10:00:00', 'TIMESTAMP' => '2026-12-02 10:00:00', 'FULL NAME' => 'B Buyer', 'PHONE NUMBER' => '0917', 'ADDRESS' => 'A',
            'PROVINCE' => 'P', 'CITY' => 'C', 'BARANGAY' => 'B', 'COD' => '1']))->id;
        OrderPages::flush();
        $this->assertContains((int) $new, $this->orders('incepxion'));
        $this->assertNotContains((int) $new, $this->orders('likha'));

        $this->actingAs($this->iCeo->fresh());
        $this->postJson('/chatblast/page-settings/cell', ['page_name' => 'New I Page', 'provider' => 'botcake', 'key' => 'page_id', 'value' => '2002'])->assertSuccessful();
        Company::flush();
        $this->assertSame('incepxion', Company::tagOf('New I Page'));
        // The server's retired and channel names are tagged now: not B's to claim.
        $this->postJson('/chatblast/page-settings/cell', ['page_name' => 'Gone Page', 'provider' => 'botcake', 'key' => 'page_id', 'value' => '2003'])->assertStatus(422);
        $this->postJson('/chatblast/page-settings/cell', ['page_name' => 'FF', 'provider' => 'botcake', 'key' => 'page_id', 'value' => '2004'])->assertStatus(422);
        Company::flush();
        $this->assertSame('likha', Company::tagOf('Gone Page'));

        $res = $this->postJson('/chat/groups', ['title' => 'B team', 'user_ids' => [$this->iStaff->id]])->assertSuccessful();
        $cid = (int) $res->json('id');
        $this->assertGreaterThan(0, $cid);
        $this->actingAs($this->admin->fresh());
        $this->getJson('/chat/' . $cid)->assertNotFound();
        $this->actingAs($this->owner->fresh());
        $this->getJson('/chat/' . $cid)->assertOk();
    }

    public function test_r2_tag_own_leaves_a_name_another_company_s_orders_use_and_lists_order_names(): void
    {
        // "RID" has one server order with no row and one incepxion order with its row: not only ours, so not tagged.
        $ridL = $this->macro('RID', ['TIMESTAMP' => '2026-12-01 10:00:00']);
        $ridI = $this->macro('RID', ['TIMESTAMP' => '2026-12-01 10:00:00']);
        $this->stamp($ridI, 'incepxion');
        OrderPages::flush();

        $this->artisan('company:activate', ['company' => 'incepxion'])->expectsOutputToContain('order page name(s) of likha have no company row')
            ->expectsOutputToContain('Order page names')->assertExitCode(1);
        $this->artisan('company:tag-own', ['--dry-run' => true])->expectsOutputToContain('Would tag 2 order page name(s) as likha: FF, Gone Page')
            ->assertExitCode(0);
        $this->artisan('company:tag-own')->expectsOutputToContain('Order page names: 2.')->assertExitCode(0);
        Company::flush();
        $this->assertNull(Company::tagOf('RID'), "a name another company's orders use is left for the owner");
        $this->assertSame('likha', Company::tagOf('FF'));
        $this->assertNotNull(DB::table('macro_output_pages')->where('macro_output_id', $ridL)->first(), 'its server order still gets its row');

        // Rerun: nothing left.
        $this->artisan('company:tag-own')->expectsOutputToContain('nothing to tag')->assertExitCode(0);
    }

    public function test_r2_the_name_cap_logs_a_warning_and_a_second_run_tags_the_rest(): void
    {
        CompanyOwnTags::$nameCap = 1;
        Log::spy();
        $this->artisan('company:tag-own')->expectsOutputToContain('Order page names: 1.')->assertExitCode(0);
        Log::shouldHaveReceived('warning')->withArgs(fn ($m) => $m === CompanyOwnTags::LOG . '_NAME_CAP')->once();
        Company::flush();
        $this->artisan('company:activate', ['company' => 'incepxion'])->expectsOutputToContain('1 order page name(s)')->assertExitCode(1);
        $this->artisan('company:tag-own')->expectsOutputToContain('Order page names: 1.')->assertExitCode(0);
        Company::flush();
        $this->assertSame(['likha', 'likha'], [Company::tagOf('FF'), Company::tagOf('Gone Page')]);
        $this->artisan('company:activate', ['company' => 'incepxion'])->assertExitCode(0);
    }
}
